<?php

use App\Services\Home\StarterTemplates;
use Illuminate\Database\Migrations\Migration;

/**
 * Card 8.1: ships the starter templates with every deploy (the sign-up Template step lists
 * only industries that have one, and seeders never run in production). Adds only the ones
 * missing by theme and name; presets staff have edited are left as they are. down() removes
 * nothing, as an added template may since have been edited or chosen by a client.
 */
return new class extends Migration
{
    public function up(): void
    {
        StarterTemplates::addMissing();
    }

    public function down(): void {}
};
