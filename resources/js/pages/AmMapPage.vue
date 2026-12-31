<template>
    <section class="pt-2" aria-labelledby="ammap-title">
        <AmTabs />
        <h1 id="ammap-title" class="font-serif text-xl font-bold">ম্যাপ সেটআপ</h1>
        <p class="text-sm text-muted">আপনার সাথে জুটি আছে এমন গ্রাহক ও গৃহিণী। ওনাদের বাসার গেটে দাঁড়িয়ে “📍 এখানে পিন বসান” চাপুন। ফোনের লোকেশন নিয়ে পিন বসবে।</p>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text mt-3" role="alert">{{ error }}</p>

        <label class="mt-3 block">
            <span class="sr-only">খুঁজুন</span>
            <input v-model="q" type="search" class="input w-full" placeholder="নাম বা ফোন নম্বর দিয়ে খুঁজুন" @input="search" />
        </label>

        <div class="mt-3 grid grid-cols-2 gap-2" role="radiogroup" aria-label="তালিকা">
            <button
                v-for="t in [{ v: 'customers', l: 'গ্রাহক' }, { v: 'kitchens', l: 'গৃহিণী' }]"
                :key="t.v"
                type="button"
                role="radio"
                :aria-checked="tab === t.v"
                class="min-h-11 rounded-xl border-2 font-semibold"
                :class="tab === t.v ? 'border-leaf bg-leaf text-white' : 'border-rule bg-plate text-ink'"
                @click="tab = t.v"
            >
                {{ t.l }}<template v-if="list"> ({{ bn(list[t.v].length) }})</template>
            </button>
        </div>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <template v-else-if="list">
            <p v-if="!list[tab].length" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4 text-sm text-muted">কাউকে পাওয়া যায়নি।</p>
            <ul class="mt-3 space-y-3">
                <li v-for="r in list[tab]" :key="r.id" class="rounded-[var(--radius-plate)] bg-plate p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="font-semibold">{{ r.name }}<span v-if="r.mine" class="ml-1 rounded-full bg-leaf-soft px-2 py-0.5 text-xs text-leaf-deep">আমার</span></p>
                            <p class="text-xs text-muted">
                                <template v-if="r.owner">{{ r.owner }} · </template>{{ r.phone }}<template v-if="r.area"> · {{ r.area }}</template>
                            </p>
                            <p v-if="r.office || r.address" class="text-xs text-muted">{{ r.office || r.address }}</p>
                        </div>
                        <span class="shrink-0 rounded-full px-2 py-0.5 text-xs" :class="r.has_pin ? 'bg-leaf-soft text-leaf-deep' : 'bg-chili/10 text-chili'">
                            {{ r.has_pin ? `পিন আছে${r.pin_set ? ` · ${r.pin_set}` : ''}` : 'পিন নেই' }}
                        </span>
                    </div>

                    <!-- Confirm before saving, so a pin is never changed by mistake. -->
                    <div v-if="pending && pending.key === key(r)" class="mt-3 rounded-xl border-2 border-turmeric p-3" role="alertdialog" :aria-labelledby="`pc-${key(r)}`">
                        <p :id="`pc-${key(r)}`" class="text-sm font-semibold">{{ r.name }}-এর পিন এখানে বসাবেন?</p>
                        <p class="mt-1 text-sm">আপনি কি এখন ঠিক ওনার বাসার গেটে আছেন? <span class="text-muted">(লোকেশন ±{{ bn(pending.here.accuracy) }} মিটার)</span></p>
                        <p v-if="r.has_pin" class="mt-1 text-sm text-chili">আগের পিন বদলে যাবে।</p>
                        <div class="mt-3 grid grid-cols-2 gap-2">
                            <button type="button" class="min-h-11 rounded-xl border-2 border-rule font-semibold" :disabled="saving" @click="pending = null">না</button>
                            <button type="button" class="min-h-11 rounded-xl bg-leaf font-semibold text-white" :disabled="saving" @click="save(r)">{{ saving ? 'রাখছি…' : 'হ্যাঁ, বসান' }}</button>
                        </div>
                    </div>
                    <button
                        v-else
                        type="button"
                        class="mt-3 min-h-11 w-full rounded-xl border-2 border-leaf font-semibold text-leaf-deep"
                        :disabled="locating === key(r)"
                        @click="locate(r)"
                    >
                        {{ locating === key(r) ? 'লোকেশন নিচ্ছি…' : r.has_pin ? '📍 পিন বদলে এখানে বসান' : '📍 এখানে পিন বসান' }}
                    </button>
                </li>
            </ul>
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import AmTabs from '@/components/AmTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { locateBest } from '@/lib/locate';

// F259 (owner, 30 Dec): a customer's or a cook's map pin from where the area manager stands.
const MAX_ACCURACY = 100;

const loading = ref(true);
const list = ref(null);
const tab = ref('customers');
const q = ref('');
const error = ref('');
const message = ref('');
const locating = ref('');
const pending = ref(null);
const saving = ref(false);

const kind = computed(() => (tab.value === 'customers' ? 'customers' : 'kitchens'));
const key = (r) => `${kind.value}-${r.id}`;

async function load() {
    try {
        list.value = (await api.get('/shahidar/map-setup', { params: { q: q.value || undefined } })).data.data;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

let timer = null;
function search() {
    clearTimeout(timer);
    timer = setTimeout(load, 350);
}

async function locate(r) {
    error.value = '';
    message.value = '';
    pending.value = null;
    locating.value = key(r);
    try {
        const here = await locateBest({ good: 20, maxWait: 15000 });
        if (here.accuracy > MAX_ACCURACY) {
            error.value = `লোকেশন ঠিকমতো আসেনি (±${bn(here.accuracy)} মিটার)। খোলা জায়গায় বা জানালার কাছে গিয়ে আবার চাপুন।`;
            return;
        }
        pending.value = { key: key(r), here };
    } catch {
        error.value = 'ফোনের লোকেশন পাওয়া যায়নি। ফোনের Location চালু করে, অ্যাপকে লোকেশনের অনুমতি দিয়ে আবার চাপুন।';
    } finally {
        locating.value = '';
    }
}

async function save(r) {
    const { here } = pending.value;
    saving.value = true;
    error.value = '';
    try {
        const res = await api.post(`/shahidar/map-setup/${kind.value}/${r.id}`, { lat: here.lat, lng: here.lng, accuracy: here.accuracy, confirm: true });
        message.value = res.data.message;
        pending.value = null;
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>
