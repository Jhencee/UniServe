<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Http\Controllers\PersonnelAssignmentController;

class MonitorArtaDeadlines extends Command
{
    protected $signature = 'arta:monitor';
    protected $description = 'Monitor ARTA timing and persist staff notifications';
    public function handle(PersonnelAssignmentController $controller): int
    {
        try {
            $result=$controller->monitorDeadlines();
            $this->info('Monitored '.$result['checked'].' transactions; '.$result['events'].' notifications created.');
            if($result['failed']){$this->error($result['failed'].' transactions could not be monitored; retry on the next run.');return self::FAILURE;}
            return self::SUCCESS;
        } catch (\Throwable $e) { report($e); $this->error('ARTA monitoring failed; retry on the next run.'); return self::FAILURE; }
    }
}
