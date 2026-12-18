@extends('seo.layout')

@section('content')
    <h1 class="mt-3 font-serif text-3xl font-bold">ঘরের রান্না বিক্রি করে আয় করুন</h1>
    <p class="mt-3 text-lg leading-relaxed">
        পরিবারের জন্য রান্না করার সময় কয়েক প্লেট বেশি রান্না করুন। দাওয়াতের মাধ্যমে আশপাশের মানুষের কাছে বিক্রি করে আয় করুন।
        দোকানের প্রয়োজন নেই, খাবার পৌঁছে দেবেন আমাদের এলাকা ম্যানেজার।
    </p>
    <p class="mt-4 rounded-[var(--radius-plate)] bg-plate p-3">{{ \App\Models\Area::launchNotice() }}</p>

    <section class="mt-8" aria-labelledby="steps">
        <h2 id="steps" class="font-serif text-xl font-bold">কীভাবে শুরু করবেন?</h2>
        <ol class="mt-3 list-decimal space-y-3 pl-5 leading-relaxed">
            <li>মোবাইল নম্বর দিয়ে লগইন করুন। পাসওয়ার্ড লাগবে না। নতুন নম্বর হলে অ্যাকাউন্ট তৈরি হবে। আগে অ্যাকাউন্ট খুলে থাকলে SMS-এ পাওয়া কোড দিয়ে লগইন করুন। এরপর আপনার রান্নাঘরের একটি নাম দিন।</li>
            <li>দাওয়াত টিম আপনার সঙ্গে ফোনে কথা বলবে। যাচাই শেষে অনুমোদন দেওয়া হবে।</li>
            <li>বাসায় থাকা অবস্থায় একবার আপনার লোকেশন দিন। এতে আশপাশের গ্রাহকেরা আপনার রান্না আগে দেখতে পাবেন।</li>
            <li>রান্না হয়ে গেলে খাবারের ছবি, প্রতি প্লেটের দাম ও কত প্লেট বিক্রি করবেন তা দিয়ে পোস্ট করুন। সব প্লেট বিক্রি হয়ে গেলে বা সময় শেষ হলে পোস্টটি স্বয়ংক্রিয়ভাবে বন্ধ হয়ে যাবে।</li>
        </ol>
    </section>

    <section class="mt-8" aria-labelledby="money">
        <h2 id="money" class="font-serif text-xl font-bold">আয় ও টাকা পাওয়ার নিয়ম</h2>
        <ul class="mt-3 list-disc space-y-2 pl-5 leading-relaxed">
            <li>প্রতি প্লেটের দাম আপনি নিজেই ঠিক করবেন। দাম লিখলেই অ্যাপে দেখতে পাবেন আপনি কত টাকা পাবেন।</li>
            <li>প্রতি প্লেটে কাটা হয়: {{ collect(app(\App\Services\Money\CookFees::class)->rules(null))->map(fn ($r, $part) => \App\Services\Money\CookFees::PART_LABELS[$part].' '.\App\Services\Money\CookFees::ruleText($r))->implode(' এবং ') }}। গ্রাহক নিজে এসে খাবার নিয়ে গেলে কোনো টাকা কাটা হবে না।</li>
            <li>এলাকা ম্যানেজার আপনার বাসায় এসে নগদ টাকা দিয়ে যাবেন। চাইলে প্রতিদিন বা সপ্তাহে আপনার পছন্দের একদিন টাকা নিতে পারবেন।</li>
            <li>চাইলে দিনে মাত্র ১–২ প্লেট খাবার বিক্রি করেই শুরু করতে পারেন।</li>
        </ul>
    </section>

    <section class="mt-8" aria-labelledby="safe">
        <h2 id="safe" class="font-serif text-xl font-bold">আপনার গোপনীয়তা</h2>
        <ul class="mt-3 list-disc space-y-2 pl-5 leading-relaxed">
            <li>গ্রাহকেরা আপনার ঠিকানা বা সঠিক লোকেশন দেখতে পাবেন না। তাঁরা শুধু আনুমানিক দূরত্ব দেখতে পাবেন।</li>
            <li>গ্রাহকেরা কীভাবে আপনার সঙ্গে যোগাযোগ করবেন, তা আপনি ঠিক করতে পারবেন: অ্যাপে অর্ডার, হোয়াটসঅ্যাপ, কমেন্ট বা ফোনকল।</li>
            <li>চাইলে নিয়মিত গ্রাহকের অর্ডারও নিতে পারবেন—প্রতিদিনের দুপুর বা রাতের খাবারের জন্য।</li>
        </ul>
    </section>

    <a href="{{ url('/cook') }}" class="btn-primary mt-8">রাঁধুনি হিসেবে যোগ দিন</a>
    <p class="mt-3 text-center text-sm text-muted">আরও জানতে ফোন করুন: <a href="tel:{{ \App\Support\Seo::phoneIntl() }}" class="font-semibold text-ink">{{ \App\Support\Seo::phoneBangla() }}</a></p>
@endsection
