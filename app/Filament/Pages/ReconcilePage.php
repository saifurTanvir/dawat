<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InAdminMenu;
use App\Filament\Support\FeatureGate;
use App\Models\MoneyClose;
use App\Services\Money\MoneyCloses;
use App\Services\Money\Reconciliation;
use App\Services\Money\ReconciliationExport;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * F221 (owner, 18 Dec): "হিসাব মেলানো" — who owes, who is owed, who holds cash, Dawat's profit and
 * everything that does not add up, for any run of days; the closed days, weeks and months with
 * their Excel files and anything changed after they closed.
 */
class ReconcilePage extends Page
{
    // owner, 19 Dec: group, order, name from App\Support\AdminMenu
    use FeatureGate;
    use InAdminMenu;

    protected string $view = 'filament.pages.reconcile';

    protected static ?string $slug = 'taka/reconcile';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?string $navigationLabel = 'হিসাব মেলানো';

    protected static ?string $title = 'হিসাব মেলানো';

    protected static ?int $navigationSort = 4;

    public string $period = 'today';

    public ?string $from = null;

    public ?string $to = null;

    /** @return array{0: string, 1: string} */
    public function range(): array
    {
        $d = now('Asia/Dhaka');

        return match ($this->period) {
            'yesterday' => [$d->copy()->subDay()->toDateString(), $d->copy()->subDay()->toDateString()],
            'week' => [$d->copy()->startOfWeek(Carbon::SUNDAY)->toDateString(), $d->toDateString()],
            'last_week' => [$d->copy()->startOfWeek(Carbon::SUNDAY)->subWeek()->toDateString(), $d->copy()->startOfWeek(Carbon::SUNDAY)->subDay()->toDateString()],
            'month' => [$d->copy()->startOfMonth()->toDateString(), $d->toDateString()],
            'last_month' => [$d->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $d->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'custom' => [$this->from ?: $d->toDateString(), max($this->from ?: $d->toDateString(), $this->to ?: $d->toDateString())],
            default => [$d->toDateString(), $d->toDateString()],
        };
    }

    protected function getViewData(): array
    {
        [$from, $to] = $this->range();
        $closes = MoneyClose::latest('period_to')->latest('id')->limit(20)->get();

        return [
            'r' => app(Reconciliation::class)->period($from, $to),
            'closes' => $closes,
            // anything changed after the last few closes
            'changed' => $closes->take(8)->mapWithKeys(fn (MoneyClose $c) => [$c->id => app(MoneyCloses::class)->changedSince($c)])->filter(),
        ];
    }

    public function download(): BinaryFileResponse
    {
        [$from, $to] = $this->range();
        $path = tempnam(sys_get_temp_dir(), 'hisab').'.xlsx';
        ReconciliationExport::write(app(Reconciliation::class)->period($from, $to), $path);

        return response()->download($path, ReconciliationExport::fileName('custom', $from, $to))->deleteFileAfterSend();
    }

    public function downloadClose(int $id): StreamedResponse
    {
        $c = MoneyClose::findOrFail($id);
        abort_unless($c->file && Storage::disk('local')->exists($c->file), 404);

        return Storage::disk('local')->download($c->file, basename($c->file));
    }
}
