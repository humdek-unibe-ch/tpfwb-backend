<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Auth;

/**
 * How one person wants the screens to look (D399, D401): light, dark or auto for website and admin, and the
 * menu layout, colour, collapsed menu and shade of the admin. Stored in `users.display_settings`; it gives no
 * right and has no history.
 */
final readonly class DisplaySettings
{
    /** @var list<string> */
    public const COLOR_SCHEMES = ['light', 'dark', 'auto'];

    /** @var list<string> */
    public const LAYOUTS = ['rail', 'one', 'two'];

    /** @var list<string> */
    public const ACCENTS = ['ink', 'indigo', 'teal'];

    private const DEFAULT_LAYOUT = 'rail';
    private const DEFAULT_ACCENT = 'ink';

    /**
     * @param string|null $colorScheme `null`: the person never chose
     */
    private function __construct(
        public ?string $colorScheme,
        public string $layout,
        public string $accent,
        public bool $menuCollapsed,
        public bool $shadeBranch,
    ) {
    }

    /**
     * The value of `users.display_settings`. What is missing or not known gets the default of its field.
     *
     * @param array<string, mixed>|null $stored
     */
    public static function fromStored(?array $stored): self
    {
        $admin = $stored['admin'] ?? null;
        $admin = is_array($admin) ? $admin : [];

        return new self(
            self::enumOr($stored['color_scheme'] ?? null, self::COLOR_SCHEMES, null),
            self::enumOr($admin['layout'] ?? null, self::LAYOUTS, self::DEFAULT_LAYOUT),
            self::enumOr($admin['accent'] ?? null, self::ACCENTS, self::DEFAULT_ACCENT),
            ($admin['menu_collapsed'] ?? null) === true,
            ($admin['shade_branch'] ?? null) === true,
        );
    }

    /**
     * The settings after a request body that passed `requests/auth/update_display_settings`. Only the keys that
     * are present change.
     *
     * @param array{color_scheme?: string, admin?: array<string, string|bool>} $patch
     */
    public function with(array $patch): self
    {
        $merged = $this->toArray();
        if (array_key_exists('color_scheme', $patch)) {
            $merged['color_scheme'] = $patch['color_scheme'];
        }
        if (array_key_exists('admin', $patch)) {
            $merged['admin'] = array_replace($merged['admin'], $patch['admin']);
        }

        return self::fromStored($merged);
    }

    /**
     * @return array{
     *     color_scheme: string|null,
     *     admin: array{layout: string, accent: string, menu_collapsed: bool, shade_branch: bool}
     * }
     */
    public function toArray(): array
    {
        return [
            'color_scheme' => $this->colorScheme,
            'admin' => [
                'layout' => $this->layout,
                'accent' => $this->accent,
                'menu_collapsed' => $this->menuCollapsed,
                'shade_branch' => $this->shadeBranch,
            ],
        ];
    }

    /**
     * @param list<string> $allowed
     *
     * @return ($fallback is null ? string|null : string)
     */
    private static function enumOr(mixed $value, array $allowed, ?string $fallback): ?string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
    }
}
