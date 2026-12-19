<?php

namespace App\Filament\Contracts;

/**
 * Card 9.4: a page whose text fields show one language at a time, chosen with the "Editing:" switch at the
 * top (App\Filament\Pages\Concerns\EditsInLanguages). LocalizedTextInput and LanguagePictures read the
 * language from the page; on other pages they show every language as before.
 */
interface EditsOneLanguageAtATime
{
    /** The language being edited, or null when the client has one language (no switch, nothing hidden). */
    public function editingLanguage(): ?string;
}
