<?php

/*
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
*/

declare(strict_types=1);

namespace App\Tests\Unit\Util;

use App\Util\SpreadsheetText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpreadsheetTextTest extends TestCase
{
    #[DataProvider('cells')]
    public function testACellNeverStartsAFormula(string $value, string $expected): void
    {
        self::assertSame($expected, SpreadsheetText::safe($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cells(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'text' => ['hello', 'hello'];
        yield 'negative number' => ['-5', '-5'];
        yield 'signed decimal' => ['+3.2', '+3.2'];
        yield 'formula' => ['=1+1', "'=1+1"];
        yield 'minus formula' => ['-1+1', "'-1+1"];
        yield 'at' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'tab' => ["\t=1", "'\t=1"];
        yield 'line feed' => ["\n=1", "'\n=1"];
        yield 'carriage return' => ["\r=1", "'\r=1"];
    }
}
