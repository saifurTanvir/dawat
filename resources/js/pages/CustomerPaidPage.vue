<template>
    <section class="pt-2" aria-labelledby="cpaid-title">
        <CustomerTabs />
        <h1 id="cpaid-title" class="font-serif text-xl font-bold">দেওয়া টাকা</h1>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="paid">
            <div class="mt-3 rounded-[var(--radius-plate)] bg-leaf p-5 text-white">
                <p class="text-sm">এ পর্যন্ত মোট দিয়েছেন</p>
                <p class="text-3xl font-bold">{{ taka(paid.total_paisa) }}</p>
            </div>

            <p v-if="!paid.months.length" class="mt-6 text-muted">এখনো কোনো টাকা "দিয়েছি" লেখা হয়নি। "টাকার হিসাব"-এ গিয়ে টাকা দেওয়ার পর চাপুন।</p>

            <section v-for="(m, i) in paid.months" :key="m.month" class="mt-4 rounded-[var(--radius-plate)] bg-plate" :aria-labelledby="`m-${m.month}`">
                <button type="button" class="flex w-full items-center justify-between gap-3 p-4 text-left" :aria-expanded="isOpen(m, i)" @click="toggle(m)">
                    <span :id="`m-${m.month}`" class="font-semibold">{{ m.label }}</span>
                    <span class="flex items-center gap-2"><b>{{ taka(m.total_paisa) }}</b><span v-if="m.offer_paisa" class="text-xs font-semibold text-leaf-deep">🎁 {{ taka(m.offer_paisa) }} ছাড়</span><span aria-hidden="true" class="text-muted">{{ isOpen(m, i) ? '▴' : '▾' }}</span></span>
                </button>
                <ul v-if="isOpen(m, i)" class="border-t border-rule">
                    <li v-for="r in m.rows" :key="r.order_id" class="flex items-start justify-between gap-3 border-b border-rule px-4 py-3 last:border-b-0">
                        <div>
                            <p class="text-sm font-semibold">{{ r.day }} · {{ r.meal }}</p>
                            <p class="text-sm">{{ r.dish }}</p>
                            <p class="text-xs text-muted">খাবার {{ taka(r.food_paisa) }} + ডেলিভারি {{ taka(r.delivery_paisa) }}<template v-if="r.box_paisa"> + বক্স {{ taka(r.box_paisa) }}</template><template v-if="r.offer_paisa"> − অফার {{ taka(r.offer_paisa) }}</template></p>
                            <p class="text-xs text-muted">দিয়েছেন {{ dayText(r.paid_on) }}</p>
                            <button v-if="r.can_undo" type="button" class="mt-1 text-sm text-chili underline" @click="undo(r)">ভুল করে চেপেছি — ফেরান</button>
                        </div>
                        <p class="shrink-0 text-right font-bold"><PriceTag :total="r.amount_paisa" :full="r.full_paisa" :off="r.offer_paisa" /></p>
                    </li>
                </ul>
            </section>
        </template>
    </section>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import CustomerTabs from '@/components/CustomerTabs.vue';
import PriceTag from '@/components/PriceTag.vue';
import { api, errorMessage } from '@/lib/api';
import { taka, clockText } from '@/lib/format';

const loading = ref(true);
const paid = ref(null);
const error = ref('');
const message = ref('');
const open = reactive({});

// The latest month is open; others open on a tap.
const isOpen = (m, i) => open[m.month] ?? i === 0;
const toggle = (m) => (open[m.month] = !isOpen(m, paid.value.months.indexOf(m)));
const dayText = (iso) => {
    const d = new Date(iso);
    const parts = new Intl.DateTimeFormat('bn-BD', { timeZone: 'Asia/Dhaka', day: 'numeric', month: 'short' }).format(d);
    return `${parts}, ${clockText(iso)}`;
};

async function undo(r) {
    error.value = '';
    try {
        const { data } = await api.post(`/my/meals/money/${r.order_id}/undo`);
        paid.value = data.data.paid;
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    }
}

onMounted(async () => {
    try {
        paid.value = (await api.get('/my/meals/money')).data.data.paid;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
