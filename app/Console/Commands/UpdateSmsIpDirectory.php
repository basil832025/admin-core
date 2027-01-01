<?php

namespace App\Console\Commands;

use App\Services\Sms\SmsIpDirectory;
use Illuminate\Console\Command;

class UpdateSmsIpDirectory extends Command
{
    protected $signature = 'sms:update-ip-directory';
    protected $description = 'Update the local IPv4/IPv6 country and network directory';

    public function handle(SmsIpDirectory $directory): int
    {
        $directory->update();
        $this->info('IPtoASN directory updated.');

        return self::SUCCESS;
    }
}
