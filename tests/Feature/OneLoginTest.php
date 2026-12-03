<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\Member;
use App\Models\User;
use App\Models\Visit;
use App\Services\MemberAccounts;
use App\Support\PresenceCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Library staff have one account for the staff and the member portal. */
class OneLoginTest extends TestCase
{
    use RefreshDatabase;

    private const NIP = '199001012020121001';

    private User $staff;

    private Member $member;

    private User $old;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::factory()->create(['name' => 'Petugas Contoh', 'role' => UserRole::Sirkulasi, 'email' => self::NIP.'@pegawai.invalid', 'password' => Hash::make('petugas123')]);
        Employee::create(['kind' => 'tendik', 'nip' => self::NIP, 'name' => 'Petugas Contoh', 'golongan' => 'II/c', 'position' => 'Pengadministrasi Perkantoran', 'status' => 'Aktif', 'user_id' => $this->staff->id]);
        $this->member = Member::create(['member_number' => self::NIP, 'name' => 'Petugas Contoh', 'type' => 'Tendik', 'study_program' => 'Tendik', 'status' => 'Aktif']);
        $this->old = app(MemberAccounts::class)->resetToNumber($this->member);
    }

    private function merge(): void
    {
        $this->artisan('petugas:gabung-akun')->assertSuccessful();
        $this->staff->refresh();
        $this->member->refresh();
    }

    private function signIn(string $password)
    {
        return $this->post('/login', ['email' => self::NIP, 'password' => $password]);
    }

    public function test_a_trial_run_saves_nothing()
    {
        $this->artisan('petugas:gabung-akun', ['--coba' => true])->assertSuccessful();

        $this->assertSame($this->old->id, $this->member->fresh()->user_id);
        $this->assertFalse($this->staff->fresh()->must_change_password);
    }

    public function test_merging_puts_the_member_record_behind_the_staff_account_and_closes_the_old_one()
    {
        $visit = Visit::create(['member_id' => $this->member->id, 'purpose' => Visit::PURPOSES[0], 'method' => Visit::METHOD_QR, 'checked_in_at' => now()->subDay()]);

        $this->merge();
        $this->merge(); // Safe to run again.

        $this->assertSame($this->staff->id, $this->member->user_id);
        $this->assertTrue($this->member->visits->contains($visit));
        $this->assertTrue($this->staff->must_change_password);
        $this->assertFalse(Hash::check(self::NIP, $this->old->fresh()->password));
        $this->assertSame("nonaktif.{$this->old->id}@anggota.invalid", $this->old->fresh()->email);
    }

    public function test_the_nip_is_not_a_password_for_staff()
    {
        // Not even before the accounts are merged.
        $this->signIn(self::NIP)->assertSessionHasErrors('email');
        $this->merge();
        $this->signIn(self::NIP)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_staff_choose_a_new_password_then_use_both_portals()
    {
        $this->merge();
        $this->signIn('petugas123')->assertRedirect('/dashboard');
        $this->get('/staf')->assertRedirect(route('sandi'));
        $this->get('/pemustaka')->assertRedirect(route('sandi'));
        // A desk already signed in keeps recording.
        $this->get(route('staf.kunjungan.desk'))->assertOk();

        foreach (['petugas123', 'CONTOH123', self::NIP, 'pendek'] as $bad) {
            $this->put(route('sandi.update'), ['password' => $bad, 'password_confirmation' => $bad])->assertSessionHasErrors('password');
        }
        $this->put(route('sandi.update'), ['password' => 'kopi-hangat-pagi', 'password_confirmation' => 'kopi-hangat-pagi'])->assertRedirect('/dashboard');

        $this->get('/dashboard')->assertRedirect('/staf');
        $this->get('/staf')->assertInertia(fn (Assert $page) => $page->where('member.member_number', self::NIP));
        $this->get('/pemustaka')->assertInertia(fn (Assert $page) => $page->component('pemustaka/beranda'));
        $this->get(route('sandi'))->assertRedirect('/dashboard');

        $this->post('/logout')->assertRedirect('/login');
        $this->signIn('petugas123')->assertSessionHasErrors('email');
        $this->signIn('kopi-hangat-pagi')->assertRedirect('/dashboard');
    }

    public function test_the_scanner_records_staff_in_and_out_with_the_qr_of_the_staff_portal()
    {
        $this->merge();
        $this->staff->forceFill(['must_change_password' => false])->save();
        $this->actingAs($this->staff);

        $code = $this->getJson(route('pemustaka.presensi.code'))->assertOk()->assertJsonPath('purposes', Visit::PURPOSES)->json('code');
        $this->postJson(route('staf.kunjungan.scan'), ['code' => $code])->assertOk();
        $visit = $this->member->visits()->sole();
        $this->assertNull($visit->checked_out_at);

        $this->travel(2)->hours();
        $this->postJson(route('staf.kunjungan.scan'), ['code' => PresenceCode::make($this->member)])->assertOk();
        $this->assertNotNull($visit->fresh()->checked_out_at);
        $this->assertSame(1, $this->member->visits()->count());
    }

    public function test_a_staff_phone_shows_the_qr_on_the_sign_in_page()
    {
        $this->merge();
        $response = $this->post('/login', ['email' => self::NIP, 'password' => 'petugas123', 'device' => true]);
        $cookie = $response->getCookie('pustagra_perangkat');
        $this->post('/logout');

        $this->withCookie('pustagra_perangkat', $cookie->getValue())->get('/login')
            ->assertInertia(fn (Assert $page) => $page->where('attendance.name', 'Petugas Contoh'));
    }

    public function test_the_member_master_cannot_reset_or_delete_a_staff_account()
    {
        $this->merge();
        $this->actingAs(User::factory()->sirkulasi()->create());

        $this->post(route('staf.pemustaka.reset-password', $this->member))->assertSessionHas('error');
        $this->delete(route('staf.pemustaka.destroy', $this->member))->assertSessionHas('error');

        $this->assertTrue(Hash::check('petugas123', $this->staff->fresh()->password));
        $this->assertModelExists($this->member);
    }

    public function test_staff_without_a_member_record_do_not_open_the_member_portal()
    {
        $this->actingAs(User::factory()->pustakawan()->create())->get('/pemustaka')->assertForbidden();
    }

    public function test_members_keep_their_number_as_password_and_are_not_sent_to_staff_pages()
    {
        $member = Member::create(['member_number' => '20220311', 'name' => 'Annisa', 'type' => 'Mahasiswa', 'study_program' => 'D4 Pertanahan', 'status' => 'Aktif']);
        app(MemberAccounts::class)->resetToNumber($member);

        $this->get('/staf/buku')->assertRedirect('/login');
        $this->post('/login', ['email' => '20220311', 'password' => '20220311'])->assertRedirect('/dashboard');
        $this->get('/pemustaka')->assertOk();
        $this->get('/staf')->assertForbidden();
    }
}
