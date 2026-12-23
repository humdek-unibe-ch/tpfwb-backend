<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\ConditionService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Clock conditions and `valid_until` follow the participant's timezone
 * (CMS default for a guest), stored as UTC.
 */
final class ConditionLocalClockTest extends QaWebTestCase
{
    use ClockSensitiveTrait;

    private const LANGUAGE_ID = 1;
    private const FROM_18 = '{">=":[{"var":"current_time"},"18:00"]}';

    private ConditionService $conditions;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conditions = $this->service(ConditionService::class);
        $em = $this->service(\Doctrine\ORM\EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testATimeConditionUsesTheParticipantsTimezone(): void
    {
        static::mockTime('2027-01-13 17:30:00');
        $zurich = $this->participant('qa.clock.zurich@tpfwb.test', 'Europe/Zurich');
        $newYork = $this->participant('qa.clock.newyork@tpfwb.test', 'America/New_York');
        $rule = ['>=' => [['var' => 'current_time'], '18:00']];

        self::assertTrue($this->conditions->evaluateCondition($rule, (int) $zurich->getId(), 'qa_section', 1)['result']);
        self::assertFalse($this->conditions->evaluateCondition($rule, (int) $newYork->getId(), 'qa_section', 1)['result']);
    }

    public function testTheLocalDateChangesAtLocalMidnight(): void
    {
        static::mockTime('2027-01-13 23:30:00');
        $zurich = $this->participant('qa.clock.zurich.date@tpfwb.test', 'Europe/Zurich');
        $rule = ['==' => [['var' => 'current_date'], '2027-01-14']];

        self::assertTrue($this->conditions->evaluateCondition($rule, (int) $zurich->getId(), 'qa_section', 1)['result']);
    }

    public function testAGuestUsesTheCmsTimezone(): void
    {
        static::mockTime('2027-01-13 17:30:00');
        self::assertSame('Europe/Zurich', $this->service(CmsPreferenceService::class)->getDefaultTimezoneCode());
        $rule = ['>=' => [['var' => 'current_time'], '18:00']];

        self::assertTrue($this->conditions->evaluateCondition($rule, null, 'qa_section', 1)['result']);
    }

    public function testValidUntilIsTheLocalMoment(): void
    {
        static::mockTime('2027-01-13 16:00:00');
        $user = $this->participant('qa.clock.zurich.page@tpfwb.test', 'Europe/Zurich');
        $token = $this->loginAs('qa.clock.zurich.page@tpfwb.test');
        $page = $this->publishedPage('qa_clock_local_until');

        $until = $this->validUntil($page, $token);

        self::assertSame('2027-01-13T17:00:00Z', $until);
        unset($user);
    }

    private function participant(string $email, string $zone): User
    {
        $em = $this->service(\Doctrine\ORM\EntityManagerInterface::class);
        $factory = new UserFactory(
            $em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $user = $factory->createUser($email);
        $lookup = $em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::TIMEZONES,
            'lookupCode' => $zone,
        ]);
        self::assertInstanceOf(Lookup::class, $lookup);
        $user->setTimezone($lookup);
        $em->flush();

        return $user;
    }

    private function publishedPage(string $name): Page
    {
        $page = $this->pages->createPage($name, true);
        $section = $this->pages->createSection($name . '_text', 'text');
        $this->pages->linkSectionToPage($page, $section, 10);
        $this->pages->setSectionField($section, 'text', 'Evening', self::LANGUAGE_ID);
        $this->pages->setSectionField($section, 'condition', self::FROM_18);
        $this->service(\Doctrine\ORM\EntityManagerInterface::class)->flush();
        $this->pages->invalidatePageScopedCaches();
        $this->actAsAdmin();
        $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        $this->pages->invalidatePageScopedCaches();

        return $page;
    }

    private function validUntil(Page $page, string $token): ?string
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/by-keyword/' . $page->getKeyword() . '?language_id=' . self::LANGUAGE_ID,
            null,
            $token,
        ));
        $sync = $data['sync'] ?? null;
        self::assertIsArray($sync);

        return is_string($sync['valid_until'] ?? null) ? $sync['valid_until'] : null;
    }

    private function actAsAdmin(): void
    {
        $em = $this->service(\Doctrine\ORM\EntityManagerInterface::class);
        $admin = $em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }
}
