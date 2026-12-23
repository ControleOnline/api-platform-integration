<?php

declare(strict_types=1);

namespace ControleOnline\Service\MercadoLivre;

/**
 * Pure rules of the Mercado Livre seller promotions (seller-promotions, api-platform-integration#429, epic #415):
 * normalization of promotions and of the promotions of a listing, reference/credibility prices and validation of
 * the writes (join, leave, manual campaign). Nothing here talks to Mercado Livre.
 *
 * Official docs (developers.mercadolivre.com.br, "Gerenciar promoções", "Campanhas do vendedor", "Desconto individual",
 * "Campanhas tradicionais"): every call carries app_version=v2.
 */
final class MercadoLivrePromotions
{
    public const READ_TYPES = [
        'DEAL', 'MARKETPLACE_CAMPAIGN', 'DOD', 'LIGHTNING', 'VOLUME', 'PRICE_DISCOUNT', 'PRE_NEGOTIATED',
        'SELLER_CAMPAIGN', 'SMART', 'PRICE_MATCHING', 'UNHEALTHY_STOCK', 'SELLER_COUPON_CAMPAIGN',
    ];
    /** Types the seller can join/leave by price through this API; the others depend on Mercado Livre invitations. */
    public const WRITE_TYPES = ['DEAL', 'SELLER_CAMPAIGN', 'PRICE_DISCOUNT'];
    public const MIN_DISCOUNT_PERCENT = 5.0;
    public const MAX_DISCOUNT_PERCENT = 80.0;
    public const MAX_DAYS = 14;
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/';

