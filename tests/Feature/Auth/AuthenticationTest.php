<?php

namespace Tests\Feature\Auth;

use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered()
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen()
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_the_old_staff_login_page_leads_to_the_one_login_page()
    {
        $this->get('/staf/masuk')->assertRedirect('/login');
    }

    public function test_staff_sign_in_on_the_same_page()
    {
        $staff = User::factory()->pustakawan()->create();

        $this->post('/login', ['email' => $staff->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($staff);
        $this->get('/dashboard')->assertRedirect('/staf');

        $this->post('/logout')->assertRedirect('/login');
    }

    public function test_members_sign_in_with_their_nim()
    {
        $user = User::factory()->create();
        Member::create(['member_number' => '20220311', 'name' => 'Annisa', 'type' => 'Mahasiswa', 'study_program' => 'D4 Pertanahan', 'status' => 'Aktif', 'user_id' => $user->id]);

        $this->post('/login', ['email' => '20220311', 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }
}
