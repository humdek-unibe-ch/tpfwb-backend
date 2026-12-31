<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Builds the ordered moments of every story from a seeded draw.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[Exclude]
final class DemoTimeline
{
    /** @var array<string, mixed> */
    private array $names = ['first' => ['Alex'], 'last' => ['Demo']];

    /** @var array<string, mixed> */
    private array $texts = [];

    /** @var array<string, mixed> */
    private array $accounts = ['password' => 'DemoPass!2026', 'admin' => ['email' => 'admin@demo.tpfwb.test', 'name' => 'Admin'], 'staff' => []];

    private int $nextNumber = 1;

    public function __construct(
        private readonly ?DemoApi $api,
        private readonly DemoReferences $refs,
        private readonly string $folder,
    ) {
        $this->storyStart = new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'));
        $this->names = $this->readJson($folder . '/names.json', $this->names);
        $this->texts = $this->readJson($folder . '/texts.json', $this->texts);
        $this->accounts = $this->readJson($folder . '/accounts.json', $this->accounts);
        $adminEmail = is_array($this->accounts['admin'] ?? null) && is_string($this->accounts['admin']['email'] ?? null)
            ? $this->accounts['admin']['email']
            : 'admin@demo.tpfwb.test';
        $accountMap = ['admin' => $adminEmail];
        $staffRows = $this->accounts['staff'] ?? [];
        if (is_array($staffRows)) {
            foreach ($staffRows as $staff) {
                if (is_array($staff) && is_string($staff['key'] ?? null) && is_string($staff['email'] ?? null)) {
                    $accountMap[$staff['key']] = $staff['email'];
                }
            }
        }
        $this->refs->rememberAccounts($accountMap);
    }

    public function password(): string
    {
        return is_string($this->accounts['password'] ?? null) ? $this->accounts['password'] : 'DemoPass!2026';
    }

    public function adminEmail(): string
    {
        return is_array($this->accounts['admin'] ?? null) && is_string($this->accounts['admin']['email'] ?? null)
            ? $this->accounts['admin']['email']
            : 'admin@demo.tpfwb.test';
    }

    /**
     * @param list<DemoStory> $stories
     *
     * @return list<DemoMoment>
     */
    public function moments(array $stories, \DateTimeImmutable $now): array
    {
        $moments = [];
        $order = 0;
        foreach ($stories as $story) {
            $start = $this->startOf($story, $now);
            $setupIndex = 0;
            foreach ($story->setup() as $entry) {
                $at = $start->modify('+' . $setupIndex . ' minutes');
                ++$setupIndex;
                if ($at > $now) {
                    continue;
                }
                $moments[] = new DemoMoment($at, $order++, function () use ($entry, $start, $story): void {
                    $this->runSetup($entry, $start, $story->name());
                }, $story->name() . ' setup');
            }

            foreach ($story->people() as $set) {
                $this->addPeople($moments, $order, $story, $set, $start, $now, false);
            }
            foreach ($story->cast() as $member) {
                $this->addCast($moments, $order, $story, $member, $start, $now);
            }
            foreach ($story->events() as $event) {
                $day = is_numeric($event['day'] ?? null) ? (int) $event['day'] : 0;
                $hour = is_numeric($event['hour'] ?? null) ? (int) $event['hour'] : 0;
                $minute = is_numeric($event['minute'] ?? null) ? (int) $event['minute'] : 0;
                $at = $start->modify('+' . $day . ' days')->setTime($hour, $minute);
                if ($at > $now) {
                    continue;
                }
                $moments[] = new DemoMoment($at, $order++, function () use ($event, $start): void {
                    $this->runEvent($event, $start);
                }, $story->name() . ' event');
            }
            foreach ($story->guestViews() as $guest) {
                $this->addGuestViews($moments, $order, $story, $guest, $start, $now);
            }
        }

        usort($moments, static function (DemoMoment $a, DemoMoment $b): int {
            $cmp = $a->at <=> $b->at;

            return $cmp !== 0 ? $cmp : $a->order <=> $b->order;
        });

        return $moments;
    }

