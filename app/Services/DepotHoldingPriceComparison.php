<?php

namespace App\Services;

use App\Models\StockHoldingDailyPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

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
                    if ($timestamp <= 0) {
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

    /** @param array<string, mixed> $event @return array<string, mixed> */
    public function compare(StockHoldingDailyPrice $price, ?StockHoldingDailyPrice $previous, ?string $previousDate, array $event): array
    {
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

        $rawRatio = (float) $price->close / (float) $previous->close;
        $adjustedRatio = $this->adjustedRatio($price, $previous);
        $ratio = $rawRatio;

        if ($result['split_event']) {
            $factor = $result['split_factor'];
            if ($factor === null) {
                return [...$result, 'comparison_status' => 'split_unverified'];
            }

            if ($source === 'eodhd_eod') {
                $ratio *= $factor;
            } elseif (! $this->fetchedAfter($previous, $event['split_at']) || ! $this->fetchedAfter($price, $event['split_at'])) {
                // Older Yahoo rows may predate a retroactive split adjustment.
                return [...$result, 'comparison_status' => 'split_unverified'];
            }

            if ($adjustedRatio !== null && abs($adjustedRatio / $ratio - 1) >= 0.20) {
                return [...$result, 'comparison_status' => 'split_unverified'];
            }
        } elseif (($adjustedRatio !== null && abs($adjustedRatio / $rawRatio - 1) >= 0.20)
            || ($adjustedRatio === null && ($rawRatio <= 2 / 3 || $rawRatio >= 1.5))) {
            // A large unexplained adjustment is not sufficient evidence for a split factor.
            return [...$result, 'comparison_status' => 'adjustment_unverified'];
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

    private function fetchedAfter(StockHoldingDailyPrice $price, int $timestamp): bool
    {
        return $price->fetched_at !== null && Carbon::parse($price->fetched_at, 'UTC')->timestamp >= $timestamp;
    }
}
