<?php

namespace App\Services;

use App\Filament\Contracts\EditsOneLanguageAtATime;
use App\Models\Tenant;
use App\Support\LocalizedText;
use Filament\Schemas\Components\Component;

/**
 * Card 9.4: the language a portal user is editing in ("Editing: English | العربية | Français"), one of the
 * client's allowed languages (ClientLanguages::of()). Kept in the user's session, so it stays the same
 * across the editors (Home screen, landing pages, welcome screens, in-app messages, push, Store details)
 * and their phone previews. The client's default language until the user picks another, and again when
 * the picked one is turned off.
 */
final class EditingLanguage
{
    public const SESSION_KEY = 'yottocode.editing_language';

    /** Livewire event the editors send when the language changes; the phone previews follow it. */
    public const EVENT = 'yc-editing-language';

    public static function current(Tenant $tenant): string
    {
        $code = session(self::SESSION_KEY);

        return is_string($code) && in_array($code, ClientLanguages::codesOf($tenant), true) ? $code : $tenant->defaultLanguage();
    }

    /** Remembers the language for this user; one the client doesn't allow falls back to their default. */
    public static function choose(Tenant $tenant, string $code): string
    {
        $code = in_array($code, ClientLanguages::codesOf($tenant), true) ? $code : $tenant->defaultLanguage();

        session()->put(self::SESSION_KEY, $code);

        return $code;
    }

    /**
     * The language a form component's page edits in, or null when its page shows every language (pages
     * without the switch, one-language clients).
     */
    public static function of(Component $component): ?string
    {
        try {
            $livewire = $component->getLivewire();
        } catch (\Throwable) {
            return null;
        }

        return $livewire instanceof EditsOneLanguageAtATime ? $livewire->editingLanguage() : null;
    }

    /**
     * A small dot for a section's or list item's row when it has text in the default language that is
     * missing in the language being edited; empty while editing the default language (or with no switch).
     *
     * @param  array<string, mixed>|null  $state  the row's form state
     */
    public static function missingDot(?array $state, ?string $editing, Tenant $tenant): string
    {
        $default = $tenant->defaultLanguage();

        if ($editing === null || $editing === $default || LocalizedText::untranslated($state ?? [], $default, $editing) === 0) {
            return '';
        }

        $text = e('Text missing in '.ClientLanguages::nameOf($tenant, $editing));

        return ' <span class="yc-missing-dot" data-missing-in="'.e($editing).'" title="'.$text.'"><span class="sr-only">'.$text.'</span></span>';
    }
}