    /**
     * Midnight UTC of the last study day: today once everything planned for a
     * morning is over (10:00 UTC), before that yesterday.
     */
    public static function lastDay(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        $today = $utc->setTime(0, 0);

        return $utc >= $today->setTime(10, 0) ? $today : $today->modify('-1 day');
    }

    public function peopleCreated(): int
    {
        return $this->nextNumber - 1;
    }

    /**
     * @param list<DemoMoment>     $moments
     * @param array<string, mixed> $set
     */
    private function addPeople(
        array &$moments,
        int &$order,
        DemoStory $story,
        array $set,
        \DateTimeImmutable $start,
        \DateTimeImmutable $now,
        bool $castMode,
    ): void {
        unset($castMode);
        $key = is_string($set['key'] ?? null) ? $set['key'] : 'people';
        $count = is_numeric($set['count'] ?? null) ? (int) $set['count'] : 0;
        for ($i = 0; $i < $count; ++$i) {
            $number = $this->nextNumber++;
            $draw = DemoDraw::randomizer($story->name(), $key, $number);
            $language = DemoDraw::weighted($draw, $this->stringMap($set['languages'] ?? ['en-GB' => 1]));
            $profile = DemoDraw::weighted($draw, $this->stringMap($set['profiles'] ?? ['steady' => 1]));
            $joinDays = is_array($set['join_days'] ?? null) ? $set['join_days'] : [0, 0];
            $joinFrom = is_numeric($joinDays[0] ?? null) ? (int) $joinDays[0] : 0;
            $joinTo = is_numeric($joinDays[1] ?? null) ? (int) $joinDays[1] : $joinFrom;
            $join = $draw->getInt(min($joinFrom, $joinTo), max($joinFrom, $joinTo));
            $first = $this->pickName($draw, 'first');
            $last = $this->pickName($draw, 'last');
            $person = [
                'key' => $key . '-' . $number,
                'people' => $key,
                'first' => $first,
                'last' => $last,
                'language' => $language,
                'join_day' => $join,
                'profile' => $profile,
                'groups' => $set['groups'] ?? [],
                'test' => (bool) ($set['test'] ?? false),
                'invited' => (bool) ($set['invited'] ?? false),
                'never_visits' => false,
                'skip_days' => [],
                'until_day' => null,
                'number' => $number,
                'cast' => false,
            ];
            $this->addPersonMoments($moments, $order, $story, $person, $draw, $start, $now);
        }
    }

    /**
     * @param list<DemoMoment>     $moments
     * @param array<string, mixed> $member
     */
    private function addCast(
        array &$moments,
        int &$order,
        DemoStory $story,
        array $member,
        \DateTimeImmutable $start,
        \DateTimeImmutable $now,
    ): void {
        $peopleKey = is_string($member['people'] ?? null) ? $member['people'] : 'people';
        $set = ['groups' => [], 'test' => false, 'invited' => false];
        foreach ($story->people() as $candidate) {
            if (($candidate['key'] ?? null) === $peopleKey) {
                $set = $candidate;
                break;
            }
        }
        $number = $this->nextNumber++;
        $castKey = is_string($member['key'] ?? null) ? $member['key'] : 'cast-' . $number;
        $draw = DemoDraw::randomizer($story->name(), $peopleKey, $number);
        $person = [
            'key' => $castKey,
            'people' => $peopleKey,
            'first' => is_string($member['first'] ?? null) ? $member['first'] : 'Cast',
            'last' => is_string($member['last'] ?? null) ? $member['last'] : 'Member',
            'language' => is_string($member['language'] ?? null) ? $member['language'] : 'en-GB',
            'join_day' => is_numeric($member['join_day'] ?? null) ? (int) $member['join_day'] : 0,
            'profile' => 'steady',
            'groups' => $member['groups'] ?? ($set['groups'] ?? []),
            'test' => (bool) ($member['test'] ?? ($set['test'] ?? false)),
            'invited' => (bool) ($member['invited'] ?? ($set['invited'] ?? false)),
            'never_visits' => (bool) ($member['never_visits'] ?? false),
            'skip_days' => is_array($member['skip_days'] ?? null) ? $member['skip_days'] : [],
            'until_day' => array_key_exists('until_day', $member) && is_numeric($member['until_day']) ? (int) $member['until_day'] : null,
            'number' => $number,
            'cast' => true,
            'email' => is_string($member['email'] ?? null) ? $member['email'] : null,
        ];
        $this->addPersonMoments($moments, $order, $story, $person, $draw, $start, $now);
    }

