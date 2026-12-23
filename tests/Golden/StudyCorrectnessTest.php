<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Golden;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Entity\Style;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use App\Util\ActionConfig;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * One study from sign-up to export: a repeated intake stores one record, the
 * even draw splits six people over three blocks, daily mails stay at 20:00
 * local time across the March clock change, a diary condition follows the
 * person's timezone, a coordinator export can leave names out, study B stays
 * hidden, and deleting one participant leaves the rest of the study.
 */
#[TestGroup('golden')]
final class StudyCorrectnessTest extends QaWebTestCase
{
    use ClockSensitiveTrait;

    private const CLOCK_UTC = '2027-03-24 08:00:00';
    private const DIARY_UTC = '2027-03-24 17:30:00';
    private const DEADLINE = '2027-03-30 23:00';
    private const DAYS = [
        '2027-03-24',
        '2027-03-25',
        '2027-03-26',
        '2027-03-27',
        '2027-03-28',
        '2027-03-29',
        '2027-03-30',
    ];
    private const BLOCKS = ['qastudyblockaaaa', 'qastudyblockbbbb', 'qastudyblockcccc'];
    private const DIARY_RULE = '{">=":[{"var":"current_time"},"18:00"]}';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;
    private UserFactory $users;
    private GroupFactory $groups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $this->users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $this->groups = new GroupFactory($this->em);
    }

    public function testAStudyRunsAsConfigured(): void
    {
        $this->freezeUtc(self::CLOCK_UTC);
        $study = $this->buildStudies();

        $first = $study['participantsA'][0];
        $key = PublicId::generate();
        $firstToken = $this->loginFresh($this->emailOf($first));
        $created = $this->submitIntake($firstToken, $study['pageA'], $study['formA'], $key, 'qa intake 1');
        self::assertFalse($created['repeated'] ?? null);
        $again = $this->submitIntake($firstToken, $study['pageA'], $study['formA'], $key, 'qa intake 1');
        self::assertTrue($again['repeated'] ?? null);
        self::assertSame($created['record_id'] ?? null, $again['record_id'] ?? null);

        foreach (array_slice($study['participantsA'], 1) as $index => $participant) {
            $this->submitIntake(
                $this->loginFresh($this->emailOf($participant)),
                $study['pageA'],
                $study['formA'],
                PublicId::generate(),
                'qa intake ' . ($index + 2),
            );
        }

        self::assertSame(6, $this->rowCount((int) $study['formA']->getId()));
        self::assertSame(
            array_fill_keys(self::BLOCKS, 2),
            $this->countsOf($study['actionA']),
            'Even presentation of one block over three blocks and six people is 2/2/2.',
        );

        $jobs = $this->mailJobs($study['actionA']);
        self::assertCount(42, $jobs, 'Six people, seven evenings.');
        foreach ($study['participantsA'] as $participant) {
            $this->assertLocalEvenings($jobs, $participant);
        }
        $zurich = $study['participantsA'][0];
        self::assertSame('19:00', $this->utcHourOf($jobs, $zurich, '2027-03-27'), 'Before 28 March Zurich is UTC+1.');
        self::assertSame('18:00', $this->utcHourOf($jobs, $zurich, '2027-03-28'), 'From 28 March Zurich is UTC+2.');

        $this->freezeUtc(self::DIARY_UTC);
        $zurichPage = $this->pageSectionIds($study['diaryKeyword'], $this->loginFresh($this->emailOf($zurich)));
        self::assertContains((int) $study['diarySection']->getId(), $zurichPage, 'At 17:30 UTC Zurich is past 18:00.');
        $newYork = $study['participantsA'][3];
        $newYorkPage = $this->pageSectionIds($study['diaryKeyword'], $this->loginFresh($this->emailOf($newYork)));
        self::assertNotContains((int) $study['diarySection']->getId(), $newYorkPage, 'At 17:30 UTC New York is before 18:00.');

        $this->freezeUtc(self::CLOCK_UTC);
        $coordinator = $this->loginFresh($study['coordinatorEmail']);
        $tableA = (string) $study['formA']->getId();
        $listed = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/data?table_name=' . $tableA . '&user_id=' . (int) $first->getId(),
            null,
            $coordinator,
        ));
        $rows = self::asList($listed['rows'] ?? null);
        self::assertCount(1, $rows);
        self::assertSame((int) $first->getId(), self::asInt(self::asArray($rows[0])['id_users'] ?? null));

        $named = (string) $this->rawGet(
            '/cms-api/v1/admin/data/tables/' . $tableA . '/export?format=csv&user_id=' . (int) $first->getId(),
            $coordinator,
        )->getContent();
        self::assertStringContainsString($this->nameOf($first), $named);
        $hidden = (string) $this->rawGet(
            '/cms-api/v1/admin/data/tables/' . $tableA . '/export?format=csv&user_id=' . (int) $first->getId() . '&without_names=1',
            $coordinator,
        )->getContent();
        self::assertStringNotContainsString($this->nameOf($first), $hidden);
        self::assertStringContainsString('owner_public_id', $hidden);

        $this->assertCoordinatorSeesNoStudyB($study, $coordinator);

        $countsBefore = $this->countsOf($study['actionA']);
        $admin = $this->loginFresh(QaBaselineFixture::QA_ADMIN_EMAIL);
        $deleted = $this->assertEnvelopeSuccess($this->jsonRequest(
            'DELETE',
            '/cms-api/v1/admin/users/' . (int) $first->getId(),
            null,
            $admin,
        ));
        self::assertTrue($deleted['deleted'] ?? null);
        $this->em->clear();
        self::assertNull($this->em->getRepository(User::class)->find((int) $first->getId()));
        self::assertSame([], $this->searchEveryTextColumn([$this->nameOf($first), $this->emailOf($first)]));
        self::assertSame(5, $this->rowCount((int) $study['formA']->getId()));
        self::assertSame($countsBefore, $this->countsOf($study['actionA']));
    }

    public function testStudiesStayApart(): void
    {
        $this->freezeUtc(self::CLOCK_UTC);
        $study = $this->buildStudies();

        foreach ($study['participantsA'] as $index => $participant) {
            $this->submitIntake(
                $this->loginFresh($this->emailOf($participant)),
                $study['pageA'],
                $study['formA'],
                PublicId::generate(),
                'qa intake ' . ($index + 1),
            );
        }
        $this->submitIntake(
            $this->loginFresh($this->emailOf($study['participantB'])),
            $study['pageB'],
            $study['formB'],
            PublicId::generate(),
            'qa intake B',
        );

        $coordinator = $this->loginFresh($study['coordinatorEmail']);
        $this->assertCoordinatorSeesNoStudyB($study, $coordinator);
        self::assertSame(0, $this->jobsOfUserListed($coordinator, (int) $study['participantB']->getId()));
        self::assertSame(0, $this->recordsOfUserListed($coordinator, (string) $study['formA']->getId(), (int) $study['participantB']->getId()));
    }

    /**
     * @return array{
     *     participantsA: list<User>,
     *     participantB: User,
     *     coordinatorEmail: string,
     *     pageA: Page,
     *     formA: Section,
     *     pageB: Page,
     *     formB: Section,
     *     diaryKeyword: string,
     *     diarySection: Section,
     *     actionA: int,
     *     actionB: int
     * }
     */
    private function buildStudies(): array
    {
        $groupA = $this->groups->createGroup('qa_study_a');
        $groupB = $this->groups->createGroup('qa_study_b');

        $participantsA = [
            $this->participant('qa.study.a1@tpfwb.test', 'Qa Study Unique A1', 'Europe/Zurich', $groupA),
            $this->participant('qa.study.a2@tpfwb.test', 'Qa Study Unique A2', 'Europe/Zurich', $groupA),
            $this->participant('qa.study.a3@tpfwb.test', 'Qa Study Unique A3', 'Europe/Zurich', $groupA),
            $this->participant('qa.study.a4@tpfwb.test', 'Qa Study Unique A4', 'America/New_York', $groupA),
            $this->participant('qa.study.a5@tpfwb.test', 'Qa Study Unique A5', 'America/New_York', $groupA),
            $this->participant('qa.study.a6@tpfwb.test', 'Qa Study Unique A6', 'America/New_York', $groupA),
        ];
        $participantB = $this->participant('qa.study.b1@tpfwb.test', 'Qa Study Unique B1', 'Europe/Zurich', $groupB);

        [$pageA, $formA] = $this->intakePage('qa_study_a_intake', $groupA);
        [$pageB, $formB] = $this->intakePage('qa_study_b_intake', $groupB);
        [$diaryKeyword, $diarySection] = $this->diaryPage('qa_study_a_diary', $groupA);

        $actionA = $this->studyAction((string) $formA->getId(), 'qa_study_a_action', true);
        $actionB = $this->studyAction((string) $formB->getId(), 'qa_study_b_action', false);

        $role = (new RoleFactory($this->em))->createRole('qa_role_study_a_coord');
        (new RoleFactory($this->em))->grantPermission($role, 'admin.scheduled_job.read');
        (new RoleFactory($this->em))->grantPermission($role, 'admin.data.read');
        $access = new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
        $access->grantGroupAccess($role, (int) $groupA->getId(), DataAccessSecurityService::PERMISSION_READ);
        $tableA = (new ActionFactory($this->em))->createDataTable((string) $formA->getId());
        $access->grantDataTableAccess($role, (int) $tableA->getId(), DataAccessSecurityService::PERMISSION_READ);
        $coordinator = $this->users->createUser('qa.study.coord.a@tpfwb.test', 'Qa Study Coord A', [], [$role]);

        return [
            'participantsA' => $participantsA,
            'participantB' => $participantB,
            'coordinatorEmail' => $this->emailOf($coordinator),
            'pageA' => $pageA,
            'formA' => $formA,
            'pageB' => $pageB,
            'formB' => $formB,
            'diaryKeyword' => $diaryKeyword,
            'diarySection' => $diarySection,
            'actionA' => $actionA,
            'actionB' => $actionB,
        ];
    }

    private function participant(string $email, string $name, string $zone, Group $group): User
    {
        $user = $this->users->createUser($email, $name, [$group]);
        $lookup = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::TIMEZONES,
            'lookupCode' => $zone,
        ]);
        self::assertInstanceOf(Lookup::class, $lookup, 'The timezone ' . $zone . ' must be a lookup.');
        $user->setTimezone($lookup);
        $this->em->flush();

        return $user;
    }

    /**
     * @return array{0: Page, 1: Section}
     */
    private function intakePage(string $keyword, Group $group): array
    {
        [$page, $form] = $this->pages->createFormPage($keyword, openAccess: false, styleName: 'form-record');
        $this->addInput($form, 'qa_answer');
        $this->pages->grantGroupAcl($page, $group);
        $this->publish($page);

        return [$page, $form];
    }

    /**
     * @return array{0: string, 1: Section}
     */
    private function diaryPage(string $keyword, Group $group): array
    {
        $page = $this->pages->createPage($keyword, false);
        $section = $this->pages->createSection($keyword . '_text', 'text');
        $this->pages->linkSectionToPage($page, $section, 10);
        $this->pages->setSectionField($section, 'text', 'Evening diary', 1);
        $this->pages->setSectionField($section, 'condition', self::DIARY_RULE);
        $this->pages->grantGroupAcl($page, $group);
        $this->publish($page);

        return [$keyword, $section];
    }

    private function addInput(Section $form, string $inputName): void
    {
        $style = $this->em->getRepository(Style::class)->findOneBy(['name' => 'text-input']);
        self::assertInstanceOf(Style::class, $style);
        $input = new Section();
        $input->setName($inputName . '_section');
        $input->setStyle($style);
        $this->em->persist($input);
        $link = new SectionsHierarchy();
        $link->setParentSection($form);
        $link->setChildSection($input);
        $link->setPosition(10);
        $this->em->persist($link);
        $this->em->flush();
        $this->pages->setSectionField($input, 'name', $inputName);
    }

    private function studyAction(string $tableName, string $actionName, bool $studySchedule): int
    {
        $factory = new ActionFactory($this->em);
        $table = $factory->createDataTable($tableName);
        $blocks = [];
        foreach (self::BLOCKS as $index => $blockKey) {
            $jobKey = 'qastudyjob' . $index . 'xxxxx';
            $blocks[] = [
                ActionConfig::KEY => $blockKey,
                ActionConfig::JOBS => [[
                    ActionConfig::KEY => $jobKey,
                    ActionConfig::JOB_NAME => 'qa_job_' . $jobKey,
                    ActionConfig::JOB_TYPE => '',
                    ActionConfig::SCHEDULE_TIME => [
                        ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_IMMEDIATELY,
                    ],
                    ActionConfig::NOTIFICATION => [
                        ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
                        ActionConfig::RECIPIENT => '{{recipient.email}}',
                        ActionConfig::SUBJECT => 'QA study mail',
                        ActionConfig::BODY => 'QA study mail body',
                        ActionConfig::FROM_EMAIL => 'qa-noreply@tpfwb.test',
                        ActionConfig::FROM_NAME => 'QA',
                    ],
                ]],
            ];
        }
        $config = [ActionConfig::BLOCKS => $blocks];
        if ($studySchedule) {
            $config[ActionConfig::RANDOMIZE] = true;
            $config[ActionConfig::RANDOMIZER] = [
                ActionConfig::RANDOMIZER_EVEN_PRESENTATION => true,
                ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1,
            ];
            $config[ActionConfig::REPEAT_UNTIL_DATE] = true;
            $config[ActionConfig::REPEATER_UNTIL_DATE] = [
                ActionConfig::DEADLINE => self::DEADLINE,
                ActionConfig::FREQUENCY => 'day',
                ActionConfig::SCHEDULE_AT => '20:00',
            ];
        }
        $action = $factory->createAction(
            $table,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            $config,
            $actionName,
        );
        if ($studySchedule) {
            $action->setRandomSeed('00112233445566778899aabbccddeeff');
            $this->em->flush();
        }

        return (int) $action->getId();
    }

    private function publish(Page $page): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        $this->pages->invalidatePageScopedCaches();
    }

    /**
     * @return array<string, mixed>
     */
    private function submitIntake(string $token, Page $page, Section $form, string $key, string $value): array
    {
        $response = $this->jsonRequest('POST', '/cms-api/v1/forms/submit', [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $form->getId(),
            'form_data' => ['qa_answer' => $value],
            'submission_key' => $key,
        ], $token);
        self::assertContains($response['status'] ?? null, [200, 201], json_encode($response, JSON_THROW_ON_ERROR));

        return $this->assertEnvelopeSuccess($response, self::coerceInt($response['status']));
    }

    /**
     * @param array{
     *     participantB: User,
     *     formB: Section,
     *     actionB: int
     * } $study
     */
    private function assertCoordinatorSeesNoStudyB(array $study, string $coordinator): void
    {
        $list = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/scheduled-jobs?page=1&pageSize=100',
            null,
            $coordinator,
        ));
        $foreignJobs = 0;
        foreach (self::asList($list['scheduledJobs'] ?? null) as $row) {
            $job = self::asArray($row);
            $userId = $job['id_users'] ?? null;
            if ($userId === (int) $study['participantB']->getId()) {
                ++$foreignJobs;
            }
            $actionRef = $job['action_ref'] ?? '';
            if (is_string($actionRef) && str_starts_with($actionRef, 'action:' . $study['actionB'] . '@')) {
                ++$foreignJobs;
            }
        }
        self::assertSame(0, $foreignJobs, 'The coordinator of A sees no job of study B.');

        $foreignTable = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/data?table_name=' . (string) $study['formB']->getId(),
            null,
            $coordinator,
        );
        self::assertContains($foreignTable['status'] ?? null, [403, 404], json_encode($foreignTable, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->recordsOfUserListed($coordinator, (string) $study['formB']->getId(), (int) $study['participantB']->getId(), false));
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function assertLocalEvenings(array $jobs, User $participant): void
    {
        $zoneName = $participant->getTimezone()?->getLookupCode();
        self::assertIsString($zoneName);
        $zone = new \DateTimeZone($zoneName);
        $seen = [];
        foreach ($jobs as $job) {
            if (self::coerceInt($job['id_users'] ?? 0) !== (int) $participant->getId()) {
                continue;
            }
            $utc = new \DateTimeImmutable(self::asString($job['date_to_be_executed'] ?? ''), new \DateTimeZone('UTC'));
            $local = $utc->setTimezone($zone);
            self::assertSame('20:00', $local->format('H:i'));
            $day = $local->format('Y-m-d');
            self::assertContains($day, self::DAYS);
            self::assertArrayNotHasKey($day, $seen);
            $seen[$day] = true;
        }
        self::assertCount(7, $seen);
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function utcHourOf(array $jobs, User $participant, string $localDay): string
    {
        $zoneName = $participant->getTimezone()?->getLookupCode();
        self::assertIsString($zoneName);
        $zone = new \DateTimeZone($zoneName);
        foreach ($jobs as $job) {
            if (self::coerceInt($job['id_users'] ?? 0) !== (int) $participant->getId()) {
                continue;
            }
            $utc = new \DateTimeImmutable(self::asString($job['date_to_be_executed'] ?? ''), new \DateTimeZone('UTC'));
            if ($utc->setTimezone($zone)->format('Y-m-d') === $localDay) {
                return $utc->format('H:i');
            }
        }
        self::fail('No job of ' . $this->emailOf($participant) . ' on ' . $localDay);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mailJobs(int $actionId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT sj.id, sj.id_users, sj.date_to_be_executed, sj.position
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types
              WHERE sj.id_actions = :action AND jt.lookup_code = 'email'
           ORDER BY sj.id",
            ['action' => $actionId],
        );

        return $rows;
    }

    /** @return array<string, int> */
    private function countsOf(int $actionId): array
    {
        $counts = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            'SELECT block_key, picked_count FROM action_randomization_counts WHERE id_actions = :id ORDER BY block_key',
            ['id' => $actionId],
        ) as $row) {
            $counts[self::asString($row['block_key'] ?? null)] = self::coerceInt($row['picked_count'] ?? null);
        }

        return $counts;
    }

    private function rowCount(int $formSectionId): int
    {
        return self::coerceInt($this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM data_rows r JOIN data_tables t ON t.id = r.id_data_tables WHERE t.name = :name AND r.deleted_at IS NULL',
            ['name' => (string) $formSectionId],
        ));
    }

    /**
     * @return list<int>
     */
    private function pageSectionIds(string $keyword, string $token): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/by-keyword/' . $keyword,
            null,
            $token,
        ));
        $ids = [];
        foreach (self::asList(self::asArray($data['page'] ?? null)['sections'] ?? null) as $section) {
            $ids[] = self::asInt(self::asArray($section)['id'] ?? null);
        }

        return $ids;
    }

    private function jobsOfUserListed(string $token, int $userId): int
    {
        $list = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/scheduled-jobs?page=1&pageSize=100',
            null,
            $token,
        ));
        $count = 0;
        foreach (self::asList($list['scheduledJobs'] ?? null) as $row) {
            if ((self::asArray($row)['id_users'] ?? null) === $userId) {
                ++$count;
            }
        }

        return $count;
    }

    private function recordsOfUserListed(string $token, string $tableName, int $userId, bool $mustSucceed = true): int
    {
        $listed = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/data?table_name=' . $tableName . '&user_id=' . $userId,
            null,
            $token,
        );
        if (($listed['status'] ?? null) !== 200) {
            if ($mustSucceed) {
                $this->assertEnvelopeSuccess($listed);
            }

            return 0;
        }
        $data = $this->assertEnvelopeSuccess($listed);
        $count = 0;
        foreach (self::asList($data['rows'] ?? null) as $row) {
            if (self::asInt(self::asArray($row)['id_users'] ?? null) === $userId) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param list<string> $needles
     * @return list<string>
     */
    private function searchEveryTextColumn(array $needles): array
    {
        $db = $this->em->getConnection();
        $columns = $db->fetchAllAssociative(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS"
            . " WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','json')",
        );
        $hits = [];
        foreach ($columns as $column) {
            $table = $column['TABLE_NAME'] ?? null;
            $name = $column['COLUMN_NAME'] ?? null;
            self::assertIsString($table);
            self::assertIsString($name);
            foreach ($needles as $needle) {
                $count = $db->fetchOne(
                    'SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '` WHERE `' . str_replace('`', '``', $name) . '` LIKE :needle',
                    ['needle' => '%' . $needle . '%'],
                );
                if (is_numeric($count) && (int) $count > 0) {
                    $hits[] = $table . '.' . $name . '=' . $needle;
                }
            }
        }

        return $hits;
    }

    private function rawGet(string $url, string $token): Response
    {
        $this->client->request('GET', $url, [], [], ['HTTP_Authorization' => 'Bearer ' . $token]);

        return $this->client->getResponse();
    }

    private function loginFresh(string $email): string
    {
        $this->client->request(
            'POST',
            '/cms-api/v1/auth/login',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['email' => $email, 'password' => QaBaselineFixture::QA_PASSWORD], JSON_THROW_ON_ERROR),
        );
        $data = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));

        return self::asString($data['access_token'] ?? null);
    }

    private function freezeUtc(string $utc): void
    {
        $instant = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        static::mockTime('@' . $instant->getTimestamp());
    }

    private function emailOf(User $user): string
    {
        $email = $user->getEmail();
        self::assertIsString($email);

        return $email;
    }

    private function nameOf(User $user): string
    {
        $name = $user->getName();
        self::assertIsString($name);

        return $name;
    }
}
