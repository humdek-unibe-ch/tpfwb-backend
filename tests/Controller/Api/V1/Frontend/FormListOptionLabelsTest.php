<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Page;
use App\Entity\Section;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * List rows and the open record carry option labels beside the stored codes (D339).
 * The request is German (`language_id=1`).
 */
#[PhpUnitGroup('form-list')]
final class FormListOptionLabelsTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const DE = 1;
    private const EN = 2;
    private const CATEGORY_DE = 'Hinweis';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testRowCarriesTheGermanLabelBesideTheCode(): void
    {
        [$page, $list] = $this->optionList('qa_ol_row');
        $token = $this->loginAsQaUser();

        $data = $this->assertEnvelopeSuccess($this->state($page, $list, 'language_id=' . self::DE, $token));
        $row = $this->listOf($data, 'rows')[0];
        $values = $this->at($row, 'values');
        $labels = $this->at($row, 'labels');

        self::assertSame('notice', $values['qa_category'] ?? null);
        self::assertSame(self::CATEGORY_DE, $labels['qa_category'] ?? null);
    }

    public function testMultiSelectLabelsAreJoined(): void
    {
        [$page, $list] = $this->optionList('qa_ol_multi');
        $token = $this->loginAsQaUser();

        $data = $this->assertEnvelopeSuccess($this->state($page, $list, 'language_id=' . self::DE, $token));
        $row = $this->listOf($data, 'rows')[0];

        self::assertSame('A-de, B-de', $this->at($row, 'labels')['qa_tags'] ?? null);
    }

    public function testTextColumnHasNoLabel(): void
    {
        [$page, $list] = $this->optionList('qa_ol_text');
        $token = $this->loginAsQaUser();

        $data = $this->assertEnvelopeSuccess($this->state($page, $list, 'language_id=' . self::DE, $token));
        $row = $this->listOf($data, 'rows')[0];

        self::assertArrayNotHasKey('qa_note', $this->at($row, 'labels'));
        self::assertSame('plain note', $this->at($row, 'values')['qa_note'] ?? null);
    }

    public function testSelectedRecordCarriesLabels(): void
    {
        [$page, $list, , $recordId] = $this->optionList('qa_ol_sel');
        $token = $this->loginAsQaUser();

        $data = $this->assertEnvelopeSuccess($this->state(
            $page,
            $list,
            'language_id=' . self::DE . '&list.record=' . $this->recordToken($recordId),
            $token,
        ));
        $selected = $this->at($data, 'selected');

        self::assertSame('notice', $this->at($selected, 'values')['qa_category'] ?? null);
        self::assertSame(self::CATEGORY_DE, $this->at($selected, 'labels')['qa_category'] ?? null);
        self::assertSame('A-de, B-de', $this->at($selected, 'labels')['qa_tags'] ?? null);
        self::assertArrayNotHasKey('qa_note', $this->at($selected, 'labels'));
    }

    public function testRowTemplateGetsTheLabelToken(): void
    {
        [, , $tableId] = $this->optionList('qa_ol_tpl');
        $page = $this->pages->createPage('qa_ol_tpl_view', true);
        $view = $this->pages->createSection('qa_ol_tpl_view_section', 'data-view');
        $this->pages->linkSectionToPage($page, $view, 10);
        $this->pages->setSectionField($view, 'data_table', (string) $tableId);
        $this->pages->setSectionField($view, 'list_layout', 'custom');
        $this->pages->setSectionField($view, 'list_columns', json_encode([
            ['field' => 'qa_category', 'label' => 'Category'],
            ['field' => 'qa_tags', 'label' => 'Tags'],
            ['field' => 'qa_note', 'label' => 'Note'],
        ], JSON_THROW_ON_ERROR));
        $text = $this->pages->createSection('qa_ol_tpl_text', 'text');
        $this->pages->linkSectionToParent($view, $text, 10);
        foreach ([self::DE, self::EN] as $languageId) {
            $this->pages->setSectionField($text, 'text', '{{qa_category__label}}', $languageId);
        }
        $this->pages->invalidatePageScopedCaches();

        $data = $this->assertEnvelopeSuccess($this->state($page, $view, 'language_id=' . self::DE));
        $row = $this->listOf($data, 'rows')[0];
        $sections = $this->listOf($row, 'sections');
        self::assertNotSame([], $sections);
        $rendered = $this->contentOf($sections[0], 'text');
        if ($rendered === '') {
            foreach ($this->listOf($sections[0], 'children') as $child) {
                $rendered .= $this->contentOf($child, 'text');
            }
        }

        self::assertStringContainsString(self::CATEGORY_DE, $rendered);
    }

    /**
     * A list whose form has a select `qa_category`, a multi-select `qa_tags` and a text `qa_note`.
     * The table columns use the input names so the state payload keys them as P1-A5 names them.
     *
     * @return array{0: Page, 1: Section, 2: int, 3: int} page, list, table id, record id
     */
    private function optionList(string $prefix): array
    {
        $page = $this->pages->createPage($prefix, false);
        $list = $this->pages->createSection($prefix . '_list', 'entry-form-list');
        $this->pages->linkSectionToPage($page, $list, 10);

        $subject = $this->em->getRepository(\App\Entity\Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(\App\Entity\Group::class, $subject);
        $this->pages->grantGroupAcl($page, $subject);

        $category = $this->formInput($list, $prefix . '_in_qa_category', 'select', 'qa_category', 10);
        $tags = $this->formInput($list, $prefix . '_in_qa_tags', 'select', 'qa_tags', 20);
        $this->formInput($list, $prefix . '_in_qa_note', 'text-input', 'qa_note', 30);
        $this->pages->setSectionField($tags, 'is_multiple', '1');
        $this->setOptions($category, 'options', [
            ['value' => 'notice', 'label' => self::CATEGORY_DE],
            ['value' => 'event', 'label' => 'Anlass'],
        ], [
            ['value' => 'notice', 'label' => 'Notice'],
            ['value' => 'event', 'label' => 'Event'],
        ]);
        $this->setOptions($tags, 'options', [
            ['value' => 'a', 'label' => 'A-de'],
            ['value' => 'b', 'label' => 'B-de'],
        ], [
            ['value' => 'a', 'label' => 'A-en'],
            ['value' => 'b', 'label' => 'B-en'],
        ]);

        $tableId = $this->grid->table((string) $list->getId(), [
            'qa_category' => 'text',
            'qa_tags' => 'text',
            'qa_note' => 'text',
        ]);
        $this->pages->setSectionField($list, 'own_entries_only', '0');
        $this->pages->setSectionField($list, 'list_columns', json_encode([
            ['field' => 'qa_category', 'label' => 'Category', 'sortable' => true],
            ['field' => 'qa_tags', 'label' => 'Tags', 'sortable' => true],
            ['field' => 'qa_note', 'label' => 'Note', 'sortable' => true],
        ], JSON_THROW_ON_ERROR));

        $recordId = $this->grid->row($tableId, $this->userId('qa.user@tpfwb.test'), [
            'qa_category' => 'notice',
            'qa_tags' => 'a,b',
            'qa_note' => 'plain note',
        ]);
        $this->pages->invalidatePageScopedCaches();

        return [$page, $list, $tableId, $recordId];
    }

    /**
     * @param list<array{value: string, label: string}> $german
     * @param list<array{value: string, label: string}> $english
     */
    private function setOptions(Section $input, string $field, array $german, array $english): void
    {
        $this->pages->setSectionField($input, $field, json_encode($german, JSON_THROW_ON_ERROR), self::DE);
        $this->pages->setSectionField($input, $field, json_encode($english, JSON_THROW_ON_ERROR), self::EN);
    }

    /**
     * @param array<array-key, mixed> $section
     */
    private function contentOf(array $section, string $field): string
    {
        $value = $section[$field] ?? null;
        if (is_array($value)) {
            $value = $value['content'] ?? null;
        }

        return is_string($value) ? $value : '';
    }
}
