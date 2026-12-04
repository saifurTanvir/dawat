<x-filament-panels::page>
    <div class="space-y-6 text-sm">
        @if ($newPassword)
            <div class="rounded-xl border border-success-400 bg-success-50 p-4 dark:bg-success-950">
                <p class="font-semibold">আপনার কন্টাক্ট পাসওয়ার্ড (শুধু এখনই দেখা যাবে — লিখে রাখুন বা কপি করুন):</p>
                <p class="mt-2 select-all font-mono text-lg tracking-wider">{{ $newPassword }}</p>
            </div>
        @elseif (! $hasPassword)
            <p class="rounded-xl bg-warning-50 p-4 dark:bg-warning-950">শুরু করতে ওপরের "পাসওয়ার্ড বানান" চাপুন।</p>
        @endif

        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <p class="font-semibold">এখন {{ $count }} জন আছেন — গৃহিণী, গ্রাহক, এলাকা ম্যানেজার, আবেদনকারী, কল-লিস্ট আর টিমের সবাই।</p>
            <dl class="mt-3 grid gap-2 sm:grid-cols-[10rem_1fr]">
                <dt class="text-gray-500">সার্ভার</dt><dd class="select-all font-mono">{{ $server }}</dd>
                <dt class="text-gray-500">ইউজারনেম</dt><dd class="select-all font-mono">{{ $username }}</dd>
                <dt class="text-gray-500">পাসওয়ার্ড</dt><dd>ওপরে বানানো কন্টাক্ট পাসওয়ার্ড (অ্যাডমিনে ঢোকার পাসওয়ার্ড নয়)</dd>
            </dl>
        </div>

        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <p class="font-semibold">অ্যান্ড্রয়েড ফোনে একবার সেট করুন</p>
            <ol class="mt-2 list-decimal space-y-1.5 ps-5">
                <li>Play Store থেকে <strong>DAVx5</strong> অ্যাপ নামান।</li>
                <li>অ্যাপ খুলে নিচের <strong>+</strong> চাপুন → <strong>"Login with URL and user name"</strong>।</li>
                <li>Base URL-এ ওপরের সার্ভার, User name-এ ইউজারনেম, Password-এ কন্টাক্ট পাসওয়ার্ড দিয়ে <strong>Login</strong> চাপুন।</li>
                <li>পরের পাতায় <strong>Create account</strong> চাপুন।</li>
                <li><strong>CardDAV</strong> ট্যাবে "দাওয়াত"-এর পাশের বাক্সে টিক দিন। অ্যাপ কন্টাক্টের অনুমতি চাইলে দিন।</li>
                <li>কয়েক মিনিটের মধ্যে সবার নাম ফোনের কন্টাক্টে চলে আসবে। WhatsApp-এ নাম দেখতে WhatsApp একবার বন্ধ করে খুলুন।</li>
            </ol>
            <p class="mt-3 text-gray-500">নতুন কেউ যোগ হলে DAVx5 নিজে থেকে আনে (সাধারণত কয়েক ঘণ্টার মধ্যে)। সাথে সাথে চাইলে DAVx5-এ অ্যাকাউন্টে ঢুকে ↻ চাপুন। এই কন্টাক্টগুলো ফোন থেকে বদলানো যায় না।</p>
        </div>
    </div>
</x-filament-panels::page>
