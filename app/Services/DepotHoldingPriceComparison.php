<?php

namespace App\Services;

use App\Models\StockHoldingDailyPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

class DepotHoldingPriceComparison
{
    /**
     * Yahoo's daily response includes split and dividend events. Use stored events only;
     * do not infer split ratios from a price movement or change the depot's transaction ledger.
     *
     * @param  Collection<int, StockHoldingDailyPrice>  $records
     * @return array<string, array<string, mixed>>
     */
    public function events(Collection $records, string $timezone): array
    {
        $events = [];
        foreach ($records as $record) {
            if ($record->source_key !== 'yahoo_daily') {
                continue;
            }

            foreach (['splits', 'dividends'] as $type) {
                foreach ((array) ($record->raw_payload['events'][$type] ?? []) as $event) {
                    if (! is_array($event) || ! is_numeric($event['date'] ?? null)) {
                        continue;
                    }

                    $timestamp = (int) $event['date'];
                    if ($timestamp <= 0 || $timestamp > now()->timestamp) {
                        continue;
                    }

                    $date = Carbon::createFromTimestampUTC($timestamp)->setTimezone($timezone)->toDateString();
                    if ($type === 'dividends') {
                        if (is_numeric($event['amount'] ?? null) && (float) $event['amount'] > 0) {
                            $events[$date]['dividend'] = true;
                        }

                        continue;
                    }

                    $numerator = $event['numerator'] ?? null;
                    $denominator = $event['denominator'] ?? null;
                    $factor = is_numeric($numerator) && is_numeric($denominator)
                        && (float) $numerator > 0 && (float) $denominator > 0
                        ? (float) $numerator / (float) $denominator : null;
                    if ($factor !== null && (! is_finite($factor) || $factor <= 0)) {
                        $factor = null;
                    }

                    if (array_key_exists('split_factor', $events[$date] ?? [])
                        && $events[$date]['split_factor'] !== $factor) {
                        $factor = null;
                    }

                    $events[$date]['split_factor'] = $factor;
                    $events[$date]['split_at'] = max($timestamp, $events[$date]['split_at'] ?? 0);
                }
            }
        }

        return $events;
    }

