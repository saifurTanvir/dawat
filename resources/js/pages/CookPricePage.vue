<template>
    <!-- F175: build a plate and see what it costs at today's market, a fair price and what stays with her. -->
    <section class="pt-2 pb-10" aria-labelledby="price-title">
        <CookTabs />
        <h1 id="price-title" class="font-serif text-xl font-bold">দাম হিসাব</h1>
        <p class="text-sm text-muted">প্লেটে যা দেবেন বেছে নিন — বাজারদরে খরচ কত, কত দাম রাখলে ভালো, আর আপনার হাতে কত থাকবে, দেখে নিন।</p>

        <div v-if="catalog?.offers?.length" class="mt-3"><p v-for="t in catalog.offers" :key="t" class="mb-3 rounded-xl border-2 border-leaf bg-leaf-soft p-3 text-sm font-semibold text-leaf-deep">🎁 অফার · {{ t }}</p><p class="-mt-2 mb-3 text-xs text-muted">অফারের দিনগুলোতে দাওয়াতের ফি নিচের হিসাবের চেয়ে কম কাটা হবে, তাই হাতে বেশি থাকবে।</p></div>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="catalog">
            <!-- 1. Rice first -->
            <section v-if="riceSection" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4" aria-labelledby="rice-h">
                <h2 id="rice-h" class="font-semibold">১. ভাত</h2>
                <div class="mt-2 flex flex-wrap gap-2" role="radiogroup" aria-labelledby="rice-h">
                    <button
                        v-for="d in riceSection.groups[0].dishes"
                        :key="d.id"
                        type="button"
                        role="radio"
                        :aria-checked="rice === d.id"
                        class="rounded-full border-2 px-3 py-2 text-sm"
                        :class="rice === d.id ? 'border-leaf bg-leaf text-white' : 'border-rule bg-white'"
                        @click="rice = d.id"
                    >{{ d.name }} <span class="opacity-75">{{ taka(d.cost_paisa) }}</span></button>
                    <button type="button" role="radio" :aria-checked="rice === null" class="rounded-full border-2 px-3 py-2 text-sm" :class="rice === null ? 'border-leaf bg-leaf text-white' : 'border-rule bg-white'" @click="rice = null">ভাত ছাড়া</button>
                </div>
            </section>

            <!-- 2. Everything else, added with + -->
            <section class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4" aria-labelledby="items-h">
                <h2 id="items-h" class="font-semibold">২. সাথে কী কী</h2>
                <p v-if="!items.length" class="mt-1 text-sm text-muted">নিচে "+" চেপে তরকারি, সবজি, ভর্তা, ডাল যোগ করুন।</p>
                <ul class="mt-2 space-y-2">
                    <li v-for="(it, i) in items" :key="`${it.id}-${i}`" class="flex items-center justify-between gap-3 rounded-xl bg-steel px-3 py-2">
                        <span class="text-sm"><span class="text-muted">{{ it.sectionLabel }}:</span> {{ it.name }}</span>
                        <span class="flex shrink-0 items-center gap-3">
                            <span class="text-sm">{{ taka(it.cost_paisa) }}</span>
                            <button type="button" class="rounded-full px-2 text-lg text-chili" :aria-label="`${it.name} বাদ দিন`" @click="items.splice(i, 1)">✕</button>
                        </span>
                    </li>
                </ul>

                <div v-if="picking" class="mt-3 rounded-xl border-2 border-leaf bg-white p-3">
                    <template v-if="!pickSection">
                        <p class="text-sm font-semibold">কী যোগ করবেন?</p>
                        <div class="mt-2 grid grid-cols-2 gap-2">
                            <button v-for="s in addSections" :key="s.key" type="button" class="btn-quiet border-2 border-rule py-3 font-semibold" @click="chooseSection(s)">{{ s.label }}</button>
                        </div>
                    </template>
                    <template v-else-if="needsGroup && !pickGroup">
                        <p class="text-sm font-semibold">{{ pickSection.label }} — কোনটা?</p>
                        <div class="mt-2 grid grid-cols-2 gap-2">
                            <button v-for="g in pickSection.groups" :key="g.name" type="button" class="btn-quiet border-2 border-rule py-3 font-semibold" @click="pickGroup = g">{{ g.name }}</button>
                        </div>
                    </template>
                    <template v-else>
                        <p class="text-sm font-semibold">{{ pickSection.label }}<template v-if="pickGroup?.name"> — {{ pickGroup.name }}</template></p>
                        <ul class="mt-2 space-y-1">
                            <li v-for="d in pickDishes" :key="d.id">
                                <button type="button" class="flex w-full items-center justify-between gap-3 rounded-lg border border-rule px-3 py-3 text-left text-sm" @click="add(d)">
                                    <span>{{ d.name }}</span><span class="shrink-0 text-muted">{{ taka(d.cost_paisa) }}</span>
                                </button>
                            </li>
                        </ul>
                    </template>
                    <div class="mt-3 flex gap-2">
                        <button v-if="pickSection" type="button" class="text-sm text-leaf underline" @click="back">← আগের ধাপ</button>
                        <button type="button" class="ml-auto text-sm text-muted underline" @click="closePicker">বন্ধ করুন</button>
                    </div>
                </div>
                <button v-else type="button" class="btn-primary mt-3 w-full" @click="picking = true">+ যোগ করুন</button>
            </section>

            <!-- 3. Oil -->
            <section v-if="catalog.oils.length > 1" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4" aria-labelledby="oil-h">
                <h2 id="oil-h" class="font-semibold">৩. কোন তেলে রাঁধবেন</h2>
                <div class="mt-2 flex flex-wrap gap-2" role="radiogroup" aria-labelledby="oil-h">
                    <button
                        v-for="o in catalog.oils"
                        :key="o.id"
                        type="button"
                        role="radio"
                        :aria-checked="oil === o.id"
                        class="rounded-full border-2 px-3 py-2 text-sm"
                        :class="oil === o.id ? 'border-leaf bg-leaf text-white' : 'border-rule bg-white'"
                        @click="oil = o.id"
                    >{{ o.name }}</button>
                </div>
            </section>

            <!-- Result -->
            <section v-if="quote && quote.lines.length" class="mt-4 rounded-[var(--radius-plate)] bg-leaf p-5 text-white" aria-live="polite" aria-labelledby="result-h">
                <h2 id="result-h" class="text-sm">এক প্লেট রাঁধতে বাজার খরচ</h2>
                <p class="text-2xl font-bold">{{ taka(quote.cost_paisa) }}</p>
                <p class="text-xs opacity-80">গ্যাস {{ taka(quote.gas_paisa) }} ধরে</p>

                <div class="mt-4 rounded-xl bg-white/15 p-4">
                    <p class="text-sm">প্রস্তাবিত দাম (প্লেটপ্রতি)</p>
                    <p class="text-3xl font-bold">{{ taka(quote.suggested.price_paisa) }}</p>
                    <PriceRows :v="quote.suggested" />
                </div>
            </section>

            <section v-if="quote && quote.lines.length" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4" aria-labelledby="mine-h">
                <h2 id="mine-h" class="font-semibold">নিজের দাম লিখে দেখুন</h2>
                <label for="mine-price" class="sr-only">প্লেটপ্রতি দাম, টাকায়</label>
                <div class="mt-2 flex items-center gap-2">
                    <span class="text-lg">৳</span>
                    <input id="mine-price" v-model="mine" type="number" inputmode="numeric" min="1" max="5000" placeholder="যেমন ১৫০" class="w-full rounded-xl border-2 border-rule bg-white px-3 py-3 text-lg" />
                </div>
                <div v-if="quote.mine" class="mt-3 rounded-xl bg-steel p-4">
                    <PriceRows :v="quote.mine" dark />
                    <p v-if="quote.mine.keep_paisa < 0" class="mt-2 text-sm font-semibold text-chili">এই দামে বাজার খরচও ওঠে না।</p>
                    <p v-else-if="quote.mine.price_paisa > quote.suggested.price_paisa + 3000" class="mt-2 rounded-lg bg-turmeric-soft p-2 text-sm">দাম বেশি হলে অফিসের গ্রাহকেরা কম নেন — প্রস্তাবিত দামের কাছাকাছি রাখলে বেশি বিক্রি হয়।</p>
                </div>
            </section>
            <p v-if="quote && quote.lines.length" class="mt-3 text-xs text-muted">বাজারদর দাওয়াতের টিম নিয়মিত বদলায়। দাম আপনি নিজেই ঠিক করবেন — এটা শুধু হিসাবের সাহায্য।</p>
        </template>
    </section>
