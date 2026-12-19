<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\AdminFeatures;
use App\Support\Roles;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use UnitEnum;

/** F201: one line per staff member — last login, last activity, how much in 7 days; who has gone quiet. */
class StaffActivityPage extends Page
{
    use InAdminMenu; // owner, 19 Dec: group, order, name from App\Support\AdminMenu

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'নিরাপত্তা';

    protected static ?string $navigationLabel = 'কে ঢুকছেন না';

    protected static ?string $title = 'কে কতটা ঢুকছেন';

    protected static ?string $slug = 'staff-activity';

    protected string $view = 'filament.pages.staff-activity';

    public static function canAccess(): bool
    {
        return AdminFeatures::allows(static::class);
    }

    public function rows(): Collection
    {
        $since = now()->subDays(7);
        $people = User::query()->whereHas('roles', fn ($q) => $q->where('name', '!=', Roles::COOK)->where('name', '!=', Roles::BUYER))
            ->with('roles')->get()->filter(fn (User $u) => ! $u->isBlocked());
        $stats = ActivityLog::query()->whereIn('user_id', $people->pluck('id'))
            ->selectRaw("user_id, max(case when event='login' then created_at end) as last_login, max(created_at) as last_seen,
                sum(case when event='login' and created_at >= ? then 1 else 0 end) as logins7,
                sum(case when event in ('created','updated','deleted') and created_at >= ? then 1 else 0 end) as changes7,
                sum(case when event='login_failed' and created_at >= ? then 1 else 0 end) as failed7", [$since, $since, $since])
            ->groupBy('user_id')->get()->keyBy('user_id');

        return $people->map(function (User $u) use ($stats) {
            $s = $stats->get($u->id);
            $last = $s?->last_seen ? Carbon::parse($s->last_seen) : null;

            return [
                'name' => $u->name ?: $u->phone,
                'role' => $u->roles->pluck('name')->implode(', '),
                'last_login' => $s?->last_login ? Carbon::parse($s->last_login) : null,
                'last_seen' => $last,
                'logins7' => (int) ($s->logins7 ?? 0),
                'changes7' => (int) ($s->changes7 ?? 0),
                'failed7' => (int) ($s->failed7 ?? 0),
                'quiet' => ! $last || $last->lt(now()->subDays(2)),
            ];
        })->sortBy(fn ($r) => [$r['quiet'] ? 0 : 1, $r['last_seen']?->timestamp ?? 0])->values();
    }
}
