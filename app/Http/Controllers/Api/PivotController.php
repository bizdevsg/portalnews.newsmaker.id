<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class PivotController extends Controller
{
    public const CATEGORIES = [
        'LGD Daily',
        'BCO Daily',
        'HSI Daily',
        'SNI Daily',
        'AUD/USD',
        'EUR/USD',
        'GBP/USD',
        'USD/CHF',
        'USD/JPY',
    ];

    private const MAX_LIMIT = 1000;

    /**
     * Data historis dari cache pivot.json.
     *
     * Filter opsional (query string):
     * - category       : satu atau beberapa kategori, dipisah koma (tidak peka huruf besar/kecil)
     * - date_from      : tanggal awal (YYYY-MM-DD), inklusif
     * - date_to        : tanggal akhir (YYYY-MM-DD), inklusif
     * - exclude_holiday: 1/true untuk membuang baris hari libur bank
     * - sort           : asc atau desc berdasarkan tanggal (default desc jika ada filter)
     * - limit          : jumlah baris maksimal (1-1000), diambil setelah diurutkan
     *
     * Tanpa parameter apa pun, respons sama seperti sebelumnya (seluruh data apa adanya).
     */
    public function index(Request $request): JsonResponse
    {
        $payload = $this->getCachePayload('cache/pivot.json');
        if ($payload === null) {
            return response()->json(
                ['status' => 'error', 'message' => 'Cache pivot belum tersedia.'],
                503
            );
        }

        if (!$this->hasFilters($request)) {
            return $this->jsonResponse($payload);
        }

        $validator = $this->makeFilterValidator($request);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Parameter filter tidak valid.',
                'errors' => $validator->errors(),
                'available_categories' => self::CATEGORIES,
            ], 422);
        }

        $filters = $this->buildFilters($validator->validated());
        $rows = $this->applyFilters(is_array($payload['data'] ?? null) ? $payload['data'] : [], $filters);

        $payload['data'] = $rows;
        $payload['meta'] = [
            'filters' => $filters,
            'count' => count($rows),
        ];

        return $this->jsonResponse($payload);
    }

    private function hasFilters(Request $request): bool
    {
        foreach (['category', 'date_from', 'date_to', 'exclude_holiday', 'sort', 'limit'] as $key) {
            if ($request->query->has($key)) {
                return true;
            }
        }

        return false;
    }

    private function makeFilterValidator(Request $request): ValidatorContract
    {
        return Validator::make($request->query(), [
            'category' => ['nullable', 'bail', 'string', 'max:300', function (string $attribute, mixed $value, \Closure $fail): void {
                $unknown = array_filter(
                    $this->splitList($value),
                    fn (string $category) => $this->canonicalCategory($category) === null
                );

                if ($unknown !== []) {
                    $fail('Kategori tidak dikenal: '.implode(', ', $unknown).'.');
                }
            }],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'exclude_holiday' => ['nullable', 'in:0,1,true,false'],
            'sort' => ['nullable', 'in:asc,desc,ASC,DESC'],
            'limit' => ['nullable', 'integer', 'between:1,'.self::MAX_LIMIT],
        ], [
            'string' => 'Parameter :attribute harus berupa teks. Pisahkan beberapa nilai dengan koma.',
            'max' => 'Parameter :attribute maksimal :max karakter.',
            'date_format' => 'Parameter :attribute harus berformat YYYY-MM-DD.',
            'after_or_equal' => 'Parameter date_to tidak boleh sebelum date_from.',
            'exclude_holiday.in' => 'Parameter exclude_holiday hanya boleh 1, 0, true, atau false.',
            'sort.in' => 'Parameter sort hanya boleh asc atau desc.',
            'integer' => 'Parameter :attribute harus berupa angka bulat.',
            'between' => 'Parameter :attribute harus antara :min dan :max.',
        ]);
    }

    private function buildFilters(array $input): array
    {
        $categories = array_values(array_unique(array_map(
            fn (string $category) => $this->canonicalCategory($category),
            $this->splitList($input['category'] ?? '')
        )));

        return [
            'category' => $categories ?: null,
            'date_from' => $input['date_from'] ?? null,
            'date_to' => $input['date_to'] ?? null,
            'exclude_holiday' => in_array((string) ($input['exclude_holiday'] ?? ''), ['1', 'true'], true),
            'sort' => strtolower((string) ($input['sort'] ?? 'desc')),
            'limit' => isset($input['limit']) ? (int) $input['limit'] : null,
        ];
    }

    private function applyFilters(array $rows, array $filters): array
    {
        $rows = array_filter($rows, function (mixed $row) use ($filters): bool {
            if (!is_array($row)) {
                return false;
            }

            $date = substr((string) ($row['tanggal'] ?? ''), 0, 10);

            if ($filters['category'] !== null && !in_array($row['category'] ?? null, $filters['category'], true)) {
                return false;
            }

            if ($filters['date_from'] !== null && $date < $filters['date_from']) {
                return false;
            }

            if ($filters['date_to'] !== null && $date > $filters['date_to']) {
                return false;
            }

            if ($filters['exclude_holiday'] && !empty($row['isBankHoliday'])) {
                return false;
            }

            return true;
        });

        $direction = $filters['sort'] === 'asc' ? 1 : -1;
        usort($rows, function (array $a, array $b) use ($direction): int {
            $byDate = strcmp((string) ($a['tanggal'] ?? ''), (string) ($b['tanggal'] ?? ''));
            if ($byDate !== 0) {
                return $byDate * $direction;
            }

            return strcmp((string) ($a['category'] ?? ''), (string) ($b['category'] ?? ''));
        });

        if ($filters['limit'] !== null) {
            $rows = array_slice($rows, 0, $filters['limit']);
        }

        return array_values($rows);
    }

    private function splitList(?string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn ($item) => $item !== ''));
    }

    private function canonicalCategory(string $value): ?string
    {
        $needle = strtolower(preg_replace('/\s+/', ' ', trim($value)));

        foreach (self::CATEGORIES as $category) {
            if (strtolower($category) === $needle) {
                return $category;
            }
        }

        return null;
    }

    private function jsonResponse(array $payload): JsonResponse
    {
        return response()->json(
            $payload,
            200,
            [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    private function getCachePayload(string $path): ?array
    {
        if (!Storage::disk('local')->exists($path)) {
            return null;
        }

        $json = Storage::disk('local')->get($path);
        if ($json === null || $json === '') {
            return null;
        }

        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return null;
        }

        return $payload;
    }
}
