<template>
    <section class="pt-2" aria-labelledby="today-title">
        <CookTabs />
        <h1 id="today-title" class="sr-only">আজকের কাজ</h1>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error && !day" class="error-text" role="alert">{{ error }}</p>

        <div v-else-if="kitchen && kitchen.status !== 'approved'" class="rounded-[var(--radius-plate)] bg-plate p-5">
            <p class="font-semibold">{{ kitchen.display_name }}</p>
            <p class="mt-2 text-muted">আপনার নিবন্ধন হয়েছে। দাওয়াত টিম শিগগির ফোন করে কথা বলে চালু করে দেবে।</p>
        </div>

        <template v-else-if="day">
            <p v-if="message" class="mb-4 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
            <p v-if="error" class="error-text mb-4" role="alert">{{ error }}</p>

            <!-- Tomorrow: yes / no, 3pm–midnight -->
            <section class="rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="tomorrow-title">
                <h2 id="tomorrow-title" class="font-semibold">{{ day.tomorrow.label }}: খাবার দেবেন?</h2>
                <div class="mt-3 grid grid-cols-2 gap-2" role="radiogroup" aria-labelledby="tomorrow-title">
                    <button
                        v-for="opt in [{ v: true, t: 'হ্যাঁ, দেব' }, { v: false, t: 'না, দেব না' }]"
                        :key="String(opt.v)"
                        type="button"
                        role="radio"
                        :aria-checked="day.tomorrow.serving === opt.v"
                        class="min-h-12 rounded-xl border-2 px-3 font-semibold"
                        :class="day.tomorrow.serving === opt.v ? (opt.v ? 'border-leaf bg-leaf text-white' : 'border-chili bg-chili text-white') : 'border-rule bg-steel text-ink'"
                        :disabled="!day.tomorrow.editable || busy === 'tomorrow'"
                        @click="setTomorrow(opt.v)"
                    >
                        {{ opt.t }}
                    </button>
                </div>
                <p class="mt-2 text-sm text-muted">
                    <template v-if="day.tomorrow.editable">রাত ১২টা পর্যন্ত বদলাতে পারবেন।</template>
                    <template v-else>কালকের কথা আজ {{ day.tomorrow.opens }} থেকে রাত ১২টা পর্যন্ত বদলানো যাবে।</template>
                    <template v-if="day.tomorrow.serving && tomorrowPeople"> কাল {{ tomorrowPeople }}।</template>
                </p>
            </section>

            <!-- Today -->
            <section class="mt-6" aria-labelledby="today-h">
                <h2 id="today-h" class="font-serif text-xl font-bold">{{ day.today.label }}</h2>

                <p v-if="!day.today.serving" class="mt-2 text-muted">আজ আপনি খাবার দিচ্ছেন না।</p>
                <p v-else-if="!day.has_customers" class="mt-2 rounded-[var(--radius-plate)] bg-plate p-4 text-muted">
                    আপনার জন্য এখনো গ্রাহক ঠিক হয়নি। ঠিক হলেই জানানো হবে।
                </p>
                <p v-else-if="!day.today.slots.length" class="mt-2 text-muted">আজ আপনার কোনো গ্রাহক খাবার নিচ্ছেন না।</p>

                <article v-for="s in day.today.slots" :key="s.meal_slot" class="mt-3 rounded-[var(--radius-plate)] bg-plate p-5" :aria-labelledby="`slot-${s.meal_slot}`">
                    <h3 :id="`slot-${s.meal_slot}`" class="font-semibold">{{ s.label }}</h3>
                    <p class="text-sm text-muted">{{ bn(s.people) }} জন গ্রাহক · {{ bn(s.plates) }} প্লেট</p>

                    <!-- What she is cooking, until 10am -->
                    <form class="mt-3" novalidate @submit.prevent="sendMenu(s)">
                        <label :for="`menu-${s.meal_slot}`" class="mb-1 block text-sm font-semibold">আজ {{ s.label }}ে কী রান্না করবেন?</label>
                        <template v-if="s.can_send">
                            <textarea
                                :id="`menu-${s.meal_slot}`"
                                v-model="drafts[s.meal_slot]"
                                rows="2"
                                maxlength="100"
                                class="field"
                                placeholder="যেমন: ভাত, মুরগির ঝোল, ডাল"
                            />
                            <button type="submit" class="btn-primary mt-2" :disabled="busy === s.meal_slot || !(drafts[s.meal_slot] || '').trim()">
                                {{ busy === s.meal_slot ? 'পাঠানো হচ্ছে…' : s.menu ? 'বদলে পাঠান' : 'পাঠান' }}
                            </button>
                            <p class="mt-1 text-sm text-muted">
                                <template v-if="s.menu">পাঠানো হয়েছে: “{{ s.menu }}”। </template>{{ day.menu_until }} পর্যন্ত পাঠানো বা বদলানো যাবে।
                            </p>
                        </template>
                        <p v-else class="rounded-xl bg-steel p-3">
                            <template v-if="s.menu">“{{ s.menu }}”</template>
                            <template v-else-if="s.auto_posted">রান্নার কথা আসেনি — গ্রাহককে “আজকের ঘরের খাবার” জানানো হয়েছে।</template>
                            <template v-else>সময় পেরিয়ে গেছে।</template>
                        </p>
                    </form>

                    <!-- Food ready -->
                    <div class="mt-4 border-t border-rule pt-4">
                        <p v-if="s.ready_at" class="font-semibold text-leaf-deep">✅ খাবার তৈরি জানানো হয়েছে ({{ clockText(s.ready_at) }})। এলাকা ম্যানেজার এসে নিয়ে যাবেন।</p>
                        <template v-else>
                            <button type="button" class="btn-primary" :disabled="!s.ready_open || !s.can_ready || busy === `ready-${s.meal_slot}`" @click="ready(s)">
                                ✅ খাবার তৈরি
                            </button>
                            <p class="mt-1 text-sm text-muted">
                                <template v-if="!s.ready_open">{{ s.ready_from }} থেকে {{ s.ready_to }}-এর মধ্যে চাপা যাবে।</template>
                                <template v-else-if="!s.can_ready">বক্স বুক হলে চাপা যাবে।</template>
                                <template v-else>রান্না শেষ হলে চাপুন — এলাকা ম্যানেজার জানবেন।</template>
                            </p>
                        </template>
                    </div>
                </article>

                <!-- A regular customer asked for extra meals -->
                <CookGuestRequests v-if="day.today.serving" class="mt-4" />
            </section>

            <PushToggle class="mt-6" off-title="সকালে মনে করিয়ে দেওয়া আর জরুরি খবর ফোনে পেতে চালু করুন" />
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import CookGuestRequests from '@/components/CookGuestRequests.vue';
import CookTabs from '@/components/CookTabs.vue';
import PushToggle from '@/components/PushToggle.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { clockText } from '@/lib/format';
import { ask } from '@/lib/ask';
import { useAuthStore } from '@/stores/auth';
import { useRouter } from 'vue-router';

