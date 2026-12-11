<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\AppSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private const CURRENT_PASSWORD = 'password-lama';

    private function cashier(): User
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $user->stores()->attach(Store::factory()->create()->id, ['role_id' => Role::idOf(UserRole::Cashier)]);

        return $user;
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => 'password-baru',
            'password_confirmation' => 'password-baru',
            ...$overrides,
        ];
    }

    private function sessionHashMatches(User $user): bool
    {
        $currentHash = Auth::guard('web')->hashPasswordForCookie($user->fresh()->getAuthPassword());

        return hash_equals($currentHash, (string) session('password_hash_web'));
    }

    public function test_guest_cannot_change_a_password(): void
    {
        $this->put(route('account.password.update'), $this->payload())->assertRedirect(route('login'));
    }

    public function test_user_changes_their_own_password_and_stays_signed_in(): void
    {
        $user = $this->cashier();

        $this->actingAs($user)
            ->put(route('account.password.update'), $this->payload())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('password-baru', $user->fresh()->password));
        $this->assertTrue($this->sessionHashMatches($user), 'The session that made the change must carry the new hash.');
    }

    public function test_the_current_password_must_be_right(): void
    {
        $user = $this->cashier();

        $this->actingAs($user)
            ->put(route('account.password.update'), $this->payload(['current_password' => 'salah-salah']))
            ->assertSessionHasErrors(['current_password' => 'Password saat ini salah.']);

        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $user->fresh()->password));
    }

    public function test_the_new_password_follows_the_minimum_length_setting(): void
    {
        app(AppSettingService::class)->setPasswordMinLength(8);

        $this->actingAs($this->cashier())
            ->put(route('account.password.update'), $this->payload(['password' => 'pendek', 'password_confirmation' => 'pendek']))
            ->assertSessionHasErrors(['password' => 'Password minimal 8 karakter.']);
    }

    public function test_the_new_password_must_be_repeated_and_differ_from_the_old_one(): void
    {
        $user = $this->actingAs($this->cashier());

        $user->put(route('account.password.update'), $this->payload(['password_confirmation' => 'lain-lagi']))
            ->assertSessionHasErrors('password');

        $user->put(route('account.password.update'), $this->payload(['password' => self::CURRENT_PASSWORD, 'password_confirmation' => self::CURRENT_PASSWORD]))
            ->assertSessionHasErrors(['password' => 'Password baru harus berbeda dari yang sekarang.']);
    }

    public function test_changing_a_password_does_not_wait_for_a_shift_to_be_closed(): void
    {
        $middleware = Route::getRoutes()->getByName('account.password.update')->gatherMiddleware();

        $this->assertNotContains('shift.none-open', $middleware);
    }

    public function test_a_session_opened_with_the_old_password_is_signed_out(): void
    {
        $user = $this->cashier();
        $oldPasswordHash = $user->getAuthPassword();
        $user->update(['password' => 'password-baru']);

        $this->actingAs($user->fresh())
            ->withSession(['password_hash_web' => $oldPasswordHash])
            ->get(route('home'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_a_session_opened_with_the_current_password_keeps_working(): void
    {
        $user = $this->cashier();

        $this->actingAs($user)
            ->withSession(['password_hash_web' => $user->getAuthPassword()])
            ->get(route('home'))
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_an_admin_changing_their_own_password_in_the_user_form_stays_signed_in(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'password' => self::CURRENT_PASSWORD]);

        $this->actingAs($admin)
            ->put(route('central.users.update', $admin), [
                'name' => $admin->name,
                'username' => $admin->username,
                'password' => 'password-baru',
                'role' => UserRole::SuperAdmin->value,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('password-baru', $admin->fresh()->password));
        $this->assertTrue($this->sessionHashMatches($admin));
    }

    public function test_a_deactivated_user_is_signed_out_on_the_next_request(): void
    {
        $user = $this->cashier();
        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user)->get(route('home'))->assertRedirect(route('login'));

        $this->assertGuest();
    }
}
