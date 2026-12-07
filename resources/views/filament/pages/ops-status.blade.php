<x-filament-panels::page>
    <div wire:poll.60s class="os">
        <style>
            .os { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; max-width: 100%; }
            .os > *, .os-cards > * { min-width: 0; }
            .os-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(15rem, 100%), 1fr)); gap: .75rem; }
            .os-card { border: 1px solid rgb(229 231 235); border-radius: .75rem; padding: 1rem; }
            .dark .os-card { border-color: rgba(255,255,255,.1); }
            .os-head { display: flex; justify-content: space-between; align-items: center; gap: .5rem; font-weight: 600; font-size: 1.05rem; }
            .os-badge { border-radius: 999px; padding: 2px 10px; font-size: .8rem; font-weight: 700; white-space: nowrap; }
            .os-ok { background: #dcfce7; color: #166534; }
            .os-problem { background: #fef3c7; color: #92400e; }
            .os-stopped { background: #fee2e2; color: #991b1b; }
            .os-none { background: #f3f4f6; color: #6b7280; }
            .os-nums { display: grid; grid-template-columns: repeat(2, 1fr); gap: .4rem; margin-top: .75rem; text-align: center; }
            .os-nums div, .os-nums a { border-radius: .5rem; background: rgba(156,163,175,.12); padding: .45rem .25rem; }
            .os-nums b { display: block; font-size: 1.35rem; }
            .os-nums span, .os-muted { font-size: .78rem; color: rgb(107 114 128); }
            .os-link { display: block; color: inherit; text-decoration: none; }
            .os-link:hover, .os-link:focus-visible { background: rgba(34,197,94,.16); outline: none; }
            .os-link span { text-decoration: underline; text-underline-offset: 2px; }
            .os-note { margin-top: .6rem; font-size: .85rem; overflow-wrap: anywhere; }
            .os-list { width: 100%; font-size: .85rem; }
            .os-list td { padding: 6px 8px 6px 0; vertical-align: top; overflow-wrap: anywhere; border-top: 1px solid rgb(229 231 235); }
            .dark .os-list td { border-color: rgba(255,255,255,.1); }
            .os-wa { padding: .5rem 0; border-top: 1px solid rgba(156,163,175,.25); font-size: .9rem; }
            .os-wa summary { cursor: pointer; overflow-wrap: anywhere; }
            .os-scroll { overflow-x: auto; max-width: 100%; }
            .os-detail { padding: 6px 0; border-top: 1px solid rgba(156,163,175,.25); font-size: .85rem; overflow-wrap: anywhere; }
        </style>

        @if ($tokenProblem)
            <div data-token-problem style="border:1px solid #fca5a5;background:#fef2f2;color:#991b1b;border-radius:.75rem;padding:.75rem 1rem;margin-bottom:1rem">
                <b>⛔ Messenger-এর উত্তর যাচ্ছে না:</b> Meta পেজের টোকেন বাতিল করেছে ({{ \Illuminate\Support\Carbon::parse($tokenProblem['at'])->diffForHumans() }})।
                <a href="{{ route('admin.messenger.connect') }}" style="text-decoration:underline;font-weight:600">Facebook দিয়ে আবার যুক্ত করুন</a>
            </div>
        @endif

        {{-- F163: the nightly database copy, encrypted, on Google Drive --}}
        @php($bk = $backup)
        @php($bkAt = ($bk['last_ok_at'] ?? null) ? \Illuminate\Support\Carbon::parse($bk['last_ok_at']) : null)
        @php($bkLate = ! $bkAt || $bkAt->lt(now()->subHours(26)))
        <div class="os-card" data-backup>
            <div class="os-head"><span>রাতের ব্যাকআপ (Google Drive)</span>
                <span class="os-badge {{ ($bk['ok'] ?? false) && ! $bkLate ? 'os-ok' : ($bk ? 'os-stopped' : 'os-none') }}">{{ ($bk['ok'] ?? false) && ! $bkLate ? '✅ ঠিক আছে' : ($bk ? '⛔ সমস্যা' : 'শুরু হয়নি') }}</span></div>
            <div class="os-muted" style="margin-top:.25rem">
                @if ($bkAt)
                    শেষ ভালো কপি: {{ $bkAt->locale('bn')->diffForHumans() }} ({{ $bkAt->timezone(config('app.display_timezone'))->format('j M, g:i A') }}) · ডেটাবেজ {{ $bk['size'] ?? '—' }}
                @else
                    এখনো কোনো কপি যায়নি — প্রতি রাতে সাড়ে ৩টায় চলে।
                @endif
                @if ($bk && ! ($bk['ok'] ?? true))
                    <br>শেষ চেষ্টা ব্যর্থ: {{ \Illuminate\Support\Carbon::parse($bk['at'])->locale('bn')->diffForHumans() }}। GitHub → Actions → "Nightly backup" দেখুন।
                @endif
            </div>
        </div>

        <div class="os-cards">
            @foreach ($channels as $c)
                @php($cls = ['ok' => 'os-ok', 'problem' => 'os-problem', 'stopped' => 'os-stopped', 'none' => 'os-none'][$c['state']])
                @php($txt = ['ok' => '✅ চলছে', 'problem' => '⚠️ সমস্যা', 'stopped' => '⛔ থেমে আছে', 'none' => 'শুরু হয়নি'][$c['state']])
                <div class="os-card">
                    <div class="os-head"><span>{{ $c['label'] }}</span><span class="os-badge {{ $cls }}">{{ $txt }}</span></div>
                    <div class="os-muted" style="margin-top:.25rem">
                        @if ($c['last'])
                            শেষ খবর: {{ $c['last']->created_at->locale('bn')->diffForHumans() }}
                            ({{ $c['last']->created_at->timezone(config('app.display_timezone'))->format('g:i A') }})
                        @else
                            এখনো কোনো খবর আসেনি
                        @endif
                    </div>
                    <div class="os-nums">
                        <div><b>{{ $bn($c['sentToday']) }}</b><span>আজ উত্তর পেয়েছেন</span></div>
                        <div><b>{{ $c['last']?->pending !== null ? $bn($c['last']->pending) : '—' }}</b><span>উত্তর বাকি</span></div>
                    </div>
                    @if ($c['last']?->note)
                        <div class="os-note">{{ $c['last']->note }}</div>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="os-cards">
            <div class="os-card"><div class="os-nums" style="margin:0">
                <a class="os-link" href="{{ $kitchenLinks['today'] }}"><b>{{ $bn($kitchensToday) }}</b><span>আজ নতুন রান্নাঘর</span></a>
                <a class="os-link" href="{{ $kitchenLinks['total'] }}"><b>{{ $bn($kitchensTotal) }}</b><span>মোট অনুমোদিত</span></a>
                <a class="os-link" href="{{ $kitchenLinks['pinless'] }}"><b>{{ $bn($pinless) }}</b><span>পিন ছাড়া</span></a>
                <a class="os-link" href="{{ $kitchenLinks['plates'] }}"><b>{{ $bn($platesKnown) }}</b><span>প্লেট জানা</span></a>
            </div></div>
        </div>

        <x-filament::section heading="WhatsApp চেকের হিসাব" description="প্রতি ঘণ্টায় WhatsApp খুলে দেখা হয়: কখন দেখা হলো, নতুন কী মেসেজ এসেছিল, আর কী করা হলো।">
            @if ($waChecks->isEmpty())
                <div class="os-muted">গত দুই দিনে WhatsApp চেকের কোনো খবর নেই।</div>
            @else
                @foreach ($waChecks as $w)
                    <details class="os-wa" @if ($loop->first) open @endif>
                        <summary>
                            <b>{{ $w->created_at->timezone(config('app.display_timezone'))->locale('bn')->translatedFormat('j M, g:i A') }}</b>
                            — {{ $w->found !== null ? 'নতুন মেসেজ '.$bn($w->found).'টা' : '' }}{{ $w->sent ? ' · উত্তর গেছে '.$bn($w->sent).'জনকে' : '' }}{{ $w->found === 0 ? ' (কিছু আসেনি)' : '' }}{{ $w->problem ? ' · ⚠️ সমস্যা' : '' }}
                            @if ($w->note)<span class="os-muted"> — {{ $w->note }}</span>@endif
                        </summary>
                        @if ($w->details)
                            <div style="margin-top:.4rem">
                                @foreach ($w->details as $d)
                                    <div class="os-detail">
                                        <b>{{ $d['who'] ?? '' }}</b>
                                        @if (filled($d['said'] ?? null))<div><span class="os-muted">লিখেছিলেন:</span> {{ $d['said'] }}</div>@endif
                                        @if (filled($d['did'] ?? null))<div><span class="os-muted">করা হলো:</span> {{ $d['did'] }}</div>@endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </details>
                @endforeach
            @endif
        </x-filament::section>

        <x-filament::section heading="সাম্প্রতিক খবর">
            @if ($recent->isEmpty())
                <div class="os-muted">এখনো কিছু নেই।</div>
            @else
                <div class="os-scroll"><table class="os-list">
                    @foreach ($recent as $r)
                        <tr>
                            <td class="os-muted" style="white-space:nowrap">{{ $r->created_at->timezone(config('app.display_timezone'))->format('g:i A') }}</td>
                            <td style="white-space:nowrap">{{ \App\Models\OpsHeartbeat::CHANNELS[$r->channel] ?? $r->channel }}</td>
                            <td>{{ $r->problem ? '⚠️ ' : '' }}{{ $r->found !== null ? 'নতুন '.$bn($r->found).' · ' : '' }}{{ $r->sent ? $bn($r->sent).' জনকে উত্তর' : '' }}{{ $r->pending !== null ? ' · বাকি '.$bn($r->pending) : '' }}{{ $r->note ? ' — '.$r->note : '' }}</td>
                        </tr>
                    @endforeach
                </table></div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
