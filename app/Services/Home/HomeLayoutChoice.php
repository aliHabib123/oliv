<?php

namespace App\Services\Home;

use App\Enums\HomeLayoutMode;
use App\Models\Tenant;
use App\Models\Theme;

/**
 * Card 8.7: the "Top-level categories" words and the one question after them (one Home screen for
 * everyone, or one for each top-level category), shared by the sign-up step and Store details so both
 * say and offer the same thing (<x-home-layout-choice>). The industry's examples and recommended layout
 * come from the client's theme (staff set them on Industries).
 */
class HomeLayoutChoice
{
    public const TITLE = 'Top-level categories';

    public const QUESTION = 'How should your Home screen work?';

    private const DESCRIPTION = 'The first groups shoppers see and browse from';

    /** Each answer's title and the line under it. */
    private const ANSWERS = [
        'single' => [
            'title' => 'One Home screen for everyone',
            'text' => 'Every shopper sees the same Home screen. No tabs at the top.',
        ],
        'per_category' => [
            'title' => 'A Home screen for each top-level category',
            'text' => 'Shoppers switch between them with tabs at the top. Common in fashion.',
        ],
    ];

    /** The client's theme, or the default theme while they have none. */
    public static function theme(Tenant $tenant): ?Theme
    {
        return $tenant->theme ?? Theme::default();
    }

    /** "The first groups shoppers see and browse from, like Men, Women and Kids." with the industry's examples. */
    public static function description(?Theme $theme): string
    {
        $examples = $theme?->topCategoryExamples();

        return self::DESCRIPTION.($examples !== null ? ', like '.$examples : '').'.';
    }

    /** What the question shows as chosen: the client's choice, else their industry's default. */
    public static function selected(Tenant $tenant): HomeLayoutMode
    {
        return HomeLayoutMode::for($tenant, self::theme($tenant));
    }

    /** @return array<string, string> value => title, for selects */
    public static function titles(): array
    {
        return array_map(fn (array $answer): string => $answer['title'], self::ANSWERS);
    }

    /**
     * The two answers, the industry's default marked "Recommended for <industry>".
     *
     * @return list<array{value: string, title: string, text: string, tabs: bool, recommended: ?string}>
     */
    public static function options(?Theme $theme): array
    {
        $default = $theme?->default_home_layout_mode;

        return array_map(fn (HomeLayoutMode $mode): array => [
            'value' => $mode->value,
            ...self::ANSWERS[$mode->value],
            'tabs' => $mode === HomeLayoutMode::PerCategory,
            'recommended' => $theme !== null && $default === $mode ? 'Recommended for '.$theme->industryLabel() : null,
        ], HomeLayoutMode::cases());
    }

    /** A value sent by a form, if it is one of the answers. */
    public static function parse(mixed $value): ?HomeLayoutMode
    {
        return is_string($value) ? HomeLayoutMode::tryFrom($value) : null;
    }
}
