<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Moves the process clock and the MySQL session time together, so a demo
 * request and a column default CURRENT_TIMESTAMP land on the same moment.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoClock
{
    private ?\DateTimeImmutable $last = null;

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function moveTo(\DateTimeImmutable $time): void
    {
        if ($this->last instanceof \DateTimeImmutable && $time < $this->last) {
            throw new \LogicException('The demo clock only moves forward.');
        }

        Clock::set(new MockClock($time));
        $this->db->executeStatement('SET SESSION timestamp = ' . $time->getTimestamp());
        $this->last = $time;
    }

    public function back(): void
    {
        Clock::set(new NativeClock());
        $this->db->executeStatement('SET SESSION timestamp = DEFAULT');
        $this->last = null;
    }

    public function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface(Clock::get()->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}
