<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\Service\Core\ConditionService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Behavioural coverage for {@see ConditionService::evaluateCondition()} — the
 * JSON-Logic gate behind section visibility (plan Phase 8: JSON-logic edge
 * cases). Driven anonymously with an explicit language id so the system-variable
 * branches stay deterministic.
 */
final class ConditionServiceTest extends QaKernelTestCase
{
    private ConditionService $conditions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conditions = $this->service(ConditionService::class);
    }

    public function testNullConditionPasses(): void
    {
        self::assertTrue($this->conditions->evaluateCondition(null)['result']);
    }

    public function testBooleanTrueAndFalseConditions(): void
    {
        self::assertTrue($this->conditions->evaluateCondition('true')['result']);
        self::assertFalse($this->conditions->evaluateCondition('false')['result']);
    }

    public function testInvalidJsonConditionFailsWithError(): void
    {
        $result = $this->conditions->evaluateCondition('{ not valid json', null, 'qa_section');

        self::assertFalse($result['result']);
        self::assertArrayHasKey('fields', $result);
        self::assertStringContainsString('qa_section', $this->coerceString($result['fields']));
    }

    public function testLiteralComparisonIsEvaluated(): void
    {
        self::assertTrue($this->conditions->evaluateCondition(['==' => [1, 1]])['result']);
        self::assertFalse($this->conditions->evaluateCondition(['==' => [1, 2]])['result']);
    }

    public function testLanguageSystemVariableMatchesRequestLanguage(): void
    {
        $condition = ['==' => [['var' => 'language'], 1]];

        self::assertTrue(
            $this->conditions->evaluateCondition($condition, null, 'qa_section', 1)['result'],
            'language var must equal the supplied request language id.',
        );
        self::assertFalse(
            $this->conditions->evaluateCondition($condition, null, 'qa_section', 2)['result'],
            'language var must not match a different language id.',
        );
    }

    public function testAnonymousUserHasNoGroupMembership(): void
    {
        // Anonymous visitors resolve to an empty user_group, so a group-gated
        // condition must evaluate to false rather than crash.
        $condition = ['in' => [['var' => 'user_group'], ['admin']]];

        self::assertFalse($this->conditions->evaluateCondition($condition, null, 'qa_section', 1)['result']);
    }

    public function testGroupRules(): void
    {
        $groups = new GroupFactory($this->em);
        $studyA = $groups->createGroup('qa_study_a');
        $groups->createGroup('qa_study_b');
        $factory = $this->users();
        $member = $factory->createUser('qa.cond.member@tpfwb.test', groups: [$studyA]);
        $outsider = $factory->createUser('qa.cond.outsider@tpfwb.test');
        $this->em->flush();

        $inA = ['in' => [['var' => 'user_group'], ['qa_study_a']]];
        $inAB = ['in' => [['var' => 'user_group'], ['qa_study_a', 'qa_study_b']]];
        $notA = ['!' => [$inA]];
        $notAB = ['!' => [$inAB]];

        $memberId = (int) $member->getId();
        self::assertTrue($this->conditions->evaluateCondition($inA, $memberId, 'qa_section', 1)['result']);
        self::assertTrue($this->conditions->evaluateCondition($inAB, $memberId, 'qa_section', 1)['result']);
        self::assertFalse($this->conditions->evaluateCondition($notA, $memberId, 'qa_section', 1)['result']);
        self::assertFalse($this->conditions->evaluateCondition($notAB, $memberId, 'qa_section', 1)['result']);

        foreach ([(int) $outsider->getId(), null] as $userId) {
            self::assertFalse($this->conditions->evaluateCondition($inA, $userId, 'qa_section', 1)['result']);
            self::assertFalse($this->conditions->evaluateCondition($inAB, $userId, 'qa_section', 1)['result']);
            self::assertTrue($this->conditions->evaluateCondition($notA, $userId, 'qa_section', 1)['result']);
            self::assertTrue($this->conditions->evaluateCondition($notAB, $userId, 'qa_section', 1)['result']);
        }
    }

    public function testLanguageIsOneOf(): void
    {
        $inTwoOrThree = ['in' => [['var' => 'language'], ['2', '3']]];
        $inTwelve = ['in' => [['var' => 'language'], ['12']]];

        self::assertTrue($this->conditions->evaluateCondition($inTwoOrThree, null, 'qa_section', 2)['result']);
        self::assertFalse($this->conditions->evaluateCondition($inTwelve, null, 'qa_section', 2)['result']);
    }

    public function testContainsStillWorks(): void
    {
        $contains = ['in' => ['we', ['var' => 'platform']]];

        self::assertTrue($this->conditions->evaluateCondition($contains, null, 'qa_section', 1)['result']);
    }

    /**
     * D491: an empty value fits no rule but "is empty"; the other rules of an "or" still count, and a negated group
     * with such a rule never opens.
     */
    public function testAnEmptyValueFitsNoRuleButIsEmpty(): void
    {
        // A guest has no last login; `platform` is `web`; a token nobody filled in has no value.
        $guest = ['var' => 'last_login'];
        $open = ['var' => '{{qa.missing}}'];
        $web = ['==' => [['var' => 'platform'], 'web']];
        $cases = [
            'is' => [['==' => [$guest, '3']], false],
            'is not' => [['!=' => [$guest, '3']], false],
            'less than' => [['<' => [$guest, '3']], false],
            'at most, a number' => [['<=' => [$open, 3]], false],
            'more than' => [['>' => [$open, '-1']], false],
            'the other side is empty' => [['!=' => [['var' => 'platform'], $open]], false],
            'both are empty' => [['==' => [$guest, $open]], false],
            'between' => [['<=' => ['0', $open, '9']], false],
            'not between' => [['!' => ['<=' => ['0', $open, '9']]], false],
            'one of' => [['in' => [$open, ['a', '']]], false],
            'none of' => [['!' => ['in' => [$open, ['a']]]], false],
            'contains' => [['in' => ['a', $open]], false],
            'does not contain' => [['!' => ['in' => ['a', $open]]], false],
            'is empty' => [['==' => [$open, null]], true],
            'is empty, as text' => [['==' => [$guest, '']], true],
            'is not empty' => [['!=' => [$open, null]], false],
            'is not empty, with a value' => [['!=' => [['var' => 'platform'], null]], true],
            'or, the other rule holds' => [['or' => [['<' => [$open, '3']], $web]], true],
            'and' => [['and' => [['!=' => [$open, '3']], $web]], false],
            'a negated group' => [['!' => ['and' => [['<' => [$open, '3']], $web]]], false],
            'nobody without a group is in one' => [['!' => ['in' => [['var' => 'user_group'], ['staff']]]], true],
            'zero is a value' => [['<' => ['0', 3]], true],
        ];
        foreach ($cases as $name => [$condition, $expected]) {
            $result = $this->conditions->evaluateCondition($condition, null, 'qa_section', 1);
            self::assertSame($expected, $result['result'], $name);
            self::assertArrayNotHasKey('error', $result, $name);
        }
    }

    public function testAnErrorNeverOpens(): void
    {
        $result = $this->conditions->evaluateCondition(['!' => [['qa_unknown_operation' => []]]], null, 'qa_section', 1);

        self::assertFalse($result['result']);
        self::assertTrue($result['error'] ?? false);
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
}