</template>

<script setup>
import { computed, defineComponent, h, onMounted, ref, watch } from 'vue';
import CookTabs from '@/components/CookTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { taka } from '@/lib/format';

// What she gets, what stays, what the customer sees, at one price.
const PriceRows = defineComponent({
    props: { v: { type: Object, required: true }, dark: Boolean },
    setup(props) {
        const row = (label, value, strong = false) =>
            h('div', { class: 'flex justify-between gap-3 py-0.5' }, [
                h('dt', { class: props.dark ? 'text-muted' : 'opacity-85' }, label),
                h('dd', { class: strong ? 'font-bold' : '' }, value),
            ]);
        return () =>
            h('dl', { class: 'mt-2 text-sm' }, [
                row('দাওয়াতের ভাগ', `− ${taka(props.v.fee_paisa)}`),
                ...(props.v.box_paisa ? [row('খাবারের বক্সের ভাগ', `− ${taka(props.v.box_paisa)}`)] : []), // F215
                row('আপনি পাবেন', taka(props.v.cook_paisa)),
                row('বাজার খরচের পর আপনার হাতে', taka(props.v.keep_paisa), true),
                row('গ্রাহক দেখবেন (ডেলিভারি আর বক্সসহ)', taka(props.v.customer_paisa)),
            ]);
    },
});

