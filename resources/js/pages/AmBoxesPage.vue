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
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
