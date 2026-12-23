<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Repository\ScheduledJobRepository;
use App\Service\Auth\UserContextService;
use App\Service\Security\DataAccessSecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may see a scheduled job (D352, F747). The person of a job is its subject, else its user. Staff see jobs about
 * people they may read; a job with no person is for the superuser only. A test user follows the same rule.
 */
final class AdminScheduledJobAccess
{
    public function __construct(
        private readonly UserContextService $userContext,
        private readonly DataAccessSecurityService $dataAccess,
        private readonly ScheduledJobRepository $jobs,
    ) {
    }

    /**
     * User ids the caller may see jobs about. Null means everything (the superuser).
     *
     * @return list<int>|null
     */
    public function visibleUserIds(): ?array
    {
        $callerId = $this->callerId();
        if ($callerId === null) {
            return [];
        }
        if ($this->dataAccess->userIsSuperuser($callerId)) {
            return null;
        }

        return $this->jobs->accessibleUserIds($callerId);
    }

    /**
     * @throws ServiceException 404 `scheduled_job_not_found` when the job is missing or the caller may not see it
     */
    public function assertVisible(int $jobId): void
    {
        $visible = $this->visibleUserIds();
        if ($visible === null) {
            if ($this->jobs->find($jobId) === null) {
                throw ServiceException::withText('scheduled_job_not_found', 'Scheduled job not found', Response::HTTP_NOT_FOUND);
            }

            return;
        }

        $person = $this->jobs->personOfJob($jobId);
        if ($person === null || !in_array($person, $visible, true)) {
            throw ServiceException::withText('scheduled_job_not_found', 'Scheduled job not found', Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * The cache-key part of a list limited to these people. It names the people, not the caller: a group or role
     * change gives another key at once, so a cached list never outlives the access it was built with (rule 3.8).
     *
     * @param list<int>|null $visibleUserIds the answer of {@see self::visibleUserIds()}
     */
    public function cacheScope(?array $visibleUserIds): string
    {
        if ($visibleUserIds === null) {
            return 'all';
        }
        sort($visibleUserIds);

        return 'p' . hash('sha256', implode(',', $visibleUserIds));
    }

    public function isSuperuser(): bool
    {
        $callerId = $this->callerId();

        return $callerId !== null && $this->dataAccess->userIsSuperuser($callerId);
    }

    private function callerId(): ?int
    {
        $userId = $this->userContext->getCurrentUser()?->getId();

        return $userId !== null && $userId > 0 ? $userId : null;
    }
}
