<template>
    <!-- Simple area-manager journey: five pages, always in the same place. -->
    <nav class="sticky top-0 z-10 -mx-4 mb-4 grid grid-cols-5 gap-1 border-b border-rule bg-steel px-3 py-2" aria-label="এলাকা ম্যানেজারের পাতা">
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
    { to: '/shahidar', label: 'আজকের কাজ', icon: '🛵' },
    { to: '/shahidar/boxes', label: 'বক্সের হিসাব', icon: '📦' },
    { to: '/shahidar/cash', label: 'হাতের টাকা', icon: '💵' },
    { to: '/shahidar/income', label: 'আমার আয়', icon: '💰' },
    { to: '/shahidar/people', label: 'আমার মানুষ', icon: '👥' },
];
</script>
