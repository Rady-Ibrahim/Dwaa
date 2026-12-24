<?php

namespace App\Jobs;

use App\Imports\SupplierOfferImport;
use App\Models\Offer;
use App\Models\Upload;
use App\Services\NormalizerService;
use App\Services\RankingService;
use App\Services\SupplierOfferProductResolver;
use App\Services\UploadHeaderInspector;
use App\Services\XlsxSanitizer;
use App\Support\CompareCache;
use App\Support\RequestContext;
use App\Support\SafeCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Exceptions\NoTypeDetectedException;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Row as ExcelRow;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use RuntimeException;
use Throwable;

class ProcessUploadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    private const OFFER_UPSERT_CHUNK = 500;

    private const STALE_OFFER_CHUNK = 500;

    public function __construct(public Upload $upload) {}

    public function handle(NormalizerService $normalizer, SupplierOfferProductResolver $resolver, RankingService $rankingService, XlsxSanitizer $sanitizer): void
    {
        $columnMap = is_array($this->upload->column_map) ? $this->upload->column_map : [];
        $manualMap = $this->hasManualColumnMap($columnMap) ? $columnMap : null;
        $totalRows = 0;
        $matched = 0;
        $path = null;
        $succeeded = false;
        $lockKey = 'uploads:process:supplier:'.$this->upload->supplier_id;
        $lock = SafeCache::lock($lockKey, 600);

        if ($lock === null || ! $lock->get()) {
            $this->failed(new RuntimeException('يوجد ملف قيد المعالجة لنفس المورد. أعد المحاولة بعد انتهاء المعالجة الحالية.'));

            return;
        }

        try {
            try {
                $this->upload->update([
                    'status' => 'processing',
                    'started_at' => now(),
                ]);

                $sourcePath = Storage::disk('local')->path($this->upload->file_path);
                // بعض الملفات تُنتج بتواريخ عربية في بياناتها الداخلية وتعطّل قراءة Excel.
                $path = $sanitizer->prepareForReading($sourcePath);

                DB::transaction(function () use ($path, $manualMap, $normalizer, $resolver, &$totalRows, &$matched) {
                    $this->processFile($path, $manualMap, $normalizer, $resolver, $totalRows, $matched);

                    $this->upload->update([
                        'status' => 'done',
                        'total_rows' => $totalRows,
                        'matched_count' => $matched,
                        'unmatched_count' => 0,
                        'finished_at' => now(),
                    ]);
                }, 3);

                $succeeded = true;
            } catch (Throwable $e) {
                // Mark the upload failed instead of throwing through sync execution or retrying invalid files.
                $this->failed($e);
            } finally {
                if ($path !== null) {
                    $sanitizer->cleanup($path);
                }
            }

            if (! $succeeded) {
                return;
            }

            try {
                $this->cleanupReplacedUploadFiles();
            } catch (Throwable $e) {
                Log::warning('upload_old_file_cleanup_failed', [
                    'request_id' => RequestContext::id(),
                    'upload_id' => $this->upload->id,
                    'supplier_id' => $this->upload->supplier_id,
                    'message' => $e->getMessage(),
                ]);
            }

            CompareCache::invalidateAfterBulkCleanup([$this->upload->id]);
        } finally {
            SafeCache::release($lock, $lockKey);
        }

        try {
            $rankingService->recalculateForSupplier($this->upload->supplier_id);
        } catch (Throwable $e) {
            Log::warning('upload_ranking_recalculation_failed', [
                'request_id' => RequestContext::id(),
                'upload_id' => $this->upload->id,
                'supplier_id' => $this->upload->supplier_id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function processFile(string $path, ?array $manualMap, NormalizerService $normalizer, SupplierOfferProductResolver $resolver, int &$totalRows, int &$matched): void
    {
        // اكتشاف الأعمدة قبل أي حذف، حتى لا تفقد عروض المورد القديمة عند فشل الملف.
        $detection = $manualMap !== null
            ? ['map' => $manualMap, 'header_row' => null]
            : app(UploadHeaderInspector::class)->detectColumnMapFromFile($path);

        if ($detection === null) {
            throw new RuntimeException('تعذر اكتشاف أعمدة الاسم والسعر من هيدر الملف.');
        }

        $detectedColumnMap = $detection['map'];
        $headerRowIndex = $detection['header_row'];

        $uploadId = $this->upload->id;
        $supplierId = $this->upload->supplier_id;
        $offerBuffer = [];
        $expiresAt = now()->addDays(7);

        Excel::import(new SupplierOfferImport(function ($row) use (
            $resolver,
            $normalizer,
            $uploadId,
            $supplierId,
            $detectedColumnMap,
            $headerRowIndex,
            $expiresAt,
            &$totalRows,
            &$matched,
            &$offerBuffer
        ) {
            if ($headerRowIndex !== null && $row->getDelegate()->getRowIndex() === $headerRowIndex) {
                return;
            }

            $nameIdx = (int) ($detectedColumnMap['name'] ?? 0);
            $priceIdx = (int) ($detectedColumnMap['price'] ?? 1);
            $rawName = trim((string) $this->cellValueAtColumn($row, $nameIdx));
            $price = (float) $this->cellValueAtColumn($row, $priceIdx);
            $discount = isset($detectedColumnMap['discount'])
                ? (float) $this->cellValueAtColumn($row, (int) $detectedColumnMap['discount'])
                : 0.0;
            $bonus = isset($detectedColumnMap['bonus'])
                ? trim((string) $this->cellValueAtColumn($row, (int) $detectedColumnMap['bonus']))
                : '';

            if ($rawName === '' || $price <= 0) {
                return;
            }

            $totalRows++;

            $normalized = $normalizer->normalize($rawName);
            $product = $resolver->resolve($normalized, $rawName, $supplierId);

            $now = now();

            $offerBuffer[] = [
                'supplier_id' => $supplierId,
                'product_id' => $product->id,
                'upload_id' => $uploadId,
                'price' => $price,
                'discount' => $discount,
                'bonus' => $bonus !== '' ? $bonus : null,
                'expires_at' => $expiresAt,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $matched++;

            if (count($offerBuffer) >= self::OFFER_UPSERT_CHUNK) {
                $this->flushOffers($offerBuffer);
            }
        }), $path);

        $this->flushOffers($offerBuffer);
        $this->deactivateStaleOffers($supplierId, $uploadId);
    }

    private function flushOffers(array &$buffer): void
    {
        if ($buffer === []) {
            return;
        }

        Offer::query()->upsert(
            $buffer,
            ['supplier_id', 'product_id'],
            ['upload_id', 'price', 'discount', 'bonus', 'expires_at', 'is_active', 'updated_at']
        );

        $buffer = [];
    }

    private function deactivateStaleOffers(int $supplierId, int $uploadId): void
    {
        Offer::query()
            ->where('supplier_id', $supplierId)
            ->where('is_active', true)
            ->where(function ($query) use ($uploadId) {
                $query->whereNull('upload_id')
                    ->orWhere('upload_id', '!=', $uploadId);
            })
            ->chunkById(self::STALE_OFFER_CHUNK, function ($offers) {
                Offer::query()
                    ->whereKey($offers->modelKeys())
                    ->update([
                        'is_active' => false,
                        'updated_at' => now(),
                    ]);
            });
    }

    private function cleanupReplacedUploadFiles(): void
    {
        $oldUploads = Upload::query()
            ->where('supplier_id', $this->upload->supplier_id)
            ->where('id', '!=', $this->upload->id)
            ->whereIn('status', ['done', 'failed'])
            ->get(['id', 'file_path']);

        foreach ($oldUploads as $old) {
            if (! $old->file_path || $old->file_path === $this->upload->file_path) {
                continue;
            }

            if (Offer::query()->where('upload_id', $old->id)->where('is_active', true)->exists()) {
                continue;
            }

            if (Storage::disk('local')->exists($old->file_path)) {
                Storage::disk('local')->delete($old->file_path);
            }
        }
    }

    /**
     * @param  array{name?:mixed,price?:mixed,discount?:mixed,bonus?:mixed}  $columnMap
     */
    private function hasManualColumnMap(array $columnMap): bool
    {
        return isset($columnMap['name'], $columnMap['price'])
            && is_numeric($columnMap['name'])
            && is_numeric($columnMap['price']);
    }

    /**
     * Read by absolute spreadsheet column (0 = A, 1 = B, …). Avoids Row::toArray() indices
     * diverging from user-selected letters under chunked Excel reads.
     */
    private function cellValueAtColumn(ExcelRow $row, int $zeroBasedColumnIndex): mixed
    {
        $spreadsheetRow = $row->getDelegate();
        $columnLetter = Coordinate::stringFromColumnIndex($zeroBasedColumnIndex + 1);
        $address = $columnLetter.$spreadsheetRow->getRowIndex();
        $cell = $spreadsheetRow->getWorksheet()->getCell($address);
        $value = $cell->getValue();

        return $value ?? '';
    }

    public function failed(?Throwable $exception): void
    {
        // رسائل الأخطاء قد تحوي بايتات UTF-8 غير صالحة (من أسماء/بيانات الملفات) ترفضها قاعدة البيانات.
        $message = $exception?->getMessage() ?? 'خطأ غير معروف أثناء معالجة الملف.';

        if ($exception instanceof QueryException) {
            report($exception);
            $message = 'حدث خطأ في قاعدة البيانات أثناء معالجة الملف. راجع سجلات النظام.';
        } elseif ($exception instanceof SpreadsheetReaderException
            || $exception instanceof NoTypeDetectedException
            || str_contains($message, 'Unable to identify a reader')) {
            $message = 'تعذر قراءة الملف: صيغة الملف غير مدعومة أو تالفة.';
        }

        $message = trim(mb_convert_encoding($message, 'UTF-8', 'UTF-8'));
        $message = mb_substr($message !== '' ? $message : 'خطأ غير معروف أثناء معالجة الملف.', 0, 1000);

        try {
            Log::warning('upload_processing_failed', [
                'request_id' => RequestContext::id(),
                'upload_id' => $this->upload->id,
                'supplier_id' => $this->upload->supplier_id,
                'error' => $message,
            ]);
        } catch (Throwable) {
        }

        CompareCache::invalidateAfterBulkCleanup([$this->upload->id]);

        try {
            $this->upload->update([
                'status' => 'failed',
                'error_msg' => $message,
                'finished_at' => now(),
            ]);
        } catch (Throwable) {
            try {
                $this->upload->forceFill([
                    'status' => 'failed',
                    'error_msg' => null,
                    'finished_at' => now(),
                ])->save();
            } catch (Throwable) {
            }
        }
    }
}
