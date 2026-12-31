<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Command\Demo;

use App\Command\Demo\DemoTimeline;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;

final class DemoFillCommandTest extends QaKernelTestCase
{
    private const COMMAND = 'app:demo:fill';

    private Application $application;

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->application = new Application(self::bootedKernel());
        $this->application->setAutoExit(false);
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    public function testWritesTheHistoryOfTheLastDays(): void
    {
        $beforeJobs = $this->jobsAtStart;
        $tester = $this->runFill($this->fixtureFolder());
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(3, $this->demoUserCount());

        $now = Clock::get()->now();
        $start = DemoTimeline::lastDay($now)->modify('-6 days');
        $first = $this->db->fetchOne(
            'SELECT MIN(dr.`timestamp`) FROM data_rows dr INNER JOIN users u ON u.id = dr.id_users WHERE u.email LIKE ?',
            ['%@demo.tpfwb.test'],
        );
        $last = $this->db->fetchOne(
            'SELECT MAX(dr.`timestamp`) FROM data_rows dr INNER JOIN users u ON u.id = dr.id_users WHERE u.email LIKE ?',
            ['%@demo.tpfwb.test'],
        );
        self::assertIsString($first);
        self::assertIsString($last);
        $firstDay = (new \DateTimeImmutable($first, new \DateTimeZone('UTC')))->setTime(0, 0);
        $dayOffset = (int) $start->diff($firstDay)->format('%r%a');
        self::assertContains($dayOffset, [0, 1]);
        self::assertLessThanOrEqual($now->format('Y-m-d H:i:s'), $last);

        $firstUser = $this->db->fetchOne("SELECT MIN(created_at) FROM users WHERE email LIKE '%@demo.tpfwb.test'");
        $lastUser = $this->db->fetchOne("SELECT MAX(created_at) FROM users WHERE email LIKE '%@demo.tpfwb.test'");
        self::assertIsString($firstUser);
        self::assertIsString($lastUser);
        self::assertGreaterThanOrEqual($start->format('Y-m-d'), substr($firstUser, 0, 10));
        self::assertLessThanOrEqual($now->format('Y-m-d H:i:s'), $lastUser);

        $firstRev = $this->db->fetchOne(
            'SELECT MIN(r.created_at) FROM revisions r INNER JOIN users u ON u.id = r.id_owner_users WHERE u.email LIKE ?',
            ['%@demo.tpfwb.test'],
        );
        $lastRev = $this->db->fetchOne(
            'SELECT MAX(r.created_at) FROM revisions r INNER JOIN users u ON u.id = r.id_owner_users WHERE u.email LIKE ?',
            ['%@demo.tpfwb.test'],
        );
        self::assertIsString($firstRev);
        self::assertIsString($lastRev);
        self::assertGreaterThanOrEqual($start->format('Y-m-d'), substr($firstRev, 0, 10));
        self::assertLessThanOrEqual($now->format('Y-m-d H:i:s'), $lastRev);

        $firstJob = $this->db->fetchOne(
            'SELECT MIN(sj.date_to_be_executed) FROM scheduled_jobs sj INNER JOIN users u ON u.id = COALESCE(sj.id_subject_users, sj.id_users) WHERE sj.id > ? AND u.email LIKE ?',
            [$beforeJobs, '%@demo.tpfwb.test'],
        );
        $lastJob = $this->db->fetchOne(
            'SELECT MAX(sj.date_to_be_executed) FROM scheduled_jobs sj INNER JOIN users u ON u.id = COALESCE(sj.id_subject_users, sj.id_users) WHERE sj.id > ? AND u.email LIKE ?',
            [$beforeJobs, '%@demo.tpfwb.test'],
        );
        self::assertIsString($firstJob);
        self::assertIsString($lastJob);
        self::assertGreaterThanOrEqual($start->format('Y-m-d'), substr($firstJob, 0, 10));

        $done = self::coerceInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs sj
             INNER JOIN lookups st ON st.id = sj.id_job_status
             WHERE sj.id > ? AND st.lookup_code = ?',
            [$beforeJobs, 'done'],
        ));
        $queued = self::coerceInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs sj
             INNER JOIN lookups st ON st.id = sj.id_job_status
             WHERE sj.id > ? AND st.lookup_code = ?',
            [$beforeJobs, 'queued'],
        ));
        self::assertGreaterThanOrEqual(9, $done);
        self::assertGreaterThanOrEqual(1, $queued);

        $lucaId = $this->db->fetchOne("SELECT id FROM users WHERE name = 'Luca Bernasconi' AND email LIKE '%@demo.tpfwb.test'");
        self::assertNotFalse($lucaId);
        $visited = $this->db->fetchFirstColumn(
            "SELECT DATE_FORMAT(`timestamp`, '%Y-%m-%d') FROM data_rows WHERE id_users = ? ORDER BY `timestamp`",
            [$lucaId],
        );
        $expected = array_map(
            static fn (int $day): string => $start->modify('+' . $day . ' days')->format('Y-m-d'),
            [0, 1, 3, 4, 5],
        );
        self::assertSame($expected, $visited);

        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    public function testStopsAtARefusedRequest(): void
    {
        $folder = $this->copyFixtures();
        $story = json_decode((string) file_get_contents($folder . '/stories/qa-small.json'), true);
        self::assertIsArray($story);
        $setup = $story['setup'] ?? null;
        self::assertIsArray($setup);
        $first = $setup[0] ?? null;
        self::assertIsArray($first);
        $first['body'] = ['description' => 'no name'];
        $setup[0] = $first;
        $story['setup'] = $setup;
        file_put_contents($folder . '/stories/qa-small.json', json_encode($story, JSON_THROW_ON_ERROR));

        $tester = $this->runFill($folder);
        self::assertSame(1, $tester->getStatusCode());
        $out = $tester->getDisplay();
        self::assertStringContainsString('POST /admin/groups', $out);
        self::assertStringContainsString('400', $out);
        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    public function testRefusesARealMailer(): void
    {
        $before = $this->userCount();
        $previousRaw = $_ENV['MAILER_DSN'] ?? 'null://null';
        $previous = is_string($previousRaw) ? $previousRaw : 'null://null';
        $_ENV['MAILER_DSN'] = 'smtp://localhost:1025';
        $_SERVER['MAILER_DSN'] = 'smtp://localhost:1025';
        putenv('MAILER_DSN=smtp://localhost:1025');
        try {
            $tester = $this->runFill($this->fixtureFolder());
            self::assertSame(1, $tester->getStatusCode());
            self::assertStringContainsString('The fill must not send mail. Start it through demo-data.py.', $tester->getDisplay());
            self::assertSame($before, $this->userCount());
        } finally {
            $_ENV['MAILER_DSN'] = $previous;
            $_SERVER['MAILER_DSN'] = $previous;
            putenv('MAILER_DSN=' . $previous);
        }
        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    public function testRefusesAFilledDatabase(): void
    {
        $first = $this->runFill($this->fixtureFolder());
        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        $users = $this->userCount();
        $tables = self::coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM data_tables'));
        $actions = self::coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM actions'));

        $second = $this->runFill($this->fixtureFolder());
        self::assertSame(1, $second->getStatusCode());
        self::assertStringContainsString('The fill needs a fresh database. Start it through demo-data.py.', $second->getDisplay());
        self::assertSame($users, $this->userCount());
        self::assertSame($tables, self::coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM data_tables')));
        self::assertSame($actions, self::coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM actions')));
        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    public function testAPausedJobDoesNotStopTheReplay(): void
    {
        $folder = $this->copyFixtures();
        $story = json_decode((string) file_get_contents($folder . '/stories/qa-small.json'), true);
        self::assertIsArray($story);
        $story['events'] = [
            [
                'day' => 2,
                'hour' => 10,
                'as' => 'admin',
                'method' => 'POST',
                'path' => '/admin/actions/${action:qa-demo-remind}/pause',
                'body' => [],
            ],
        ];
        file_put_contents($folder . '/stories/qa-small.json', json_encode($story, JSON_THROW_ON_ERROR));

        $tester = $this->runFill($folder);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $queued = self::coerceInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs sj
             INNER JOIN lookups st ON st.id = sj.id_job_status
             INNER JOIN actions a ON a.id = sj.id_actions
             WHERE a.name = ? AND st.lookup_code = ? AND a.paused_at IS NOT NULL',
            ['qa-demo-remind', 'queued'],
        ));
        self::assertGreaterThan(0, $queued);

        $start = DemoTimeline::lastDay(Clock::get()->now())->modify('-6 days');
        foreach ([4, 5] as $day) {
            $date = $start->modify('+' . $day . ' days')->format('Y-m-d');
            $count = self::coerceInt($this->db->fetchOne(
                'SELECT COUNT(*) FROM data_rows dr INNER JOIN users u ON u.id = dr.id_users
                 WHERE u.email LIKE ? AND DATE(dr.`timestamp`) = ?',
                ['%@demo.tpfwb.test', $date],
            ));
            self::assertGreaterThan(0, $count, 'visits of day ' . $day);
        }
        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    public function testAVisitCountsAsAPageView(): void
    {
        $folder = $this->copyFixtures();
        $story = json_decode((string) file_get_contents($folder . '/stories/qa-small.json'), true);
        self::assertIsArray($story);
        $visits = $story['visits'] ?? null;
        self::assertIsArray($visits);
        $first = $visits[0] ?? null;
        self::assertIsArray($first);
        $first['mobile'] = 1;
        $visits[0] = $first;
        $story['visits'] = $visits;
        file_put_contents($folder . '/stories/qa-small.json', json_encode($story, JSON_THROW_ON_ERROR));

        $tester = $this->runFill($folder);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $pageId = $this->db->fetchOne("SELECT id FROM pages WHERE keyword_live = 'qa-demo'");
        self::assertNotFalse($pageId);
        $mobile = self::coerceInt($this->db->fetchOne(
            "SELECT COALESCE(SUM(views), 0) FROM page_views WHERE id_pages = ? AND platform = 'mobile'",
            [self::coerceInt($pageId)],
        ));
        $web = self::coerceInt($this->db->fetchOne(
            "SELECT COALESCE(SUM(views), 0) FROM page_views WHERE id_pages = ? AND platform = 'web'",
            [self::coerceInt($pageId)],
        ));
        $rows = self::coerceInt($this->db->fetchOne(
            "SELECT COUNT(*) FROM data_rows dr INNER JOIN users u ON u.id = dr.id_users WHERE u.email LIKE ?",
            ['%@demo.tpfwb.test'],
        ));
        self::assertSame($rows, $mobile);
        self::assertSame(0, $web);
        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    public function testGuestsComeFromOtherWebsites(): void
    {
        $homeId = $this->db->fetchOne("SELECT id FROM pages WHERE keyword = 'home'");
        self::assertNotFalse($homeId);
        $beforeViews = self::coerceInt($this->db->fetchOne(
            'SELECT COALESCE(SUM(views), 0) FROM page_views WHERE id_pages = ?',
            [self::coerceInt($homeId)],
        ));
        $beforeReferrers = self::coerceInt($this->db->fetchOne(
            "SELECT COALESCE(SUM(views), 0) FROM page_view_referrers WHERE referrer_host = 'qa-search.example'",
        ));

        $folder = $this->copyFixtures();
        $story = json_decode((string) file_get_contents($folder . '/stories/qa-small.json'), true);
        self::assertIsArray($story);
        $story['guest_views'] = [
            [
                'page' => 'home',
                'from_day' => 1,
                'to_day' => 2,
                'per_day' => [3, 3],
                'mobile' => 0,
                'referrers' => ['qa-search.example' => 1],
            ],
        ];
        file_put_contents($folder . '/stories/qa-small.json', json_encode($story, JSON_THROW_ON_ERROR));

        $tester = $this->runFill($folder);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $afterViews = self::coerceInt($this->db->fetchOne(
            'SELECT COALESCE(SUM(views), 0) FROM page_views WHERE id_pages = ?',
            [self::coerceInt($homeId)],
        ));
        $afterReferrers = self::coerceInt($this->db->fetchOne(
            "SELECT COALESCE(SUM(views), 0) FROM page_view_referrers WHERE referrer_host = 'qa-search.example'",
        ));
        self::assertSame(6, $afterViews - $beforeViews);
        self::assertSame(6, $afterReferrers - $beforeReferrers);
        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    public function testAnExpectedRefusal(): void
    {
        $ok = $this->runFill($this->folderWithExpectedRefusal(403));
        self::assertSame(0, $ok->getStatusCode(), $ok->getDisplay());
        $this->removeDemoFill();

        $bad = $this->runFill($this->folderWithExpectedRefusal(200));
        self::assertSame(1, $bad->getStatusCode());
        self::assertStringContainsString('GET /admin/users', $bad->getDisplay());
        self::assertStringContainsString('403', $bad->getDisplay());
        self::assertInstanceOf(NativeClock::class, Clock::get());
    }

    private function folderWithExpectedRefusal(int $expect): string
    {
        $folder = $this->copyFixtures();
        $story = json_decode((string) file_get_contents($folder . '/stories/qa-small.json'), true);
        self::assertIsArray($story);
        $story['events'] = [
            [
                'day' => 3,
                'hour' => 11,
                'as' => 'luca',
                'method' => 'GET',
                'path' => '/admin/users',
                'expect' => $expect,
            ],
        ];
        file_put_contents($folder . '/stories/qa-small.json', json_encode($story, JSON_THROW_ON_ERROR));

        return $folder;
    }

    private function runFill(string $folder): CommandTester
    {
        $tester = new CommandTester($this->application->find(self::COMMAND));
        $tester->execute(['--folder' => $folder], ['interactive' => false]);

        return $tester;
    }

    private function fixtureFolder(): string
    {
        return dirname(__DIR__, 3) . '/fixtures/demo';
    }

    private function copyFixtures(): string
    {
        $from = $this->fixtureFolder();
        $to = sys_get_temp_dir() . '/qa_demo_fill_' . bin2hex(random_bytes(4));
        $this->copyDir($from, $to);

        return $to;
    }

    private function copyDir(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        $items = scandir($from);
        self::assertIsArray($items);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $src = $from . '/' . $item;
            $dst = $to . '/' . $item;
            if (is_dir($src)) {
                $this->copyDir($src, $dst);
            } else {
                copy($src, $dst);
            }
        }
    }

    private function removeDemoFill(): void
    {
        $api = self::getContainer()->get(\App\Command\Demo\DemoApi::class);
        self::assertInstanceOf(\App\Command\Demo\DemoApi::class, $api);
        $admin = 'qa.admin@tpfwb.test';
        foreach ($this->db->fetchFirstColumn("SELECT id FROM users WHERE email LIKE '%@demo.tpfwb.test'") as $id) {
            $api->send($admin, 'DELETE', '/admin/users/' . self::coerceInt($id));
        }
        $actionId = $this->db->fetchOne("SELECT id FROM actions WHERE name = 'qa-demo-remind' ORDER BY id DESC LIMIT 1");
        if (is_numeric($actionId)) {
            $api->send($admin, 'DELETE', '/admin/actions/' . self::coerceInt($actionId));
        }
        $pageId = $this->db->fetchOne("SELECT id FROM pages WHERE keyword_live = 'qa-demo'");
        if (is_numeric($pageId)) {
            $pageKey = self::coerceInt($pageId);
            $api->send($admin, 'POST', '/admin/pages/' . $pageKey . '/lock', []);
            $page = $api->send($admin, 'GET', '/admin/pages/' . $pageKey);
            $version = is_array($page) && is_numeric($page['draft_version'] ?? null) ? self::coerceString($page['draft_version']) : '1';
            $api->send($admin, 'DELETE', '/admin/pages/' . $pageKey, null, ['X-Page-Version' => $version]);
        }
        $groupId = $this->db->fetchOne("SELECT id FROM `groups` WHERE name = 'qa_demo' AND deleted_at IS NULL");
        if (is_numeric($groupId)) {
            $api->send($admin, 'DELETE', '/admin/groups/' . self::coerceInt($groupId));
        }
    }

    private function demoUserCount(): int
    {
        return self::coerceInt($this->db->fetchOne("SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.tpfwb.test'"));
    }

    private function userCount(): int
    {
        return self::coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM users'));
    }
}
