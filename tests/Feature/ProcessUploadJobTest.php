<?php

namespace Tests\Feature;

use App\Jobs\ProcessUploadJob;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Upload;
use App\Services\NormalizerService;
use App\Services\RankingService;
use App\Services\SupplierOfferProductResolver;
use App\Services\XlsxSanitizer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PDOException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ProcessUploadJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_upserts_offers_without_deleting_unchanged_rows(): void
    {
        Storage::fake('local');

        $normalizer = app(NormalizerService::class);
        $supplier = Supplier::factory()->create();

        $existing = Product::factory()->create([
            'supplier_id' => $supplier->id,
            'name_ar' => 'باراسيتامول 500',
            'name_en' => null,
            'normalized_name' => $normalizer->normalize('باراسيتامول 500'),
            'phonetic_key' => $normalizer->phoneticConsonantKey('باراسيتامول 500'),
        ]);

        $existingOffer = Offer::query()->create([
            'product_id' => $existing->id,
            'supplier_id' => $supplier->id,
            'upload_id' => null,
            'price' => 10,
            'discount' => 0,
            'expires_at' => now()->addDays(3),
            'is_active' => true,
        ]);

        $stale = Product::factory()->create([
            'supplier_id' => $supplier->id,
            'name_ar' => 'منتج قديم',
            'name_en' => null,
            'normalized_name' => $normalizer->normalize('منتج قديم'),
            'phonetic_key' => $normalizer->phoneticConsonantKey('منتج قديم'),
        ]);

        $staleOffer = Offer::query()->create([
            'product_id' => $stale->id,
            'supplier_id' => $supplier->id,
            'upload_id' => null,
            'price' => 20,
            'discount' => 0,
            'expires_at' => now()->addDays(3),
            'is_active' => true,
        ]);

        $path = 'uploads/offers.xlsx';
        Storage::disk('local')->put($path, $this->xlsxContents([
            ['باراسيتامول 500', 15],
            ['منتج جديد', 30],
        ]));

        $upload = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $path,
            'original_name' => 'offers.xlsx',
            'column_map' => ['name' => 0, 'price' => 1],
            'status' => 'pending',
        ]);

        (new ProcessUploadJob($upload))->handle(
            $normalizer,
            app(SupplierOfferProductResolver::class),
            app(RankingService::class),
            app(XlsxSanitizer::class),
        );

        $upload->refresh();
        $this->assertSame('done', $upload->status, (string) $upload->error_msg);
        $this->assertSame(2, $upload->matched_count);

        $existingOffer->refresh();
        $this->assertSame($upload->id, $existingOffer->upload_id);
        $this->assertSame(15.0, (float) $existingOffer->price);
        $this->assertTrue($existingOffer->is_active);

        $staleOffer->refresh();
        $this->assertFalse($staleOffer->is_active);
        $this->assertDatabaseHas('offers', ['id' => $staleOffer->id]);

        $this->assertSame(3, Product::query()->where('supplier_id', $supplier->id)->count());
        $this->assertDatabaseHas('offers', [
            'supplier_id' => $supplier->id,
            'upload_id' => $upload->id,
            'price' => 30,
            'is_active' => true,
        ]);
    }

    public function test_successful_upload_removes_replaced_upload_files(): void
    {
        Storage::fake('local');

        $supplier = Supplier::factory()->create();
        $oldPath = 'uploads/old/previous.xlsx';
        Storage::disk('local')->put($oldPath, 'old');

        $oldUpload = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $oldPath,
            'original_name' => 'previous.xlsx',
            'column_map' => ['name' => 0, 'price' => 1],
            'status' => 'done',
            'finished_at' => now()->subDay(),
        ]);

        $path = 'uploads/new/offers.xlsx';
        Storage::disk('local')->put($path, $this->xlsxContents([
            ['باراسيتامول 500', 15],
        ]));

        $upload = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $path,
            'original_name' => 'offers.xlsx',
            'column_map' => ['name' => 0, 'price' => 1],
            'status' => 'pending',
        ]);

        (new ProcessUploadJob($upload))->handle(
            app(NormalizerService::class),
            app(SupplierOfferProductResolver::class),
            app(RankingService::class),
            app(XlsxSanitizer::class),
        );

        $upload->refresh();
        $this->assertSame('done', $upload->status, (string) $upload->error_msg);
        $this->assertFalse(Storage::disk('local')->exists($oldPath));
        $this->assertNotNull(Upload::query()->find($oldUpload->id));
        $this->assertTrue(Storage::disk('local')->exists($path));
    }

    public function test_failed_upload_rolls_back_partial_changes_and_preserves_existing_offers(): void
    {
        Storage::fake('local');

        $normalizer = app(NormalizerService::class);
        $supplier = Supplier::factory()->create();
        $product = Product::factory()->create([
            'supplier_id' => $supplier->id,
            'name_ar' => 'باراسيتامول 500',
            'normalized_name' => $normalizer->normalize('باراسيتامول 500'),
            'phonetic_key' => $normalizer->phoneticConsonantKey('باراسيتامول 500'),
        ]);
        $offer = Offer::query()->create([
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'price' => 10,
            'discount' => 0,
            'expires_at' => now()->addDays(3),
            'is_active' => true,
        ]);

        $path = 'uploads/failing.xlsx';
        Storage::disk('local')->put($path, $this->xlsxContents([
            ['منتج جديد', 20],
            ['منتج آخر', 30],
        ]));

        $upload = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $path,
            'original_name' => 'failing.xlsx',
            'column_map' => ['name' => 0, 'price' => 1],
            'status' => 'pending',
        ]);

        $resolver = new class($normalizer) extends SupplierOfferProductResolver
        {
            private int $calls = 0;

            public function resolve(string $normalized, string $rawName, int $supplierId): Product
            {
                $this->calls++;

                if ($this->calls === 2) {
                    throw new \RuntimeException('Simulated resolver failure');
                }

                return parent::resolve($normalized, $rawName, $supplierId);
            }
        };

        (new ProcessUploadJob($upload))->handle(
            $normalizer,
            $resolver,
            app(RankingService::class),
            app(XlsxSanitizer::class),
        );

        $this->assertSame('failed', $upload->refresh()->status);
        $offer->refresh();
        $this->assertTrue($offer->is_active);
        $this->assertSame(10.0, (float) $offer->price);
        $this->assertSame(1, Product::query()->where('supplier_id', $supplier->id)->count());
        $this->assertSame(1, Offer::query()->where('supplier_id', $supplier->id)->count());
    }

    public function test_failed_job_does_not_store_raw_database_errors(): void
    {
        $upload = Upload::factory()->create(['status' => 'processing']);

        $pdo = new PDOException(
            "SQLSTATE[42000]: Syntax error or access violation: 1142 SELECT command denied to user 'app'@'localhost' for table 'secrets'"
        );
        $pdo->errorInfo = ['42000', 1142, 'SELECT command denied'];

        $exception = new QueryException(
            'mysql',
            'SELECT * FROM secrets WHERE id = ?',
            [42],
            $pdo
        );

        (new ProcessUploadJob($upload))->failed($exception);

        $upload->refresh();

        $this->assertSame('failed', $upload->status);
        $this->assertStringNotContainsString('secrets', (string) $upload->error_msg);
        $this->assertStringNotContainsString('SELECT', (string) $upload->error_msg);
        $this->assertStringNotContainsString('1142', (string) $upload->error_msg);
    }

    public function test_corrupt_file_marks_upload_failed_without_throwing(): void
    {
        Storage::fake('local');

        $supplier = Supplier::factory()->create();
        $path = 'uploads/corrupt.xlsx';
        Storage::disk('local')->put($path, "\x00\x01\x02\x03".str_repeat("\xFF", 512));

        $upload = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $path,
            'original_name' => 'corrupt.xlsx',
            'column_map' => ['name' => 0, 'price' => 1],
            'status' => 'pending',
        ]);

        (new ProcessUploadJob($upload))->handle(
            app(NormalizerService::class),
            app(SupplierOfferProductResolver::class),
            app(RankingService::class),
            app(XlsxSanitizer::class),
        );

        $upload->refresh();

        $this->assertSame('failed', $upload->status);
        $this->assertStringContainsString('تعذر قراءة الملف', (string) $upload->error_msg);
    }

    public function test_missing_headers_marks_auto_detect_upload_failed(): void
    {
        Storage::fake('local');

        $supplier = Supplier::factory()->create();
        $path = 'uploads/no-headers.xlsx';
        Storage::disk('local')->put($path, $this->xlsxContents([
            ['غير معروف', 'قيمة أخرى'],
            ['صنف', 15],
        ]));

        $upload = Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $path,
            'original_name' => 'no-headers.xlsx',
            'column_map' => [],
            'status' => 'pending',
        ]);

        (new ProcessUploadJob($upload))->handle(
            app(NormalizerService::class),
            app(SupplierOfferProductResolver::class),
            app(RankingService::class),
            app(XlsxSanitizer::class),
        );

        $upload->refresh();

        $this->assertSame('failed', $upload->status);
        $this->assertStringContainsString('تعذر اكتشاف أعمدة', (string) $upload->error_msg);
    }

    private function xlsxContents(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $sheet->setCellValue([$columnIndex + 1, $rowIndex + 1], $value);
            }
        }

        $temp = tempnam(sys_get_temp_dir(), 'dwaa-xlsx-');
        (new Xlsx($spreadsheet))->save($temp);
        $contents = file_get_contents($temp);
        @unlink($temp);
        $spreadsheet->disconnectWorksheets();

        return $contents;
    }
}
