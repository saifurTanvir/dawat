<?php

namespace App\Console\Commands;

use App\Models\MessengerMessage;
use App\Models\MessengerThread;
use App\Models\OpsHeartbeat;
use App\Services\Messenger\Brain;
use App\Services\Messenger\Graph;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Is the Messenger bot answering? Counts and times only — no names, no numbers, no message text. */
class OpsMessengerHealth extends Command
{
    protected $signature = 'ops:messenger-health';

    protected $description = 'Print the Messenger bot\'s health (counts only)';

    public function handle(): int
    {
        $line = fn (string $k, $v) => $this->line("MSGR: {$k}: ".(is_bool($v) ? ($v ? 'yes' : 'no') : $v));
        $at = fn ($t) => $t ? $t->timezone('Asia/Dhaka')->format('d M H:i') : '—';

        $line('bot on', Graph::botOn());
        $line('token configured', Graph::configured());
        $line('AI available', Brain::available());
        $line('token problem', Graph::tokenProblem() ? mb_substr(json_encode(Graph::tokenProblem(), JSON_UNESCAPED_UNICODE), 0, 160) : 'none');
        $line('waiting for answer', MessengerThread::query()->answerable()->count());
        $line('waiting > 5 min', MessengerThread::query()->answerable()->where('last_in_at', '<', now()->subMinutes(5))->count());
        $line('needs a person (last 7 days)', MessengerThread::query()->where('needs_human', true)->where('last_in_at', '>', now()->subDays(7))->count());
        $line('send errors (24h)', MessengerThread::query()->whereNotNull('send_error')->where('updated_at', '>', now()->subDay())->count());
        MessengerThread::query()->whereNotNull('send_error')->where('updated_at', '>', now()->subDay())
            ->selectRaw('LEFT(send_error, 90) as e, COUNT(*) as n')->groupBy('e')->orderByDesc('n')->limit(5)->get()
            ->each(fn ($r) => $line('  error x'.$r->n, $r->e));
        $line('messages in (24h)', MessengerMessage::query()->where('direction', 'in')->where('created_at', '>', now()->subDay())->count());
        $line('messages out (24h)', MessengerMessage::query()->where('direction', 'out')->where('created_at', '>', now()->subDay())->count());
        $line('last message in', $at(MessengerMessage::query()->where('direction', 'in')->max('created_at') ? now()->parse(MessengerMessage::query()->where('direction', 'in')->max('created_at')) : null));
        $line('last message out', $at(MessengerMessage::query()->where('direction', 'out')->max('created_at') ? now()->parse(MessengerMessage::query()->where('direction', 'out')->max('created_at')) : null));
        OpsHeartbeat::query()->where('channel', 'messenger')->latest('id')->limit(3)->get()
            ->each(fn ($h) => $line('heartbeat '.$at($h->created_at), ($h->problem ? 'PROBLEM ' : 'ok ').$h->note));
        try {
            $line('queue default size', Queue::size('default'));
        } catch (\Throwable $e) {
            $line('queue default size', 'unknown');
        }
        $line('failed jobs (24h)', DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->count());
        DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())
            ->selectRaw("LEFT(SUBSTRING_INDEX(exception, '\n', 1), 110) as e, COUNT(*) as n")->groupBy('e')->orderByDesc('n')->limit(4)->get()
            ->each(fn ($r) => $line('  failed x'.$r->n, $r->e));

        return self::SUCCESS;
    }
}
