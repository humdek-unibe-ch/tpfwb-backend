<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Util;

use App\Exception\ServiceException;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which test participants a user list, its stats and its CSV export include
 * (contract C1). Missing or empty is {@see self::Show}, so the other callers of
 * the list stay as they are. An unknown value is refused.
 */
enum TestUserFilter: string
{
    /** Hide test participants; the list then names how many would also match. */
    case Hide = 'hide';

    /** Everybody: the default when the parameter is missing or empty. */
    case Show = 'show';

    /** Test participants only. */
    case Only = 'only';

    /**
     * Read the `test_users` query parameter: null or `''` → {@see self::Show};
     * anything other than `hide`, `show` or `only` is refused.
     */
    public static function fromRequestValue(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::Show;
        }

        return match ($value) {
            'hide' => self::Hide,
            'show' => self::Show,
            'only' => self::Only,
            default => throw ServiceException::withText(
                'invalid_test_users_filter',
                'Invalid test_users filter. Allowed values: hide, show, only',
                Response::HTTP_BAD_REQUEST
            ),
        };
    }

    /**
     * Add the condition to a DQL query builder whose root or joined entity `$alias`
     * is a user. {@see self::Show} adds nothing.
     */
    public function applyTo(QueryBuilder $queryBuilder, string $alias): void
    {
        match ($this) {
            self::Hide => $queryBuilder->andWhere($alias . '.isTest = false'),
            self::Show => null,
            self::Only => $queryBuilder->andWhere($alias . '.isTest = true'),
        };
    }
}
