<template>
    <section class="pt-2" aria-labelledby="am-title">
        <AmTabs :alerts="{ '/shahidar/boxes': lowBoxes }" />
        <h1 id="am-title" class="sr-only">আজকের কাজ</h1>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error && !day" class="error-text" role="alert">{{ error }}</p>

        <template v-else-if="day">
            <p v-if="message" class="mb-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
            <p v-if="error" class="error-text mb-3" role="alert">{{ error }}</p>

            <!-- Stickers: one tap for every box still without one; afterwards just a small link -->
            <button v-if="freshStickers" type="button" class="btn-primary mb-4" :disabled="busy === 'print'" @click="printStickers">
                🖨️ {{ busy === 'print' ? 'তৈরি হচ্ছে…' : `এখনকার সব বক্সের স্টিকার প্রিন্ট করুন (${bn(freshStickers)}টা)` }}
            </button>
            <p v-else-if="printed.length" class="mb-4 text-sm">
                🖨️ স্টিকার প্রিন্ট হয়েছে ·
                <a :href="printed[0].url" target="_blank" rel="noopener" class="font-semibold text-leaf underline">আবার প্রিন্ট করুন</a>
            </p>

            <!-- Owner, 8 Dec: box stock lives on its own tab ("বক্সের হিসাব", a red count there), not here. -->

            <!-- Cooks who have not said what they cook -->
            <div v-if="waiting.length" class="mb-4 rounded-[var(--radius-plate)] border-2 border-chili bg-plate p-4" role="alert">
                <p class="font-semibold text-chili">{{ bn(waiting.length) }}টা বেলার কালকের খাবার এখনো আসেনি ({{ day.waiting_until }}-এর মধ্যে দিতে হবে)</p>
                <ul class="mt-2 space-y-2">
                    <li v-for="w in waiting" :key="w.key" class="flex items-center justify-between gap-2">
                        <span class="text-sm"><strong>{{ w.kitchen }}</strong> · {{ w.meal_slot_label }}</span>
                        <span class="flex shrink-0 gap-2">
                            <a :href="`tel:${w.kitchen_phone}`" class="rounded-lg border-2 border-leaf px-3 py-1 text-sm font-semibold text-leaf">কল</a>
                            <RouterLink :to="`/shahidar/people?cook=${w.kitchen_id}`" class="rounded-lg bg-leaf px-3 py-1 text-sm font-semibold text-white">এঁর হয়ে পাঠান</RouterLink>
                        </span>
                    </li>
                </ul>
            </div>

            <!-- F171: every box of today cleared — tomorrow is what's at hand -->
            <p v-if="(count('lunch') || count('dinner')) && ['lunch', 'dinner'].every((s) => !count(s) || isDone(s))" class="mb-3 rounded-[var(--radius-plate)] bg-leaf-soft p-4 font-semibold text-leaf-deep" role="status">
                ✅ আজকের সব বক্সের কাজ শেষ। এখন কালকের দিকে নজর দিন।
            </p>

            <!-- Which meal -->
            <div class="mb-3 grid grid-cols-2 gap-2" role="radiogroup" aria-label="বেলা">
                <button
                    v-for="m in MEALS"
                    :key="m.value"
                    type="button"
                    role="radio"
                    :aria-checked="meal === m.value"
                    class="min-h-11 rounded-xl border-2 font-semibold"
                    :class="meal === m.value ? 'border-leaf bg-leaf text-white' : 'border-rule bg-plate text-ink'"
                    @click="
                        meal = m.value;
                        chosen = true;
                    "
                >
                    {{ isDone(m.value) ? '✅ ' : '' }}{{ m.label }} ({{ bn(count(m.value)) }})
                </button>
            </div>
            <p class="mb-3 text-sm text-muted">
                আজ {{ mealLabel }}ে {{ bn(count(meal)) }}টা বক্স · {{ bn(offices.length) }}টা অফিস · {{ bn(homes.length) }}টা বাড়ি
            </p>

            <p v-if="!count(meal)" class="rounded-[var(--radius-plate)] bg-plate p-5 text-muted">আজ {{ mealLabel }}ে আপনার কোনো বক্স নেই।</p>

            <!-- On-demand: sold today from the feed or asked by a customer — bold, first, so none is missed. -->
            <p v-if="onDemandLeft" class="mb-3 rounded-[var(--radius-plate)] border-2 border-turmeric bg-turmeric-soft p-3 font-bold" role="alert">
                🛍️ অন ডিমান্ড {{ bn(onDemandLeft) }}টা বক্স — এগুলোও দিতে হবে
            </p>

            <!-- F171 (owner, 8 Dec): a meal whose every box is cleared folds to one line; tap to open it again. -->
            <component :is="mealDone ? 'details' : 'div'" :class="mealDone ? 'mb-3 rounded-[var(--radius-plate)] bg-plate p-4' : ''">
            <summary v-if="mealDone" class="cursor-pointer font-semibold text-leaf-deep">{{ doneLine }} <span class="text-sm font-normal text-muted">(খুলে দেখুন)</span></summary>
            <!-- Offices: one round each. Owner, 8 Dec: the one to do now on top, finished ones fold away at the bottom. -->
            <article
                v-for="(d, i) in officesOrdered"
                :key="d.id"
                class="mb-3 rounded-[var(--radius-plate)] bg-plate"
                :class="d.done ? 'p-3 opacity-75' : i === 0 ? 'p-4 ring-2 ring-leaf' : 'p-4'"
            >
                <p v-if="!d.done && i === 0" class="mb-1 text-xs font-bold text-leaf-deep">▶ এখন এটা</p>
                <div v-if="d.done" class="flex items-center justify-between gap-3">
                    <p class="font-semibold">🏢 {{ d.company }} <span class="text-sm font-normal text-muted">· {{ bn(d.boxes) }}টা বক্স</span></p>
                    <span class="shrink-0 rounded-full bg-leaf-soft px-3 py-1 text-sm font-semibold text-leaf-deep">✅ কাজ শেষ</span>
                </div>
                <template v-else>
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="font-semibold">🏢 {{ d.company }}</p>
                        <p class="text-sm text-muted">{{ bn(d.boxes) }}টা বক্স · {{ bn(d.kitchens.length) }} জন গৃহিণী</p>
                    </div>
                    <span v-if="d.done" class="shrink-0 rounded-full bg-leaf-soft px-3 py-1 text-sm font-semibold text-leaf-deep">✅ পৌঁছেছে</span>
                    <span v-else class="shrink-0 rounded-full bg-steel px-3 py-1 text-sm">রেডি {{ bn(readyCount(d)) }}/{{ bn(d.kitchens.length) }}</span>
                </div>
                <ul class="mt-2 flex flex-wrap gap-1 text-xs">
                    <li v-for="k in d.kitchens" :key="k.id" class="rounded-full px-2 py-0.5" :class="k.ready ? 'bg-leaf-soft text-leaf-deep' : 'bg-steel text-muted'">
                        {{ k.ready ? '✅' : '⏳' }} {{ k.name }}
                    </li>
                </ul>
                <RouterLink :to="{ name: 'shahidar-round', params: { id: d.id } }" class="btn-primary mt-3">
                    {{ d.picked || d.delivered ? 'রাউন্ড চালিয়ে যান' : 'রাউন্ড শুরু করুন' }}
                </RouterLink>
                </template>
            </article>

            <!-- Home deliveries: pick up at the cook, hand over at the door -->
            <article
                v-for="o in homesOrdered"
                :key="o.id"
                class="mb-3 rounded-[var(--radius-plate)] bg-plate p-4"
                :class="o.kind === 'oneoff' && o.status !== 'delivered' ? 'border-2 border-turmeric' : ''"
            >
                <p v-if="o.kind === 'oneoff' && o.status !== 'delivered'" class="mb-1 text-sm font-bold text-chili">🛍️ অন ডিমান্ড বিক্রি — এটাও দিতে হবে</p>
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p :class="o.kind === 'oneoff' && o.status !== 'delivered' ? 'font-bold' : 'font-semibold'">🏠 {{ o.customer.name }}</p>
                        <p class="text-sm text-muted">{{ o.customer.address }}</p>
                    </div>
                    <span class="shrink-0 rounded-full px-3 py-1 text-sm" :class="o.status === 'delivered' ? 'bg-leaf-soft font-semibold text-leaf-deep' : 'bg-steel'">
                        {{ o.status === 'delivered' ? '✅ পৌঁছেছে' : o.status_label }}
                    </span>
                </div>

                <!-- 1. Pick up -->
                <template v-if="o.status === 'booked'">
                    <p class="mt-2 text-sm">
                        গৃহিণী: <strong>{{ o.kitchen.name }}</strong>
                        <a v-if="o.kitchen.map_url" :href="o.kitchen.map_url" target="_blank" rel="noopener" class="ml-1 font-semibold text-leaf underline">ম্যাপ</a>
                        <a :href="`tel:${o.kitchen.phone}`" class="ml-2 font-semibold text-leaf underline">কল</a>
                    </p>
                    <button type="button" class="btn-primary mt-3" :disabled="busy === o.id" @click="act(o, 'pickup', {}, 'বক্স তোলা হলো।')">গৃহিণীর কাছ থেকে বক্স তুলেছি</button>
                </template>

                <!-- 2. Hand over -->
                <template v-else-if="o.status === 'picked_up'">
                    <p class="mt-2 text-sm">
                        <a v-if="o.customer.map_url" :href="o.customer.map_url" target="_blank" rel="noopener" class="font-semibold text-leaf underline">গ্রাহকের ম্যাপ</a>
                        <a :href="`tel:${o.customer.phone}`" class="ml-2 font-semibold text-leaf underline">কল</a>
                    </p>
                    <form class="mt-3 space-y-2" @submit.prevent="deliver(o)">
                        <label :for="`code-${o.id}`" class="block text-sm font-semibold">গ্রাহকের ৪ অঙ্কের কোড</label>
                        <input :id="`code-${o.id}`" v-model="codes[o.id]" class="field text-2xl tracking-widest" inputmode="numeric" maxlength="4" autocomplete="off" placeholder="••••" />
                        <label v-if="!o.pays_by_bill" class="flex min-h-11 items-center gap-2 rounded-xl bg-steel px-3 font-semibold">
                            <input v-model="cash[o.id]" type="checkbox" class="size-5" />
                            টাকা পেয়েছি · {{ taka(o.total_paisa) }}
                        </label>
                        <p v-else class="text-sm text-muted">বিলে যোগ হবে — টাকা নেবেন না।</p>
                        <button type="submit" class="btn-primary" :disabled="busy === o.id || !(codes[o.id] || '').trim()">কোড দিয়ে বক্স দিয়েছি</button>
                        <button type="button" class="btn-quiet w-full border-2 border-turmeric font-semibold" :disabled="busy === o.id" @click="deliver(o, true)">কোড ছাড়া দিয়ে দিয়েছি</button>
                        <button type="button" class="w-full text-sm text-chili underline" @click="fail(o)">পৌঁছানো গেল না</button>
                    </form>
                </template>

                <!-- 3. Done: money still to take? -->
                <template v-else-if="o.status === 'delivered' && !o.pays_by_bill && !o.paid">
                    <button type="button" class="btn-quiet mt-3 w-full border-2 border-leaf font-semibold text-leaf-deep" :disabled="busy === o.id" @click="paid(o)">
                        ✔ টাকা পেয়েছি · {{ taka(o.total_paisa) }}
                    </button>
                </template>
            </article>
            </component>

            <PushToggle class="mt-6" off-title="নতুন বক্স আর জরুরি খবর ফোনে পেতে চালু করুন" />
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AmTabs from '@/components/AmTabs.vue';
import PushToggle from '@/components/PushToggle.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';

