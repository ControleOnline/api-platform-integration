<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Service\IntegrationService;
use ControleOnline\Service\TicketAiResumeService;
use ControleOnline\Service\TicketAttendanceService;
use ControleOnline\Service\TicketPushService;
use ControleOnline\Service\TicketRulesService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

/** AI resumes a human-pending request + escalation push text (api-platform-mcp#214). */
final class TicketAiResumeServiceTest extends TestCase
{
    public function testEscalationTextIsClear(): void
    {
        $client = new People();
        $client->setName('Maria Cliente');
        $responsible = new People();
        $responsible->setName('Alexandre');
        $task = new Task();
        $task->setType('support');
        $task->setClient($client);
        $task->setTaskFor($responsible);
        $first = new TaskInteration();
        $first->setCreatesAt(new \DateTime('2026-12-18 09:15:00'));

        $text = TicketAiResumeService::escalationText($task, $first, 30);

        self::assertStringContainsString('Maria Cliente', $text);
        self::assertStringContainsString('enviado às 09:15', $text);
        self::assertStringContainsString('responsável Alexandre não respondeu nos últimos 30 minutos', $text);
        self::assertStringContainsString('Toque para abrir o chamado', $text);
    }

    public function testSecondUnansweredMessageResumesTheAiWithoutEarlyEscalation(): void
    {
        $company = new People();
        $company->setName('Controle');
        $client = new People();
        $client->setName('Maria');
        $task = new Task();
        $task->setType('support');
        $task->setProvider($company);
        $task->setClient($client);
        $task->setTaskFor(new People());

        $now = new \DateTime();
        $messages = [];
        foreach ([2, 1] as $minutesAgo) {
            $row = new TaskInteration();
            $row->setTask($task);
            $row->setRegisteredBy($client);
            $row->setVisibility('public');
            $row->setType('comment');
            $row->setCreatesAt((clone $now)->modify("-{$minutesAgo} minutes"));
            $messages[] = $row;
        }
        // findBy order is id DESC: newest first.
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn(array_reverse($messages));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $attendance = $this->createStub(TicketAttendanceService::class);
        $attendance->method('companyHasAi')->willReturn(true);
        $attendance->method('resumeSettings')->willReturn(['minutes' => 30, 'messages' => 2, 'escalation_people' => [7, 10, 6]]);
        $rules = $this->createStub(TicketRulesService::class);
        $rules->method('isCustomerSide')->willReturn(true);
        $push = $this->createMock(TicketPushService::class);
        $push->expects(self::never())->method('send');

        $service = new TicketAiResumeService(
            $em,
            $attendance,
            $rules,
            $this->createStub(IntegrationService::class),
            $push,
        );

        self::assertTrue($service->onCustomerMessage($messages[1], $company));
        self::assertSame('auto', $task->getAiAgent());
        self::assertNull($task->getTaskFor(), 'the AI is the responsible now (api-platform-integration#684)');
    }

    public function testOneUnansweredMessageDoesNotResumeYet(): void
    {
        $company = new People();
        $client = new People();
        $task = new Task();
        $task->setType('support');
        $task->setProvider($company);
        $task->setClient($client);
        $row = new TaskInteration();
        $row->setTask($task);
        $row->setRegisteredBy($client);
        $row->setVisibility('public');
        $row->setType('comment');
        $row->setCreatesAt(new \DateTime());

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([$row]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $attendance = $this->createStub(TicketAttendanceService::class);
        $attendance->method('companyHasAi')->willReturn(true);
        $attendance->method('resumeSettings')->willReturn(['minutes' => 30, 'messages' => 2, 'escalation_people' => []]);
        $rules = $this->createStub(TicketRulesService::class);
        $rules->method('isCustomerSide')->willReturn(true);

        $service = new TicketAiResumeService($em, $attendance, $rules, $this->createStub(IntegrationService::class));

        self::assertFalse($service->onCustomerMessage($row, $company));
        self::assertNull($task->getAiAgent());
    }

    /** api-platform-integration#375: the time-limit escalation is sent as "ticketEscalation". */
    public function testTimeLimitEscalationUsesTheEscalationPreferenceType(): void
    {
        $company = new People();
        $client = new People();
        $task = new Task();
        $task->setType('support');
        $task->setProvider($company);
        $task->setClient($client);
        $responsible = new People();
        $responsible->setName('Alexandre');
        $task->setTaskFor($responsible);
        $row = new TaskInteration();
        $row->setTask($task);
        $row->setRegisteredBy($client);
        $row->setVisibility('public');
        $row->setType('comment');
        $row->setCreatesAt((new \DateTime())->modify('-45 minutes'));

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn([$row]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $attendance = $this->createStub(TicketAttendanceService::class);
        $attendance->method('companyHasAi')->willReturn(true);
        $attendance->method('resumeSettings')->willReturn(['minutes' => 30, 'messages' => 5, 'escalation_people' => [7, 10]]);
        $rules = $this->createStub(TicketRulesService::class);
        $rules->method('isCustomerSide')->willReturn(true);
        $push = $this->createMock(TicketPushService::class);
        $push->expects(self::once())->method('send')
            ->with([7, 10], self::stringContains('sem resposta'), self::stringContains('responsável Alexandre não respondeu'), self::anything(), 'ticketEscalation')
            ->willReturn(2);

        $service = new TicketAiResumeService($em, $attendance, $rules, $this->createStub(IntegrationService::class), $push);

        self::assertTrue($service->onCustomerMessage($row, $company));
    }
}
