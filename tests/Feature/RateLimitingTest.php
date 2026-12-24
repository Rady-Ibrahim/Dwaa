<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_products_endpoint_is_limited_per_authenticated_user(): void
    {
        config(['rate_limits.products_per_minute' => 1]);

        [$user, $supplier] = $this->makeCatalogData();
        $other = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/products')->assertOk();
        $this->getJson('/api/products')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('X-Request-Id')
            ->assertJsonPath('status', 'error');

        Sanctum::actingAs($other);

        $this->getJson('/api/products')->assertOk();
    }

    public function test_search_endpoint_is_rate_limited(): void
    {
        config(['rate_limits.search_per_minute' => 1]);

        [$user] = $this->makeCatalogData();

        Sanctum::actingAs($user);

        $this->getJson('/api/search?q=باراسيتامول')->assertOk();
        $this->getJson('/api/search?q=باراسيتامول')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('status', 'error');
    }

    public function test_login_is_limited_by_device_fingerprint(): void
    {
        config([
            'rate_limits.login_per_minute' => 100,
            'rate_limits.login_device_per_minute' => 2,
        ]);

        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $payload = [
            'phone' => $user->phone,
            'password' => 'wrong-password',
            'device_name' => 'Rate Test Phone',
            'device_fingerprint' => 'rate-limit-fingerprint',
        ];

        $this->postJson('/api/login', $payload)->assertStatus(422);
        $this->postJson('/api/login', $payload)->assertStatus(422);
        $this->postJson('/api/login', $payload)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('status', 'error');
    }

    /**
     * @return array{0: User, 1: Supplier}
     */
    private function makeCatalogData(): array
    {
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create([
            'supplier_id' => $supplier->id,
            'name_ar' => 'باراسيتامول 500',
            'name_en' => null,
            'normalized_name' => 'باراسيتامول 500',
        ]);

        Offer::query()->create([
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'price' => 15,
            'discount' => 10,
            'expires_at' => now()->addDays(3),
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        return [$user, $supplier];
    }
}
