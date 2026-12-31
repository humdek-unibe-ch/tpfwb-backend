<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Group;
use App\Entity\Page;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * F885, F886: a condition of any section reads the data the section loads, the global values and the visitor, the same
 * way whether `debug` is on or not, and a form in the section accepts a write exactly where the page shows it. An empty
 * value fits no rule but "is empty" (D491).
 */
#[\PHPUnit\Framework\Attributes\Group('security')]
final class SectionConditionDataTest extends QaWebTestCase
{
    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var EntityManagerInterface $em */
        $em = $this->service(EntityManagerInterface::class);
        $this->em = $em;
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    /** What a rule on a stored 4, or on no record at all, must answer. */
    private const RULES = [
        ['==', '4', true, false],
        ['!=', '4', false, false],
        ['==', '5', false, false],
        ['!=', '5', true, false],
        ['<', '3', false, false],
        ['<=', '4', true, false],
        ['>=', '3', true, false],
        ['==', null, false, true],
        ['!=', null, true, false],
    ];

    public function testASectionIsShownByTheDataItLoadsWithDebugOnAndOff(): void
    {
        $table = $this->tableWithAFour();
        $page = $this->pages->createPage('qa_condition_data', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: []);

        $expected = [];
        $position = 0;
        foreach ([false, true] as $debug) {
            foreach (self::RULES as $n => [$operator, $value, $withRecord, $withoutRecord]) {
                foreach ([[true, $withRecord], [false, $withoutRecord]] as [$hasRecord, $shown]) {
                    $name = sprintf('qa_rule_%d_%s_%s', $n, $hasRecord ? 'four' : 'none', $debug ? 'debug' : 'plain');
                    $section = $this->pages->createSection($name, 'text');
                    $this->pages->linkSectionToPage($page, $section, $position += 10);
                    $this->pages->setSectionField($section, 'data_config', $this->source($table, $hasRecord ? '4' : 'nobody wrote this'));
                    $this->pages->setSectionField($section, 'condition', (string) json_encode([$operator => [['var' => '{{rows.qa_answer}}'], $value]]));
                    $this->pages->setSectionField($section, 'debug', $debug ? '1' : '0');
                    $expected[$name] = $shown;
                }
            }
        }

        self::assertSame($expected, array_intersect_key($this->shownOn('qa_condition_data', array_keys($expected)), $expected));
    }

    public function testAChildReadsTheDataOfItsParentAndTheVisitor(): void
    {
        $table = $this->tableWithAFour();
        $page = $this->pages->createPage('qa_condition_parent', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: []);
        $parent = $this->pages->createSection('qa_parent', 'container');
        $this->pages->linkSectionToPage($page, $parent, 10);
        $this->pages->setSectionField($parent, 'data_config', $this->source($table, '4'));
        $rules = [
            'qa_child_is_four' => ['==' => [['var' => '{{rows.qa_answer}}'], '4']],
            'qa_child_is_five' => ['==' => [['var' => '{{rows.qa_answer}}'], '5']],
            'qa_child_one_of' => ['in' => [['var' => '{{rows.qa_answer}}'], ['3', '4']]],
            'qa_child_none_of' => ['!' => ['in' => [['var' => '{{rows.qa_answer}}'], ['3', '4']]]],
            'qa_child_other_value' => ['==' => [['var' => 'platform'], '{{system.platform}}']],
            'qa_child_missing_is_not' => ['!=' => [['var' => '{{rows.no_such_field}}'], '{{rows.qa_answer}}']],
            'qa_child_any' => ['or' => [['<' => [['var' => '{{rows.no_such_field}}'], '3']], ['==' => [['var' => '{{rows.qa_answer}}'], '4']]]],
        ];
        $position = 0;
        foreach ($rules as $name => $rule) {
            $child = $this->pages->createSection($name, 'text');
            $this->pages->linkSectionToParent($parent, $child, $position += 10);
            $this->pages->setSectionField($child, 'condition', (string) json_encode($rule));
        }

        self::assertSame(
            [
                'qa_child_is_four' => true, 'qa_child_is_five' => false, 'qa_child_one_of' => true, 'qa_child_none_of' => false,
                'qa_child_other_value' => true, 'qa_child_missing_is_not' => false, 'qa_child_any' => true,
            ],
            $this->shownOn('qa_condition_parent', array_keys($rules)),
        );
    }