const loading = ref(true);
const error = ref('');
const catalog = ref(null);
const quote = ref(null);
const rice = ref(null);
const items = ref([]);
const oil = ref(null);
const mine = ref('');

const picking = ref(false);
const pickSection = ref(null);
const pickGroup = ref(null);

const riceSection = computed(() => catalog.value?.sections.find((s) => s.key === 'rice'));
const addSections = computed(() => catalog.value?.sections.filter((s) => s.key !== 'rice') ?? []);
const needsGroup = computed(() => (pickSection.value?.groups.length ?? 0) > 1 || !!pickSection.value?.groups[0]?.name);
const pickDishes = computed(() => (pickGroup.value ?? pickSection.value?.groups[0])?.dishes ?? []);

function chooseSection(s) {
    pickSection.value = s;
    pickGroup.value = null;
}
function back() {
    if (pickGroup.value) pickGroup.value = null;
    else pickSection.value = null;
}
function closePicker() {
    picking.value = false;
    pickSection.value = null;
    pickGroup.value = null;
}
function add(d) {
    items.value.push({ ...d, sectionLabel: pickGroup.value?.name || pickSection.value.label });
    closePicker();
}

let timer = null;
let seq = 0;
async function refresh() {
    const ids = [rice.value, ...items.value.map((i) => i.id)].filter(Boolean);
    const n = ++seq;
    try {
        const { data } = await api.post('/my/meal-calculator/quote', {
            dish_ids: ids,
            oil_id: oil.value,
            price_taka: mine.value ? Number(mine.value) : null,
        });
        if (n === seq) quote.value = data.data;
    } catch (e) {
        if (n === seq) error.value = errorMessage(e);
    }
}
watch([rice, items, oil, mine], () => {
    clearTimeout(timer);
    timer = setTimeout(refresh, 250);
}, { deep: true });

onMounted(async () => {
    try {
        catalog.value = (await api.get('/my/meal-calculator')).data.data;
        oil.value = catalog.value.oil_id;
        rice.value = riceSection.value?.groups[0]?.dishes[0]?.id ?? null;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
