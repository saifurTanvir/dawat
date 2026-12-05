<template>
    <!-- F151 (owner, 5 Dec): her own address, home pin (her area follows it) and more numbers. -->
    <section class="pt-2" aria-labelledby="kset-title">
        <CookTabs />
        <h1 id="kset-title" class="font-serif text-xl font-bold">সেটিংস</h1>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="s">
            <!-- Address -->
            <form class="mt-3 rounded-[var(--radius-plate)] bg-plate p-5" novalidate @submit.prevent="saveAddress">
                <label for="k-address" class="block font-semibold">বাসার ঠিকানা</label>
                <textarea id="k-address" v-model="address" rows="2" maxlength="255" class="field mt-1" placeholder="যেমন: বাড়ি ১২, রোড ৩, মেরুল বাড্ডা"></textarea>
                <p class="mt-1 text-sm text-muted">এলাকা ম্যানেজার এখান থেকে খাবার নেবেন। কোনো ক্রেতা দেখবেন না।</p>
                <button type="submit" class="btn-primary mt-3" :disabled="busy === 'address' || address.trim() === (s.pickup_address ?? '') || address.trim().length < 5">
                    {{ busy === 'address' ? 'রাখা হচ্ছে…' : 'ঠিকানা রাখুন' }}
                </button>
            </form>

            <!-- Home pin -->
            <section class="mt-4 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="pin-h">
                <h2 id="pin-h" class="font-semibold">ম্যাপে বাসার লোকেশন</h2>
                <p class="mt-1 text-sm text-muted">
                    <template v-if="s.area">আপনার এলাকা: <strong class="text-ink">{{ s.area }}</strong><template v-if="s.zone"> · জোন: {{ s.zone }}</template>। </template>
                    এলাকা লোকেশন থেকে নিজে থেকে ঠিক হয়। ক্রেতারা শুধু দেখেন খাবারটা কত দূরে।
                </p>
                <p v-if="s.pin_waiting" class="mt-2 rounded-lg bg-turmeric-soft p-3 text-sm">নতুন লোকেশনটা দাওয়াত টিম দেখছে — দেখা হলেই চালু হবে।</p>
                <p v-else-if="s.has_location && !moving" class="mt-2 rounded-lg bg-leaf-soft p-3 text-sm">✅ লোকেশন দেওয়া আছে। বাসা বদলালে তখন নতুন করে দিন।</p>
                <p v-else-if="!s.has_location" class="mt-2 rounded-lg bg-turmeric-soft p-3 text-sm">লোকেশন এখনো দেওয়া হয়নি। নিচের ম্যাপে বাসার ওপর পিন বসিয়ে "লোকেশন রাখুন" চাপুন।</p>

                <button v-if="s.has_location && !moving" type="button" class="btn-quiet mt-2 w-full border border-rule" @click="moving = true">📍 লোকেশন বদলান</button>
                <template v-else>
                    <MapPicker v-model="point" class="mt-3" />
                    <div class="mt-3 flex gap-2">
                        <button type="button" class="btn-primary" :disabled="busy === 'pin' || !point" @click="savePin">
                            {{ busy === 'pin' ? 'রাখা হচ্ছে…' : 'লোকেশন রাখুন' }}
                        </button>
                        <button v-if="s.has_location" type="button" class="btn-quiet" @click="moving = false; point = null">থাক</button>
                    </div>
                </template>
            </section>

            <!-- More numbers -->
            <section class="mt-4 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="ph-h">
                <h2 id="ph-h" class="font-semibold">আরও ফোন নম্বর</h2>
                <p class="mt-1 text-sm text-muted">
                    মূল নম্বর (লগইন হয় এটা দিয়ে): <strong class="text-ink">{{ s.main_phone }}</strong>।
                    আরেকটা নম্বরে WhatsApp বা কল চললে, বা বাসার আরেকজনের নম্বর দিতে চাইলে এখানে যোগ করুন। দাওয়াত টিম আর এলাকা ম্যানেজার এই নম্বরে যোগাযোগ করবেন; ক্রেতারা দেখবেন না।
                </p>

                <ul v-if="s.phones.length" class="mt-3 divide-y divide-rule rounded-xl border border-rule">
                    <li v-for="p in s.phones" :key="p.id" class="flex items-center justify-between gap-3 p-3">
                        <span>
                            <span class="block font-semibold">{{ p.phone }}</span>
                            <span class="block text-sm text-muted">
                                <template v-if="p.note">{{ p.note }} · </template>{{ [p.whatsapp && 'WhatsApp', p.calls && 'কল'].filter(Boolean).join(', ') }}
                            </span>
                        </span>
                        <button type="button" class="btn-quiet shrink-0 text-chili" :disabled="busy === `del${p.id}`" @click="removePhone(p)">মুছুন</button>
                    </li>
                </ul>

                <form v-if="s.phones.length < s.max_phones" class="mt-4 space-y-3" novalidate @submit.prevent="addPhone">
                    <div>
                        <label for="k-phone" class="block text-sm font-semibold">নতুন নম্বর</label>
                        <input id="k-phone" v-model.trim="form.phone" class="field mt-1" type="tel" inputmode="tel" maxlength="14" placeholder="01XXXXXXXXX" />
                    </div>
                    <div>
                        <label for="k-note" class="block text-sm font-semibold">কার নম্বর (ইচ্ছা হলে)</label>
                        <input id="k-note" v-model.trim="form.note" class="field mt-1" type="text" maxlength="60" placeholder="যেমন: আমার WhatsApp, ছেলের নম্বর" />
                    </div>
                    <fieldset class="flex flex-wrap gap-4">
                        <legend class="sr-only">এই নম্বরে কী চলে</legend>
                        <label class="flex items-center gap-2"><input v-model="form.whatsapp" type="checkbox" class="size-5 accent-leaf" /> WhatsApp আছে</label>
                        <label class="flex items-center gap-2"><input v-model="form.calls" type="checkbox" class="size-5 accent-leaf" /> কল করা যায়</label>
                    </fieldset>
                    <button type="submit" class="btn-primary" :disabled="busy === 'phone' || form.phone.length < 11 || (!form.whatsapp && !form.calls)">
                        {{ busy === 'phone' ? 'যোগ হচ্ছে…' : 'নম্বর যোগ করুন' }}
                    </button>
                </form>
                <p v-else class="mt-3 text-sm text-muted">সর্বোচ্চ {{ bn(s.max_phones) }}টা নম্বর রাখা যায়। নতুন দিতে আগে একটা মুছুন।</p>
            </section>
        </template>
    </section>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import CookTabs from '@/components/CookTabs.vue';
