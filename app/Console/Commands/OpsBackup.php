<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\Push\Push;
use App\Support\Roles;
use Illuminate\Console\Command;

/**
 * F163: the "Nightly backup" workflow reports here over SSH after each run, so the admin's
 * "উত্তরের অবস্থা" page shows when the last copy reached Google Drive — and, when a night
 * fails, every admin gets a push at once.
 */
class OpsBackup extends Command
{
    public const KEY = 'backup_status';

    protected $signature = 'ops:backup {result : ok | failed} {--size= : size of the database copy, e.g. 3.1M} {--photos= : photos copied this run}';

    protected $description = 'Record how the nightly backup went (and tell the admins when it failed)';

    public function handle(): int
    {
        $ok = $this->argument('result') === 'ok';
        $last = AppSetting::get(self::KEY);
        AppSetting::put(self::KEY, [
            'at' => now()->toIso8601String(),
            'ok' => $ok,
            'size' => $ok ? (string) $this->option('size') : ($last['size'] ?? null),
            'photos' => $ok ? (string) $this->option('photos') : ($last['photos'] ?? null),
            'last_ok_at' => $ok ? now()->toIso8601String() : ($last['last_ok_at'] ?? null),
        ]);

        if (! $ok) {
            User::role(Roles::ADMIN)->pluck('id')->each(fn ($id) => Push::toUser($id, '⛔ আজ রাতের ব্যাকআপ হয়নি',
                'ডেটাবেজের কপি Google Drive-এ যায়নি। GitHub → Actions → "Nightly backup" দেখুন, বা আবার চালান।', '/admin/status', 'backup-failed'));
        }
        $this->info($ok ? 'recorded' : 'recorded; admins told');

        return self::SUCCESS;
    }
}
