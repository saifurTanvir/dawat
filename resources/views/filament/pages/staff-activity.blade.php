<x-filament-panels::page>
    <p style="opacity:.75;font-size:14px">২ দিন বা তার বেশি কোনো কাজ নেই এমন মানুষ লালে ও ওপরে। "শেষ কাজ" মানে লগইন, পাতা খোলা বা কিছু বদলানো — যেটা শেষে। হিসাব শুরু ১৬ ডিসেম্বর থেকে।</p>
    <div style="overflow-x:auto">
        <table style="width:100%;border-collapse:collapse;font-size:14px">
            <thead>
                <tr style="text-align:left;border-bottom:1px solid rgba(128,128,128,.3)">
                    <th style="padding:8px">নাম</th><th style="padding:8px">ভূমিকা</th><th style="padding:8px">শেষ লগইন</th>
                    <th style="padding:8px">শেষ কাজ</th><th style="padding:8px">৭ দিনে লগইন</th><th style="padding:8px">৭ দিনে বদল</th><th style="padding:8px">ভুল লগইন</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($this->rows() as $r)
                    <tr style="border-bottom:1px solid rgba(128,128,128,.15);{{ $r['quiet'] ? 'color:#b8322a' : '' }}">
                        <td style="padding:8px;font-weight:600">{{ $r['name'] }}</td>
                        <td style="padding:8px">{{ $r['role'] }}</td>
                        <td style="padding:8px">{{ $r['last_login']?->timezone('Asia/Dhaka')->format('d M, h:i A') ?? '—' }}</td>
                        <td style="padding:8px">{{ $r['last_seen'] ? $r['last_seen']->diffForHumans() : 'কখনো না' }}</td>
                        <td style="padding:8px">{{ $r['logins7'] }}</td>
                        <td style="padding:8px">{{ $r['changes7'] }}</td>
                        <td style="padding:8px">{{ $r['failed7'] ?: '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
