<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Spool;

/** Test-only stand-in of api-platform-common's PrintService (pure CI step, api-platform-integration#594). */
class PrintService
{
    public function createPendingRawSpool(string $printerDeviceId, People $provider, ?string $type = null): Spool
    {
        return new Spool();
    }

    public function fillRawSpool(Spool $spool, People $provider, string $contentBase64): Spool
    {
        return $spool;
    }

    public function failSpool(Spool $spool): Spool
    {
        return $spool;
    }

    public function makePrintDone(Spool $spool): void
    {
    }
}
