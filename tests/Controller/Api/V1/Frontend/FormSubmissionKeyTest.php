<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Entity\Style;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\FormFileUploadService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A form sent twice with the same submission key stores one record and plans
 * once (contract C1, F754). A key of another owner or form is refused. Two keys
 * of a log form are two answers. A one-record form refuses a second create,
 * except when it loads a route record. A guest repeat works and a guest is
 * never limited to one record.
 */
final class FormSubmissionKeyTest extends QaWebTestCase
{
    private const SUBMIT = '/cms-api/v1/forms/submit';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;
    private ActionFactory $actions;
    private UserFactory $users;
    private string $formFilesRoot;

    /** @var list<string> */
    private array $storedPaths = [];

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
        $this->actions = new ActionFactory($this->em);
        $this->users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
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

    public function testARepeatedKeyStoresOneRecordAndPlansOnce(): void
    {
        $participant = $this->participant('qa.sk.repeat@tpfwb.test');
        [$page, $form] = $this->formWorld('qa_sk_repeat', 'form-log');
        $table = $this->actions->createDataTable((string) $form->getId());
        $this->actions->createAction(
            $table,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            ActionFactory::immediateEmailConfig('QA submission key', 'QA submission key body'),
            'qa_sk_repeat_action',
        );

        $token = $this->loginAs($this->emailOf($participant));
        $key = PublicId::generate();
        $first = $this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, $key), $token);
        self::assertContains($first['status'] ?? null, [200, 201], json_encode($first, JSON_THROW_ON_ERROR));
        $firstData = $this->assertEnvelopeSuccess($first, self::coerceInt($first['status']));
        $second = $this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, $key), $token);
        self::assertContains($second['status'] ?? null, [200, 201], json_encode($second, JSON_THROW_ON_ERROR));
        $secondData = $this->assertEnvelopeSuccess($second, self::coerceInt($second['status']));

        self::assertFalse($firstData['repeated'] ?? null);
        self::assertTrue($secondData['repeated'] ?? null);
        self::assertSame($firstData['record_id'] ?? null, $secondData['record_id'] ?? null);
        self::assertSame(1, $this->rowCount((int) $form->getId()));
        self::assertSame(1, $this->planJobCount((int) $table->getId()));
    }

    public function testAForeignKeyIsRefused(): void
    {
        $owner = $this->participant('qa.sk.owner@tpfwb.test');
        $other = $this->participant('qa.sk.other@tpfwb.test');
        [$page, $form] = $this->formWorld('qa_sk_foreign', 'form-log');
        [$otherPage, $otherForm] = $this->formWorld('qa_sk_foreign_other', 'form-log');

        $ownerToken = $this->loginAs($this->emailOf($owner));
        $key = PublicId::generate();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, $key), $ownerToken));
        $this->publicRecordId($created['record_id'] ?? null);

        $otherToken = $this->loginAs($this->emailOf($other));
        $foreignOwner = $this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, $key), $otherToken);
        self::assertSame(409, $foreignOwner['status'] ?? null, json_encode($foreignOwner, JSON_THROW_ON_ERROR));
        self::assertSame('submission_key_used', $foreignOwner['error'] ?? null);

        $ownerAgain = $this->loginAs($this->emailOf($owner));
        $foreignForm = $this->jsonRequest('POST', self::SUBMIT, $this->body($otherPage, $otherForm, $key), $ownerAgain);
        self::assertSame(409, $foreignForm['status'] ?? null, json_encode($foreignForm, JSON_THROW_ON_ERROR));
        self::assertSame('submission_key_used', $foreignForm['error'] ?? null);

        self::assertSame(1, $this->rowCount((int) $form->getId()));
        self::assertSame(0, $this->rowCount((int) $otherForm->getId()));
    }

    public function testTwoKeysAreTwoAnswers(): void
    {
        $participant = $this->participant('qa.sk.two@tpfwb.test');
        [$page, $form] = $this->formWorld('qa_sk_two', 'form-log');
        $token = $this->loginAs($this->emailOf($participant));

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, PublicId::generate()), $token));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, PublicId::generate()), $token));

        self::assertSame(2, $this->rowCount((int) $form->getId()));
    }

    public function testAOneRecordFormRefusesASecondRecord(): void
    {
        $participant = $this->participant('qa.sk.one@tpfwb.test');
        [$page, $form] = $this->formWorld('qa_sk_one', 'form-record');
        $token = $this->loginAs($this->emailOf($participant));

        $first = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::SUBMIT,
            $this->body($page, $form, PublicId::generate()),
            $token,
        ));
        $recordId = $this->publicRecordId($first['record_id'] ?? null);

        $second = $this->jsonRequest(
            'POST',
            self::SUBMIT,
            $this->body($page, $form, PublicId::generate()),
            $token,
        );
        self::assertSame(409, $second['status'] ?? null, json_encode($second, JSON_THROW_ON_ERROR));
        self::assertSame('record_exists', $second['error'] ?? null);
        $data = $second['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('record_exists', $data['reason'] ?? null);
        self::assertSame($recordId, $data['record_id'] ?? null);
        self::assertSame(1, $data['version'] ?? null);
        self::assertSame(1, $this->rowCount((int) $form->getId()));
    }

    public function testARecordFormWithARouteRecordAllowsMore(): void
    {
        $participant = $this->participant('qa.sk.route@tpfwb.test');
        [$page, $form] = $this->formWorld('qa_sk_route', 'form-record');
        $this->pages->setSectionField($form, 'load_record_from', 'record_id');
        $token = $this->loginAs($this->emailOf($participant));

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, PublicId::generate()), $token));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, PublicId::generate()), $token));

        self::assertSame(2, $this->rowCount((int) $form->getId()));
    }

    public function testAGuestRepeatAndTwoGuests(): void
    {
        [$page, $form] = $this->pages->createFormPage('qa_sk_guest', openAccess: true, styleName: 'form-record');
        $key = PublicId::generate();

        $first = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, $key)));
        $second = $this->jsonRequest('POST', self::SUBMIT, $this->body($page, $form, $key));
        $secondData = $this->assertEnvelopeSuccess($second);
        self::assertTrue($secondData['repeated'] ?? null);
        self::assertSame($first['record_id'] ?? null, $secondData['record_id'] ?? null);

        $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::SUBMIT,
            $this->body($page, $form, PublicId::generate()),
        ));

        self::assertSame(2, $this->rowCount((int) $form->getId()));
    }

    public function testAMultipartRepeatStoresNoSecondFile(): void
    {
        [$page, $form] = $this->pages->createFormPage('qa_sk_file', openAccess: true);
        $this->addChild($form, 'qa_sk_file_upload', 'file-input', 'qa_attachment');
        $this->client->disableReboot();
        $key = PublicId::generate();

        $this->client->request(
            'POST',
            self::SUBMIT,
            [
                'page_id' => (string) $page->getId(),
                'section_id' => (string) $form->getId(),
                'submission_key' => $key,
            ],
            ['qa_attachment' => $this->upload('qa-notes.txt')],
        );
        $first = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        $recordId = $this->internalRecordId($this->publicRecordId($first['record_id'] ?? null));
        $stored = $this->fileValues($recordId);
        self::assertCount(1, $stored);
        $this->storedPaths[] = $stored[0];

        $this->client->request(
            'POST',
            self::SUBMIT,
            [
                'page_id' => (string) $page->getId(),
                'section_id' => (string) $form->getId(),
                'submission_key' => $key,
            ],
            ['qa_attachment' => $this->upload('qa-notes-again.txt')],
        );
        $second = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        self::assertTrue($second['repeated'] ?? null);
        self::assertSame($first['record_id'] ?? null, $second['record_id'] ?? null);
        self::assertSame(1, $this->rowCount((int) $form->getId()));
        self::assertSame(1, $this->uploadFileCount(UserContextService::GUEST_USER_ID, (int) $form->getId()));
    }

    /**
     * @return array{0: Page, 1: Section}
     */
    private function formWorld(string $keyword, string $styleName): array
    {
        [$page, $form] = $this->pages->createFormPage($keyword, openAccess: false, styleName: $styleName);
        $subject = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $subject);
        $this->pages->grantGroupAcl($page, $subject);

        return [$page, $form];
    }

    private function emailOf(User $user): string
    {
        $email = $user->getEmail();
        self::assertIsString($email);

        return $email;
    }

    private function participant(string $email): User
    {
        $subject = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $subject);

        return $this->users->createUser($email, 'QA submission key', [$subject]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Page $page, Section $form, string $key): array
    {
        return [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $form->getId(),
            'form_data' => ['qa_answer' => 'same values'],
            'submission_key' => $key,
        ];
    }

    private function rowCount(int $formSectionId): int
    {
        return self::coerceInt($this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM data_rows r JOIN data_tables t ON t.id = r.id_data_tables WHERE t.name = :name',
            ['name' => (string) $formSectionId],
        ));
    }

    private function planJobCount(int $tableId): int
    {
        return self::coerceInt($this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM scheduled_jobs sj INNER JOIN lookups jt ON jt.id = sj.id_job_types WHERE jt.lookup_code = 'action_plan' AND sj.id_data_tables = :table",
            ['table' => $tableId],
        ));
    }

    /**
     * @return list<string>
     */
    private function fileValues(int $recordId): array
    {
        /** @var list<string> $values */
        $values = $this->em->getConnection()->fetchFirstColumn(
            'SELECT value FROM data_cells WHERE id_data_rows = :id',
            ['id' => $recordId],
        );

        return array_values(array_filter(
            $values,
            static fn (string $value): bool => str_starts_with($value, 'uploads/form-files/'),
        ));
    }

    private function uploadFileCount(int $userId, int $sectionId): int
    {
        $dir = $this->formFilesRoot . '/user_' . $userId . '/section_' . $sectionId;
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $count++;
            }
        }

        return $count;
    }

    private function addChild(Section $form, string $sectionName, string $styleName, string $inputName): Section
    {
        $style = $this->em->getRepository(Style::class)->findOneBy(['name' => $styleName]);
        self::assertInstanceOf(Style::class, $style);
        $child = new Section();
        $child->setName($sectionName);
        $child->setStyle($style);
        $this->em->persist($child);

        $link = new SectionsHierarchy();
        $link->setParentSection($form);
        $link->setChildSection($child);
        $link->setPosition(10);
        $this->em->persist($link);

        $this->em->flush();
        $this->pages->setSectionField($child, 'name', $inputName);

        return $child;
    }

    private function upload(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_');
        file_put_contents($path, "qa upload content\n");

        return new UploadedFile($path, $name, 'text/plain', null, true);
    }
}
