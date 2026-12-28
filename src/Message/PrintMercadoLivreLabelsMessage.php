<?php

namespace ControleOnline\Message;

/**
 * "Imprimir" / "Imprimir todas" on a printing device (api-platform-integration#594): the request only carries
 * ids and is answered at once; the worker builds every label and queues one spool job per label. Each spool
 * wakes the printing device by Firebase (print.spool) as soon as it is ready.
 */
class PrintMercadoLivreLabelsMessage
{
    /** @param list<int>|null $orderIds null = every pending label */
    public function __construct(
        public int $providerId,
        public ?array $orderIds,
        public bool $onlyUnprinted,
        public string $device,
        public ?int $printedById = null,
        /** Pending spool created with the request (#594); null for messages queued before it existed. */
        public ?int $spoolId = null,
    ) {}
}
