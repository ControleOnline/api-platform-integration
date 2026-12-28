<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreProductMergeService;
use PHPUnit\Framework\TestCase;

/** Operator groups for merge-duplicates --group. */
class MergeForcedGroupsTest extends TestCase
{
    public function testKeepsOnlyLinkedProductsAndDropsSingletons(): void
    {
        $groups = [[2224, 2400], [2156, 9999], [2403, 2403, 2156]];
        self::assertSame(
            ['group:0' => [2224, 2400], 'group:2' => [2403, 2156]],
            MercadoLivreProductMergeService::forcedGroupKeys($groups, [2156, 2224, 2400, 2403])
        );
    }

    public function testNoGroupsGiveNothing(): void
    {
        self::assertSame([], MercadoLivreProductMergeService::forcedGroupKeys([], [1, 2]));
    }
}
