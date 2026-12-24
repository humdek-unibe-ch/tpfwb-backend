<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Mercure;

use App\Service\Mercure\SubscriberTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The token a client subscribes to the hub with: a Mercure 1.0 access token (RFC 9068) that names
 * exactly the topics the caller was granted.
 */
final class SubscriberTokenFactoryTest extends TestCase
{
    private const HUB = 'https://site.example.org/.well-known/mercure';
    private const PERSON = '0b0f6f0e-3c0a-4c55-9d0c-5f5f0a3f7a11';
    private const NOW = '2026-12-24 10:00:00 UTC';
    private const LIFETIME = 900;

    public function testATokenGrantsOnlyItsTopics(): void
    {
        $topics = ['https://tpfwb.app/sync/public', 'https://tpfwb.app/sync/users/' . self::PERSON];

        [$header, $claims] = $this->decode($this->factory()->create($topics, self::PERSON));

        self::assertSame('at+jwt', $header['typ'] ?? null);
        self::assertSame([[
            'type' => 'https://mercure.rocks/authorization-detail',
            'actions' => ['subscribe'],
            'topics' => [['match' => $topics[0]], ['match' => $topics[1]]],
        ]], $claims['authorization_details'] ?? null);
        self::assertSame('https://tpfwb.internal', $claims['iss'] ?? null);
        self::assertSame(self::HUB, $claims['aud'] ?? null);
        self::assertSame(self::PERSON, $claims['sub'] ?? null);
        self::assertSame('tpfwb-backend', $claims['client_id'] ?? null);
        $now = (new \DateTimeImmutable(self::NOW))->getTimestamp();
        self::assertSame($now, $claims['iat'] ?? null);
        self::assertSame($now + self::LIFETIME, $claims['exp'] ?? null);
        self::assertArrayNotHasKey('mercure', $claims, 'The claim of protocol 0.x is gone.');
    }

    public function testTwoTokensDiffer(): void
    {
        $factory = $this->factory();
        [, $first] = $this->decode($factory->create(['https://tpfwb.app/sync/public'], 'guest'));
        [, $second] = $this->decode($factory->create(['https://tpfwb.app/sync/public'], 'guest'));

        self::assertIsString($first['jti'] ?? null);
        self::assertIsString($second['jti'] ?? null);
        self::assertNotSame($first['jti'], $second['jti']);
    }

    #[DataProvider('refusedNumbersOfTopics')]
    public function testATokenWithoutTopicsOrWithMoreThanTheHubTakesIsNotMade(int $number): void
    {
        $topics = array_map(static fn (int $i): string => 'https://tpfwb.app/sync/groups/' . $i, $number === 0 ? [] : range(1, $number));

        $this->expectException(\InvalidArgumentException::class);
        $this->factory()->create($topics, self::PERSON);
    }

    /** @return iterable<string, array{int}> */
    public static function refusedNumbersOfTopics(): iterable
    {
        yield 'none' => [0];
        yield 'one more than the hub takes' => [101];
    }

    private function factory(): SubscriberTokenFactory
    {
        return new SubscriberTokenFactory(new MockClock(self::NOW), self::HUB, '!ChangeThisTestMercureHubJWTSecretKey!', self::LIFETIME);
    }

    /** @return array{array<mixed>, array<mixed>} header and claims */
    private function decode(string $jwt): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts, 'A JWT has three parts.');
        $decoded = [];
        foreach ([$parts[0], $parts[1]] as $part) {
            $value = json_decode((string) base64_decode(strtr($part, '-_', '+/'), true), true);
            self::assertIsArray($value);
            $decoded[] = $value;
        }

        return [$decoded[0], $decoded[1]];
    }
}