    public static function validPromotionId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{2,63}$/', $id) === 1;
    }

    public static function validType(string $type): bool
    {
        return in_array($type, self::READ_TYPES, true);
    }

    /** @return list<array<string, mixed>> rows of a list answer ({results: [...]}, or a plain list) */
    public static function rows(?array $body): array
    {
        if ($body === null) {
            return [];
        }
        $rows = array_is_list($body) ? $body : (is_array($body['results'] ?? null) ? $body['results'] : []);

        return array_values(array_filter($rows, 'is_array'));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function normalizePromotion(array $row): array
    {
        return array_filter([
            'id' => self::text($row['id'] ?? null),
            'type' => self::text($row['type'] ?? null),
            'sub_type' => self::text($row['sub_type'] ?? null),
            'status' => self::text($row['status'] ?? null),
            'name' => self::text($row['name'] ?? null),
            'start_date' => self::text($row['start_date'] ?? null),
            'finish_date' => self::text($row['finish_date'] ?? $row['end_date'] ?? null),
            'deadline_date' => self::text($row['deadline_date'] ?? null),
            'benefits' => is_array($row['benefits'] ?? null) ? $row['benefits'] : null,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * One promotion of a listing, with the reference price and the credibility range Mercado Livre sets:
     * original_price (reference), min_discounted_price (deepest discount), max_discounted_price (highest credible
     * price) and suggested_discounted_price.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizeItemPromotion(array $row): array
    {
        $out = self::normalizePromotion($row);
        foreach (['price', 'original_price', 'min_discounted_price', 'max_discounted_price', 'suggested_discounted_price', 'top_price', 'top_deal_price', 'meli_percentage', 'seller_percentage', 'fixed_percentage', 'fixed_amount'] as $key) {
            if (isset($row[$key]) && is_numeric($row[$key])) {
                $out[$key] = (float) $row[$key];
            }
        }
        if (isset($row['ref_id']) && is_string($row['ref_id'])) {
            $out['ref_id'] = $row['ref_id'];
        }
        $out['can_join'] = ($out['status'] ?? null) === 'candidate';
        $out['price_credibility'] = self::credibility($out);

        return $out;
    }

    /**
     * @param array<string, mixed> $entry normalized promotion of a listing
     * @return array<string, mixed>
     */
    public static function credibility(array $entry): array
    {
        $reference = $entry['original_price'] ?? null;
        $min = $entry['min_discounted_price'] ?? null;
        $max = $entry['max_discounted_price'] ?? null;
        $info = [
            'reference_price' => $reference,
            'min_price' => $min,
            'max_credible_price' => $max,
            'suggested_price' => $entry['suggested_discounted_price'] ?? null,
        ];
        $info['has_range'] = $min !== null || $max !== null;
        if ($reference !== null && $reference > 0) {
            if ($min !== null) {
                $info['max_discount_percent'] = round((1 - $min / $reference) * 100, 2);
            }
            if ($max !== null) {
                $info['min_discount_percent'] = round((1 - $max / $reference) * 100, 2);
            }
        }

        return $info;
    }

    /** @param list<array<string, mixed>> $entries */
    public static function find(array $entries, string $type, ?string $promotionId): ?array
    {
        foreach ($entries as $entry) {
            if (($entry['type'] ?? null) !== $type) {
                continue;
            }
            if ($promotionId === null || ($entry['id'] ?? null) === $promotionId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $input promotion_type, promotion_id, deal_price, top_deal_price, start_date, finish_date
     * @param list<array<string, mixed>> $entries promotions of the listing read right before
     * @return array{ok: bool, error?: string, message?: string, request?: array<string, mixed>}
     */
    public static function validateJoin(array $input, array $entries, ?float $itemPrice, \DateTimeImmutable $now): array
    {
        $type = strtoupper(trim((string) ($input['promotion_type'] ?? '')));
        if (!in_array($type, self::WRITE_TYPES, true)) {
            return self::refuse('unsupported_promotion_type', 'promotion_type deve ser DEAL, SELLER_CAMPAIGN ou PRICE_DISCOUNT; os demais tipos dependem de convite do Mercado Livre.');
        }
        $dealPrice = $input['deal_price'] ?? null;
        if (!(is_int($dealPrice) || is_float($dealPrice) || (is_string($dealPrice) && is_numeric($dealPrice))) || !is_finite((float) $dealPrice) || (float) $dealPrice <= 0) {
            return self::refuse('invalid_deal_price', 'deal_price deve ser um número maior que zero.');
        }
        $dealPrice = round((float) $dealPrice, 2);
        $top = $input['top_deal_price'] ?? null;
        if ($top !== null) {
            if (!is_numeric($top) || (float) $top <= 0 || (float) $top >= $dealPrice) {
                return self::refuse('invalid_top_deal_price', 'top_deal_price deve ser maior que zero e menor que deal_price.');
            }
            $top = round((float) $top, 2);
        }

        $request = ['promotion_type' => $type, 'deal_price' => $dealPrice];
        if ($top !== null) {
            $request['top_deal_price'] = $top;
        }

        if ($type === 'PRICE_DISCOUNT') {
            $current = self::find($entries, 'PRICE_DISCOUNT', null);
            if ($current !== null && in_array($current['status'] ?? '', ['started', 'pending', 'sync_requested'], true)) {
                return self::refuse('already_has_discount', 'O anúncio já tem desconto individual; remova-o antes (o Mercado Livre não permite editar).');
            }
            $reference = $current['original_price'] ?? $itemPrice;
            $dates = self::validateDates($input['start_date'] ?? null, $input['finish_date'] ?? null, $now, true);
            if (!$dates['ok']) {
                return $dates;
            }
            $request += ['start_date' => $dates['start_date'], 'finish_date' => $dates['finish_date']];
        } else {
            $promotionId = trim((string) ($input['promotion_id'] ?? ''));
            if (!self::validPromotionId($promotionId)) {
                return self::refuse('invalid_promotion_id', 'promotion_id da campanha é obrigatório.');
            }
            $current = self::find($entries, $type, $promotionId);
            if ($current === null) {
                return self::refuse('not_in_promotion', 'O anúncio não foi convidado/não participa dessa campanha.');
            }
            if (($current['status'] ?? null) !== 'candidate') {
                return self::refuse('not_candidate', 'O anúncio só entra na campanha com status candidate (atual: ' . ($current['status'] ?? 'desconhecido') . ').');
            }
            $reference = $current['original_price'] ?? $itemPrice;
            $request = ['promotion_id' => $promotionId] + $request;
        }

        if ($reference === null || $reference <= 0) {
            return self::refuse('unknown_reference_price', 'Sem preço de referência do anúncio; nada foi enviado.');
        }
        if ($dealPrice >= $reference) {
            return self::refuse('price_not_a_discount', 'deal_price deve ser menor que o preço de referência (' . $reference . ').');
        }
        $percent = (1 - $dealPrice / $reference) * 100;
        if ($percent < self::MIN_DISCOUNT_PERCENT || $percent >= self::MAX_DISCOUNT_PERCENT) {
            return self::refuse('discount_out_of_range', 'O desconto deve ficar entre 5% e 80% (pedido: ' . round($percent, 2) . '%).');
        }
        $min = $current['min_discounted_price'] ?? null;
        $max = $current['max_discounted_price'] ?? null;
        if ($max !== null && $dealPrice > $max) {
            return self::refuse('price_not_credible', 'deal_price acima do maior preço crível (' . $max . ') definido pelo Mercado Livre.');
        }
        if ($min !== null && $dealPrice < $min) {
            return self::refuse('price_below_minimum', 'deal_price abaixo do menor preço permitido (' . $min . ').');
        }

        return ['ok' => true, 'request' => $request, 'discount_percent' => round($percent, 2)];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array{ok: bool, error?: string, message?: string, request?: array<string, mixed>}
     */
    public static function validateLeave(string $type, ?string $promotionId, array $entries): array
    {
        $type = strtoupper(trim($type));
        if (!in_array($type, self::WRITE_TYPES, true)) {
            return self::refuse('unsupported_promotion_type', 'promotion_type deve ser DEAL, SELLER_CAMPAIGN ou PRICE_DISCOUNT.');
        }
        $request = ['promotion_type' => $type];
        if ($type !== 'PRICE_DISCOUNT') {
            $promotionId = trim((string) $promotionId);
            if (!self::validPromotionId($promotionId)) {
                return self::refuse('invalid_promotion_id', 'promotion_id da campanha é obrigatório.');
            }
            $request['promotion_id'] = $promotionId;
        } else {
            $promotionId = null;
        }
        $current = self::find($entries, $type, $promotionId);
        if ($current === null || ($current['status'] ?? null) === 'finished') {
            return self::refuse('not_in_promotion', 'O anúncio não participa dessa promoção; nada foi removido.');
        }

        return ['ok' => true, 'request' => $request];
    }

    /**
     * Manual seller campaign (exception): SELLER_CAMPAIGN / FLEXIBLE_PERCENTAGE, up to 14 days, start not before today.
     *
     * @return array{ok: bool, error?: string, message?: string, request?: array<string, mixed>}
     */
    public static function validateCampaign(string $name, mixed $start, mixed $finish, \DateTimeImmutable $now): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            return self::refuse('invalid_name', 'name é obrigatório (até 100 caracteres).');
        }
        $dates = self::validateDates($start, $finish, $now, false);
        if (!$dates['ok']) {
            return $dates;
        }

        return ['ok' => true, 'request' => [
            'promotion_type' => 'SELLER_CAMPAIGN',
            'name' => $name,
            'sub_type' => 'FLEXIBLE_PERCENTAGE',
            'start_date' => $dates['start_date'],
            'finish_date' => $dates['finish_date'],
        ]];
    }

    /** @return array{ok: bool, error?: string, message?: string, start_date?: string, finish_date?: string} */
    public static function validateDates(mixed $start, mixed $finish, \DateTimeImmutable $now, bool $dayOnly): array
    {
        foreach (['start_date' => $start, 'finish_date' => $finish] as $field => $value) {
            if (!is_string($value) || preg_match(self::DATE_PATTERN, $value) !== 1 || \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $value) === false) {
                return self::refuse('invalid_dates', $field . ' deve estar no formato local AAAA-MM-DDTHH:MM:SS.');
            }
        }
        $startAt = new \DateTimeImmutable((string) $start);
        $finishAt = new \DateTimeImmutable((string) $finish);
        if ($startAt->format('Y-m-d') < $now->format('Y-m-d')) {
            return self::refuse('invalid_dates', 'start_date não pode ser anterior a hoje.');
        }
        if ($finishAt < $startAt) {
            return self::refuse('invalid_dates', 'finish_date não pode ser anterior a start_date.');
        }
        if ($startAt->setTime(0, 0)->diff($finishAt->setTime(0, 0))->days >= self::MAX_DAYS) {
            return self::refuse('period_too_long', 'A duração máxima é de ' . self::MAX_DAYS . ' dias.');
        }

        return ['ok' => true, 'start_date' => (string) $start, 'finish_date' => (string) $finish];
    }

    /** @return array{ok: false, error: string, message: string} */
    private static function refuse(string $error, string $message): array
    {
        return ['ok' => false, 'error' => $error, 'message' => $message];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 200) : null;
    }
}
