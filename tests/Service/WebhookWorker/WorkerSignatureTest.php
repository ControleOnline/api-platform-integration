<?php

declare(strict_types=1);

namespace ControleOnline\Integration\Tests\Service\WebhookWorker;

use ControleOnline\Service\WebhookWorker\WorkerSignature;
use PHPUnit\Framework\TestCase;

/** HMAC worker <-> API and Firebase trigger -> worker (api-community#1086). */
final class WorkerSignatureTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef';

    public function testSignedBodyVerifies(): void
    {
        $h = WorkerSignature::headers(self::SECRET, '{"a":1}', 1_000_000);

        self::assertTrue(WorkerSignature::verify(self::SECRET, $h['X-Worker-Timestamp'], $h['X-Worker-Signature'], '{"a":1}', 1_000_010));
    }

    public function testTamperedBodyWrongSecretOldTimestampAndShortSecretAreRefused(): void
    {
        $h = WorkerSignature::headers(self::SECRET, '{"a":1}', 1_000_000);
        [$ts, $sig] = [$h['X-Worker-Timestamp'], $h['X-Worker-Signature']];

        self::assertFalse(WorkerSignature::verify(self::SECRET, $ts, $sig, '{"a":2}', 1_000_000), 'body changed');
        self::assertFalse(WorkerSignature::verify(strrev(self::SECRET), $ts, $sig, '{"a":1}', 1_000_000), 'other secret');
        self::assertFalse(WorkerSignature::verify(self::SECRET, $ts, $sig, '{"a":1}', 1_000_000 + WorkerSignature::WINDOW + 1), 'replayed later');
        self::assertFalse(WorkerSignature::verify(self::SECRET, '999999', $sig, '{"a":1}', 1_000_000), 'timestamp is signed');
        self::assertFalse(WorkerSignature::verify('short', ...[$ts, 'sha256=' . hash_hmac('sha256', $ts . '.{"a":1}', 'short'), '{"a":1}', 1_000_000]), 'weak secret disables');
        self::assertFalse(WorkerSignature::verify(self::SECRET, '', $sig, '{"a":1}'), 'missing timestamp');
    }
}
