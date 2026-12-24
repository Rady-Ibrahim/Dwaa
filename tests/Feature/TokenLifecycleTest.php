<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class TokenLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_refresh_reuses_the_same_replacement_for_concurrent_tabs(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $oldToken = $user->createToken('test-device')->plainTextToken;

        $first = $this->withToken($oldToken)->postJson('/api/refresh');
        $first->assertOk();

        $second = $this->withToken($oldToken)->postJson('/api/refresh');
        $second->assertOk();

        $this->assertSame($first->json('token'), $second->json('token'));
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_api_rejects_expired_tokens(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $token = $user->createToken('expired-api-device');
        $token->accessToken->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_client_cookie_auth_rejects_expired_tokens(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $token = $user->createToken('expired-device');
        $token->accessToken->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->withCookie('client_token', $token->plainTextToken)
            ->get('/client/search')
            ->assertRedirect(route('client.login'));
    }

    public function test_login_links_token_to_device_and_enforces_the_device_limit(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
            'max_devices' => 1,
        ]);

        $this->postJson('/api/login', [
            'phone' => $user->phone,
            'password' => 'password',
            'device_name' => 'First Phone',
            'device_fingerprint' => 'first-fingerprint',
        ])->assertOk();

        $device = $user->devices()->firstOrFail();
        $token = $user->tokens()->firstOrFail();

        $this->assertSame($device->id, $token->user_device_id);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $token->id,
            'user_device_id' => $device->id,
        ]);

        $this->postJson('/api/login', [
            'phone' => $user->phone,
            'password' => 'password',
            'device_name' => 'Second Phone',
            'device_fingerprint' => 'second-fingerprint',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'device_limit_reached')
            ->assertJsonPath('max_devices', 1)
            ->assertJsonStructure(['errors' => ['phone']]);

        $this->assertSame(1, $user->devices()->count());
    }

    public function test_login_uses_device_cookie_when_fingerprint_is_missing(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
            'max_devices' => 1,
        ]);

        $this->postJson('/api/login', [
            'phone' => $user->phone,
            'password' => 'password',
            'device_name' => 'Cookie Device',
        ])->assertOk();

        $device = $user->devices()->firstOrFail();

        $this->withCredentials()
            ->withUnencryptedCookie('device_id', $device->device_fingerprint)
            ->postJson('/api/login', [
                'phone' => $user->phone,
                'password' => 'password',
                'device_name' => 'Cookie Device',
            ])->assertOk();

        $this->assertSame(1, $user->devices()->count());
    }

    public function test_device_limit_warning_is_throttled(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
            'max_devices' => 1,
        ]);

        $this->postJson('/api/login', [
            'phone' => $user->phone,
            'password' => 'password',
            'device_name' => 'First Phone',
            'device_fingerprint' => 'first-fingerprint',
        ])->assertOk();

        Log::spy();

        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/login', [
                'phone' => $user->phone,
                'password' => 'password',
                'device_name' => 'Second Phone',
                'device_fingerprint' => 'second-fingerprint',
            ])->assertStatus(409);
        }

        Log::shouldHaveReceived('warning')
            ->with('Login blocked — max registered devices reached', Mockery::any())
            ->once();
    }

    public function test_device_revocation_deletes_that_device_and_legacy_tokens(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $device = UserDevice::query()->create([
            'user_id' => $user->id,
            'device_fingerprint' => 'device-fingerprint',
            'device_name' => 'Test Device',
            'first_seen_at' => now(),
            'last_login_at' => now(),
        ]);

        $linked = $user->createToken('linked-device');
        $linked->accessToken->forceFill(['user_device_id' => $device->id])->save();

        $otherDevice = UserDevice::query()->create([
            'user_id' => $user->id,
            'device_fingerprint' => 'other-fingerprint',
            'device_name' => 'Other Device',
            'first_seen_at' => now(),
            'last_login_at' => now(),
        ]);

        $other = $user->createToken('other-device');
        $other->accessToken->forceFill(['user_device_id' => $otherDevice->id])->save();

        $legacy = $user->createToken('legacy-device');

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/admin/users/{$user->id}/devices/{$device->id}")
            ->assertOk()
            ->assertJsonPath('revoked_tokens', 2);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $linked->accessToken->id,
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $legacy->accessToken->id,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $other->accessToken->id,
        ]);
        $this->assertDatabaseMissing('user_devices', [
            'id' => $device->id,
        ]);
        $this->assertDatabaseHas('user_devices', [
            'id' => $otherDevice->id,
        ]);
    }

    public function test_revoke_token_command_supports_dry_run_token_ids_and_user_filter(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);
        $other = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $abusive = $user->createToken('abusive-device');
        $sibling = $user->createToken('sibling-device');
        $unrelated = $other->createToken('other-user-device');

        $this->artisan('sanctum:revoke-token', [
            'token' => [(string) $abusive->accessToken->id],
            '--dry-run' => true,
        ])->expectsOutput('Would revoke 1 personal access token(s).')->assertSuccessful();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $abusive->accessToken->id]);

        $this->artisan('sanctum:revoke-token', [
            'token' => [(string) $abusive->accessToken->id],
        ])->expectsOutput('Revoked 1 personal access token(s).')->assertSuccessful();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $abusive->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $sibling->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $unrelated->accessToken->id]);

        $this->artisan('sanctum:revoke-token', ['--user' => (string) $user->id])
            ->expectsOutput('Revoked 1 personal access token(s).')
            ->assertSuccessful();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $sibling->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $unrelated->accessToken->id]);
    }

    public function test_auth_debug_logs_are_gated_and_warnings_carry_request_id(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $payload = [
            'phone' => $user->phone,
            'password' => 'wrong-password',
            'device_name' => 'Debug Test Phone',
            'device_fingerprint' => 'debug-test-fingerprint',
        ];

        Log::spy();
        config(['logging.auth_debug' => false]);

        $this->postJson('/api/login', $payload)->assertStatus(422);

        Log::shouldNotHaveReceived('info', ['API login attempt', Mockery::any()]);
        Log::shouldHaveReceived('warning')
            ->with('API login failed', Mockery::on(
                fn (array $context) => ! empty($context['request_id'])
            ));

        Log::spy();
        config(['logging.auth_debug' => true]);

        $this->postJson('/api/login', $payload)->assertStatus(422);

        Log::shouldHaveReceived('info')
            ->with('API login attempt', Mockery::on(
                fn (array $context) => ! empty($context['request_id'])
            ));
    }

    public function test_prune_command_deletes_only_inactive_tokens(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
        ]);

        $oldToken = $user->createToken('old-device');
        DB::table('personal_access_tokens')
            ->where('id', $oldToken->accessToken->id)
            ->update([
                'created_at' => now()->subDays(40),
                'updated_at' => now()->subDays(40),
                'last_used_at' => null,
            ]);

        $recentToken = $user->createToken('recent-device');

        $this->artisan('sanctum:prune-tokens', ['--dry-run' => true])
            ->expectsOutput('Would delete 1 personal access tokens.')
            ->assertSuccessful();

        $this->artisan('sanctum:prune-tokens')
            ->expectsOutput('Deleted 1 personal access tokens.')
            ->assertSuccessful();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $oldToken->accessToken->id,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $recentToken->accessToken->id,
        ]);
    }
}
