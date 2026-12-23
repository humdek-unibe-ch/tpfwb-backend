<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Schema;

use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * The audit entity schema accepts a missing HTTP method and still refuses an unknown one (F81).
 */
final class DataAccessAuditSchemaTest extends TestCase
{
    public function testTheAuditEntityAcceptsARequestWithoutAMethod(): void
    {
        $path = dirname(__DIR__, 3) . '/config/schemas/api/v1/entities/dataAccessAuditEntity.json';
        $schema = json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($schema);
        self::assertIsObject($schema->properties ?? null);
        $httpMethod = $schema->properties->httpMethod ?? null;
        self::assertIsObject($httpMethod);

        self::assertTrue($this->isValid(null, $httpMethod), 'null is a request without a method.');
        self::assertTrue($this->isValid('GET', $httpMethod), 'GET is a known method.');
        self::assertFalse($this->isValid('FOO', $httpMethod), 'FOO is not a known method.');
    }

    private function isValid(mixed $value, object $schema): bool
    {
        $validator = new Validator();
        $validator->validate($value, $schema);

        return $validator->isValid();
    }
}
