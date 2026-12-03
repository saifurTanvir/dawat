<template>
    <section class="pt-2" aria-labelledby="ambox-title">
        <AmTabs />
        <h1 id="ambox-title" class="font-serif text-xl font-bold">বক্সের হিসাব</h1>
        <p class="text-sm text-muted">কোন গৃহিণীর কাছে কতটা খালি বক্স আছে। প্রতিটা প্লেট তোলার সাথে একটা করে কমে।</p>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="b">
            <p v-if="b.low_count" class="mt-3 rounded-xl border-2 border-chili bg-chili/10 p-3 font-semibold text-chili" role="alert">
                {{ bn(b.low_count) }} জন গৃহিণীর বক্স {{ bn(b.low) }}টার কম — পুরো বক্স দিয়ে আসুন।
            </p>
            <!-- Box round: how many each, the total to carry, then the map round -->
            <section class="mt-4 rounded-[var(--radius-plate)] bg-leaf-soft p-4" aria-labelledby="bround-h">
                <h2 id="bround-h" class="font-semibold">🛵 বক্স দেওয়ার রাউন্ড</h2>
                <RouterLink v-if="plan?.current_id" :to="`/shahidar/box-round/${plan.current_id}`" class="btn-primary mt-2">চলতি রাউন্ড চালিয়ে যান</RouterLink>
                <label for="per-cook" class="mt-2 block text-sm font-semibold">প্রতি গৃহিণীর কাছে কয়টা করে বক্স থাকবে?</label>
                <div class="mt-1 flex items-center gap-2">
                    <input id="per-cook" v-model.number="perCook" type="number" inputmode="numeric" min="1" max="200" class="field max-w-28 text-xl" @input="loadPlan" />
                    <span class="text-sm">টা করে</span>
                </div>
                <template v-if="plan">
                    <p class="mt-3 text-lg font-bold">
                        {{ bn(plan.cooks.length) }} জন গৃহিণীকে মোট <span class="text-leaf-deep">{{ bn(plan.total) }}টা বক্স</span> দিতে হবে
                    </p>
                    <p class="text-sm" :class="plan.in_hand < plan.total ? 'font-semibold text-chili' : 'text-muted'">
                        আপনার হাতে আছে {{ bn(Math.max(plan.in_hand, 0)) }}টা<template v-if="plan.in_hand < plan.total"> — আরো {{ bn(plan.total - Math.max(plan.in_hand, 0)) }}টা নিয়ে বের হন</template>।
                    </p>
                    <details v-if="plan.cooks.length" class="mt-2 text-sm">
                        <summary class="cursor-pointer">কাকে কয়টা</summary>
                        <ul class="mt-1 divide-y divide-rule">
                            <li v-for="c in plan.cooks" :key="c.id" class="flex justify-between py-1">
                                <span>{{ c.name }} <span class="text-muted">(আছে {{ bn(Math.max(c.left, 0)) }})</span></span><strong>{{ bn(c.boxes) }}টা</strong>
                            </li>
                        </ul>
                    </details>
                    <button v-if="plan.total" type="button" class="btn-primary mt-3" :disabled="busy" @click="startRound">
                        {{ busy ? 'পথ সাজানো হচ্ছে…' : `${bn(plan.total)}টা বক্স নিয়ে রাউন্ড শুরু করুন` }}
                    </button>
                </template>
            </section>

            <p v-if="!b.cooks.length" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-5 text-muted">আপনার কোনো গৃহিণী নেই।</p>

            <ul class="mt-4 space-y-3">
                <li v-for="k in b.cooks" :key="k.id" class="rounded-[var(--radius-plate)] bg-plate p-4" :class="k.low ? 'border-2 border-chili' : ''">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold">{{ k.name }}</p>
                            <p class="text-xs text-muted">{{ k.owner }} · <a :href="`tel:${k.phone}`" class="font-semibold text-leaf underline">কল</a></p>
                        </div>
                        <p class="shrink-0 text-right">
                            <span class="block font-serif text-3xl font-bold" :class="k.low ? 'text-chili' : 'text-leaf-deep'">{{ bn(Math.max(k.left, 0)) }}</span>
                            <span class="text-xs text-muted">বক্স আছে</span>
                        </p>
                    </div>
                    <p v-if="k.low" class="mt-2 text-sm font-semibold text-chili">
                        ⚠️ বক্স কম<template v-if="k.left < 0"> — হিসাবে {{ bn(-k.left) }}টা বেশি খরচ হয়েছে</template>। পুরো করতে {{ bn(k.to_full) }}টা দিন।
                    </p>

                    <form v-if="giving === k.id" class="mt-3 space-y-2" @submit.prevent="give(k)">
                        <label :for="`bx-${k.id}`" class="block text-sm font-semibold">কতটা বক্স দিয়ে এসেছেন?</label>
                        <input :id="`bx-${k.id}`" v-model.number="count" type="number" inputmode="numeric" min="1" max="500" class="field text-2xl" />
                        <button type="submit" class="btn-primary" :disabled="busy || !(count > 0)">{{ busy ? 'লেখা হচ্ছে…' : 'লিখে রাখুন' }}</button>
                        <button type="button" class="w-full text-sm text-muted underline" @click="giving = null">বাদ দিন</button>
                    </form>
                    <button v-else type="button" class="btn-quiet mt-3 w-full border-2 font-semibold" :class="k.low ? 'border-chili text-chili' : 'border-leaf text-leaf-deep'" @click="startGive(k)">
                        📦 বক্স দিয়ে এসেছি
                    </button>

                    <details v-if="k.history.length" class="mt-2 text-sm">
                        <summary class="cursor-pointer text-muted">আগে দেওয়া বক্স (মোট {{ bn(k.given) }}টা, খরচ {{ bn(k.used) }}টা)</summary>
                        <ul class="mt-1 divide-y divide-rule">
                            <li v-for="h in k.history" :key="h.id" class="flex items-center justify-between gap-3 py-1.5">
                                <span>{{ h.day }} · {{ bn(h.boxes) }}টা<span v-if="h.by" class="text-muted"> · {{ h.by }}</span></span>
                                <button v-if="h.can_undo" type="button" class="text-xs text-chili underline" @click="undo(h)">মুছুন</button>
                            </li>
                        </ul>
                    </details>
                </li>
            </ul>
        </template>
    </section>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import AmTabs from '@/components/AmTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';

