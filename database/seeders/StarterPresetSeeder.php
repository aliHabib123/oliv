<?php

namespace Database\Seeders;

use App\Services\Home\StarterTemplates;
use Illuminate\Database\Seeder;

/**
 * Card 6.13: adds the missing starter templates (App\Services\Home\StarterTemplates), never
 * touching an existing preset. Production gets them from a migration (card 8.1). Safe to run again.
 */
class StarterPresetSeeder extends Seeder
{
    public function run(): void
    {
        StarterTemplates::addMissing();
    }
}
