<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Product;
use App\Models\SearchLog;
use App\Models\Supplier;
use App\Models\User;
use App\Services\NormalizerService;
use App\Services\SearchService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_returns_matching_product_and_logs_cache_hits(): void
    {
        Cache::flush();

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

        Sanctum::actingAs($user);

        $first = $this->getJson('/api/search?q=باراسيتامول');
        $first->assertOk();
        $first->assertJsonPath('count', 1);
        $first->assertJsonPath('results.0.id', $product->id);

        $this->getJson('/api/search?q=باراسيتامول')->assertOk();

        $this->assertSame(2, SearchLog::query()
            ->where('user_id', $user->id)
            ->where('source', SearchLog::SOURCE_TEXT)
            ->count());
    }

    public function test_zero_offer_products_do_not_starve_search_results(): void
    {
        $supplier = Supplier::factory()->create();

        foreach (range(1, 5) as $i) {
            Product::factory()->create([
                'supplier_id' => $supplier->id,
                'name_ar' => 'باراسيتامول بدون عرض '.$i,
                'name_en' => null,
                'normalized_name' => 'باراسيتامول بدون عرض '.$i,
            ]);
        }

        $target = Product::factory()->create([
            'supplier_id' => $supplier->id,
            'name_ar' => 'باراسيتامول 500',
            'name_en' => null,
            'normalized_name' => 'باراسيتامول 500',
        ]);

        Offer::query()->create([
            'product_id' => $target->id,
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

        $result = app(SearchService::class)->search($user, 'باراسيتامول', 1, ['log' => false]);

        $this->assertSame(1, $result['count']);
        $this->assertSame($target->id, $result['results'][0]['id']);
    }

    public function test_search_hides_offers_from_inactive_suppliers(): void
    {
        Cache::flush();

        $supplier = Supplier::factory()->create(['is_active' => false]);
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

        Sanctum::actingAs($user);

        $this->getJson('/api/search?q=باراسيتامول')
            ->assertOk()
            ->assertJsonPath('count', 0);
    }

    public function test_search_fuzzy_matches_active_spelling_variant_when_prefix_fills_limit(): void
    {
        $normalizer = app(NormalizerService::class);
        $supplier = Supplier::factory()->create(['is_active' => true]);
        $inactiveSupplier = Supplier::factory()->create(['is_active' => false]);

        $makeProduct = function (Supplier $productSupplier, string $name) use ($normalizer): Product {
            return Product::factory()->create([
                'supplier_id' => $productSupplier->id,
                'name_ar' => $name,
                'name_en' => null,
                'normalized_name' => $normalizer->normalize($name),
                'phonetic_key' => $normalizer->phoneticConsonantKey($name),
            ]);
        };

        $makeOffer = function (Product $product, Supplier $productSupplier, ?CarbonInterface $expiresAt = null): Offer {
            return Offer::query()->create([
                'product_id' => $product->id,
                'supplier_id' => $productSupplier->id,
                'price' => 15,
                'discount' => 10,
                'expires_at' => $expiresAt ?? now()->addDays(3),
                'is_active' => true,
            ]);
        };

        foreach (['بنادول 500', 'بنادول 650'] as $name) {
            $makeOffer($makeProduct($supplier, $name), $supplier);
        }

        $variant = $makeProduct($supplier, 'بانادول اكسترا 48 قرص');
        $makeOffer($variant, $supplier);

        $inactiveSupplierVariant = $makeProduct($inactiveSupplier, 'بانادول 1000');
        $makeOffer($inactiveSupplierVariant, $inactiveSupplier);

        $expiredVariant = $makeProduct($supplier, 'بانادول 650');
        $makeOffer($expiredVariant, $supplier, now()->subDay());

        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        $result = app(SearchService::class)->search($user, 'بنادول', 2, ['log' => false]);
        $resultIds = collect($result['results'])->pluck('id')->all();

        $this->assertSame(2, $result['count']);
        $this->assertContains($variant->id, $resultIds);
        $this->assertNotContains($inactiveSupplierVariant->id, $resultIds);
        $this->assertNotContains($expiredVariant->id, $resultIds);
    }
}
