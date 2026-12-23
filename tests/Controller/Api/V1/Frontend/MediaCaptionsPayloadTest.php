<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What web and app read to draw captions and transcripts: `captions_src` is the same file in every language, the
 * `transcript` is translated, and both are there with the content `null` when the editor left them empty.
 */
final class MediaCaptionsPayloadTest extends QaWebTestCase
{
    private const KEYWORD = 'qa_media_captions';
    private const CAPTIONS = '/cms-api/v1/assets/0a1b2c3d-0000-4000-8000-000000000003';

    public function testAVisitorGetsTheCaptionsFileAndTheTranscriptInTheirLanguage(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $pages = new PageSectionFactory($em, $this->service(ACLService::class), $this->service(LookupService::class), $this->service(CacheService::class));
        $page = $pages->createPage(self::KEYWORD, true);
        $filled = $pages->createSection(self::KEYWORD . '_filled', 'video');
        $empty = $pages->createSection(self::KEYWORD . '_empty', 'video');
        $audio = $pages->createSection(self::KEYWORD . '_audio', 'audio');
        foreach ([$filled, $empty, $audio] as $position => $section) {
            $pages->linkSectionToPage($page, $section, 10 + $position);
        }
        $german = $pages->lowestLanguageId();
        $english = $this->asInt($em->getConnection()->fetchOne("SELECT id FROM languages WHERE locale = 'en-GB'"));
        $pages->setSectionField($filled, 'captions_src', self::CAPTIONS);
        $pages->setSectionField($filled, 'transcript', '<p>Guten Tag</p>', $german);
        $pages->setSectionField($filled, 'transcript', '<p>Good day</p>', $english);
        $pages->setSectionField($audio, 'transcript', '<p>Ton</p>', $german);

        foreach ([$german => '<p>Guten Tag</p>', $english => '<p>Good day</p>'] as $languageId => $transcript) {
            $sections = $this->sections($languageId);
            self::assertSame(self::CAPTIONS, $this->asArray($sections[self::KEYWORD . '_filled']['captions_src'] ?? null)['content'] ?? null);
            self::assertSame($transcript, $this->asArray($sections[self::KEYWORD . '_filled']['transcript'] ?? null)['content'] ?? null);
        }

        $sections = $this->sections($german);
        foreach (['captions_src', 'transcript'] as $field) {
            self::assertSame(['content' => null], $sections[self::KEYWORD . '_empty'][$field] ?? null, $field . ' is empty like every empty field');
        }
        self::assertSame('<p>Ton</p>', $this->asArray($sections[self::KEYWORD . '_audio']['transcript'] ?? null)['content'] ?? null);
        self::assertArrayNotHasKey('captions_src', $sections[self::KEYWORD . '_audio']);
    }

    /**
     * @return array<string, array<string, mixed>> the sections of the page by name
     */
    private function sections(int $languageId): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/' . self::KEYWORD . '?language_id=' . $languageId));
        $byName = [];
        foreach ($this->asList($this->asArray($data['page'] ?? null)['sections'] ?? null) as $section) {
            $section = $this->asArray($section);
            $byName[$this->asString($section['section_name'])] = $section;
        }

        return $byName;
    }
}
