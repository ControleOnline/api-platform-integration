<?php

declare(strict_types=1);

namespace ControleOnline\Entity;

/**
 * Test-only stand-in loaded ONLY when the real Device entity (api-platform-common)
 * is not installed, i.e. in the framework-less "pure services" CI step.
 */
class Device
{
    private string $device = '';
    private array $metadata = [];

    public function getDevice(): string
    {
        return $this->device;
    }

    public function setDevice(string $device): self
    {
        $this->device = $device;

        return $this;
    }

    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function setMetadata(array $metadata): self
    {
        $this->metadata = $metadata;

        return $this;
    }
}
