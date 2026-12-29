<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\IntegrationPureHelpers;
use PHPUnit\Framework\TestCase;

class ManagerPushRulesTest extends TestCase
{
    public function testAndroidAndWebTokensAreTargets(): void
    {
        self::assertSame([
            ['token' => 'a', 'platform' => 'android', 'peopleId' => 7],
            ['token' => 'w', 'platform' => 'web', 'peopleId' => 0],
        ], IntegrationPureHelpers::managerPushEntries(['pushTokens' => ['manager' => [
            'android' => ['deviceToken' => 'a', 'peopleId' => '7'],
            'web' => ['deviceToken' => 'w'],
        ]]]));
        self::assertSame([], IntegrationPureHelpers::managerPushEntries(['pushTokens' => ['admin' => ['web' => ['deviceToken' => 'x']]]]));
        self::assertSame([], IntegrationPureHelpers::managerPushEntries(null));
    }

    public function testNewOrderPushIsOnUnlessTheCompanyTurnsItOff(): void
    {
        foreach ([null, '', '1', 'true', '"1"'] as $on) {
            self::assertTrue(IntegrationPureHelpers::isNewOrderPushEnabled($on), var_export($on, true));
        }
        foreach (['0', 'false', '"0"', 'OFF', 'no'] as $off) {
            self::assertFalse(IntegrationPureHelpers::isNewOrderPushEnabled($off), var_export($off, true));
        }
    }
}
