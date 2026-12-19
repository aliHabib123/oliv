<?php

namespace Tests\Feature\Filament\Concerns;

use App\Http\Middleware\RequireSetupFirst;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

trait MakesPortalUsers
{
    /**
     * Portal tests open pages as a new client. They run past the Setup lock (card 8.2: a client
     * whose critical setup steps aren't done is sent to Setup), which SetupLockTest covers; a test
     * about setup itself calls holdOnSetup().
     */
    protected function setUpPortal(): void
    {
        $this->withoutMiddleware(RequireSetupFirst::class);
        $this->withoutVite();
        Http::preventStrayRequests();
        Http::fake();

        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    /** Card 8.2: put the Setup lock back for this test (see setUpPortal()). */
    protected function holdOnSetup(): void
    {
        unset($this->app[RequireSetupFirst::class]);
    }

    protected function makeClient(?Tenant $tenant = null): User
    {
        $tenant ??= Tenant::create(['name' => 'Client '.Str::random(6), 'status' => 'active']);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Owner',
            'email' => Str::random(8).'@owner.test',
            'password' => 'secret',
        ]);
        $user->assignRole('owner');

        return $user;
    }

    protected function makeStaff(): User
    {
        $user = User::create([
            'name' => 'Staff',
            'email' => Str::random(8).'@staff.test',
            'password' => 'secret',
        ]);
        $user->assignRole('super_admin');

        return $user;
    }

    /**
     * The sidebar as a flat list: groups as "# Group", items as their label, in screen order.
     *
     * @return list<string>
     */
    protected function sidebar(TestResponse $response): array
    {
        $html = $response->getContent();

        $this->assertSame(1, preg_match('/<nav[^>]*class="[^"]*fi-sidebar-nav.*?<\/nav>/s', $html, $nav));

        preg_match_all('/class="[^"]*\b(fi-sidebar-group-label|fi-sidebar-item-label)\b[^"]*"[^>]*>\s*(.*?)\s*</s', $nav[0], $matches, PREG_SET_ORDER);

        return array_map(
            fn (array $match): string => ($match[1] === 'fi-sidebar-group-label' ? '# ' : '').html_entity_decode(trim($match[2])),
            $matches,
        );
    }
}
