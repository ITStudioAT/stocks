<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminDashboardPreciousMetalsTest extends TestCase
{
    use RefreshDatabase;

    private const Endpoint = '/admin/dashboard/precious-metals';

    private const GoldUrl = 'https://api.gold-api.com/price/XAU/EUR';

    private const SilverUrl = 'https://api.gold-api.com/price/XAG/EUR';

    private const QuoteTime = '2026-12-23T12:15:30Z';

    public function test_admin_gets_both_euro_quotes_from_a_shared_cache(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::GoldUrl => Http::response($this->quote('XAU', 3367.15)),
            self::SilverUrl => Http::response($this->quote('XAG', 38.90)),
        ]);

        $this->actingAs($this->adminUser());
        $expected = ['quotes' => [
            'XAU' => ['price' => 3367.15, 'updated_at' => self::QuoteTime, 'stale' => false],
            'XAG' => ['price' => 38.90, 'updated_at' => self::QuoteTime, 'stale' => false],
        ]];

        $this->getJson(self::Endpoint)->assertOk()->assertExactJson($expected);
        $this->actingAs($this->adminUser())->getJson(self::Endpoint)->assertOk()->assertExactJson($expected);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::GoldUrl && ! $request->hasHeader('x-api-key'));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::SilverUrl && ! $request->hasHeader('x-api-key'));
    }

    public function test_a_connection_failure_leaves_the_other_quote_available(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::GoldUrl => Http::failedConnection(),
            self::SilverUrl => Http::response($this->quote('XAG', 38.90)),
        ]);

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)
            ->assertOk()
            ->assertExactJson(['quotes' => [
                'XAU' => null,
                'XAG' => ['price' => 38.90, 'updated_at' => self::QuoteTime, 'stale' => false],
            ]]);
    }

    public function test_failed_refresh_returns_and_caches_the_last_valid_quote_as_stale(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::GoldUrl => Http::sequence()->push($this->quote('XAU', 3367.15))->pushStatus(429),
            self::SilverUrl => Http::sequence()->push($this->quote('XAG', 38.90))->push([
                ...$this->quote('XAG', 39.05), 'updatedAt' => '2026-12-23T12:17:30Z',
            ]),
        ]);

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)->assertOk();
        $this->travel(2)->minutes();

        $expected = ['quotes' => [
            'XAU' => ['price' => 3367.15, 'updated_at' => self::QuoteTime, 'stale' => true],
            'XAG' => ['price' => 39.05, 'updated_at' => '2026-12-23T12:17:30Z', 'stale' => false],
        ]];

        $this->getJson(self::Endpoint)->assertOk()->assertExactJson($expected);
        $this->getJson(self::Endpoint)->assertOk()->assertExactJson($expected);
        Http::assertSentCount(4);
    }

    public function test_expired_fallback_is_not_displayed_during_an_outage(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::GoldUrl => Http::sequence()->push($this->quote('XAU', 3367.15))->pushStatus(503),
            self::SilverUrl => Http::response('unavailable', 503),
        ]);

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)->assertOk();
        $this->travel(3)->days();

        $this->getJson(self::Endpoint)
            ->assertOk()
            ->assertExactJson(['quotes' => ['XAU' => null, 'XAG' => null]]);
    }

    #[DataProvider('invalidQuotes')]
    public function test_invalid_quote_data_is_not_displayed(array $fields): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::GoldUrl => Http::response([...$this->quote('XAU', 3367.15), ...$fields]),
            self::SilverUrl => Http::response('unavailable', 503),
        ]);

        $this->actingAs($this->adminUser())->getJson(self::Endpoint)
            ->assertOk()
            ->assertExactJson(['quotes' => ['XAU' => null, 'XAG' => null]]);
    }

    /** @return array<string, array{array<string, int|string|null>}> */
    public static function invalidQuotes(): array
    {
        return [
            'wrong symbol' => [['symbol' => 'XAG']],
            'wrong currency' => [['currency' => 'USD']],
            'nonpositive price' => [['price' => 0]],
            'nonfinite price' => [['price' => '1e500']],
            'missing time' => [['updatedAt' => null]],
            'invalid date' => [['updatedAt' => '2026-11-31T12:15:30Z']],
        ];
    }

    public function test_only_dashboard_users_can_retrieve_quotes(): void
    {
        Http::preventStrayRequests();

        $this->getJson(self::Endpoint)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(self::Endpoint)->assertForbidden();

        Http::assertNothingSent();
    }

    /** @return array{currency: string, price: float, symbol: string, updatedAt: string} */
    private function quote(string $symbol, float $price): array
    {
        return ['currency' => 'EUR', 'price' => $price, 'symbol' => $symbol, 'updatedAt' => self::QuoteTime];
    }

    private function adminUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));

        return $user;
    }
}