const auth = useAuthStore();
const router = useRouter();
const loading = ref(true);
const day = ref(null);
const kitchen = ref(null);
const error = ref('');
const message = ref('');
const busy = ref('');
const drafts = reactive({});

const tomorrowPeople = computed(() => {
    const c = day.value?.tomorrow?.customers ?? {};
    return Object.values(c).filter((x) => x.people).map((x) => `${x.label}ে ${bn(x.people)} জন`).join(', ');
});

function show(data) {
    day.value = data;
    for (const s of data.today.slots) {
        if (drafts[s.meal_slot] === undefined) drafts[s.meal_slot] = s.menu ?? '';
    }
}

async function load() {
    const { data } = await api.get('/my/day');
    show(data.data);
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

async function setTomorrow(serving) {
    if (day.value.tomorrow.serving === serving) return;
    if (!serving && !(await ask(`${day.value.tomorrow.label} খাবার দেবেন না?`, { yes: 'না, দেব না', danger: true }))) return;
    run('tomorrow', () => api.put('/my/day/tomorrow', { serving }));
}

const sendMenu = (s) => run(s.meal_slot, () => api.post('/my/day/menu', { meal_slot: s.meal_slot, text: drafts[s.meal_slot] }));
const ready = (s) => run(`ready-${s.meal_slot}`, () => api.post('/my/day/ready', { meal_slot: s.meal_slot }));

onMounted(async () => {
    // No kitchen yet: the sign-up page.
    if (auth.user && !auth.user.kitchen) {
        router.replace('/cook/join');
        return;
    }
    try {
        kitchen.value = (await api.get('/kitchen')).data.data;
        if (kitchen.value.status === 'approved') await load();
    } catch (e) {
        if (e.response?.status === 404) router.replace('/cook/join');
        else error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
