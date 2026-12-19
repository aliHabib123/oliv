<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\SignIn\StoreSignInCheck;
use Illuminate\Console\Command;

class CheckStoreSignInCommand extends Command
{
    protected $signature = 'commerce:check-sign-in {--client= : One client (tenant) id; default every connected client}';

    protected $description = 'Check how each connected store signs shoppers in (card 8.12; nightly)';

    public function handle(StoreSignInCheck $check): int
    {
        $tenants = Tenant::query()
            ->when($this->option('client'), fn ($query, $id) => $query->whereKey($id))
            ->whereNotNull('shopify_shop_domain')
            ->whereNotNull('shopify_admin_token')
            ->orderBy('id')
            ->get();

        $failed = 0;

        foreach ($tenants as $tenant) {
            $signIn = $check->check($tenant);

            if ($signIn === null) {
                $failed++;
                $this->error("Client #{$tenant->id}: not checked");
            } else {
                $this->info("Client #{$tenant->id}: ".($signIn->hosted ? 'store sign-in' : 'email and password'));
            }
        }

        if ($tenants->isEmpty()) {
            $this->info('No connected clients.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
