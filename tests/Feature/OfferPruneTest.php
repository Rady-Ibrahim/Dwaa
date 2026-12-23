<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Upload;
use App\Support\CompareCache;
use App\Support\SearchCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OfferPruneTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_deactivates_expired_offers_in_chunks_by_default(): void
    {
        [$expired, $active] = $this->createOffers();

        Artisan::call('offers:prune-expired', ['--chunk' => 100]);

        $this->assertFalse($expired->refresh()->is_active);
        $this->assertTrue($active->refresh()->is_active);
        $this->assertDatabaseHas('offers', ['id' => $expired->id]);
    }

    public function test_prune_can_physically_delete_expired_offers(): void
    {
        [$expired, $active] = $this->createOffers();

        Artisan::call('offers:prune-expired', ['--chunk' => 100, '--delete' => true]);

        $this->assertDatabaseMissing('offers', ['id' => $expired->id]);
        $this->assertDatabaseHas('offers', ['id' => $active->id]);
    }

    public function test_prune_invalidates_platform_upload_and_search_caches(): void
    {
        [$expired] = $this->createOffers();

        $upload = Upload::query()->create([
            'supplier_id' => $expired->supplier_id,
            'file_path' => 'uploads/test/file.xlsx',
            'column_map' => [],
            'status' => 'done',
            'finished_at' => now(),
        ]);

        $expired->update(['upload_id' => $upload->id]);

        $platformKey = CompareCache::platformKey();
        $uploadKey = CompareCache::uploadKey($upload->id);

        Cache::put($platformKey, ['old'], 3600);
        Cache::put($platformKey.':stale', ['old'], 3600);
        Cache::put($uploadKey, ['old'], 3600);
        Cache::put($uploadKey.':stale', ['old'], 3600);

        $version = SearchCache::version();

        Artisan::call('offers:prune-expired', ['--chunk' => 100]);

        $this->assertNull(Cache::get($platformKey));
        $this->assertNull(Cache::get($platformKey.':stale'));
        $this->assertNull(Cache::get($uploadKey));
        $this->assertNull(Cache::get($uploadKey.':stale'));
        $this->assertSame($version + 1, SearchCache::version());
    }

    /**
     * @return array{0: Offer, 1: Offer}
     */
    private function createOffers(): array
    {
        $supplier = Supplier::factory()->create();
        $productA = Product::factory()->create(['supplier_id' => $supplier->id]);
        $productB = Product::factory()->create(['supplier_id' => $supplier->id]);

        $expired = Offer::query()->create([
            'product_id' => $productA->id,
            'supplier_id' => $supplier->id,
            'price' => 10,
            'discount' => 0,
            'expires_at' => now()->subDay(),
            'is_active' => true,
        ]);

        $active = Offer::query()->create([
            'product_id' => $productB->id,
            'supplier_id' => $supplier->id,
            'price' => 20,
            'discount' => 0,
            'expires_at' => now()->addDay(),
            'is_active' => true,
        ]);

        return [$expired, $active];
    }
}
