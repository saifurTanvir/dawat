<template>
    <!-- F170 (owner, 8 Dec): one closable card per part of a page -->
    <details class="fold-card mt-4 rounded-[var(--radius-plate)] border border-rule bg-plate" :open="open">
        <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 px-5 py-3">
            <span class="flex-1">
                <span class="block font-semibold">{{ title }}</span>
                <span v-if="hint" class="block text-sm text-muted">{{ hint }}</span>
            </span>
            <span class="fold-arrow text-lg text-muted" aria-hidden="true">▾</span>
        </summary>
        <div class="border-t border-rule px-5 pb-5 pt-2">
            <slot />
        </div>
    </details>
</template>

<script setup>
defineProps({
    title: { type: String, required: true },
    hint: { type: String, default: '' },
    open: { type: Boolean, default: false },
});
</script>

<style scoped>
.fold-card summary::-webkit-details-marker {
    display: none;
}
.fold-arrow {
    transition: transform 0.15s;
}
.fold-card[open] .fold-arrow {
    transform: rotate(180deg);
}
</style>
