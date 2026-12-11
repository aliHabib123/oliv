<?php

namespace Tests\Support;

use App\Models\AppConfiguration;
use App\Models\Tenant;

/**
 * Card 6.13: Branding, Categories, Store info and Finish need a saved template (the Template
 * step). Tests of those steps use this to start from a client who has chosen one.
 */
trait ChoosesTemplate
{
    /** Saves the client's config, merged into what is stored, always with a template chosen. */
    protected function seedConfig(Tenant|int $tenant, array $config = []): AppConfiguration
    {
        $id = $tenant instanceof Tenant ? $tenant->id : $tenant;
        $row = AppConfiguration::firstOrCreate(['tenant_id' => $id], ['config' => []]);
        $row->update(['config' => array_replace_recursive($row->config ?? [], ['onboarding' => ['template' => ['preset_id' => 1]]], $config)]);

        return $row;
    }
}
