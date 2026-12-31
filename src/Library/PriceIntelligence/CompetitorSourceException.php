<?php

namespace ControleOnline\Library\PriceIntelligence;

class CompetitorSourceException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $stopRun = false)
    {
        parent::__construct($message);
    }
}
