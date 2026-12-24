<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use App\Entity\Page;
use App\Repository\AssetRepository;
use App\Service\CMS\AssetTexts;
use App\Service\CMS\Effective\EffectivePage;
use App\Service\CMS\Effective\EffectivePageResolver;
use App\Service\CMS\LiveLanguages;

/**
 * Names the images of a page's draft that have no alternative text, neither their own nor the default alt of their
 * asset. The editor is told before publishing; it never blocks, because a decorative image has none on purpose.
 */
final class PageMissingAltCheck
{
    private const IMAGE_STYLES = ['image', 'figure', 'avatar'];

    public function __construct(
        private readonly EffectivePageResolver $pages,
        private readonly LiveLanguages $languages,
        private readonly AssetRepository $assets,
        private readonly AssetStorageService $assetStorage,
        private readonly AssetTexts $assetTexts,
    ) {
    }

    /**
     * @return list<array{section_id: int, section_name: string, style: string}> in page order, a section once
     */
    public function missing(Page $page): array
    {
        $draft = $this->pages->draftOf($page);
        $languageIds = $this->languages->liveIds();

        /** @var array<int, array{section_id: int, section_name: string, style: string}> $candidates */
        $candidates = [];
        /** @var array<int, list<string|null>> $uuidsBySection the asset of each of its images; null: not an asset */
        $uuidsBySection = [];
        foreach ($draft->rows() as $row) {
            $sectionId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            $style = $draft->styleOf($sectionId);
            if ($style === null || isset($candidates[$sectionId]) || !in_array($style, self::IMAGE_STYLES, true)) {
                continue;
            }
            // `img_src` is translatable: a section may show another image per language
            $sources = $this->contents($draft, $sectionId, 'img_src', $languageIds);
            if ($sources === [] || $this->contents($draft, $sectionId, 'alt', $languageIds) !== []) {
                continue;
            }
            $name = $row['section_name'] ?? null;
            $candidates[$sectionId] = ['section_id' => $sectionId, 'section_name' => is_string($name) ? $name : '', 'style' => $style];
            $uuidsBySection[$sectionId] = array_map($this->assetStorage->uuidFromReference(...), $sources);
        }

        $described = $this->describedAssets(array_values(array_filter(array_merge(...array_values($uuidsBySection)))), $languageIds);
        foreach ($uuidsBySection as $sectionId => $uuids) {
            $undescribed = array_filter($uuids, static fn (?string $uuid): bool => $uuid === null || !isset($described[$uuid]));
            if ($undescribed === []) {
                unset($candidates[$sectionId]);
            }
        }

        return array_values($candidates);
    }

    /**
     * The different contents of a translatable field over the live languages, without empty ones.
     *
     * @param list<int> $languageIds
     * @return list<string>
     */
    private function contents(EffectivePage $draft, int $sectionId, string $field, array $languageIds): array
    {
        $contents = [];
        foreach ($languageIds as $languageId) {
            $content = trim($draft->fieldContent($sectionId, $field, $languageId));
            if ($content !== '' && !in_array($content, $contents, true)) {
                $contents[] = $content;
            }
        }

        return $contents;
    }

    /**
     * Which of these assets have a default alt in any live language; one lookup for the whole page.
     *
     * @param list<string> $uuids
     * @param list<int> $languageIds
     * @return array<string, true> keyed by uuid
     */
    private function describedAssets(array $uuids, array $languageIds): array
    {
        $assets = $this->assets->findByUuids($uuids);
        $idByUuid = array_map(static fn (Asset $asset): int => (int) $asset->getId(), $assets);
        $alts = $this->assetTexts->alts(array_values($idByUuid), $languageIds);

        $described = [];
        foreach ($idByUuid as $uuid => $assetId) {
            if (trim($alts[$assetId] ?? '') !== '') {
                $described[$uuid] = true;
            }
        }

        return $described;
    }
}
