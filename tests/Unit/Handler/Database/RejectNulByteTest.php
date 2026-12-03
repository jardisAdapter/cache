<?php

declare(strict_types=1);

namespace JardisAdapter\Cache\Tests\Unit\Handler\Database;

use JardisAdapter\Cache\Handler\Database\RejectNulByte;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RejectNulByteTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function valuesWithNulByte(): array
    {
        return [
            'serialized string with NUL' => [serialize(['text' => "a\0b", 'number' => INF])],
            'NUL only' => ["\0"],
            'NUL at the start' => ["\0abc"],
            'NUL at the end' => ["abc\0"],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function valuesWithoutNulByte(): array
    {
        return [
            'empty' => [''],
            'JSON with escaped NUL' => [json_encode("a\0b", JSON_THROW_ON_ERROR)],
            'serialized without NUL' => [serialize(['number' => INF])],
            'multibyte text' => ['Grüße 0'],
        ];
    }

    #[DataProvider('valuesWithNulByte')]
    public function testValueWithNulByteIsNotAcceptable(string $encodedValue): void
    {
        $this->assertFalse((new RejectNulByte())($encodedValue));
    }

    #[DataProvider('valuesWithoutNulByte')]
    public function testValueWithoutNulByteIsAcceptable(string $encodedValue): void
    {
        $this->assertTrue((new RejectNulByte())($encodedValue));
    }
}
