<?php

namespace App\Services;

use App\Concerns\HasExcelHeaderAliases;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class UploadHeaderInspector
{
    use HasExcelHeaderAliases;

    private const HEADER_SCAN_ROW_LIMIT = 50;

    /**
     * @return array{map: array<string, int>, header_row: int|null}|null
     */
    public function detectColumnMapFromFile(string $path): ?array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        if (method_exists($reader, 'listWorksheetInfo')) {
            $sheets = $reader->listWorksheetInfo($path);
            $firstSheet = $sheets[0]['worksheetName'] ?? null;

            if ($firstSheet !== null && method_exists($reader, 'setLoadSheetsOnly')) {
                // Excel::import processes the first sheet only, so scan the same sheet.
                $reader->setLoadSheetsOnly([$firstSheet]);
            }
        }

        $scanLimit = self::HEADER_SCAN_ROW_LIMIT;
        $reader->setReadFilter(new class($scanLimit) implements IReadFilter
        {
            public function __construct(private int $maxRows) {}

            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= $this->maxRows;
            }
        });

        $spreadsheet = $reader->load($path);
        $worksheet = $spreadsheet->getSheet(0);

        try {
            $highestRow = min($scanLimit, (int) $worksheet->getHighestDataRow());

            for ($rowIndex = 1; $rowIndex <= $highestRow; $rowIndex++) {
                $map = $this->detectColumnMapOnRow($worksheet, $rowIndex);

                if ($map !== null) {
                    return ['map' => $map, 'header_row' => $rowIndex];
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return null;
    }

    private function detectColumnMapOnRow(Worksheet $worksheet, int $rowIndex): ?array
    {
        $maxColumn = Coordinate::columnIndexFromString($worksheet->getHighestDataColumn($rowIndex));
        $aliases = [
            'name' => self::NAME_HEADER_ALIASES,
            'price' => self::PRICE_HEADER_ALIASES,
            'discount' => self::DISCOUNT_HEADER_ALIASES,
            'bonus' => self::BONUS_HEADER_ALIASES,
        ];
        $map = [];

        for ($column = 1; $column <= $maxColumn; $column++) {
            $header = (string) $worksheet->getCellByColumnAndRow($column, $rowIndex)->getValue();
            $header = $this->normalizeHeader($header);
            if ($header === '') {
                continue;
            }

            foreach ($aliases as $key => $keyAliases) {
                if (isset($map[$key])) {
                    continue;
                }

                if ($this->headerMatchesAliases($header, $keyAliases)) {
                    $map[$key] = $column - 1;
                    break;
                }
            }
        }

        if (! isset($map['name'], $map['price'])) {
            return null;
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $aliases
     */
    private function headerMatchesAliases(string $normalizedHeader, array $aliases): bool
    {
        $isLikelyCodeColumn = $this->looksLikeCodeHeader($normalizedHeader);

        foreach ($aliases as $alias) {
            $normalizedAlias = $this->normalizeHeader($alias);
            if ($normalizedAlias === '') {
                continue;
            }

            // Prevent selecting "رقم الصنف" as the product name column.
            if ($isLikelyCodeColumn && in_array($normalizedAlias, ['الصنف', 'item', 'product'], true)) {
                continue;
            }

            if ($normalizedHeader === $normalizedAlias) {
                return true;
            }

            if (mb_strlen($normalizedAlias) >= 4 && str_contains($normalizedHeader, $normalizedAlias)) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeCodeHeader(string $normalizedHeader): bool
    {
        return str_contains($normalizedHeader, 'رقم')
            || str_contains($normalizedHeader, 'كود')
            || str_contains($normalizedHeader, 'code')
            || str_contains($normalizedHeader, 'id')
            || str_contains($normalizedHeader, 'sku');
    }

    private function normalizeHeader(string $value): string
    {
        $normalized = mb_strtolower(trim($value));
        $normalized = str_replace(['أ', 'إ', 'آ'], 'ا', $normalized);
        $normalized = str_replace(['ى', 'ي'], 'ي', $normalized);
        $normalized = str_replace(['ة', 'ه'], 'ه', $normalized);
        $normalized = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        return trim($normalized);
    }
}
