<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\DataTable;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Entity\Style;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataService;
use App\Service\CMS\FormFileUploadService;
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
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The files zip of a data table follows the same scope as the data screen, and
 * `scope=all` covers every matching record, not only the shown page.
 */
final class AdminDataFilesScopeTest extends QaWebTestCase
{
    private const FIELD = 'qa_doc';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    /** @var list<string> */
    private array $storedPaths = [];

    private string $formFilesRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $this->formFilesRoot = $this->service(FormFileUploadService::class)->storageRoot();
    }

    protected function tearDown(): void
    {
        foreach ($this->storedPaths as $path) {
            @unlink($this->formFilesRoot . '/' . substr($path, strlen('uploads/form-files/')));
        }
        parent::tearDown();
    }

    public function testAReaderGetsOnlyFilesOfTheirGroups(): void
    {
        $groups = new GroupFactory($this->em);
        $groupA = $groups->createGroup('qa_files_scope_a');
        $groupB = $groups->createGroup('qa_files_scope_b');
        $users = $this->users();
        $person1 = $users->createUser('qa.files.p1@tpfwb.test', 'qa_files_p1', [$groupA]);
        $person2 = $users->createUser('qa.files.p2@tpfwb.test', 'qa_files_p2', [$groupB]);

        [$page, $form] = $this->pages->createFormPage('qa_files_scope', openAccess: false);
        $this->addFileInput($form);
        $this->pages->grantGroupAcl($page, $groupA, [(int) $person1->getId()]);
        $this->pages->grantGroupAcl($page, $groupB, [(int) $person2->getId()]);
        $record1 = $this->submitFile($page->getId(), $form->getId(), (string) $person1->getEmail(), 'qa-one.txt');
        $record2 = $this->submitFile($page->getId(), $form->getId(), (string) $person2->getEmail(), 'qa-two.txt');
        $tableId = (int) $form->getId();
        $table = $this->em->getRepository(DataTable::class)->findOneBy(['name' => (string) $tableId]);
        self::assertInstanceOf(DataTable::class, $table);

        $roles = new RoleFactory($this->em);
        $role = $roles->createRole('qa_files_scope_reader');
        $roles->grantPermission($role, 'admin.data.read');
        $access = $this->access();
        $access->grantDataTableAccess($role, (int) $table->getId(), DataAccessSecurityService::PERMISSION_READ);
        $access->grantGroupAccess($role, (int) $groupA->getId());
        $caller = $users->createUser('qa.files.reader@tpfwb.test', 'qa_files_reader', [], [$role]);
        $token = $this->loginAs((string) $caller->getEmail());

        $both = $this->rawGet('/cms-api/v1/admin/data/tables/' . $tableId . '/files?record_ids=' . $record1 . ',' . $record2, $token);
        self::assertSame(Response::HTTP_OK, $both->getStatusCode(), (string) $both->getContent());
        $bothNames = $this->zipNames((string) $both->getContent());
        self::assertCount(1, $bothNames);
        self::assertStringContainsString('record_' . $record1 . '/', $bothNames[0]);
        self::assertStringContainsString('qa-one.txt', $bothNames[0]);

        $onlyOther = $this->rawGet('/cms-api/v1/admin/data/tables/' . $tableId . '/files?record_ids=' . $record2, $token);
        self::assertSame(Response::HTTP_NOT_FOUND, $onlyOther->getStatusCode(), (string) $onlyOther->getContent());

        $all = $this->rawGet('/cms-api/v1/admin/data/tables/' . $tableId . '/files?scope=all', $token);
        self::assertSame(Response::HTTP_OK, $all->getStatusCode(), (string) $all->getContent());
        $allNames = $this->zipNames((string) $all->getContent());
        self::assertCount(1, $allNames);
        self::assertStringContainsString('record_' . $record1 . '/', $allNames[0]);
    }

    public function testAllMeansEveryRecord(): void
    {
        [$page, $form] = $this->pages->createFormPage('qa_files_all', openAccess: true, styleName: 'form-log');
        $input = $this->addFileInput($form);
        $tableName = (string) $form->getId();
        $owner = $this->users()->createUser('qa.files.owner@tpfwb.test', 'qa_files_owner');
        $testUser = $this->users()->createUser('qa.files.test@tpfwb.test', 'qa_files_test');
        $testUser->setIsTest(true);
        $this->em->flush();
        $first = $this->submitFile($page->getId(), $form->getId(), (string) $owner->getEmail(), 'qa-first.txt');
        $path = $this->storedPathOf($first);
        $tables = new DataTableFactory($this->em, $this->service(DataService::class));
        for ($i = 2; $i <= 101; $i++) {
            $tables->addRow($tableName, ['section_' . (int) $input->getId() => $path], (int) $owner->getId());
        }
        $tables->addRow($tableName, ['section_' . (int) $input->getId() => $path], (int) $testUser->getId());

        $admin = $this->loginAsQaAdmin();
        $all = $this->rawGet('/cms-api/v1/admin/data/tables/' . $tableName . '/files?scope=all', $admin);
        self::assertSame(Response::HTTP_OK, $all->getStatusCode(), (string) $all->getContent());
        self::assertCount(101, $this->zipNames((string) $all->getContent()));

        $withTest = $this->rawGet('/cms-api/v1/admin/data/tables/' . $tableName . '/files?scope=all&include_test=1', $admin);
        self::assertSame(Response::HTTP_OK, $withTest->getStatusCode(), (string) $withTest->getContent());
        self::assertCount(102, $this->zipNames((string) $withTest->getContent()));

        $ofOwner = $this->rawGet('/cms-api/v1/admin/data/tables/' . $tableName . '/files?scope=all&user_id=' . (int) $owner->getId(), $admin);
        self::assertSame(Response::HTTP_OK, $ofOwner->getStatusCode(), (string) $ofOwner->getContent());
        self::assertCount(101, $this->zipNames((string) $ofOwner->getContent()));
    }

    public function testAnUnknownScopeIsRefused(): void
    {
        $tables = new DataTableFactory($this->em, $this->service(DataService::class));
        $tables->createTable('qa_files_scope_bad');
        $response = $this->rawGet('/cms-api/v1/admin/data/tables/qa_files_scope_bad/files?scope=some', $this->loginAsQaAdmin());
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertSame('request_invalid', $body['error'] ?? null);
    }

    private function submitFile(?int $pageId, ?int $formId, string $email, string $fileName): int
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'qa_');
        file_put_contents($tmp, $fileName . "\n");
        $this->client->request(
            'POST',
            '/cms-api/v1/forms/submit',
            ['page_id' => (int) $pageId, 'section_id' => (int) $formId],
            [self::FIELD => new UploadedFile($tmp, $fileName, null, null, true)],
            ['HTTP_Authorization' => 'Bearer ' . $this->loginAs($email)],
        );
        $data = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        $recordId = $this->internalRecordId($this->publicRecordId($data['record_id'] ?? null));
        $this->storedPaths[] = $this->storedPathOf($recordId);

        return $recordId;
    }

    private function storedPathOf(int $recordId): string
    {
        return self::coerceString($this->em->getConnection()->fetchOne(
            "SELECT value FROM data_cells WHERE id_data_rows = :id AND value LIKE 'uploads/form-files/%'",
            ['id' => $recordId],
        ));
    }

    private function addFileInput(Section $form): Section
    {
        $style = $this->em->getRepository(Style::class)->findOneBy(['name' => 'file-input']);
        self::assertInstanceOf(Style::class, $style);
        $input = new Section();
        $input->setName('qa_files_upload');
        $input->setStyle($style);
        $this->em->persist($input);
        $link = new SectionsHierarchy();
        $link->setParentSection($form);
        $link->setChildSection($input);
        $link->setPosition(10);
        $this->em->persist($link);
        $this->em->flush();
        $this->pages->setSectionField($input, 'name', self::FIELD);

        return $input;
    }

    private function rawGet(string $url, string $token): Response
    {
        $this->client->request('GET', $url, [], [], ['HTTP_Authorization' => 'Bearer ' . $token]);

        return $this->client->getResponse();
    }

    /**
     * @return list<string>
     */
    private function zipNames(string $bytes): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'qa_zip_');
        // BinaryFileResponse::getContent() is empty; the client captured the body.
        $captured = $this->client->getInternalResponse()->getContent();
        file_put_contents($tmp, $captured !== '' ? $captured : $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($tmp) === true, 'Response must be a valid zip.');
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($tmp);
        sort($names);

        return $names;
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

    private function access(): RoleDataAccessFactory
    {
        return new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
    }
}
