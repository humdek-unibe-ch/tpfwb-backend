<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The admin user list, its stats and its CSV export take `test_users` (contract C1).
 */
final class AdminUserTestFilterTest extends QaWebTestCase
{
    private const USERS_URI = '/cms-api/v1/admin/users';
    private const STATS_URI = '/cms-api/v1/admin/users/stats';
    private const EXPORT_URI = '/cms-api/v1/admin/users/export';
    private const PERSON = 'qa.tuf.person@tpfwb.test';
    private const TEST_ONE = 'qa.tuf.one@tpfwb.test';
    private const TEST_TWO = 'qa.tuf.two@tpfwb.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyUserLists();
    }

    public function testHideLeavesThemOutAndCountsThem(): void
    {
        $this->seedPeople();

        $hidden = $this->listUsers('?test_users=hide&search=qa.tuf');
        self::assertCount(1, $this->usersOf($hidden));
        self::assertSame(self::PERSON, $this->emailsOf($hidden)[0] ?? null);
        self::assertSame(2, $this->intOf($hidden, 'hidden_test_users'));

        $narrowed = $this->listUsers('?test_users=hide&search=qa.tuf.one');
        self::assertCount(0, $this->usersOf($narrowed));
        self::assertSame(1, $this->intOf($narrowed, 'hidden_test_users'));
    }

    public function testShowAndOnly(): void
    {
        $this->seedPeople();

        $only = $this->listUsers('?test_users=only&search=qa.tuf');
        self::assertCount(2, $this->usersOf($only));
        self::assertSame(0, $this->intOf($only, 'hidden_test_users'));
        self::assertEqualsCanonicalizing([self::TEST_ONE, self::TEST_TWO], $this->emailsOf($only));

        $shown = $this->listUsers('?search=qa.tuf');
        self::assertCount(3, $this->usersOf($shown));
        self::assertSame(0, $this->intOf($shown, 'hidden_test_users'));
    }

    public function testUnknownValueIsRefused(): void
    {
        $token = $this->loginAsQaAdmin();
        foreach ([self::USERS_URI, self::STATS_URI, self::EXPORT_URI] as $uri) {
            $envelope = $this->jsonRequest('GET', $uri . '?test_users=perhaps', null, $token);
            $this->assertEnvelope400($envelope);
            self::assertSame('invalid_test_users_filter', $envelope['error'] ?? null);
        }
    }

    public function testStatsFollowTheFilter(): void
    {
        $this->seedPeople();
        $token = $this->loginAsQaAdmin();

        $hideStats = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::STATS_URI . '?test_users=hide', null, $token));
        $hideList = $this->listUsers('?test_users=hide&pageSize=1', $token);
        self::assertSame($this->intOf($hideStats, 'total'), $this->paginationTotal($hideList));

        $showStats = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::STATS_URI . '?test_users=show', null, $token));
        $showList = $this->listUsers('?test_users=show&pageSize=1', $token);
        self::assertSame($this->intOf($showStats, 'total'), $this->paginationTotal($showList));

        self::assertGreaterThanOrEqual(2, $this->intOf($showStats, 'total') - $this->intOf($hideStats, 'total'));
        self::assertGreaterThanOrEqual(2, $this->paginationTotal($showList) - $this->paginationTotal($hideList));
    }

    public function testExportFollowsTheFilter(): void
    {
        $this->seedPeople();
        $token = $this->loginAsQaAdmin();

        $hiddenCsv = $this->exportCsv('?test_users=hide', $token);
        self::assertStringNotContainsString(self::TEST_ONE, $hiddenCsv);
        self::assertStringContainsString(self::PERSON, $hiddenCsv);

        $shownCsv = $this->exportCsv('', $token);
        self::assertStringContainsString(self::TEST_ONE, $shownCsv);
    }

    public function testTheNumberStaysInTheCallersGroups(): void
    {
        $em = $this->entityManager();
        $groups = new GroupFactory($em);
        $roles = new RoleFactory($em);
        $dataAccess = new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class)
        );
        $users = $this->users();

        $groupA = $groups->createGroup('qa_tuf_a');
        $groupB = $groups->createGroup('qa_tuf_b');
        $role = $roles->createRole('qa_tuf_reader');
        $roles->grantPermission($role, 'admin.user.read');
        $dataAccess->grantGroupAccess($role, (int) $groupA->getId(), DataAccessSecurityService::PERMISSION_READ);

        $users->createUser('qa.tuf.reader@tpfwb.test', 'QA TUF Reader', groups: [$groupA], roles: [$role]);
        $inA = $users->createUser('qa.tuf.ina@tpfwb.test', 'QA TUF In A', groups: [$groupA]);
        $inB = $users->createUser('qa.tuf.inb@tpfwb.test', 'QA TUF In B', groups: [$groupB]);
        $inA->setIsTest(true);
        $inB->setIsTest(true);
        $em->flush();
        $this->emptyUserLists();
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();

        $data = $this->listUsers('?test_users=hide&search=qa.tuf.in', $this->loginAs('qa.tuf.reader@tpfwb.test'));
        self::assertSame(1, $this->intOf($data, 'hidden_test_users'));
    }

    public function testItemsSayWhetherTheyAreBuiltIn(): void
    {
        $this->seedPeople();
        $em = $this->entityManager();
        $builtIn = $this->users()->createUser('qa.tuf.builtin@tpfwb.test', 'QA TUF Built-in');
        $builtIn->setIsSystem(true);
        $em->flush();
        $this->emptyUserLists();

        $person = $this->itemByEmail($this->listUsers('?search=qa.tuf.person'), self::PERSON);
        self::assertFalse($person['is_system'] ?? null);

        $system = $this->itemByEmail($this->listUsers('?search=qa.tuf.builtin'), 'qa.tuf.builtin@tpfwb.test');
        self::assertTrue($system['is_system'] ?? null);
    }

    private function seedPeople(): void
    {
        $em = $this->entityManager();
        $users = $this->users();
        $users->createUser(self::PERSON, 'QA TUF Person');
        $one = $users->createUser(self::TEST_ONE, 'QA TUF One');
        $two = $users->createUser(self::TEST_TWO, 'QA TUF Two');
        $one->setIsTest(true);
        $two->setIsTest(true);
        $em->flush();
        $this->emptyUserLists();
    }

    /**
     * @return array<string, mixed>
     */
    private function listUsers(string $query, ?string $token = null): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            self::USERS_URI . $query . (str_contains($query, 'pageSize=') ? '' : '&pageSize=100'),
            null,
            $token ?? $this->loginAsQaAdmin(),
        ));
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function usersOf(array $data): array
    {
        $users = $data['users'] ?? null;
        self::assertIsArray($users);
        $result = [];
        foreach ($users as $user) {
            self::assertIsArray($user);
            $item = [];
            foreach ($user as $key => $value) {
                $item[(string) $key] = $value;
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function emailsOf(array $data): array
    {
        $emails = [];
        foreach ($this->usersOf($data) as $user) {
            self::assertArrayHasKey('email', $user);
            self::assertIsString($user['email']);
            $emails[] = $user['email'];
        }

        return $emails;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function itemByEmail(array $data, string $email): array
    {
        foreach ($this->usersOf($data) as $user) {
            if (($user['email'] ?? null) === $email) {
                return $user;
            }
        }
        self::fail('The list has no user ' . $email);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function intOf(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        self::assertIsInt($value, $key . ' must be an integer');

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function paginationTotal(array $data): int
    {
        $pagination = $data['pagination'] ?? null;
        self::assertIsArray($pagination);
        $typed = [];
        foreach ($pagination as $key => $value) {
            $typed[(string) $key] = $value;
        }

        return $this->intOf($typed, 'totalCount');
    }

    private function exportCsv(string $query, string $token): string
    {
        $this->client->request('GET', self::EXPORT_URI . $query, [], [], $this->authHeaders($token));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        return (string) $this->client->getInternalResponse()->getContent();
    }

    private function emptyUserLists(): void
    {
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->service(EntityManagerInterface::class),
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(ClockInterface::class),
        );
    }
}
