<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\Product;
use App\Models\SearchLog;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SearchService
{
    public function __construct(private NormalizerService $normalizer) {}

    /**
     * @param  array{
     *     log?: bool,
     *     source?: string,
     *     bulk_session_id?: ?string,
     *     meta?: ?array<string, mixed>
     * }  $logOptions
     * @param  array{
     *     min_price?: ?float,
     *     max_price?: ?float,
     *     date_filter?: ?int
     * }  $filters
     */
    public function search(User $user, string $query, int $limit = 20, array $logOptions = [], array $filters = []): array
    {
        $products = $this->fetchProducts($query, $limit, $filters);

        $results = $products->map(fn (Product $product) => $this->formatProduct($product, $filters))
            ->filter(fn ($product) => ! empty($product['offers']))
            ->sortByDesc(fn ($product) => $product['summary']['highest_discount'] ?? 0)
            ->values();

        $log = array_merge([
            'log' => true,
            'source' => SearchLog::SOURCE_TEXT,
            'bulk_session_id' => null,
            'meta' => null,
        ], $logOptions);

        if ($log['log']) {
            SearchLog::query()->create([
                'user_id' => $user->id,
                'source' => $log['source'],
                'bulk_session_id' => $log['bulk_session_id'],
                'query' => $query,
                'product_id' => $results->first()['id'] ?? null,
                'results_count' => $results->count(),
                'had_offers' => $results->isNotEmpty(),
                'meta' => $log['meta'],
            ]);
        }

        return [
            'query' => $query,
            'count' => $results->count(),
            'results' => $results->all(),
        ];
    }

    /**
     * Multi-stage pharmaceutical search: 1) Primary word 2) Secondary words 3) Dosage
     * Better for medications like "اتور 10مجم" vs "اتور 20مجم"
     */
    public function pharmacySearch(string $query, int $limit = 20): Collection
    {
        $trim = trim($query);
        if ($trim === '') {
            return collect();
        }

        // Extract query components
        $components = $this->extractPharmacyComponents($trim);

        if (empty($components['words'])) {
            return $this->fetchProducts($query, $limit);
        }

        // Stage 1: Find candidates using primary word (first word)
        $primary_word = $components['words'][0];
        $stage1 = $this->getProductsByPrimaryWord($primary_word, $limit * 3);

        if ($stage1->isEmpty()) {
            return $this->fetchProducts($query, $limit);
        }

        // Stage 2: Re-rank by secondary words and dosage matching
        $scored = $stage1->map(function (Product $product) use ($components, $query) {
            $score = $this->calculatePharmacyMatchScore($product, $components, $query);

            return ['product' => $product, 'score' => $score];
        })
            ->filter(fn ($entry) => $entry['score'] >= 65)
            ->sortByDesc('score')
            ->take($limit)
            ->pluck('product');

        return $scored;
    }

    /**
     * Extract words, dosages, and other components from pharmaceutical query
     */
    private function extractPharmacyComponents(string $text): array
    {
        $normalized = $this->normalizer->normalize($text);
        $words = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Extract dosage patterns: "10مجم", "20جرام", etc.
        $dosages = [];
        preg_match_all('/(\d+(?:\.\d+)?)\s*(مجم|ملج|جرام|جم|ج|ml|iu)/ui', $text, $matches);
        if (! empty($matches[0])) {
            $dosages = array_map(fn ($m) => mb_strtolower($m, 'UTF-8'), $matches[0]);
        }

        return [
            'words' => $words,
            'dosages' => $dosages,
            'raw_text' => $text,
        ];
    }

    /**
     * Get products matching primary word with offers loaded
     */
    private function getProductsByPrimaryWord(string $word, int $limit): Collection
    {
        if (mb_strlen($word) < 2) {
            return collect();
        }

        $with = [
            'supplier:id,name,area,phone1,phone2,is_active',
            'offers' => function ($q) {
                $q->active()
                    ->orderBy('price')
                    ->with(['supplier:id,name,area,phone1,phone2,is_active', 'upload:id,finished_at']);
            },
        ];

        return Product::query()
            ->where(function ($q) use ($word) {
                $q->where('normalized_name', 'LIKE', $word.'%')
                    ->orWhere('name_ar', 'LIKE', $word.'%')
                    ->orWhere('name_en', 'LIKE', $word.'%');
            })
            ->whereHas('offers', fn ($q) => $q->active())
            ->with($with)
            ->select(['id', 'supplier_id', 'name_ar', 'name_en', 'code', 'normalized_name'])
            ->limit($limit)
            ->get();
    }

    /**
     * Calculate match score based on word matching and dosage matching
     */
    private function calculatePharmacyMatchScore(Product $product, array $components, string $queryText): float
    {
        $product_text = mb_strtolower($product->name_ar.' '.$product->name_en, 'UTF-8');
        $product_normalized = mb_strtolower((string) ($product->normalized_name ?? ''), 'UTF-8');

        $queryWords = $components['words'];
        if ($queryWords === []) {
            return 0.0;
        }

        $totalWeight = array_sum(array_map([$this, 'queryTokenWeight'], $queryWords));
        $matchedWeight = 0.0;
        foreach ($queryWords as $word) {
            if (str_contains($product_normalized, $word) || str_contains($product_text, $word)) {
                $matchedWeight += $this->queryTokenWeight($word);
            }
        }

        $wordMatchScore = $totalWeight > 0 ? ($matchedWeight / $totalWeight) * 100 : 0;
        $score = $wordMatchScore;

        if ($this->queryExactPhraseMatches($product_normalized, $queryWords)) {
            $score += 40;
        }

        if ($this->queryStartsWithSequence($product_normalized, $queryWords)) {
            $score += 20;
        }

        $score += $this->matchDosageToProduct($product_text, $components['dosages']) * 0.4;

        return $score;
    }

    private function queryTokenWeight(string $token): float
    {
        if (preg_match('/^[\d\.\/\-]+$/u', $token)) {
            return 0.05;
        }

        if (preg_match('/\d/u', $token) && ! preg_match('/\p{L}/u', $token)) {
            return 0.10;
        }

        return 1.0;
    }

    private function queryExactPhraseMatches(string $normalizedProduct, array $queryWords): bool
    {
        if ($queryWords === []) {
            return false;
        }

        return str_contains($normalizedProduct, implode(' ', $queryWords));
    }

    private function queryStartsWithSequence(string $normalizedProduct, array $queryWords): bool
    {
        if (count($queryWords) < 2) {
            return false;
        }

        return str_contains($normalizedProduct, $queryWords[0].' '.$queryWords[1]);
    }

    /**
     * Match dosages in product name with query dosages
     */
    private function matchDosageToProduct(string $productText, array $queryDosages): float
    {
        if (empty($queryDosages)) {
            return 0; // No explicit dosage in query
        }

        // Extract product dosages
        preg_match_all('/(\d+(?:\.\d+)?)\s*(مجم|ملج|جرام|جم|ج|ml|iu)/ui', $productText, $matches);
        $product_dosages = array_map(fn ($m) => mb_strtolower($m, 'UTF-8'), $matches[0] ?? []);

        if (empty($product_dosages)) {
            return 0; // Product has no dosage or query dosage is not explicit
        }

        // Check if any product dosage matches query dosage
        foreach ($queryDosages as $q_dosage) {
            foreach ($product_dosages as $p_dosage) {
                if (strcasecmp(trim($q_dosage), trim($p_dosage)) === 0) {
                    return 100; // Perfect match!
                }
                // Partial match (same number, different unit)
                if (preg_match('/^(\d+)/', $q_dosage, $m1) && preg_match('/^(\d+)/', $p_dosage, $m2)) {
                    if ($m1[1] === $m2[1]) {
                        return 80;
                    }
                }
            }
        }

        return 30; // Different dosages
    }

    /**
     * @param  array{
     *     price?: ?float,
     *     date_filter?: ?int
     * }  $filters
     * @return Collection<int, Product>
     */
    public function fetchProducts(string $query, int $limit = 20, array $filters = []): Collection
    {
        $trim = trim($query);
        if ($trim === '') {
            return collect();
        }

        $normalizedTrim = $this->normalizer->normalize($trim);

        if ($normalizedTrim === '') {
            return collect();
        }

        $queryFold = $this->normalizer->phoneticConsonantKey($trim);

        // عند تفعيل فلاتر السعر/التاريخ نقيّد المنتجات المرشحة لتشمل فقط
        // المنتجات التي لديها عرض نشط مطابق للفلتر — حتى تظهر النتائج
        // من أول 3 أحرف مثل البحث العادي بدل الحاجة لاسم المنتج كاملاً.
        $with = [
            'supplier:id,name,area,phone1,phone2,is_active',
            'offers' => function ($q) {
                $q->active()
                    ->orderBy('price')
                    ->with(['supplier:id,name,area,phone1,phone2,is_active', 'upload:id,finished_at']);
            },
        ];

        $offerFilterScope = function ($q) use ($filters) {
            $q->whereHas('offers', fn ($o) => $this->applyOfferFilters($o, $filters));
        };

        // 1) Prefix: only the indexed normalized_name column is used.
        $prefix = Product::query()
            ->where('normalized_name', 'LIKE', $normalizedTrim.'%')
            ->tap($offerFilterScope)
            ->with($with)
            ->select(['id', 'supplier_id', 'name_ar', 'name_en', 'code', 'normalized_name'])
            ->orderBy('id')
            ->limit($limit)
            ->get();

        // 2) Full-text multi-word match; SQLite tests use the legacy fallback.
        $primary = $prefix;
        $needed = $limit - $primary->count();
        if ($needed > 0) {
            $seen = $primary->modelKeys();
            $boolean = $this->fullTextBoolean($normalizedTrim);

            $extraQuery = Product::query();

            if ($this->supportsFullText() && $boolean !== '') {
                $extraQuery->whereFullText(
                    ['normalized_name', 'name_ar', 'name_en'],
                    $boolean,
                    ['mode' => 'boolean']
                );
            } elseif (! $this->supportsFullText()) {
                $this->normalizer->applyFlexibleProductSearch($extraQuery, $trim);
            }

            if ($this->supportsFullText() && $boolean === '') {
                $extra = collect();
            } else {
                $extra = $extraQuery
                    ->tap($offerFilterScope)
                    ->when($seen !== [], fn ($q) => $q->whereNotIn('id', $seen))
                    ->with($with)
                    ->select(['id', 'supplier_id', 'name_ar', 'name_en', 'code', 'normalized_name'])
                    ->orderBy('id')
                    ->limit($needed)
                    ->get();
            }

            $primary = $primary->concat($extra)->values();
        }

        if (strlen($queryFold) < 3) {
            return $primary;
        }

        $fuzzyReserve = min(20, max(1, intdiv($limit, 10)));
        $fuzzyNeeded = max($fuzzyReserve, $limit - $primary->count());
        $seen = array_flip($primary->modelKeys());

        // Stage 3: Hybrid phonetic search (DB-level speed + PHP-level accuracy)
        // Step 1: Fetch candidates from DB using indexed phonetic_key (fast)
        $queryFirstWord = $this->firstWordToken($trim);

        $candidates = Product::query()
            ->where('phonetic_key', 'LIKE', $queryFold.'%')
            ->tap($offerFilterScope)
            ->whereNotIn('id', array_keys($seen))
            ->select(['id', 'supplier_id', 'name_ar', 'name_en', 'code', 'normalized_name'])
            ->limit($fuzzyNeeded * 5)  // Fetch 5x to ensure enough results after PHP filtering
            ->get();

        // Step 2: Filter candidates with precise PHP matching and rank by prefix match
        $matchedCandidates = [];
        foreach ($candidates as $row) {
            $matchedByPhonetic = $this->normalizer->productTextMatchesPhoneticFold(
                (string) ($row->normalized_name ?? ''),
                $row->name_ar,
                $row->name_en,
                $queryFold
            );
            $matchedByFirstWord = $this->matchesQueryByFirstWordSimilarity(
                $queryFirstWord,
                (string) ($row->normalized_name ?? ''),
                $row->name_ar,
                $row->name_en
            );

            if ($matchedByPhonetic || $matchedByFirstWord) {
                // Calculate prefix match score (prioritize words starting with query)
                $prefixScore = $this->calculatePrefixMatchScore($trim, $row);
                $matchedCandidates[] = [
                    'id' => $row->id,
                    'score' => $prefixScore,
                ];
            }
        }

        // Sort by prefix match score (descending) to prioritize products starting with query
        usort($matchedCandidates, fn ($a, $b) => $b['score'] <=> $a['score']);

        $extraIds = array_slice(array_column($matchedCandidates, 'id'), 0, $fuzzyNeeded);

        if (empty($extraIds)) {
            return $primary;
        }

        // Step 3: Load full product data with offers
        $extra = Product::query()
            ->whereIn('id', $extraIds)
            ->with($with)
            ->select(['id', 'supplier_id', 'name_ar', 'name_en', 'code', 'normalized_name'])
            ->get();

        if ($extra->isEmpty()) {
            return $primary;
        }

        $roomForPrimary = max(0, $limit - $extra->count());
        $base = $primary->take($roomForPrimary)->values();

        return $base->concat($extra)->unique('id')->take($limit)->values();
    }

    private function supportsFullText(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function fullTextBoolean(string $normalized): string
    {
        return collect(preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY))
            ->filter(fn (string $word) => mb_strlen($word) >= 3)
            ->map(fn (string $word) => '+'.$word.'*')
            ->implode(' ');
    }

    /**
     * شروط الفلترة على مستوى العروض (نفس منطق formatProduct) لاستخدامها
     * في whereHas أثناء جلب المنتجات المرشحة.
     *
     * @param  array{
     *     price?: ?float,
     *     date_filter?: ?int
     * }  $filters
     */
    private function applyOfferFilters($query, array $filters): void
    {
        $query->active();

        if (isset($filters['price'])) {
            $query->where('price', (float) $filters['price']);
        }

        if (! empty($filters['date_filter'])) {
            $cutoffDate = now()->subHours((int) $filters['date_filter']);
            $query->whereHas('upload', fn ($u) => $u->where('finished_at', '>=', $cutoffDate));
        }
    }

    public function formatProduct(Product $product, array $filters = []): array
    {
        /** @var Collection<int, Offer> $offers */
        $offers = $product->offers->filter(function (Offer $offer) {
            return $offer->is_active
                && ($offer->expires_at === null || $offer->expires_at->isFuture())
                && (bool) $offer->supplier?->is_active;
        });

        // Apply single price filter
        if (isset($filters['price'])) {
            $targetPrice = (float) $filters['price'];
            $offers = $offers->filter(function ($offer) use ($targetPrice) {
                return (float) $offer->price === $targetPrice;
            });
        }

        // Apply date filter
        if (isset($filters['date_filter']) && $filters['date_filter']) {
            $hours = (int) $filters['date_filter'];
            $cutoffDate = now()->subHours($hours);
            $offers = $offers->filter(function ($offer) use ($cutoffDate) {
                return $offer->upload && $offer->upload->finished_at && $offer->upload->finished_at >= $cutoffDate;
            });
        }

        $lowestPrice = $offers->min('price');
        $highestDiscount = $offers->max('discount');

        return [
            'id' => $product->id,
            'name_ar' => $product->name_ar,
            'name_en' => $product->name_en,
            'code' => $product->code,
            'source_supplier' => $product->supplier_id ? [
                'id' => $product->supplier_id,
                'name' => $product->supplier?->name,
                'area' => $product->supplier?->area,
            ] : null,
            'summary' => [
                'suppliers_count' => $offers->count(),
                'lowest_price' => $lowestPrice,
                'highest_discount' => $highestDiscount,
            ],
            'offers' => $offers->sortByDesc('discount')->map(function ($offer) use ($lowestPrice, $highestDiscount) {
                return [
                    'supplier' => $offer->supplier?->name,
                    'area' => $offer->supplier?->area,
                    'supplier_phone' => $offer->supplier?->phone1 ?: $offer->supplier?->phone2,
                    'price' => (float) $offer->price,
                    'discount' => (float) $offer->discount,
                    'bonus' => $offer->bonus,
                    'expires_at' => $offer->expires_at?->toDateString(),
                    'upload_date' => $offer->upload?->finished_at?->format('Y-m-d'),
                    'is_lowest_price' => (float) $offer->price === (float) $lowestPrice,
                    'is_best_discount' => (float) $offer->discount === (float) $highestDiscount,
                ];
            })->values()->all(),
        ];
    }

    private function matchesQueryByFirstWordSimilarity(string $query, ?string ...$haystacks): bool
    {
        $queryWord = $this->firstWordToken($query);
        if (mb_strlen($queryWord) < 3) {
            return false;
        }

        foreach ($haystacks as $haystack) {
            $candidateWord = $this->firstWordToken((string) ($haystack ?? ''));
            if (mb_strlen($candidateWord) < 3) {
                continue;
            }

            if ($this->isOneEditOrLess($queryWord, $candidateWord)) {
                return true;
            }
        }

        return false;
    }

    private function firstWordToken(string $value): string
    {
        $normalized = $this->normalizer->normalize($value);
        if ($normalized === '') {
            return '';
        }

        return explode(' ', $normalized)[0] ?? '';
    }

    private function isOneEditOrLess(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $lenA = mb_strlen($a);
        $lenB = mb_strlen($b);
        if (abs($lenA - $lenB) > 1) {
            return false;
        }

        $charsA = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $charsB = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $i = 0;
        $j = 0;
        $edits = 0;

        while ($i < count($charsA) && $j < count($charsB)) {
            if ($charsA[$i] === $charsB[$j]) {
                $i++;
                $j++;

                continue;
            }

            $edits++;
            if ($edits > 1) {
                return false;
            }

            if ($lenA > $lenB) {
                $i++;
            } elseif ($lenB > $lenA) {
                $j++;
            } else {
                $i++;
                $j++;
            }
        }

        if ($i < count($charsA) || $j < count($charsB)) {
            $edits++;
        }

        return $edits <= 1;
    }

    /**
     * Calculate prefix match score to prioritize products starting with query word
     * Scoring:
     * - 100: Product name starts with exact query word
     * - 80: Product's first word starts with query word (partial)
     * - 50: Query word appears at start of a middle word
     * - 20: Query word appears anywhere in the name
     */
    private function calculatePrefixMatchScore(string $query, Product $product): int
    {
        $normalizedQuery = $this->normalizer->normalize(mb_strtolower($query, 'UTF-8'));
        $normalizedName = mb_strtolower((string) ($product->normalized_name ?? ''), 'UTF-8');
        $arabicName = mb_strtolower($product->name_ar ?? '', 'UTF-8');

        // Check if normalized_name starts with query
        if (str_starts_with($normalizedName, $normalizedQuery)) {
            return 100;
        }

        // Check if any word in normalized_name starts with query
        $normalizedWords = preg_split('/\s+/u', $normalizedName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($normalizedWords as $word) {
            if (str_starts_with($word, $normalizedQuery)) {
                return 80;
            }
        }

        // Check if name_ar starts with query or has word starting with query
        $arabicWords = preg_split('/\s+/u', $arabicName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($arabicWords as $word) {
            if (str_starts_with($word, $query)) {
                return 80;
            }
        }

        // Check if query appears at word boundaries
        if (preg_match('/\s'.preg_quote($normalizedQuery, '/').'/u', ' '.$normalizedName)) {
            return 50;
        }

        // Check if query appears anywhere
        if (str_contains($normalizedName, $normalizedQuery) || str_contains($arabicName, $query)) {
            return 20;
        }

        return 1; // Fallback score for phonetic matches
    }
}
