<?php

namespace App\Services;

use App\Models\Depot;
use App\Models\DepotTransaction;
use App\Models\StockHolding;
use App\Models\StockHoldingDailyPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class DepotHoldingHistory
{
    public function __construct(
        private DepotBalanceHistory $balanceHistory,
        private FreeTradingCalendar $calendar,
        private DepotHoldingPriceComparison $comparison,
    ) {}

    /** @return array<string, mixed> */
    public function payload(Depot $depot, StockHolding $holding): array
    {
        $transactions = $depot->transactions()
            ->where('stock_holding_id', $holding->id)
            ->whereIn('type', DepotTransaction::StockTypes)
            ->where('booked_at', '<=', now())
            ->orderBy('booked_at')
            ->orderBy('id')
            ->get(['type', 'pieces', 'total_amount', 'booked_at']);
        $lots = $this->balanceHistory->openBuyLots($transactions);
        // A booking date is the depot's civil date, not a market-data timestamp.
        $startedOn = ($lots[0]['booked_at'] ?? null)?->toDateString();
        $result = ['started_on' => $startedOn, 'currency' => $holding->currency, 'prices' => [],
            'missing_dates' => [], 'calendar_complete' => true];

        if ($startedOn === null || blank($holding->currency)) {
            return $result;
        }

        $timezone = $this->calendar->timezone($holding) ?? config('app.timezone');
        $firstDate = Carbon::parse($startedOn, $timezone);
        $today = now($timezone)->startOfDay();
        $referenceDate = $this->calendar->previousDay($holding, $firstDate)?->toDateString() ?? $startedOn;
        $records = $holding->dailyPrices()
            ->where('currency', $holding->currency)
            ->whereBetween('trading_date', [$referenceDate, $today->toDateString()])
            ->where('close', '>', 0)
            ->where(fn ($query) => $query->whereNull('raw_payload->quarantined')->orWhere('raw_payload->quarantined', false))
            ->when(MarketPriceStore::enabled(), fn ($query) => $query
                ->where('adjustment_basis', 'unadjusted')
                ->where('record_kind', 'bar')
                ->whereIn('price_type', ['ohlc', 'historical_eod', 'official_close']))
            ->orderByDesc('trading_date')
            ->orderByRaw("CASE WHEN source_key = 'eodhd_eod' THEN 0 WHEN source_key = 'yahoo_daily' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->get()
            ->filter(fn (StockHoldingDailyPrice $price): bool => $this->eligibleDate($holding, Carbon::parse($price->trading_date->toDateString(), $timezone), $today));

        $events = $this->comparison->events($records, $timezone);
        $dailyPrices = $records
            ->unique(fn (StockHoldingDailyPrice $price): string => $price->trading_date->toDateString())
            ->keyBy(fn (StockHoldingDailyPrice $price): string => $price->trading_date->toDateString());

        for ($day = $firstDate->copy(); $day->lte($today); $day->addDay()) {
            if (! $this->calendar->coversDate($holding, $day)) {
                $result['calendar_complete'] = false;

                continue;
            }

            $date = $day->toDateString();
            if ($this->calendar->session($holding, $day) !== null
                && ($day->lt($today) || $this->calendar->sessionHasSettled($holding, $date))
                && ! $dailyPrices->has($date)) {
                $result['missing_dates'][] = $date;
            }
        }

        foreach ($dailyPrices as $date => $price) {
            if ($date < $startedOn) {
                continue;
            }

            $day = Carbon::parse($date, $timezone);
            $previousDate = $this->calendar->coversDate($holding, $day)
                ? $this->calendar->previousDay($holding, $day)?->toDateString() : null;
            $previous = $previousDate === null ? null : $dailyPrices->get($previousDate);
            $comparison = $this->comparison->compare($price, $previous, $previousDate, $events[$date] ?? []);
            $result['prices'][] = [
                'trading_date' => $date,
                'close' => $price->close,
                'source_key' => $price->source_key,
                'source_markers' => MarketDataProvenance::forRecord($price),
                'previous_trading_date' => $previousDate,
                'previous_close' => $previous?->close,
                'previous_source_key' => $previous?->source_key,
                'previous_source_markers' => MarketDataProvenance::forRecord($previous),
                ...$comparison,
            ];
        }

        return $result;
    }

    private function eligibleDate(StockHolding $holding, Carbon $day, Carbon $today): bool
    {
        if ($day->gte($today)) {
            return $this->calendar->sessionHasSettled($holding, $day->toDateString());
        }

        return ! $this->calendar->coversDate($holding, $day) || $this->calendar->session($holding, $day) !== null;
    }
}
