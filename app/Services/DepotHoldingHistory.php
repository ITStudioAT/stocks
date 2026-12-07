<?php

namespace App\Services;

use App\Models\Depot;
use App\Models\DepotTransaction;
use App\Models\StockHolding;
use App\Models\StockHoldingDailyPrice;
use Illuminate\Support\Carbon;

class DepotHoldingHistory
{
    public function __construct(
        private DepotBalanceHistory $balanceHistory,
        private DepotHoldingTradingCalendar $calendar,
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
            'missing_dates' => [], 'calendar_complete' => true, 'ledger_review_dates' => []];

        if ($startedOn === null || blank($holding->currency)) {
            return $result;
        }

        $timezone = $this->calendar->timezone($holding) ?? config('app.timezone');
        $firstDate = Carbon::parse($startedOn, $timezone);
        $today = now($timezone)->startOfDay();
        $referenceDate = $this->calendar->previousDay($holding, $firstDate)?->toDateString() ?? $startedOn;
        $central = MarketPriceStore::enabled();
        $records = $holding->dailyPrices()
            ->where('currency', $holding->currency)
            ->where('trading_date', '>=', $referenceDate)
            ->where('trading_date', '<', $today->copy()->addDay()->toDateString())
            ->where('close', '>', 0)
            ->where(fn ($query) => $query->whereNull('raw_payload->quarantined')->orWhere('raw_payload->quarantined', false))
            ->when($central, fn ($query) => $query
                ->where(fn ($query) => $query->where('adjustment_basis', 'unadjusted')
                    ->orWhere(fn ($query) => $query->where('source_key', 'yahoo_daily')->where('adjustment_basis', 'split_adjusted')))
                ->where('record_kind', 'bar')
                ->whereIn('price_type', ['ohlc', 'historical_eod', 'official_close'])
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('market_prices')
                    ->whereColumn('market_prices.id', 'stock_holding_daily_prices.id')->where('market_prices.close', '>', 0)))
            ->orderByDesc('trading_date')
            ->orderByRaw("CASE WHEN source_key = 'eodhd_eod' THEN 0 WHEN source_key = 'yahoo_daily' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->get(['id', 'trading_date', 'close', 'adjusted_close', 'source_key', 'source_name', 'raw_payload', 'updated_at',
                ...($central ? ['fetched_at'] : [])])
            ->filter(fn (StockHoldingDailyPrice $price): bool => is_finite((float) $price->close) && (float) $price->close > 0
                && $this->eligibleDate($holding, $price, $timezone, $today));

        $events = $this->comparison->events($records, $timezone);
        $result['ledger_review_dates'] = array_values(array_filter(array_keys($events),
            fn (string $date): bool => $date >= $startedOn && $date <= $today->toDateString() && array_key_exists('split_factor', $events[$date])));
        sort($result['ledger_review_dates']);
        $recordsByDay = $records->groupBy(fn (StockHoldingDailyPrice $price): string => $price->trading_date->toDateString());
        $dailyPrices = $records
            ->unique(fn (StockHoldingDailyPrice $price): string => $price->trading_date->toDateString())
            ->keyBy(fn (StockHoldingDailyPrice $price): string => $price->trading_date->toDateString());

        for ($day = $firstDate->copy(); $day->lte($today); $day->addDay()) {
            if (! $this->calendar->coversDate($holding, $day)) {
                $result['calendar_complete'] = false;

                continue;
            }

            $date = $day->toDateString();
            if ($this->calendar->isTradingDate($holding, $day) === true
                && ($day->lt($today) || $this->calendar->sessionHasSettled($holding, $day))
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
            $previousRecords = $previousDate === null ? null : $recordsByDay->get($previousDate);
            $previous = $previousRecords?->firstWhere('source_key', $price->source_key) ?? $previousRecords?->first();
            $comparison = $this->comparison->compare($price, $previous, $previousDate, $events);

            if ($comparison['comparison_status'] === 'source_mismatch' || $comparison['comparison_status'] === 'unsupported_source') {
                foreach ($recordsByDay->get($date) as $candidate) {
                    $reference = $previousRecords?->firstWhere('source_key', $candidate->source_key);
                    $candidateComparison = $this->comparison->compare($candidate, $reference, $previousDate, $events);
                    if ($candidateComparison['change_percent'] !== null) {
                        $price = $candidate;
                        $previous = $reference;
                        $comparison = $candidateComparison;

                        break;
                    }
                }
            }
            $result['prices'][] = [
                'trading_date' => $date,
                'close' => $price->close,
                'source_key' => $price->source_key,
                'source_markers' => MarketDataProvenance::forRecord($price),
                'previous_trading_date' => $previousDate,
                'previous_close' => $previous?->close,
                'previous_source_key' => $previous?->source_key,
                'previous_source_markers' => MarketDataProvenance::forRecord($previous),
                'close_status' => $this->calendar->sessionClose($holding, $day) !== null && $this->comparison->fetchedAt($price) !== null
                    ? 'stored_after_session' : 'stored_historical',
                ...$comparison,
            ];
        }

        return $result;
    }

    private function eligibleDate(StockHolding $holding, StockHoldingDailyPrice $price, string $timezone, Carbon $today): bool
    {
        $day = Carbon::parse($price->trading_date->toDateString(), $timezone);
        $trading = $this->calendar->isTradingDate($holding, $day);
        if ($trading === false) {
            return false;
        }

        $close = $this->calendar->sessionClose($holding, $day);
        $fetchedAt = $this->comparison->fetchedAt($price);
        if ($close !== null && $fetchedAt !== null && $fetchedAt->lt($close)) {
            return false;
        }

        if ($day->gte($today)) {
            return in_array($price->source_key, ['eodhd_eod', 'yahoo_daily'], true)
                && $fetchedAt !== null && $this->calendar->sessionHasSettled($holding, $day);
        }

        return true;
    }
}
