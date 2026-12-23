<?php

namespace Tests\Feature;

use App\Services\BitstampClient;
use App\Services\BitstampException;
use Mockery\MockInterface;
use Tests\TestCase;

class CheckBitstampConnectionTest extends TestCase
{
    public function test_it_checks_both_accounts_without_displaying_balances(): void
    {
        $this->mock(BitstampClient::class, function (MockInterface $client): void {
            $client->shouldReceive('balances')->once()->with('main')
                ->andReturn([['currency' => 'btc', 'total' => '123.456789']]);
            $client->shouldReceive('balances')->once()->with('sub')->andReturn([]);
        });

        $this->artisan('bitstamp:check')
            ->expectsOutput('Main account: balance request successful.')
            ->expectsOutput('Sub-account: balance request successful.')
            ->doesntExpectOutputToContain('123.456789')
            ->assertSuccessful();
    }

    public function test_it_checks_the_other_account_even_when_one_fails(): void
    {
        $this->mock(BitstampClient::class, function (MockInterface $client): void {
            $client->shouldReceive('balances')->once()->with('main')
                ->andThrow(new BitstampException('Bitstamp denied access (API0003).'));
            $client->shouldReceive('balances')->once()->with('sub')->andReturn([]);
        });

        $this->artisan('bitstamp:check')
            ->expectsOutput('Main account: Bitstamp denied access (API0003).')
            ->expectsOutput('Sub-account: balance request successful.')
            ->assertFailed();
    }
}
