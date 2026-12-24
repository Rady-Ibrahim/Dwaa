<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\Upload;
use App\Services\UploadService;
use App\Support\CompareCache;
use App\Support\SearchCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UploadsPruneTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_upload_keeps_physical_old_files_until_new_upload_completes()
    {
        Storage::fake('local');

        $supplier = Supplier::factory()->create();

        $oldPath = 'uploads/old/oldfile.xlsx';
        Storage::disk('local')->put($oldPath, 'old');

        $old = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $oldPath,
            'status' => 'done',
            'column_map' => [],
            'finished_at' => now()->subDays(10),
        ]);

        $processingPath = 'uploads/processing/file.xlsx';
        Storage::disk('local')->put($processingPath, 'processing');
        $processing = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $processingPath,
            'status' => 'processing',
            'column_map' => [],
        ]);

        Bus::fake();
        $service = app(UploadService::class);

        $file = UploadedFile::fake()->create('new.xlsx');
        $newUpload = $service->storeUpload($supplier->id, $file, ['name' => 'A', 'price' => 'B']);

        // old physical file must remain until the replacement upload succeeds
        $this->assertTrue(Storage::disk('local')->exists($oldPath));

        // DB records should still exist
        $this->assertNotNull(Upload::query()->find($old->id));

        // processing file should NOT be deleted
        $this->assertTrue(Storage::disk('local')->exists($processingPath));
    }

    public function test_prune_old_command_deletes_files_and_db_records_older_than_days()
    {
        Storage::fake('local');

        $supplier = Supplier::factory()->create();

        $veryOldPath = 'uploads/very_old/file.xlsx';
        Storage::disk('local')->put($veryOldPath, 'x');

        $veryOld = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $veryOldPath,
            'status' => 'done',
            'column_map' => [],
            'finished_at' => now()->subDays(40),
        ]);

        $recentPath = 'uploads/recent/file.xlsx';
        Storage::disk('local')->put($recentPath, 'y');
        $recent = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $recentPath,
            'status' => 'done',
            'column_map' => [],
            'finished_at' => now()->subDays(10),
        ]);

        Artisan::call('uploads:prune-old', ['--days' => 30]);

        $this->assertFalse(Storage::disk('local')->exists($veryOldPath));
        $this->assertNull(Upload::query()->find($veryOld->id));

        $this->assertTrue(Storage::disk('local')->exists($recentPath));
        $this->assertNotNull(Upload::query()->find($recent->id));
    }

    public function test_prune_old_command_invalidates_upload_and_search_caches(): void
    {
        Storage::fake('local');

        $supplier = Supplier::factory()->create();
        $upload = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => 'uploads/old/file.xlsx',
            'status' => 'done',
            'column_map' => [],
            'finished_at' => now()->subDays(40),
        ]);

        $uploadKey = CompareCache::uploadKey($upload->id);
        Cache::put($uploadKey, ['old'], 3600);
        Cache::put($uploadKey.':stale', ['old'], 3600);

        $version = SearchCache::version();

        Artisan::call('uploads:prune-old', ['--days' => 30]);

        $this->assertNull(Cache::get($uploadKey));
        $this->assertNull(Cache::get($uploadKey.':stale'));
        $this->assertSame($version + 1, SearchCache::version());
    }
}
