<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\Page;
use App\Exception\ServiceException;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\Effective\EffectivePageResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publishing refuses two inputs of one form that share a name: only one
 * answer would be stored. The same name in two forms is fine.
 */
final class PageInputNameCheck
{
    public function __construct(
        private readonly EffectivePageResolver $pages,
    ) {
    }

    /**
     * @throws ServiceException 409 `duplicate_input_name` when two inputs of one form share a name
     */
    public function assertUnique(Page $page): void
    {
        $draft = $this->pages->draftOf($page);
        /** @var array<int, true> $seenForms */
        $seenForms = [];
        /** @var array<string, true> $duplicateNames */
        $duplicateNames = [];
        /** @var array<int, true> $duplicateIds */
        $duplicateIds = [];

        foreach ($draft->rows() as $row) {
            $formId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            if ($formId <= 0 || isset($seenForms[$formId])) {
                continue;
            }
            $style = $draft->styleOf($formId);
            if ($style === null || (!in_array($style, StyleNames::FORM_STYLE_NAMES, true) && $style !== 'validate')) {
                continue;
            }
            $seenForms[$formId] = true;

            /** @var array<int, string> $nameBySection */
            $nameBySection = [];
            foreach ($draft->descendantIds($formId) as $sectionId) {
                if (isset($nameBySection[$sectionId])) {
                    continue;
                }
                $name = trim($draft->fieldContent($sectionId, 'name'));
                if ($name === '') {
                    continue;
                }
                $nameBySection[$sectionId] = $name;
            }

            /** @var array<string, list<int>> $holders */
            $holders = [];
            foreach ($nameBySection as $sectionId => $name) {
                $holders[$name][] = $sectionId;
            }
            foreach ($holders as $name => $sectionIds) {
                if (count($sectionIds) < 2) {
                    continue;
                }
                $duplicateNames[$name] = true;
                foreach ($sectionIds as $sectionId) {
                    $duplicateIds[$sectionId] = true;
                }
            }
        }

        if ($duplicateNames === []) {
            return;
        }

        $names = [];
        foreach (array_keys($duplicateNames) as $name) {
            $names[] = (string) $name;
        }
        $first = $names[0];
        throw ServiceException::withText(
            'duplicate_input_name',
            'Two inputs of one form have the same name: "' . $first . '". Rename one of them, otherwise only one answer is stored.',
            Response::HTTP_CONFLICT,
            [
                'reason' => 'duplicate_input_name',
                'names' => $names,
                'section_ids' => array_keys($duplicateIds),
            ],
        );
    }
}
