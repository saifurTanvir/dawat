<template>
    <!-- Owner (30 Dec): 10 points a meal; every 5th meal ৳10, ৳20, ৳30, ৳40 off, then again. -->
    <details v-if="data" class="group rounded-[var(--radius-plate)] bg-turmeric-soft p-5">
        <summary class="flex cursor-pointer list-none items-start justify-between gap-3">
            <span>
                <span class="block text-sm text-muted">⭐ আপনার পয়েন্ট</span>
                <span class="block font-serif text-3xl font-bold">{{ bn(data.points) }}</span>
                <span class="mt-1 block text-sm font-semibold text-leaf-deep">{{ nextLine }}</span>
            </span>
            <span class="shrink-0 text-sm font-semibold text-leaf" aria-hidden="true"><span class="group-open:hidden">বিস্তারিত ▾</span><span class="hidden group-open:inline">বন্ধ ▴</span></span>
        </summary>
        <div class="mt-3 text-sm">
            <p>প্রতিটা খাবার পৌঁছালে ১০ পয়েন্ট। প্রতি ৫ নম্বর খাবারে ছাড়: ৫ নম্বরে ৳১০, ১০ নম্বরে ৳২০, ১৫ নম্বরে ৳৩০, ২০ নম্বরে ৳৪০ — তারপর আবার ৳১০ থেকে।</p>
            <p class="mt-1 text-muted">এ পর্যন্ত {{ bn(data.meals) }}টা খাবার পৌঁছেছে<template v-if="data.saved_paisa"> · ছাড় পেয়েছেন {{ taka(data.saved_paisa) }}</template></p>
            <ul v-if="data.history.length" class="mt-3 divide-y divide-rule">
                <li v-for="h in data.history.slice(0, 10)" :key="h.id" class="flex justify-between gap-3 py-1.5">
                    <span>{{ bn(h.no) }} নম্বর · {{ h.date }} {{ h.meal }}</span>
                    <span class="shrink-0 font-semibold">
                        <template v-if="h.discount_paisa">🎁 {{ taka(h.discount_paisa) }} ছাড়<template v-if="h.points"> · </template></template>
                        <template v-if="h.points">+{{ bn(h.points) }}</template>
                        <span v-else-if="!h.arrived" class="font-normal text-muted">আসছে</span>
                    </span>
                </li>
            </ul>
        </div>
    </details>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { api } from '@/lib/api';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';

const data = ref(null);
const nextLine = computed(() => {
    const d = data.value;
    if (!d) return '';
    return d.next_in === 1
        ? `পরের খাবারেই ${taka(d.next_paisa)} ছাড়!`
        : `আর ${bn(d.next_in)}টা খাবার পরে ${taka(d.next_paisa)} ছাড়`;
});

onMounted(async () => {
    try {
        data.value = (await api.get('/my/loyalty')).data.data;
    } catch {
        data.value = null;
    }
});
</script>
