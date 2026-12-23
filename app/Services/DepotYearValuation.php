<?php

namespace App\Services;

use App\Models\Depot;
use App\Models\DepotTransaction;
use App\Models\StockHolding;
use App\Models\StockHoldingDailyPrice;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as BaseCollection;

class DepotYearValuation
{
    public const Timezone = 'Europe/Vienna';

    public function __construct(
        private readonly DepotHoldingTradingCalendar $calendar,
        private readonly DepotHoldingPriceComparison $priceComparison,
    ) {}

    public static function currentYear(): int
    {
        return now(self::Timezone)->year;
    }

    public static function startOfYear(int $year): Carbon
    {
        return Carbon::create($year, 1, 1, 0, 0, 0, self::Timezone);
    }

    public function beginsOn(Depot $depot, ?Carbon $firstBooking): Carbon
    {
        $created = ($depot->created_at ?? $firstBooking ?? now(self::Timezone))->copy()->setTimezone(self::Timezone);

        return $firstBooking === null ? $created->startOfDay() : $created->min($firstBooking)->copy()->setTimezone(self::Timezone)->startOfDay();
    }

    /** @param array<string, mixed>|null $previousClosing @return array<string, mixed> */
    public function snapshot(Depot $depot, int $year, ?array $previousClosing): array
    {
        $start = self::startOfYear($year);
        $end = self::startOfYear($year + 1);
        $ledger = $this->ledger($depot, $end);
        $beginsOn = $this->beginsOn($depot, $ledger->first()?->booked_at);
        $partial = $beginsOn->gt($start);
        $issues = [];
        $holdings = StockHolding::query()->whereKey($ledger->pluck('stock_holding_id')->filter()->unique()->all())->get()->keyBy('id');
        $prices = $this->dailyPrices($holdings, $start, $end);
        $initialCash = $this->initialCash($depot, $ledger, $end);
        $openingCutoff = $partial ? $beginsOn : $start;
        $opening = $this->point($openingCutoff, $ledger, $holdings, $prices, $initialCash, $issues, 'opening');

        if ($previousClosing !== null) {
            if ($opening['value'] !== null && $this->valuationBasis($opening) !== $this->valuationBasis($previousClosing)) {
                $issues[] = ['code' => 'previous_year_review', 'message' => 'Der geprüfte Schlussstand des Vorjahres weicht von den heutigen Stichtagsdaten ab. Bitte zuerst das Vorjahr prüfen.'];
            } elseif ($opening['value'] === null) {
                $issues = array_values(array_filter($issues, fn (array $issue): bool => ! str_starts_with($issue['code'], 'opening_')));
            }
            $opening = $previousClosing;
        }

        $closing = $this->point($end, $ledger, $holdings, $prices, $initialCash, $issues, 'closing');
        $transactions = $ledger->filter(fn (DepotTransaction $entry): bool => $entry->booked_at->gte($start));
        if ($transactions->contains(fn (DepotTransaction $entry): bool => $entry->currency !== 'EUR')) {
            $issues[] = ['code' => 'ledger_currency', 'message' => 'Mindestens eine Buchung ist nicht in EUR erfasst. Eine belegte Umrechnung fehlt.'];
        }
        $flows = $this->flows($transactions);
        [$amount, $percent] = $this->result($opening['value'], $closing['value'], $flows);
        $months = [];
        for ($boundary = $start->copy()->addMonth(); $boundary->lte($end); $boundary->addMonth()) {
            $monthIssues = [];
            $point = $boundary->equalTo($end) ? $closing : $this->point($boundary, $ledger, $holdings, $prices, $initialCash, $monthIssues, 'month');
            $months[] = ['date' => $point['date'], 'value' => $boundary->lte($beginsOn) ? null : $point['value']];
        }

        return [
            'opening' => $opening,
            'closing' => $closing,
            'result_amount' => $issues === [] ? $amount : null,
            'result_percent' => $issues === [] ? $percent : null,
            'flows' => $flows,
            'months' => $months,
            'transactions' => $transactions->map(fn (DepotTransaction $entry): array => [
                'id' => $entry->id, 'date' => $entry->booked_at->toIso8601String(), 'type' => $entry->type,
                'symbol' => $holdings->get($entry->stock_holding_id)?->symbol,
                'pieces' => $entry->pieces, 'amount' => $entry->total_amount, 'cash_delta' => $entry->cash_delta,
                'currency' => $entry->currency, 'unit_price' => $entry->unit_price,
            ])->values()->all(),
            'issues' => $issues,
            'partial' => $partial,
            'retroactive' => $year < DepotYearArchive::FirstClosingYear,
            'method' => 'GKStocks v1: Schlusswert minus Startwert, Nettozuflüsse und Brokerbonus. Prozent bezogen auf Startwert zuzüglich Nettozuflüsse (nur bei positivem Vergleichskapital).',
        ];
    }

