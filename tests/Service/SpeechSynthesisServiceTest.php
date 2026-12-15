<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Service\FileService;
use ControleOnline\Service\SpeechSynthesisService;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** AI answers in audio through api-whisper (api-whisper#19). */
final class SpeechSynthesisServiceTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['WHISPER_URL'] = 'https://w.example.test/';
        $_SERVER['WHISPER_TOKEN'] = 'secret';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['WHISPER_URL'], $_SERVER['WHISPER_TOKEN']);
    }

    public function testSpeaksWithVoiceSpeedAndPause(): void
    {
        $sent = null;
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('request')->willReturnCallback(function ($method, $url, $options) use (&$sent) {
            $sent = [$method, $url, $options];

            return new Response(200, ['Content-Type' => 'audio/ogg'], 'OggS-audio');
        });

        $audio = (new SpeechSynthesisService(null, $http))->speak('Olá', 'pt_BR-cadu-medium', 1.2, 0.5);

        self::assertSame('OggS-audio', $audio);
        self::assertSame('POST', $sent[0]);
        self::assertSame('https://w.example.test/speak', $sent[1]);
        self::assertSame(['X-Whisper-Token' => 'secret'], $sent[2]['headers']);
        self::assertSame(['text' => 'Olá', 'voice' => 'pt_BR-cadu-medium', 'speed' => 1.2, 'pause' => 0.5], $sent[2]['json']);
    }

    public function testFailureIsAnException(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('request')->willReturn(new Response(503, [], '{"detail":"no voice installed"}'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('api-whisper HTTP 503');
        (new SpeechSynthesisService(null, $http))->speak('Olá');
    }

    public function testNotOggIsRejected(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('request')->willReturn(new Response(200, [], '<html>'));

        $this->expectException(\RuntimeException::class);
        (new SpeechSynthesisService(null, $http))->speak('Olá');
    }

    public function testListsVoices(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('request')->willReturn(new Response(200, [], json_encode([
            'voices' => [['id' => 'pt_BR-faber-medium', 'label' => 'Faber', 'language' => 'pt_BR', 'quality' => 'medium'], 'junk'],
            'default' => 'pt_BR-faber-medium',
        ])));

        $voices = (new SpeechSynthesisService(null, $http))->voices();

        self::assertSame('pt_BR-faber-medium', $voices['default']);
        self::assertSame([['id' => 'pt_BR-faber-medium', 'label' => 'Faber', 'language' => 'pt_BR', 'quality' => 'medium', 'engine' => 'piper', 'gender' => '']], $voices['voices']);
    }

    public function testKeepsEngineAndGenderOfEveryVoice(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('request')->willReturn(new Response(200, [], json_encode([
            'voices' => [['id' => 'edge:pt-BR-FranciscaNeural', 'label' => 'Francisca', 'language' => 'pt-BR', 'quality' => '', 'engine' => 'edge', 'gender' => 'female']],
            'default' => 'pt_BR-faber-medium',
        ])));

        $voice = (new SpeechSynthesisService(null, $http))->voices()['voices'][0];

        self::assertSame('edge', $voice['engine']);
        self::assertSame('female', $voice['gender']);
    }

    public function testDisabledWithoutConfiguration(): void
    {
        unset($_SERVER['WHISPER_URL']);
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('request');
        $service = new SpeechSynthesisService(null, $http);

        self::assertFalse($service->isEnabled());
        self::assertSame(['voices' => [], 'default' => null], $service->voices());
    }

    public function testStoresTheAudioAsAiVoiceFile(): void
    {
        $company = $this->createStub(People::class);
        $file = (new File())->setContext(SpeechSynthesisService::FILE_CONTEXT);
        $files = $this->createMock(FileService::class);
        $files->expects(self::once())->method('addFile')
            ->with($company, 'OggS-audio', 'ai-voice', 'resposta-ia.ogg', 'audio', 'ogg')
            ->willReturn($file);

        $stored = (new SpeechSynthesisService($files))->storeAudio($company, 'OggS-audio');

        self::assertSame($file, $stored);
        self::assertTrue(SpeechSynthesisService::isVoiceReply($stored));
        self::assertFalse(SpeechSynthesisService::isVoiceReply((new File())->setContext('tasks')));
        self::assertFalse(SpeechSynthesisService::isVoiceReply(null));
    }
}
