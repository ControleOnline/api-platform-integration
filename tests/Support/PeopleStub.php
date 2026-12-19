<?php

declare(strict_types=1);

namespace ControleOnline\Entity;

/**
 * Test-only stand-in loaded ONLY when the real People entity (controleonline/people)
 * is not installed, i.e. in the framework-less "pure services" CI step.
 */
class People
{
    public function __construct(private ?int $id = null)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