    /** @return Collection<int, DepotTransaction> */
    private function ledger(Depot $depot, Carbon $end): Collection
    {
        return $depot->transactions()->where('booked_at', '<', $end)->orderBy('booked_at')->orderBy('id')
            ->get(['id', 'stock_holding_id', 'type', 'pieces', 'total_amount', 'unit_price', 'currency', 'cash_delta', 'balance_after', 'booked_at']);
    }

    /** @param Collection<int, DepotTransaction> $ledger */
    private function initialCash(Depot $depot, Collection $ledger, Carbon $end): ?BigDecimal
    {
        $first = $ledger->first();
        if ($first?->type === 'opening_balance') {
            return BigDecimal::zero();
        }
        if ($first !== null) {
            return $first->balance_after === null || $first->cash_delta === null
                ? null
                : BigDecimal::of($first->balance_after)->minus($first->cash_delta);
        }
        if ($depot->updated_at?->lt($end) && ! $depot->transactions()->exists()) {
            return BigDecimal::of($depot->account_balance);
        }

        return null;
    }

    /**
     * @param  Collection<int, StockHolding>  $holdings
     * @return BaseCollection<string, BaseCollection<int, StockHoldingDailyPrice>>
     */
    private function dailyPrices(Collection $holdings, Carbon $start, Carbon $end): BaseCollection
    {
        if ($holdings->isEmpty()) {
            return collect();
        }

        $central = MarketPriceStore::enabled();

        return StockHoldingDailyPrice::query()->whereIn('stock_holding_id', $holdings->keys())
            ->where('currency', 'EUR')->where('close', '>', 0)
            ->whereBetween('trading_date', [$start->copy()->subDays(14)->toDateString(), $end->toDateString()])
            ->where(fn ($query) => $query->whereNull('raw_payload->quarantined')->orWhere('raw_payload->quarantined', false))
            ->when($central, fn ($query) => $query->where('adjustment_basis', 'unadjusted')->where('record_kind', 'bar')
                ->whereIn('price_type', ['ohlc', 'historical_eod', 'official_close']))
            ->when(! $central, fn ($query) => $query->where(fn ($source) => $source->where('source_key', 'eodhd_eod')
                ->orWhere('raw_payload->adjustment_basis', 'unadjusted')))
            ->orderByRaw("CASE WHEN source_key = 'eodhd_eod' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get(['id', 'stock_holding_id', 'trading_date', 'close', 'source_key', 'source_name', 'updated_at', ...($central ? ['fetched_at'] : [])])
            ->groupBy(fn (StockHoldingDailyPrice $price): string => $price->stock_holding_id.'|'.$price->trading_date->toDateString());
    }

    /**
     * @param  Collection<int, DepotTransaction>  $ledger
     * @param  Collection<int, StockHolding>  $holdings
     * @param  BaseCollection<string, BaseCollection<int, StockHoldingDailyPrice>>  $prices
     * @param  list<array{code: string, message: string}>  $issues
     * @return array<string, mixed>
     */
    private function point(Carbon $boundary, Collection $ledger, Collection $holdings, BaseCollection $prices, ?BigDecimal $initialCash, array &$issues, string $kind): array
    {
        $date = $boundary->copy()->subDay();
        $cash = $initialCash;
        $quantities = [];
        foreach ($ledger->takeWhile(fn (DepotTransaction $entry): bool => $entry->booked_at->lt($boundary)) as $entry) {
            $cash = $entry->currency === 'EUR' && $entry->cash_delta !== null ? $cash?->plus($entry->cash_delta) : null;
            if (in_array($entry->type, DepotTransaction::StockTypes, true) && $entry->stock_holding_id !== null) {
                $pieces = BigDecimal::of($entry->pieces ?? '0');
                $id = $entry->stock_holding_id;
                $current = $quantities[$id] ?? BigDecimal::zero();
                $quantities[$id] = $entry->type === 'buy' ? $current->plus($pieces) : $current->minus($pieces);
            }
        }
        if ($cash === null) {
            $issues[] = ['code' => $kind.'_cash', 'message' => "Kontostand am {$date->format('d.m.Y')} ist nicht aus EUR-Buchungen oder einem belegten Eröffnungsstand ableitbar."];
        }

        $value = $cash;
        $positions = [];
        $sources = [];
        foreach ($quantities as $id => $quantity) {
            if ($quantity->isZero()) {
                continue;
            }
            $holding = $holdings->get($id);
            $session = $holding === null ? null : $this->lastSession($holding, $boundary);
            $closeAt = $session === null ? null : $this->calendar->sessionClose($holding, $session);
            $quote = $session === null ? null : $prices->get($id.'|'.$session->toDateString())?->first(
                function (StockHoldingDailyPrice $price) use ($closeAt): bool {
                    $fetchedAt = $this->priceComparison->fetchedAt($price);

                    return $fetchedAt === null || $closeAt === null || $fetchedAt->gte($closeAt);
                },
            );
            $fetchedAt = $quote === null ? null : $this->priceComparison->fetchedAt($quote);
            $name = $holding?->name ?: ($holding?->symbol ?? "Position {$id}");
            $price = $holding?->currency === 'EUR' && $quantity->isPositive() ? $quote?->close : null;
            if ($price === null) {
                $issues[] = [
                    'code' => $kind.'_price',
                    'message' => "{$name}: Kein belegter EUR-Schlusskurs für die Bewertung am {$date->format('d.m.Y')}."
                        .($session === null ? ' Handelskalender nicht verifiziert.' : " Erwarteter Handelstag: {$session->format('d.m.Y')}."),
                ];
                $value = null;
            } else {
                $value = $value?->plus($quantity->multipliedBy($price));
                $sources = MarketDataProvenance::merge($sources, MarketDataProvenance::forRecord($quote));
            }
            $positions[] = [
                'holding_id' => $id, 'name' => $name, 'symbol' => $holding?->symbol, 'currency' => $holding?->currency,
                'pieces' => (string) $quantity->toScale(8), 'price' => $price,
                'price_at' => $price === null ? null : $session->toDateString(),
                'fetched_at' => $price === null ? null : $fetchedAt?->toIso8601String(),
                'source_markers' => $price === null ? [] : MarketDataProvenance::forRecord($quote),
                'source_name' => $price === null ? null : $quote->source_name,
            ];
        }

        return ['date' => $date->toDateString(), 'cash' => $this->money($cash), 'value' => $this->money($value), 'positions' => $positions, 'source_markers' => $sources];
    }

    private function lastSession(StockHolding $holding, Carbon $boundary): ?Carbon
    {
        $timezone = $this->calendar->timezone($holding);
        if ($timezone === null) {
            return null;
        }
        $day = $boundary->copy()->subSecond()->setTimezone($timezone)->startOfDay();
        if ($this->calendar->isTradingDate($holding, $day) === true) {
            $close = $this->calendar->sessionClose($holding, $day);
            if ($close?->lt($boundary) ?? ! $day->isSameDay($boundary->copy()->setTimezone($timezone))) {
                return $day;
            }
        }

        return $this->calendar->previousDay($holding, $day);
    }

    /** @param array<string, mixed> $point @return array<string, mixed> */
    private function valuationBasis(array $point): array
    {
        return [
            'cash' => $point['cash'], 'value' => $point['value'],
            'positions' => collect($point['positions'])->sortBy('holding_id')->map(fn (array $position): array => [
                $position['holding_id'], $position['pieces'], $position['price'], $position['currency'],
            ])->values()->all(),
        ];
    }

    /** @param BaseCollection<int, DepotTransaction> $transactions @return array<string, string> */
    private function flows(BaseCollection $transactions): array
    {
        $totals = [];
        foreach ($transactions as $entry) {
            if ($entry->currency === 'EUR' && $entry->cash_delta !== null) {
                $totals[$entry->type] = ($totals[$entry->type] ?? BigDecimal::zero())->plus($entry->cash_delta);
            }
        }
        $deposits = ($totals['deposit'] ?? BigDecimal::zero())->plus($totals['opening_balance'] ?? '0');
        $withdrawals = $totals['withdrawal'] ?? BigDecimal::zero();
        $sums = ['deposits' => $deposits, 'withdrawals' => $withdrawals->abs(), 'net' => $deposits->plus($withdrawals),
            'dividends' => $totals['dividend'] ?? null, 'interest' => $totals['interest'] ?? null,
            'fees' => ($totals['fee'] ?? BigDecimal::zero())->abs(), 'taxes' => ($totals['tax'] ?? BigDecimal::zero())->abs(),
            'broker_bonus' => $totals['broker_bonus'] ?? null];

        return array_map(fn (?BigDecimal $sum): string => $this->money($sum ?? BigDecimal::zero()), $sums);
    }

    /** @param array<string, string> $flows @return array{?string, ?string} */
    private function result(?string $opening, ?string $closing, array $flows): array
    {
        if ($opening === null || $closing === null) {
            return [null, null];
        }
        $capital = BigDecimal::of($opening)->plus($flows['net']);
        $amount = BigDecimal::of($closing)->minus($capital)->minus($flows['broker_bonus']);

        return [$this->money($amount), $capital->isPositive() ? (string) $amount->multipliedBy(100)->dividedBy($capital, 2, RoundingMode::HalfUp) : null];
    }

    private function money(?BigDecimal $value): ?string
    {
        return $value === null ? null : (string) $value->toScale(2, RoundingMode::HalfUp);
    }
}
