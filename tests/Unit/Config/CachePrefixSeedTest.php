<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Config;

use App\DependencyInjection\Compiler\CachePrefixSeedPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * The test cache prefix includes TEST_TOKEN, so two test databases on one Redis
 * (or one filesystem pool root) never share keys (F368, F463). The pass is run on
 * a container of its own: the Unit suite has no database, and CI sets no token.
 */
final class CachePrefixSeedTest extends TestCase
{
    /** What FrameworkBundle writes as the namespace of a pool: ten characters. */
    private const NAMESPACE = 'Ab3-_xYz90';

    private string|false $tokenBefore = false;
    private mixed $envBefore = null;
    private mixed $serverBefore = null;

    protected function setUp(): void
    {
        $this->tokenBefore = getenv('TEST_TOKEN');
        $this->envBefore = $_ENV['TEST_TOKEN'] ?? null;
        $this->serverBefore = $_SERVER['TEST_TOKEN'] ?? null;
        unset($_ENV['TEST_TOKEN'], $_SERVER['TEST_TOKEN']);
        putenv('TEST_TOKEN');
    }

    protected function tearDown(): void
    {
        putenv($this->tokenBefore === false ? 'TEST_TOKEN' : 'TEST_TOKEN=' . $this->tokenBefore);
        if ($this->envBefore !== null) {
            $_ENV['TEST_TOKEN'] = $this->envBefore;
        }
        if ($this->serverBefore !== null) {
            $_SERVER['TEST_TOKEN'] = $this->serverBefore;
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tokens(): iterable
    {
        yield 'one database' => ['qa1'];
        yield 'another database' => ['qa2'];
    }

    #[DataProvider('tokens')]
    public function testPrefixHoldsTheToken(string $token): void
    {
        putenv('TEST_TOKEN=' . $token);
        $container = $this->processed('test');

        self::assertSame('tpfwb_test' . $token, $container->getParameter('cache.prefix.seed'));
        self::assertSame($token . self::NAMESPACE, $container->getDefinition('qa.pool')->getArgument(0));
        self::assertSame('not a namespace', $container->getDefinition('qa.pool')->getArgument(1));
    }

    public function testWithoutATokenNothingChanges(): void
    {
        $container = $this->processed('test');

        self::assertSame(self::NAMESPACE, $container->getDefinition('qa.pool')->getArgument(0));
    }

    public function testOutsideTestsNothingChanges(): void
    {
        putenv('TEST_TOKEN=qa1');
        $container = $this->processed('prod');

        self::assertFalse($container->hasParameter('cache.prefix.seed'));
        self::assertSame(self::NAMESPACE, $container->getDefinition('qa.pool')->getArgument(0));
    }

    private function processed(string $environment): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->setDefinition('qa.pool', (new Definition(\stdClass::class, [self::NAMESPACE, 'not a namespace']))->addTag('cache.pool'));
        (new CachePrefixSeedPass())->process($container);

        return $container;
    }
}
