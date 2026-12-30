<template>
    <section class="pt-2" aria-labelledby="aminc-title">
        <AmTabs />
        <h1 id="aminc-title" class="font-serif text-xl font-bold">আমার আয়</h1>

        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="inc">
            <p v-if="inc.per_parcel === false" class="rounded-[var(--radius-plate)] bg-plate p-4 text-sm">আপনি মাসিক বেতনে আছেন — বক্সপ্রতি আলাদা আয় নেই।</p>
            <p v-else class="text-sm text-muted">প্রতিটা বক্স পৌঁছে দিলে আপনি পান: {{ inc.rule }}।</p>

            <!-- Two lines: owed and got. Each opens its detail. -->
            <button type="button" class="mt-4 flex w-full items-center justify-between rounded-[var(--radius-plate)] bg-leaf p-5 text-left text-white" :aria-expanded="open === 'due'" @click="toggle('due')">
                <span>
                    <span class="block text-sm opacity-90">মোট পাবেন</span>
                    <span class="font-serif text-3xl font-bold">{{ taka(inc.due_paisa) }}</span>
                </span>
                <span aria-hidden="true">{{ open === 'due' ? '▲' : '▼' }}</span>
            </button>
            <div v-if="open === 'due'" class="mt-2 space-y-2">
                <p v-if="!inc.due_days.length" class="rounded-[var(--radius-plate)] bg-plate p-4 text-sm text-muted">এখন পাওনা কিছু নেই।</p>
                <DayList :days="inc.due_days" />
            </div>

            <button type="button" class="mt-3 flex w-full items-center justify-between rounded-[var(--radius-plate)] bg-plate p-5 text-left" :aria-expanded="open === 'paid'" @click="toggle('paid')">
                <span>
                    <span class="block text-sm text-muted">মোট পেয়েছেন</span>
                    <span class="font-serif text-3xl font-bold">{{ taka(inc.paid_paisa) }}</span>
                </span>
                <span aria-hidden="true">{{ open === 'paid' ? '▲' : '▼' }}</span>
            </button>
            <div v-if="open === 'paid'" class="mt-2 space-y-3">
                <p v-if="!inc.payouts.length" class="rounded-[var(--radius-plate)] bg-plate p-4 text-sm text-muted">এখনো কোনো আয় দেওয়া হয়নি।</p>
                <div v-for="p in inc.payouts" :key="p.id" class="rounded-[var(--radius-plate)] border-2 border-leaf/30 bg-plate p-4">
                    <p class="flex justify-between font-semibold"><span>{{ p.day }} দেওয়া হয়েছে</span><span>{{ taka(p.amount_paisa) }}</span></p>
                    <p class="text-xs text-muted">{{ bn(p.boxes) }}টা বক্স<template v-if="p.note"> · {{ p.note }}</template></p>
                    <DayList :days="p.days" class="mt-2" />
                </div>
            </div>
        </template>
    </section>
</template>

<script setup>
import { defineComponent, h, onMounted, ref } from 'vue';
import AmTabs from '@/components/AmTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';

const loading = ref(true);
const inc = ref(null);
const error = ref('');
const open = ref('');
const toggle = (which) => (open.value = open.value === which ? '' : which);

/** Day by day: the total, and each customer's box with what he earned and the cash he took. */
const DayList = defineComponent({
    props: { days: { type: Array, required: true } },
    setup(props) {
        return () =>
            h(
                'div',
                { class: 'space-y-2' },
                props.days.map((d) =>
                    h('details', { class: 'rounded-xl bg-plate p-3', key: d.date }, [
                        h('summary', { class: 'flex cursor-pointer justify-between font-semibold' }, [h('span', d.day), h('span', taka(d.total_paisa))]),
                        h(
                            'ul',
                            { class: 'mt-2 divide-y divide-rule text-sm' },
                            d.rows.map((r) =>
                                h('li', { class: 'flex justify-between gap-3 py-1.5', key: r.order_id }, [
                                    h('span', [r.customer, h('span', { class: 'text-muted' }, ` · ${r.meal}`), r.cash_paisa ? h('span', { class: 'block text-xs text-muted' }, `নগদ নিয়েছেন ${taka(r.cash_paisa)}`) : null]),
                                    h('span', { class: 'shrink-0 font-semibold' }, taka(r.amount_paisa)),
                                ]),
                            ),
                        ),
                    ]),
                ),
            );
    },
});

onMounted(async () => {
    try {
        inc.value = (await api.get('/shahidar/income')).data.data;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
