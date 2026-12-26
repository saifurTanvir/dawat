<template>
    <!-- Owner, 11 Dec: one button, the QR and a link to copy — no long steps. -->
    <section class="pt-2 pb-6 text-center" aria-labelledby="install-title">
        <img src="/brand/lockup.png" alt="দাওয়াত — পাড়ার ঘরের খাবার" width="800" height="761" class="mx-auto w-36" />
        <h1 id="install-title" class="mt-3 font-serif text-2xl font-bold">দাওয়াত অ্যাপ ফোনে নিন</h1>

        <div v-if="install.standalone || install.installed" class="mt-5 rounded-[var(--radius-plate)] bg-leaf-soft p-4">
            <p class="font-semibold">✅ অ্যাপ ফোনে আছে — হোম স্ক্রিনে "দাওয়াত" চাপুন।</p>
        </div>
        <template v-else>
            <!-- Owner (26 Dec, F244): until the Play Store has it, Android phones get the real app as an APK. -->
            <template v-if="apk && install.platform !== 'ios'">
                <a :href="apk.url" class="btn-primary mt-5 w-full gap-2 text-lg" download>
                    <span aria-hidden="true">🤖</span> Android অ্যাপ নামান
                </a>
                <p class="mt-2 text-sm text-muted">{{ apkLine }}</p>
                <p class="mt-1 text-sm">নামানো শেষে ফাইলটা খুলে "ইনস্টল" চাপুন। ফোন "অজানা অ্যাপ" বললে "অনুমতি দিন"।</p>
                <p class="mt-4 text-sm text-muted">অথবা অ্যাপ না নামিয়ে:</p>
            </template>
            <a v-if="install.inAppBrowser && install.platform === 'android'" :href="chromeIntent" class="btn-primary mt-5 w-full gap-2 text-lg">
                <span aria-hidden="true">📲</span> অ্যাপ ইনস্টল করুন
            </a>
            <button v-else type="button" :class="apk && install.platform !== 'ios' ? 'btn-quiet mt-2 w-full gap-2 border border-rule' : 'btn-primary mt-5 w-full gap-2 text-lg'" @click="installNow">
                <span aria-hidden="true">📲</span> অ্যাপ ইনস্টল করুন
            </button>
            <p v-if="hint" class="mt-3 text-sm" role="status">{{ hint }}</p>
        </template>

        <img src="/app/qr.svg" alt="dawat.cloud/app-এর QR কোড" width="240" height="240" class="mx-auto mt-6 w-60 rounded-xl bg-white p-2" />
        <p class="mt-1 text-sm text-muted">ক্যামেরা দিয়ে স্ক্যান করুন</p>

        <div class="mt-4 flex flex-wrap justify-center gap-2">
            <button type="button" class="btn-quiet border border-rule" @click="copyLink">{{ copied ? 'লিংক কপি হয়েছে ✓' : 'লিংক কপি করুন' }}</button>
            <a :href="whatsappShare" target="_blank" rel="noopener" class="btn-quiet border border-rule">হোয়াটসঅ্যাপে পাঠান</a>
        </div>
        <p class="mt-2 text-sm text-muted">{{ appUrl.replace('https://', '') }}</p>
    </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { install, promptInstall } from '@/lib/pwa';

// Android opens this in Chrome (not Facebook's or WhatsApp's own browser, which cannot install).
const chromeIntent = `intent://${window.location.host}/app#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=${encodeURIComponent(window.location.origin + '/app')};end`;

const appUrl = `${window.location.origin}/app`;
const whatsappShare = 'https://wa.me/?text=' + encodeURIComponent(`দাওয়াত অ্যাপ ফোনে রাখুন — পাড়ার ঘরের খাবার: ${appUrl}`);
const copied = ref(false);
const apk = ref(null);
const bn = (v) => String(v).replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[d]);
const apkLine = computed(() => (apk.value ? `ফাইলের আকার ${bn(apk.value.size_mb)} MB · Play Store-এ আসার আগ পর্যন্ত এখান থেকে` : ''));
onMounted(async () => {
    try {
        const r = await fetch('/app/android/customer.json', { headers: { Accept: 'application/json' } });
        apk.value = r.ok ? (await r.json()).android : null;
    } catch {
        apk.value = null;
    }
});
const hint = ref('');

// One button for everyone: the browser's own install dialog where it has one, else one short line.
async function installNow() {
    hint.value = '';
    if (install.canPrompt) {
        await promptInstall();
        return;
    }
    hint.value = install.platform === 'ios'
        ? 'Safari-তে নিচের শেয়ার (⬆️) চাপুন → "Add to Home Screen"।'
        : install.inAppBrowser
          ? 'ওপরের ⋮ চাপুন → "Chrome-এ খুলুন", তারপর আবার এই বোতাম।'
          : 'ওপরের ⋮ চাপুন → "অ্যাপ ইনস্টল করুন"। আগেই ইনস্টল করা থাকলে হোম স্ক্রিনে "দাওয়াত" আছে।';
}

async function copyLink() {
    try {
        await navigator.clipboard.writeText(appUrl);
        copied.value = true;
    } catch {
        window.prompt('লিংকটা কপি করুন', appUrl);
    }
}
</script>