    /**
     * @param  array<string, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function compare(StockHoldingDailyPrice $price, ?StockHoldingDailyPrice $previous, ?string $previousDate, array $events): array
    {
        $date = $price->trading_date->toDateString();
        $event = $events[$date] ?? [];
        $source = $price->source_key;
        $result = [
            'change_percent' => null,
            'comparison_status' => 'missing_reference',
            'close_basis' => match ($source) {
                'eodhd_eod' => 'unadjusted',
                'yahoo_daily' => 'split_adjusted',
                default => 'unknown',
            },
            'split_factor' => $event['split_factor'] ?? null,
            'split_event' => array_key_exists('split_factor', $event),
            'dividend_event' => $event['dividend'] ?? false,
            'adjustment_difference' => false,
            'raw_change_percent' => null,
        ];

        if ($previousDate === null) {
            return [...$result, 'comparison_status' => 'calendar_unknown'];
        }

        if ($previous === null) {
            return $result;
        }

        if (! in_array($source, ['eodhd_eod', 'yahoo_daily'], true)) {
            return [...$result, 'comparison_status' => 'unsupported_source'];
        }

        if ($previous->source_key !== $source) {
            return [...$result, 'comparison_status' => 'source_mismatch'];
        }

        if (! is_finite((float) $price->close) || ! is_finite((float) $previous->close)
            || (float) $price->close <= 0 || (float) $previous->close <= 0) {
            return [...$result, 'comparison_status' => 'invalid_price'];
        }

        $rawRatio = (float) $price->close / (float) $previous->close;
        $adjustedRatio = $this->adjustedRatio($price, $previous);
        $ratio = $rawRatio;
        $result['raw_change_percent'] = round(($rawRatio - 1) * 100, 2);

        if ($source === 'yahoo_daily' && ! $this->compatibleYahooVintage($price, $previous, $previousDate, $events)) {
            return [...$result, 'comparison_status' => 'split_unverified'];
        }

        if ($result['split_event']) {
            $factor = $result['split_factor'];
            if ($factor === null) {
                return [...$result, 'comparison_status' => 'split_unverified'];
            }

            if ($source === 'eodhd_eod') {
                $ratio *= $factor;
            }

            if ($adjustedRatio !== null && $this->sameVintage($price, $previous)
                && ! $result['dividend_event'] && abs($adjustedRatio / $ratio - 1) >= 0.10) {
                return [...$result, 'comparison_status' => 'split_unverified'];
            }
        } else {
            $adjustmentMismatch = $adjustedRatio !== null && abs($adjustedRatio / $rawRatio - 1) >= 0.10;
            $largeMove = $rawRatio <= 2 / 3 || $rawRatio >= 1.5;
            $corroborated = $adjustedRatio !== null && $this->sameVintage($price, $previous)
                && abs($adjustedRatio / $rawRatio - 1) < 0.01;
            if (($adjustmentMismatch && ! $result['dividend_event']) || ($largeMove && ! $corroborated && ! $result['dividend_event'])) {
                // A price jump or adjustment ratio is not proof of a split.
                return [...$result, 'comparison_status' => 'adjustment_unverified'];
            }
        }

        return [...$result,
            'change_percent' => round(($ratio - 1) * 100, 2),
            'comparison_status' => $result['split_event'] ? 'split_adjusted' : 'ok',
            'adjustment_difference' => $adjustedRatio !== null && abs($adjustedRatio - $ratio) >= 0.005,
        ];
    }

    private function adjustedRatio(StockHoldingDailyPrice $price, StockHoldingDailyPrice $previous): ?float
    {
        if ((float) $price->adjusted_close <= 0 || (float) $previous->adjusted_close <= 0) {
            return null;
        }

        return (float) $price->adjusted_close / (float) $previous->adjusted_close;
    }

    /** @param array<string, array<string, mixed>> $events */
    private function compatibleYahooVintage(StockHoldingDailyPrice $price, StockHoldingDailyPrice $previous, string $previousDate, array $events): bool
    {
        $currentFetch = $this->fetchedAt($price);
        $previousFetch = $this->fetchedAt($previous);
        foreach ($events as $date => $event) {
            if ($date <= $previousDate || ! array_key_exists('split_factor', $event)) {
                continue;
            }

            if ($event['split_factor'] === null || $currentFetch === null || $previousFetch === null) {
                return false;
            }

            $timestamp = $event['split_at'];
            $currentAfter = $currentFetch->timestamp >= $timestamp;
            $previousAfter = $previousFetch->timestamp >= $timestamp;
            if ($currentAfter !== $previousAfter || ($date <= $price->trading_date->toDateString() && ! $currentAfter)) {
                return false;
            }
        }

        return true;
    }

    private function sameVintage(StockHoldingDailyPrice $price, StockHoldingDailyPrice $previous): bool
    {
        $currentFetch = $this->fetchedAt($price);
        $previousFetch = $this->fetchedAt($previous);

        return $currentFetch !== null && $previousFetch !== null && $currentFetch->equalTo($previousFetch);
    }

    public function fetchedAt(StockHoldingDailyPrice $price): ?Carbon
    {
        try {
            // The central store uses UTC. Legacy daily rows record their update in app time.
            if (array_key_exists('fetched_at', $price->getAttributes())) {
                $fetchedAt = $price->getRawOriginal('fetched_at');

                return $fetchedAt === null ? null : Carbon::parse($fetchedAt, 'UTC');
            }

            $updatedAt = $price->getRawOriginal('updated_at');

            return $updatedAt === null ? null : Carbon::parse($updatedAt, config('app.timezone'))->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
