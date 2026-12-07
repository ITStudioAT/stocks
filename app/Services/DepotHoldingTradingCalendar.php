<?php

namespace App\Services;

use App\Models\StockHolding;
use Illuminate\Support\Carbon;

/**
 * Session dates for the depot history are independent of free quote-provider support.
 * Never infer a session for an unsupported MIC or an unverified calendar year.
 */
class DepotHoldingTradingCalendar
{
    public function __construct(private FreeTradingCalendar $calendar) {}

    public function timezone(StockHolding $holding): ?string
    {
        $key = $this->key($holding);

        return match ($key) {
            'US' => 'America/New_York',
            'XETRA', 'XFRA' => 'Europe/Berlin',
            default => config('services.market_data.depot_calendars.'.$key.'.timezone'),
        };
    }

    public function coversDate(StockHolding $holding, Carbon $day): bool
    {
        $key = $this->key($holding);
        $timezone = $this->timezone($holding);
        if ($timezone === null) {
            return false;
        }

        if (in_array($key, ['US', 'XETRA', 'XFRA'], true)) {
            return $this->calendar->coversDateInTimezone($timezone, $day);
        }

        $year = $day->copy()->setTimezone($timezone)->year;

        return is_array(config('services.market_data.depot_calendars.'.$key.'.holidays.'.$year));
    }

    public function isTradingDate(StockHolding $holding, Carbon $day): ?bool
    {
        if (! $this->coversDate($holding, $day)) {
            return null;
        }

        $key = $this->key($holding);
        $timezone = $this->timezone($holding);
        $day = $day->copy()->setTimezone($timezone)->startOfDay();
        if (in_array($key, ['US', 'XETRA', 'XFRA'], true)) {
            if ($key === 'XFRA' && $this->closedByOverride($key, $day)) {
                return false;
            }

            return $this->calendar->sessionInTimezone($timezone, $day) !== null;
        }

        $holidays = config('services.market_data.depot_calendars.'.$key.'.holidays.'.$day->year);

        return ! $day->isWeekend() && ! in_array($day->format('m-d'), $holidays, true)
            && ! $this->closedByOverride($key, $day);
    }

    public function previousDay(StockHolding $holding, Carbon $reference): ?Carbon
    {
        $timezone = $this->timezone($holding);
        if ($timezone === null || ! $this->coversDate($holding, $reference)) {
            return null;
        }

        $day = $reference->copy()->setTimezone($timezone)->startOfDay()->subDay();
        while (($trading = $this->isTradingDate($holding, $day)) !== null) {
            if ($trading) {
                return $day;
            }

            $day->subDay();
        }

        return null;
    }

    public function sessionClose(StockHolding $holding, Carbon $day): ?Carbon
    {
        if ($this->isTradingDate($holding, $day) !== true) {
            return null;
        }

        $key = $this->key($holding);
        $timezone = $this->timezone($holding);
        $day = $day->copy()->setTimezone($timezone)->startOfDay();
        if (in_array($key, ['US', 'XETRA'], true)) {
            return $this->calendar->sessionInTimezone($timezone, $day)['close'] ?? null;
        }

        // Frankfurt has different hours from Xetra. Other exchanges may have
        // instrument-specific auction times: do not infer a same-day closing time.
        if ($key === 'XFRA') {
            $overrides = config('services.market_data.session_overrides.XFRA', []);

            return $day->setTimeFromTimeString($overrides[$day->toDateString()] ?? '22:00')->utc();
        }

        $overrides = config('services.market_data.session_overrides.'.$key, []);
        $close = $overrides[$day->toDateString()] ?? null;

        return is_string($close) ? $day->setTimeFromTimeString($close)->utc() : null;
    }

    public function sessionHasSettled(StockHolding $holding, Carbon $day): bool
    {
        $close = $this->sessionClose($holding, $day);

        return $close !== null && $close->copy()->addMinutes(30)->lte(now());
    }

    private function closedByOverride(string $key, Carbon $day): bool
    {
        $overrides = config('services.market_data.session_overrides.'.$key, []);
        $date = $day->toDateString();

        return array_key_exists($date, $overrides) && $overrides[$date] === null;
    }

    private function key(StockHolding $holding): string
    {
        $mic = strtoupper(trim((string) $holding->mic_code));
        $exchange = strtoupper(trim((string) $holding->exchange));
        if (in_array($mic, IntradayMarketIdentity::XetraMics, true) || ($mic === '' && $exchange === 'XETRA')) {
            return 'XETRA';
        }

        if ($mic === 'XFRA' || ($mic === '' && in_array($exchange, ['F', 'FRANKFURT'], true))) {
            return 'XFRA';
        }

        if (in_array($mic, ['XNYS', 'XNAS', 'XNGS', 'XNMS', 'XNCM', 'ARCX', 'XASE', 'BATS'], true)
            || ($mic === '' && in_array($exchange, ['US', 'NYSE', 'NASDAQ', 'NYSE ARCA', 'NYSEARCA'], true))) {
            return 'US';
        }

        return $mic;
    }
}
