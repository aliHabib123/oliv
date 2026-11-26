<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Console\Command;

class RegisterStoreWebhooksCommand extends Command
{
    protected $signature = 'commerce:register-webhooks {--client= : One client (tenant) id; default every connected client}';

    protected $description = 'Subscribe connected stores to the webhooks YottoCode handles (idempotent; e.g. after the app URL changes)';

    public function handle(CommerceManager $commerce): int
    {
        $tenants = Tenant::query()
            ->when($this->option('client'), fn ($query, $id) => $query->whereKey($id))
            ->whereNotNull('shopify_shop_domain')
            ->whereNotNull('shopify_admin_token')
            ->orderBy('id')
            ->get();

        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $topics = $commerce->forTenant($tenant)->registerWebhooks();
                $this->info("Client #{$tenant->id}: ".implode(', ', $topics));
            } catch (CommerceException $exception) {
                $failed++;
                $this->error("Client #{$tenant->id}: {$exception->getMessage()}");
            }
        }

        if ($tenants->isEmpty()) {
            $this->info('No connected clients.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
