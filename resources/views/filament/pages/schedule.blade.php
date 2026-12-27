<x-filament-panels::page>
    <style>
        .week { display: grid; gap: .75rem; }
        .wday { border-radius: .75rem; border: 1px solid rgb(229 231 235); background: white; padding: .75rem 1rem; }
        .dark .wday { background: rgb(255 255 255 / .04); border-color: rgb(255 255 255 / .1); }
        .wday.today { border-color: rgb(22 163 74); box-shadow: 0 0 0 2px rgb(22 163 74 / .25); }
        .wday h3 { font-weight: 600; }
        .wday .empty { font-size: .85rem; color: rgb(156 163 175); margin-top: .25rem; }
        .wday ul { margin-top: .4rem; display: grid; gap: .35rem; }
        .wday li { font-size: .9rem; display: flex; gap: .5rem; align-items: baseline; }
        .wday .t { flex: none; width: 4.5rem; color: rgb(107 114 128); font-size: .8rem; }
        .wday .k { flex: none; font-size: .8rem; color: rgb(107 114 128); }
        .wday .red { color: rgb(220 38 38); font-weight: 600; }
        .wday .done { text-decoration: line-through; opacity: .6; }
    </style>
    <div class="week">
        @foreach ($this->days() as $day)
            <section class="wday {{ $day['today'] ? 'today' : '' }}">
                <h3>{{ $day['today'] ? 'আজ · ' : '' }}{{ \App\Support\BnDate::day($day['date']) }}</h3>
                @if (empty($day['items']))
                    <p class="empty">কিছু নেই</p>
                @else
                    <ul>
                        @foreach ($day['items'] as $it)
                            <li class="{{ $it['done'] ? 'done' : '' }}">
                                <span class="t">{{ $it['time'] ?? '' }}</span>
                                <span class="k">{{ $it['kind'] }}</span>
                                <a href="{{ $it['url'] }}" class="{{ $it['red'] ? 'red' : '' }}" style="flex:1">{{ $it['text'] }}@if ($it['red']) — দেরি@endif</a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    </div>
</x-filament-panels::page>
