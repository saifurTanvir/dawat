<template>
    <!-- F138: an area dropdown you can type into — Bangla name or English (badda, mirpur). -->
    <div ref="root" class="relative" @keydown.esc.prevent="close">
        <button
            :id="id"
            ref="trigger"
            type="button"
            class="field flex w-full items-center justify-between gap-2 text-left"
            :aria-label="ariaLabel"
            aria-haspopup="listbox"
            :aria-expanded="open"
            @click="toggle"
        >
            <span :class="selected ? '' : 'text-muted'" class="truncate">{{ selected ? labelOf(selected) : placeholder }}</span>
            <span aria-hidden="true" class="text-muted">▾</span>
        </button>

        <div v-if="open" class="mt-1 rounded-[var(--radius-plate)] border border-rule bg-plate p-2 shadow-sm">
            <input
                ref="search"
                v-model="query"
                type="search"
                class="field"
                placeholder="এলাকার নাম লিখুন… (যেমন বাড্ডা বা badda)"
                aria-label="এলাকা খুঁজুন"
                autocomplete="off"
                @keydown.down.prevent="move(1)"
                @keydown.up.prevent="move(-1)"
                @keydown.enter.prevent="pick(matches[active])"
            />
            <ul :id="`${id}-list`" role="listbox" class="mt-2 max-h-72 overflow-y-auto overscroll-contain">
                <li
                    v-for="(area, i) in matches"
                    :key="area[valueKey]"
                    role="option"
                    :aria-selected="area[valueKey] === modelValue"
                    class="flex min-h-11 cursor-pointer items-center justify-between gap-2 rounded-lg px-3"
                    :class="[i === active ? 'bg-leaf-soft' : '', area[valueKey] === modelValue ? 'font-semibold text-leaf-deep' : '']"
                    @mouseenter="active = i"
                    @click="pick(area)"
                >
                    <span>{{ area.name }}</span>
                    <span v-if="area.distance_m != null" class="shrink-0 text-sm text-muted">{{ distanceText(area.distance_m) }}</span>
                </li>
                <li v-if="!matches.length" class="px-3 py-3 text-sm text-muted">"{{ query }}" নামে কোনো এলাকা পাওয়া যায়নি।</li>
            </ul>
        </div>
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { distanceText } from '@/lib/format';
import { soundsLike } from '@/lib/banglaSearch';

const props = defineProps({
    modelValue: { type: [Number, String, null], default: null },
    areas: { type: Array, required: true }, // [{ id, slug, name, distance_m? }]
    valueKey: { type: String, default: 'id' }, // "id" or "slug"
    placeholder: { type: String, default: 'এলাকা বেছে নিন' },
    ariaLabel: { type: String, default: 'এলাকা' },
    id: { type: String, default: 'area-picker' },
});
const emit = defineEmits(['update:modelValue']);

const root = ref(null);
const trigger = ref(null);
const search = ref(null);
const open = ref(false);
const query = ref('');
const active = ref(0);

const selected = computed(() => props.areas.find((a) => a[props.valueKey] === props.modelValue) ?? null);
const labelOf = (a) => (a.distance_m != null ? `${a.name} (${distanceText(a.distance_m)})` : a.name);

// Bangla and English spellings both match; spaces and dashes don't matter.
const norm = (s) => String(s ?? '').toLowerCase().replace(/[\s\-_()]+/g, '');
const matches = computed(() => {
    const q = norm(query.value);
    if (!q) return props.areas;
    // F152: English letters find Bangla names by sound too ("badda" → বাড্ডা).
    return props.areas.filter((a) => norm(a.name).includes(q) || norm(a.slug).includes(q) || soundsLike(a.name, query.value));
});
watch(query, () => { active.value = 0; });

async function toggle() {
    if (open.value) return close();
    open.value = true;
    query.value = '';
    active.value = Math.max(0, matches.value.findIndex((a) => a[props.valueKey] === props.modelValue));
    await nextTick();
    search.value?.focus();
}
function close() {
    if (!open.value) return;
    open.value = false;
    trigger.value?.focus();
}
function move(step) {
    if (!matches.value.length) return;
    active.value = (active.value + step + matches.value.length) % matches.value.length;
}
function pick(area) {
    if (!area) return;
    emit('update:modelValue', area[props.valueKey]);
    close();
}
const outside = (e) => { if (open.value && root.value && !root.value.contains(e.target)) open.value = false; };
onMounted(() => document.addEventListener('pointerdown', outside));
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside));
</script>
