<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Service\Action\ActionScheduleCalculatorService;
use App\Service\Action\ActionScheduleContext;
use App\Service\Action\ActionScheduleException;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use App\Util\ActionConfig;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Repeat-until-date schedules (F744): dates stay on the local clock, a passed deadline plans nothing, and two
 * recipients keep their own local 20:00.
 */
#[PhpUnitGroup('time-sensitive')]
final class ActionRepeatUntilDateTest extends QaKernelTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithActionPlanning;

    public function testDailyKeepsTheLocalTime(): void
    {
        $this->assertLocalDates(
            '2027-03-26 09:00:00',
            [
                ActionConfig::DEADLINE => '2027-03-30 23:00',
                ActionConfig::FREQUENCY => 'day',
                ActionConfig::SCHEDULE_AT => '20:00',
            ],
            [
                '2027-03-26 20:00',
                '2027-03-27 20:00',
                '2027-03-28 20:00',
                '2027-03-29 20:00',
                '2027-03-30 20:00',
            ],
        );
    }

    public function testMonthDays(): void
    {
        $this->assertLocalDates(
            '2027-01-10 09:00:00',
            [
                ActionConfig::DEADLINE => '2027-03-20',
                ActionConfig::FREQUENCY => 'month',
                ActionConfig::DAYS_OF_MONTH => [1, 15],
                ActionConfig::SCHEDULE_AT => '09:00',
            ],
            [
                '2027-01-15 09:00',
                '2027-02-01 09:00',
                '2027-02-15 09:00',
                '2027-03-01 09:00',
                '2027-03-15 09:00',
            ],
        );
    }

    public function testEverySecondWeek(): void
    {
        $this->assertLocalDates(
            '2027-01-10 09:00:00',
            [
                ActionConfig::DEADLINE => '2027-02-10',
                ActionConfig::FREQUENCY => 'week',
                ActionConfig::DAYS_OF_WEEK => ['Monday'],
                ActionConfig::REPEAT_EVERY => 2,
                ActionConfig::SCHEDULE_AT => '09:00',
            ],
            [
                '2027-01-11 09:00',
                '2027-01-25 09:00',
                '2027-02-08 09:00',
            ],
        );
    }

    public function testShortlyAfterMidnight(): void
    {
        $this->assertLocalDates(
            '2027-01-13 09:00:00',
            [
                ActionConfig::DEADLINE => '2027-01-31',
                ActionConfig::FREQUENCY => 'week',
                ActionConfig::DAYS_OF_WEEK => ['Monday'],
                ActionConfig::SCHEDULE_AT => '00:30',
            ],
            [
                '2027-01-18 00:30',
                '2027-01-25 00:30',
            ],
        );
    }

    public function testATimeThatHasPassedStartsTomorrow(): void
    {
        $this->assertLocalDates(
            '2027-01-10 21:30:00',
            [
                ActionConfig::DEADLINE => '2027-01-12 23:00',
                ActionConfig::FREQUENCY => 'day',
                ActionConfig::SCHEDULE_AT => '20:00',
            ],
            [
                '2027-01-11 20:00',
                '2027-01-12 20:00',
            ],
        );
    }

    /** Without a time of its own the action starts now, whatever second the form was sent in. */
    public function testWithoutATimeItStartsToday(): void
    {
        $this->assertLocalDates(
            '2027-01-10 10:15:30',
            [
                ActionConfig::DEADLINE => '2027-01-12 23:00',
                ActionConfig::FREQUENCY => 'day',
            ],
            [
                '2027-01-10 10:15',
                '2027-01-11 10:15',
                '2027-01-12 10:15',
            ],
        );
    }

    public function testAPassedDeadlinePlansNothing(): void
    {
        $this->freezeZurich('2027-01-10 09:00:00');
        $user = $this->participantIn('until.past', 'Europe/Zurich');
        $action = $this->action('qa_until_past', $this->config(
            [$this->block('qauntilblockpast', [$this->emailJob('qauntiljobpastxx')])],
            [
                ActionConfig::REPEAT_UNTIL_DATE => true,
                ActionConfig::REPEATER_UNTIL_DATE => [
                    ActionConfig::DEADLINE => '2027-01-01 23:00',
                    ActionConfig::FREQUENCY => 'day',
                    ActionConfig::SCHEDULE_AT => '20:00',
                ],
            ],
        ));

        $this->saveRecord($user);

        self::assertCount(0, $this->jobRows((int) $action->getId()), 'A passed deadline plans no mail job.');
        $logs = $this->triggerLogRows((int) $action->getId());
        self::assertNotSame([], $logs);
        $outcome = $this->json($logs[0]['outcome'] ?? null);
        self::assertSame(ActionScheduleException::NO_MATCHING_DATE, $outcome['reason'] ?? null);
    }

    public function testRecipientsInTwoTimezones(): void
    {
        $this->freezeZurich('2027-01-10 09:00:00');
        $group = (new GroupFactory($this->em))->createGroup('qa_until_two_zones');
        $zurich = $this->participantIn('until.zurich', 'Europe/Zurich', [$group]);
        $newYork = $this->participantIn('until.newyork', 'America/New_York', [$group]);
        $action = $this->action('qa_until_two_zones', $this->config(
            [$this->block('qauntilblockzone', [$this->emailJob('qauntiljobzonexx')])],
            [
                ActionConfig::REPEAT_UNTIL_DATE => true,
                ActionConfig::REPEATER_UNTIL_DATE => [
                    ActionConfig::DEADLINE => '2027-01-12 23:00',
                    ActionConfig::FREQUENCY => 'day',
                    ActionConfig::SCHEDULE_AT => '20:00',
                ],
                ActionConfig::TARGET_GROUPS => true,
                ActionConfig::SELECTED_TARGET_GROUPS => ['qa_until_two_zones'],
            ],
        ));

        $this->saveRecord($zurich);

        $jobs = $this->jobRows((int) $action->getId());
        self::assertCount(6, $jobs, 'Three days for each of the two recipients.');

        foreach ([$zurich, $newYork] as $recipient) {
            $zone = new \DateTimeZone($recipient === $zurich ? 'Europe/Zurich' : 'America/New_York');
            $seen = [];
            foreach ($jobs as $job) {
                if (self::coerceInt($job['id_users'] ?? 0) !== (int) $recipient->getId()) {
                    continue;
                }
                $utc = new \DateTimeImmutable(self::asString($job['date_to_be_executed'] ?? ''), new \DateTimeZone('UTC'));
                $local = $utc->setTimezone($zone);
                self::assertSame('20:00', $local->format('H:i'), 'Each job is at 20:00 in the recipient timezone.');
                $stamp = $local->format('Y-m-d H:i');
                self::assertArrayNotHasKey($stamp, $seen, 'No two jobs of one person share a local time.');
                $seen[$stamp] = true;
            }
            self::assertCount(3, $seen, 'Each recipient has 3 jobs.');
        }
    }

    /**
     * @param array<string, mixed> $repeater
     * @param list<string> $expectedLocal
     */
    private function assertLocalDates(string $nowLocal, array $repeater, array $expectedLocal): void
    {
        $zone = new \DateTimeZone('Europe/Zurich');
        $now = new \DateTimeImmutable($nowLocal, $zone);
        $dates = (new ActionScheduleCalculatorService())->calculateDates(
            [
                ActionConfig::REPEAT_UNTIL_DATE => true,
                ActionConfig::REPEATER_UNTIL_DATE => $repeater,
            ],
            [],
            $now,
            ActionScheduleContext::forTimezone('Europe/Zurich', $now),
        );

        $local = [];
        foreach ($dates as $date) {
            $local[] = $date->setTimezone($zone)->format('Y-m-d H:i');
        }
        self::assertSame($expectedLocal, $local);
        foreach ($dates as $date) {
            self::assertSame('UTC', $date->getTimezone()->getName());
        }
    }

    private function freezeZurich(string $local): void
    {
        $instant = new \DateTimeImmutable($local, new \DateTimeZone('Europe/Zurich'));
        static::mockTime('@' . $instant->getTimestamp());
    }
}
