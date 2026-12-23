<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\Entity\Asset;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Entity\Section;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageMissingAltCheck;
use App\Service\CMS\AssetTexts;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaKernelTestCase;

/**
 * Publishing names the images that have no alternative text.
 */
final class PageMissingAltCheckTest extends QaKernelTestCase
{
    private const EXTERNAL_IMAGE = 'https://example.org/picture.png';

    private PageSectionFactory $pages;
    private PageMissingAltCheck $check;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $this->check = $this->service(PageMissingAltCheck::class);
    }

    public function testAnImageWithoutAltIsNamed(): void
    {
        [$page, $image] = $this->pageWithImage('qa_alt_none', self::EXTERNAL_IMAGE);

        self::assertSame(
            [['section_id' => (int) $image->getId(), 'section_name' => 'qa_alt_none_image', 'style' => 'image']],
            $this->check->missing($page),
        );
    }

    public function testAnOwnAltCounts(): void
    {
        [$page, $image] = $this->pageWithImage('qa_alt_own', self::EXTERNAL_IMAGE);
        $this->pages->setSectionField($image, 'alt', 'Ein Bild', $this->languageId('de-CH'));

        self::assertSame([], $this->check->missing($page));
    }

    public function testTheAltOfTheAssetCounts(): void
    {
        $described = $this->asset('0a1b2c3d-0000-4000-8000-000000000001');
        $this->service(AssetTexts::class)->replace((int) $described->getId(), [$this->languageId('en-GB') => 'A picture']);
        $undescribed = $this->asset('0a1b2c3d-0000-4000-8000-000000000002');

        [$page] = $this->pageWithImage('qa_alt_asset', '/cms-api/v1/assets/' . $described->getUuid());
        // An asset without a default alt does not count, so the lookup itself is what clears the first image
        $other = $this->addImage($page, 'qa_alt_asset_other', '/cms-api/v1/assets/' . $undescribed->getUuid(), 20);

        self::assertSame([(int) $other->getId()], array_column($this->check->missing($page), 'section_id'));
    }

    public function testAnImageWithoutASourceIsNotNamed(): void
    {
        [$page] = $this->pageWithImage('qa_alt_no_source', null);

        self::assertSame([], $this->check->missing($page));
    }

    public function testANestedImageIsNamedOnce(): void
    {
        $page = $this->pages->createPage('qa_alt_nested', true);
        $shared = $this->pages->createSection('qa_alt_nested_shared', 'ref-container');
        $image = $this->pages->createSection('qa_alt_nested_image', 'image');
        $this->pages->setSectionField($image, 'img_src', self::EXTERNAL_IMAGE);
        $this->pages->linkSectionToParent($shared, $image);
        foreach (['qa_alt_nested_left', 'qa_alt_nested_right'] as $position => $name) {
            $box = $this->pages->createSection($name, 'container');
            $this->pages->linkSectionToPage($page, $box, 10 + $position);
            $this->pages->linkSectionToParent($box, $shared);
        }

        self::assertSame([(int) $image->getId()], array_column($this->check->missing($page), 'section_id'));
    }

    /**
     * @return array{0: Page, 1: Section}
     */
    private function pageWithImage(string $keyword, ?string $source): array
    {
        $page = $this->pages->createPage($keyword, true);

        return [$page, $this->addImage($page, $keyword . '_image', $source, 10)];
    }

    private function addImage(Page $page, string $name, ?string $source, int $position): Section
    {
        $image = $this->pages->createSection($name, 'image');
        $this->pages->linkSectionToPage($page, $image, $position);
        if ($source !== null) {
            $this->pages->setSectionField($image, 'img_src', $source);
        }

        return $image;
    }

    private function asset(string $uuid): Asset
    {
        $type = $this->service(LookupService::class)->findByTypeAndCode(LookupService::ASSET_TYPES, LookupService::ASSET_TYPES_ASSET);
        self::assertInstanceOf(Lookup::class, $type);
        $asset = (new Asset(new \DateTimeImmutable('2026-12-23 12:00:00')))->setUuid($uuid)->setName('qa_alt_asset')->setMimeType('image/png')->setExtension('png')->setAssetType($type);
        $this->em->persist($asset);
        $this->em->flush();

        return $asset;
    }

    private function languageId(string $locale): int
    {
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM languages WHERE locale = ?', [$locale]);
        self::assertIsNumeric($id);

        return (int) $id;
    }
}
