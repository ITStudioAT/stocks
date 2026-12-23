<?php

namespace App\Console\Commands;

use App\Services\BitstampClient;
use App\Services\BitstampException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bitstamp:check')]
#[Description('Check read-only Bitstamp access to both configured accounts without displaying balances')]
class CheckBitstampConnection extends Command
{
    public function handle(BitstampClient $client): int
    {
        $status = self::SUCCESS;

        foreach (['main' => 'Main account', 'sub' => 'Sub-account'] as $account => $label) {
            try {
                $client->balances($account);
                $this->info("{$label}: balance request successful.");
            } catch (BitstampException $exception) {
                $this->error("{$label}: {$exception->getMessage()}");
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
