<?php

declare(strict_types=1);

namespace ControleOnline\Entity;

/** Test-only stand-in, loaded only when api-platform-common is not installed (pure CI step). */
class Spool
{
    public function __construct(private ?int $id = null)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
