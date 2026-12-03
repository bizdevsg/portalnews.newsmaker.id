<?php

namespace Tests\Feature;

use App\Http\Middleware\BearerNewsmakerToken;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HistoricalDataApiTest extends TestCase
{
    private const URL = '/api/v1/newsmaker/historical-data';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::disk('local')->put('cache/pivot.json', json_encode([
            'Code' => 200,
            'status' => 'success',
            'data' => [
                $this->row(1, '2026-04-13', 'LGD Daily', '4739.48'),
                $this->row(2, '2026-04-14', 'LGD Daily', null, true),
                $this->row(3, '2026-04-15', 'LGD Daily', '4750.00'),
                $this->row(4, '2026-04-13', 'EUR/USD', '1.0850'),
                $this->row(5, '2026-04-15', 'EUR/USD', '1.0900'),
                $this->row(6, '2026-04-15', 'BCO Daily', '82.10'),
            ],
        ]));

        $this->withoutMiddleware(BearerNewsmakerToken::class);
    }

    private function row(int $id, string $date, string $category, ?string $close, bool $holiday = false): array
    {
        return [
            'id' => $id,
            'tanggal' => $date,
            'open' => $close,
            'high' => $close,
            'low' => $close,
            'close' => $close,
            'isBankHoliday' => $holiday,
            'category' => $category,
        ];
    }

    private function idsFor(string $query): array
    {
        return $this->getJson(self::URL.$query)->assertOk()->json('data.*.id') ?? [];
    }

    public function test_without_parameters_returns_everything_unchanged(): void
    {
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('Code', 200)
            ->assertJsonMissingPath('meta')
            ->assertJsonPath('data.*.id', [1, 2, 3, 4, 5, 6]);
    }

    public function test_filters_by_single_category_newest_first(): void
    {
        $this->assertSame([3, 2, 1], $this->idsFor('?category=LGD%20Daily'));
    }

    public function test_category_is_case_insensitive_and_accepts_multiple(): void
    {
        $this->assertSame([5, 3, 2, 4, 1], $this->idsFor('?category=lgd%20daily,eur/usd'));
    }

    public function test_filters_by_date_range_inclusive(): void
    {
        $this->assertSame([2, 3], $this->idsFor('?category=LGD%20Daily&date_from=2026-04-14&date_to=2026-04-15&sort=asc'));
    }

    public function test_excludes_holidays_and_limits(): void
    {
        $this->assertSame([3, 1], $this->idsFor('?category=LGD%20Daily&exclude_holiday=1'));
        $this->assertSame([3], $this->idsFor('?category=LGD%20Daily&limit=1'));
    }

    public function test_meta_describes_applied_filters(): void
    {
        $this->getJson(self::URL.'?category=eur/usd&limit=5')
            ->assertOk()
            ->assertJsonPath('meta.filters.category', ['EUR/USD'])
            ->assertJsonPath('meta.filters.sort', 'desc')
            ->assertJsonPath('meta.filters.limit', 5)
            ->assertJsonPath('meta.count', 2);
    }

    public function test_invalid_parameters_return_422(): void
    {
        $this->getJson(self::URL.'?category=XAU')
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonValidationErrors(['category'])
            ->assertJsonPath('available_categories.0', 'LGD Daily');

        $this->getJson(self::URL.'?date_from=13-04-2026')->assertStatus(422)->assertJsonValidationErrors(['date_from']);
        $this->getJson(self::URL.'?date_from=2026-04-15&date_to=2026-04-13')->assertStatus(422)->assertJsonValidationErrors(['date_to']);
        $this->getJson(self::URL.'?sort=up')->assertStatus(422)->assertJsonValidationErrors(['sort']);
        $this->getJson(self::URL.'?limit=0')->assertStatus(422)->assertJsonValidationErrors(['limit']);
    }

    public function test_missing_cache_returns_503(): void
    {
        Storage::disk('local')->delete('cache/pivot.json');

        $this->getJson(self::URL.'?category=LGD%20Daily')->assertStatus(503);
    }
}
