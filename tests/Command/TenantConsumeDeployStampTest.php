<?php

namespace ControleOnline\Integration\Tests\Command;

use ControleOnline\Command\TenantConsumeCommand;
use PHPUnit\Framework\TestCase;

final class TenantConsumeDeployStampTest extends TestCase
{
    public function testStampChangesWhenComposerInstallsAgain(): void
    {
        $vendor = sys_get_temp_dir() . '/stamp-' . bin2hex(random_bytes(4));
        mkdir($vendor . '/composer', 0777, true);
        self::assertNull(TenantConsumeCommand::deployStamp($vendor));

        file_put_contents($vendor . '/composer/installed.json', '{"packages":[]}');
        touch($vendor . '/composer/installed.json', 1000);
        $before = TenantConsumeCommand::deployStamp($vendor);
        self::assertSame($before, TenantConsumeCommand::deployStamp($vendor));

        file_put_contents($vendor . '/composer/installed.json', '{"packages":[1]}');
        touch($vendor . '/composer/installed.json', 2000);
        self::assertNotSame($before, TenantConsumeCommand::deployStamp($vendor));

        unlink($vendor . '/composer/installed.json');
        rmdir($vendor . '/composer');
        rmdir($vendor);
    }
}
