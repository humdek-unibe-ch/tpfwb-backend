<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin\Plugin;

use App\Entity\Plugin\PluginOperation;
use App\Tests\Controller\Api\V1\BaseControllerTest;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * An install whose signature is missing or wrong is refused with a code and a sentence that names the signature,
 * never with an unexpected error, and nothing is queued.
 */
#[Group('security')]
final class AdminPluginSignatureRefusalTest extends BaseControllerTest
{
    private const PLUGIN_ID = 'tpfwb-qa-signature-refusal';

    private const SIGNATURE = ['signedPayload' => '{"pluginId":"other"}', 'signature' => 'cWE=', 'keyId' => 'qa-key'];

    public function testAnUnsignedPluginIsRefused(): void
    {
        $this->assertRefused(['source' => 'paste', 'manifest' => $this->manifest()], 'Plugin signature missing');
    }

    public function testASignatureOfOtherContentIsRefused(): void
    {
        $this->assertRefused([
            'source' => 'paste',
            'manifest' => $this->manifest(),
            'registryEntry' => self::SIGNATURE + [
                'composer' => ['package' => 'tpfwb-qa/signature-refusal', 'version' => '0.1.0'],
                'runtime' => ['entrypointUrl' => 'https://qa.invalid/plugin.esm.js', 'format' => 'esm'],
                'checksums' => ['frontendEsm' => 'sha256:' . str_repeat('c', 64)],
            ],
        ], 'Canonical signed payload mismatch');
    }

    public function testASignatureThatCannotBeCheckedIsRefused(): void
    {
        $this->assertRefused(
            ['source' => 'paste', 'manifest' => $this->manifest(), 'registryEntry' => self::SIGNATURE],
            'Failed to recompute canonical signed payload',
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function assertRefused(array $body, string $text): void
    {
        $this->client->request(
            'POST',
            '/cms-api/v1/admin/plugins/install',
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $this->getAdminAccessToken(), 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($body),
        );
        $raw = (string) $this->client->getResponse()->getContent();
        $answer = $this->asArray(json_decode($raw, true), $raw);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode(), $raw);
        self::assertSame('plugin_signature_invalid', $answer['error'] ?? null);
        self::assertStringContainsString($text, $this->asString($answer['message'] ?? null));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertSame(0, $entityManager->getRepository(PluginOperation::class)->count(['pluginId' => self::PLUGIN_ID]));
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        return [
            'id' => self::PLUGIN_ID,
            'name' => 'QA signature refusal',
            'description' => 'Never installed.',
            'version' => '0.1.0',
            'pluginApiVersion' => '0.1.0',
            'license' => 'MPL-2.0',
            'compatibility' => ['tpfwb' => '>=0.1.0 <0.2.0', 'php' => '^8.4'],
            'security' => ['trustLevel' => 'official', 'capabilities' => []],
        ];
    }
}
