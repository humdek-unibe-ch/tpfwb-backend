<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormWrite;

/**
 * What a form submit did with the record: a new save, or the record a repeated submission key already stored.
 */
final readonly class FormSubmissionOutcome
{
    public function __construct(
        public int|false $recordId,
        public bool $repeated,
    ) {
    }
}
