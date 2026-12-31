<?php

namespace ControleOnline\Message;


class SendIntegrationMessage
{
    public function __construct(
        public int $integrationId,
        private bool $lastResume = false,
    ) {}

    /** Last delayed message of a webhook row (IntegrationService). Messages queued by older versions have no flag. */
    public function isLastResume(): bool
    {
        return $this->lastResume ?? false;
    }
}
