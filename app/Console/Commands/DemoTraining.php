<?php

namespace App\Console\Commands;

use App\Services\Training\TrainingDemo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * F185 (owner, 11 Dec): `php artisan demo:training ops|cx|delivery` — wipes the
 * staging database and fills it with one training set. Never on production.
 */
class DemoTraining extends Command
{
    protected $signature = 'demo:training {scenario : ops, cx or delivery} {--keep : add to what is there instead of wiping first}';

    protected $description = 'Staging only: wipe and fill the database with pretend data for training one team';

    public function handle(TrainingDemo $demo): int
    {
        $scenario = (string) $this->argument('scenario');
        if (! app()->environment('local', 'staging', 'testing')) {
            $this->error('Training data only goes on staging or a local copy (APP_ENV='.app()->environment().').');

            return self::FAILURE;
        }
        if (! array_key_exists($scenario, TrainingDemo::SCENARIOS)) {
            $this->error('Scenario must be one of: '.implode(', ', array_keys(TrainingDemo::SCENARIOS)));

            return self::FAILURE;
        }
        if (! $this->option('keep')) {
            $this->info('Wiping the database…');
            Artisan::call('migrate:fresh', ['--force' => true, '--seed' => true]);
        }

        $out = $demo->build($scenario);

        $this->info('ট্রেনিং: '.TrainingDemo::SCENARIOS[$scenario].' — তৈরি। পাসওয়ার্ড সবার '.TrainingDemo::PASSWORD.'; অ্যাপে যেকোনো কোড।');
        $this->table(['কে', 'ফোন', 'নোট'], $out['sheet']);
        foreach ($out['codes'] as $line) {
            $this->line('  '.$line);
        }

        return self::SUCCESS;
    }
}
