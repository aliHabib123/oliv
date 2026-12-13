<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RootRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_is_sent_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect('/admin/login');
    }

    public function test_a_signed_in_user_is_sent_to_the_admin(): void
    {
        $this->actingAs(User::factory()->create())->get('/')->assertRedirect('/admin');
    }
}
