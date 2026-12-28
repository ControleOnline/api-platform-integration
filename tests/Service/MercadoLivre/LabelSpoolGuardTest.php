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
