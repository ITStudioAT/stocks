<?php

namespace App\Console\Commands;

use App\Models\Depot;
use App\Services\DepotYearArchive;
use App\Services\DepotYearValuation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('depot:prepare-year-archive {--year= : Prepare only this completed calendar year} {--backfill : Reconstruct all available completed years}')]
#[Description('Prepare or check depot year archive drafts without approving them')]
class PrepareDepotYearArchive extends Command
{
    public function handle(DepotYearArchive $archive): int
    {
        $year = $this->option('year');
        $backfill = (bool) $this->option('backfill');
        if ($year !== null && $backfill) {
            $this->error('Bitte entweder --year oder --backfill verwenden.');

            return self::INVALID;
        }
        if ($year !== null && (! preg_match('/^[1-9]\d{3}$/D', $year) || (int) $year >= DepotYearValuation::currentYear())) {
            $this->error('Nur abgeschlossene Kalenderjahre können vorbereitet werden.');

            return self::INVALID;
        }

        $count = 0;
        foreach (Depot::query()->lazyById() as $depot) {
            foreach ($archive->scheduledYears($depot, $year === null ? null : (int) $year, $backfill) as $archiveYear) {
                $archive->prepare($depot, $archiveYear, automatic: true);
                $count++;
            }
        }
        $this->info("Jahresarchiv: {$count} Depotjahre geprüft; keine automatische Freigabe.");

        return self::SUCCESS;
    }
}
