<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrEtlStatus extends Command
{
    protected $signature = 'hr:etl:status';
    protected $description = 'Show last ETL run status and counts';

    public function handle(): int
    {
        $events = DB::table('raw_b24_events')->count();
        $deals = DB::table('raw_b24_deal')->count();
        $stages = DB::table('raw_b24_stage')->count();
        $uf = DB::table('raw_b24_uf')->count();

        $this->info("raw_b24_events: {$events}");
        $this->info("raw_b24_deal:   {$deals}");
        $this->info("raw_b24_stage:  {$stages}");
        $this->info("raw_b24_uf:     {$uf}");

        return self::SUCCESS;
    }
}


