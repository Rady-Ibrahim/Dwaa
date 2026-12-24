<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Support\CatalogCache;
use App\Support\CompareCache;
use App\Support\SearchCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_products_endpoint_is_cached_until_version_bump(): void
    {
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create([
            'supplier_id' => $supplier->id,
            'name_ar' => 'باراسيتامول 500',
            'name_en' => null,
        ]);
        $offer = Offer::query()->create([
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

        $this->getJson('/api/products?min_price=0')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.price', 15);

        // Bypass Eloquent events to prove the response came from cache.
        DB::table('offers')->where('id', $offer->id)->update(['price' => 99]);

        $this->getJson('/api/products?min_price=0')
            ->assertOk()
            ->assertJsonPath('data.0.price', 15);

        CatalogCache::invalidate();

        $this->getJson('/api/products?min_price=0')
            ->assertOk()
            ->assertJsonPath('data.0.price', 99);
    }

    public function test_offer_and_product_writes_invalidate_catalog_and_search_versions(): void
    {
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create(['supplier_id' => $supplier->id]);
        $offer = Offer::query()->create([
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'price' => 10,
            'discount' => 0,
            'expires_at' => now()->addDays(3),
            'is_active' => true,
        ]);

        $catalogVersion = CatalogCache::version();
        $searchVersion = SearchCache::version();

        $offer->update(['price' => 12]);

        $this->assertSame($catalogVersion + 1, CatalogCache::version());
        $this->assertSame($searchVersion + 1, SearchCache::version());

        $catalogVersion = CatalogCache::version();
        $product->update(['name_ar' => 'اسم محدث']);

        $this->assertSame($catalogVersion + 1, CatalogCache::version());
    }

    public function test_bulk_cleanup_invalidation_also_bumps_catalog_version(): void
    {
        $version = CatalogCache::version();

        CompareCache::invalidateAfterBulkCleanup([]);

        $this->assertSame($version + 1, CatalogCache::version());
    }
}
