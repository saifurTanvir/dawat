<template>
    <!-- F210 (owner, 18 Dec): "এখন" — only the job at hand, nothing else, so she is never confused.
         The whole day is under "আজ" (/cook/today). -->
    <section class="pt-2" aria-labelledby="now-title">
        <CookTabs />
        <h1 id="now-title" class="sr-only">এখন</h1>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error && !day" class="error-text" role="alert">{{ error }}</p>

        <div v-else-if="kitchen && kitchen.status !== 'approved'" class="rounded-[var(--radius-plate)] bg-plate p-5">
            <p class="font-semibold">{{ kitchen.display_name }}</p>
            <p class="mt-2 text-muted">আপনার নিবন্ধন হয়েছে। দাওয়াত টিম শিগগির ফোন করে কথা বলে চালু করে দেবে।</p>
        </div>

        <template v-else-if="day">
            <p v-for="t in day.offers || []" :key="t" class="mb-3 rounded-xl border-2 border-leaf bg-leaf-soft p-3 text-sm font-semibold text-leaf-deep">🎁 অফার · {{ t }}</p>
            <p v-if="message" class="mb-4 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
            <p v-if="error" class="error-text mb-4" role="alert">{{ error }}</p>

            <!-- Nothing to do right now -->
            <div v-if="!jobs.length" class="rounded-[var(--radius-plate)] bg-plate p-5">
                <p class="text-lg font-semibold">এখন আপনার কোনো কাজ নেই। 👍</p>
                <ul v-if="next.length" class="mt-2 space-y-1 text-sm text-muted">
                    <li v-for="n in next" :key="n">{{ n }}</li>
                </ul>
                <RouterLink to="/cook/today" class="btn-quiet mt-4 w-full border border-rule">আজকের সব দেখুন</RouterLink>
            </div>

            <article v-for="j in jobs" :key="j.key" class="mb-4 overflow-hidden rounded-[var(--radius-plate)] border-2 bg-plate" :class="mealTone(j.slot.meal_slot).border">
                <div class="px-4 py-3" :class="mealTone(j.slot.meal_slot).head">
                    <h2 class="text-lg font-bold">{{ j.title }}</h2>
                    <p v-if="j.sub" class="text-sm">{{ j.sub }}</p>
                    <p v-if="j.slot.cook_offer" class="text-sm font-semibold">🎁 অফার: {{ j.slot.cook_offer }}</p>
                </div>
                <div class="p-4">
                    <!-- Food ready -->
                    <template v-if="j.kind === 'ready'">
                        <button type="button" class="btn-primary w-full text-lg" :disabled="busy === `ready-${j.slot.meal_slot}`" @click="ready(j.slot)">✅ খাবার তৈরি</button>
                        <p class="mt-2 text-sm text-muted">রান্না শেষ হলে চাপুন — এলাকা ম্যানেজার জানবেন। {{ j.slot.ready_to }}-এর মধ্যে চাপতে হবে।</p>
                    </template>
                    <!-- Dish and price -->
                    <MenuSlotForm
                        v-else
                        :slot="j.slot"
                        :fees="day.fees"
                        :menu-until="day.menu_until"
                        endpoint="/my/day/menu"
                        :question="j.question"
                        :plates-field="j.platesField"
                        @sent="onSent"
                        @failed="(e) => (error = errorMessage(e))"
                    />
                </div>
            </article>

            <PushToggle class="mt-6" off-title="সকালে মনে করিয়ে দেওয়া আর জরুরি খবর ফোনে পেতে চালু করুন" />
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import CookTabs from '@/components/CookTabs.vue';
import MenuSlotForm from '@/components/MenuSlotForm.vue';
import PushToggle from '@/components/PushToggle.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { mealTone } from '@/lib/mealTone';
import { useAuthStore } from '@/stores/auth';

const auth = useAuthStore();
const router = useRouter();
const loading = ref(true);
const day = ref(null);
const kitchen = ref(null);
const error = ref('');
const message = ref('');
const busy = ref('');

/** Only what she can and should do right now, the earliest deadline first. */
const jobs = computed(() => {
    const d = day.value;
    if (!d) return [];
    const out = [];
    const today = d.today?.serving ? (d.today.slots ?? []) : [];
    // 1. Today's dish and price, not sent yet (until the morning cut-off)
    for (const s of today) {
        if (s.can_send && !s.menu) out.push({ key: `menu-${s.meal_slot}`, kind: 'menu', slot: s, title: `আজ ${s.label}ে কী রাঁধছেন?`, sub: `${bn(s.people)} জন গ্রাহক · ${bn(s.plates)} প্লেট`, question: `আজ ${s.label}ে যা রাঁধছেন`, platesField: null });
    }
    // 2. Food ready, while its window is open
    for (const s of today) {
        if (!s.ready_at && s.ready_open && s.can_ready && !d.meals?.[s.meal_slot]?.done) {
            out.push({ key: `ready-${s.meal_slot}`, kind: 'ready', slot: s, title: `${s.label}ের খাবার তৈরি হলে চাপুন`, sub: `${bn(s.people)} জন গ্রাহক · ${bn(s.plates)} প্লেট` });
        }
    }
    // 3. Tomorrow's dish and price, not sent yet
    if (d.tomorrow?.serving) {
        for (const s of d.tomorrow.slots ?? []) {
            if (!s.can_send || s.menu) continue;
            out.push({
                key: `t-${s.meal_slot}`,
                kind: 'menu',
                slot: s,
                title: s.fixed_price ? `কাল ${s.label}ে কী রান্না করবেন?` : `কাল ${s.label}ে কী রান্না করবেন? দাম কত?`, // F262
                sub: `${d.menu_until}-এর মধ্যে পাঠান`,
                question: `কাল ${s.label}ে কী রান্না করবেন?`,
                platesField:
                    s.free > 0
                        ? { name: 'extra_plates', label: 'আশেপাশের সবার জন্য বাড়তি প্লেট (ইচ্ছা হলে)', min: 0, max: s.free, value: s.extra, hint: `নিয়মিত গ্রাহকের পরে আপনি সর্বোচ্চ ${bn(s.free)}টা বাড়তি প্লেট দিতে পারেন।` }
                        : null,
            });
        }
    }
    return out;
});

/** With nothing to do now: when the next job comes. */
const next = computed(() => {
    const d = day.value;
    if (!d?.today?.serving) return [];
    return (d.today.slots ?? [])
        .filter((s) => !s.ready_at && !s.ready_open && s.ready_from && !d.meals?.[s.meal_slot]?.done)
        .map((s) => `${s.label}: ${s.ready_from} থেকে ${s.ready_to}-এর মধ্যে “খাবার তৈরি” চাপবেন।`);
});

function onSent(data) {
    error.value = '';
    day.value = data.data;
    message.value = data.message;
}

async function ready(s) {
    error.value = '';
    message.value = '';
    busy.value = `ready-${s.meal_slot}`;
    try {
        const { data } = await api.post('/my/day/ready', { meal_slot: s.meal_slot });
        day.value = data.data;
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = '';
    }
}

onMounted(async () => {
    // No kitchen yet: the sign-up page.
    if (auth.user && !auth.user.kitchen) {
        router.replace('/cook/join');
        return;
    }
    try {
        kitchen.value = (await api.get('/kitchen')).data.data;
        if (kitchen.value.status === 'approved') day.value = (await api.get('/my/day')).data.data;
    } catch (e) {
        if (e.response?.status === 404) router.replace('/cook/join');
        else error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
