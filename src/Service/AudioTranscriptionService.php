<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\File;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;

/**
 * Voice notes in conversations are transcribed by api-whisper (w.controleonline.com) when it is
 * configured (WHISPER_URL, WHISPER_TOKEN, WHISPER_CALLBACK_TOKEN); otherwise nothing happens.
 * The text comes back on /webhook/transcription and is written on the message ("Transcrição do áudio: ..."), so people
 * and the AI can read what was said.
 */
class AudioTranscriptionService
{
    private const AUDIO_EXTENSIONS = ['webm', 'ogg', 'oga', 'opus', 'mp3', 'm4a', 'mp4', 'aac', 'wav', 'amr', '3gp'];

    public function __construct(
        private EntityManagerInterface $manager,
        private ?CustomerConversationRouter $router = null,
    ) {}

    public function isEnabled(): bool
    {
        return $this->env('WHISPER_URL') !== '' && $this->env('WHISPER_TOKEN') !== '';
    }

    public function isAudio(?File $file): bool
    {
        if (!$file instanceof File) {
            return false;
        }

        return strtolower($file->getFileType()) === 'audio'
            || in_array(strtolower($file->getExtension()), self::AUDIO_EXTENSIONS, true);
    }

    public function send(int $fileId, string $domain, string $callbackUrl): void
    {
        $file = $this->manager->getRepository(File::class)->find($fileId);
        if (!$this->isEnabled() || !$file instanceof File) {
            return;
        }
        $extension = strtolower($file->getExtension()) ?: 'webm';
        // Guzzle multipart (app-community#1790): the audio goes straight from memory, no temp file.
        $response = (new Client(['timeout' => 60, 'http_errors' => false]))->post(rtrim($this->env('WHISPER_URL'), '/') . '/transcrip', [
            'headers' => ['X-Whisper-Token' => $this->env('WHISPER_TOKEN')],
            'multipart' => [
                ['name' => 'domain', 'contents' => $domain],
                ['name' => 'id', 'contents' => 'file-' . $fileId],
                ['name' => 'callback_url', 'contents' => $callbackUrl],
                ['name' => 'audio', 'contents' => (string) $file->getContent(true), 'filename' => 'voice.' . $extension, 'headers' => ['Content-Type' => 'audio/' . $extension]],
            ],
        ]);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('api-whisper HTTP ' . $status . ': ' . mb_substr((string) $response->getBody(), 0, 200));
        }
    }

    public function isValidCallbackToken(string $token): bool
    {
        $expected = $this->env('WHISPER_CALLBACK_TOKEN');

        return $expected !== '' && hash_equals($expected, $token);
    }

    /** Writes the transcription on every message that carries the file. */
    public function apply(string $id, string $text): int
    {
        if (!preg_match('/^file-(\d+)$/', $id, $m)) {
            return 0;
        }
        $text = trim($text);
        $rows = $this->manager->getRepository(TaskInteration::class)->findBy(['file' => (int) $m[1]]);
        foreach ($rows as $row) {
            $body = trim((string) $row->getBody());
            // Plain text: task_interations.body is not utf8mb4 (an emoji would be stored as "?").
            $label = 'Transcrição do áudio: ' . ($text !== '' ? $text : '(sem fala reconhecida)');
            $row->setBody($body === '' || str_starts_with($body, 'Anexo') ? $label : $body . "\n\n" . $label);
        }
        $this->manager->flush();
        $this->afterTranscription($rows);

        return count($rows);
    }

    /** api-whisper refused the audio: the message says so and the AI still answers (it would wait forever). */
    public function failed(int $fileId): int
    {
        $rows = $this->manager->getRepository(TaskInteration::class)->findBy(['file' => $fileId]);
        foreach ($rows as $row) {
            $body = trim((string) $row->getBody());
            if ($body === '' || str_starts_with($body, '[audio]')) {
                $row->setBody('[Áudio não transcrito]');
            }
        }
        $this->manager->flush();
        $this->afterTranscription($rows);

        return count($rows);
    }

    /** @param list<TaskInteration> $rows */
    private function afterTranscription(array $rows): void
    {
        foreach ($rows as $row) {
            try {
                $this->router?->transcribed($row);
            } catch (\Throwable) {
                // The text is saved; the AI answer and the live refresh are best effort.
            }
        }
    }

    private function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
