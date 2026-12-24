<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Mercure;

use Psr\Clock\ClockInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\ProtocolVersion;

/**
 * Mints the access token a client subscribes to the Mercure hub with (Mercure 1.0, RFC 9068).
 *
 * The caller decides which topics the person may hear; this service only writes them down. The hub
 * trusts the token when `iss` is its trusted issuer (`MERCURE_TRUSTED_ISSUERS`) and `aud` its
 * `resource_identifier`, which is always the configured `MERCURE_PUBLIC_URL`, also when a client
 * reaches the hub under another local host name.
 */
final class SubscriberTokenFactory
{
    /** Who signs our hub tokens. `config/packages/mercure.yaml` uses it for the publisher too. */
    public const ISSUER = 'https://tpfwb.internal';
    public const CLIENT_ID = 'tpfwb-backend';

    /** The `sub` of a visitor who is not signed in. */
    public const GUEST_SUBJECT = 'guest';

    /** The hub refuses a token, and a subscribe request, that names more topics than this. */
    public const MAX_TOPICS = 100;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly string $mercurePublicUrl,
        private readonly string $mercureJwtSecret,
        private readonly int $mercureSubscriberTtl,
    ) {
    }

    /**
     * @param list<string> $topics  1 to {@see MAX_TOPICS} exact topics, nothing else is granted
     * @param string       $subject the person's public id, or {@see GUEST_SUBJECT}
     */
    public function create(array $topics, string $subject): string
    {
        $count = count($topics);
        if ($count === 0 || $count > self::MAX_TOPICS) {
            throw new \InvalidArgumentException(sprintf('A subscriber token names 1 to %d topics, %d given.', self::MAX_TOPICS, $count));
        }
        if ($this->mercureJwtSecret === '') {
            throw new \LogicException('MERCURE_JWT_SECRET is not set.');
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return (new LcobucciFactory($this->mercureJwtSecret, protocolVersion: ProtocolVersion::V1))->create(
            [new Grant([Grant::ACTION_SUBSCRIBE], $topics)],
            [
                'iss' => self::ISSUER,
                'aud' => $this->mercurePublicUrl,
                'sub' => $subject,
                'client_id' => self::CLIENT_ID,
                'iat' => $now,
                'exp' => $now->modify(sprintf('+%d seconds', $this->mercureSubscriberTtl)),
                'jti' => bin2hex(random_bytes(16)),
            ],
        );
    }
}
