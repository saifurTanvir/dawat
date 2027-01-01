<template>
    <section class="pt-2" aria-labelledby="meals-title">
        <CustomerTabs />
        <h1 id="meals-title" class="sr-only">আজকের খাবার</h1>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error && !day" class="error-text" role="alert">{{ error }}</p>

        <template v-else-if="day">
            <p v-if="message" class="mb-4 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
            <p v-if="error" class="error-text mb-4" role="alert">{{ error }}</p>

            <!-- Not running: say why, and the way back -->
            <div v-if="day.status === 'stopped'" class="rounded-[var(--radius-plate)] bg-plate p-5">
                <p class="font-semibold">আপনার নিয়মিত খাবার এখন বন্ধ আছে।</p>
                <RouterLink to="/regular/join" class="btn-primary mt-3">আবার চালু করতে চাই</RouterLink>
            </div>
            <p v-else-if="!day.paired" class="rounded-[var(--radius-plate)] bg-turmeric-soft p-4">
                আপনার জন্য গৃহিণী ঠিক করা হচ্ছে। ঠিক হলেই জানানো হবে।
            </p>

            <RouterLink v-if="day.needs_days" to="/regular/settings" class="mt-3 block rounded-[var(--radius-plate)] border-2 border-chili bg-plate p-4">
                <span class="block font-semibold text-chili">কোনো বার বাছাই করা নেই, তাই খাবার আসবে না।</span>
                <span class="text-sm">সেটিংসে গিয়ে কোন কোন বারে খাবার নেবেন বেছে দিন ›</span>
            </RouterLink>

            <!-- F171 (owner, 8 Dec): once today's food has come, tomorrow moves up and today folds to one line per meal. -->
            <div class="flex flex-col">
            <!-- Today -->
            <section class="mt-4 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="today-h" :style="{ order: todayDone ? 2 : 1 }">
                <h2 id="today-h" class="font-semibold">আজ</h2>
                <p v-if="!day.today.length" class="mt-1 text-muted">আজ আপনার কোনো খাবার আসছে না।</p>
                <!-- F209 (owner, 18 Dec): each meal under its own coloured header; a finished meal folds into it, only the current one is open. -->
                <div v-for="o in day.today" :key="o.id" class="mt-3 overflow-hidden rounded-xl border" :class="mealTone(o.meal_slot).border">
                    <details v-if="o.done" class="group">
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-3 py-2.5" :class="mealTone(o.meal_slot).head">
                            <span class="font-semibold">{{ o.status === 'delivered' ? '✅' : '⚠️' }} {{ mealName(o) }} · {{ o.status_label }}</span>
                            <span class="shrink-0 text-sm" aria-hidden="true"><span class="group-open:hidden">খুলুন ▾</span><span class="hidden group-open:inline">বন্ধ ▴</span></span>
                        </summary>
                        <p class="px-3 py-2 text-sm text-muted"><template v-if="o.title">{{ o.title }} · </template><PriceTag :total="o.total_paisa" :full="o.full_paisa" :off="o.offer_paisa" :chip="false" /><span v-if="o.loyalty_paisa" class="text-leaf-deep"> ⭐ {{ bn(o.loyalty_no) }} নম্বর খাবারের ছাড়: {{ taka(o.loyalty_paisa) }}</span><span v-if="o.offer_paisa > (o.loyalty_paisa || 0)" class="text-leaf-deep"> 🎁 অফার: {{ taka(o.offer_paisa - (o.loyalty_paisa || 0)) }} ছাড়</span><template v-if="o.plates > 1"> · {{ bn(o.plates) }} প্লেট</template></p>
                    </details>
                    <template v-else>
                        <div class="px-3 py-2.5" :class="mealTone(o.meal_slot).head">
                            <p class="flex items-baseline justify-between gap-3">
                                <span class="font-bold">{{ mealName(o) }}</span>
                                <span class="shrink-0 text-right font-bold"><template v-if="o.estimate">আনুমানিক </template><PriceTag :total="o.total_paisa" :full="o.full_paisa" :off="o.offer_paisa" /></span>
                            </p>
                            <p v-if="o.title" class="text-sm">{{ o.title }}</p>
                            <p v-if="o.loyalty_paisa" class="text-sm font-semibold text-leaf-deep">⭐ আপনার {{ bn(o.loyalty_no) }} নম্বর খাবার — {{ taka(o.loyalty_paisa) }} ছাড়</p>
                        </div>
                        <div class="px-3 py-3">
                            <p class="text-sm text-muted">{{ o.status_label }}<template v-if="o.plates > 1"> · {{ bn(o.plates) }} প্লেট</template></p>
                            <p v-if="o.estimate" class="mt-1 text-xs text-muted">ডেলিভারি চার্জের জন্য দাম একটু কম-বেশি হতে পারে — বক্স অফিসে পৌঁছালে ঠিক হবে, সাধারণত কমই হয়।</p>
                            <p v-if="o.spot" class="mt-2 inline-block rounded-lg border-2 border-leaf px-3 py-1 font-semibold text-leaf">অফিসে আপনার বক্স: {{ o.spot }}</p>
                            <div v-if="o.delivery_code" class="mt-3 rounded-xl border-2 border-dashed border-leaf bg-leaf-soft p-3 text-center">
                                <p class="text-xs font-semibold text-leaf-deep">ডেলিভারি কোড</p>
                                <p class="text-3xl font-bold tracking-[0.3em] text-leaf-deep">{{ bn(o.delivery_code) }}</p>
                                <p class="mt-1 text-xs text-muted">খাবার হাতে পেলে এলাকা ম্যানেজারকে এই কোডটা বলবেন</p>
                            </div>
                            <div v-if="o.can_accept" class="mt-2 rounded-lg bg-turmeric-soft p-3 text-sm">
                                <p>আজকের দাম আপনার ঠিক করা সীমার বেশি। নেবেন?</p>
                                <button type="button" class="btn-primary mt-2" :disabled="busy === `accept-${o.id}`" @click="accept(o)">হ্যাঁ, নেব</button>
                            </div>
                        </div>
                    </template>
                </div>
            </section>

            <!-- Tomorrow: each meal, take it or not — until midnight -->
            <section v-if="day.status !== 'stopped'" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="tomorrow-h" :style="{ order: todayDone ? 1 : 2 }">
                <!-- F209 (owner, 18 Dec): folded by default (food comes anyway); a one-line summary, tap to change. -->
                <details class="group" :open="tomorrowOpen">
                <summary class="flex cursor-pointer list-none items-start justify-between gap-3">
                    <span>
                        <h2 id="tomorrow-h" class="font-semibold">{{ day.tomorrow.label }}: খাবার নেবেন?</h2>
                        <span class="mt-1 block text-sm text-muted">{{ tomorrowSummary }}</span>
                    </span>
                    <span class="shrink-0 text-sm font-semibold text-leaf" aria-hidden="true"><span class="group-open:hidden">বদলান ▾</span><span class="hidden group-open:inline">বন্ধ ▴</span></span>
                </summary>

                <p v-if="day.tomorrow.day_off" class="mt-2 text-muted">
                    এই দিন সেটিংসে বন্ধ করা আছে — দুই বেলার কোনো খাবার আসবে না।
                    <RouterLink to="/regular/settings" class="font-semibold text-leaf underline">বদলান</RouterLink>
                </p>
                <p v-else-if="day.tomorrow.not_a_day" class="mt-2 text-muted">
                    কাল আপনার খাবারের বার না।
                    <RouterLink to="/regular/settings" class="font-semibold text-leaf underline">বার বদলান</RouterLink>
                </p>
                <template v-else-if="!day.needs_days">
                    <div v-for="m in day.tomorrow.meals" :key="m.meal_slot" class="mt-3">
                        <p :id="`t-${m.meal_slot}`" class="mb-1 text-sm font-semibold">{{ m.label }}</p>
                        <!-- F162: the cook's dish and price for tomorrow, sent the evening before. -->
                        <p v-if="m.menu" class="mb-2 rounded-xl bg-leaf-soft px-3 py-2 text-sm">
                            🍛 {{ m.menu }} · <span class="font-semibold"><template v-if="m.estimate">আনুমানিক </template><s v-if="m.offer_taka" class="font-normal text-chili decoration-2">৳{{ bn(m.full_taka) }}</s> ৳{{ bn(m.price_taka) }}</span>
                            <span v-if="m.offer_taka" class="block text-xs font-semibold text-leaf-deep">🎁 অফার: ৳{{ bn(m.offer_taka) }} ছাড়</span>
                            <span v-if="m.estimate" class="mt-1 block text-xs text-muted">ডেলিভারি চার্জের জন্য একটু কম-বেশি হতে পারে, সাধারণত কমই হয়।</span>
                            <span v-if="m.over_limit" class="mt-1 block font-semibold text-chili">দাম আপনার ঠিক করা সর্বোচ্চ দামের বেশি। না নিতে চাইলে "নেব না" চাপুন।</span>
                        </p>
                        <p v-else class="mb-2 text-sm text-muted">কাল কী খাবার আর দাম কত, আজ {{ day.tomorrow.menu_at }} জানা যাবে।</p>
                        <div class="grid grid-cols-2 gap-2" role="radiogroup" :aria-labelledby="`t-${m.meal_slot}`">
                            <button
                                v-for="opt in [{ v: true, t: 'নেব' }, { v: false, t: 'নেব না' }]"
                                :key="String(opt.v)"
                                type="button"
                                role="radio"
                                :aria-checked="m.taking === opt.v"
                                class="min-h-12 rounded-xl border-2 px-3 font-semibold"
                                :class="m.taking === opt.v ? (opt.v ? 'border-leaf bg-leaf text-white' : 'border-chili bg-chili text-white') : 'border-rule bg-steel text-ink'"
                                :disabled="busy === m.meal_slot || day.tomorrow.open === false"
                                @click="setTomorrow(m, opt.v)"
                            >
                                {{ opt.t }}
                            </button>
                        </div>
                    </div>
                    <p v-if="day.tomorrow.open === false" class="locked-note mt-2 text-sm">
                        কালকের কথা আজ {{ day.tomorrow.until_of }} মধ্যে জানাতে হয়। এখন বদলাতে এলাকা ম্যানেজারকে ফোন করুন।
                    </p>
                    <!-- F266: where a yes is needed, nothing pressed means no food -->
                    <p v-else-if="day.tomorrow.must_confirm" class="mt-2 text-sm font-semibold text-chili">
                        {{ day.tomorrow.until || 'রাত ১২টা' }} মধ্যে “নেব” চাপুন — না চাপলে কাল খাবার যাবে না।
                    </p>
                    <p v-else class="mt-2 text-sm text-muted">{{ day.tomorrow.until || 'রাত ১২টা' }} পর্যন্ত বদলাতে পারবেন। কিছু না চাপলে খাবার আসবে।</p>
                </template>
                </details>
            </section>
            </div>

            <LoyaltyCard class="mt-4" />

            <!-- Who brings it -->
            <div v-if="day.shahidar" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-5">
                <p class="text-sm text-muted">আপনার এলাকা ম্যানেজার</p>
                <p class="text-lg font-semibold">{{ day.shahidar.name }}</p>
                <a :href="`tel:${day.shahidar.phone}`" class="btn-primary mt-3">কল করুন · {{ bn(day.shahidar.phone) }}</a>
            </div>

            <PushToggle class="mt-6" off-title="খাবারের খবর ফোনে পেতে চালু করুন" />
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import CustomerTabs from '@/components/CustomerTabs.vue';
import PushToggle from '@/components/PushToggle.vue';
import LoyaltyCard from '@/components/LoyaltyCard.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';
import { mealTone } from '@/lib/mealTone';
import PriceTag from '@/components/PriceTag.vue';

