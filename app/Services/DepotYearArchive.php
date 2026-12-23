<?php

namespace App\Services;

use App\Models\Depot;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

class DepotYearArchive
{
    public const Table = 'depot_year_closings';

    public const FirstClosingYear = 2026;

    public function __construct(private readonly DepotYearValuation $valuation) {}

    /** @return list<array<string, mixed>> */
    public function years(Depot $depot): array
    {
        $todayYear = DepotYearValuation::currentYear();
        $startsOn = $this->startsOn($depot);
        $stored = $this->rows($depot)->orderByDesc('revision')->get(['year', 'revision', 'partial'])->groupBy('year');
        $firstYear = min($startsOn->year, $todayYear, (int) ($stored->keys()->min() ?? $todayYear));
        $years = [];
        for ($year = $todayYear; $year >= $firstYear; $year--) {
            $latest = $stored->get($year)?->first();
            $years[] = [
                'year' => $year,
                'status' => $year === $todayYear ? 'current' : $this->status($latest),
                'retroactive' => $year < self::FirstClosingYear,
                'partial' => $latest === null
                    ? $startsOn->year === $year && $startsOn->gt(DepotYearValuation::startOfYear($year))
                    : (bool) $latest->partial,
                'latest_revision' => $latest !== null && $latest->revision > 0 ? (int) $latest->revision : null,
            ];
        }

        return $years;
    }

    /** @return array<string, mixed> */
    public function detail(Depot $depot, int $year): array
    {
        $this->ensureClosedYear($depot, $year);
        $entries = $this->rows($depot, $year)->orderByDesc('revision')->get();
        $latest = $entries->first();
        $proposal = $entries->firstWhere('revision', 0);

        return [
            'year' => $year, 'status' => $this->status($latest),
            'retroactive' => $year < self::FirstClosingYear,
            'partial' => $latest === null
                ? $this->startsOn($depot)->gt(DepotYearValuation::startOfYear($year))
                : (bool) $latest->partial,
            'revisions' => $entries->filter(fn (stdClass $row): bool => $row->revision > 0)->map(fn (stdClass $row): array => [
                'revision' => (int) $row->revision, 'reason' => $row->reason, 'approved_by' => $row->approver_name,
                'approved_at' => Carbon::parse($row->approved_at, 'UTC')->toIso8601String(),
                'snapshot' => $this->snapshot($row),
            ])->values()->all(),
            'proposal' => $proposal === null ? null : [
                'id' => (int) $proposal->id, 'reason' => $proposal->reason,
                'created_at' => Carbon::parse($proposal->created_at, 'UTC')->toIso8601String(),
                'snapshot' => $this->snapshot($proposal),
            ],
            'review_suggested' => $proposal !== null && $latest->revision > 0,
        ];
    }

    public function prepare(Depot $depot, int $year, ?string $reason = null, bool $automatic = false): void
    {
        $this->ensureClosedYear($depot, $year);

        DB::transaction(function () use ($depot, $year, $reason, $automatic): void {
            $locked = Depot::query()->lockForUpdate()->findOrFail($depot->id);
            $latest = $this->latestApproved($locked, $year);
            $existing = $this->rows($locked, $year)->where('revision', 0)->first();
            abort_if(! $automatic && $latest !== null && blank($reason), 422, 'Bitte begründen, warum der Abschluss korrigiert werden soll.');

            $snapshot = $this->build($locked, $year);
            if ($latest !== null && $this->encode($this->snapshot($latest)) === $this->encode($snapshot)) {
                if ($existing !== null) {
                    $this->rows($locked, $year)->where('id', $existing->id)->delete();
                }

                return;
            }

            $proposalReason = $reason ?? $existing?->reason;
            if ($proposalReason === null && $latest !== null) {
                $proposalReason = 'Automatische Prüfung: Stichtagskurse, Buchungen oder Vorjahresstand haben sich geändert.';
            }

            if ($existing !== null && $this->encode($this->snapshot($existing)) === $this->encode($snapshot) && $existing->reason === $proposalReason) {
                return;
            }

            $this->rows($locked, $year)->where('revision', 0)->delete();
            DB::table(self::Table)->insert([
                'depot_id' => $locked->id, 'year' => $year, 'revision' => 0,
                'snapshot' => $this->encode($snapshot), 'partial' => $snapshot['partial'],
                'reason' => $proposalReason, 'created_at' => now('UTC'),
            ]);
        }, attempts: 3);
    }

