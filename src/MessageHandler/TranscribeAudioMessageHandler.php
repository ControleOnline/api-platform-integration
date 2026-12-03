<?php

namespace ControleOnline\MessageHandler;

use ControleOnline\Message\TranscribeAudioMessage;
use ControleOnline\Service\AudioTranscriptionService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class TranscribeAudioMessageHandler
{
    public function __construct(private AudioTranscriptionService $transcription) {}

    public function __invoke(TranscribeAudioMessage $message): void
    {
        try {
            $this->transcription->send($message->fileId, $message->domain, $message->callbackUrl);
        } catch (\Throwable) {
            // Not retried (a retry could send it twice); the AI answers without the text.
            $this->transcription->failed($message->fileId);
        }
    }
}
