<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\AppNotification;
use App\Models\ImpersonationAction;
use App\Models\LoginLink;
use App\Models\MessengerMessage;
use App\Models\OpsHeartbeat;
use App\Models\OtpCode;
use App\Models\OwnerBookBudget;
use App\Models\OwnerBookEntry;
use App\Models\PostView;
use App\Models\PushSubscription;
use App\Models\SmsLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * F201 (owner, 16 Dec): "I need to see who logs in, who doesn't, and who does what in the admin panel."
 * Logins (panel and app), failed logins, logouts, admin pages opened, and every create / change /
 * delete made by staff, admins and area managers — with old → new values. Passwords, tokens,
 * secrets and map points are never written. Logging must never break the request it watches.
 */
class Activity
{
    /** Models whose changes are noise (logs, sessions, messages, counters). */
    public const SKIP_MODELS = [
        ActivityLog::class, AppNotification::class, OtpCode::class,
        PushSubscription::class, SmsLog::class, OpsHeartbeat::class,
        MessengerMessage::class, PostView::class, LoginLink::class,
        ImpersonationAction::class, PersonalAccessToken::class,
        OwnerBookEntry::class, OwnerBookBudget::class, // F267: the owner's own book stays out of the admins' activity log
    ];

    private const SECRET = '/pass|token|secret|remember|otp|code_hash|api_key|private/i';

    private const FIELD_SKIP = ['updated_at', 'created_at', 'last_seen_at', 'last_used_at'];

    public static bool $off = false;

    /** Whose actions are logged: admins, staff and area managers — not customers or cooks. */
    public static function watched(?User $user): bool
    {
        return $user !== null && ($user->isTeam() || $user->hasRole(Roles::SHAHIDAR));
    }

    /** F222: why the current change is made (the money control page asks); goes on every line written meanwhile. */
    public static ?string $reason = null;

    /** Run $fn with a reason on every change it makes. */
    public static function because(?string $reason, callable $fn): mixed
    {
        $was = self::$reason;
        self::$reason = filled($reason) ? mb_substr((string) $reason, 0, 255) : null;
        try {
            return $fn();
        } finally {
            self::$reason = $was;
        }
    }

    public static function write(string $event, ?User $user, array $extra = []): void
    {
        if (self::$off) {
            return;
        }
        try {
            $request = app()->runningInConsole() ? null : request();
            ActivityLog::create([
                'user_id' => $user?->id,
                'who' => $user ? mb_substr($user->name ?: (string) $user->phone, 0, 120) : ($extra['who'] ?? null),
                'role' => $user?->getRoleNames()->first(),
                'event' => $event,
                'path' => $request ? mb_substr('/'.ltrim($request->path(), '/'), 0, 191) : null,
                'channel' => $request ? ($request->is('admin*') || $request->is('livewire*') ? 'admin' : ($request->is('api/*') ? 'app' : 'web')) : 'system',
                'ip' => $request?->ip(),
                'device' => $request ? self::device((string) $request->userAgent()) : null,
                'reason' => self::$reason,
            ] + array_diff_key($extra, ['who' => 1]));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function model(string $event, Model $model): void
    {
        if (self::$off || (app()->runningInConsole() && ! app()->runningUnitTests()) || in_array($model::class, self::SKIP_MODELS, true)) {
            return;
        }
        $user = auth()->user();
        if (! $user instanceof User || ! self::watched($user)) {
            return;
        }
        $changes = null;
        if ($event === 'updated') {
            $changes = [];
            foreach ($model->getChanges() as $k => $new) {
                if (in_array($k, self::FIELD_SKIP, true)) {
                    continue;
                }
                $was = $model->getRawOriginal($k);
                if ($was == $new) {
                    continue; // a second save inside the same request repeats old changes
                }
                $changes[$k] = [self::value($k, $was), self::value($k, $new)];
            }
            if ($changes === []) {
                return;
            }
        } elseif ($event === 'created') {
            $changes = collect($model->getAttributes())->except(self::FIELD_SKIP)
                ->map(fn ($v, $k) => self::value($k, $v))->filter(fn ($v) => $v !== null && $v !== '')->all();
        }
        self::write($event, $user, [
            'subject_type' => class_basename($model),
            'subject_id' => is_numeric($model->getKey()) ? (int) $model->getKey() : null,
            'label' => mb_substr(self::name($model), 0, 255),
            'changes' => $changes,
        ]);
    }

    /** Admin pages: one line per page per person per 10 minutes. */
    public static function page(User $user, string $path): void
    {
        if (! Cache::add('act:page:'.$user->id.':'.md5($path), 1, now()->addMinutes(10))) {
            return;
        }
        self::write('page', $user);
    }

    private static function value(string $key, mixed $v): mixed
    {
        if (preg_match(self::SECRET, $key)) {
            return '••••';
        }
        if (in_array($key, ['location', 'home_location', 'office_location'], true) || (is_string($v) && ! mb_check_encoding($v, 'UTF-8'))) {
            return '(ম্যাপের জায়গা)';
        }
        if (is_string($v) && mb_strlen($v) > 300) {
            return mb_substr($v, 0, 300).'…';
        }

        return is_scalar($v) || $v === null ? $v : mb_substr((string) json_encode($v, JSON_UNESCAPED_UNICODE), 0, 300);
    }

    private static function name(Model $m): string
    {
        foreach (['name', 'title', 'label', 'phone', 'code'] as $f) {
            // Raw columns only: a model may have a method of the same name (OfficeDrop::label()).
            $v = $m->getAttributes()[$f] ?? null;
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }

        return class_basename($m).' #'.$m->getKey();
    }

    public static function device(string $ua): string
    {
        $os = Str::contains($ua, 'Android') ? 'Android' : (Str::contains($ua, ['iPhone', 'iPad']) ? 'iPhone' : (Str::contains($ua, 'Windows') ? 'Windows' : (Str::contains($ua, 'Mac') ? 'Mac' : (Str::contains($ua, 'Linux') ? 'Linux' : 'অন্য'))));
        $br = Str::contains($ua, 'Edg/') ? 'Edge' : (Str::contains($ua, 'Chrome') ? 'Chrome' : (Str::contains($ua, 'Firefox') ? 'Firefox' : (Str::contains($ua, 'Safari') ? 'Safari' : 'অন্য')));

        return "$os · $br";
    }
}
