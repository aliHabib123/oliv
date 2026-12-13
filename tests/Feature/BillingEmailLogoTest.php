<?php

namespace Tests\Feature;

use App\Mail\PaymentFailedEmail;
use App\Mail\PaymentReceiptEmail;
use App\Mail\SubscriptionCancelledEmail;
use App\Mail\WelcomeEmail;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 6.9, item 2: billing emails show the YottoCode logo as a retina PNG by absolute URL
 * (Gmail shows neither SVG nor relative paths), with the name as alt text.
 */
class BillingEmailLogoTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{\Closure(Tenant): Mailable}> */
    public static function emails(): array
    {
        return [
            'welcome' => [fn (Tenant $tenant) => new WelcomeEmail($tenant, 'Ali')],
            'receipt' => [fn (Tenant $tenant) => new PaymentReceiptEmail($tenant, 'Ali', ['amount' => 'AED 1.00', 'paid_at' => 'Dec 10, 2026'])],
            'payment failed' => [fn (Tenant $tenant) => new PaymentFailedEmail($tenant, 'Ali', ['amount' => 'AED 1.00', 'attempt_count' => 1])],
            'cancelled' => [fn (Tenant $tenant) => new SubscriptionCancelledEmail($tenant, 'Ali', [])],
        ];
    }

    #[DataProvider('emails')]
    public function test_the_header_shows_the_png_logo_by_absolute_url(\Closure $mail): void
    {
        config()->set('app.url', 'https://portal.yottocode.test/');
        $tenant = Tenant::create(['name' => 'Acme Store', 'status' => 'active']);

        $html = $mail($tenant)->render();

        $this->assertStringContainsString(
            '<img src="https://portal.yottocode.test/img/yottocode-logo-2x.png" width="212" height="32" alt="YottoCode"',
            $html,
        );
        $this->assertStringNotContainsString('.svg', $html);
    }

    public function test_the_logo_png_is_twice_the_displayed_size(): void
    {
        $size = getimagesize(public_path('img/yottocode-logo-2x.png'));

        $this->assertSame([424, 64, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]]);
    }
}
