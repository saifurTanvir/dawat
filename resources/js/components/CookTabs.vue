<template>
    <!-- Simple cook journey: her pages, big and always in the same place. -->
    <nav class="sticky top-0 z-10 -mx-4 mb-4 grid grid-cols-6 gap-1 border-b border-rule bg-steel px-4 py-2" aria-label="গৃহিণীর পাতা">
        <RouterLink
            v-for="t in tabs"
            :key="t.to"
            :to="t.to"
            class="flex min-h-12 flex-col items-center justify-center rounded-xl px-0.5 text-center text-xs leading-tight font-semibold"
            :class="route.path === t.to ? 'bg-leaf text-white' : 'bg-plate text-ink'"
            :aria-current="route.path === t.to ? 'page' : undefined"
        >
            <span aria-hidden="true">{{ t.icon }}</span>
            <span>{{ t.label }}</span>
        </RouterLink>
    </nav>
</template>

<script setup>
import { useRoute } from 'vue-router';

const route = useRoute();
const tabs = [
    // F210 (owner, 18 Dec): এখন first (only the job at hand), আজ (the whole day) before দাম হিসাব
    { to: '/cook', label: 'এখন', icon: '⏰' },
    { to: '/cook/money', label: 'টাকার হিসাব', icon: '🧾' },
    { to: '/cook/paid', label: 'পাওয়া টাকা', icon: '💰' },
    { to: '/cook/today', label: 'আজ', icon: '🍳' },
    // F175
    { to: '/cook/price', label: 'দাম হিসাব', icon: '🧮' },
    // F151
    { to: '/cook/settings', label: 'সেটিংস', icon: '⚙️' },
];
</script>
