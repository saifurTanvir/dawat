<template>
    <!-- Simple cook journey: her four pages, big and always in the same place. -->
    <nav class="sticky top-0 z-10 -mx-4 mb-4 grid grid-cols-4 gap-1 border-b border-rule bg-steel px-4 py-2" aria-label="গৃহিণীর পাতা">
        <RouterLink
            v-for="t in tabs"
            :key="t.to"
            :to="t.to"
            class="flex min-h-12 flex-col items-center justify-center rounded-xl px-1 text-center text-sm font-semibold"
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
    { to: '/cook', label: 'আজকের কাজ', icon: '🍳' },
    { to: '/cook/money', label: 'টাকার হিসাব', icon: '🧾' },
    { to: '/cook/paid', label: 'পাওয়া টাকা', icon: '💰' },
    // F151
    { to: '/cook/settings', label: 'সেটিংস', icon: '⚙️' },
];
</script>