    public function approve(Depot $depot, int $year, int $proposalId, User $approver): void
    {
        $this->ensureClosedYear($depot, $year);

        DB::transaction(function () use ($depot, $year, $proposalId, $approver): void {
            $locked = Depot::query()->lockForUpdate()->findOrFail($depot->id);
            $proposal = $this->rows($locked, $year)->where('revision', 0)->where('id', $proposalId)->first();
            abort_if($proposal === null, 409, 'Dieser Vorschlag ist nicht mehr aktuell. Bitte die Ansicht neu laden.');
            $snapshot = $this->snapshot($proposal);
            abort_if($snapshot['issues'] !== [] || $snapshot['opening']['value'] === null || $snapshot['closing']['value'] === null,
                422, 'Offene Datenlücken müssen vor der Freigabe geklärt werden.');
            abort_if($this->encode($snapshot) !== $this->encode($this->build($locked, $year)),
                409, 'Buchungen, Bewertungsdaten oder Vorjahresabschluss wurden geändert. Bitte den Vorschlag neu erstellen.');

            $latest = $this->latestApproved($locked, $year);
            $this->rows($locked, $year)->where('id', $proposalId)->where('revision', 0)->update([
                'revision' => ($latest?->revision ?? 0) + 1,
                'approved_at' => now('UTC'), 'approved_by' => $approver->id,
                'approver_name' => $approver->name,
            ]);
        }, attempts: 3);
    }

    /** @return array{value: ?float, sources: list<string>, status: string, positions: list<array<string, mixed>>}|null */
    public function currentOpening(Depot $depot, int $year): ?array
    {
        if ($year <= self::FirstClosingYear) {
            return null;
        }
        $approved = $this->latestApproved($depot, $year - 1);
        $proposal = $approved === null ? $this->rows($depot, $year - 1)->where('revision', 0)->first() : null;
        $entry = $approved ?? $proposal;
        if ($entry === null) {
            $start = DepotYearValuation::startOfYear($year);
            if ($this->startsOn($depot)->gte($start)) {
                $first = $depot->transactions()->orderBy('booked_at')->orderBy('id')->first(['type', 'currency', 'balance_after', 'cash_delta']);
                $value = match (true) {
                    $first?->type === 'opening_balance' && $first->currency === 'EUR' => 0.0,
                    $first?->currency === 'EUR' && $first->balance_after !== null && $first->cash_delta !== null => (float) $first->balance_after - (float) $first->cash_delta,
                    $first === null => (float) $depot->account_balance,
                    default => null,
                };

                return ['value' => $value, 'sources' => [], 'status' => $value === null ? 'pending' : 'opening', 'positions' => []];
            }

            return ['value' => null, 'sources' => [], 'status' => 'pending', 'positions' => []];
        }

        $snapshot = $this->snapshot($entry);
        $closing = $snapshot['closing'];
        $value = $closing['value'];
        if ($approved === null && collect($snapshot['issues'])->contains(fn (array $issue): bool => $issue['code'] === 'ledger_currency')) {
            $value = null;
        }

        return [
            'value' => $value === null ? null : (float) $value,
            'sources' => $value === null ? [] : $closing['source_markers'],
            'status' => $value === null ? 'pending' : ($approved === null ? 'provisional' : 'approved'),
            'positions' => $value === null ? [] : $closing['positions'],
        ];
    }

    /** @return list<int> */
    public function scheduledYears(Depot $depot, ?int $year, bool $backfill = false): array
    {
        $first = $this->startsOn($depot)->year;
        $previousYear = DepotYearValuation::currentYear() - 1;
        if ($year !== null) {
            return $year < $first || $year > $previousYear ? [] : [$year];
        }

        $firstAutomatic = $backfill ? $first : max($first, self::FirstClosingYear);
        $regularYears = $previousYear >= $firstAutomatic ? range($firstAutomatic, $previousYear) : [];

        return $this->rows($depot)->where('year', '<=', $previousYear)->distinct()->pluck('year')
            ->merge($regularYears)
            ->map(fn ($value): int => (int) $value)->unique()->sort()->values()->all();
    }

    /** @return array<string, mixed> */
    private function build(Depot $depot, int $year): array
    {
        $previous = $this->latestApproved($depot, $year - 1);

        return $this->valuation->snapshot($depot, $year, $previous === null ? null : $this->snapshot($previous)['closing']);
    }

    private function ensureClosedYear(Depot $depot, int $year): void
    {
        abort_if($year >= DepotYearValuation::currentYear()
            || ($year < $this->startsOn($depot)->year && ! $this->rows($depot, $year)->exists()), 404);
    }

    private function startsOn(Depot $depot): Carbon
    {
        $first = $depot->transactions()->orderBy('booked_at')->orderBy('id')->first(['booked_at']);

        return $this->valuation->beginsOn($depot, $first?->booked_at);
    }

    private function rows(Depot $depot, ?int $year = null): Builder
    {
        return DB::table(self::Table)->where('depot_id', $depot->id)->when($year !== null, fn (Builder $query) => $query->where('year', $year));
    }

    private function latestApproved(Depot $depot, int $year): ?stdClass
    {
        return $this->rows($depot, $year)->where('revision', '>', 0)->orderByDesc('revision')->first();
    }

    private function status(?stdClass $latest): string
    {
        return $latest === null ? 'available' : ($latest->revision > 0 ? 'closed' : 'pending');
    }

    /** @return array<string, mixed> */
    private function snapshot(stdClass $entry): array
    {
        return json_decode($entry->snapshot, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $snapshot */
    private function encode(array $snapshot): string
    {
        return json_encode($this->normalise($snapshot), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param array<array-key, mixed> $value @return array<array-key, mixed> */
    private function normalise(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($entry) => is_array($entry) ? $this->normalise($entry) : $entry, $value);
    }
}