const router = useRouter();
const loading = ref(true);
const day = ref(null);
// F171: today is over once every meal today has come (or could not) — or there is none.
const todayDone = computed(() => (day.value?.today ?? []).every((o) => o.done));
const error = ref('');

const mealName = (o) => (o.meal_slot === 'lunch' ? 'দুপুরের খাবার' : o.meal_slot === 'dinner' ? 'রাতের খাবার' : o.meal);

// F209: tomorrow opens by itself only when something needs them (price over their limit; F266: not answered yet).
const tomorrowOpen = computed(() => (day.value?.tomorrow?.meals ?? []).some((m) => m.over_limit || (m.taking === null && day.value?.tomorrow?.open)));
const tomorrowSummary = computed(() => {
    const t = day.value?.tomorrow;
    if (!t) return '';
    if (t.day_off || t.not_a_day || day.value.needs_days) return 'খাবার আসবে না';
    return (t.meals ?? []).map((m) => `${m.label} ${m.taking === null ? '? এখনো জানাননি' : m.taking ? '✓ নেবেন' : '✗ নেবেন না'}`).join(' · ');
});
const message = ref('');
const busy = ref('');

async function run(key, fn) {
    error.value = '';
    message.value = '';
    busy.value = key;
    try {
        const { data } = await fn();
        day.value = data.data;
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = '';
    }
}

async function setTomorrow(m, taking) {
    if (m.taking === taking) return;
    const when = `${day.value.tomorrow.label} ${m.label}ে`;
    const ok = await ask(taking ? `${when} খাবার নেবেন?` : `${when} খাবার নেবেন না?`, taking ? { yes: 'হ্যাঁ, নেব', no: 'ফিরে যাই' } : { yes: 'না, নেব না', no: 'ফিরে যাই', danger: true });
    if (!ok) return;
    run(m.meal_slot, () => api.put('/my/meals/tomorrow', { meal_slot: m.meal_slot, taking }));
}

const accept = (o) => run(`accept-${o.id}`, () => api.post(`/my/meals/orders/${o.id}/accept`));

onMounted(async () => {
    try {
        day.value = (await api.get('/my/meals')).data.data;
    } catch (e) {
        // Not a regular customer yet: the sign-up form.
        if (e.response?.status === 404) router.replace('/regular/join');
        else error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
