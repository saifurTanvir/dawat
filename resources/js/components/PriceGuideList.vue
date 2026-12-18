<template>
    <!-- F145: the price guide list — on its own page and inside "new post". -->
    <div>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error" class="error-text mt-6" role="alert">{{ error }}</p>
        <p v-else-if="!groups.length" class="mt-6 text-muted">এখনো কোনো তালিকা দেওয়া হয়নি।</p>

        <template v-else>
            <div v-for="g in groups" :key="g.price" class="mt-5 rounded-[var(--radius-plate)] bg-plate p-4">
                <div class="flex items-baseline justify-between gap-2">
                    <p class="text-xl font-bold">{{ tk(g.price) }}</p>
                    <p v-if="g.share.cook !== g.share.price" class="text-sm font-semibold text-leaf">আপনি পাবেন {{ tk(g.share.cook) }}</p>
                </div>
                <ul class="mt-2 space-y-1 text-sm">
                    <li v-for="item in g.items" :key="item.id" class="leading-relaxed">• {{ item.title }}</li>
                </ul>
            </div>
            <p v-if="feeText" class="mt-4 text-xs text-muted">{{ feeText }}</p>
        </template>
    </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { cookShare } from '@/lib/fees';

const items = ref([]);
const fees = ref(null);
const loading = ref(true);
const error = ref('');

const tk = (paisa) => `৳${bn(Number.isInteger(paisa / 100) ? paisa / 100 : (paisa / 100).toFixed(2))}`;

const groups = computed(() => {
    const byPrice = new Map();
    for (const item of items.value) {
        if (!byPrice.has(item.price_paisa)) byPrice.set(item.price_paisa, []);
        byPrice.get(item.price_paisa).push(item);
    }
    return [...byPrice.entries()]
        .sort((a, b) => a[0] - b[0])
        .map(([price, list]) => ({ price, items: list, share: cookShare(price / 100, fees.value) }));
});

const feeText = computed(() => {
    const f = fees.value;
    if (!f) return '';
    const parts = [];
    if (f.platform?.value) parts.push(`দাওয়াতের ফি ${f.platform.text}`);
    if (f.delivery?.value) parts.push(`ডেলিভারি খরচ ${f.delivery.text}`);
    if (f.box?.value) parts.push(`খাবারের বক্সের ভাগ ${f.box.text}`); // F215
    return parts.length ? `"আপনি পাবেন" মানে দাম থেকে ${parts.join(' আর ')} কাটার পরে। গ্রাহক নিজে এসে নিলে কিছু কাটা হয় না।` : '';
});

onMounted(async () => {
    try {
        const { data } = await api.get('/price-guide');
        items.value = data.data;
        fees.value = data.fees;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
