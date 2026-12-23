<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Exception\ServiceException;
use App\Service\CMS\DataQuery\AnalysisScope;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormFileUploadService;
use App\Service\Security\DataAccessSecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The files zip of a data table. A caller with the delete grant gets every
 * listed record; anyone else only records of people in their groups. A record
 * outside those groups is left out without a word, as on the data screen.
 */
final class DataTableFilesService
{
    public function __construct(
        private readonly DataReadService $dataRead,
        private readonly DataTableService $tables,
        private readonly FormFileUploadService $uploads,
    ) {
    }

    /**
     * The zip a download asks for: `all` records of the table, or the listed ones.
     *
     * @param string|null $scope `all`, or null for the records in `$recordIds`
     * @param string $recordIds record ids separated by commas
     * @param int $onlyOwnerId the chosen participant for `all`; 0 or less: everybody
     *
     * @throws ServiceException 400 `request_invalid` for another scope
     */
    public function ofScope(DataTable $table, int $callerId, ?string $scope, string $recordIds, int $onlyOwnerId, AnalysisScope $analysis): ?string
    {
        if ($scope === 'all') {
            return $this->ofAll($table, $callerId, $onlyOwnerId > 0 ? $onlyOwnerId : null, $analysis);
        }
        if ($scope !== null) {
            throw ServiceException::withText('request_invalid', 'scope must be all', Response::HTTP_BAD_REQUEST);
        }

        return $this->ofRecords($table, $callerId, array_values(array_filter(
            array_map('intval', explode(',', $recordIds)),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /**
     * @param list<int> $recordIds
     */
    public function ofRecords(DataTable $table, int $callerId, array $recordIds): ?string
    {
        $ids = $recordIds;
        $fullAccess = $this->tables->canAccessDataTable($callerId, (int) $table->getId(), DataAccessSecurityService::PERMISSION_DELETE);
        if (!$fullAccess) {
            $visible = array_fill_keys($this->dataRead->visibleRecordIds((int) $table->getId(), $callerId, false, null, null), true);
            $ids = [];
            foreach ($recordIds as $id) {
                if (isset($visible[$id])) {
                    $ids[] = $id;
                }
            }
        }

        return $this->uploads->zipTableFiles((string) $table->getName(), $ids);
    }

    public function ofAll(DataTable $table, int $callerId, ?int $onlyOwnerId, AnalysisScope $analysis): ?string
    {
        $fullAccess = $this->tables->canAccessDataTable($callerId, (int) $table->getId(), DataAccessSecurityService::PERMISSION_DELETE);

        return $this->uploads->zipTableFiles(
            (string) $table->getName(),
            $this->dataRead->visibleRecordIds((int) $table->getId(), $callerId, $fullAccess, $onlyOwnerId, $analysis),
        );
    }
}
