<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use App\Repository\UserRepository;
use App\Service\CMS\CmsPreferenceService;

/**
 * The timezone of one person: theirs when they set one, else the CMS default,
 * else UTC when PHP does not know the code.
 */
final class ParticipantTimezone
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CmsPreferenceService $preferences,
    ) {
    }

    public function zoneOf(?int $userId): \DateTimeZone
    {
        $code = '';
        if ($userId !== null && $userId > 0) {
            $lookup = $this->users->find($userId)?->getTimezone()?->getLookupCode();
            $code = is_string($lookup) ? $lookup : '';
        }
        if ($code === '') {
            $code = $this->preferences->getDefaultTimezoneCode();
        }

        try {
            return new \DateTimeZone($code !== '' ? $code : 'UTC');
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }
}
