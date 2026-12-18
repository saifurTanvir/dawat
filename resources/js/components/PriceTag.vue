<template>
    <!-- F217 (owner, 18 Dec): wherever a price is shown, an offer shows the same way —
         the old price struck through in red, the new one, and "🎁 অফার: ৳১০০ ছাড়". -->
    <span class="inline-flex flex-wrap items-baseline gap-x-1.5" :class="inline ? '' : 'max-w-[9.5rem] justify-end'">
        <s v-if="off > 0" class="text-[0.85em] font-normal text-chili decoration-2" aria-label="আগের দাম">{{ taka(fullPrice) }}</s>
        <span>{{ taka(total) }}</span>
        <span v-if="off > 0 && chip" class="text-xs leading-snug font-semibold text-leaf-deep" :class="[inline ? '' : 'basis-full text-right', chipClass]">🎁 {{ label ?? `অফার: ${taka(off)} ছাড়` }}</span>
    </span>
</template>

<script setup>
import { computed } from 'vue';
import { taka } from '@/lib/format';

const props = defineProps({
    /** what is paid (paisa) */
    total: { type: Number, default: 0 },
    /** the price before the offer (paisa); defaults to total + off */
    full: { type: Number, default: null },
    /** what the offer lets off (paisa, ≥ 0) */
    off: { type: Number, default: 0 },
    /** show the "🎁 অফার" line under the price */
    chip: { type: Boolean, default: true },
    chipClass: { type: String, default: '' },
    /** the note's words instead of "অফার: ৳… ছাড়" (a cook: "দাওয়াতের ফি ৳১৫ মাফ") */
    label: { type: String, default: null },
    /** inside a line of text: the "🎁 অফার" note follows on the same line */
    inline: { type: Boolean, default: false },
});

const fullPrice = computed(() => props.full ?? props.total + props.off);
</script>
