<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormWrite;

use App\Exception\ServiceException;
use App\Repository\DataRowRepository;
use App\Service\CMS\DataService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a form submission through once (contract C1, F754).
 *
 * A named lock is taken before the save opens its transaction, so a repeat of the same key, or a second
 * create of a one-record form, sees the committed row. The lock is released when the save returns or throws.
 */
final class FormSubmissionOnce
{
    public const WAIT_SECONDS = 10;

    public function __construct(
        private readonly DataRowRepository $rows,
        private readonly DataService $data,
        private readonly FormRequestValues $values,
    ) {
    }

    /**
     * @param \Closure(): (int|false) $save
     *
     * @throws ServiceException 409 `submission_in_progress`, `submission_key_used` or `record_exists`
     */
    public function run(?string $key, string $tableName, ?int $ownerId, bool $oneRecord, \Closure $save): FormSubmissionOutcome
    {
        $locks = [];
        if ($key !== null) {
            $locks[] = 'sk:' . $key;
        }
        if ($oneRecord && $ownerId !== null) {
            $locks[] = 'fr:' . $tableName . ':' . $ownerId;
        }

        $taken = [];
        try {
            foreach ($locks as $lock) {
                if (!$this->rows->acquireNamedLock($lock, self::WAIT_SECONDS)) {
                    throw ServiceException::keyed(
                        'submission_in_progress',
                        'server.form.submission_in_progress',
                        Response::HTTP_CONFLICT,
                    );
                }
                $taken[] = $lock;
            }

            if ($key !== null) {
                $stored = $this->rows->findBySubmissionKey($key);
                if ($stored !== null) {
                    if ($stored['table_name'] !== $tableName || $stored['owner_id'] !== $ownerId) {
                        throw ServiceException::keyed(
                            'submission_key_used',
                            'server.form.submission_key_used',
                            Response::HTTP_CONFLICT,
                        );
                    }

                    return new FormSubmissionOutcome($stored['id'], true);
                }
            }

            if ($oneRecord && $ownerId !== null) {
                $existing = $this->rows->findLiveOwnRecordId($tableName, $ownerId);
                if ($existing !== null) {
                    $publicId = $this->values->publicIdOfRecord($existing);
                    if ($publicId === null) {
                        throw ServiceException::keyed('save_failed', 'server.form.save_failed', Response::HTTP_INTERNAL_SERVER_ERROR);
                    }

                    throw ServiceException::keyed(
                        'record_exists',
                        'server.form.record_exists',
                        Response::HTTP_CONFLICT,
                        [
                            'reason' => 'record_exists',
                            'record_id' => $publicId,
                            'version' => $this->data->getRecordVersion($existing),
                        ],
                    );
                }
            }

            return new FormSubmissionOutcome($save(), false);
        } finally {
            foreach (array_reverse($taken) as $lock) {
                $this->rows->releaseNamedLock($lock);
            }
        }
    }
}
