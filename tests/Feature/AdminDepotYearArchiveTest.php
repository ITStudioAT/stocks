<?php

namespace Tests\Feature;

use App\Models\Depot;
use App\Models\DepotTransaction;
use App\Models\StockHolding;
use App\Models\StockHoldingDailyPrice;
use App\Models\User;
use App\Services\DepotYearArchive;
use App\Services\MarketDataCoordinator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminDepotYearArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const Archive = '/admin/depot-year-archive';

    public function test_new_year_begins_at_vienna_midnight_and_uses_the_previous_close_without_rebooking(): void
    {
        $depot = $this->depot();
        $holding = $this->holding();
        $buy = $this->booking($depot, 'buy', '-1000', '12000', '2026-03-01 09:00:00', $holding, '10');
        $this->daily($holding, '2026-12-30', '100');
        $this->travelTo(Carbon::parse('2026-12-31T22:59:59Z'));
        $this->actingAs($this->user('super_admin'));
        $url = $this->url($depot, 2026);

        $this->getJson(self::Archive)->assertJsonPath('current_year', 2026);
        $this->postJson($url.'/prepare')->assertNotFound();

        $this->travelTo(Carbon::parse('2026-12-31T23:00:00Z'));
        $this->getJson(self::Archive)->assertJsonPath('current_year', 2027);
        $this->getJson('/admin/dashboard/performance')->assertOk()
            ->assertJsonPath('sums.4.year', 2027)
            ->assertJsonPath('sums.4.opening_status', 'pending')
            ->assertJsonPath('sums.4.change_amount', null);

        $this->artisan('depot:prepare-year-archive')->assertSuccessful();
        $draft = $this->getJson($url)->assertOk()
            ->assertJsonPath('proposal.snapshot.closing.value', '13000.00')
            ->assertJsonPath('proposal.snapshot.closing.cash', '12000.00')
            ->assertJsonPath('proposal.snapshot.closing.positions.0.price_at', '2026-12-30')
            ->assertJsonPath('proposal.snapshot.result_amount', '0.00');
        $this->artisan('depot:prepare-year-archive')->assertSuccessful();
        $this->getJson($url)->assertJsonPath('proposal.id', $draft->json('proposal.id'));
        $this->getJson('/admin/dashboard/performance')->assertOk()
            ->assertJsonPath('sums.4.opening_status', 'provisional')
            ->assertJsonPath('sums.4.change_amount', '0.00')
            ->assertJsonPath('sums.4.change_percent', '0.00');

        $this->postJson($url.'/approve', ['proposal_id' => $draft->json('proposal.id')])->assertOk()
            ->assertJsonPath('revisions.0.revision', 1)
            ->assertJsonPath('proposal', null);
        $this->postJson($url.'/approve', ['proposal_id' => $draft->json('proposal.id')])->assertConflict();

        $this->booking($depot, 'deposit', '500', '12500', '2027-01-01 00:00:00');
        $depot->update(['account_balance' => '12500']);
        $overview = $this->getJson('/admin/depot-transactions')->assertOk()
            ->assertJsonPath('depot_valuations.latest.year_opening_status', 'approved')
            ->assertJsonPath('depot_valuations.latest.year_start_balance', '13000.00')
            ->assertJsonPath('depot_valuations.latest.year_net_capital', '13500.00')
            ->assertJsonPath('depot_valuations.latest.total_deposits', '500.00')
            ->assertJsonPath('depot_performance_series.0.account_balance', '13000.00');
        $this->assertSame('0.00', $overview->json('depot_valuations.latest.balance_change_amount'), 'The overview must exclude the Jan 1 deposit.');
        $this->assertSame('0.00', $this->getJson('/admin/dashboard/performance')->json('sums.4.change_amount'), 'The dashboard must exclude the Jan 1 deposit.');
        $this->getJson('/admin/depot-stocks/actual-year')->assertOk()
            ->assertJsonPath('stocks.0.opening_pieces', '10.00000000')
            ->assertJsonPath('stocks.0.average_buy_or_year_start_price', '100.00000000')
            ->assertJsonPath('stocks.0.change_amount', '0.00');
        $this->getJson($url)->assertJsonCount(2, 'revisions.0.snapshot.transactions')
            ->assertJsonPath('revisions.0.snapshot.closing.value', '13000.00');
        $this->assertSame('10.00000000', $buy->fresh()->pieces);
        $this->assertSame('1000.00', $buy->fresh()->total_amount);
        $this->assertDatabaseCount('depot_transactions', 3);
    }

    public function test_archived_versions_are_read_only_and_corrections_require_review(): void
    {
        $this->travelTo(Carbon::parse('2028-01-03', 'Europe/Vienna'));
        $depot = $this->depot(active: false, balance: '13000');
        $bonus = $this->booking($depot, 'broker_bonus', '50', '13050', '2026-12-31 16:00:00');
        $this->booking($depot, 'dividend', '100', '13150', '2027-03-05 13:00:00');
        $url = $this->url($depot, 2026);
        $nextYear = $this->url($depot, 2027);
        $this->actingAs($this->user('super_admin'));
        $firstId = $this->postJson($url.'/prepare')->assertOk()->json('proposal.id');
        $this->postJson($url.'/approve', ['proposal_id' => $firstId])->assertOk();
        $this->postJson($url.'/prepare')->assertUnprocessable();
        $nextId = $this->postJson($nextYear.'/prepare')->assertOk()->json('proposal.id');
        $this->postJson($nextYear.'/approve', ['proposal_id' => $nextId])->assertOk();

        $bonus->update(['cash_delta' => '60', 'total_amount' => '60', 'balance_after' => '13060']);
        $nextDraft = $this->postJson($nextYear.'/prepare', ['reason' => 'Vorjahreswert prüfen'])
            ->assertOk()->assertJsonPath('proposal.snapshot.issues.0.code', 'previous_year_review');
        $this->postJson($nextYear.'/approve', ['proposal_id' => $nextDraft->json('proposal.id')])->assertUnprocessable();

        $secondId = $this->postJson($url.'/prepare', ['reason' => 'Brokerabrechnung berichtigt'])
            ->assertOk()->assertJsonPath('review_suggested', true)->json('proposal.id');
        $bonus->update(['cash_delta' => '75', 'total_amount' => '75', 'balance_after' => '13075']);
        $this->postJson($url.'/approve', ['proposal_id' => $secondId])->assertConflict();
        $this->artisan('depot:prepare-year-archive')->assertSuccessful();
        $newProposal = $this->getJson($url)->assertJsonPath('proposal.reason', 'Brokerabrechnung berichtigt')->json('proposal.id');
        $this->assertNotSame($secondId, $newProposal);
        $this->postJson($url.'/approve', ['proposal_id' => $newProposal])->assertOk()
            ->assertJsonPath('revisions.0.revision', 2)
            ->assertJsonPath('revisions.0.snapshot.closing.value', '13075.00')
            ->assertJsonPath('revisions.0.snapshot.result_amount', '0.00')
            ->assertJsonPath('revisions.1.snapshot.closing.value', '13050.00');
        $this->artisan('depot:prepare-year-archive')->assertSuccessful();
        $this->getJson($nextYear)->assertOk()
            ->assertJsonPath('revisions.0.snapshot.opening.value', '13050.00')
            ->assertJsonPath('proposal.snapshot.opening.value', '13075.00');

        Http::fake();
        $this->actingAs($this->user('admin'))->getJson(self::Archive)->assertOk()
            ->assertJsonPath('depots.0.is_active', false)->assertJsonPath('can_manage', false);
        $this->getJson(self::Archive.'/'.$depot->id)->assertOk()->assertJsonPath('years.2.latest_revision', 2);
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('revisions.1.snapshot.closing.value', '13050.00');
        $this->postJson($url.'/prepare')->assertForbidden();
        $this->postJson($url.'/approve', ['proposal_id' => $newProposal])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_missing_exact_close_is_not_replaced_by_a_previous_or_a_january_quote(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05', 'Europe/Vienna'));
        $depot = $this->depot();
        $holding = $this->holding();
        $this->booking($depot, 'buy', '-1000', '12000', '2026-03-01 09:00:00', $holding, '10');
        $this->daily($holding, '2026-12-29', '80');
        $this->daily($holding, '2027-01-04', '150');
        $url = $this->url($depot, 2026);
        $this->actingAs($this->user('super_admin'));
        $proposal = $this->postJson($url.'/prepare')->assertOk()->assertJsonPath('proposal.snapshot.closing.value', null)
            ->assertJsonPath('proposal.snapshot.issues.0.code', 'closing_price')->json('proposal.id');
        $this->postJson($url.'/approve', ['proposal_id' => $proposal])->assertUnprocessable();
        $this->getJson('/admin/dashboard/performance')->assertJsonPath('sums.4.opening_status', 'pending')
            ->assertJsonPath('sums.4.change_percent', null);

        $this->daily($holding, '2026-12-30', '105');
        $this->artisan('depot:prepare-year-archive')->assertSuccessful();
        $this->getJson($url)->assertJsonPath('proposal.snapshot.closing.value', '13050.00')
            ->assertJsonPath('proposal.snapshot.closing.positions.0.price', '105.00000000');
    }

    public function test_central_prices_and_partial_backfill_use_stored_evidence_and_respect_roles(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05', 'Europe/Vienna'));
        $depot = $this->depot();
        $holding = $this->holding();
        $this->booking($depot, 'buy', '-1000', '12000', '2026-11-01 09:00:00', $holding, '10');
        config(['services.market_data.central_enabled' => true]);
        app(MarketDataCoordinator::class)->persist($holding, [
            ['source_key' => 'yahoo_daily', 'interval' => '1d', 'currency' => 'EUR', 'trading_date' => '2026-12-30', 'close' => '120', 'fetched_at' => '2027-01-03T13:00:00Z'],
        ]);
        $url = $this->url($depot, 2026);
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $this->actingAs($this->user('super_admin'));
        $this->postJson($this->url($depot, 2027).'/prepare')->assertNotFound();
        $this->postJson($this->url($depot, 2025).'/prepare')->assertNotFound();
        $this->artisan('depot:prepare-year-archive', ['--year' => '2027'])->assertExitCode(2);
        $this->postJson($url.'/prepare')->assertOk()->assertJsonPath('partial', true)
            ->assertJsonPath('proposal.snapshot.closing.value', '13200.00')
            ->assertJsonPath('proposal.snapshot.closing.positions.0.fetched_at', '2027-01-03T13:00:00+00:00');
    }

    public function test_a_depot_opened_in_the_new_year_has_its_own_opening_value(): void
    {
        $this->travelTo(Carbon::parse('2027-01-02', 'Europe/Vienna'));
        $depot = Depot::factory()->create(['account_balance' => '100', 'is_active' => true]);
        $this->actingAs($this->user('admin'));
        $this->getJson(self::Archive.'/'.$depot->id)->assertJsonCount(1, 'years')
            ->assertJsonPath('years.0.status', 'current');
        $this->getJson('/admin/dashboard/performance')->assertOk()
            ->assertJsonPath('sums.4.opening_status', 'opening')->assertJsonPath('sums.4.change_amount', '0.00');
        $this->assertDatabaseCount(DepotYearArchive::Table, 0);
    }

    public function test_scheduled_preparation_catches_up_and_backfill_is_never_an_approval(): void
    {
        $this->travelTo(Carbon::parse('2029-01-02', 'Europe/Vienna'));
        $depot = Depot::factory()->create(['account_balance' => '1500', 'created_at' => '2025-02-01 09:00:00']);
        $this->booking($depot, 'opening_balance', '1500', '1500', '2025-02-01 09:00:00');
        $this->artisan('depot:prepare-year-archive')->assertSuccessful();
        $this->assertDatabaseCount(DepotYearArchive::Table, 3);
        $this->assertDatabaseMissing(DepotYearArchive::Table, ['year' => 2025]);
        $this->artisan('depot:prepare-year-archive', ['--backfill' => true])->assertSuccessful();

        $this->actingAs($this->user('admin'))->getJson($this->url($depot, 2025))->assertOk()
            ->assertJsonPath('retroactive', true)
            ->assertJsonPath('partial', true)
            ->assertJsonPath('status', 'pending')
            ->assertJsonCount(0, 'revisions')
            ->assertJsonPath('proposal.snapshot.result_amount', '0.00');
        $this->assertDatabaseCount(DepotYearArchive::Table, 4);
    }

    public function test_incomplete_fx_is_not_valued_at_par_and_nonpositive_capital_has_no_percentage(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05', 'Europe/Vienna'));
        $depot = $this->depot();
        $holding = $this->holding();
        $holding->update(['currency' => 'USD']);
        $this->booking($depot, 'buy', '-1000', '12000', '2026-03-01 09:00:00', $holding, '10');
        $this->daily($holding, '2026-12-30', '100');
        $this->actingAs($this->user('super_admin'));
        $url = $this->url($depot, 2026);
        $id = $this->postJson($url.'/prepare')->assertOk()
            ->assertJsonPath('proposal.snapshot.closing.value', null)
            ->assertJsonPath('proposal.snapshot.closing.positions.0.currency', 'USD')
            ->assertJsonPath('proposal.snapshot.closing.positions.0.price', null)
            ->json('proposal.id');
        $this->postJson($url.'/approve', ['proposal_id' => $id])->assertUnprocessable();

        $emptyDepot = $this->depot(active: false, balance: '0');
        $this->booking($emptyDepot, 'withdrawal', '-13000', '0', '2026-11-11 13:15:00');
        $emptyUrl = $this->url($emptyDepot, 2026);
        $emptyProposal = $this->postJson($emptyUrl.'/prepare')->assertOk()
            ->assertJsonPath('proposal.snapshot.closing.value', '0.00')
            ->assertJsonPath('proposal.snapshot.result_amount', '0.00')
            ->assertJsonPath('proposal.snapshot.result_percent', null)
            ->json('proposal.id');
        $this->postJson($emptyUrl.'/approve', ['proposal_id' => $emptyProposal])->assertOk();
    }

    private function depot(bool $active = true, string $balance = '12000'): Depot
    {
        $depot = Depot::factory()->create(['account_balance' => $balance, 'is_active' => $active, 'created_at' => '2026-02-01 12:00:00']);
        $this->booking($depot, 'opening_balance', '13000', '13000', '2026-02-01 12:00:00');

        return $depot;
    }

    private function holding(): StockHolding
    {
        return StockHolding::factory()->create([
            'isin' => 'US8740541094', 'symbol' => 'TKE', 'currency' => 'EUR', 'exchange' => 'XETRA', 'mic_code' => 'XETR',
            'latest_price' => '90', 'latest_price_source' => 'Yahoo Finance',
        ]);
    }

    private function daily(StockHolding $holding, string $day, string $close): void
    {
        StockHoldingDailyPrice::factory()->for($holding)->create([
            'trading_date' => $day, 'currency' => 'EUR', 'close' => $close, 'source_key' => 'eodhd_eod',
            'updated_at' => "$day 20:00:00",
        ]);
    }

    private function booking(Depot $depot, string $type, string $delta, string $balance, string $date, ?StockHolding $holding = null, ?string $pieces = null): DepotTransaction
    {
        return DepotTransaction::factory()->for($depot)->create([
            'type' => $type, 'currency' => 'EUR', 'stock_holding_id' => $holding?->id, 'pieces' => $pieces,
            'total_amount' => ltrim($delta, '-'), 'cash_delta' => $delta, 'balance_after' => $balance, 'booked_at' => $date,
        ]);
    }

    private function url(Depot $depot, int $year): string
    {
        return self::Archive.'/'.$depot->id.'/'.$year;
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role));

        return $user;
    }
}
