<?php

declare(strict_types=1);

namespace ControleOnline\Service\Shopee;

/**
 * Shopee Brasil commission for CNPJ sellers (api-platform-integration#352): percentage plus a fixed fee per sale,
 * by price tier. Used to refuse a listing whose net would not cover the product cost.
 */
final class ShopeeFees
{
    /** @return array{percent: float, fixed: float} */
    public static function tier(float $price): array
    {
        return match (true) {
            $price < 80.0 => ['percent' => 0.20, 'fixed' => 4.50],
            $price < 100.0 => ['percent' => 0.14, 'fixed' => 16.0],
            $price < 200.0 => ['percent' => 0.14, 'fixed' => 20.0],
            default => ['percent' => 0.14, 'fixed' => 26.0],
        };
    }

    public static function fee(float $price): float
    {
        $tier = self::tier($price);

        return round($price * $tier['percent'] + $tier['fixed'], 2);
    }

    public static function net(float $price): float
    {
        return round($price - self::fee($price), 2);
    }
}
