<template>
    <!-- F52, compact: a visitor who already picked a place gets the same three ways in, then their food. -->
    <section v-if="compact" aria-labelledby="home-title" class="pt-1">
        <h1 id="home-title" class="font-serif text-xl leading-snug font-bold text-leaf-deep">
            পাড়ার ঘরোয়া খাবার খান, রান্না করে আয় করুন
        </h1>
        <nav aria-label="শুরু করুন" class="mt-3 grid grid-cols-2 gap-2">
            <RouterLink to="/regular" :class="[TILE, 'ring-2 ring-turmeric']">
                <span :class="[ICON, 'bg-leaf-soft text-leaf']"><svg viewBox="0 0 24 24" class="size-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4M8 14h2M14 14h2M8 17h2" /></svg></span>
                প্রতিদিনের দুপুরের খাবার বুক করুন
            </RouterLink>
            <RouterLink v-if="auth.isSignedIn" to="/cook" :class="[TILE, 'ring-2 ring-turmeric']">
                <span :class="[ICON, 'bg-turmeric-soft text-leaf-deep']"><svg viewBox="0 0 24 24" class="size-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 13h16a6 6 0 0 1-6 6h-4a6 6 0 0 1-6-6Z" /><path d="M12 9V6M8 9V7M16 9V7M2 13h20" /></svg></span>
                ঘরের রান্না বিক্রি করুন
            </RouterLink>
            <a v-else href="/rannaghor" :class="[TILE, 'ring-2 ring-turmeric']">
                <span :class="[ICON, 'bg-turmeric-soft text-leaf-deep']"><svg viewBox="0 0 24 24" class="size-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 13h16a6 6 0 0 1-6 6h-4a6 6 0 0 1-6-6Z" /><path d="M12 9V6M8 9V7M16 9V7M2 13h20" /></svg></span>
                ঘরের রান্না বিক্রি করুন
            </a>
            <a href="#feed-title" :class="TILE" @click.prevent="$emit('find-food')">
                <span :class="[ICON, 'bg-leaf-soft text-leaf']"><svg viewBox="0 0 24 24" class="size-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8" /><circle cx="12" cy="12" r="4" /></svg></span>
                আজকের খাবার অর্ডার করুন
            </a>
            <RouterLink to="/join/area-manager" :class="TILE">
                <span :class="[ICON, 'bg-turmeric-soft text-leaf-deep']"><svg viewBox="0 0 24 24" class="size-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="5.5" cy="16.5" r="3.5" /><circle cx="18.5" cy="16.5" r="3.5" /><path d="M5.5 16.5L9 9h6l3.5 7.5M9 9l3 7.5h-6.5M14 5h2.5L15 9" /></svg></span>
                <span>এলাকা ম্যানেজার হিসেবে কাজ করুন<span class="block text-xs font-normal text-muted">মাসে {{ incomeShort }}</span></span>
            </RouterLink>
        </nav>
        <details class="mt-2 text-[0.9375rem]">
            <summary class="cursor-pointer py-2 font-semibold text-leaf">দাওয়াত কীভাবে কাজ করে?</summary>
            <ol class="mt-1 space-y-2 leading-relaxed">
                <li v-for="(step, i) in steps" :key="i" class="flex gap-2.5">
                    <span class="grid size-7 shrink-0 place-items-center rounded-full bg-leaf-soft font-bold">{{ bn(i + 1) }}</span>
                    <span>{{ step }}</span>
                </li>
            </ol>
        </details>
    </section>

    <!-- F52: the first screen for a new visitor: what Dawat is, and three ways in. -->
    <section v-else aria-labelledby="home-title" class="pt-1">
        <h1 id="home-title" class="font-serif text-[1.625rem] leading-snug font-bold text-leaf-deep">
            পাড়ার ঘরোয়া খাবার খান, রান্না করে আয় করুন
        </h1>
        <p class="mt-2 text-muted">
            আপনি কী করতে চান?
            <a v-if="servingNames" href="#where-live" class="font-semibold text-leaf underline-offset-2 hover:underline">কোন কোন এলাকায় সেবা পাবেন? ↓</a>
        </p>

        <nav aria-label="শুরু করুন" class="mt-4 space-y-2.5">
            <!-- F117 (owner, 29 Nov): daily lunch first and highlighted, then cooks (highlighted), then today's food, then area managers. -->
            <RouterLink to="/regular" :class="[DOOR, 'ring-2 ring-turmeric']">
                <span :class="[ART, 'bg-leaf-soft text-leaf']">
                    <svg viewBox="0 0 24 24" class="size-9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4M8 14h2M14 14h2M8 17h2" /></svg>
                </span>
                <span class="flex-1">
                    <strong class="block text-[1.0625rem]">প্রতিদিনের দুপুরের খাবার বুক করুন</strong>
                    <span class="block text-sm text-muted">একবার বুক করলেই প্রতিদিন খাবার পাবেন। টাকা দিন খাবার হাতে পেয়ে, বা চাইলে সপ্তাহে/মাসে একবারে।</span>
                </span>
                <Chevron />
            </RouterLink>

            <component :is="auth.isSignedIn ? RouterLink : 'a'" v-bind="auth.isSignedIn ? { to: '/cook' } : { href: '/rannaghor' }" :class="[DOOR, 'ring-2 ring-turmeric']">
                <span :class="[ART, 'bg-turmeric-soft text-leaf-deep']">
                    <svg viewBox="0 0 24 24" class="size-9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 13h16a6 6 0 0 1-6 6h-4a6 6 0 0 1-6-6Z" /><path d="M12 9V6M8 9V7M16 9V7M2 13h20" /></svg>
                </span>
                <span class="flex-1">
                    <strong class="block text-[1.0625rem]">ঘরের রান্না বিক্রি করুন</strong>
                    <span class="block text-sm text-muted">পরিবারের জন্য রান্নার পাশাপাশি একটু বেশি রান্না করে পাড়ায় বিক্রি করুন।</span>
                </span>
                <Chevron />
            </component>

            <a href="#feed-title" :class="DOOR" @click.prevent="$emit('find-food')">
                <img v-if="doorPhoto" :src="doorPhoto" alt="" @error="broken.add(doorPhoto)" :class="[ART, 'object-cover']" />
                <span v-else :class="[ART, 'bg-leaf-soft text-leaf']">
                    <svg viewBox="0 0 24 24" class="size-9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8" /><circle cx="12" cy="12" r="4" /></svg>
                </span>
                <span class="flex-1">
                    <strong class="block text-[1.0625rem]">আজকের খাবার অর্ডার করুন</strong>
                    <span class="block text-sm text-muted">{{ todayLine }}</span>
                </span>
                <Chevron />
            </a>

            <!-- F53: the offer that brings in runners -->
            <RouterLink to="/join/area-manager" :class="DOOR">
                <span :class="[ART, 'bg-turmeric-soft text-leaf-deep']">
                    <svg viewBox="0 0 24 24" class="size-9" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="5.5" cy="16.5" r="3.5" /><circle cx="18.5" cy="16.5" r="3.5" /><path d="M5.5 16.5L9 9h6l3.5 7.5M9 9l3 7.5h-6.5M14 5h2.5L15 9" /></svg>
                </span>
                <span class="flex-1">
                    <strong class="block text-[1.0625rem]">এলাকা ম্যানেজার হিসেবে কাজ করুন</strong>
                    <span class="block font-semibold text-leaf">মাসে {{ incomeText }} আয়ের সুযোগ</span>
                    <span class="block text-sm text-muted">নিজের এলাকায় খাবার সংগ্রহ করে পৌঁছে দিন। নারী-পুরুষ সবাই আবেদন করতে পারবেন।</span>
                </span>
                <Chevron />
            </RouterLink>
        </nav>

        <ul v-if="trust.length" class="mt-4 flex flex-wrap gap-2 text-sm" aria-label="দাওয়াত সম্পর্কে">
            <li v-for="t in trust" :key="t" class="rounded-full bg-plate px-3 py-1">{{ t }}</li>
        </ul>

        <div v-if="samples.length" class="mt-6">
            <h2 class="text-lg font-bold">{{ hasToday ? 'আজ যা রান্না হয়েছে' : 'সাম্প্রতিক ঘরোয়া খাবার' }}</h2>
            <ul class="-mx-4 mt-2 flex gap-2.5 overflow-x-auto px-4 pb-1 [scrollbar-width:none]">
                <li v-for="(s, i) in samples" :key="i" class="w-40 shrink-0 overflow-hidden rounded-2xl bg-plate">
                    <component :is="s.id ? RouterLink : 'div'" v-bind="s.id ? { to: `/p/${s.id}` } : {}" class="block">
                        <img :src="s.image_url" :alt="s.title" class="h-24 w-full bg-leaf-soft object-cover" @error="broken.add(s.image_url)" loading="lazy" decoding="async" />
                        <div class="px-2.5 py-2">
                            <p class="truncate text-sm font-bold">{{ tidy(s.title) }}</p>
                            <p class="truncate text-xs text-muted">
                                {{ taka(s.price_paisa) }}<template v-if="s.area"> · {{ s.area }}</template>
                            </p>
                            <p v-if="!s.today" class="text-xs text-muted">আগের দিনের রান্না</p>
                        </div>
                    </component>
                </li>
            </ul>
        </div>

        <div class="mt-7">
            <h2 class="text-lg font-bold">দাওয়াত কীভাবে কাজ করে?</h2>
            <ol class="mt-2 space-y-2.5 text-[0.9375rem] leading-relaxed">
                <li v-for="(step, i) in steps" :key="i" class="flex gap-2.5">
                    <span class="grid size-7 shrink-0 place-items-center rounded-full bg-leaf-soft font-bold">{{ bn(i + 1) }}</span>
                    <span>{{ step }}</span>
                </li>
            </ol>
        </div>
    </section>
