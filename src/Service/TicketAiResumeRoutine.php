<?php

namespace ControleOnline\Service;

/**
 * Every-minute sweep that gives human-pending requests back to the AI after the
 * configured waiting time, with the escalation push (api-platform-mcp#214).
 * Enabled by default in MaintenanceRoutineService; a tenant can disable it there.
 */
class TicketAiResumeRoutine implements MaintenanceRoutineInterface
{
    public function __construct(private TicketAiResumeService $resume) {}

    public function key(): string
    {
        return TicketAiResumeService::ROUTINE_KEY;
    }

    public function title(): string
    {
        return 'IA reassume chamado pendente com humano';
    }

    public function description(): string
    {
        return 'Chamado de suporte/comercial pendente com uma pessoa: passado o tempo configurado sem resposta ao cliente, a IA reassume e as pessoas de escalonamento recebem push.';
    }

    public function run(): array
    {
        return $this->resume->run();
    }
}
