<?php

namespace ControleOnline\Service\ComprasParaguai;

use ControleOnline\Entity\People;
use ControleOnline\Service\ConfigService;

/** Per-company settings of the Compras Paraguai quotes (api-platform-integration#576). */
class ComprasParaguaiSettings
{
    public const CONFIG = 'comprasparaguai-quotes';

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /** @return array<string, mixed> {"enabled": bool, "categories": [slug], "interval_days": int, "max_pages": int} */
    public function get(People $company): array
    {
        $value = $this->configService->getConfig($company, self::CONFIG, true);

        return is_array($value) ? $value : [];
    }
}
