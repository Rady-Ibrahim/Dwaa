<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Product;
use App\Models\ProductAlias;
use App\Models\SearchLog;
use App\Models\Supplier;
use App\Models\UnmatchedProduct;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserFavorite;
use App\Support\CatalogCache;
use App\Support\CompareCache;
use App\Support\SearchCache;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_is_dry_run_by_default_and_changes_nothing(): void
    {
        $supplier = Supplier::factory()->create();
        [$staleProduct, $staleOffer] = $this->createOfferFor(
            $supplier,
            ['is_active' => false],
            40
        );
        $orphan = Product::factory()->create(['supplier_id' => $supplier->id]);

        $exitCode = Artisan::call('catalog:cleanup-stale', [
            '--days' => 30,
            '--chunk' => 100,
            '--sleep' => 0,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('offers', ['id' => $staleOffer->id]);
        $this->assertDatabaseHas('products', ['id' => $staleProduct->id]);
        $this->assertDatabaseHas('products', ['id' => $orphan->id]);
        $this->assertStringContainsString('Dry run only', Artisan::output());
    }

    public function test_cleanup_deletes_old_inactive_and_expired_offers_while_keeping_active_and_grace_offers(): void
    {
        $supplier = Supplier::factory()->create();

        [$inactiveOldProduct, $inactiveOldOffer] = $this->createOfferFor(
            $supplier,
            ['is_active' => false],
            40
        );
        [$expiredOldProduct, $expiredOldOffer] = $this->createOfferFor(
            $supplier,
            ['expires_at' => now()->subDays(40)]
        );
        [$activeProduct, $activeOffer] = $this->createOfferFor($supplier, [], 60);
        [$inactiveGraceProduct, $inactiveGraceOffer] = $this->createOfferFor(
            $supplier,
            ['is_active' => false],
            5
        );
        [$expiredGraceProduct, $expiredGraceOffer] = $this->createOfferFor(
            $supplier,
            ['expires_at' => now()->subDays(5)]
        );

        Artisan::call('catalog:cleanup-stale', [
            '--delete' => true,
            '--days' => 30,
            '--chunk' => 100,
            '--sleep' => 0,
        ]);

        $this->assertDatabaseMissing('offers', ['id' => $inactiveOldOffer->id]);
        $this->assertDatabaseMissing('offers', ['id' => $expiredOldOffer->id]);
        $this->assertDatabaseMissing('products', ['id' => $inactiveOldProduct->id]);
        $this->assertDatabaseMissing('products', ['id' => $expiredOldProduct->id]);

        $this->assertDatabaseHas('offers', ['id' => $activeOffer->id]);
        $this->assertDatabaseHas('offers', ['id' => $inactiveGraceOffer->id]);
        $this->assertDatabaseHas('offers', ['id' => $expiredGraceOffer->id]);

        $this->assertDatabaseHas('products', ['id' => $activeProduct->id]);
        $this->assertDatabaseHas('products', ['id' => $inactiveGraceProduct->id]);
        $this->assertDatabaseHas('products', ['id' => $expiredGraceProduct->id]);
    }

    public function test_orphan_cleanup_preserves_referenced_products_and_custom_aliases(): void
    {
        $supplier = Supplier::factory()->create();

        $plainOrphan = Product::factory()->create(['supplier_id' => $supplier->id]);
        $plainAlias = $this->addAlias($plainOrphan);

        $customAliasOrphan = Product::factory()->create(['supplier_id' => $supplier->id]);
        $this->addAlias($customAliasOrphan);
        $customAlias = $this->addAlias($customAliasOrphan, 'custom-alias-'.$customAliasOrphan->id);

        $favoriteProduct = Product::factory()->create(['supplier_id' => $supplier->id]);
        $user = User::factory()->create();
        $favorite = UserFavorite::query()->create([
            'user_id' => $user->id,
            'product_id' => $favoriteProduct->id,
        ]);

        $unmatchedProduct = Product::factory()->create(['supplier_id' => $supplier->id]);
        $upload = Upload::factory()->create(['supplier_id' => $supplier->id]);
        $unmatched = UnmatchedProduct::query()->create([
            'upload_id' => $upload->id,
            'raw_name' => 'unmatched raw',
            'normalized_name' => 'unmatched-normalized-'.$unmatchedProduct->id,
            'status' => 'resolved',
            'resolved_product_id' => $unmatchedProduct->id,
            'resolved_at' => now(),
        ]);

        $searchLogProduct = Product::factory()->create(['supplier_id' => $supplier->id]);
        $searchLog = SearchLog::factory()->create([
            'product_id' => $searchLogProduct->id,
            'query' => 'referenced search',
        ]);

        Artisan::call('catalog:cleanup-stale', [
            '--force' => true,
            '--days' => 30,
            '--chunk' => 100,
            '--sleep' => 0,
        ]);

        $this->assertDatabaseMissing('products', ['id' => $plainOrphan->id]);
        $this->assertDatabaseMissing('product_aliases', ['id' => $plainAlias->id]);
        $this->assertDatabaseHas('products', ['id' => $customAliasOrphan->id]);
        $this->assertDatabaseHas('product_aliases', ['id' => $customAlias->id]);
        $this->assertDatabaseHas('products', ['id' => $favoriteProduct->id]);
        $this->assertDatabaseHas('user_favorites', ['id' => $favorite->id]);
        $this->assertDatabaseHas('products', ['id' => $unmatchedProduct->id]);
        $this->assertDatabaseHas('unmatched_products', [
            'id' => $unmatched->id,
            'resolved_product_id' => $unmatchedProduct->id,
        ]);
        $this->assertDatabaseHas('products', ['id' => $searchLogProduct->id]);
        $this->assertDatabaseHas('search_logs', [
            'id' => $searchLog->id,
            'product_id' => $searchLogProduct->id,
        ]);
    }

    public function test_cleanup_invalidates_platform_upload_search_and_catalog_caches(): void
    {
        $supplier = Supplier::factory()->create();
        $upload = Upload::factory()->create(['supplier_id' => $supplier->id]);
        $this->createOfferFor(
            $supplier,
            ['is_active' => false, 'upload_id' => $upload->id],
            40
        );

        $platformKey = CompareCache::platformKey();
        $uploadKey = CompareCache::uploadKey($upload->id);
        Cache::put($platformKey, ['old'], 3600);
        Cache::put($platformKey.':stale', ['old'], 3600);
        Cache::put($uploadKey, ['old'], 3600);
        Cache::put($uploadKey.':stale', ['old'], 3600);

        $searchVersion = SearchCache::version();
        $catalogVersion = CatalogCache::version();

        Artisan::call('catalog:cleanup-stale', [
            '--delete' => true,
            '--days' => 30,
            '--chunk' => 100,
            '--sleep' => 0,
        ]);

        $this->assertNull(Cache::get($platformKey));
        $this->assertNull(Cache::get($platformKey.':stale'));
        $this->assertNull(Cache::get($uploadKey));
        $this->assertNull(Cache::get($uploadKey.':stale'));
        $this->assertSame($searchVersion + 1, SearchCache::version());
        $this->assertSame($catalogVersion + 1, CatalogCache::version());
    }

    public function test_explicit_dry_run_wins_over_delete_flag(): void
    {
        $supplier = Supplier::factory()->create();
        [$product, $offer] = $this->createOfferFor(
            $supplier,
            ['is_active' => false],
            40
        );

        Artisan::call('catalog:cleanup-stale', [
            '--delete' => true,
            '--dry-run' => true,
            '--days' => 30,
            '--chunk' => 100,
            '--sleep' => 0,
        ]);

        $this->assertDatabaseHas('offers', ['id' => $offer->id]);
        $this->assertDatabaseHas('products', ['id' => $product->id]);
    }

    public function test_cleanup_is_scheduled_every_ten_days(): void
    {
        Artisan::call('schedule:list');

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'catalog:cleanup-stale'));

        $this->assertNotNull($event);
        $this->assertSame('0 3 */10 * *', $event->expression);
        $this->assertStringContainsString('--delete', (string) $event->command);
    }

    /**
     * @return array{0: Product, 1: Offer}
     */
    private function createOfferFor(Supplier $supplier, array $attributes = [], ?int $updatedDaysAgo = null): array
    {
        $product = Product::factory()->create(['supplier_id' => $supplier->id]);
        $offer = Offer::query()->create(array_merge([
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'price' => 10,
            'discount' => 0,
            'expires_at' => now()->addDays(3),
            'is_active' => true,
        ], $attributes));

        if ($updatedDaysAgo !== null) {
            DB::table('offers')->where('id', $offer->id)->update([
                'updated_at' => now()->subDays($updatedDaysAgo),
            ]);
        }

        return [$product, $offer];
    }

    private function addAlias(Product $product, ?string $normalized = null): ProductAlias
    {
        return ProductAlias::query()->create([
            'product_id' => $product->id,
            'name' => $normalized ?? $product->name_ar ?? 'alias',
            'normalized_name' => $normalized ?? $product->normalized_name,
        ]);
    }
}
