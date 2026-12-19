<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Countries\StoreMarketsCheck;
use Illuminate\Console\Command;

class CheckStoreMarketsCommand extends Command
{
    protected $signature = 'commerce:check-markets {--client= : One client (tenant) id; default every connected client}';

    protected $description = 'Read the countries and currencies each connected store sells in (card 9.1; nightly)';

    public function handle(StoreMarketsCheck $check): int
    {
        $tenants = Tenant::query()
            ->when($this->option('client'), fn ($query, $id) => $query->whereKey($id))
            ->whereNotNull('shopify_shop_domain')
            ->whereNotNull('shopify_admin_token')
            ->orderBy('id')
            ->get();

        $failed = 0;

        foreach ($tenants as $tenant) {
            $markets = $check->check($tenant);

            if ($markets === null) {
                $failed++;
                $this->error("Client #{$tenant->id}: not checked");
            } elseif ($markets->countries === []) {
                $failed++;
                $this->error("Client #{$tenant->id}: the store names no country; last answer kept");
            } else {
                $this->info("Client #{$tenant->id}: ".count($markets->countries).' countries');
            }
        }

        if ($tenants->isEmpty()) {
            $this->info('No connected clients.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