</template>

<script setup>
import { computed, h, onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '@/lib/api';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';
import { useAuthStore } from '@/stores/auth';

const auth = useAuthStore();

const props = defineProps({
    areas: { type: Array, default: () => [] },
    // A returning visitor who already picked a place: headline and doors only.
    compact: { type: Boolean, default: false },
});
defineEmits(['find-food']);

// Where delivery runs now, as ticked in admin (F111).
const servingNames = computed(() => {
    const names = props.areas.filter((a) => a.serving).map((a) => a.name);
    return names.length > 1 ? `${names.slice(0, -1).join(', ')} আর ${names.at(-1)}` : (names[0] ?? '');
});

const Chevron = () => h('svg', { viewBox: '0 0 24 24', class: 'size-5 shrink-0 text-leaf', fill: 'none', stroke: 'currentColor', 'stroke-width': 2, 'aria-hidden': 'true' }, [h('path', { d: 'M9 6l6 6-6 6' })]);

const DOOR = 'flex items-center gap-3.5 rounded-[var(--radius-plate)] bg-plate p-3.5 text-ink shadow-[0_1px_0_var(--color-rule)] transition-colors hover:bg-leaf-soft/40';
const ART = 'grid size-[4.5rem] shrink-0 place-items-center rounded-[0.875rem]';
const TILE = 'flex items-center gap-2.5 rounded-2xl bg-plate p-2.5 text-sm leading-snug font-semibold text-ink shadow-[0_1px_0_var(--color-rule)] hover:bg-leaf-soft/40';
const ICON = 'grid size-10 shrink-0 place-items-center rounded-xl';

const summary = ref(null);

// A photo that fails to load is dropped instead of showing an empty box.
const broken = reactive(new Set());
const samples = computed(() => (summary.value?.samples ?? []).filter((s) => s.image_url && !broken.has(s.image_url)));
const hasToday = computed(() => samples.value.some((s) => s.today));
const doorPhoto = computed(() => samples.value[0]?.image_url ?? null);

const todayLine = computed(() => {
    const t = summary.value?.today;
    if (t?.count) return `আশেপাশে আজ ${bn(t.count)}টা রান্না, ${taka(t.min_price_paisa)} থেকে`;
    return 'আপনার আশপাশে আজ কী রান্না হয়েছে, দেখে পছন্দের খাবার অর্ডার করুন।';
});

// F53: the shahidar offer, in taka a month (config dawat.shahidar.income).
const income = computed(() => summary.value?.shahidar_income ?? { min: 20000, max: 30000 });
const fmt = (n) => bn(Number(n).toLocaleString('en-US'));
const incomeText = computed(() => `৳${fmt(income.value.min)}–৳${fmt(income.value.max)}`);
const incomeShort = computed(() => `${bn(Math.round(income.value.min / 1000))}–${bn(Math.round(income.value.max / 1000))} হাজার টাকা`);

const trust = computed(() => {
    const s = summary.value;
    if (!s) return [];
    const out = [];
    if (s.kitchens) out.push(`${fmt(s.kitchens)} জন যাচাইকৃত গৃহিণী`);
    if (s.rating?.avg && s.rating.count >= 3) out.push(`★ গড় রেটিং ${bn(s.rating.avg)}`);
    out.push('খাবার হাতে পেয়ে টাকা দিন');
    return out;
});

// UI copy master (owner, 18 Dec): "ভাত ,ডাল" shows as "ভাত, ডাল".
const tidy = (t) => (t ?? '').replace(/\s*,\s*/g, ', ').trim();

const steps = [
    'পাড়ার গৃহিণীরা তাঁদের রান্না করা খাবারের তথ্য দেন। দাওয়াত টিম প্রতিটি রান্নাঘর যাচাই করে অনুমোদন দেয়।',
    'আজকের খাবার থেকে পছন্দেরটায় "নিতে চাই" চেপে অর্ডার করুন, অথবা সপ্তাহ বা মাসের জন্য নিয়মিত খাবার বুক করুন।',
    'এলাকা ম্যানেজার আপনার খাবার সংগ্রহ করে বাসা বা অফিসে পৌঁছে দেবেন।',
];

onMounted(async () => {
    try {
        const { data } = await api.get('/home');
        summary.value = data.data;
    } catch {
        // The doors work without the numbers.
    }
});
</script>
