<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

class BitstampDashboardValue
{
    private const BridgeCurrencies = ['USD', 'BTC', 'USDC', 'USDT', 'GBP'];

    public function __construct(private BitstampClient $bitstamp) {}

    /** @return array{value_eur: string, fetched_at: string} */
    public function current(): array
    {
        $balances = $this->combinedBalances();
        $total = ($balances['EUR'] ?? BigDecimal::zero())->toBigRational();
        unset($balances['EUR']);

        if ($balances !== []) {
            $prices = $this->bitstamp->spotPrices();

            foreach ($balances as $currency => $amount) {
                $rate = $this->rateToEuro($currency, $prices);

                if ($rate === null) {
                    throw new BitstampException('A Bitstamp balance could not be valued in EUR.');
                }

                $total = $total->plus($rate->multipliedBy($amount));
            }
        }

        return [
            'value_eur' => (string) $total->toScale(2, RoundingMode::HalfUp),
            'fetched_at' => now()->utc()->toIso8601String(),
        ];
    }

    /** @return array<string, BigDecimal> */
    private function combinedBalances(): array
    {
        $balances = [];

        foreach (['main', 'sub'] as $account) {
            foreach ($this->bitstamp->balances($account) as $balance) {
                $currency = strtoupper(trim($balance['currency']));
                $balances[$currency] = ($balances[$currency] ?? BigDecimal::zero())->plus($balance['total']);
            }
        }

        return array_filter($balances, static fn (BigDecimal $amount): bool => ! $amount->isZero());
    }

    /** @param array<string, BigDecimal> $prices */
    private function rateToEuro(string $currency, array $prices): ?BigRational
    {
        $direct = $this->rate($currency, 'EUR', $prices);

        if ($direct !== null) {
            return $direct;
        }

        foreach (self::BridgeCurrencies as $bridge) {
            if ($currency === $bridge) {
                continue;
            }

            $firstRate = $this->rate($currency, $bridge, $prices);
            $secondRate = $this->rate($bridge, 'EUR', $prices);

            if ($firstRate !== null && $secondRate !== null) {
                return $firstRate->multipliedBy($secondRate);
            }
        }

        return null;
    }

    /** @param array<string, BigDecimal> $prices */
    private function rate(string $from, string $to, array $prices): ?BigRational
    {
        $direct = $prices["{$from}/{$to}"] ?? null;

        if ($direct !== null) {
            return $direct->toBigRational();
        }

        $inverse = $prices["{$to}/{$from}"] ?? null;

        return $inverse === null ? null : BigRational::one()->dividedBy($inverse);
    }
}
