<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS;

use App\Exception\ServiceException;
use App\Service\CMS\FormFileValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Visitor file refusals are keyed system texts (F616).
 */
final class FormFileValidatorTextTest extends TestCase
{
    public function testTooLargeIsKeyed(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_ffv_');
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, 26 * 1024 * 1024);
        fclose($handle);
        $file = new UploadedFile($path, 'qa.txt', null, null, true);

        try {
            (new FormFileValidator())->validateFile($file);
            self::fail('A file over the size limit is refused.');
        } catch (ServiceException $e) {
            self::assertSame('file_too_large', $e->getMessage());
            self::assertSame('server.file.too_large', $e->getMessageKey());
            self::assertSame(['max' => '25'], $e->getMessageParams());
        } finally {
            @unlink($path);
        }
    }

    public function testTypeNotAllowedIsKeyed(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_ffv_');
        file_put_contents($path, 'qa');
        $file = new UploadedFile($path, 'qa.exe', null, null, true);

        try {
            (new FormFileValidator())->validateFile($file);
            self::fail('A file of a type that is not allowed is refused.');
        } catch (ServiceException $e) {
            self::assertSame('file_type_not_allowed', $e->getMessage());
            self::assertSame('server.file.type_not_allowed', $e->getMessageKey());
        } finally {
            @unlink($path);
        }
    }
}
