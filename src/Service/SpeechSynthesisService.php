<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * AI answers in audio (api-whisper#19): api-whisper (w.controleonline.com) turns text into an OGG/Opus voice
 * message with a local Piper voice. Same configuration as the transcription (WHISPER_URL, WHISPER_TOKEN);
 * without it nothing is spoken.
 *
 * The audio is stored as a File with context "ai-voice": the WhatsApp sender sends it as a voice message only,
 * without repeating the text (the text stays on the message for the team and for channels without audio).
 */
class SpeechSynthesisService
{
    public const FILE_CONTEXT = 'ai-voice';

    public function __construct(
        private ?FileService $fileService = null,
        private ?ClientInterface $http = null,
    ) {}

    public function isEnabled(): bool
    {
        return $this->env('WHISPER_URL') !== '' && $this->env('WHISPER_TOKEN') !== '';
    }

    /**
     * Voices installed on api-whisper.
     *
     * @return array{voices: list<array{id: string, label: string, language: string, quality: string, engine: string, gender: string}>, default: ?string}
     */
    public function voices(): array
    {
        if (!$this->isEnabled()) {
            return ['voices' => [], 'default' => null];
        }
        $response = $this->client()->request('GET', $this->url('/voices'), [
            'headers' => ['X-Whisper-Token' => $this->env('WHISPER_TOKEN')],
        ]);
        $this->assertOk($response->getStatusCode(), (string) $response->getBody());
        $decoded = json_decode((string) $response->getBody(), true);
        $voices = [];
        foreach ((array) ($decoded['voices'] ?? []) as $voice) {
            if (is_array($voice) && is_string($voice['id'] ?? null)) {
                $voices[] = [
                    'id' => $voice['id'],
                    'label' => (string) ($voice['label'] ?? $voice['id']),
                    'language' => (string) ($voice['language'] ?? ''),
                    'quality' => (string) ($voice['quality'] ?? ''),
                    // api-whisper#22: piper, edge, kokoro or gemini; male, female or "" (unknown).
                    'engine' => (string) ($voice['engine'] ?? 'piper'),
                    'gender' => (string) ($voice['gender'] ?? ''),
                ];
            }
        }

        return ['voices' => $voices, 'default' => is_string($decoded['default'] ?? null) ? $decoded['default'] : null];
    }

    /** OGG/Opus bytes of the text spoken with the voice, speed (0.5-2) and pause between sentences (seconds). */
    public function speak(string $text, ?string $voice = null, float $speed = 1.0, float $pause = 0.3): string
    {
        if (!$this->isEnabled()) {
            throw new \RuntimeException('api-whisper is not configured (WHISPER_URL / WHISPER_TOKEN)');
        }
        $response = $this->client()->request('POST', $this->url('/speak'), [
            'headers' => ['X-Whisper-Token' => $this->env('WHISPER_TOKEN')],
            'json' => ['text' => $text, 'voice' => (string) $voice, 'speed' => $speed, 'pause' => $pause],
        ]);
        $body = (string) $response->getBody();
        $this->assertOk($response->getStatusCode(), $body);
        if (!str_starts_with($body, 'OggS')) {
            throw new \RuntimeException('api-whisper returned no OGG audio');
        }

        return $body;
    }

    /**
     * The spoken audio stored as the "ai-voice" file of $owner (the company). Separate from speak(): the caller
     * may need to refresh the database connection after a slow synthesis before storing.
     */
    public function storeAudio(People $owner, string $audio): File
    {
        if (!$this->fileService instanceof FileService) {
            throw new \RuntimeException('FileService unavailable');
        }

        return $this->fileService->addFile($owner, $audio, self::FILE_CONTEXT, 'resposta-ia.ogg', 'audio', 'ogg');
    }

    public static function isVoiceReply(?File $file): bool
    {
        return $file instanceof File && $file->getContext() === self::FILE_CONTEXT;
    }

    private function assertOk(int $status, string $body): void
    {
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('api-whisper HTTP ' . $status . ': ' . mb_substr($body, 0, 200));
        }
    }

    private function client(): ClientInterface
    {
        return $this->http ??= new Client(['timeout' => 60, 'http_errors' => false]);
    }

    private function url(string $path): string
    {
        return rtrim($this->env('WHISPER_URL'), '/') . $path;
    }

    private function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