import MapPicker from '@/components/MapPicker.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';

const s = ref(null);
const loading = ref(true);
const busy = ref('');
const error = ref('');
const message = ref('');
const address = ref('');
const point = ref(null);
const moving = ref(false);
const form = reactive({ phone: '', note: '', whatsapp: true, calls: true });

function show(data) {
    s.value = data;
    address.value = data.pickup_address ?? '';
}

async function run(key, fn) {
    error.value = '';
    message.value = '';
    busy.value = key;
    try {
        const { data } = await fn();
        show(data.data);
        message.value = data.message;
        return true;
    } catch (e) {
        error.value = errorMessage(e);
        return false;
    } finally {
        busy.value = '';
    }
}

const saveAddress = () => run('address', () => api.put('/kitchen/settings/address', { pickup_address: address.value.trim() }));

async function savePin() {
    if (await run('pin', () => api.put('/kitchen/settings/location', point.value))) {
        moving.value = false;
        point.value = null;
    }
}

async function addPhone() {
    if (await run('phone', () => api.post('/kitchen/phones', { ...form }))) {
        Object.assign(form, { phone: '', note: '', whatsapp: true, calls: true });
    }
}

async function removePhone(p) {
    if (!(await ask(`${p.phone} নম্বরটা মুছে ফেলবেন?`, { yes: 'হ্যাঁ, মুছুন', no: 'থাক', danger: true }))) return;
    run(`del${p.id}`, () => api.delete(`/kitchen/phones/${p.id}`));
}

onMounted(async () => {
    try {
        show((await api.get('/kitchen/settings')).data.data);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
