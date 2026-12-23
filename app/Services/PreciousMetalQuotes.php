<?php

namespace App\Services;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PreciousMetalQuotes
{
    private const SnapshotKey = 'precious-metals:gold-api:eur';

    /**
     * @return array{
     *     XAU: array{price: float, updated_at: string, stale: bool}|null,
     *     XAG: array{price: float, updated_at: string, stale: bool}|null
     * }
     */
    public function current(): array
    {
        $snapshot = Cache::get(self::SnapshotKey);

        if ($snapshot !== null) {
            return $snapshot;
        }

        return Cache::lock(self::SnapshotKey.':refresh', 5)
            ->get(fn () => Cache::remember(self::SnapshotKey, now()->addMinutes(2), $this->refresh(...)))
            ?: ['XAU' => $this->lastAvailable('XAU'), 'XAG' => $this->lastAvailable('XAG')];
    }

    /**
     * @return array{
     *     XAU: array{price: float, updated_at: string, stale: bool}|null,
     *     XAG: array{price: float, updated_at: string, stale: bool}|null
     * }
     */
    private function refresh(): array
    {
        $responses = Http::pool(fn (Pool $pool) => [
            $this->request($pool, 'XAU'),
            $this->request($pool, 'XAG'),
        ]);

        return [
            'XAU' => $this->resolve('XAU', $responses['XAU'] ?? null),
            'XAG' => $this->resolve('XAG', $responses['XAG'] ?? null),
        ];
    }

    private function request(Pool $pool, string $symbol): PromiseInterface
    {
        return $pool->as($symbol)
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(1)
            ->timeout(2)
            ->get("https://api.gold-api.com/price/{$symbol}/EUR");
    }

    /** @return array{price: float, updated_at: string, stale: bool}|null */
    private function resolve(string $symbol, mixed $response): ?array
    {
        if (! $response instanceof Response || ! $response->successful()) {
            return $this->lastAvailable($symbol);
        }

        $price = $response->json('price');
        $updatedAt = $response->json('updatedAt');

        if ($response->json('symbol') !== $symbol || $response->json('currency') !== 'EUR'
            || ! is_numeric($price) || ! is_finite((float) $price) || (float) $price <= 0
            || ! $this->isValidTimestamp($updatedAt)) {
            return $this->lastAvailable($symbol);
        }

        $quote = ['price' => (float) $price, 'updated_at' => $updatedAt, 'stale' => false];

        Cache::put(self::SnapshotKey.":last:{$symbol}", $quote, now()->addDays(3));

        return $quote;
    }

    private function isValidTimestamp(mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z\z/', $value)) {
            return false;
        }

        $date = date_parse($value);

        return $date['warning_count'] === 0 && $date['error_count'] === 0;
    }

    /** @return array{price: float, updated_at: string, stale: bool}|null */
    private function lastAvailable(string $symbol): ?array
    {
        $quote = Cache::get(self::SnapshotKey.":last:{$symbol}");

        return $quote === null ? null : [...$quote, 'stale' => true];
    }
}
