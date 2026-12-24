<?php

namespace App\Http\Controllers\Api;

use App\Exports\SavedComparisonExport;
use App\Http\Controllers\Controller;
use App\Models\SavedComparison;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SavedComparisonController extends Controller
{
    private const ALLOWED_TYPES = [
        'file_compare',
        'platform_compare',
        'file_to_upload',
        'uploads_compare',
    ];

    private const MAX_PAYLOAD_DEPTH = 10;

    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));

        return SavedComparison::query()
            ->where('user_id', $request->user()->id)
            ->when($search !== '', function ($query) use ($search) {
                $query->where('title', 'like', '%'.$search.'%');
            })
            ->select(['id', 'title', 'items_count', 'created_at', 'updated_at'])
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'payload' => ['required', 'array'],
        ]);

        $payload = $data['payload'];
        $title = $data['title'] ?? null;

        $this->validatePayloadShape($payload);

        $payloadHash = $this->payloadHash($title, $payload);
        $userId = (int) $request->user()->id;

        $existing = SavedComparison::query()
            ->where('user_id', $userId)
            ->where('payload_hash', $payloadHash)
            ->first();

        if ($existing !== null) {
            return response()->json($this->storedResponse($existing), 200);
        }

        try {
            $row = SavedComparison::query()->create([
                'user_id' => $userId,
                'title' => $title,
                'payload_hash' => $payloadHash,
                'items_count' => $this->countItems($payload),
                'payload' => $payload,
            ]);

            return response()->json($this->storedResponse($row), 201);
        } catch (QueryException $e) {
            $existing = SavedComparison::query()
                ->where('user_id', $userId)
                ->where('payload_hash', $payloadHash)
                ->first();

            if ($existing !== null) {
                return response()->json($this->storedResponse($existing), 200);
            }

            throw $e;
        }
    }

    public function show(Request $request, SavedComparison $savedComparison)
    {
        if ($savedComparison->user_id !== $request->user()->id) {
            abort(403);
        }

        return response()->json($savedComparison);
    }

    public function destroy(Request $request, SavedComparison $savedComparison)
    {
        if ($savedComparison->user_id !== $request->user()->id) {
            abort(403);
        }

        $savedComparison->delete();

        return response()->json(['message' => 'تم الحذف']);
    }

    public function export(Request $request, SavedComparison $savedComparison)
    {
        if ($savedComparison->user_id !== $request->user()->id) {
            abort(403);
        }

        $tempPath = null;

        try {
            if (function_exists('set_time_limit')) {
                @set_time_limit(600);
            }

            $payload = $savedComparison->payload ?? [];
            $type = $payload['type'] ?? 'file_compare';
            $data = $type === 'platform_compare' ? ($payload['lines'] ?? []) : ($payload['pairs'] ?? []);

            $export = new SavedComparisonExport($type, $data, $savedComparison->title ?? 'Med RANKO');
            $spreadsheet = $export->build();

            $safeTitle = preg_replace('/[^\w\-]/u', '_', $savedComparison->title ?? 'export');
            $filename = "Med_RANKO_{$safeTitle}_".now()->format('Y-m-d_His').'.xlsx';
            $tempPath = storage_path('app/saved_export_'.Str::uuid().'.xlsx');
            $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
            $writer->save($tempPath);
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);

            return response()->download($tempPath, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ])->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            if (is_string($tempPath) && is_file($tempPath)) {
                @unlink($tempPath);
            }

            Log::error('Saved comparison export failed', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            throw $e;
        }
    }

    private function validatePayloadShape(array $payload): void
    {
        $type = $payload['type'] ?? 'file_compare';

        if (! is_string($type) || ! in_array($type, self::ALLOWED_TYPES, true)) {
            throw ValidationException::withMessages([
                'payload.type' => ['نوع المقارنة غير صالح.'],
            ]);
        }

        if ($this->exceedsDepth($payload, self::MAX_PAYLOAD_DEPTH)) {
            throw ValidationException::withMessages([
                'payload' => ['بيانات المقارنة معقدة جداً.'],
            ]);
        }

        $rowCount = 0;

        if (array_key_exists('lines', $payload)) {
            if (! is_array($payload['lines'])) {
                throw ValidationException::withMessages([
                    'payload.lines' => ['بيانات المقارنة غير صالحة.'],
                ]);
            }

            $rowCount += count($payload['lines']);
        }

        foreach (['pairs', 'unmatched_a', 'unmatched_b'] as $key) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            if (! is_array($payload[$key])) {
                throw ValidationException::withMessages([
                    'payload.'.$key => ['بيانات المقارنة غير صالحة.'],
                ]);
            }

            $rowCount += count($payload[$key]);
        }

        $maxRows = max(1, (int) config('catalog.saved_comparison_max_rows', 2000));

        if ($rowCount > $maxRows) {
            throw ValidationException::withMessages([
                'payload' => ['حجم بيانات المقارنة أكبر من المسموح.'],
            ]);
        }

        $maxBytes = max(1024, (int) config('catalog.saved_comparison_max_payload_bytes', 5 * 1024 * 1024));
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($encoded === false || strlen($encoded) > $maxBytes) {
            throw ValidationException::withMessages([
                'payload' => ['حجم بيانات المقارنة أكبر من المسموح.'],
            ]);
        }
    }

    private function exceedsDepth(mixed $value, int $maxDepth, int $depth = 1): bool
    {
        if (! is_array($value)) {
            return false;
        }

        if ($depth > $maxDepth) {
            return true;
        }

        foreach ($value as $item) {
            if ($this->exceedsDepth($item, $maxDepth, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function countItems(array $payload): int
    {
        if (isset($payload['lines']) && is_array($payload['lines'])) {
            return count($payload['lines']);
        }

        if (isset($payload['pairs']) && is_array($payload['pairs'])) {
            return count($payload['pairs']);
        }

        return 0;
    }

    private function payloadHash(?string $title, array $payload): string
    {
        $canonical = $this->canonicalize([
            'title' => $title,
            'payload' => $payload,
        ]);

        $encoded = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return hash('sha256', $encoded === false ? serialize($canonical) : $encoded);
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->canonicalize($item), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }

    private function storedResponse(SavedComparison $row): array
    {
        return [
            'id' => $row->id,
            'title' => $row->title,
            'items_count' => $row->items_count,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }
}
