<?php

namespace App\Services\Payment;

/**
 * Pages a PSP sends the shopper's browser (or the app's web view / SDK) back to after paying.
 * Built from APP_URL, served to the app in /v1/app-config (checkout.return_urls) and used by
 * the server-side PSP calls. The app detects them by prefix; PSPs append their own query string.
 * They show a neutral page only: payments are verified by /v1/checkout/confirm and the webhooks.
 */
class PaymentReturnUrls
{
    /** PSP => the outcomes it returns to. Tap has one redirect after 3-D Secure, whatever the result. */
    public const OUTCOMES = [
        'tabby' => ['success', 'cancel', 'failure'],
        'tamara' => ['success', 'cancel', 'failure'],
        'tap' => ['redirect'],
    ];

    public static function url(string $psp, string $outcome): string
    {
        if (! in_array($outcome, self::OUTCOMES[$psp] ?? [], true)) {
            throw new \InvalidArgumentException("No return page for {$psp} {$outcome}.");
        }

        return self::base().route('payments.return', ['psp' => $psp, 'outcome' => $outcome], false);
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function all(): array
    {
        $urls = [];

        foreach (self::OUTCOMES as $psp => $outcomes) {
            foreach ($outcomes as $outcome) {
                $urls[$psp][$outcome] = self::url($psp, $outcome);
            }
        }

        return $urls;
    }

    /** Server-to-server webhook URL of a PSP (routes/api.php, outside the tenant middleware). */
    public static function webhook(string $psp): string
    {
        return self::base()."/api/webhooks/{$psp}";
    }

    private static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
