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
        private FreeTradingCalendar $calendar,
    ) {}

    /**
     * @return array{started_on: ?string, currency: ?string, prices: list<array{
     *     trading_date: string, close: string, change_percent: ?float, source_markers: list<string>
     * }>}
     */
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
        $startedOn = ($lots[0]['booked_at'] ?? null)?->toDateString();
        $result = ['started_on' => $startedOn, 'currency' => $holding->currency, 'prices' => []];

        if ($startedOn === null || blank($holding->currency)) {
            return $result;
        }

        $timezone = $this->calendar->timezone($holding) ?? config('app.timezone');
        $firstDate = Carbon::parse($startedOn, $timezone);
        $referenceDate = $this->previousDate($holding, $firstDate);
        $dailyPrices = $holding->dailyPrices()
            ->where('currency', $holding->currency)
            ->whereBetween('trading_date', [$referenceDate, now($timezone)->toDateString()])
            ->where('close', '>', 0)
            ->where(fn ($query) => $query->whereNull('raw_payload->quarantined')->orWhere('raw_payload->quarantined', false))
            ->when(MarketPriceStore::enabled(), fn ($query) => $query
                ->where('adjustment_basis', 'unadjusted')
                ->whereNotIn('price_type', ['indicative', 'nav']))
            ->orderByDesc('trading_date')
            ->orderByDesc('id')
            ->get(['id', 'trading_date', 'close', 'source_key', 'source_name'])
            ->unique(fn (StockHoldingDailyPrice $price): string => $price->trading_date->toDateString())
            ->keyBy(fn (StockHoldingDailyPrice $price): string => $price->trading_date->toDateString());

        foreach ($dailyPrices as $date => $price) {
            if ($date < $startedOn) {
                continue;
            }

            $previous = $dailyPrices->get($this->previousDate($holding, Carbon::parse($date, $timezone)));
            $result['prices'][] = [
                'trading_date' => $date,
                'close' => $price->close,
                'change_percent' => $previous === null
                    ? null
                    : round(((float) $price->close / (float) $previous->close - 1) * 100, 2),
                'source_markers' => MarketDataProvenance::forRecord($price),
            ];
        }

        return $result;
    }

    private function previousDate(StockHolding $holding, Carbon $date): string
    {
        return ($this->calendar->previousDay($holding, $date) ?? $date->copy()->subWeekday())->toDateString();
    }
}
