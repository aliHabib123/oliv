<?php

namespace App\Services\Payment;

use Illuminate\Support\Facades\URL;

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

    /** Card 10.8: PayPal's pages, given per order in paypal/initialize (not in /v1/app-config). */
    public const PAYPAL_OUTCOMES = ['success', 'cancel'];

    /** PSP => every return page served (OUTCOMES plus PayPal's). */
    public static function pages(): array
    {
        return [...self::OUTCOMES, 'paypal' => self::PAYPAL_OUTCOMES];
    }

    /** Query parameters PayPal adds to its return pages; left out of the signature. */
    public const PAYPAL_QUERY = ['token', 'PayerID'];

    /**
     * Card 10.8: PayPal's return page for an outcome. With $appScheme (the app's own URL scheme) the
     * URL is signed and the page sends the browser on to "<scheme>://payments/paypal/<outcome>",
     * which closes the app's secure browser session (as store sign-in does). An unsigned or altered
     * ?app= is ignored, so nobody can craft a page that sends a browser to another scheme.
     */
    public static function payPal(string $outcome, ?string $appScheme = null): string
    {
        $url = self::url('paypal', $outcome);

        if ($appScheme === null) {
            return $url;
        }

        return self::base().URL::signedRoute('payments.return', ['psp' => 'paypal', 'outcome' => $outcome, 'app' => $appScheme], absolute: false);
    }

    /** Whether $scheme may be redirected to: an app's own URL scheme, never a web or system one. */
    public static function isAppScheme(mixed $scheme): bool
    {
        return is_string($scheme)
            && preg_match('/^[a-z][a-z0-9+.-]{2,62}$/', $scheme) === 1
            && ! in_array($scheme, ['http', 'https', 'javascript', 'data', 'file', 'about', 'blob', 'ftp', 'mailto', 'tel', 'sms', 'intent', 'content', 'vbscript'], true);
    }

    public static function url(string $psp, string $outcome): string
    {
        if (! in_array($outcome, self::pages()[$psp] ?? [], true)) {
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
