{{-- F204: our own copy of the Facebook lead form (WhatsApp away message links here). --}}
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1E5B3F">
    @include('partials.meta')
    <link rel="icon" type="image/png" href="/icons/favicon-48.png">
    @vite(['resources/css/app.css'])
</head>
<body>
<main class="mx-auto max-w-md px-4 pt-5 pb-12 leading-relaxed">
    <a href="/" class="flex items-center gap-2">
        <img src="/brand/mark.png" alt="" width="63" height="32" class="h-8 w-auto">
        <img src="/brand/wordmark.png" alt="দাওয়াত" width="100" height="32" class="h-8 w-auto">
    </a>

    <h1 class="mt-6 font-serif text-2xl font-bold">অফিসে দুপুরে ঘরের খাবার</h1>
    <p class="mt-2">পাড়ার একজন গৃহিণী নিজের পরিবারের জন্য যা রাঁধেন, সেই একই রান্না থেকে এক প্লেট আপনার কাছে পৌঁছে দিই। খাবার ১৭০ টাকা থেকে, আলাদা ডেলিভারি চার্জ নেই। প্রথম দিন ভালো না লাগলে টাকা লাগবে না।</p>
    <p class="mt-2 text-muted">নাম আর ফোন দিন — আমরা কল করে মেনু আর সময় ঠিক করে দেব।</p>

    @if ($errors->any())
        <div class="mt-4 rounded-lg border border-red-300 bg-red-50 p-3 text-red-800">
            @foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('lead.store') }}" class="mt-5 space-y-4">
        @csrf
        <input type="hidden" name="src" value="{{ $src }}">
        <div style="position:absolute;left:-9999px" aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>

        <label class="block">
            <span class="font-semibold">আপনার নাম</span>
            <input name="name" value="{{ old('name') }}" required maxlength="80" autocomplete="name" class="mt-1 w-full rounded-lg border px-3 py-2">
        </label>
        <label class="block">
            <span class="font-semibold">মোবাইল নম্বর</span>
            <input name="phone" value="{{ old('phone') }}" required inputmode="tel" autocomplete="tel" placeholder="01XXXXXXXXX" class="mt-1 w-full rounded-lg border px-3 py-2">
        </label>

        @foreach ([['area', 'আপনার অফিস কোন এলাকায়?', \App\Http\Controllers\Web\WebLeadController::AREAS],
                   ['people', 'অফিস থেকে কতজন খেতে চান?', \App\Http\Controllers\Web\WebLeadController::PEOPLE],
                   ['when', 'কবে থেকে খাবার চান?', \App\Http\Controllers\Web\WebLeadController::WHEN]] as [$field, $label, $opts])
            <fieldset>
                <legend class="font-semibold">{{ $label }}</legend>
                <div class="mt-1 grid grid-cols-1 gap-2">
                    @foreach ($opts as $o)
                        <label class="flex items-center gap-2 rounded-lg border px-3 py-2">
                            <input type="radio" name="{{ $field }}" value="{{ $o }}" @checked(old($field) === $o) required>
                            <span>{{ $o }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endforeach

        <label class="block">
            <span class="font-semibold">অফিসের নাম আর ভবন</span> <span class="text-muted">(ইচ্ছা হলে)</span>
            <input name="office" value="{{ old('office') }}" maxlength="160" placeholder="যেমন: কনফিডেন্স টাওয়ার" class="mt-1 w-full rounded-lg border px-3 py-2">
        </label>

        <button type="submit" class="w-full rounded-xl px-4 py-3 font-semibold text-white" style="background:#1E5B3F">জমা দিন</button>
        <p class="text-sm text-muted">আপনার নাম আর ফোন দিয়ে আমরা শুধু আপনাকে কল করব। <a href="/privacy" class="underline">গোপনীয়তা নীতি</a></p>
    </form>
</main>
</body>
</html>
