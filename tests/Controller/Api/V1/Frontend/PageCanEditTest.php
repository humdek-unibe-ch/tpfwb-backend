<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The page answer says whether this caller may edit the page (`can_edit`),
 * decided like the draft preview, without writing an audit row on a view.
 */
#[Group('security')]
final class PageCanEditTest extends QaWebTestCase
{
    private const KEYWORD = 'qa_can_edit';
    private const URL = '/qa-can-edit';
    private const EMAIL_A = 'qa.can.edit.a@tpfwb.test';
    private const EMAIL_B = 'qa.can.edit.b@tpfwb.test';
    private const EMAIL_C = 'qa.can.edit.c@tpfwb.test';

    private int $pageId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->loginAsQaAdmin();
        $created = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::KEYWORD,
            'pageAccessTypeCode' => 'web',
            'openAccess' => true,
            'url' => self::URL,
            'surface' => 'public',
        ], $admin);
        $this->pageId = self::coerceInt($this->assertEnvelopeSuccess($created, 201)['id'] ?? null);

        $em = $this->service(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $roles = new RoleFactory($em);
        $dataAccess = new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
        $users = new UserFactory(
            $em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );

        $read = DataAccessSecurityService::PERMISSION_READ;
        $update = $read | DataAccessSecurityService::PERMISSION_UPDATE;

        $roleA = $roles->createRole('qa_can_edit_a');
        foreach (['admin.access', 'admin.page.read', 'admin.page.update'] as $permission) {
            $roles->grantPermission($roleA, $permission);
        }
        $dataAccess->grantPageAccess($roleA, $this->pageId, $update);
        $users->createUser(self::EMAIL_A, 'QA Can Edit A', roles: [$roleA]);

        $roleB = $roles->createRole('qa_can_edit_b');
        foreach (['admin.access', 'admin.page.read', 'admin.page.update'] as $permission) {
            $roles->grantPermission($roleB, $permission);
        }
        $dataAccess->grantPageAccess($roleB, $this->pageId, $read);
        $users->createUser(self::EMAIL_B, 'QA Can Edit B', roles: [$roleB]);

        $roleC = $roles->createRole('qa_can_edit_c');
        foreach (['admin.access', 'admin.page.read'] as $permission) {
            $roles->grantPermission($roleC, $permission);
        }
        $dataAccess->grantPageAccess($roleC, $this->pageId, $update);
        $users->createUser(self::EMAIL_C, 'QA Can Edit C', roles: [$roleC]);
    }

    public function testFollowsThePermissionAndTheGrant(): void
    {
        $cases = [
            [$this->loginAs(self::EMAIL_A), true],
            [$this->loginAs(self::EMAIL_B), false],
            [$this->loginAs(self::EMAIL_C), false],
            [$this->loginAsQaAdmin(), true],
            [$this->loginAsQaUser(), false],
            [null, false],
        ];

        foreach ($cases as [$token, $expected]) {
            $envelope = $this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/' . self::KEYWORD, null, $token);
            self::assertSame(200, $envelope['status'] ?? null);
            $data = $this->assertEnvelopeSuccess($envelope);
            $page = $data['page'] ?? null;
            self::assertIsArray($page);
            self::assertArrayHasKey('can_edit', $page);
            self::assertIsBool($page['can_edit']);
            self::assertSame($expected, $page['can_edit']);
        }
    }

    public function testAPageViewWritesNoAuditRow(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $before = self::coerceInt($em->getConnection()->fetchOne('SELECT COUNT(*) FROM data_access_audits'));

        $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/' . self::KEYWORD, null, $this->loginAs(self::EMAIL_B)),
        );

        $after = self::coerceInt($em->getConnection()->fetchOne('SELECT COUNT(*) FROM data_access_audits'));
        self::assertSame($before, $after);
    }

    public function testAnAddressWithParameters(): void
    {
        $admin = $this->loginAsQaAdmin();
        $em = $this->service(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $existing = $em->getConnection()->fetchAllAssociative(
            'SELECT id, path_pattern, is_canonical, is_active, priority FROM page_routes WHERE id_pages = :id ORDER BY id',
            ['id' => $this->pageId],
        );
        $routes = array_map(static fn (array $row): array => [
            'id' => self::coerceInt($row['id']),
            'path_pattern' => is_string($row['path_pattern']) ? $row['path_pattern'] : '',
            'is_canonical' => self::coerceInt($row['is_canonical']) === 1,
            'is_active' => self::coerceInt($row['is_active']) === 1,
            'priority' => self::coerceInt($row['priority']),
        ], $existing);
        $routes[] = [
            'path_pattern' => '/qa-can-edit/{from}',
            'requirements' => ['from' => '\\d{4}-\\d{2}-\\d{2}'],
            'is_canonical' => false,
        ];
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            '/cms-api/v1/admin/pages/' . $this->pageId,
            ['pageData' => ['routes' => $routes], 'fields' => []],
            $admin,
        ));

        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/resolve?path=' . rawurlencode('/qa-can-edit/2026-12-15'),
            null,
            $this->loginAs(self::EMAIL_A),
        ));
        $page = $data['page'] ?? null;
        self::assertIsArray($page);
        self::assertSame(self::KEYWORD, $page['keyword'] ?? null);
        self::assertTrue($page['can_edit'] ?? null);
    }
}
