<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class DemoMoment
{
    public function __construct(
        public \DateTimeImmutable $at,
        public int $order,
        public \Closure $run,
        public string $label,
    ) {
    }
}
