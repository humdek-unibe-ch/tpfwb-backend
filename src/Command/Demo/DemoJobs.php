<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use App\Entity\ScheduledJobRunnerRun;
use App\Service\Core\ScheduledJobRunnerService;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Replays due jobs up to a limit, skipping paused actions the way the scheduler does.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoJobs
{
    public function __construct(
        private readonly Connection $db,
        private readonly DemoClock $clock,
        private readonly ScheduledJobRunnerService $runner,
    ) {
    }

    public function runUntil(\DateTimeImmutable $limit): void
    {
        while (true) {
            $next = $this->earliest();
            if ($next === null) {
                return;
            }
            if ($next['due'] >= $limit) {
                return;
            }
            $now = $this->clock->now();
            $target = $next['due']->modify('+1 minute');
            if ($target > $limit) {
                $target = $limit;
            }
            if ($target < $now) {
                $target = $now;
            }
            $this->clock->moveTo($target);
            $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, 500, true);
            $still = $this->db->fetchAssociative(
                'SELECT sj.id, sj.date_to_be_executed, st.lookup_code
                 FROM scheduled_jobs sj
                 INNER JOIN lookups st ON st.id = sj.id_job_status
                 WHERE sj.id = ?',
                [$next['id']],
            );
            if (is_array($still) && ($still['lookup_code'] ?? '') === 'queued') {
                $stillDate = $this->stamp($still['date_to_be_executed'] ?? '');
                if ($stillDate === $next['date']) {
                    throw new \RuntimeException('Job ' . $next['id'] . ' was due and did not run.');
                }
            }
        }
    }

    /**
     * @return array{id: int, due: \DateTimeImmutable, date: string}|null
     */
    private function earliest(): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT sj.id,
                    sj.date_to_be_executed,
                    DATE_SUB(sj.date_to_be_executed, INTERVAL COALESCE(su.test_clock_offset_seconds, ru.test_clock_offset_seconds, 0) SECOND) AS due_at
             FROM scheduled_jobs sj
             INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = ? AND st.lookup_code = ?
             LEFT JOIN actions pa ON pa.id = sj.id_actions
             LEFT JOIN users su ON su.id = sj.id_subject_users AND su.is_test = 1
             LEFT JOIN users ru ON ru.id = sj.id_users AND ru.is_test = 1
             WHERE (pa.id IS NULL OR pa.paused_at IS NULL)
             ORDER BY due_at ASC, sj.id ASC
             LIMIT 1',
            ['scheduledJobsStatus', 'queued'],
        );
        if (!is_array($row) || !is_numeric($row['id'] ?? null)) {
            return null;
        }
        $dueRaw = $this->stamp($row['due_at'] ?? $row['date_to_be_executed'] ?? '');
        $date = $this->stamp($row['date_to_be_executed'] ?? $dueRaw);

        return [
            'id' => (int) $row['id'],
            'due' => new \DateTimeImmutable($dueRaw, new \DateTimeZone('UTC')),
            'date' => $date,
        ];
    }

    private function stamp(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return is_string($value) ? $value : '';
    }
}
