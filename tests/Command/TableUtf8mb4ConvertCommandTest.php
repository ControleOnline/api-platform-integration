<?php

namespace ControleOnline\Integration\Tests\Command;

use ControleOnline\Command\TableUtf8mb4ConvertCommand;
use PHPUnit\Framework\TestCase;

final class TableUtf8mb4ConvertCommandTest extends TestCase
{
    public function testUtf8CollationsMapToTheirUtf8mb4Twin(): void
    {
        self::assertSame('utf8mb4_unicode_ci', TableUtf8mb4ConvertCommand::utf8mb4Collation('utf8mb3_unicode_ci'));
        self::assertSame('utf8mb4_general_ci', TableUtf8mb4ConvertCommand::utf8mb4Collation('utf8_general_ci'));
        self::assertSame('utf8mb4_bin', TableUtf8mb4ConvertCommand::utf8mb4Collation('utf8mb4_bin'));
        self::assertSame('utf8mb4_unicode_ci', TableUtf8mb4ConvertCommand::utf8mb4Collation('latin1_swedish_ci'));
    }
}
