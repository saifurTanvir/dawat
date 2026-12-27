@php
    use App\Services\Staff\StaffTasks;
    $bn = fn ($n) => \App\Models\Order::banglaDigits($n);
@endphp
<x-filament-panels::page>
    <style>
        .team-board { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr)); }
        .team-card { padding: .85rem 1rem; border-radius: .75rem; border: 1px solid rgb(229 231 235); background: white; }
        .dark .team-card { background: rgb(255 255 255 / .04); border-color: rgb(255 255 255 / .1); }
        .team-card .name { font-weight: 600; display: flex; align-items: center; gap: .4rem; }
        .team-card .dot { width: .6rem; height: .6rem; border-radius: 999px; background: rgb(156 163 175); flex: none; }
        .team-card .dot.on { background: rgb(22 163 74); box-shadow: 0 0 0 3px rgb(22 163 74 / .2); }
        .team-card .line { font-size: .8rem; color: rgb(107 114 128); margin-top: .2rem; }
        .team-card .red { color: rgb(220 38 38); font-weight: 600; }
        .team-card .bar { height: .35rem; border-radius: 999px; background: rgb(229 231 235); margin-top: .5rem; overflow: hidden; }
        .team-card .bar > span { display: block; height: 100%; background: rgb(22 163 74); }
    </style>
    <div class="team-board">
        @foreach ($this->board() as $r)
            <div class="team-card">
                <div class="name"><span class="dot {{ $r['online'] ? 'on' : '' }}"></span>{{ $r['user']->name ?: $r['user']->phone }}</div>
                <div class="line">
                    @if ($r['online'])
                        অনলাইন, {{ StaffTasks::clock($r['since']) }} থেকে
                    @elseif ($r['first'])
                        অফলাইন · প্রথম অনলাইন {{ StaffTasks::clock($r['first']) }}
                    @else
                        আজ অনলাইন হননি
                    @endif
                </div>
                <div class="line">কাজের সময়: {{ StaffTasks::duration($r['minutes']) }}</div>
                <div class="line">কাজ: {{ $bn($r['done']) }} / {{ $bn($r['total']) }} শেষ @if ($r['carried']) · <span class="red">{{ $bn($r['carried']) }}টা আগের দিনের</span>@endif</div>
                <div class="bar"><span style="width: {{ $r['total'] ? round($r['done'] * 100 / $r['total']) : 0 }}%"></span></div>
            </div>
        @endforeach
    </div>

    @include('filament.pages.partials.staff-task-tabs')

    {{ $this->table }}
</x-filament-panels::page>
