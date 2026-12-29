<?php

declare(strict_types=1);

namespace ControleOnline\Service\WebhookWorker;

/** Firestore REST typed values <-> PHP values. */
final class FirestoreFields
{
    public static function encode(array $values): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            $fields[(string) $key] = self::encodeValue($value);
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    public static function decode(array $fields): array
    {
        $values = [];
        foreach ($fields as $key => $value) {
            $values[(string) $key] = self::decodeValue(is_array($value) ? $value : []);
        }

        return $values;
    }

    private static function encodeValue(mixed $value): array
    {
        return match (true) {
            null === $value => ['nullValue' => null],
            is_bool($value) => ['booleanValue' => $value],
            is_int($value) => ['integerValue' => (string) $value],
            is_float($value) => ['doubleValue' => $value],
            $value instanceof \DateTimeInterface => ['timestampValue' => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z')],
            is_array($value) && array_is_list($value) && $value !== [] => ['arrayValue' => ['values' => array_map(self::encodeValue(...), $value)]],
            is_array($value) => ['mapValue' => ['fields' => (object) self::encode($value)]],
            default => ['stringValue' => (string) $value],
        };
    }

    private static function decodeValue(array $value): mixed
    {
        return match (true) {
            array_key_exists('stringValue', $value) => (string) $value['stringValue'],
            array_key_exists('integerValue', $value) => (int) $value['integerValue'],
            array_key_exists('doubleValue', $value) => (float) $value['doubleValue'],
            array_key_exists('booleanValue', $value) => (bool) $value['booleanValue'],
            array_key_exists('timestampValue', $value) => (string) $value['timestampValue'],
            array_key_exists('mapValue', $value) => self::decode((array) ($value['mapValue']['fields'] ?? [])),
            array_key_exists('arrayValue', $value) => array_map(static fn ($v): mixed => self::decodeValue((array) $v), (array) ($value['arrayValue']['values'] ?? [])),
            default => null,
        };
    }
}
