<?php

namespace App\Console\Commands;

use App\Services\DeviceTrust\LegacyMigrationService;
use Illuminate\Console\Command;

final class FreezeLegacyDeviceTrust extends Command
{
    protected $signature = 'device-trust:freeze-legacy {account : Allowlisted test account ID}';
    protected $description = 'Freeze the existing active canonical SmartRoute bindings for one pilot account';

    public function handle(LegacyMigrationService $migration): int
    {
        $id = (string)$this->argument('account');
        if (!ctype_digit($id) || !LegacyMigrationService::enabledFor((int)$id)) {
            $this->error('Select an enabled pilot account.');
            return 1;
        }
        $this->info('Frozen canonical bindings: ' . $migration->freeze((int)$id));
        return 0;
    }
}
