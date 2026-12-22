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
 * A version, a comparison and a restore preview of a public list carry the option labels
 * beside the stored codes, in the language of the request (D341).
 */
#[PhpUnitGroup('form-list')]
final class FormListHistoryLabelsTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testAVersionCarriesTheLabelsBesideTheCodes(): void
    {
        $w = $this->world('qa_hl_version');
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            $this->versionUrl($w, 2, $this->languageId('de-CH')),
            null,
            $w['token'],
        ));
        $change = $this->changeOf($this->listOf($this->at($data, 'revision'), 'changes'), $w['select']);
        $field = $this->fieldOf($this->listOf($this->at($data, 'state'), 'fields'), $w['select']);

        self::assertSame('notice', $change['before'] ?? null);
        self::assertSame('Hinweis', $change['before_label'] ?? null);
        self::assertSame('event', $change['after'] ?? null);
        self::assertSame('Anlass', $change['after_label'] ?? null);
        self::assertSame('event', $field['value'] ?? null);
        self::assertSame('Anlass', $field['value_label'] ?? null);
    }

    public function testATextFieldCarriesNoLabelKey(): void
    {
        $w = $this->world('qa_hl_text');
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            $this->versionUrl($w, 2, $this->languageId('de-CH')),
            null,
            $w['token'],
        ));
        $field = $this->fieldOf($this->listOf($this->at($data, 'state'), 'fields'), $w['text']);

        self::assertSame('first', $field['value'] ?? null);
        self::assertArrayNotHasKey('value_label', $field);
    }

    public function testTheLanguageOfTheRequestDecides(): void
    {
        $w = $this->world('qa_hl_lang');
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            $this->versionUrl($w, 2, $this->languageId('en-GB')),
            null,
            $w['token'],
        ));
        $change = $this->changeOf($this->listOf($this->at($data, 'revision'), 'changes'), $w['select']);

        self::assertSame('Event', $change['after_label'] ?? null);
    }

    public function testAComparisonCarriesTheLabels(): void
    {
        $w = $this->world('qa_hl_compare');
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            sprintf(
                '/cms-api/v1/lists/%d/records/%s/compare?page_id=%d&from=1&to=2&language_id=%d',
                $w['list']->getId(),
                $this->recordToken($w['record']),
                $w['page']->getId(),
                $this->languageId('de-CH'),
            ),
            null,
            $w['token'],
        ));
        $change = $this->changeOf($this->listOf($data, 'changes'), $w['select']);

        self::assertSame('Hinweis', $change['before_label'] ?? null);
        self::assertSame('Anlass', $change['after_label'] ?? null);
    }

    public function testARestorePreviewCarriesTheLabels(): void
    {
        $w = $this->world('qa_hl_restore');
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            sprintf(
                '/cms-api/v1/lists/%d/records/%s/restore?language_id=%d',
                $w['list']->getId(),
                $this->recordToken($w['record']),
                $this->languageId('de-CH'),
            ),
            ['page_id' => (int) $w['page']->getId(), 'version' => 1, 'dry_run' => true],
            $w['token'],
        ));
        $change = $this->changeOf($this->listOf($data, 'changes'), $w['select']);

        self::assertSame('notice', $change['after'] ?? null);
        self::assertSame('Hinweis', $change['after_label'] ?? null);
    }

    public function testAFieldIsNamedByTheColumnLabelOfTheList(): void
    {
        $w = $this->world('qa_hl_names');
        foreach (['de-CH' => 'Kategorie', 'en-GB' => 'Category'] as $locale => $label) {
            // Only the select has a label; the text input keeps its input name.
            $this->pages->setSectionField($w['list'], 'list_columns', json_encode([
                ['field' => $w['select'], 'label' => $label],
                ['field' => $w['text'], 'label' => ''],
            ], JSON_THROW_ON_ERROR), $this->languageId($locale));
        }
        $this->pages->invalidatePageScopedCaches();

        foreach (['de-CH' => 'Kategorie', 'en-GB' => 'Category'] as $locale => $label) {
            $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $this->versionUrl($w, 2, $this->languageId($locale)), null, $w['token']));
            $change = $this->changeOf($this->listOf($this->at($data, 'revision'), 'changes'), $w['select']);
            $fields = $this->listOf($this->at($data, 'state'), 'fields');

            self::assertSame($label, $change['field_label'] ?? null);
            self::assertSame($label, $this->fieldOf($fields, $w['select'])['field_label'] ?? null);
            self::assertSame('note', $this->fieldOf($fields, $w['text'])['field_label'] ?? null);
        }

        $preview = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/lists/%d/records/%s/restore?language_id=%d', $w['list']->getId(), $this->recordToken($w['record']), $this->languageId('de-CH')),
            ['page_id' => (int) $w['page']->getId(), 'version' => 1, 'dry_run' => true],
            $w['token'],
        ));
        self::assertSame('Kategorie', $this->changeOf($this->listOf($preview, 'changes'), $w['select'])['field_label'] ?? null);
    }

    /**
     * A participant list with a select and a text input; the owner saves `notice` / `first`, then updates the select to `event`.
     *
     * @return array{page: Page, list: Section, form: Section, tableId: int, select: string, text: string, record: int, token: string}
     */
    private function world(string $prefix): array
    {
        [$page, $list, $tableId, $form, $keys] = $this->declaredList(
            $prefix,
            ['category' => ['style' => 'select'], 'note' => ['style' => 'text-input']],
            ['show_history' => '1'],
        );
        $category = $this->em->getRepository(Section::class)->findOneBy(['name' => $prefix . '_in_category']);
        self::assertInstanceOf(Section::class, $category);
        $this->setOptions($category, 'options', [
            ['value' => 'notice', 'label' => 'Hinweis'],
            ['value' => 'event', 'label' => 'Anlass'],
        ], [
            ['value' => 'notice', 'label' => 'Notice'],
            ['value' => 'event', 'label' => 'Event'],
        ]);
        $this->pages->invalidatePageScopedCaches();

        $token = $this->loginAsQaUser();
        $created = $this->assertEnvelopeSuccess($this->save($token, 'POST', $page, $form, [
            'category' => 'notice',
            'note' => 'first',
        ]));
        $recordPublic = $this->publicRecordId($created['record_id']);
        $record = $this->internalRecordId($recordPublic);
        $this->assertEnvelopeSuccess($this->save($token, 'PUT', $page, $form, [
            'category' => 'event',
            'note' => 'first',
            'update_based_on' => ['record_id' => $this->recordToken($record)],
            'expected_version' => 1,
        ]));
        self::assertSame(2, self::coerceInt($this->db->fetchOne('SELECT version FROM data_rows WHERE id = :id', ['id' => $record])));

        return [
            'page' => $page,
            'list' => $list,
            'form' => $form,
            'tableId' => $tableId,
            'select' => $keys['category'],
            'text' => $keys['note'],
            'record' => $record,
            'token' => $token,
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function save(string $token, string $method, Page $page, Section $form, array $fields): array
    {
        $body = [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $form->getId(),
            'form_data' => $fields,
        ];
        if ($method === 'PUT') {
            $body['update_based_on'] = $fields['update_based_on'];
            $body['expected_version'] = $fields['expected_version'];
            unset($body['form_data']['update_based_on'], $body['form_data']['expected_version']);
        }

        return $this->jsonRequest(
            $method,
            $method === 'POST' ? '/cms-api/v1/forms/submit' : '/cms-api/v1/forms/update',
            $body,
            $token,
        );
    }

    /**
     * @param list<array{value: string, label: string}> $german
     * @param list<array{value: string, label: string}> $english
     */
    private function setOptions(Section $input, string $field, array $german, array $english): void
    {
        $this->pages->setSectionField($input, $field, json_encode($german, JSON_THROW_ON_ERROR), $this->languageId('de-CH'));
        $this->pages->setSectionField($input, $field, json_encode($english, JSON_THROW_ON_ERROR), $this->languageId('en-GB'));
    }

    /**
     * @param array{page: Page, list: Section, record: int} $w
     */
    private function versionUrl(array $w, int $version, int $languageId): string
    {
        return sprintf(
            '/cms-api/v1/lists/%d/records/%s/versions/%d?page_id=%d&language_id=%d',
            $w['list']->getId(),
            $this->recordToken($w['record']),
            $version,
            $w['page']->getId(),
            $languageId,
        );
    }

    private function languageId(string $locale): int
    {
        return self::coerceInt($this->db->fetchOne(
            'SELECT id FROM languages WHERE locale_live = :locale',
            ['locale' => $locale],
        ));
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed>
     */
    private function changeOf(array $changes, string $fieldKey): array
    {
        foreach ($changes as $change) {
            if (($change['field_key'] ?? null) === $fieldKey) {
                return $change;
            }
        }
        self::fail('No change of field ' . $fieldKey);
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function fieldOf(array $fields, string $fieldKey): array
    {
        foreach ($fields as $field) {
            if (($field['field_key'] ?? null) === $fieldKey) {
                return $field;
            }
        }
        self::fail('No state field ' . $fieldKey);
    }
}
