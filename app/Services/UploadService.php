<?php

namespace App\Services;

use App\Jobs\ProcessUploadJob;
use App\Models\Upload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use RuntimeException;
use Throwable;

class UploadService
{
    public const ALLOWED_EXTENSIONS = ['xlsx', 'xls', 'csv'];

    public function __construct(
        private UploadHeaderInspector $headerInspector,
        private XlsxSanitizer $sanitizer,
    ) {}

    public function storeUpload(int $supplierId, UploadedFile $file, array $columnMap): Upload
    {
        $this->validateFile($file);

        $normalizedColumnMap = $this->normalizeColumnMap($columnMap);
        $this->validateColumnMap($columnMap, $normalizedColumnMap);

        if ($normalizedColumnMap === []) {
            $this->assertAutoDetectableHeaders($file);
        }

        $path = null;
        $upload = null;

        try {
            $path = $file->store('uploads/'.now()->format('Y/m'), 'local');

            if (! is_string($path) || $path === '') {
                throw new RuntimeException('تعذر حفظ الملف المرفوع.');
            }

            $upload = Upload::query()->create([
                'supplier_id' => $supplierId,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'column_map' => $normalizedColumnMap,
                'status' => 'pending',
            ]);

            ProcessUploadJob::dispatch($upload);

            return $upload->refresh();
        } catch (Throwable $e) {
            if ($upload !== null) {
                $upload->delete();
            }

            if (is_string($path) && $path !== '' && Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }
    }

    private function validateFile(UploadedFile $file): void
    {
        $validator = Validator::make(['file' => $file], [
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'file' => ['صيغة الملف غير مدعومة. الصيغ المسموحة: xlsx, xls, csv.'],
            ]);
        }
    }

    /**
     * @param  array{name?:mixed,price?:mixed,discount?:mixed,bonus?:mixed}  $columnMap
     * @param  array{name?:int,price?:int,discount?:int,bonus?:int}  $normalizedColumnMap
     */
    private function validateColumnMap(array $columnMap, array $normalizedColumnMap): void
    {
        if ($columnMap === []) {
            return;
        }

        if (! isset($normalizedColumnMap['name'], $normalizedColumnMap['price'])) {
            throw ValidationException::withMessages([
                'col_name' => ['يجب تحديد أعمدة الاسم والسعر قبل رفع الملف.'],
            ]);
        }

        foreach ($normalizedColumnMap as $column) {
            if (! is_int($column) || $column < 0) {
                throw ValidationException::withMessages([
                    'col_name' => ['أحد أعمدة الملف غير صالح.'],
                ]);
            }
        }
    }

    private function assertAutoDetectableHeaders(UploadedFile $file): void
    {
        $sourcePath = $file->getRealPath();

        if (! is_string($sourcePath) || $sourcePath === '' || ! is_file($sourcePath)) {
            throw ValidationException::withMessages([
                'file' => ['تعذر قراءة الملف المرفوع.'],
            ]);
        }

        $preparedPath = $sourcePath;

        try {
            $preparedPath = $this->sanitizer->prepareForReading($sourcePath);
            $detected = $this->headerInspector->detectColumnMapFromFile($preparedPath);

            if ($detected === null) {
                throw ValidationException::withMessages([
                    'file' => ['تعذر اكتشاف أعمدة الاسم والسعر من هيدر الملف.'],
                ]);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'file' => ['تعذر قراءة الملف: صيغة الملف غير مدعومة أو تالفة.'],
            ]);
        } finally {
            $this->sanitizer->cleanup($preparedPath);
        }
    }

    /**
     * Convert column letters (A, B, AA) to 0-based indices for row arrays.
     *
     * @param  array{name?:mixed,price?:mixed,discount?:mixed,bonus?:mixed}  $columnMap
     * @return array{name:int,price:int,discount?:int,bonus?:int}
     */
    public function normalizeColumnMap(array $columnMap): array
    {
        $out = [];
        foreach (['name', 'price', 'discount', 'bonus'] as $key) {
            if (! isset($columnMap[$key])) {
                continue;
            }
            try {
                $out[$key] = $this->toColumnIndex($columnMap[$key]);
            } catch (Throwable) {
                throw ValidationException::withMessages([
                    'col_name' => ['أحد أعمدة الملف غير صالح.'],
                ]);
            }
        }

        return $out;
    }

    public function toColumnIndex(string|int $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }

        $letters = strtoupper(trim((string) $value));

        if ($letters === '' || preg_match('/^[A-Z]+$/', $letters) !== 1) {
            throw ValidationException::withMessages([
                'col_name' => ['أحد أعمدة الملف غير صالح.'],
            ]);
        }

        return Coordinate::columnIndexFromString($letters) - 1;
    }
}
