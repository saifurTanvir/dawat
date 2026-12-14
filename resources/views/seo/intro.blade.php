<div class="mx-auto max-w-lg">
    <header class="flex items-center gap-2 px-4 pt-5 pb-3">
        <a href="{{ url('/') }}" class="flex items-center gap-2"><img src="/brand/mark.png" alt="" width="63" height="32" class="h-8 w-auto"><img src="/brand/wordmark.png" alt="দাওয়াত" width="100" height="32" class="h-8 w-auto"></a>
        <span class="text-sm text-muted">পাড়ার ঘরের খাবার</span>
    </header>
    <main class="px-4 pt-2">
        <img src="/brand/lockup.png" alt="দাওয়াত — পাড়ার ঘরের খাবার। ঘর থেকে দূরে, তবু খাবারটা ঘরের" width="800" height="761" class="mx-auto mb-4 w-56">
        <h1 class="font-serif text-2xl font-bold">আজকের দাওয়াত — বাড্ডায় পাড়ার ঘরের খাবার</h1>
        <p class="mt-2 text-muted">
            {{ \App\Support\Seo::of(config('dawat.seo.region')) }} গৃহিণীরা নিজের বাসার রান্না থেকে কয়েক প্লেট বিক্রি করেন।
            আজকের দুপুর আর রাতের রান্না দেখুন, অ্যাপেই অর্ডার করুন — এলাকা ম্যানেজার বাসায় বা অফিসে পৌঁছে দেন,
            টাকা দেবেন খাবার হাতে পেয়ে। প্রতিদিন দুপুরের লাঞ্চও বুক করা যায়।
        </p>
        <h2 class="mt-5 font-serif text-lg font-bold">ভালো, পরিষ্কার, স্বাস্থ্যকর ঘরের খাবার</h2>
        <p class="mt-1 text-muted">
            হোটেল-রেস্টুরেন্টের বাড়তি তেল-মসলা নয় — গৃহিণীরা পরিবারের জন্য যেভাবে রাঁধেন, সেভাবেই নিজের বাসার রান্নাঘরে রাঁধেন।
            প্রত্যেক গৃহিণীর সাথে দাওয়াত টিম কথা বলে অনুমোদন দেয়, প্রতিটি খাবারে গ্রাহকরা রিভিউ দেন, আর কম রেটিং পেলে আমাদের টিম নিজে খোঁজ নেয়।
        </p>
        <p class="mt-3 text-sm text-muted" lang="en">
            Dawat (dawat.cloud) — homemade food in Dhaka. Fresh, clean and healthy home-cooked meals from home cooks near you,
            and daily office lunch delivery. Pay cash on delivery.
        </p>
        @include('seo.footer')
    </main>
</div>
