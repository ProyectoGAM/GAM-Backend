<?php

namespace Tests\Feature\IdentityAndAccess;

use App\Models\AuditAndTraceability\AuditEntry;
use App\Models\IdentityAndAccess\AuthSession;
use App\Models\SharedDevice;
use App\Models\User;
use App\Services\IdentityAndAccess\PinHasher;
use Database\Seeders\IdentityPermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SharedDeviceAuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_web_pairing_requires_recent_password_and_revocation_blocks_the_new_device(): void
    {
        [$employee, , , $admin] = $this->sharedFixture();
        config(['sanctum.stateful' => ['localhost:4200']]);
        $this->withHeader('Origin', 'http://localhost:4200')->withCredentials();
        $signIn = function () use ($admin): void {
            $login = $this->postJson('/api/v1/auth/web/login', [
                'email' => $admin->email, 'password' => 'password',
            ])->assertOk();
            $cookie = $login->getCookie(config('session.cookie'), false);
            $this->assertNotNull($cookie);
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
            $this->app['auth']->forgetGuards();
        };
        $signIn();
        $payload = ['name' => 'New tablet', 'up_id' => $employee->production_unit_id];
        $this->postJson('/api/v1/shared-devices/codes', $payload)
            ->assertForbidden()->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');
        $this->postJson('/api/v1/auth/web/confirm-password', ['password' => 'incorrect'])
            ->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->postJson('/api/v1/auth/web/confirm-password', ['password' => 'password'])->assertOk();
        $this->assertNotNull($admin->authSessions()->sole()->password_confirmed_at);
        $pairing = $this->postJson('/api/v1/shared-devices/codes', $payload)->assertCreated();

        $redeemed = $this->postJson('/api/v1/auth/web/pairing', ['code' => $pairing->json('code')])
            ->assertCreated()->assertCookie('gam_shared_device')->assertJsonMissingPath('device_token')
            ->assertJsonPath('device.up_id', $employee->production_unit_id);
        $deviceId = $redeemed->json('device.id');
        $deviceCookie = $redeemed->getCookie('gam_shared_device', false);
        $this->assertNotNull($deviceCookie);
        $this->withUnencryptedCookie($deviceCookie->getName(), $deviceCookie->getValue());
        $this->getJson('/api/v1/shared-device/web')->assertOk()->assertJsonPath('data.id', $deviceId);

        $signIn();
        $this->postJson('/api/v1/auth/web/confirm-password', ['password' => 'password'])->assertOk();
        $this->getJson('/api/v1/shared-devices')->assertOk()->assertJsonFragment(['id' => $deviceId, 'revoked_at' => null]);
        $this->deleteJson('/api/v1/shared-devices/'.$deviceId.'/pairing')->assertOk();
        $this->assertNotNull(SharedDevice::query()->findOrFail($deviceId)->revoked_at);
        $this->getJson('/api/v1/shared-device/web')->assertUnauthorized();
        $this->postJson('/api/v1/auth/web/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_finalizing_the_shared_session_invalidates_the_native_token(): void
    {
        [$employee, , $credential] = $this->sharedFixture();
        $this->withHeader('X-Shared-Device-Token', $credential)
            ->postJson('/api/v1/shared-device/login-pin', [
                'user_id' => $employee->id, 'pin' => '0007',
            ])->assertOk();
        $session = $employee->authSessions()->sole();
        $this->postJson('/api/v1/shared-device/finalize', ['session_id' => $session->id])->assertOk();
        $this->assertSame('employee_logout', $session->fresh()->revoked_reason);
        $this->assertSame(0, $employee->tokens()->count());
    }

    public function test_native_pin_login_preserves_leading_zero_and_emits_shared_context(): void
    {
        [$employee, $device, $credential] = $this->sharedFixture();

        $response = $this->withHeader('X-Shared-Device-Token', $credential)
            ->postJson('/api/v1/shared-device/login-pin', [
                'user_id' => $employee->getKey(),
                'pin' => '0007',
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('user.id', $employee->getKey())
            ->assertJsonPath('session.kind', 'shared_user')
            ->assertJsonPath('session.auth_method', 'pin');

        $this->assertNotEmpty($response->json('access_token'));
        $this->assertDatabaseHas('auth_sessions', [
            'user_id' => $employee->getKey(),
            'shared_device_id' => $device->getKey(),
            'kind' => 'shared_user',
            'transport' => 'bearer',
        ]);
    }

    public function test_five_wrong_pin_attempts_are_rate_limited(): void
    {
        [$employee, , $credential] = $this->sharedFixture();

        for ($attempt = 1; $attempt < 5; $attempt++) {
            $this->withHeader('X-Shared-Device-Token', $credential)
                ->postJson('/api/v1/shared-device/login-pin', [
                    'user_id' => $employee->getKey(),
                    'pin' => '9999',
                ])
                ->assertUnauthorized()
                ->assertJsonPath('code', 'INVALID_PIN');
        }

        $this->withHeader('X-Shared-Device-Token', $credential)
            ->postJson('/api/v1/shared-device/login-pin', [
                'user_id' => $employee->getKey(),
                'pin' => '9999',
            ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED');
    }

    public function test_daily_pin_limit_expires_and_new_login_replaces_the_device_session(): void
    {
        [$employee, $device, $credential] = $this->sharedFixture();
        $this->freezeTime();
        config(['identity.pin.daily_max_attempts' => 20]);
        $employee->forceFill([
            'pin_daily_failed_attempts' => 20,
            'pin_daily_window_started_at' => now(),
            'pin_failed_attempts' => 4,
            'pin_failed_window_started_at' => now()->subHour(),
        ])->save();
        $this->withHeader('X-Shared-Device-Token', $credential);
        $path = '/api/v1/shared-device/login-pin';
        $credentials = ['user_id' => $employee->id, 'pin' => '0007'];

        $this->postJson($path, $credentials)->assertTooManyRequests()
            ->assertHeader('Retry-After', '86400')->assertJsonPath('code', 'RATE_LIMITED');
        $this->assertSame(0, $employee->authSessions()->count());

        $this->travel(25)->hours();
        $first = $this->postJson($path, $credentials)->assertOk();
        $this->assertSame(0, $employee->fresh()->pin_daily_failed_attempts);
        $this->assertSame(0, $employee->fresh()->pin_failed_attempts);

        $second = $this->postJson($path, $credentials)->assertOk();
        $this->assertSame('replaced', $employee->authSessions()->findOrFail($first->json('session.id'))->revoked_reason);
        $current = $employee->authSessions()->whereNull('revoked_at')->sole();
        $this->assertSame($second->json('session.id'), $current->id);
        $this->assertSame($device->fresh()->session_generation, $current->device_generation);
    }

    public function test_shared_login_without_pin_pepper_cannot_create_a_session(): void
    {
        [$employee, , $credential] = $this->sharedFixture();
        config(['identity.pin.pepper' => '']);

        $this->withHeader('X-Shared-Device-Token', $credential)
            ->postJson('/api/v1/shared-device/login-pin', ['user_id' => $employee->id, 'pin' => '0007'])
            ->assertStatus(503)->assertJsonPath('code', 'IDENTITY_NOT_CONFIGURED');

        $this->assertSame(0, $employee->authSessions()->count());
        $this->assertSame(0, $employee->tokens()->count());
    }

    public function test_web_pin_login_uses_cookie_session_without_returning_a_bearer_token(): void
    {
        [$employee, $device, $credential] = $this->sharedFixture();

        $this->withCookie('gam_shared_device', $credential)
            ->withCredentials()
            ->getJson('/api/v1/shared-device/web')
            ->assertOk()
            ->assertJsonPath('data.id', $device->getKey());

        $response = $this->withCookie('gam_shared_device', $credential)
            ->withCredentials()
            ->postJson('/api/v1/shared-device/web/login-pin', [
                'user_id' => $employee->getKey(),
                'pin' => '0007',
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('user.id', $employee->getKey())
            ->assertJsonMissingPath('access_token');

        $this->assertDatabaseHas('auth_sessions', [
            'user_id' => $employee->getKey(),
            'shared_device_id' => $device->getKey(),
            'kind' => 'shared_user',
            'transport' => 'cookie',
        ]);

        $session = $employee->authSessions()->sole();
        $cookie = $response->getCookie(config('session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->travel(5)->seconds();
        $this->app['auth']->forgetGuards();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-GAM-Session', $session->id)
            ->postJson('/api/v1/shared-device/web/activity')->assertOk()->assertJsonStructure(['expires_at']);
        $this->assertTrue($session->fresh()->last_user_activity_at->greaterThan($session->last_user_activity_at));
    }

    public function test_web_local_revocation_rejects_a_bad_password_then_expires_the_device_cookie(): void
    {
        [, $device, $credential, $admin] = $this->sharedFixture();
        $this->withCookie('gam_shared_device', $credential)->withCredentials();
        $url = '/api/v1/shared-device/web/pairing';
        $this->deleteJson($url, ['email' => $admin->email, 'password' => 'incorrect'])
            ->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->assertNull($device->fresh()->revoked_at);
        $this->deleteJson($url, ['email' => $admin->email, 'password' => 'password'])
            ->assertOk()->assertCookieExpired('gam_shared_device');
        $this->assertNotNull($device->fresh()->revoked_at);
    }

    public function test_local_device_revoke_requires_an_administrator_password(): void
    {
        [$employee, $device, $credential, $admin] = $this->sharedFixture();

        $this->withHeader('X-Shared-Device-Token', $credential)
            ->deleteJson('/api/v1/shared-device/pairing', [
                'email' => $admin->email,
                'password' => 'password',
            ])
            ->assertOk();

        $this->assertDatabaseHas('shared_devices', [
            'id' => $device->getKey(),
        ]);
        $this->assertNotNull($device->fresh()->revoked_at);
        $this->assertNull($employee->fresh()->authSessions()->first());
        $audit = AuditEntry::query()->where('event', 'shared_device_revoked')->latest('id')->firstOrFail();
        $this->assertNull($audit->subject_id);
        $this->assertSame($device->getKey(), $audit->properties->get('subject_key'));
    }

    /** @return array{0: User, 1: SharedDevice, 2: string, 3: User} */
    private function sharedFixture(): array
    {
        $this->seed(IdentityPermissionSeeder::class);

        $employee = User::factory()->devicePin()->create();
        $employee->syncRoles(['employee']);
        $employee->forceFill([
            'pin_hash' => app(PinHasher::class)->hash('0007'),
            'pin_enabled' => true,
            'pin_pepper_version' => config('identity.pin.pepper_version'),
            'pin_daily_window_started_at' => now(),
        ])->save();

        $admin = User::factory()->create();
        $admin->syncRoles(['admin']);
        $secret = Str::random(64);
        $device = SharedDevice::query()->create([
            'name' => 'Test tablet', 'production_unit_id' => $employee->production_unit_id,
            'credential_hash' => hash('sha256', $secret),
            'credential_expires_at' => now()->addYear(),
            'enrolled_by' => $admin->getKey(),
            'enrolled_at' => now(),
        ]);

        $this->assertSame(0, AuthSession::query()->count());

        return [$employee, $device, $device->getKey().'|'.$secret, $admin];
    }
}