const loading = ref(true);
const b = ref(null);
const error = ref('');
const message = ref('');
const busy = ref(false);
const giving = ref(null);
const count = ref(null);
const router = useRouter();
const perCook = ref(10);
const plan = ref(null);
let planTimer = null;

function loadPlan() {
    clearTimeout(planTimer);
    planTimer = setTimeout(async () => {
        if (!(perCook.value > 0)) return;
        try {
            plan.value = (await api.get('/shahidar/box-round/plan', { params: { per_cook: perCook.value } })).data.data;
        } catch (e) {
            error.value = errorMessage(e);
        }
    }, 300);
}

function here() {
    return new Promise((resolve) => {
        if (!navigator.geolocation) return resolve({});
        navigator.geolocation.getCurrentPosition(
            (p) => resolve({ lat: p.coords.latitude, lng: p.coords.longitude }),
            () => resolve({}),
            { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 },
        );
    });
}

async function startRound() {
    if (!(await ask(`${bn(plan.value.total)}টা বক্স নিয়ে বের হচ্ছেন? আপনি যেখানে আছেন সেখান থেকে সবচেয়ে কম সময়ের পথ সাজানো হবে।`, { yes: 'হ্যাঁ, শুরু করুন', no: 'ফিরে যাই' }))) return;
    busy.value = true;
    error.value = '';
    try {
        const where = await here();
        const { data } = await api.post('/shahidar/box-round', { per_cook: perCook.value, ...where });
        router.push(`/shahidar/box-round/${data.data.id}`);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

function startGive(k) {
    giving.value = k.id;
    count.value = k.to_full || null;
}

async function run(fn) {
    error.value = '';
    message.value = '';
    busy.value = true;
    try {
        const { data } = await fn();
        b.value = data.data;
        message.value = data.message;
        giving.value = null;
        loadPlan();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function give(k) {
    if (!(await ask(`${k.name}-কে ${bn(count.value)}টা বক্স দিয়ে এসেছেন?`, { yes: 'হ্যাঁ, দিয়েছি', no: 'ফিরে যাই' }))) return;
    run(() => api.post(`/shahidar/kitchens/${k.id}/boxes`, { boxes: count.value }));
}

async function undo(h) {
    if (!(await ask(`${h.day}-এর ${bn(h.boxes)}টা বক্সের লেখা মুছবেন?`, { yes: 'হ্যাঁ, মুছুন', no: 'ফিরে যাই', danger: true }))) return;
    run(() => api.delete(`/shahidar/boxes/${h.id}`));
}

onMounted(async () => {
    try {
        b.value = (await api.get('/shahidar/boxes')).data.data;
        loadPlan();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
