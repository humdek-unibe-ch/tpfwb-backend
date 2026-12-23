<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Entity\Style;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\DataTableExportService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Correctness of the admin data browser and its exports: a chosen participant
 * narrows the group scope, names of files and columns stay unique, CSV can be
 * made safe for Excel, and an export can leave names out.
 */
final class AdminDataExportCorrectnessTest extends QaWebTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
    }

    public function testAChosenParticipantNarrowsTheGroupScope(): void
    {
        $groups = new GroupFactory($this->em);
        $groupA = $groups->createGroup('qa_export_scope_a');
        $groupB = $groups->createGroup('qa_export_scope_b');
        $users = $this->users();
        $person1 = $users->createUser('qa.export.p1@tpfwb.test', 'qa_export_p1', [$groupA]);
        $users->createUser('qa.export.p2@tpfwb.test', 'qa_export_p2', [$groupA]);
        $person3 = $users->createUser('qa.export.p3@tpfwb.test', 'qa_export_p3', [$groupB]);

        $tables = $this->tables();
        $table = $tables->createTable('qa_export_scope');
        $tables->addRow('qa_export_scope', ['note' => 'one'], (int) $person1->getId());
        $tables->addRow('qa_export_scope', ['note' => 'two'], (int) $users->createUser('qa.export.p2b@tpfwb.test', 'qa_export_p2b', [$groupA])->getId());
        $tables->addRow('qa_export_scope', ['note' => 'three'], (int) $person3->getId());

        $roles = new RoleFactory($this->em);
        $role = $roles->createRole('qa_export_scope_reader');
        $roles->grantPermission($role, 'admin.data.read');
        $access = $this->access();
        $access->grantDataTableAccess($role, (int) $table->getId(), DataAccessSecurityService::PERMISSION_READ);
        $access->grantGroupAccess($role, (int) $groupA->getId());
        $caller = $users->createUser('qa.export.reader@tpfwb.test', 'qa_export_reader', [], [$role]);
        $token = $this->loginAs((string) $caller->getEmail());

        $listed = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/data?table_name=qa_export_scope&user_id=' . (int) $person1->getId(),
            null,
            $token,
        ));
        $rows = self::asList($listed['rows'] ?? null);
        self::assertCount(1, $rows);
        self::assertSame((int) $person1->getId(), self::asInt(self::asArray($rows[0])['id_users'] ?? null));
        self::assertSame(1, self::asInt(self::asArray($listed['pagination'] ?? [])['total'] ?? null));

        $csv = $this->rawGet('/cms-api/v1/admin/data/tables/qa_export_scope/export?format=csv&user_id=' . (int) $person1->getId(), $token);
        self::assertSame(Response::HTTP_OK, $csv->getStatusCode(), (string) $csv->getContent());
        self::assertSame(1, $this->csvDataRowCount((string) $csv->getContent()));

        $zip = $this->rawPost('/cms-api/v1/admin/data/tables/bulk-export', [
            'table_names' => ['qa_export_scope'],
            'format' => 'csv',
            'user_id' => (int) $person1->getId(),
        ], $token);
        self::assertSame(Response::HTTP_OK, $zip->getStatusCode(), (string) $zip->getContent());
        self::assertSame(1, $this->csvDataRowCount($this->firstZipFile((string) $zip->getContent())));

        $listedOther = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/data?table_name=qa_export_scope&user_id=' . (int) $person3->getId(),
            null,
            $token,
        ));
        self::assertCount(0, self::asList($listedOther['rows'] ?? null));
        self::assertSame(0, self::asInt(self::asArray($listedOther['pagination'] ?? [])['total'] ?? null));

        $csvOther = $this->rawGet('/cms-api/v1/admin/data/tables/qa_export_scope/export?format=csv&user_id=' . (int) $person3->getId(), $token);
        self::assertSame(Response::HTTP_OK, $csvOther->getStatusCode(), (string) $csvOther->getContent());
        self::assertSame(0, $this->csvDataRowCount((string) $csvOther->getContent()));

        $zipOther = $this->rawPost('/cms-api/v1/admin/data/tables/bulk-export', [
            'table_names' => ['qa_export_scope'],
            'format' => 'csv',
            'user_id' => (int) $person3->getId(),
        ], $token);
        self::assertSame(Response::HTTP_OK, $zipOther->getStatusCode(), (string) $zipOther->getContent());
        self::assertSame(0, $this->csvDataRowCount($this->firstZipFile((string) $zipOther->getContent())));
    }

    public function testEqualLabelsGiveTwoFiles(): void
    {
        $tables = $this->tables();
        $a = $tables->createTable('qa_export_label_a');
        $a->setDisplayName('Feedback');
        $b = $tables->createTable('qa_export_label_b');
        $b->setDisplayName('Feedback');
        $c = $tables->createTable('qa_export_label_c');
        $c->setDisplayName('PHQ 9');
        $d = $tables->createTable('qa_export_label_d');
        $d->setDisplayName('PHQ/9');
        $this->em->flush();

        $admin = $this->loginAsQaAdmin();
        $zip = $this->rawPost('/cms-api/v1/admin/data/tables/bulk-export', [
            'table_names' => ['qa_export_label_a', 'qa_export_label_b', 'qa_export_label_c', 'qa_export_label_d'],
            'format' => 'csv',
        ], $admin);
        self::assertSame(Response::HTTP_OK, $zip->getStatusCode(), (string) $zip->getContent());
        $names = $this->zipNames((string) $zip->getContent());
        self::assertCount(4, $names);
        self::assertCount(4, array_unique($names));
    }

    public function testEqualInputNamesGiveTwoColumns(): void
    {
        $pages = $this->pages();
        [$page, $form] = $pages->createFormPage('qa_export_mood', openAccess: true);
        $first = $this->addInput($form, 'text-input', 'qa_mood_a', 'mood', 10);
        $second = $this->addInput($form, 'text-input', 'qa_mood_b', 'mood', 20);
        $tableName = (string) $form->getId();
        $adminId = $this->qaAdminId();
        $this->tables()->addRow($tableName, [
            'section_' . (int) $first->getId() => '1',
            'section_' . (int) $second->getId() => '2',
        ], $adminId);

        $csv = $this->rawGet('/cms-api/v1/admin/data/tables/' . $tableName . '/export?format=csv', $this->loginAsQaAdmin());
        self::assertSame(Response::HTTP_OK, $csv->getStatusCode(), (string) $csv->getContent());
        $parsed = $this->parseCsv((string) $csv->getContent());
        self::assertContains('mood__section_' . (int) $first->getId(), $parsed['headers']);
        self::assertContains('mood__section_' . (int) $second->getId(), $parsed['headers']);
        self::assertNotEmpty($parsed['rows']);
        $row = $parsed['rows'][0];
        $values = [
            $row['mood__section_' . (int) $first->getId()] ?? '',
            $row['mood__section_' . (int) $second->getId()] ?? '',
        ];
        sort($values);
        self::assertSame(['1', '2'], $values);
        unset($page);
    }

    public function testTheSafeOption(): void
    {
        $tables = $this->tables();
        $tables->createTable('qa_export_safe');
        $tables->addRow('qa_export_safe', ['formula' => '=1+1', 'signed' => '-5'], $this->qaAdminId());
        $admin = $this->loginAsQaAdmin();

        $raw = $this->rawGet('/cms-api/v1/admin/data/tables/qa_export_safe/export?format=csv', $admin);
        self::assertSame(Response::HTTP_OK, $raw->getStatusCode(), (string) $raw->getContent());
        $rawCsv = (string) $raw->getContent();
        self::assertStringContainsString('=1+1', $rawCsv);
        self::assertStringContainsString('-5', $rawCsv);
        self::assertStringNotContainsString("'=1+1", $rawCsv);

        $safe = $this->rawGet('/cms-api/v1/admin/data/tables/qa_export_safe/export?format=csv&spreadsheet_safe=1', $admin);
        self::assertSame(Response::HTTP_OK, $safe->getStatusCode(), (string) $safe->getContent());
        $safeCsv = (string) $safe->getContent();
        self::assertStringContainsString("'=1+1", $safeCsv);
        self::assertStringContainsString('-5', $safeCsv);
    }

    public function testAnExportWithoutNames(): void
    {
        $person = $this->users()->createUser('qa.export.name@tpfwb.test', 'Qa Exportname');
        $code = strtoupper(substr(hash('sha256', 'qa-factory-qa.export.name@tpfwb.test'), 0, 16));
        $pages = $this->pages();
        [, $form] = $pages->createFormPage('qa_export_noname', openAccess: true);
        $input = $this->addInput($form, 'text-input', 'qa_typed_name', 'user_name', 10);
        $tableName = (string) $form->getId();
        $this->tables()->addRow($tableName, ['section_' . (int) $input->getId() => 'typed'], (int) $person->getId());
        $this->tables()->addRow($tableName, ['section_' . (int) $input->getId() => 'typed'], (int) $person->getId());
        $admin = $this->loginAsQaAdmin();
        $base = '/cms-api/v1/admin/data/tables/' . $tableName . '/export';

        foreach (['csv', 'xlsx', 'json'] as $format) {
            $response = $this->rawGet($base . '?format=' . $format . '&without_names=1', $admin);
            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $format . ' ' . (string) $response->getContent());
            $text = $this->exportText($format, (string) $response->getContent());
            self::assertStringNotContainsString('Qa Exportname', $text, $format);
            self::assertStringNotContainsString($code, $text, $format);
            self::assertStringNotContainsString('user_code', $text, $format);
            self::assertStringNotContainsString('id_users', $text, $format);
            self::assertStringContainsString('typed', $text, $format);
            self::assertStringContainsString('owner_public_id', $text, $format);
        }

        $zip = $this->rawPost('/cms-api/v1/admin/data/tables/bulk-export', [
            'table_names' => [$tableName],
            'format' => 'csv',
            'without_names' => true,
        ], $admin);
        self::assertSame(Response::HTTP_OK, $zip->getStatusCode(), (string) $zip->getContent());
        $zipCsv = $this->firstZipFile((string) $zip->getContent());
        self::assertStringNotContainsString('Qa Exportname', $zipCsv);
        self::assertStringNotContainsString($code, $zipCsv);
        self::assertStringNotContainsString('user_code', $zipCsv);
        self::assertStringNotContainsString('id_users', $zipCsv);

        $csv = $this->parseCsv((string) $this->rawGet($base . '?format=csv&without_names=1', $admin)->getContent());
        self::assertContains('user_name', $csv['headers']);
        self::assertCount(2, $csv['rows']);
        self::assertSame('typed', $csv['rows'][0]['user_name'] ?? null);
        self::assertSame('typed', $csv['rows'][1]['user_name'] ?? null);
        self::assertSame($csv['rows'][0]['owner_public_id'] ?? null, $csv['rows'][1]['owner_public_id'] ?? 'missing');
        self::assertNotSame('', $csv['rows'][0]['owner_public_id'] ?? '');

        $named = (string) $this->rawGet($base . '?format=csv', $admin)->getContent();
        self::assertStringContainsString('Qa Exportname', $named);
        self::assertStringContainsString($code, $named);
        self::assertStringContainsString('user_code', $named);
        self::assertStringContainsString('id_users', $named);
    }

    public function testAFailedZipLeavesNoFile(): void
    {
        $before = glob(sys_get_temp_dir() . '/tpfwb_export_*') ?: [];
        $service = $this->service(DataTableExportService::class);
        $thrown = false;
        try {
            $service->zip((static function (): \Generator {
                yield ['name' => 'one.csv', 'content' => 'a'];
                throw new \RuntimeException('qa zip fail');
            })());
        } catch (\RuntimeException $e) {
            $thrown = true;
            self::assertSame('qa zip fail', $e->getMessage());
        }
        self::assertTrue($thrown);
        $after = glob(sys_get_temp_dir() . '/tpfwb_export_*') ?: [];
        sort($before);
        sort($after);
        self::assertSame($before, $after);
    }

    private function rawGet(string $url, string $token): Response
    {
        $this->client->request('GET', $url, [], [], ['HTTP_Authorization' => 'Bearer ' . $token]);

        return $this->client->getResponse();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function rawPost(string $url, array $body, string $token): Response
    {
        $this->client->request(
            'POST',
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_Authorization' => 'Bearer ' . $token],
            json_encode($body, JSON_THROW_ON_ERROR),
        );

        return $this->client->getResponse();
    }

    private function csvDataRowCount(string $csv): int
    {
        $parsed = $this->parseCsv($csv);

        return count($parsed['rows']);
    }

    /**
     * @return array{headers: list<string>, rows: list<array<string, string>>}
     */
    private function parseCsv(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $lines = preg_split("/\r\n|\n|\r/", trim($csv)) ?: [];
        if ($lines === [] || $lines === ['']) {
            return ['headers' => [], 'rows' => []];
        }
        $headers = str_getcsv((string) array_shift($lines), ',', '"', '');
        $headers = array_map(static fn (?string $h): string => (string) $h, $headers);
        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '');
            $row = [];
            foreach ($headers as $i => $header) {
                $row[$header] = (string) ($cells[$i] ?? '');
            }
            $rows[] = $row;
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * @return list<string>
     */
    private function zipNames(string $bytes): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'qa_zip_');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($tmp) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($tmp);
        sort($names);

        return $names;
    }

    private function firstZipFile(string $bytes): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'qa_zip_');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($tmp) === true);
        $content = (string) $zip->getFromIndex(0);
        $zip->close();
        @unlink($tmp);

        return $content;
    }

    private function exportText(string $format, string $bytes): string
    {
        if ($format !== 'xlsx') {
            return $bytes;
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'qa_xlsx_');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($tmp) === true);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        return $sheet;
    }

    private function addInput(Section $form, string $styleName, string $sectionName, string $inputName, int $position): Section
    {
        $style = $this->em->getRepository(Style::class)->findOneBy(['name' => $styleName]);
        self::assertInstanceOf(Style::class, $style);
        $input = new Section();
        $input->setName($sectionName);
        $input->setStyle($style);
        $this->em->persist($input);
        $link = new SectionsHierarchy();
        $link->setParentSection($form);
        $link->setChildSection($input);
        $link->setPosition($position);
        $this->em->persist($link);
        $this->em->flush();
        $this->pages()->setSectionField($input, 'name', $inputName);

        return $input;
    }

    private function tables(): DataTableFactory
    {
        return new DataTableFactory($this->em, $this->service(DataService::class));
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }

    private function pages(): PageSectionFactory
    {
        return new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    private function access(): RoleDataAccessFactory
    {
        return new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
    }

    private function qaAdminId(): int
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => \App\DataFixtures\Test\QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);

        return (int) $admin->getId();
    }
}
