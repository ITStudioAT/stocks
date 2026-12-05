<?php

namespace Tests\Feature;

use App\Models\Depot;
use App\Models\DepotTransaction;
use App\Models\StockHolding;
use App\Models\StockHoldingDailyPrice;
use App\Models\User;
use App\Services\MarketIdentityRegistry;
use App\Services\MarketPriceLegacyImporter;
use App\Services\MarketPriceStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DepotHoldingHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_uses_remaining_lots_and_only_compares_actual_previous_session_prices(): void
    {
        $this->travelTo(Carbon::parse('2026-11-14 12:00:00'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $archived = Depot::factory()->create();
        $holding = $this->holding();
        foreach ([
            ['2026-11-02', 'buy', 8],
            ['2026-11-03', 'sell', 8],
            ['2026-11-05', 'buy', 10],
            ['2026-11-06', 'buy', 5],
            ['2026-11-09', 'sell', 3],
            ['2026-11-16', 'sell', 12],
        ] as [$date, $type, $pieces]) {
            $this->book($depot, $holding, $date, $type, $pieces);
        }
        $this->book($archived, $holding, '2026-10-01', 'buy', 20);

        foreach (['2026-11-03' => 80, '2026-11-04' => 100, '2026-11-05' => 102,
            '2026-11-06' => 90, '2026-11-09' => 99, '2026-11-11' => 110,
            '2026-11-16' => 115] as $date => $close) {
            StockHoldingDailyPrice::factory()->for($holding)->create([
                'trading_date' => $date, 'close' => $close, 'adjusted_close' => 10, 'currency' => 'EUR',
            ]);
        }
        StockHoldingDailyPrice::factory()->for($holding)->create([
            'trading_date' => '2026-11-12', 'close' => 300, 'currency' => 'USD',
        ]);
        StockHoldingDailyPrice::factory()->for($holding)->create([
            'trading_date' => '2026-11-13', 'close' => 600, 'currency' => 'EUR', 'raw_payload' => ['quarantined' => true],
        ]);

        $this->actingAs($this->admin())
            ->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('started_on', '2026-11-05')
            ->assertJsonPath('currency', 'EUR')
            ->assertJsonCount(4, 'prices')
            ->assertJsonPath('prices.0.trading_date', '2026-11-11')
            ->assertJsonPath('prices.0.change_percent', null)
            ->assertJsonPath('prices.1.trading_date', '2026-11-09')
            ->assertJsonPath('prices.1.change_percent', 10)
            ->assertJsonPath('prices.3.trading_date', '2026-11-05')
            ->assertJsonPath('prices.3.close', '102.00000000')
            ->assertJsonPath('prices.3.change_percent', 2)
            ->assertJsonPath('prices.3.source_markers', ['EODHD']);
    }

    public function test_history_respects_the_admin_session_and_current_depot_and_handles_empty_history(): void
    {
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $archived = Depot::factory()->create();
        $holding = $this->holding();
        $this->book($archived, $holding, '2026-01-05', 'buy', 50);
        $url = route('admin.active-depot.holdings.history', [$depot, $holding]);

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();

        $this->actingAs($this->admin());
        $this->getJson(route('admin.active-depot.holdings.history', [$archived, $holding]))->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonPath('started_on', null)->assertJsonCount(0, 'prices');

        $this->book($depot, $holding, '2026-11-02', 'buy', 5);
        $this->getJson($url)->assertOk()->assertJsonPath('started_on', '2026-11-02')->assertJsonCount(0, 'prices');

        $this->book($depot, $holding, '2026-11-03', 'buy', 2);
        $this->book($depot, $holding, '2026-11-04', 'sell', 5);
        $this->getJson($url)->assertOk()->assertJsonPath('started_on', '2026-11-03');

        $this->book($depot, $holding, '2026-11-05', 'sell', 2);
        $this->getJson($url)->assertOk()->assertJsonPath('started_on', null)->assertJsonCount(0, 'prices');
    }

    public function test_canonical_prices_show_one_unadjusted_close_per_trading_day(): void
    {
        config(['services.market_data.central_enabled' => true]);
        $this->travelTo(Carbon::parse('2026-11-07'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-06', 'buy', 2);
        $listing = app(MarketIdentityRegistry::class)->listing($holding);

        foreach ([
            ['eodhd_eod', '95', 'unadjusted'],
            ['yahoo_daily', '96', 'unadjusted'],
            ['yahoo_daily', '80', 'adjusted'],
        ] as [$source, $close, $basis]) {
            $attributes = app(MarketPriceLegacyImporter::class)->attributes($holding, [
                'source_key' => $source, 'interval' => '1d', 'trading_date' => '2026-11-06',
                'currency' => 'EUR', 'open' => $close, 'high' => $close, 'low' => $close,
                'close' => $close, 'adjusted_close' => '70', 'fetched_at' => '2026-11-07 02:00:00',
            ]);
            app(MarketPriceStore::class)->store($listing->id, [...$attributes, 'adjustment_basis' => $basis]);
        }

        $this->actingAs($this->admin())
            ->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertJsonCount(1, 'prices')
            ->assertJsonPath('prices.0.close', '96.00000000')
            ->assertJsonPath('prices.0.source_markers', ['free']);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));

        return $user;
    }

    private function holding(): StockHolding
    {
        return StockHolding::factory()->create(['currency' => 'EUR', 'exchange' => 'XETRA', 'mic_code' => 'XETR']);
    }

    private function book(Depot $depot, StockHolding $holding, string $date, string $type, int $pieces): void
    {
        DepotTransaction::factory()->for($depot)->for($holding)->create([
            'booked_at' => $date, 'type' => $type, 'pieces' => $pieces,
        ]);
    }
}
