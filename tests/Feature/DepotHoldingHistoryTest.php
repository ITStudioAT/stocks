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
                'trading_date' => $date, 'close' => $close, 'adjusted_close' => $close / 2, 'currency' => 'EUR',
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
            ->assertJsonPath('prices.3.source_markers', ['EODHD'])
            ->assertJsonPath('prices.0.comparison_status', 'missing_reference')
            ->assertJsonPath('prices.3.previous_trading_date', '2026-11-04')
            ->assertJsonPath('prices.3.previous_source_markers', ['EODHD'])
            ->assertJsonPath('missing_dates', ['2026-11-10', '2026-11-12', '2026-11-13']);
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

    public function test_canonical_prices_prefer_eodhd_and_exclude_adjusted_records(): void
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
            ->assertJsonPath('prices.0.close', '95.00000000')
            ->assertJsonPath('prices.0.source_markers', ['EODHD']);
    }

    public function test_history_handles_session_overrides_and_excludes_unsettled_or_closed_days(): void
    {
        config(['services.market_data.session_overrides.XETRA' => ['2026-11-10' => null]]);
        $this->travelTo(Carbon::parse('2026-11-11 12:00:00', 'Europe/Vienna'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-06', 'buy', 1);
        foreach (['2026-11-05' => 100, '2026-11-06' => 100, '2026-11-07' => 800,
            '2026-11-09' => 102, '2026-11-10' => 900, '2026-11-11' => 104] as $date => $close) {
            $this->daily($holding, $date, $close);
        }

        $url = route('admin.active-depot.holdings.history', [$depot, $holding]);
        $this->actingAs($this->admin())->getJson($url)
            ->assertOk()->assertJsonCount(2, 'prices')->assertJsonPath('missing_dates', []);
        $this->travelTo(Carbon::parse('2026-11-11 18:00:00', 'Europe/Vienna'));
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'prices');
        StockHoldingDailyPrice::query()->where('stock_holding_id', $holding->id)
            ->whereDate('trading_date', '2026-11-11')->update(['updated_at' => now()]);
        $this->getJson($url)->assertOk()
            ->assertJsonCount(3, 'prices')
            ->assertJsonPath('prices.0.previous_trading_date', '2026-11-09')
            ->assertJsonPath('prices.0.change_percent', 1.96);
    }

    public function test_history_does_not_infer_an_unknown_exchange_calendar(): void
    {
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = StockHolding::factory()->create(['currency' => 'CHF', 'exchange' => 'SIX', 'mic_code' => 'XSWX']);
        $this->book($depot, $holding, '2026-11-09', 'buy', 1);
        $this->daily($holding, '2026-11-09', 100);
        $this->daily($holding, '2026-11-10', 102);
        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()->assertJsonCount(2, 'prices')
            ->assertJsonPath('calendar_complete', false)
            ->assertJsonPath('prices.0.change_percent', null)
            ->assertJsonPath('prices.0.comparison_status', 'calendar_unknown');
    }

    public function test_history_keeps_dividend_price_loss_separate_and_rejects_an_unverified_split(): void
    {
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-06', 'buy', 1);
        $this->daily($holding, '2026-11-05', 100, 48.5);
        $this->daily($holding, '2026-11-06', 97, 48.5);
        $this->daily($holding, '2026-11-09', 48.5, 48.5);

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertJsonPath('prices.0.change_percent', null)
            ->assertJsonPath('prices.0.comparison_status', 'adjustment_unverified')
            ->assertJsonPath('prices.1.change_percent', -3)
            ->assertJsonPath('prices.1.adjustment_difference', true);
    }

    public function test_history_does_not_compare_different_providers(): void
    {
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-09', 'buy', 1);
        $this->daily($holding, '2026-11-09', 100);
        StockHoldingDailyPrice::factory()->for($holding)->create([
            'trading_date' => '2026-11-10', 'currency' => 'EUR', 'close' => 50,
            'source_key' => 'yahoo_daily', 'source_name' => 'Yahoo Finance',
        ]);

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertJsonPath('prices.0.change_percent', null)
            ->assertJsonPath('prices.0.comparison_status', 'source_mismatch')
            ->assertJsonPath('prices.0.previous_source_key', 'eodhd_eod')
            ->assertJsonPath('prices.0.close_basis', 'split_adjusted');
    }

    public function test_history_applies_a_stored_split_to_unadjusted_prices_without_rebooking_lots(): void
    {
        config(['services.market_data.central_enabled' => true]);
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-09', 'buy', 1);
        $listing = app(MarketIdentityRegistry::class)->listing($holding);

        foreach ([
            ['2026-11-09', 'eodhd_eod', 100, []],
            ['2026-11-10', 'eodhd_eod', 50, []],
            ['2026-11-10', 'yahoo_daily', 50, ['events' => ['splits' => [[
                'date' => Carbon::parse('2026-11-10 09:00:00', 'Europe/Berlin')->timestamp,
                'numerator' => 2, 'denominator' => 1,
            ]]]]],
        ] as [$date, $source, $close, $raw]) {
            $attributes = app(MarketPriceLegacyImporter::class)->attributes($holding, [
                'source_key' => $source, 'interval' => '1d', 'trading_date' => $date,
                'currency' => 'EUR', 'open' => $close, 'high' => $close, 'low' => $close,
                'close' => $close, 'adjusted_close' => 50, 'raw_payload' => $raw,
                'fetched_at' => '2026-11-11 02:00:00',
            ]);
            app(MarketPriceStore::class)->store($listing->id, $attributes);
        }

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertJsonPath('prices.0.close', '50.00000000')
            ->assertJsonPath('prices.0.change_percent', 0)
            ->assertJsonPath('prices.0.comparison_status', 'split_adjusted')
            ->assertJsonPath('prices.0.split_factor', 2)
            ->assertJsonPath('prices.0.raw_change_percent', -50)
            ->assertJsonPath('ledger_review_dates', ['2026-11-10']);
        $this->assertDatabaseCount('depot_transactions', 1);
    }

    public function test_history_uses_the_us_exchange_day_and_thanksgiving_closure(): void
    {
        $this->travelTo(Carbon::parse('2026-11-28 00:30:00', 'Europe/Vienna'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = StockHolding::factory()->create(['isin' => 'US0378331005', 'symbol' => 'AAPL',
            'currency' => 'USD', 'exchange' => 'NASDAQ', 'mic_code' => 'XNAS']);
        $this->book($depot, $holding, '2026-11-25', 'buy', 1);
        foreach (['2026-11-25' => 100, '2026-11-26' => 900, '2026-11-27' => 102, '2026-11-28' => 999] as $date => $close) {
            StockHoldingDailyPrice::factory()->for($holding)->create([
                'trading_date' => $date, 'currency' => 'USD', 'close' => $close, 'adjusted_close' => $close,
            ]);
        }

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()->assertJsonCount(2, 'prices')
            ->assertJsonPath('prices.0.trading_date', '2026-11-27')
            ->assertJsonPath('prices.0.previous_trading_date', '2026-11-25')
            ->assertJsonPath('prices.0.change_percent', 2);
    }

    public function test_history_uses_verified_vienna_exchange_days_instead_of_national_holidays(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'Europe/Vienna'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = StockHolding::factory()->create(['currency' => 'EUR', 'exchange' => 'VIENNA', 'mic_code' => 'XWBO']);
        $this->book($depot, $holding, '2026-10-23', 'buy', 1);
        foreach (['2026-10-23' => 100, '2026-10-26' => 900, '2026-10-27' => 101,
            '2026-12-07' => 100, '2026-12-08' => 102, '2026-12-09' => 104] as $date => $close) {
            $this->daily($holding, $date, $close);
        }

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()->assertJsonCount(5, 'prices')
            ->assertJsonPath('calendar_complete', true)
            ->assertJsonPath('prices.0.previous_trading_date', '2026-12-08')
            ->assertJsonPath('prices.0.change_percent', 1.96)
            ->assertJsonPath('prices.3.previous_trading_date', '2026-10-23')
            ->assertJsonPath('prices.3.change_percent', 1);
    }

    public function test_history_does_not_infer_calendar_years_outside_verified_coverage(): void
    {
        $this->travelTo(Carbon::parse('2025-01-03'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2024-12-30', 'buy', 1);
        $this->daily($holding, '2024-12-30', 100);
        $this->daily($holding, '2025-01-02', 102);
        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertJsonPath('calendar_complete', false)
            ->assertJsonPath('prices.0.change_percent', null)
            ->assertJsonPath('prices.0.comparison_status', 'calendar_unknown');
    }

    public function test_history_keeps_fractional_fifo_lots_exact(): void
    {
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-05', 'buy', '0.10000000');
        $this->book($depot, $holding, '2026-11-06', 'buy', '0.20000000');
        $this->book($depot, $holding, '2026-11-09', 'sell', '0.10000000');
        $this->book($depot, $holding, '2026-11-10', 'sell', '0.19999999');
        $url = route('admin.active-depot.holdings.history', [$depot, $holding]);
        $this->actingAs($this->admin())->getJson($url)->assertOk()->assertJsonPath('started_on', '2026-11-06');
        $this->book($depot, $holding, '2026-11-11', 'sell', '0.00000001');
        $this->getJson($url)->assertOk()->assertJsonPath('started_on', null);
    }

    public function test_history_prefers_a_matching_reference_provider_when_both_are_available(): void
    {
        config(['services.market_data.central_enabled' => true]);
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-09', 'buy', 1);
        $listing = app(MarketIdentityRegistry::class)->listing($holding);

        foreach ([
            ['2026-11-09', 'eodhd_eod', 100],
            ['2026-11-09', 'yahoo_daily', 50],
            ['2026-11-10', 'yahoo_daily', 51],
        ] as [$date, $source, $close]) {
            $attributes = app(MarketPriceLegacyImporter::class)->attributes($holding, [
                'source_key' => $source, 'interval' => '1d', 'trading_date' => $date,
                'currency' => 'EUR', 'open' => $close, 'high' => $close, 'low' => $close,
                'close' => $close, 'adjusted_close' => $close, 'fetched_at' => '2026-11-11 02:00:00',
            ]);
            app(MarketPriceStore::class)->store($listing->id, $attributes);
        }

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertJsonPath('prices.0.change_percent', 2)
            ->assertJsonPath('prices.0.previous_close', '50.00000000')
            ->assertJsonPath('prices.0.previous_source_key', 'yahoo_daily')
            ->assertJsonPath('prices.1.close', '100.00000000');
    }

    public function test_history_applies_reverse_splits_and_identifies_dividend_events(): void
    {
        config(['services.market_data.central_enabled' => true]);
        $this->travelTo(Carbon::parse('2026-11-13'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-09', 'buy', 10);
        $listing = app(MarketIdentityRegistry::class)->listing($holding);
        $events = [
            'splits' => [[
                'date' => Carbon::parse('2026-11-10 09:00:00', 'Europe/Berlin')->timestamp,
                'numerator' => 1, 'denominator' => 10,
            ]],
            'dividends' => [[
                'date' => Carbon::parse('2026-11-11 09:00:00', 'Europe/Berlin')->timestamp,
                'amount' => 3,
            ]],
        ];

        foreach ([
            ['2026-11-09', 'eodhd_eod', 10, 97, []],
            ['2026-11-10', 'eodhd_eod', 100, 97, []],
            ['2026-11-11', 'eodhd_eod', 97, 97, []],
            ['2026-11-11', 'yahoo_daily', 97, 97, ['events' => $events]],
        ] as [$date, $source, $close, $adjusted, $raw]) {
            $attributes = app(MarketPriceLegacyImporter::class)->attributes($holding, [
                'source_key' => $source, 'interval' => '1d', 'trading_date' => $date,
                'currency' => 'EUR', 'open' => $close, 'high' => $close, 'low' => $close,
                'close' => $close, 'adjusted_close' => $adjusted, 'raw_payload' => $raw,
                'fetched_at' => '2026-11-12 02:00:00',
            ]);
            app(MarketPriceStore::class)->store($listing->id, $attributes);
        }

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()
            ->assertJsonPath('prices.0.dividend_event', true)
            ->assertJsonPath('prices.0.change_percent', -3)
            ->assertJsonPath('prices.1.change_percent', 0)
            ->assertJsonPath('prices.1.raw_change_percent', 900)
            ->assertJsonPath('prices.1.split_factor', 0.1);
    }

    public function test_history_rejects_mixed_yahoo_adjustment_vintages(): void
    {
        config(['services.market_data.central_enabled' => true]);
        $this->travelTo(Carbon::parse('2026-11-13'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-09', 'buy', 1);
        $listing = app(MarketIdentityRegistry::class)->listing($holding);
        $split = ['events' => ['splits' => [[
            'date' => Carbon::parse('2026-11-10 09:00:00', 'Europe/Berlin')->timestamp,
            'numerator' => 2, 'denominator' => 1,
        ]]]];

        foreach ([
            ['2026-11-09', 100, '2026-11-09 19:00:00', []],
            ['2026-11-10', 50, '2026-11-10 19:00:00', $split],
        ] as [$date, $close, $fetched, $raw]) {
            $attributes = app(MarketPriceLegacyImporter::class)->attributes($holding, [
                'source_key' => 'yahoo_daily', 'interval' => '1d', 'trading_date' => $date,
                'currency' => 'EUR', 'open' => $close, 'high' => $close, 'low' => $close,
                'close' => $close, 'adjusted_close' => $close, 'raw_payload' => $raw, 'fetched_at' => $fetched,
            ]);
            app(MarketPriceStore::class)->store($listing->id, $attributes);
        }

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()->assertJsonPath('prices.0.change_percent', null)
            ->assertJsonPath('prices.0.comparison_status', 'split_unverified');
    }

    public function test_history_excludes_a_central_daily_bar_without_an_actual_close(): void
    {
        config(['services.market_data.central_enabled' => true]);
        $this->travelTo(Carbon::parse('2026-11-12'));
        $depot = Depot::factory()->create(['is_active' => true]);
        $holding = $this->holding();
        $this->book($depot, $holding, '2026-11-09', 'buy', 1);
        $listing = app(MarketIdentityRegistry::class)->listing($holding);
        $attributes = app(MarketPriceLegacyImporter::class)->attributes($holding, [
            'source_key' => 'eodhd_eod', 'interval' => '1d', 'trading_date' => '2026-11-09',
            'currency' => 'EUR', 'open' => 100, 'high' => 100, 'low' => 100,
            'fetched_at' => '2026-11-10 02:00:00',
        ]);
        app(MarketPriceStore::class)->store($listing->id, [...$attributes, 'close' => null, 'price' => '100']);

        $this->actingAs($this->admin())->getJson(route('admin.active-depot.holdings.history', [$depot, $holding]))
            ->assertOk()->assertJsonCount(0, 'prices')
            ->assertJsonPath('missing_dates.0', '2026-11-09');
    }

    private function daily(StockHolding $holding, string $date, float $close, ?float $adjusted = null): void
    {
        StockHoldingDailyPrice::factory()->for($holding)->create([
            'trading_date' => $date, 'currency' => $holding->currency,
            'close' => $close, 'adjusted_close' => $adjusted ?? $close,
        ]);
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

    private function book(Depot $depot, StockHolding $holding, string $date, string $type, int|string $pieces): void
    {
        DepotTransaction::factory()->for($depot)->for($holding)->create([
            'booked_at' => $date, 'type' => $type, 'pieces' => $pieces,
        ]);
    }
}
