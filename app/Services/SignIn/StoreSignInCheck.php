<?php

namespace App\Services\SignIn;

use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreSignIn;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Support\Facades\Log;

/**
 * Card 8.12: asks the client's store how it signs shoppers in and stores the answer on the client
 * (SignInSettings), on connect (CheckStoreSignIn) and nightly (commerce:check-sign-in). A store that
 * can't be asked keeps the last answer.
 */
class StoreSignInCheck
{
    public function __construct(
        private CommerceManager $commerce,
    ) {}

    /** The store's answer, or null when it couldn't be asked (nothing stored). */
    public function check(Tenant $tenant): ?StoreSignIn
    {
        if (blank($tenant->shopify_shop_domain) || blank($tenant->shopify_admin_token)) {
            return null;
        }

        try {
            $signIn = $this->commerce->forTenant($tenant)->storeSignIn();
        } catch (CommerceException $exception) {
            Log::warning('Store sign-in not checked', ['tenant_id' => $tenant->id, 'error' => $exception->getMessage()]);

            return null;
        }

        $settings = SignInSettings::for($tenant);
        $settings->forceFill([
            'store_hosted_sign_in' => $signIn->hosted,
            'store_sign_in_methods' => $signIn->methods,
            'store_callback_scheme' => $signIn->appCallbackScheme,
            'store_checked_at' => now(),
        ])->save();

        return $signIn;
    }
}