const MEALS = [
    { value: 'lunch', label: 'দুপুর' },
    { value: 'dinner', label: 'রাত' },
];

const loading = ref(true);
const day = ref(null);
const error = ref('');
const message = ref('');
const busy = ref(null);
const printed = ref([]);
const lowBoxes = ref(0);
const codes = reactive({});
const cash = reactive({});
// F171: the meal at hand — the first with boxes not yet cleared (set when the day loads).
const meal = ref('lunch');
const chosen = ref(false);
// Cleared: delivered with the money settled, could not be delivered, or cancelled (worked out here so it
// folds the moment the last box is marked).
const cleared = (o) => o.status === 'cancelled' || o.status === 'failed' || (o.status === 'delivered' && (o.pays_by_bill || o.paid));
const isDone = (slot) => {
    const mine = (day.value?.orders ?? []).filter((o) => o.meal_slot === slot && o.status !== 'cancelled');
    return mine.length > 0 && mine.every(cleared);
};
const mealDone = computed(() => isDone(meal.value));
const doneLine = computed(() => {
    const mine = (day.value?.orders ?? []).filter((o) => o.meal_slot === meal.value && o.status !== 'cancelled');
    const got = mine.filter((o) => o.status === 'delivered').length;
    const failed = mine.length - got;
    return `✅ ${mealLabel.value} শেষ · ${bn(got)}/${bn(mine.length)} বক্স পৌঁছেছে${failed ? ` · ${bn(failed)}টা পৌঁছানো যায়নি` : ''}`;
});
const mealLabel = computed(() => MEALS.find((m) => m.value === meal.value).label);