    /**
     * @param list<DemoMoment>     $moments
     * @param array<string, mixed> $person
     */
    private function addPersonMoments(
        array &$moments,
        int &$order,
        DemoStory $story,
        array $person,
        \Random\Randomizer $draw,
        \DateTimeImmutable $start,
        \DateTimeImmutable $now,
    ): void {
        $first = $this->text($person['first'] ?? null, 'Person');
        $last = $this->text($person['last'] ?? null, 'Demo');
        $number = $this->intOf($person['number'] ?? null);
        $key = $this->text($person['key'] ?? null, 'person');
        $peopleKey = $this->text($person['people'] ?? null, 'people');
        $email = is_string($person['email'] ?? null) && $person['email'] !== ''
            ? strtolower($person['email'])
            : DemoDraw::email($first, $last, $number);
        $joinDay = $this->intOf($person['join_day'] ?? null);
        $createdAt = $start->modify('+' . $joinDay . ' days')->setTime(9, 0);
        if ($createdAt <= $now) {
            $moments[] = new DemoMoment($createdAt, $order++, function () use ($person, $email, $start): void {
                $this->createPerson($person, $email, $start);
            }, $story->name() . ' create ' . $key);
        }
        if ($person['cast'] === true) {
            $this->refs->rememberPerson($key, $number, $email);
        }
        $this->refs->rememberSet($peopleKey, $email);

        if (($person['invited'] ?? false) === true || ($person['never_visits'] ?? false) === true) {
            return;
        }

        $visits = [];
        foreach ($story->visits() as $visit) {
            if (($visit['people'] ?? null) !== $person['people']) {
                continue;
            }
            foreach ($this->visitDays($visit, $person, $draw) as $day => $when) {
                $visits[] = ['visit' => $visit, 'day' => $day, 'at' => $when, 'answers' => $this->answers($visit, $person, $draw, $start, $day), 'minutes' => $draw->getInt(1, 6)];
            }
        }
        usort($visits, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        if ($visits === []) {
            return;
        }
        $first = $visits[0]['at']->modify('-2 minutes');
        $last = $visits[count($visits) - 1]['at']->modify('-2 minutes');
        if ($first <= $now) {
            $moments[] = new DemoMoment($first, $order++, function () use ($email): void {
                $this->api()->login($email, $this->password());
            }, $story->name() . ' login ' . $key);
        }
        if ($last != $first && $last <= $now) {
            $moments[] = new DemoMoment($last, $order++, function () use ($email): void {
                $this->api()->login($email, $this->password());
            }, $story->name() . ' login last ' . $key);
        }
        foreach ($visits as $planned) {
            if ($planned['at'] > $now) {
                continue;
            }
            $moments[] = new DemoMoment($planned['at'], $order++, function () use ($planned, $email, $start): void {
                $this->runVisit($planned, $email, $start);
            }, $story->name() . ' visit ' . $key);
        }
    }

    /**
     * @param array<string, mixed> $visit
     * @param array<string, mixed> $person
     *
     * @return array<int, \DateTimeImmutable>
     */
    private function visitDays(array $visit, array $person, \Random\Randomizer $draw): array
    {
        $join = $this->intOf($person['join_day'] ?? null);
        $until = $person['until_day'];
        $skip = [];
        $skipDays = $person['skip_days'] ?? [];
        if (is_array($skipDays)) {
            foreach ($skipDays as $skipDay) {
                if (is_numeric($skipDay)) {
                    $skip[(int) $skipDay] = true;
                }
            }
        }
        $hours = is_array($visit['hours'] ?? null) ? $visit['hours'] : [17, 22];
        $hourFrom = is_numeric($hours[0] ?? null) ? (int) $hours[0] : 17;
        $hourTo = is_numeric($hours[1] ?? null) ? (int) $hours[1] : 22;
        $days = [];
        if (array_key_exists('on_day', $visit) && is_numeric($visit['on_day'])) {
            $onDay = (int) $visit['on_day'];
            if ($person['cast'] === true || $join >= $onDay) {
                return [];
            }
            $days[] = $onDay;
        } elseif (($visit['once'] ?? false) === true) {
            $after = is_numeric($visit['after_days'] ?? null) ? (int) $visit['after_days'] : 0;
            $days[] = $join + $after;
        } else {
            $every = is_numeric($visit['every_days'] ?? null) ? max(1, (int) $visit['every_days']) : 1;
            $for = is_numeric($visit['for_days'] ?? null) ? (int) $visit['for_days'] : 1;
            for ($d = 0; $d < $for; $d += $every) {
                $days[] = $join + $d;
            }
        }
        $profile = $this->text($person['profile'] ?? null, 'steady');
        $stops = is_array($visit['stops_after_days'] ?? null) ? $visit['stops_after_days'] : [];
        $stopAfter = is_numeric($stops[$profile] ?? null) ? (int) $stops[$profile] : null;
        $chanceMap = is_array($visit['chance'] ?? null) ? $visit['chance'] : [];
        $chance = is_numeric($chanceMap[$profile] ?? null) ? (float) $chanceMap[$profile] : 1.0;
        $out = [];
        foreach ($days as $day) {
            if ($until !== null && $day > $until) {
                continue;
            }
            if (isset($skip[$day])) {
                continue;
            }
            if ($stopAfter !== null && ($day - $join) > $stopAfter) {
                continue;
            }
            $happens = $person['cast'] === true || DemoDraw::unit($draw) < $chance;
            if (!$happens) {
                continue;
            }
            $minute = $draw->getInt($hourFrom * 60, max($hourFrom * 60, $hourTo * 60 - 1));
            $zurich = new \DateTimeZone('Europe/Zurich');
            $utc = new \DateTimeZone('UTC');
            $base = $this->dayStartUtc($day);
            $localDay = $base->setTimezone($zurich)->setTime(intdiv($minute, 60), $minute % 60);
            $out[$day] = $localDay->setTimezone($utc);
        }

        return $out;
    }

    /** Study day numbers are counted from the story start; visit clock time is Zurich. */
    private \DateTimeImmutable $storyStart;

    private function dayStartUtc(int $day): \DateTimeImmutable
    {
        return $this->storyStart->modify('+' . $day . ' days');
    }

    /**
     * @param array<string, mixed> $visit
     * @param array<string, mixed> $person
     *
     * @return array<string, mixed>
     */
    private function answers(array $visit, array $person, \Random\Randomizer $draw, \DateTimeImmutable $start, int $day): array
    {
        $answers = [];
        $spec = is_array($visit['answers'] ?? null) ? $visit['answers'] : [];
        foreach ($spec as $field => $rule) {
            if (!is_string($field) || !is_array($rule)) {
                continue;
            }
            $chance = is_numeric($rule['chance'] ?? null) ? (float) $rule['chance'] : 1.0;
            if (isset($rule['chance']) && $person['cast'] !== true && DemoDraw::unit($draw) >= $chance) {
                continue;
            }
            if (isset($rule['int']) && is_array($rule['int'])) {
                $from = is_numeric($rule['int'][0] ?? null) ? (int) $rule['int'][0] : 1;
                $to = is_numeric($rule['int'][1] ?? null) ? (int) $rule['int'][1] : $from;
                $answers[$field] = (string) $draw->getInt(min($from, $to), max($from, $to));
            } elseif (isset($rule['choice']) && is_array($rule['choice']) && $rule['choice'] !== []) {
                $pick = $rule['choice'][$draw->getInt(0, count($rule['choice']) - 1)];
                $answers[$field] = is_string($pick) || is_int($pick) || is_float($pick) ? (string) $pick : '';
            } elseif (isset($rule['text']) && is_string($rule['text'])) {
                $answers[$field] = $rule['text'];
            } elseif (isset($rule['from']) && is_string($rule['from'])) {
                $answers[$field] = $this->textFrom($rule['from'], $this->text($person['language'] ?? null), $draw);
            } elseif (isset($rule['date_in_days']) && is_array($rule['date_in_days'])) {
                $from = is_numeric($rule['date_in_days'][0] ?? null) ? (int) $rule['date_in_days'][0] : 0;
                $to = is_numeric($rule['date_in_days'][1] ?? null) ? (int) $rule['date_in_days'][1] : $from;
                $ahead = $draw->getInt(min($from, $to), max($from, $to));
                $answers[$field] = $start->modify('+' . ($day + $ahead) . ' days')->format('Y-m-d');
                if (isset($rule['time']) && is_array($rule['time']) && $rule['time'] !== []) {
                    $time = $rule['time'][$draw->getInt(0, count($rule['time']) - 1)];
                    $answers[$field] .= ' ' . (is_string($time) ? $time : '12:00');
                }
            }
        }

        return $answers;
    }

    /**
     * @param array<string, mixed> $person
     */
    private function createPerson(array $person, string $email, \DateTimeImmutable $start): void
    {
        $groupIds = [];
        $groups = $person['groups'] ?? [];
        if (is_array($groups)) {
            foreach ($groups as $group) {
                if (is_string($group)) {
                    $resolved = $this->refs->resolve('${group:' . $group . '}', $start);
                    if (is_int($resolved)) {
                        $groupIds[] = $resolved;
                    }
                }
            }
        }
        $languageName = $this->text($person['language'] ?? null, 'en-GB');
        $language = $this->refs->resolve('${language:' . $languageName . '}', $start);
        $body = [
            'email' => $email,
            'name' => trim($this->text($person['first'] ?? null, 'Person') . ' ' . $this->text($person['last'] ?? null, 'Demo')),
            'user_name' => substr(strstr($email, '@', true) ?: $email, 0, 100),
            'id_languages' => is_int($language) ? $language : throw new \RuntimeException('Unknown reference ${language:' . $languageName . '}'),
            'group_ids' => $groupIds,
            'is_test' => ($person['test'] ?? false) === true,
        ];
        if (($person['invited'] ?? false) !== true) {
            $body['password'] = $this->password();
        }
        $this->api()->send($this->adminEmail(), 'POST', '/admin/users', $body);
        if (($person['cast'] ?? false) === true) {
            $this->refs->rememberPerson($this->text($person['key'] ?? null, 'person'), $this->intOf($person['number'] ?? null), $email);
        }
    }

    /**
     * @param array{visit: array<string, mixed>, day: int, at: \DateTimeImmutable, answers: array<string, mixed>, minutes: int} $planned
     */
    private function runVisit(array $planned, string $email, \DateTimeImmutable $start): void
    {
        $visit = $planned['visit'];
        $pageKeyword = $this->text($visit['page'] ?? null);
        $page = $this->refs->resolve('${page:' . $pageKeyword . '}', $start);
        $section = $this->refs->resolve('${section:' . $this->text($visit['section'] ?? null) . '}', $start);
        if (array_key_exists('mobile', $visit)) {
            $share = is_numeric($visit['mobile']) ? (float) $visit['mobile'] : 0.0;
            $headers = ['X-Page-View' => '1'];
            if (crc32($email) % 100 < $share * 100) {
                $headers['X-Client-Type'] = 'mobile';
                $headers['X-Client-Version'] = '0.1.0';
            }
            $this->api()->send($email, 'GET', '/pages/by-keyword/' . $pageKeyword, null, $headers);
        }
        $this->api()->send($email, 'POST', '/forms/submit', [
            'page_id' => $page,
            'section_id' => $section,
            'form_data' => $planned['answers'] === [] ? ['mood' => '5'] : $planned['answers'],
        ]);
        if (($visit['activity'] ?? false) === true && is_int($page) && is_int($section)) {
            $version = $this->refs->publishedVersion($page);
            $started = $planned['at'];
            $minutes = $planned['minutes'];
            $ended = $started->modify('+' . $minutes . ' minutes');
            $this->api()->send($email, 'POST', '/activity/events', [
                'events' => [
                    [
                        'client_event_id' => DemoDraw::uuid($email . $started->format('c') . 'view'),
                        'session_id' => DemoDraw::uuid($email . 'session'),
                        'kind' => 'page_view',
                        'page_id' => $page,
                        'page_ref' => 'page:' . $page . '@v' . $version,
                        'started_at' => $started->format('Y-m-d\TH:i:s\Z'),
                        'ended_at' => $ended->format('Y-m-d\TH:i:s\Z'),
                        'visible_ms' => $minutes * 60000,
                    ],
                    [
                        'client_event_id' => DemoDraw::uuid($email . $started->format('c') . 'click'),
                        'session_id' => DemoDraw::uuid($email . 'session'),
                        'kind' => 'click',
                        'page_id' => $page,
                        'page_ref' => 'page:' . $page . '@v' . $version,
                        'section_id' => $section,
                        'started_at' => $started->format('Y-m-d\TH:i:s\Z'),
                    ],
                ],
            ]);
        }
    }

    /**
     * @param list<DemoMoment>     $moments
     * @param array<string, mixed> $guest
     */
    private function addGuestViews(
        array &$moments,
        int &$order,
        DemoStory $story,
        array $guest,
        \DateTimeImmutable $start,
        \DateTimeImmutable $now,
    ): void {
        $page = $this->text($guest['page'] ?? null);
        if ($page === '') {
            return;
        }
        $fromDay = $this->intOf($guest['from_day'] ?? null);
        $toDay = $this->intOf($guest['to_day'] ?? null, $fromDay);
        $perDay = is_array($guest['per_day'] ?? null) ? $guest['per_day'] : [0, 0];
        $min = is_numeric($perDay[0] ?? null) ? (int) $perDay[0] : 0;
        $max = is_numeric($perDay[1] ?? null) ? (int) $perDay[1] : $min;
        $mobileShare = is_numeric($guest['mobile'] ?? null) ? (float) $guest['mobile'] : 0.0;
        $referrers = is_array($guest['referrers'] ?? null) ? $this->stringMap($guest['referrers']) : [];
        for ($day = min($fromDay, $toDay); $day <= max($fromDay, $toDay); ++$day) {
            $draw = DemoDraw::randomizer($story->name(), 'guests-' . $page, $day);
            $count = $draw->getInt(min($min, $max), max($min, $max));
            for ($i = 0; $i < $count; ++$i) {
                $minute = $draw->getInt(7 * 60, 21 * 60 + 59);
                $visitor = 'demo-guest-' . $draw->getInt(1, 40);
                $mobile = DemoDraw::unit($draw) < $mobileShare;
                $referrer = $this->pickReferrer($draw, $referrers);
                $at = $start->modify('+' . $day . ' days')->setTime(intdiv($minute, 60), $minute % 60);
                if ($at > $now) {
                    continue;
                }
                $moments[] = new DemoMoment($at, $order++, function () use ($page, $visitor, $mobile, $referrer): void {
                    $this->runGuestView($page, $visitor, $mobile, $referrer);
                }, $story->name() . ' guest');
            }
        }
    }

    /**
     * @param array<string, mixed> $referrers
     */
    private function pickReferrer(\Random\Randomizer $draw, array $referrers): ?string
    {
        $pick = DemoDraw::unit($draw);
        $acc = 0.0;
        foreach ($referrers as $host => $share) {
            if ($host === '' || !is_numeric($share)) {
                continue;
            }
            $acc += (float) $share;
            if ($pick < $acc) {
                return $host;
            }
        }

        return null;
    }

    private function runGuestView(string $page, string $visitor, bool $mobile, ?string $referrer): void
    {
        $headers = [
            'X-Page-View' => '1',
            'User-Agent' => $visitor,
        ];
        if ($mobile) {
            $headers['X-Client-Type'] = 'mobile';
            $headers['X-Client-Version'] = '0.1.0';
        }
        if ($referrer !== null && $referrer !== '') {
            $headers['X-Referrer-Host'] = $referrer;
        }
        $this->api()->visit('/pages/by-keyword/' . $page, $headers);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function runSetup(array $entry, \DateTimeImmutable $start, string $storyName): void
    {
        if (($entry['make_staff'] ?? false) === true) {
            $this->makeStaff($start, $storyName);
            return;
        }
        $this->runRequest($entry, $start);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function runEvent(array $event, \DateTimeImmutable $start): void
    {
        if (isset($event['advance']) || isset($event['reset'])) {
            $as = is_string($event['as'] ?? null) ? $event['as'] : '';
            $userId = $this->actorId($as, $start);
            $body = isset($event['reset']) ? ['reset' => true] : ['advance' => $event['advance']];
            $this->api()->send($this->adminEmail(), 'POST', '/admin/users/' . $userId . '/test-clock', $body);
            return;
        }
        $this->runRequest($event, $start);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function runRequest(array $entry, \DateTimeImmutable $start): void
    {
        $as = is_string($entry['as'] ?? null) ? $entry['as'] : 'admin';
        $email = $this->actorEmail($as);
        $method = is_string($entry['method'] ?? null) ? $entry['method'] : 'GET';
        $path = is_string($entry['path'] ?? null) ? $entry['path'] : '/';
        $pathResolved = $this->refs->resolve($path, $start);
        $path = is_string($pathResolved) ? $pathResolved : (is_int($pathResolved) ? (string) $pathResolved : $path);
        $body = isset($entry['body']) ? $this->refs->resolve($entry['body'], $start) : null;
        $body = is_array($body) ? $this->stringMap($body) : null;
        if (isset($entry['bundle']) && is_string($entry['bundle'])) {
            $bundle = $this->readJson($this->folder . '/' . $entry['bundle'], []);
            $body = array_merge(['bundle' => $bundle], $body ?? []);
        }
        if (isset($entry['options']) && is_array($entry['options'])) {
            $body = $body ?? [];
            $body['options'] = $this->refs->resolve($entry['options'], $start);
        }
        if (isset($entry['body_file']) && is_string($entry['body_file'])) {
            $loaded = $this->readJson($this->folder . '/' . $entry['body_file'], []);
            $resolved = $this->refs->resolve($loaded, $start);
            $body = is_array($resolved) ? $this->stringMap($resolved) : [];
        }
        if (isset($entry['on_behalf_of'])) {
            $body = $body ?? [];
            $body['on_behalf_of'] = $this->refs->resolve($entry['on_behalf_of'], $start);
        }
        $files = [];
        if (isset($entry['files']) && is_array($entry['files'])) {
            foreach ($entry['files'] as $field => $file) {
                if (is_string($field) && is_string($file)) {
                    $files[$field] = $this->folder . '/' . $file;
                }
            }
        }
        $expect = is_numeric($entry['expect'] ?? null) ? (int) $entry['expect'] : null;
        $headers = [];
        $lockPage = is_string($entry['lock_page'] ?? null) ? $entry['lock_page'] : null;
        $pageId = null;
        if ($lockPage !== null) {
            $resolvedPage = $this->refs->resolve('${page:' . $lockPage . '}', $start);
            if (!is_int($resolvedPage)) {
                throw new \RuntimeException('Unknown reference ${page:' . $lockPage . '}');
            }
            $pageId = $resolvedPage;
            $this->api()->send($email, 'POST', '/admin/pages/' . $pageId . '/lock', []);
            $page = $this->api()->send($email, 'GET', '/admin/pages/' . $pageId);
            $version = is_array($page) && is_numeric($page['draft_version'] ?? null) ? (int) $page['draft_version'] : 1;
            $headers['X-Page-Version'] = (string) $version;
        }
        try {
            $this->api()->send($email, $method, $path, $body === null ? null : $this->stringMap($body), $headers, $files, $expect);
        } finally {
            if ($pageId !== null) {
                try {
                    $this->api()->send($email, 'DELETE', '/admin/pages/' . $pageId . '/lock');
                } catch (DemoRequestFailed $failed) {
                    // A deleted page has no lock left to give up.
                    if (!str_contains($failed->getMessage(), ': 404 ')) {
                        throw $failed;
                    }
                }
            }
        }
    }

    private function makeStaff(\DateTimeImmutable $start, string $storyName): void
    {
        $staffRows = $this->accounts['staff'] ?? [];
        if (!is_array($staffRows)) {
            return;
        }
        foreach ($staffRows as $staff) {
            if (!is_array($staff) || ($staff['story'] ?? null) !== $storyName) {
                continue;
            }
            $email = is_string($staff['email'] ?? null) ? $staff['email'] : '';
            $name = is_string($staff['name'] ?? null) ? $staff['name'] : $email;
            $roleIds = [];
            $roles = $staff['roles'] ?? [];
            if (is_array($roles)) {
                foreach ($roles as $role) {
                    if (is_string($role)) {
                        $id = $this->refs->resolve('${role:' . $role . '}', $start);
                        if (is_int($id)) {
                            $roleIds[] = $id;
                        }
                    }
                }
            }
            $groupIds = [];
            $groups = $staff['groups'] ?? [];
            if (is_array($groups)) {
                foreach ($groups as $group) {
                    if (is_string($group)) {
                        $id = $this->refs->resolve('${group:' . $group . '}', $start);
                        if (is_int($id)) {
                            $groupIds[] = $id;
                        }
                    }
                }
            }
            $this->api()->send($this->adminEmail(), 'POST', '/admin/users', [
                'email' => $email,
                'name' => $name,
                'user_name' => substr(strstr($email, '@', true) ?: $email, 0, 100),
                'password' => $this->password(),
                'role_ids' => $roleIds,
                'group_ids' => $groupIds,
            ]);
        }
    }

    private function actorEmail(string $as): string
    {
        if ($as === 'admin') {
            return $this->adminEmail();
        }
        if (isset($this->accounts['staff']) && is_array($this->accounts['staff'])) {
            foreach ($this->accounts['staff'] as $staff) {
                if (is_array($staff) && ($staff['key'] ?? null) === $as && is_string($staff['email'] ?? null)) {
                    return $staff['email'];
                }
            }
        }

        try {
            return $this->refs->emailOfPerson($as);
        } catch (\RuntimeException) {
            return $as;
        }
    }

    private function actorId(string $as, \DateTimeImmutable $start): int
    {
        $resolved = $this->refs->resolve('${person:' . $as . '}', $start);
        if (is_int($resolved)) {
            return $resolved;
        }

        return $this->refs->userIdByEmail($this->actorEmail($as));
    }

    private function startOf(DemoStory $story, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $start = self::lastDay($now)->modify('-' . $story->startDaysAgo() . ' days')->setTime(8, 0);
        $this->storyStart = $start;

        return $start;
    }

    private function api(): DemoApi
    {
        if (!$this->api instanceof DemoApi) {
            throw new \LogicException('The demo API is not available.');
        }

        return $this->api;
    }

    private function pickName(\Random\Randomizer $draw, string $kind): string
    {
        $list = is_array($this->names[$kind] ?? null) ? $this->names[$kind] : ['Demo'];
        $item = $list[$draw->getInt(0, max(0, count($list) - 1))] ?? 'Demo';

        return is_string($item) ? $item : 'Demo';
    }

    private function textFrom(string $list, string $language, \Random\Randomizer $draw): string
    {
        $byLanguage = $this->texts[$list] ?? null;
        $pool = is_array($byLanguage) ? ($byLanguage[$language] ?? $byLanguage['en-GB'] ?? ['ok']) : ['ok'];
        if (!is_array($pool) || $pool === []) {
            return 'ok';
        }
        $item = $pool[$draw->getInt(0, count($pool) - 1)];

        return is_string($item) ? $item : 'ok';
    }

    /**
     * @param array<string, mixed> $fallback
     *
     * @return array<string, mixed>
     */
    private function readJson(string $path, array $fallback): array
    {
        if (!is_file($path)) {
            return $fallback;
        }
        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $this->stringMap($decoded) : $fallback;
    }

    private function text(mixed $value, string $fallback = ''): string
    {
        return is_string($value) ? $value : $fallback;
    }

    private function intOf(mixed $value, int $fallback = 0): int
    {
        return is_numeric($value) ? (int) $value : $fallback;
    }

    /**
     * @return array<string, mixed>
     */
    private function stringMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $item) {
            $name = is_string($key) ? $key : (string) $key;
            $out[$name] = $item;
        }

        return $out;
    }
}
