<template>
    <!-- Owner, 3 Dec: proof — what our cooks really sent lately, and what the customer paid. One slim row. -->
    <section v-if="items.length" class="my-6" aria-labelledby="cooked-title">
        <div class="flex items-baseline justify-between gap-3">
            <h2 id="cooked-title" class="font-semibold">গৃহিণীদের রান্না, যা সত্যি পৌঁছেছে</h2>
            <span class="shrink-0 text-xs text-muted">সরিয়ে দেখুন ›</span>
        </div>
        <ul class="-mx-4 mt-2 flex snap-x snap-mandatory scroll-px-4 gap-3 overflow-x-auto px-4 pb-2" tabindex="0" aria-label="সাম্প্রতিক খাবারের ছবি">
            <li v-for="it in items" :key="it.id" class="w-36 shrink-0 snap-start">
                <figure>
                    <img :src="it.image" :alt="it.title" loading="lazy" class="aspect-square w-full rounded-xl bg-leaf-soft object-cover" />
                    <figcaption class="mt-1.5">
                        <span class="line-clamp-2 text-sm leading-snug font-semibold">{{ it.title }}</span>
                        <span class="block text-sm font-bold text-leaf-deep">{{ taka(it.paid_paisa) }}</span>
                        <span class="block truncate text-xs text-muted">{{ [it.day, it.meal].filter(Boolean).join(' ') }} · {{ it.cook }}</span>
                    </figcaption>
                </figure>
            </li>
        </ul>
        <p class="text-xs text-muted">দাম = গ্রাহক এক প্লেটের জন্য যা দিয়েছেন (ডেলিভারিসহ)।</p>
    </section>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { api } from '@/lib/api';
import { taka } from '@/lib/format';

const items = ref([]);

onMounted(async () => {
    try {
        items.value = (await api.get('/cooked-lately')).data.data;
    } catch {
        // a nice-to-have: the home page works without it
    }
});
</script>
