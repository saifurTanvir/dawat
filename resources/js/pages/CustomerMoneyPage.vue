<template>
    <section class="pt-2" aria-labelledby="cmoney-title">
        <CustomerTabs />
        <h1 id="cmoney-title" class="font-serif text-xl font-bold">টাকার হিসাব</h1>
        <p class="text-sm text-muted">যে খাবার পেয়েছেন, তার টাকা। এলাকা ম্যানেজার টাকা পাওয়ার কথা লিখলে "টাকা দিয়েছি" চাপতে পারবেন।</p>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="due">
            <p v-if="!due.rows.length" class="mt-6 rounded-[var(--radius-plate)] bg-plate p-5 text-muted">কোনো টাকা বাকি নেই। 🎉</p>

            <ul v-else class="mt-4 space-y-3">
                <li v-for="r in due.rows" :key="r.order_id" class="rounded-[var(--radius-plate)] bg-plate p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold">{{ r.day }} · {{ r.meal }}</p>
                            <p class="text-sm">{{ r.dish }}<span v-if="r.plates > 1" class="text-muted"> · {{ bn(r.plates) }} প্লেট</span></p>
                            <!-- F218: what the price is made of -->
                            <p class="text-xs text-muted">খাবার {{ taka(r.food_paisa) }} + ডেলিভারি {{ taka(r.delivery_paisa) }}<template v-if="r.box_paisa"> + বক্স {{ taka(r.box_paisa) }}</template><template v-if="r.offer_paisa"> − অফার {{ taka(r.offer_paisa) }}</template></p>
                        </div>
                        <p class="shrink-0 text-right text-lg font-bold"><PriceTag :total="r.amount_paisa" :full="r.full_paisa" :off="r.offer_paisa" /></p>
                    </div>
                    <button
                        type="button"
                        class="btn-quiet mt-3 w-full border-2 font-semibold"
                        :class="r.can_confirm ? 'border-leaf text-leaf-deep' : 'border-rule text-muted'"
                        :disabled="!r.can_confirm || busy === r.order_id"
                        @click="paid(r)"
                    >
                        {{ busy === r.order_id ? 'লেখা হচ্ছে…' : '✔ টাকা দিয়েছি' }}
                    </button>
                    <p v-if="!r.can_confirm" class="locked-note mt-1 text-center text-xs">এলাকা ম্যানেজার টাকা পাওয়ার কথা লিখলে চাপা যাবে।</p>
                </li>
            </ul>

            <div v-if="due.rows.length" class="sticky bottom-0 -mx-4 mt-4 border-t border-rule bg-steel px-4 py-3">
                <!-- F217: the offers inside this total -->
                <p v-if="due.offer_paisa" class="flex items-center justify-between text-sm font-semibold text-leaf-deep">
                    <span>🎁 অফারে মোট ছাড়</span><span>{{ taka(due.offer_paisa) }}</span>
                </p>
                <p class="flex items-center justify-between text-lg font-bold">
                    <span>মোট বাকি</span><span>{{ taka(due.total_paisa) }}</span>
                </p>
                <button v-if="due.ready > 1" type="button" class="btn-primary mt-2" :disabled="busy === 'all'" @click="paidAll">
                    {{ busy === 'all' ? 'লেখা হচ্ছে…' : `✔ সব টাকা একসাথে দিয়েছি (${bn(due.ready)}টা)` }}
                </button>
            </div>
        </template>
    </section>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import CustomerTabs from '@/components/CustomerTabs.vue';
import PriceTag from '@/components/PriceTag.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';

const loading = ref(true);
const due = ref(null);
const error = ref('');
const message = ref('');
const busy = ref(null);

async function send(key, url) {
    error.value = '';
    busy.value = key;
    try {
        const { data } = await api.post(url);
        due.value = data.data.due;
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = null;
    }
}

async function paid(r) {
    if (!(await ask(`${r.day}, ${r.meal}-এর ${r.amount} দিয়েছেন?`, { yes: 'হ্যাঁ, দিয়েছি' }))) return;
    send(r.order_id, `/my/meals/money/${r.order_id}/paid`);
}

async function paidAll() {
    const ready = due.value.rows.filter((r) => r.can_confirm);
    const sum = ready.reduce((a, r) => a + r.amount_paisa, 0);
    if (!(await ask(`${bn(ready.length)}টা খাবারের মোট ${taka(sum)} একসাথে দিয়েছেন?`, { yes: 'হ্যাঁ, সব দিয়েছি' }))) return;
    send('all', '/my/meals/money/paid-all');
}

onMounted(async () => {
    try {
        due.value = (await api.get('/my/meals/money')).data.data.due;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
