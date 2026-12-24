<?php

namespace Tests\Feature;

use App\Jobs\ProcessUploadJob;
use App\Models\Supplier;
use App\Models\Upload;
use App\Models\User;
use App\Services\UploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class UploadValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_detect_rejects_file_without_recognizable_headers_and_preserves_old_files(): void
    {
        Storage::fake('local');
        Bus::fake();

        $supplier = Supplier::factory()->create();
        $oldPath = 'uploads/old/previous.xlsx';
        Storage::disk('local')->put($oldPath, 'old');

        Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $oldPath,
            'status' => 'done',
            'column_map' => [],
            'finished_at' => now()->subDay(),
        ]);

        $file = UploadedFile::fake()->createWithContent('bad.xlsx', $this->xlsxContents([
            ['غير معروف', 'قيمة أخرى'],
            ['صنف', 15],
        ]));

        $this->expectValidationError('file', function () use ($supplier, $file) {
            app(UploadService::class)->storeUpload($supplier->id, $file, []);
        });

        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertSame(1, Upload::query()->count());
        Bus::assertNotDispatched(ProcessUploadJob::class);
    }

    public function test_auto_detect_detects_header_row_and_dispatches_job(): void
    {
        Storage::fake('local');
        Bus::fake();

        $supplier = Supplier::factory()->create();
        $oldPath = 'uploads/old/previous.xlsx';
        Storage::disk('local')->put($oldPath, 'old');

        Upload::query()->create([
            'supplier_id' => $supplier->id,
            'file_path' => $oldPath,
            'status' => 'done',
            'column_map' => [],
            'finished_at' => now()->subDay(),
        ]);

        $file = UploadedFile::fake()->createWithContent('offers.xlsx', $this->xlsxContents([
            ['اسم الصنف', 'السعر'],
            ['باراسيتامول 500', 15],
        ]));

        $upload = app(UploadService::class)->storeUpload($supplier->id, $file, []);

        $this->assertSame('pending', $upload->status);
        $this->assertSame([], $upload->column_map);
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        Bus::assertDispatched(ProcessUploadJob::class, fn (ProcessUploadJob $job) => $job->upload->id === $upload->id);
    }

    public function test_api_upload_without_column_map_uses_auto_detection(): void
    {
        Storage::fake('local');
        Bus::fake();

        $supplier = Supplier::factory()->create();
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        $file = UploadedFile::fake()->createWithContent('offers.xlsx', $this->xlsxContents([
            ['اسم الصنف', 'السعر'],
            ['باراسيتامول 500', 15],
        ]));

        $this->postJson('/api/admin/uploads', [
            'supplier_id' => $supplier->id,
            'file' => $file,
        ])->assertStatus(202);

        $this->assertDatabaseHas('uploads', [
            'supplier_id' => $supplier->id,
            'status' => 'pending',
        ]);
        Bus::assertDispatched(ProcessUploadJob::class);
    }

    public function test_manual_map_requires_name_and_price_columns(): void
    {
        Storage::fake('local');
        Bus::fake();

        $supplier = Supplier::factory()->create();
        $file = UploadedFile::fake()->create('offers.xlsx');

        $this->expectValidationError('col_name', function () use ($supplier, $file) {
            app(UploadService::class)->storeUpload($supplier->id, $file, ['name' => 'A']);
        });

        $this->assertSame(0, Upload::query()->count());
        Bus::assertNotDispatched(ProcessUploadJob::class);
    }

    public function test_unsupported_extension_is_rejected(): void
    {
        Storage::fake('local');
        Bus::fake();

        $supplier = Supplier::factory()->create();
        $file = UploadedFile::fake()->createWithContent('script.php', '<?php echo 1;');

        $this->expectValidationError('file', function () use ($supplier, $file) {
            app(UploadService::class)->storeUpload($supplier->id, $file, ['name' => 'A', 'price' => 'B']);
        });

        $this->assertSame(0, Upload::query()->count());
        Bus::assertNotDispatched(ProcessUploadJob::class);
    }

    private function expectValidationError(string $key, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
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
