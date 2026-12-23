<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormList;

use App\Service\CMS\DataService;
use App\Service\CMS\Frontend\OptionLabelHydrator;
use App\Service\Core\BaseService;

/**
 * The option labels of one list, in the visitor's language: field key, then code, then label.
 * List rows and the public history both read them from here.
 */
final class FormListOptionLabels extends BaseService
{
    public function __construct(
        private readonly DataService $dataService,
        private readonly OptionLabelHydrator $optionLabels,
    ) {
    }

    /**
     * @return array<string, array<string, string>> field key => code => label
     */
    public function mapsOf(FormListContext $ctx): array
    {
        if ($ctx->tableId === null) {
            return [];
        }
        $table = $this->dataService->getDataTableById($ctx->tableId);
        $tableName = $table !== null ? (string) $table->getName() : '';
        if ($tableName === '') {
            return [];
        }

        return $this->optionLabels->resolveFieldLabelMaps($tableName, $ctx->languageId);
    }
}
