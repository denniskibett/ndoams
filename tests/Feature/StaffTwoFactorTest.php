<?php

namespace Tests\Feature;

use App\Mail\StaffSignInCode;
use App\Models\Role;
use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StaffTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.staff_two_factor' => true]);
    }

    private function user(string $role): User
    {
        $r = Role::firstOrCreate(['name' => $role], ['description' => $role]);

        return User::factory()->create(['role_id' => $r->id])->fresh('role');
    }

    public function test_the_code_matches_the_rfc_6238_reference(): void
    {
        $this->assertSame('287082', TwoFactor::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59));
        $this->assertSame(32, strlen(TwoFactor::newSecret()));
    }

    public function test_staff_set_it_up_then_need_a_code_each_sign_in_and_plain_users_are_untouched(): void
    {
        $staff = $this->user('data_clerk');
        $this->actingAs($staff)->get('/dashboard')->assertRedirect(route('two-factor.setup'));
        $this->actingAs($staff)->get('/two-factor/setup')->assertOk()->assertSee('Set up two-step sign-in');
        $secret = session('two_factor_setup');

        $this->actingAs($staff)->post('/two-factor/setup', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($staff)->post('/two-factor/setup', ['code' => TwoFactor::code($secret)])->assertOk()->assertSee('Two-step sign-in is on');
        $this->assertTrue(TwoFactor::enabled($staff->fresh()));
        $this->actingAs($staff)->get('/profile/edit')->assertOk();

        $this->flushSession();
        $staff = $staff->fresh();
        $this->actingAs($staff)->get('/profile/edit')->assertRedirect(route('two-factor.challenge'));
        $this->actingAs($staff)->get('/two-factor')->assertOk();
        $this->actingAs($staff)->post('/two-factor-challenge', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->actingAs($staff)->post('/two-factor-challenge', ['code' => TwoFactor::code($secret)])->assertRedirect();
        $this->actingAs($staff)->get('/profile/edit')->assertOk();

        $plain = $this->user('user');
        $this->actingAs($plain)->get('/profile/edit')->assertOk();
    }

    public function test_logout_and_verification_pages_are_never_blocked(): void
    {
        $staff = $this->user('admin');
        $this->actingAs($staff)->get('/verify-email')->assertStatus(302)->assertRedirect(route('dashboard'));
        $this->actingAs($staff)->get('/two-factor')->assertRedirect(route('two-factor.setup'));
        $this->actingAs($staff)->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_an_unverified_staff_member_can_still_reach_email_verification(): void
    {
        $staff = $this->user('admin');
        $staff->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($staff)->get('/verify-email')->assertOk();
    }

    public function test_the_switch_turns_it_off(): void
    {
        config(['security.staff_two_factor' => false]);
        $this->actingAs($this->user('admin'))->get('/profile/edit')->assertOk();
    }

    public function test_json_requests_get_403_not_a_redirect(): void
    {
        $this->actingAs($this->user('admin'))->getJson('/api/counties/x/constituencies')->assertForbidden();
    }

    public function test_the_backup_code_goes_by_email_for_10_minutes_and_5_tries(): void
    {
        Mail::fake();
        $staff = $this->user('marriage_teller');
        TwoFactor::confirm($staff, TwoFactor::newSecret());

        $this->actingAs($staff)->post('/two-factor/send')->assertSessionHas('status');
        $sent = null;
        Mail::assertSent(StaffSignInCode::class, function ($m) use ($staff, &$sent) {
            $sent = $m->code;

            return $m->hasTo($staff->email);
        });
        $this->assertTrue(TwoFactor::check($staff->fresh(), $sent));
        $this->assertFalse(TwoFactor::check($staff->fresh(), $sent));

        TwoFactor::sendCode($staff);
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(TwoFactor::checkSentCode($staff, '000000'));
        }
        $this->assertFalse(TwoFactor::checkSentCode($staff, $sent));
    }

    public function test_a_recovery_code_works_once_and_is_stored_hashed(): void
    {
        $staff = $this->user('admin');
        $codes = TwoFactor::confirm($staff, TwoFactor::newSecret());
        $this->assertCount(8, $codes);
        $this->assertStringNotContainsString($codes[0], (string) $staff->fresh()->getRawOriginal('two_factor_recovery_codes'));
        $this->assertTrue(TwoFactor::check($staff->fresh(), $codes[0]));
        $this->assertFalse(TwoFactor::check($staff->fresh(), $codes[0]));
    }

    public function test_an_admin_can_reset_a_colleague_but_never_themselves(): void
    {
        $boss = $this->user('admin');
        $other = $this->user('data_clerk');
        $clerk = $this->user('data_clerk');
        TwoFactor::confirm($other, TwoFactor::newSecret());
        session([TwoFactor::SESSION => now()->timestamp]);

        $this->actingAs($clerk)->post("/users/{$other->id}/two-factor/reset")->assertForbidden();
        $this->actingAs($boss)->post("/users/{$boss->id}/two-factor/reset")->assertForbidden();
        $this->actingAs($boss)->post("/users/{$other->id}/two-factor/reset")->assertRedirect();
        $this->assertFalse(TwoFactor::enabled($other->fresh()));
    }
}
