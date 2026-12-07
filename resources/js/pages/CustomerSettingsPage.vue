<template>
    <section class="pt-2" aria-labelledby="cset-title">
        <CustomerTabs />
        <h1 id="cset-title" class="font-serif text-xl font-bold">সেটিংস</h1>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="s">
            <form class="mt-3 space-y-4" novalidate @submit.prevent="save">
                <!-- Days of the week -->
                <fieldset class="rounded-[var(--radius-plate)] bg-plate p-5">
                    <legend class="sr-only">কোন কোন বারে খাবার নেবেন</legend>
                    <p class="font-semibold" aria-hidden="true">কোন কোন বারে খাবার নেবেন?</p>
                    <p class="text-sm text-muted">যে বারগুলোতে খাবার চান, চাপ দিয়ে বেছে নিন।</p>
                    <div class="mt-3 grid grid-cols-4 gap-2">
                        <button
                            v-for="d in WEEK"
                            :key="d"
                            type="button"
                            :aria-pressed="form.weekdays.includes(d)"
                            class="min-h-12 rounded-xl border-2 px-1 font-semibold"
                            :class="form.weekdays.includes(d) ? 'border-leaf bg-leaf text-white' : 'border-rule bg-steel text-ink'"
                            @click="toggleDay(d)"
                        >
                            {{ s.weekday_labels[d] }}
                        </button>
                    </div>
                    <p class="mt-2 text-sm text-muted">
                        <template v-if="s.meals.length">আপনার বেলা: {{ s.meals.join(' ও ') }}। </template>বারের বদল কাল থেকে চালু হবে।
                    </p>
                </fieldset>

                <!-- Notes for the cook -->
                <div class="rounded-[var(--radius-plate)] bg-plate p-5">
                    <label for="c-avoid" class="block font-semibold">কী খান না?</label>
                    <textarea id="c-avoid" v-model="form.food_avoid" rows="2" maxlength="300" class="field mt-1" placeholder="যেমন: গরুর মাংস, চিংড়ি"></textarea>
                    <label for="c-prefs" class="mt-4 block font-semibold">আপনার পছন্দ</label>
                    <textarea id="c-prefs" v-model="form.food_prefs" rows="2" maxlength="300" class="field mt-1" placeholder="যেমন: ঝাল কম, তেল কম, ভাত একটু বেশি"></textarea>
                    <p class="mt-1 text-sm text-muted">গৃহিণী রান্নার আগে এটা দেখেন — আপনার নাম ছাড়া।</p>
                </div>

                <button type="submit" class="btn-primary" :disabled="busy === 'save' || !changed">
                    {{ busy === 'save' ? 'রাখা হচ্ছে…' : 'রাখুন' }}
                </button>
            </form>

            <!-- Whole days off, from tomorrow -->
            <section class="mt-6 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="off-h">
                <h2 id="off-h" class="font-semibold">কোনো দিন খাবার লাগবে না?</h2>
                <p class="text-sm text-muted">দিন বন্ধ করলে দুই বেলার কোনো খাবার আসবে না। আগের দিন {{ s.until_of || 'রাত ১২টার' }} মধ্যে জানাতে হয়।</p>
                <ul class="mt-3 divide-y divide-rule">
                    <li v-for="d in s.days" :key="d.date" class="flex min-h-14 items-center justify-between gap-3 py-2">
                        <span :class="isMealDay(d) ? '' : 'text-muted'">
                            <span class="block font-semibold">{{ d.label }}</span>
                            <span v-if="!isMealDay(d)" class="text-xs">খাবারের বার না</span>
                            <span v-else-if="d.locked" class="text-xs">{{ d.off ? 'খাবার আসবে না' : 'খাবার আসবে' }} · <span class="locked-note">বদলানোর সময় শেষ</span></span>
                            <span v-else-if="d.off" class="text-xs font-semibold text-chili">খাবার আসবে না</span>
                            <span v-else class="text-xs text-leaf-deep">খাবার আসবে</span>
                        </span>
                        <button
                            v-if="isMealDay(d) && !d.locked"
                            type="button"
                            class="min-h-10 shrink-0 rounded-xl border-2 px-3 text-sm font-semibold"
                            :class="d.off ? 'border-leaf text-leaf-deep' : 'border-chili text-chili'"
                            :disabled="busy === d.date"
                            @click="setOff(d, !d.off)"
                        >
                            {{ d.off ? 'আবার চালু করুন' : 'বন্ধ রাখুন' }}
                        </button>
                    </li>
                </ul>
            </section>

            <p class="mt-4 text-sm text-muted">ঠিকানা, বেলা বা প্লেট বদলাতে আপনার এলাকা ম্যানেজারকে বলুন।</p>
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import CustomerTabs from '@/components/CustomerTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';

// The week as it is said here: শনি first.
const WEEK = [6, 0, 1, 2, 3, 4, 5];

const loading = ref(true);
const s = ref(null);
const error = ref('');
const message = ref('');
const busy = ref('');
const form = reactive({ weekdays: [], food_avoid: '', food_prefs: '' });
const saved = ref('');

const snapshot = () => JSON.stringify({ w: [...form.weekdays].sort(), a: (form.food_avoid || '').trim(), p: (form.food_prefs || '').trim() });
const changed = computed(() => snapshot() !== saved.value);
// A day counts by the days saved, not ones still being picked.
const isMealDay = (d) => s.value.weekdays.includes(d.weekday);

function show(data) {
    s.value = data;
    form.weekdays = [...data.weekdays];
    form.food_avoid = data.food_avoid ?? '';
    form.food_prefs = data.food_prefs ?? '';
    saved.value = snapshot();
}

function toggleDay(d) {
    const i = form.weekdays.indexOf(d);
    if (i === -1) form.weekdays.push(d);
    else form.weekdays.splice(i, 1);
}

async function run(key, fn) {
    error.value = '';
    message.value = '';
    busy.value = key;
    try {
        const { data } = await fn();
        show(data.data);
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = '';
    }
}

async function save() {
    if (!form.weekdays.length && !(await ask('কোনো বার বাছাই করেননি — কাল থেকে খাবার আসবে না। ঠিক আছে?', { yes: 'হ্যাঁ, রাখুন', no: 'ফিরে যাই', danger: true }))) return;
    run('save', () => api.put('/my/meals/settings', { weekdays: form.weekdays, food_avoid: form.food_avoid, food_prefs: form.food_prefs }));
}

async function setOff(d, off) {
    const ok = await ask(
        off ? `${d.label} — এই দিন খাবার আসবে না?` : `${d.label} — এই দিন আবার খাবার আসবে?`,
        off ? { yes: 'হ্যাঁ, বন্ধ রাখুন', no: 'ফিরে যাই', danger: true } : { yes: 'হ্যাঁ, চালু করুন', no: 'ফিরে যাই' },
    );
    if (!ok) return;
    run(d.date, () => api.put(`/my/meals/days/${d.date}`, { off }));
}

onMounted(async () => {
    try {
        show((await api.get('/my/meals/settings')).data.data);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
