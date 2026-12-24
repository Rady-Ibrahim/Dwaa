<?php

namespace App\Console\Commands;

use App\Models\Upload;
use App\Support\CompareCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneOldUploads extends Command
{
    protected $signature = 'uploads:prune-old {--days=30}';

    protected $description = 'Delete upload files and DB rows older than N days (finished_at).';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        $cutoff = now()->subDays($days);

        $query = Upload::query()
            ->whereNotNull('finished_at')
            ->where('finished_at', '<=', $cutoff)
            ->whereNotIn('status', ['processing'])
            ->whereDoesntHave('offers', fn ($query) => $query->where('is_active', true));

        $this->info('Found '.$query->count().' uploads to prune.');

        $deleted = 0;
        $deletedIds = [];
        $query->chunkById(100, function ($uploads) use (&$deleted, &$deletedIds) {
            foreach ($uploads as $u) {
                $filePath = $u->file_path;
                $uploadId = (int) $u->id;

                $u->delete();

                if ($filePath && Storage::disk('local')->exists($filePath)) {
                    Storage::disk('local')->delete($filePath);
                }

                $deletedIds[] = $uploadId;
                $deleted++;
            }
        });

        if ($deleted > 0) {
            CompareCache::invalidateAfterBulkCleanup($deletedIds);
        }

        $this->info("Pruned {$deleted} uploads.");

        return 0;
    }
}