const live = (o) => o.status !== 'cancelled';
const count = (slot) => (day.value?.orders ?? []).filter((o) => o.meal_slot === slot && live(o)).length;
const offices = computed(() => (day.value?.office_drops ?? []).filter((d) => d.meal_slot === meal.value && d.boxes));
const homes = computed(() => (day.value?.orders ?? []).filter((o) => o.meal_slot === meal.value && !o.office_drop_id && live(o) && o.status !== 'failed'));
const readyCount = (d) => d.kitchens.filter((k) => k.ready).length;
// Not finished first, keeping their order; finished at the bottom.
const officesOrdered = computed(() => [...offices.value.filter((d) => !d.done), ...offices.value.filter((d) => d.done)]);
const homeDone = (o) => o.status === 'delivered' && (o.pays_by_bill || o.paid);
const homesOrdered = computed(() => {
    const rank = (o) => (homeDone(o) ? 2 : o.kind === 'oneoff' ? 0 : 1);
    return [...homes.value].sort((a, b) => rank(a) - rank(b));
});
const onDemandLeft = computed(() => homes.value.filter((o) => o.kind === 'oneoff' && o.status !== 'delivered').length);
const freshStickers = computed(() => (day.value?.orders ?? []).filter((o) => ['booked', 'picked_up'].includes(o.status) && !o.sticker).length);

