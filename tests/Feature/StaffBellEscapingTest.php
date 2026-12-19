<?php

namespace Tests\Feature;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StaffAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 10.6: every staff bell notification goes through StaffAlerts::notifyStaff(), which escapes
 * its title and body: client names and words never reach the bell (which renders HTML) as markup.
 */
class StaffBellEscapingTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const NAME = 'Acme <img src=x onerror=alert(1)><a href="https://evil.test">x</a>';

    public function test_every_kind_of_staff_bell_is_escaped(): void
    {
        $this->setUpPortal();
        $staff = $this->makeStaff();
        $tenant = Tenant::create(['name' => self::NAME, 'status' => 'active']);
        $owner = User::create(['tenant_id' => $tenant->id, 'name' => '<b>Owner</b>', 'email' => 'owner@acme.test', 'password' => 'secret']);
        $alerts = app(StaffAlerts::class);

        $alerts->send('test:1', 'Title '.self::NAME, 'Body '.self::NAME);
        $alerts->appsStuck($tenant, [['platform' => AppPlatform::Ios, 'status' => AppStatus::Building, 'days' => 9]]);
        $alerts->clientStoreReset($tenant, $owner, ['carts' => 1], ['Remove <script>x</script> by hand.']);
        $alerts->clientInvitedToFirebase($tenant);
        $alerts->clientReportedTestProblem($tenant, AppPlatform::Android, $owner, '<a href="https://evil.test">see</a>');
        $alerts->pspCredentialsRejected($tenant->id, 1, 'tabby', self::NAME);

        $notifications = $staff->notifications()->get();
        $this->assertCount(6, $notifications);

        foreach ($notifications as $notification) {
            $text = $notification->data['title'].' '.$notification->data['body'];

            foreach (['<img', '<a ', '<b>', '<script'] as $markup) {
                $this->assertStringNotContainsString($markup, $text);
            }

            $this->assertStringContainsString('&lt;', $text);
        }
    }
}