    public function testAFormAcceptsAWriteExactlyWhereItsDataShowsIt(): void
    {
        $table = $this->tableWithAFour();
        $cases = [];
        foreach ([false, true] as $published) {
            foreach ([['4', '4', 'success'], ['5', '4', 'refused'], ['4', 'nobody wrote this', 'refused']] as $case) {
                $cases[] = [...$case, $published];
            }
        }
        foreach ($cases as $n => [$wanted, $answer, $outcome, $published]) {
            $page = $this->pages->createPage('qa_condition_form_' . $n, openAccess: true);
            $parent = $this->pages->createSection('qa_form_parent_' . $n, 'container');
            $form = $this->pages->createSection('qa_form_' . $n, 'form-record');
            $input = $this->pages->createSection('qa_form_input_' . $n, 'text-input');
            $this->pages->setSectionField($input, 'name', 'qa_answer');
            $this->pages->linkSectionToPage($page, $parent, 10);
            $this->pages->linkSectionToParent($parent, $form, 10);
            $this->pages->linkSectionToParent($form, $input, 10);
            $this->pages->setSectionField($parent, 'data_config', $this->source($table, $answer));
            $this->pages->setSectionField($form, 'condition', (string) json_encode(['==' => [['var' => '{{rows.qa_answer}}'], $wanted]]));
            $this->em->flush();
            $this->pages->invalidatePageScopedCaches();
            if ($published) {
                $this->publish($page);
            }

            $token = $this->loginAsQaUser();
            $envelope = $this->jsonRequest('POST', '/cms-api/v1/forms/submit', [
                'page_id' => (int) $page->getId(), 'section_id' => (int) $form->getId(), 'form_data' => ['qa_answer' => 'x'],
            ], $token);

            if ($outcome === 'success') {
                $this->assertEnvelopeSuccess($envelope);
            } else {
                $this->assertEnvelope403($envelope);
            }
        }
    }

    private function publish(Page $page): void
    {
        $envelope = $this->jsonRequest('POST', '/cms-api/v1/admin/pages/' . $page->getId() . '/versions/publish', ['version_name' => 'qa'], $this->loginAsQaAdmin());
        self::assertContains($envelope['status'] ?? null, [200, 201], (string) json_encode($envelope));
    }

    /** A form somebody answered with 4; the name of its table. */
    private function tableWithAFour(): string
    {
        [$page, $form] = $this->pages->createFormPage('qa_condition_source', openAccess: true);
        $publicId = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/forms/submit', [
            'page_id' => (int) $page->getId(), 'section_id' => (int) $form->getId(), 'form_data' => ['qa_answer' => '4'],
        ]))['record_id'] ?? null;
        $row = $this->em->getRepository(DataRow::class)->findOneBy(['publicId' => $publicId]);
        self::assertInstanceOf(DataRow::class, $row);
        $table = $row->getDataTable();
        self::assertInstanceOf(DataTable::class, $table);

        return (string) $table->getName();
    }

    /** The data source `rows`: the first record of anybody with this answer. */
    private function source(string $table, string $answer): string
    {
        return (string) json_encode([[
            'scope' => 'rows', 'table' => $table, 'retrieve' => 'first', 'current_user' => false, 'all_fields' => true,
            'filter' => ['mode' => 'and', 'children' => [['column' => 'qa_answer', 'operator' => 'eq', 'value' => $answer]]],
        ]]);
    }

    /**
     * @param list<string> $names
     * @return array<string, bool> section name => shown; a section with `debug` stays on the page, its result decides
     */
    private function shownOn(string $keyword, array $names): array
    {
        $this->em->flush();
        $this->pages->invalidatePageScopedCaches();
        $data = $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/' . $keyword . '?preview=true', null, $this->loginAsQaAdmin()),
        );
        $found = [];
        $collect = static function (array $sections) use (&$collect, &$found): void {
            foreach ($sections as $section) {
                if (!is_array($section)) {
                    continue;
                }
                $debug = $section['condition_debug'] ?? null;
                $name = $section['section_name'] ?? null;
                $found[is_string($name) ? $name : ''] = !is_array($debug) || ($debug['result'] ?? null) === true;
                $collect(is_array($section['children'] ?? null) ? $section['children'] : []);
            }
        };
        $collect($this->sectionsFromPayload($data));

        $shown = [];
        foreach ($names as $name) {
            $shown[$name] = $found[$name] ?? false;
        }

        return $shown;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function sectionsFromPayload(array $data): array
    {
        $raw = null;
        if (is_array($data['page'] ?? null) && is_array($data['page']['sections'] ?? null)) {
            $raw = $data['page']['sections'];
        } elseif (is_array($data['sections'] ?? null)) {
            $raw = $data['sections'];
        }

        if (!is_array($raw)) {
            return [];
        }

        $sections = [];
        foreach ($raw as $section) {
            if (!is_array($section)) {
                continue;
            }
            $normalized = [];
            foreach ($section as $key => $value) {
                $normalized[(string) $key] = $value;
            }
            $sections[] = $normalized;
        }

        return $sections;
    }

    private function subjectGroup(): Group
    {
        $group = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $group, 'QA baseline subject group missing. Run: composer test:reset-db');

        return $group;
    }
}
