<?php

namespace ControleOnline\Integration\Tests\Service\MercadoLivre;

use ControleOnline\Service\MercadoLivre\LabelSpoolGuard;
use PHPUnit\Framework\TestCase;

/** api-platform-integration#607: the same label is never queued twice while one is waiting. */
class LabelSpoolGuardTest extends TestCase
{
    public function testKeyIgnoresOrderAndRepeats(): void
    {
        self::assertSame('ml-labels:3,10,22', LabelSpoolGuard::key([22, 3, 10, 3]));
        self::assertSame('ml-labels:all', LabelSpoolGuard::key(null));
        self::assertSame('ml-labels:all', LabelSpoolGuard::key([]));
    }

    public function testLongOrderListFitsTheFileNameColumn(): void
    {
        // 36 six-digit ids = 261 chars: would overflow File.fileName (varchar 255) and break the flush.
        $ids = range(100000, 100035);
        $key = LabelSpoolGuard::key($ids);
        self::assertLessThanOrEqual(LabelSpoolGuard::MAX_LENGTH, strlen($key));
        self::assertSame('ml-labels:all', $key);
        self::assertTrue(LabelSpoolGuard::overlaps($key, LabelSpoolGuard::key([100035])));
        self::assertTrue(LabelSpoolGuard::overlaps(LabelSpoolGuard::key([999999]), $key));

        $fits = LabelSpoolGuard::key(range(100000, 100034));
        self::assertSame(254, strlen($fits));
        self::assertTrue(LabelSpoolGuard::overlaps($fits, LabelSpoolGuard::key([100034])));
        self::assertFalse(LabelSpoolGuard::overlaps($fits, LabelSpoolGuard::key([100035])));
    }

    public function testSameOrSharedOrdersOverlap(): void
    {
        self::assertTrue(LabelSpoolGuard::overlaps(LabelSpoolGuard::key([5]), LabelSpoolGuard::key([5])));
        self::assertTrue(LabelSpoolGuard::overlaps(LabelSpoolGuard::key([5, 6]), LabelSpoolGuard::key([6, 7])));
        self::assertFalse(LabelSpoolGuard::overlaps(LabelSpoolGuard::key([5]), LabelSpoolGuard::key([6])));
    }

    public function testAllOverlapsAnyLabelRequest(): void
    {
        self::assertTrue(LabelSpoolGuard::overlaps(LabelSpoolGuard::key(null), LabelSpoolGuard::key([9])));
        self::assertTrue(LabelSpoolGuard::overlaps(LabelSpoolGuard::key([9]), LabelSpoolGuard::key(null)));
    }

    public function testOtherSpoolsAreIgnored(): void
    {
        self::assertFalse(LabelSpoolGuard::overlaps('print', LabelSpoolGuard::key(null)));
    }
}
