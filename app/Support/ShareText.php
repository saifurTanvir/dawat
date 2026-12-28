<?php

namespace App\Support;

use App\Models\Meeting;
use App\Models\MeetingAction;
use App\Models\Order;
use App\Models\Plan;
use App\Models\PlanStep;
use App\Models\User;
use App\Services\Staff\StaffTasks;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Owner (28 Dec): a meeting or a plan as plain text to paste into WhatsApp, Messenger, SMS or email.
 * *bold* is WhatsApp's bold. Whoever gets it can read all of it — the sender decides.
 */
final class ShareText
{
    private static function who(?User $u): string
    {
        return $u ? ($u->name ?: $u->phone) : '';
    }

    private static function list(iterable $lines): string
    {
        $out = [];
        $i = 0;
        foreach ($lines as $l) {
            $out[] = Order::banglaDigits(++$i).'. '.$l;
        }

        return implode("\n", $out);
    }

    public static function meeting(Meeting $m): string
    {
        $m->loadMissing(['attendees', 'actions.user']);
        $parts = ['*'.$m->title.'*'];
        $parts[] = '📅 '.BnDate::dayTime($m->starts_at).($m->place ? ' · '.$m->place : '');
        $people = $m->attendees->map(fn (User $u) => self::who($u))->filter()->implode(', ');
        if ($people || $m->guests) {
            $parts[] = '👥 '.trim($people.($people && $m->guests ? ', ' : '').($m->guests ?? ''));
        }
        foreach (['agenda' => 'আলোচ্য বিষয়', 'minutes' => 'মিনিটস'] as $f => $head) {
            if (filled($m->{$f})) {
                $parts[] = "\n*".$head."*\n".trim($m->{$f});
            }
        }
        $decisions = collect($m->decisions ?? [])->filter(fn ($d) => is_string($d) && trim($d) !== '');
        if ($decisions->isNotEmpty()) {
            $parts[] = "\n*সিদ্ধান্ত*\n".self::list($decisions);
        }
        if ($m->actions->isNotEmpty()) {
            $parts[] = "\n*করণীয়*\n".self::list($m->actions->map(fn (MeetingAction $a) => $a->title
                .collect([self::who($a->user), $a->due_on ? BnDate::day($a->due_on).'-এর মধ্যে' : null])->filter()->whenNotEmpty(fn ($c) => collect([' — '.$c->implode(' · ')]))->implode('')));
        }

        return implode("\n", $parts);
    }

    public static function plan(Plan $p): string
    {
        $p->loadMissing(['lead', 'steps.user']);
        $pr = $p->progress();
        $parts = ['*'.$p->title.'*'];
        if (filled($p->goal)) {
            $parts[] = '🎯 '.trim($p->goal);
        }
        $when = trim(($p->starts_on ? BnDate::day($p->starts_on) : '').($p->ends_on ? ' → '.BnDate::day($p->ends_on) : ''));
        $parts[] = collect([$when ? '📅 '.$when : null, $p->lead ? 'দায়িত্বে '.self::who($p->lead) : null, $p->status->getLabel()])->filter()->implode(' · ');
        if ($pr['total']) {
            $parts[] = 'কতদূর: '.Order::banglaDigits($pr['done']).'/'.Order::banglaDigits($pr['total']).' ধাপ ('.Order::banglaDigits($pr['percent']).'%)';
            $parts[] = "\n*ধাপ*\n".$p->steps->map(fn (PlanStep $s) => ($s->isDone() ? '✅ ' : '⬜ ').$s->title
                .collect([self::who($s->user), $s->due_on ? BnDate::day($s->due_on).'-এর মধ্যে' : null, $s->estimate_minutes ? StaffTasks::short($s->estimate_minutes) : null])
                    ->filter()->whenNotEmpty(fn ($c) => collect([' — '.$c->implode(' · ')]))->implode('')
                .(($r = $s->repeatLine()) ? "\n   ".$r : ''))->implode("\n");
        }
        if (filled($p->notes)) {
            $parts[] = "\n*নোট*\n".trim($p->notes);
        }

        return implode("\n", $parts);
    }

    /** The "লেখা হিসেবে শেয়ার" button: the text, a copy button and WhatsApp. */
    public static function action(\Closure $text): Action
    {
        return Action::make('shareText')->label('লেখা হিসেবে শেয়ার')->icon(Heroicon::OutlinedShare)->color('gray')
            ->modalHeading('লেখা হিসেবে শেয়ার')
            ->modalDescription('কপি করে WhatsApp, Messenger, SMS বা ইমেইলে পেস্ট করুন। যাঁকে পাঠাবেন উনি পুরোটা পড়তে পারবেন।')
            ->modalContent(fn (Model $record) => view('filament.share-text', ['text' => $text($record)]))
            ->modalSubmitAction(false)->modalCancelActionLabel('বন্ধ');
    }
}
