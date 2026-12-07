<?php

namespace App\Console\Commands;

use App\Services\DeviceTrust\DeviceSourceRiskService;
use Illuminate\Console\Command;

final class PruneDeviceSourceActivity extends Command
{
    protected $signature = 'device-trust:prune-source-activity';
    protected $description = 'Expire short-lived device-source samples and reviewed risk history';

    public function handle(DeviceSourceRiskService $service): int
    {
        $service->prune();
        return 0;
    }
}
