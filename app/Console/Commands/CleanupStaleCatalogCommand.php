<?php

namespace App\Console\Commands;

use App\Models\Offer;
use App\Models\Product;
use App\Support\CompareCache;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class CleanupStaleCatalogCommand extends Command
{
    protected $signature = 'catalog:cleanup-stale
        {--days=30 : Retention window in days for inactive or expired offers}
        {--chunk=1000 : Rows per batch}
        {--sleep=100 : Milliseconds between batches}
        {--delete : Permanently delete eligible offers and orphan products}
        {--force : Same as --delete}
        {--dry-run : Report eligible rows without changing data (default)}';

    protected $description = 'Delete stale offers and orphan products in bounded batches';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $chunk = max(100, (int) $this->option('chunk'));
        $sleepMs = max(0, (int) $this->option('sleep'));
        $dryRun = (bool) $this->option('dry-run')
            || (! $this->option('delete') && ! $this->option('force'));
        $cutoff = now()->subDays($days);

        $offerCount = $this->staleOffersQuery($cutoff)->count();
        $productCount = $this->orphanProductsQuery($cutoff)->count();

        $this->info("Retention window: {$days} days.");
        $this->info("Stale offers eligible: {$offerCount}.");
        $this->info("Orphan products eligible after offer cleanup: {$productCount}.");

        if ($dryRun) {
            $this->info('Dry run only. No data changed. Re-run with --delete to apply.');

            return self::SUCCESS;
        }

        $deletedOffers = 0;
        $uploadIds = [];

        $this->staleOffersQuery($cutoff)->chunkById($chunk, function ($offers) use (&$deletedOffers, &$uploadIds, $sleepMs) {
            $ids = $offers->modelKeys();

            foreach ($offers as $offer) {
                if ($offer->upload_id !== null) {
                    $uploadIds[(int) $offer->upload_id] = true;
                }
            }

            $deletedOffers += Offer::query()->whereKey($ids)->delete();

            $this->info("Deleted {$deletedOffers} stale offers...");

            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        });

        $deletedProducts = 0;

        $this->orphanProductsQuery($cutoff)->chunkById($chunk, function ($products) use (&$deletedProducts, $sleepMs, $cutoff) {
            $ids = $products->modelKeys();

            $deletedProducts += $this->orphanProductsQuery($cutoff)
                ->whereKey($ids)
                ->delete();

            $this->info("Deleted {$deletedProducts} orphan products...");

            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        });

        if ($deletedOffers > 0 || $deletedProducts > 0) {
            CompareCache::invalidateAfterBulkCleanup(array_keys($uploadIds));
        }

        $this->info("Done. Deleted {$deletedOffers} stale offers and {$deletedProducts} orphan products.");

        return self::SUCCESS;
    }

    private function staleOffersQuery(CarbonInterface $cutoff): Builder
    {
        return Offer::query()->where(function (Builder $query) use ($cutoff) {
            $query->where(function (Builder $inactive) use ($cutoff) {
                $inactive->where('is_active', false)
                    ->where('updated_at', '<=', $cutoff);
            })->orWhere(function (Builder $expired) use ($cutoff) {
                $expired->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $cutoff);
            });
        });
    }

    private function orphanProductsQuery(CarbonInterface $cutoff): Builder
    {
        return Product::query()
            ->whereDoesntHave('offers', function (Builder $offers) use ($cutoff) {
                $this->applySurvivingOfferConditions($offers, $cutoff);
            })
            ->whereDoesntHave('aliases', function (Builder $aliases) {
                $aliases->whereColumn('product_aliases.normalized_name', '!=', 'products.normalized_name');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('user_favorites')
                    ->whereColumn('user_favorites.product_id', 'products.id');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('unmatched_products')
                    ->whereColumn('unmatched_products.resolved_product_id', 'products.id');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('search_logs')
                    ->whereColumn('search_logs.product_id', 'products.id');
            });
    }

    private function applySurvivingOfferConditions(Builder $query, CarbonInterface $cutoff): void
    {
        $query->where(function (Builder $surviving) use ($cutoff) {
            $surviving->where(function (Builder $notInactiveOld) use ($cutoff) {
                $notInactiveOld->where('is_active', true)
                    ->orWhere('updated_at', '>', $cutoff);
            })->where(function (Builder $notExpiredOld) use ($cutoff) {
                $notExpiredOld->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $cutoff);
            });
        });
    }
}