// One line per cook and meal still to send — only until 10am; after that it goes out by itself.
// F171: tomorrow's dishes still to come (the server lists them from 3pm until the menu deadline).
const waiting = computed(() => {
    const seen = new Map();
    for (const w of day.value?.waiting ?? []) {
        const key = `${w.kitchen_id}-${w.meal_slot}`;
        if (!seen.has(key)) seen.set(key, { ...w, key });
    }
    return [...seen.values()];
});

async function load() {
    const { data } = await api.get('/shahidar/today');
    day.value = data.data;
    if (!chosen.value) meal.value = ['lunch', 'dinner'].includes(data.data.focus) ? data.data.focus : count('dinner') ? 'dinner' : 'lunch';
}

async function act(o, what, body = {}, okText = '') {
    error.value = '';
    message.value = '';
    busy.value = o.id;
    try {
        const { data } = await api.post(`/shahidar/orders/${o.id}/${what}`, body);
        const i = day.value.orders.findIndex((x) => x.id === o.id);
        if (i >= 0) day.value.orders.splice(i, 1, data.data);
        message.value = okText || data.message;
        return true;
    } catch (e) {
        error.value = errorMessage(e);
        return false;
    } finally {
        busy.value = null;
    }
}

async function deliver(o, withoutCode = false) {
    const code = withoutCode ? '' : (codes[o.id] || '').trim();
    if (!code && !(await ask('কোড ছাড়া দিলে এই বক্সের দায়িত্ব আপনার — কোনো ঝামেলা হলে আপনাকে জিজ্ঞেস করা হবে। দিয়ে দিয়েছেন?', { yes: 'হ্যাঁ, কোড ছাড়া দিয়েছি', no: 'ফিরে যাই', danger: true }))) return;
    await act(o, 'deliver', { ...(code ? { code } : {}), cash_received: !!cash[o.id] });
}

async function paid(o) {
    if (!(await ask(`${o.customer.name}-এর কাছ থেকে ${taka(o.total_paisa)} পেয়েছেন?`, { yes: 'হ্যাঁ, পেয়েছি' }))) return;
    act(o, 'paid');
}

async function fail(o) {
    const reason = window.prompt('কী হয়েছিল? (যেমন: বাসায় কেউ নেই)');
    if (reason) act(o, 'fail', { reason });
}

async function printStickers() {
    error.value = '';
    busy.value = 'print';
    // Opened now, filled after the reply — a tab opened later is blocked as a popup.
    const tab = window.open('', '_blank');
    try {
        const { data } = await api.post('/shahidar/stickers/print');
        printed.value = data.data.printed;
        if (tab) tab.location = data.data.url;
        else window.location.assign(data.data.url);
        message.value = data.message;
        await load();
    } catch (e) {
        tab?.close();
        error.value = errorMessage(e);
    } finally {
        busy.value = null;
    }
}

onMounted(async () => {
    try {
        await load();
        printed.value = (await api.get('/shahidar/stickers/printed')).data.data;
        lowBoxes.value = (await api.get('/shahidar/boxes')).data.data.low_count;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
