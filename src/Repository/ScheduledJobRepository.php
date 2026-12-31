<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\ScheduledJob;
use App\Repository\RoleDataAccessRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends ServiceEntityRepository<ScheduledJob>
 */
class ScheduledJobRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly RoleDataAccessRepository $roleAccess,
    ) {
        parent::__construct($registry, ScheduledJob::class);
    }

    /**
     * The person a job is about: its subject, else its user. Null when the job names nobody.
     */
    public function personOfJob(int $jobId): ?int
    {
        $raw = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COALESCE(id_subject_users, id_users) FROM scheduled_jobs WHERE id = :id',
            ['id' => $jobId],
        );
        if ($raw === false || $raw === null || !is_numeric($raw)) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * The users a caller may read, from {@see RoleDataAccessRepository::accessibleUserIdsQuery()}.
     *
     * @return list<int>
     */
    public function accessibleUserIds(int $callerId): array
    {
        $fragment = $this->roleAccess->accessibleUserIdsQuery($callerId);
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn($fragment['sql'], $fragment['params']);
        $out = [];
        foreach ($ids as $id) {
            if (is_numeric($id)) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * Create query builder for scheduled jobs with joins
     *
     * @return QueryBuilder
     *   A base query builder with status, type, user, action, and reminder joins.
     */
    public function createScheduledJobsQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('sj')
            ->leftJoin('sj.status', 'status')
            ->leftJoin('sj.jobType', 'jobType')
            ->leftJoin('sj.user', 'user')
            ->leftJoin('sj.action', 'action')
            ->leftJoin('sj.reminderMetadata', 'reminderMetadata');
    }

    /**
     * Find scheduled job by ID with all related data
     *
     * @param int $id
     *   The scheduled job id.
     *
     * @return ScheduledJob|null
     *   The matching scheduled job or `null`.
     */
    public function findScheduledJobById(int $id): ?ScheduledJob
    {
        /** @var ScheduledJob|null $result */
        $result = $this->createScheduledJobsQueryBuilder()
            ->andWhere('sj.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        return $result;
    }

    /**
     * Scheduled-job status breakdown for the admin stats tiles.
     * `total` is the count of matching jobs; the per-status counts are independent
     * (deleted jobs still count toward total), so they are not required to sum to `total`.
     *
     * @param list<int>|null $visibleUserIds null = every job (the superuser); else jobs whose person is in the list
     *
     * @return array{total: int, queued: int, done: int, failed: int, deleted: int}
     */
    public function getStatusStats(?array $visibleUserIds = null): array
    {
        $qb = $this->createQueryBuilder('sj')
            ->select('status.lookupCode AS code', 'COUNT(sj.id) AS cnt')
            ->leftJoin('sj.status', 'status')
            ->leftJoin('sj.subjectUser', 'subjectUser')
            ->leftJoin('sj.user', 'user')
            ->groupBy('status.lookupCode');
        if ($visibleUserIds !== null) {
            if ($visibleUserIds === []) {
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere('(sj.subjectUser IN (:visible) OR (sj.subjectUser IS NULL AND sj.user IN (:visible)))')
                    ->setParameter('visible', $visibleUserIds);
            }
        }

        /** @var list<array{code: string|null, cnt: int|string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        $stats = ['total' => 0, 'queued' => 0, 'done' => 0, 'failed' => 0, 'deleted' => 0];

        foreach ($rows as $row) {
            $count = (int) $row['cnt'];
            $stats['total'] += $count;

            $code = $row['code'];
            if (is_string($code) && array_key_exists($code, $stats)) {
                $stats[$code] = $count;
            }
        }

        return $stats;
    }

    /**
     * Jobs due and executed on a UTC day. Test participants are counted apart.
     *
     * @param list<int>|null $visibleUserIds null = every job
     *
     * @return array{by_status: array<string, int>, test_due: int, executed: int}
     */
    public function countForDay(string $from, string $to, ?array $visibleUserIds = null): array
    {
        if ($visibleUserIds === []) {
            return ['by_status' => [], 'test_due' => 0, 'executed' => 0];
        }

        $connection = $this->getEntityManager()->getConnection();
        $visibleSql = '';
        $params = ['from' => $from, 'to' => $to];
        $types = [];
        if ($visibleUserIds !== null) {
            $visibleSql = ' AND p.id IN (:visible)';
            $params['visible'] = $visibleUserIds;
            $types['visible'] = ArrayParameterType::INTEGER;
        }

        /** @var list<array<string, mixed>> $dueRows */
        $dueRows = $connection->fetchAllAssociative(
            'SELECT l.lookup_code AS status, COALESCE(p.is_test, 0) AS is_test, COUNT(*) AS jobs
             FROM scheduled_jobs sj
             INNER JOIN lookups l ON l.id = sj.id_job_status
             LEFT JOIN users p ON p.id = COALESCE(sj.id_subject_users, sj.id_users)
             WHERE sj.date_to_be_executed BETWEEN :from AND :to' . $visibleSql . '
             GROUP BY l.lookup_code, COALESCE(p.is_test, 0)',
            $params,
            $types,
        );

        $byStatus = [];
        $testDue = 0;
        foreach ($dueRows as $row) {
            $jobs = is_numeric($row['jobs'] ?? null) ? (int) $row['jobs'] : 0;
            $isTest = is_numeric($row['is_test'] ?? null) ? (int) $row['is_test'] : 0;
            if ($isTest === 1) {
                $testDue += $jobs;
                continue;
            }
            $status = is_string($row['status'] ?? null) ? $row['status'] : '';
            $byStatus[$status] = ($byStatus[$status] ?? 0) + $jobs;
        }

        $executedParams = $params;
        // Same code as LookupService::SCHEDULED_JOBS_STATUS_DONE; a repository must not import a service (rule 1.4b).
        $executedParams['done'] = 'done';
        $executed = $connection->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs sj
             INNER JOIN lookups l ON l.id = sj.id_job_status
             LEFT JOIN users p ON p.id = COALESCE(sj.id_subject_users, sj.id_users)
             WHERE l.lookup_code = :done AND sj.date_executed BETWEEN :from AND :to
               AND COALESCE(p.is_test, 0) = 0' . $visibleSql,
            $executedParams,
            $types,
        );

        return [
            'by_status' => $byStatus,
            'test_due' => $testDue,
            'executed' => is_numeric($executed) ? (int) $executed : 0,
        ];
    }

    /**
     * Find queued jobs created by one action, optionally for one user.
     *
     * @param int $actionId
     *   The source action id.
     * @param int|null $userId
     *   Optional user restriction.
     *
     * @return ScheduledJob[]
     */
    public function findQueuedJobsForAction(int $actionId, ?int $userId = null): array
    {
        $qb = $this->createScheduledJobsQueryBuilder()
            ->andWhere('action.id = :actionId')
            ->andWhere('status.lookupCode = :status')
            ->setParameter('actionId', $actionId)
            ->setParameter('status', 'queued');

        if ($userId !== null) {
            $qb->andWhere('user.id = :userId')
                ->setParameter('userId', $userId);
        }

        /** @var list<ScheduledJob> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Find queued jobs created by one action for one source data row.
     *
     * @param int $actionId
     *   The source action id.
     * @param int $rowId
     *   The source data-row id.
     *
     * @return ScheduledJob[]
     */
    public function findQueuedJobsForActionAndRow(int $actionId, int $rowId): array
    {
        /** @var list<ScheduledJob> $result */
        $result = $this->createScheduledJobsQueryBuilder()
            ->andWhere('action.id = :actionId')
            ->andWhere('IDENTITY(sj.dataRow) = :rowId')
            ->andWhere('status.lookupCode = :status')
            ->setParameter('actionId', $actionId)
            ->setParameter('rowId', $rowId)
            ->setParameter('status', 'queued')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Find the queued jobs one action planned about one participant: the jobs whose subject is that user, or, when a job
     * has no subject, whose recipient is.
     *
     * @return ScheduledJob[]
     */
    public function findQueuedJobsForActionAndSubject(int $actionId, int $userId): array
    {
        /** @var list<ScheduledJob> $result */
        $result = $this->createScheduledJobsQueryBuilder()
            ->andWhere('action.id = :actionId')
            ->andWhere('status.lookupCode = :status')
            ->andWhere('(IDENTITY(sj.subjectUser) = :userId OR (sj.subjectUser IS NULL AND user.id = :userId))')
            ->setParameter('actionId', $actionId)
            ->setParameter('userId', $userId)
            ->setParameter('status', 'queued')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Find queued jobs linked to one source data row.
     *
     * @param int $rowId
     *   The source data-row id.
     *
     * @return ScheduledJob[]
     */
    public function findQueuedJobsForRow(int $rowId): array
    {
        /** @var list<ScheduledJob> $result */
        $result = $this->createScheduledJobsQueryBuilder()
            ->andWhere('IDENTITY(sj.dataRow) = :rowId')
            ->andWhere('status.lookupCode = :status')
            ->setParameter('rowId', $rowId)
            ->setParameter('status', 'queued')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Find queued future jobs for a user (used for timezone recalculation).
     *
     * Only `queued` jobs whose execution time is still in the future are
     * returned; already due, running, or terminal jobs are excluded.
     *
     * @param int $userId
     *   The user whose queued future jobs should be returned.
     * @param \DateTimeInterface $now
     *   The current UTC time.
     *
     * @return ScheduledJob[]
     */
    public function findQueuedFutureJobsForUser(int $userId, \DateTimeInterface $now): array
    {
        /** @var list<ScheduledJob> $result */
        $result = $this->createScheduledJobsQueryBuilder()
            ->andWhere('user.id = :userId')
            ->andWhere('status.lookupCode = :status')
            ->andWhere('sj.dateToBeExecuted > :now')
            ->setParameter('userId', $userId)
            ->setParameter('status', 'queued')
            ->setParameter('now', $now)
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * The jobs the runner may start at `:now`: queued, their time reached on the clock that belongs to them, and not
     * held back by a pause.
     *
     * The clock of a job is the clock of the person it is about (contract C11): a test participant whose clock was moved
     * forward by `test_clock_offset_seconds` sees every job of theirs, and every job made about them, `offset` seconds
     * earlier than the rest. A job of an action that is paused stays queued (contract C5, step 9).
     */
    private const DUE_FROM_SQL = "
        FROM scheduled_jobs sj
        INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = 'scheduledJobsStatus' AND st.lookup_code = 'queued'
        LEFT JOIN actions pa ON pa.id = sj.id_actions
        LEFT JOIN users su ON su.id = sj.id_subject_users AND su.is_test = 1
        LEFT JOIN users ru ON ru.id = sj.id_users AND ru.is_test = 1
        WHERE sj.date_to_be_executed <= DATE_ADD(:now, INTERVAL COALESCE(su.test_clock_offset_seconds, ru.test_clock_offset_seconds, 0) SECOND)
          AND (pa.id IS NULL OR pa.paused_at IS NULL)";

    /**
     * The ids of the jobs one planning job created that are due at `:now` (the ones an interactive request runs right
     * away). A job of a plugin type is left out: the wake signal lets the scheduler start it with its own time limit (C22).
     *
     * @return list<int>
     */
    public function findDueJobIdsOfPlan(int $planJobId, \DateTimeInterface $now): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT sj.id ' . self::DUE_FROM_SQL . '
          AND sj.id_action_trigger_logs IN (SELECT atl.id FROM action_trigger_logs atl WHERE atl.id_scheduled_jobs = :plan)
          AND sj.id_job_types IN (SELECT jt.id FROM lookups jt WHERE jt.id_plugins IS NULL)
        ORDER BY sj.date_to_be_executed ASC, sj.id ASC',
            [
                'now' => \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'plan' => $planJobId,
            ],
        );

        return $this->intIds($ids);
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<int>
     */
    private function intIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_numeric($value)) {
                $ids[] = (int) $value;
            }
        }

        return $ids;
    }

    /**
     * Count due queued jobs (execution time now or in the past on the job's own clock, action not paused).
     *
     * @param \DateTimeInterface $now
     *   The current UTC time.
     */
    public function countDueQueuedJobs(\DateTimeInterface $now): int
    {
        $count = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(sj.id) ' . self::DUE_FROM_SQL,
            ['now' => \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Find due queued jobs with a DB-level limit, oldest first.
     *
     * @param \DateTimeInterface $now
     *   The current UTC time.
     * @param int $limit
     *   The maximum number of jobs to return.
     *
     * @return ScheduledJob[]
     */
    public function findDueQueuedJobs(\DateTimeInterface $now, int $limit): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT sj.id ' . self::DUE_FROM_SQL . ' ORDER BY sj.date_to_be_executed ASC, sj.id ASC LIMIT ' . max(1, $limit),
            ['now' => \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
        if ($ids === []) {
            return [];
        }
        $ids = $this->intIds($ids);

        /** @var list<ScheduledJob> $found */
        $found = $this->createScheduledJobsQueryBuilder()
            ->andWhere('sj.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
        $byId = [];
        foreach ($found as $job) {
            $byId[(int) $job->getId()] = $job;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    /**
     * Count jobs currently in the `running` state.
     */
    public function countRunningJobs(): int
    {
        return (int) $this->createQueryBuilder('sj')
            ->select('COUNT(sj.id)')
            ->leftJoin('sj.status', 'status')
            ->andWhere('status.lookupCode = :status')
            ->setParameter('status', 'running')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Find running jobs whose start time is older than the stale threshold.
     *
     * @param \DateTimeInterface $threshold
     *   Jobs started at or before this UTC instant are considered stale.
     *
     * @return ScheduledJob[]
     */
    public function findStaleRunningJobs(\DateTimeInterface $threshold): array
    {
        /** @var list<ScheduledJob> $result */
        $result = $this->createScheduledJobsQueryBuilder()
            ->andWhere('status.lookupCode = :status')
            ->andWhere('sj.dateStarted IS NOT NULL')
            ->andWhere('sj.dateStarted <= :threshold')
            ->setParameter('status', 'running')
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * The running jobs that were started at or before the threshold and have not finished, with their type (C18). The
     * planning job is left out: it commits its claim, its plan and its end together, so a `running` row of that type cannot
     * outlive a process.
     *
     * @param string $excludedTypeCode the job type (lookup code) left out: the planning job, named by the caller
     * @return list<array{id: int, type: string}>
     */
    public function findStaleRunningRows(\DateTimeInterface $threshold, string $excludedTypeCode): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT sj.id AS id, jt.lookup_code AS type
               FROM scheduled_jobs sj
         INNER JOIN lookups js ON js.id = sj.id_job_status
         INNER JOIN lookups jt ON jt.id = sj.id_job_types
              WHERE js.type_code = 'scheduledJobsStatus' AND js.lookup_code = 'running'
                AND jt.lookup_code <> :plan
                AND sj.date_started IS NOT NULL
                AND sj.date_started <= :threshold
           ORDER BY sj.id ASC",
            [
                'plan' => $excludedTypeCode,
                'threshold' => \DateTimeImmutable::createFromInterface($threshold)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            if (is_numeric($row['id'] ?? null) && is_string($row['type'] ?? null)) {
                $result[] = ['id' => (int) $row['id'], 'type' => $row['type']];
            }
        }

        return $result;
    }

    /**
     * Atomically claim a queued job for execution.
     *
     * Transitions the job from `queued` to `running` in a single UPDATE guarded
     * by the current status, so overlapping runners cannot both execute it.
     *
     * @param int $jobId
     *   The job to claim.
     * @param \DateTimeInterface $startedAt
     *   The execution start time recorded on the job.
     *
     * @return bool
     *   `true` when this caller won the claim; `false` when another caller did.
     */
    public function claimQueuedJobForExecution(int $jobId, \DateTimeInterface $startedAt): bool
    {
        $em = $this->getEntityManager();

        $queuedStatusId = (int) $em->createQuery(
            'SELECT l.id FROM App\\Entity\\Lookup l WHERE l.typeCode = :type AND l.lookupCode = :code'
        )->setParameter('type', 'scheduledJobsStatus')->setParameter('code', 'queued')->getSingleScalarResult();

        $runningStatusId = (int) $em->createQuery(
            'SELECT l.id FROM App\\Entity\\Lookup l WHERE l.typeCode = :type AND l.lookupCode = :code'
        )->setParameter('type', 'scheduledJobsStatus')->setParameter('code', 'running')->getSingleScalarResult();

        $affected = $em->createQuery(
            'UPDATE App\\Entity\\ScheduledJob j
                SET j.status = :running, j.dateStarted = :startedAt
              WHERE j.id = :id AND IDENTITY(j.status) = :queued'
        )
            ->setParameter('running', $runningStatusId)
            ->setParameter('startedAt', $startedAt)
            ->setParameter('id', $jobId)
            ->setParameter('queued', $queuedStatusId)
            ->execute();

        return $affected === 1;
    }

    /**
     * Mark a job as failed when it has not reached an end state: it is still `queued` or `running`.
     *
     * Used by the runner for a job whose child process was stopped after its timeout (contract C22):
     * the child's transaction, the claim included, was rolled back with it, so the job reads as
     * queued again. The single UPDATE is guarded by the current status, so a job that is over
     * (done, failed, skipped, cancelled, deleted) is never changed.
     *
     * @param int $jobId
     *   The job to mark.
     * @param \DateTimeInterface $at
     *   The end time recorded on the job.
     *
     * @return bool
     *   `true` when this call changed the job.
     */
    public function markFailedIfPending(int $jobId, \DateTimeInterface $at): bool
    {
        $em = $this->getEntityManager();

        $statusIds = [];
        foreach (['queued', 'running', 'failed'] as $code) {
            $statusIds[$code] = (int) $em->createQuery(
                'SELECT l.id FROM App\\Entity\\Lookup l WHERE l.typeCode = :type AND l.lookupCode = :code'
            )->setParameter('type', 'scheduledJobsStatus')->setParameter('code', $code)->getSingleScalarResult();
        }

        $affected = $em->createQuery(
            'UPDATE App\\Entity\\ScheduledJob j
                SET j.status = :failed, j.dateExecuted = :at
              WHERE j.id = :id AND IDENTITY(j.status) IN (:pending)'
        )
            ->setParameter('failed', $statusIds['failed'])
            ->setParameter('at', $at)
            ->setParameter('id', $jobId)
            ->setParameter('pending', [$statusIds['queued'], $statusIds['running']])
            ->execute();

        return $affected === 1;
    }

    /**
     * The queued recurring jobs of the given job types (contract C25): every queued job whose
     * config holds a `recurring` entry name.
     *
     * @param list<string> $jobTypeCodes
     *   Codes of the `jobTypes` lookup, usually the job types of one plugin.
     *
     * @return list<array{id: int, job_type: string, recurring: string, date_to_be_executed: string}>
     *   Earliest first; the due time is the stored UTC `Y-m-d H:i:s` text.
     */
    public function findQueuedRecurringJobs(array $jobTypeCodes): array
    {
        if ($jobTypeCodes === []) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT sj.id AS id,
                    jt.lookup_code AS job_type,
                    JSON_UNQUOTE(JSON_EXTRACT(sj.config, '$.recurring')) AS recurring,
                    sj.date_to_be_executed AS date_to_be_executed
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = 'jobTypes'
         INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = 'scheduledJobsStatus' AND st.lookup_code = 'queued'
              WHERE jt.lookup_code IN (:codes)
                AND JSON_EXTRACT(sj.config, '$.recurring') IS NOT NULL
           ORDER BY sj.date_to_be_executed ASC, sj.id ASC",
            ['codes' => $jobTypeCodes],
            ['codes' => ArrayParameterType::STRING]
        );

        $jobs = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $type = $row['job_type'] ?? null;
            $name = $row['recurring'] ?? null;
            $due = $row['date_to_be_executed'] ?? null;
            if (is_numeric($id) && is_string($type) && is_string($name) && is_string($due)) {
                $jobs[] = ['id' => (int) $id, 'job_type' => $type, 'recurring' => $name, 'date_to_be_executed' => $due];
            }
        }

        return $jobs;
    }

    /**
     * Physically remove queued jobs by id. Only jobs that are still `queued` are removed.
     *
     * @param list<int> $jobIds
     *
     * @return int how many jobs were removed
     */
    public function deleteQueuedJobs(array $jobIds): int
    {
        if ($jobIds === []) {
            return 0;
        }

        $removed = $this->getEntityManager()->getConnection()->executeStatement(
            "DELETE sj FROM scheduled_jobs sj
         INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = 'scheduledJobsStatus' AND st.lookup_code = 'queued'
              WHERE sj.id IN (:ids)",
            ['ids' => $jobIds],
            ['ids' => ArrayParameterType::INTEGER]
        );

        return is_int($removed) ? $removed : (int) $removed;
    }

    /**
     * Find queued reminder jobs that should be cleared when a form is completed.
     *
     * @param int $userId
     *   The user who owns the reminder jobs.
     * @param int $reminderTableId
     *   The reminder target data-table id.
     *
     * @return ScheduledJob[]
     */
    public function findQueuedReminderJobsForUserAndTable(int $userId, int $reminderTableId, \DateTimeImmutable $now): array
    {
        /** @var list<ScheduledJob> $result */
        $result = $this->createScheduledJobsQueryBuilder()
            ->andWhere('user.id = :userId')
            ->andWhere('IDENTITY(reminderMetadata.reminderDataTable) = :reminderTableId')
            ->andWhere('status.lookupCode = :status')
            ->andWhere('(reminderMetadata.sessionEndDate IS NULL OR :now BETWEEN reminderMetadata.sessionStartDate AND reminderMetadata.sessionEndDate)')
            ->setParameter('userId', $userId)
            ->setParameter('reminderTableId', $reminderTableId)
            ->setParameter('status', 'queued')
            ->setParameter('now', $now)
            ->getQuery()
            ->getResult();

        return $result;
    }
}
