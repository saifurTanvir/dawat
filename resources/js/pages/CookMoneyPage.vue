<template>
    <section class="pt-2" aria-labelledby="money-title">
        <CookTabs />
        <h1 id="money-title" class="font-serif text-xl font-bold">টাকার হিসাব</h1>
        <p class="text-sm text-muted">যে খাবারের টাকা এখনো পাননি। দাওয়াতের ভাগ বাদ দিয়ে আপনি যা পাবেন, তা-ই লেখা।</p>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="due">
            <p v-if="pay && !pay.today" class="mt-3 rounded-xl bg-turmeric-soft p-3 text-sm">আপনি টাকা নেন <strong>{{ pay.label }}</strong>। পরের টাকা: <strong>{{ pay.next }}</strong>। সেদিন দাওয়াত টাকা দিলে এখানে "পেয়েছি" চাপবেন।</p>
            <div class="mt-3"><p v-for="t in offers" :key="t" class="mb-3 rounded-xl border-2 border-leaf bg-leaf-soft p-3 text-sm font-semibold text-leaf-deep">🎁 অফার · {{ t }}</p></div>
            <!-- F222: a box's money changed after she was paid — the difference comes with her next money -->
            <ul v-if="due.adjustments?.length" class="mt-4 space-y-2">
                <li v-for="a in due.adjustments" :key="`adj-${a.id}`" class="flex items-start justify-between gap-3 rounded-[var(--radius-plate)] border-2 border-dashed border-rule bg-plate p-3 text-sm">
                    <span><span class="font-semibold">সমন্বয়</span> · {{ a.date }}<br /><span class="text-muted">{{ a.reason }}</span></span>
                    <span class="shrink-0 font-bold" :class="a.amount_paisa < 0 ? 'text-chili' : 'text-leaf-deep'">{{ a.amount_paisa < 0 ? '− ' : '+ ' }}{{ taka(Math.abs(a.amount_paisa)) }}</span>
                </li>
            </ul>
            <p v-if="!due.rows.length && !due.adjustments?.length" class="mt-6 rounded-[var(--radius-plate)] bg-plate p-5 text-muted">সব টাকা বুঝে পেয়েছেন — কিছু বাকি নেই। 🎉</p>

            <ul v-else class="mt-4 space-y-3">
                <li v-for="r in due.rows" :key="r.order_id" class="rounded-[var(--radius-plate)] bg-plate p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold">{{ r.day }} · {{ r.meal }}</p>
                            <p class="text-sm">{{ r.dish }}<span v-if="r.plates > 1" class="text-muted"> · {{ bn(r.plates) }} প্লেট</span></p>
                            <p class="text-xs text-muted">দাম {{ taka(r.price_paisa) }}<template v-if="r.fee_paisa || r.cook_offer_paisa"> − দাওয়াতের ভাগ <s v-if="r.cook_offer_paisa" class="text-chili decoration-2">{{ taka(r.fee_paisa + r.cook_offer_paisa) }}</s> {{ taka(r.fee_paisa) }}</template><template v-if="r.box_paisa"> − বক্সের ভাগ {{ taka(r.box_paisa) }}</template></p>
                        </div>
                        <p class="shrink-0 text-right text-lg font-bold"><PriceTag :total="r.amount_paisa" :full="r.amount_paisa - r.cook_offer_paisa" :off="r.cook_offer_paisa" :label="`দাওয়াতের ফি ${taka(r.cook_offer_paisa)} মাফ`" /></p>
                    </div>
                    <p v-if="r.paid_by_team" class="mt-2 rounded-lg bg-turmeric-soft p-2 text-sm">দাওয়াত থেকে এই টাকা দেওয়া হয়েছে বলে লেখা আছে — পেয়ে থাকলে নিচে চাপুন।</p>
                    <!-- F219: "পেয়েছি" on her money day, or when Dawat wrote down a payout -->
                    <button v-if="r.paid_by_team || pay?.today" type="button" class="btn-quiet mt-3 w-full border-2 border-leaf font-semibold text-leaf-deep" :disabled="busy === r.order_id" @click="received(r)">
                        {{ busy === r.order_id ? 'লেখা হচ্ছে…' : '✔ টাকা বুঝে পেয়েছি' }}
                    </button>
                </li>
            </ul>

            <div v-if="due.rows.length" class="sticky bottom-0 -mx-4 mt-4 border-t border-rule bg-steel px-4 py-3">
                <!-- F217: what offers added to her money -->
                <p v-if="due.cook_offer_paisa" class="flex items-center justify-between text-sm font-semibold text-leaf-deep">
                    <span>🎁 অফারে দাওয়াতের ফি মাফ</span><span>+ {{ taka(due.cook_offer_paisa) }}</span>
                </p>
                <p class="flex items-center justify-between text-lg font-bold">
                    <span>মোট পাওনা</span><span>{{ taka(due.total_paisa) }}</span>
                </p>
                <button v-if="due.rows.length > 1 && (pay?.today || due.rows.every((r) => r.paid_by_team))" type="button" class="btn-primary mt-2" :disabled="busy === 'all'" @click="receivedAll">
                    {{ busy === 'all' ? 'লেখা হচ্ছে…' : '✔ সব টাকা একসাথে বুঝে পেয়েছি' }}
                </button>
            </div>
        </template>
    </section>
</template>

<script setup>
import PriceTag from '@/components/PriceTag.vue';
import { onMounted, ref } from 'vue';
import CookTabs from '@/components/CookTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';

const loading = ref(true);
const due = ref(null);
const offers = ref([]); // F217
const pay = ref(null); // F219
const error = ref('');
const message = ref('');
const busy = ref(null);

async function received(r) {
    if (!(await ask(`${r.day}, ${r.meal}-এর ${r.amount} বুঝে পেয়েছেন?`, { yes: 'হ্যাঁ, পেয়েছি' }))) return;
    error.value = '';
    busy.value = r.order_id;
    try {
        const { data } = await api.post(`/my/money/${r.order_id}/received`);
        due.value = data.data.due;
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = null;
    }
}

async function receivedAll() {
    const n = due.value.rows.length;
    if (!(await ask(`${bn(n)}টা খাবারের মোট ${taka(due.value.total_paisa)} একসাথে বুঝে পেয়েছেন?`, { yes: 'হ্যাঁ, সব পেয়েছি' }))) return;
    error.value = '';
    busy.value = 'all';
    try {
        const { data } = await api.post('/my/money/received-all');
        due.value = data.data.due;
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = null;
    }
}

onMounted(async () => {
    try {
        const money = (await api.get('/my/money')).data.data;
        due.value = money.due;
        offers.value = money.offers ?? [];
        pay.value = money.pay ?? null;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
