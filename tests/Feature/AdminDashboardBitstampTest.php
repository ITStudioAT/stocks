<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminDashboardBitstampTest extends TestCase
{
    use RefreshDatabase;

    private const Endpoint = '/admin/dashboard/bitstamp';

    private const BalancesUrl = 'https://www.bitstamp.net/api/v2/account_balances/';

    private const TickerUrl = 'https://www.bitstamp.net/api/v2/ticker/';

    public function test_it_values_fiat_and_all_assets_from_both_accounts_using_spot_prices(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23T12:15:30Z'));
        $this->fakeBitstamp(
            main: [
                ['currency' => 'btc', 'total' => '0.10', 'available' => '0.00'],
                ['currency' => 'eur', 'total' => '10.00'],
                ['currency' => 'usd', 'total' => '40.00'],
            ],
            sub: [
                ['currency' => 'BTC', 'total' => '0.20'],
                ['currency' => 'eur', 'total' => '5.00'],
                ['currency' => 'eth', 'total' => '1.00'],
                ['currency' => 'unpriced', 'total' => '0.00'],
            ],
            tickers: [
                ['pair' => 'BTC/EUR', 'last' => '1000.00', 'market_type' => 'SPOT'],
                ['pair' => 'BTC/USD', 'last' => '4000.00', 'market_type' => 'SPOT'],
                ['pair' => 'EUR/USD', 'last' => '2.00', 'market_type' => 'SPOT'],
                ['pair' => 'ETH/EUR', 'last' => '9999.00', 'market_type' => 'PERPETUAL'],
                ['pair' => 'ETH/USD', 'last' => '30.00', 'market_type' => 'SPOT'],
            ],
        );

        $response = $this->actingAs($this->adminUser())->getJson(self::Endpoint);

        $response->assertOk()->assertExactJson(['bitstamp' => [
            'value_eur' => '350.00',
            'fetched_at' => '2026-12-23T12:15:30+00:00',
        ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::TickerUrl && ! $request->hasHeader('X-Auth'));
    }

    public function test_it_rounds_the_combined_total_once(): void
    {
        $this->fakeBitstamp(
            main: [['currency' => 'btc', 'total' => '0.00000005']],
            sub: [['currency' => 'btc', 'total' => '0.00000005']],
        );

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)
            ->assertOk()->assertJsonPath('bitstamp.value_eur', '0.01');
    }

    public function test_euro_only_balance_does_not_depend_on_the_ticker(): void
    {
        $this->fakeBitstamp(
            main: [['currency' => 'eur', 'total' => '20.00']],
            sub: [['currency' => 'EUR', 'total' => '0.50'], ['currency' => 'btc', 'total' => '0']],
            tickerStatus: 503,
        );

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)
            ->assertOk()->assertJsonPath('bitstamp.value_eur', '20.50');
        Http::assertSentCount(2);
    }

    public function test_two_empty_accounts_return_zero_euros(): void
    {
        $this->fakeBitstamp();

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)
            ->assertOk()->assertJsonPath('bitstamp.value_eur', '0.00');
    }

    public function test_a_negative_net_balance_is_returned_as_a_signed_euro_value(): void
    {
        $this->fakeBitstamp(
            main: [['currency' => 'btc', 'total' => '0.00001000']],
            sub: [['currency' => 'btc', 'total' => '-0.00003500']],
        );

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)
            ->assertOk()->assertJsonPath('bitstamp.value_eur', '-1.25');
    }

    public function test_a_failed_account_request_does_not_expose_a_partial_sum_or_the_provider_error(): void
    {
        $this->fakeBitstamp(main: [['currency' => 'btc', 'total' => '1.00000000']], sub: null);

        $response = $this->actingAs($this->adminUser())->getJson(self::Endpoint);

        $response->assertStatus(503)
            ->assertExactJson(['message' => 'Bitstamp-Wert derzeit nicht verfügbar.']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Http::assertSentCount(2);
    }

    #[DataProvider('invalidTickerResponses')]
    public function test_a_failed_or_invalid_quote_never_returns_a_value(mixed $lastPrice, int $status): void
    {
        $this->fakeBitstamp(
            main: [['currency' => 'eur', 'total' => '100.00'], ['currency' => 'btc', 'total' => '1.00']],
            tickers: [['pair' => 'BTC/EUR', 'last' => $lastPrice, 'market_type' => 'SPOT']],
            tickerStatus: $status,
        );

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)
            ->assertStatus(503)->assertJsonMissingPath('bitstamp');
    }

    /** @return array<string, array{mixed, int}> */
    public static function invalidTickerResponses(): array
    {
        return [
            'unavailable' => ['50000.00', 503],
            'missing' => [null, 200],
            'malformed' => ['not-a-price', 200],
            'zero' => ['0.000', 200],
            'negative' => ['-50.00', 200],
        ];
    }

    public function test_only_dashboard_users_can_retrieve_the_bitstamp_value(): void
    {
        Http::fake();

        $this->getJson(self::Endpoint)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(self::Endpoint)->assertForbidden();

        Http::assertNothingSent();
    }

    /**
     * @param  list<array{currency: string, total: string, available?: string}>  $main
     * @param  list<array{currency: string, total: string, available?: string}>|null  $sub
     * @param  list<array{pair: string, last: mixed, market_type: string}>|null  $tickers
     */
    private function fakeBitstamp(array $main = [], ?array $sub = [], ?array $tickers = null, int $tickerStatus = 200): void
    {
        config([
            'services.bitstamp.main' => ['key' => 'fake-main', 'secret' => 'fake-main-secret'],
            'services.bitstamp.sub' => ['key' => 'fake-sub', 'secret' => 'fake-sub-secret'],
        ]);

        Http::fake([
            self::BalancesUrl => function (Request $request) use ($main, $sub) {
                [$balances, $secret] = match ($request->header('X-Auth')[0] ?? null) {
                    'BITSTAMP fake-main' => [$main, 'fake-main-secret'],
                    'BITSTAMP fake-sub' => [$sub, 'fake-sub-secret'],
                    default => [null, ''],
                };

                if ($balances === null) {
                    return Http::response(['code' => 'API0003', 'reason' => 'Private provider error'], 403);
                }

                $body = json_encode($balances, JSON_THROW_ON_ERROR);
                $contentType = 'application/json';
                $signature = hash_hmac('sha256', $request->header('X-Auth-Nonce')[0]
                    .$request->header('X-Auth-Timestamp')[0].$contentType.$body, $secret);

                return Http::response($body, 200, [
                    'Content-Type' => $contentType,
                    'X-Server-Auth-Signature' => $signature,
                ]);
            },
            self::TickerUrl => Http::response(
                $tickers ?? [['pair' => 'BTC/EUR', 'last' => '50000.00', 'market_type' => 'SPOT']],
                $tickerStatus,
            ),
        ]);
    }

    private function adminUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));

        return $user;
    }
}
