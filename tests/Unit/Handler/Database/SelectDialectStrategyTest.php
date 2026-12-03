<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Unit\Handler\Database;

use JardisAdapter\Cache\Data\DatabaseDialect;
use JardisAdapter\Cache\Data\DialectCapabilities;
use JardisAdapter\Cache\Handler\Database\SelectDialectStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SelectDialectStrategyTest extends TestCase
{
    /**
     * @return array<string, array{0: DatabaseDialect, 1: bool}>
     */
    public static function nulByteAcceptance(): array
    {
        return [
            'pgsql rejects' => [DatabaseDialect::Pgsql, false],
            'mysql accepts' => [DatabaseDialect::Mysql, true],
            'sqlite accepts' => [DatabaseDialect::Sqlite, true],
        ];
    }

    #[DataProvider('nulByteAcceptance')]
    public function testValueWithNulByteIsAcceptedPerDialect(DatabaseDialect $dialect, bool $expected): void
    {
        $capabilities = $this->select($dialect);

        $this->assertSame($expected, ($capabilities->accepts)("a\0b"));
    }

    public function testEveryDialectAcceptsValueWithoutNulByte(): void
    {
        foreach (DatabaseDialect::cases() as $dialect) {
            $this->assertTrue(($this->select($dialect)->accepts)('{"a":1}'), $dialect->value);
        }
    }

    private function select(DatabaseDialect $dialect): DialectCapabilities
    {
        return (new SelectDialectStrategy('cache', 'cache_key', 'cache_value', 'expires_at'))($dialect);
    }
}
