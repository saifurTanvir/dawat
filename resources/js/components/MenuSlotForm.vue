<template>
    <!-- One meal's "what are you cooking": dish, price per plate (what she gets), 0–2 photos.
         The cook's own page and the area manager sending for her both use it. -->
    <form class="mt-3" novalidate @submit.prevent="send">
        <label :for="`menu-${uid}`" class="mb-1 block text-sm font-semibold">{{ question }}</label>
        <!-- What her customers don't eat or like, before she decides -->
        <template v-if="slot.tastes?.length">
            <button type="button" class="mb-2 text-sm font-semibold text-leaf-deep underline" :aria-expanded="tastesOpen" @click="tastesOpen = !tastesOpen">
                🥗 গ্রাহকের পছন্দ-অপছন্দ দেখুন ({{ bn(slot.tastes.length) }} জন)
            </button>
            <ul v-if="tastesOpen" class="mb-3 space-y-2 rounded-xl bg-turmeric-soft p-3 text-sm">
                <li v-for="(t, i) in slot.tastes" :key="i">
                    <p class="font-semibold">গ্রাহক {{ bn(i + 1) }}</p>
                    <p v-if="t.avoid">খান না: {{ t.avoid }}</p>
                    <p v-if="t.prefs">পছন্দ: {{ t.prefs }}</p>
                </li>
            </ul>
        </template>
        <template v-if="slot.can_send">
            <p v-if="!slot.menu" class="mb-2 rounded-xl border border-chili/40 bg-chili/10 p-2.5 text-sm font-semibold text-chili" role="note">
                {{ menuUntil }}-এর মধ্যে না পাঠালে “আজকের ঘরের খাবার” নামে {{ slot.fixed_price ? (cookFlat ? '' : `৳${bn(slot.price_taka)} দামে `) : (forCook ? 'আপনার আগের দামে ' : 'ওনার আগের দামে ') }}চলে যাবে।
            </p>
            <textarea :id="`menu-${uid}`" v-model="text" rows="2" maxlength="100" class="field" placeholder="যেমন: ভাত, মুরগির ঝোল, ডাল" />

            <!-- Owner (30 Dec): most cooks send only the dish; the plate price is Dawat's. -->
            <!-- F262 (owner, 31 Dec): a cook on flat pay sees only what she gets, never the plate price -->
            <template v-if="slot.fixed_price && cookFlat" />
            <p v-else-if="slot.fixed_price" class="mt-3 text-sm">এক প্লেটের দাম: <strong>৳{{ bn(slot.price_taka) }}</strong> <span class="text-muted">(দাওয়াত ঠিক করে দেয়)</span></p>
            <template v-else>
                <div class="mt-3 mb-1 flex items-baseline justify-between gap-2">
                    <label :for="`price-${uid}`" class="block text-sm font-semibold">এক প্লেটের দাম (টাকা)</label>
                    <!-- F145 -->
                    <button type="button" class="text-sm text-leaf" :aria-expanded="showGuide" @click="showGuide = !showGuide">💡 {{ showGuide ? 'তালিকা বন্ধ' : 'সম্ভাব্য দাম দেখুন' }}</button>
                </div>
                <PriceGuideList v-if="showGuide" class="mb-3" />
                <div class="flex items-center gap-2">
                    <span class="text-lg font-semibold" aria-hidden="true">৳</span>
                    <input :id="`price-${uid}`" v-model="price" type="number" inputmode="numeric" min="1" step="1" class="field max-w-40" placeholder="যেমন: ১২০" />
                </div>
            </template>
            <p v-if="share" class="mt-1 rounded-xl bg-leaf-soft p-2.5 text-sm" aria-live="polite">
                {{ forCook ? 'আপনি পাবেন' : 'গৃহিণী পাবেন' }} <strong>৳{{ bn(share.cook) }}</strong>
                <span v-if="share.flat" class="text-muted"> প্রতি প্লেট (ঠিক করা টাকা, কিছু কাটা হয় না)</span>
                <span v-else class="text-muted"> (দাওয়াতের অংশ ৳{{ bn(share.fee) }}<template v-if="share.box">, খাবারের বক্স −৳{{ bn(share.box) }}</template>)</span>
            </p>

            <!-- Plates: how many for the feed (a public post), or extra on top of her regulars -->
            <template v-if="platesField">
                <label :for="`plates-${uid}`" class="mt-3 mb-1 block text-sm font-semibold">{{ platesField.label }}</label>
                <input :id="`plates-${uid}`" v-model.number="plates" type="number" inputmode="numeric" :min="platesField.min" :max="platesField.max" class="field max-w-28" />
                <p class="mt-1 text-xs text-muted">{{ platesField.hint }}</p>
            </template>

            <p class="mt-3 mb-1 text-sm font-semibold">খাবারের ছবি <span class="font-normal text-muted">(ইচ্ছা হলে, সর্বোচ্চ ২টা)</span></p>
            <div class="flex flex-wrap gap-2">
                <figure v-for="(ph, i) in shown" :key="ph.url" class="relative size-24 overflow-hidden rounded-xl bg-leaf-soft">
                    <img :src="ph.url" :alt="`খাবারের ছবি ${bn(i + 1)}`" class="size-full object-cover" />
                    <button v-if="ph.file" type="button" class="absolute inset-x-0 bottom-0 bg-ink/70 py-1 text-xs text-white" :aria-label="`ছবি ${bn(i + 1)} বাদ দিন`" @click="removePhoto(i)">
                        বাদ দিন
                    </button>
                </figure>
                <template v-if="photos.length < 2">
                    <label class="flex size-24 cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-leaf/40 bg-steel text-center text-leaf">
                        <span class="text-2xl leading-none" aria-hidden="true">📷</span>
                        <span class="mt-1 px-1 text-xs font-semibold">{{ slot.images?.length && !photos.length ? 'নতুন ছবি তুলুন' : 'ছবি তুলুন' }}</span>
                        <input type="file" accept="image/*" capture="environment" class="sr-only" @change="addPhotos" />
                    </label>
                    <label v-if="!shown.length" class="flex size-24 cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-rule bg-steel text-center text-muted">
                        <span class="px-1 text-xs font-semibold">গ্যালারি থেকে</span>
                        <input type="file" accept="image/*" multiple class="sr-only" @change="addPhotos" />
                    </label>
                </template>
            </div>
            <p v-if="preparing" class="mt-1 text-sm text-muted">ছবি ছোট করা হচ্ছে…</p>

            <button type="submit" class="btn-primary mt-3" :disabled="busy || !canSend">
                {{ busy ? 'পাঠানো হচ্ছে…' : submitLabel || (slot.menu ? 'বদলে পাঠান' : 'পাঠান') }}
            </button>
            <p v-if="!submitLabel" class="mt-1 text-sm text-muted">
                <template v-if="slot.menu">পাঠানো হয়েছে: “{{ slot.menu }}”, ৳{{ bn(slot.price_taka) }}। </template>{{ menuUntil }} পর্যন্ত পাঠানো বা বদলানো যাবে।
            </p>
        </template>
        <p v-else class="rounded-xl bg-steel p-3">
            <template v-if="slot.menu">“{{ slot.menu }}” · ৳{{ bn(slot.price_taka) }}</template>
            <template v-else-if="slot.auto_posted">রান্নার কথা আসেনি — গ্রাহককে “আজকের ঘরের খাবার” জানানো হয়েছে।</template>
            <span v-else class="locked-note">{{ slot.closed_note || 'সময় পেরিয়ে গেছে।' }}</span>
        </p>
    </form>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import PriceGuideList from '@/components/PriceGuideList.vue';
import { api } from '@/lib/api';
import { bn } from '@/lib/bn';
import { compressPhoto } from '@/lib/image';

const props = defineProps({
    slot: { type: Object, required: true },
    fees: { type: Object, default: () => ({}) },
    menuUntil: { type: String, default: 'সকাল ১০টা' },
    /** POST endpoint taking meal_slot, text, price_taka, images[] and answering the day page */
    endpoint: { type: String, required: true },
    forCook: { type: Boolean, default: true },
    question: { type: String, required: true },
    /** { name, label, min, max, value, hint } — a plates box (public post, or extra plates) */
    platesField: { type: Object, default: null },
    submitLabel: { type: String, default: '' },
});
const emit = defineEmits(['sent', 'failed', 'busy']);

const uid = `${props.slot.meal_slot}-${Math.random().toString(36).slice(2, 7)}`;
const text = ref(props.slot.menu ?? '');
const price = ref(props.slot.price_taka ?? '');
const showGuide = ref(false); // F145
const photos = ref([]); // [{ file, url }]
const plates = ref(props.platesField?.value ?? 0);
const preparing = ref(false);
const busy = ref(false);
const tastesOpen = ref(false);

// A fresh answer from the server: what was sent now shows.
watch(
    () => props.slot,
    (s, old) => {
        if (s.menu !== old?.menu) text.value = s.menu ?? text.value;
    },
);

/** Same rule as the server (CookFees): a fixed paisa amount per plate, or a percent in basis points. */
function cut(rule, food) {
    if (!rule) return 0;
    return rule.type === 'percent' ? Math.round((food * rule.value) / 10000) : rule.value;
}

// F262: she is on flat pay — the plate price isn't hers to see
const cookFlat = computed(() => props.forCook && props.fees?.flat != null);
const share = computed(() => {
    const taka = Number(price.value);
    if (!Number.isInteger(taka) || taka < 1) return null;
    const food = taka * 100;
    // F262: a cook on flat pay gets exactly her amount per plate
    if (props.fees?.flat != null) return { cook: Math.min(food, props.fees.flat) / 100, fee: 0, box: 0, flat: true };
    const platform = Math.min(food, cut(props.fees?.platform, food));
    const delivery = Math.min(food - platform, cut(props.fees?.delivery, food));
    const box = Math.min(food - platform - delivery, cut(props.fees?.box, food)); // F215
    return { cook: Math.round(food - platform - delivery - box) / 100, fee: Math.round(platform + delivery) / 100, box: Math.round(box) / 100 };
});

const platesOk = computed(() => !props.platesField || (Number.isInteger(plates.value) && plates.value >= props.platesField.min && plates.value <= props.platesField.max));
const canSend = computed(() => (text.value || '').trim().length >= 2 && !!share.value && platesOk.value);
/** New photos picked replace what was sent; otherwise the sent ones show. */
const shown = computed(() => (photos.value.length ? photos.value : (props.slot.images ?? []).map((url) => ({ url }))));

async function addPhotos(event) {
    const files = [...event.target.files].slice(0, 2 - photos.value.length);
    event.target.value = '';
    preparing.value = true;
    try {
        for (const file of files) {
            const small = await compressPhoto(file);
            photos.value.push({ file: small, url: URL.createObjectURL(small) });
        }
    } finally {
        preparing.value = false;
    }
}

function removePhoto(i) {
    const [p] = photos.value.splice(i, 1);
    URL.revokeObjectURL(p.url);
}

function clearPhotos() {
    photos.value.forEach((p) => URL.revokeObjectURL(p.url));
    photos.value = [];
}

async function send() {
    const body = new FormData();
    body.append('meal_slot', props.slot.meal_slot);
    body.append('text', text.value);
    if (!props.slot.fixed_price) body.append('price_taka', String(Number(price.value)));
    photos.value.forEach((p) => body.append('images[]', p.file));
    if (props.platesField) body.append(props.platesField.name, String(plates.value || 0));
    busy.value = true;
    emit('busy', true);
    try {
        const { data } = await api.post(props.endpoint, body, { timeout: 60000 });
        clearPhotos();
        emit('sent', data);
    } catch (e) {
        emit('failed', e);
    } finally {
        busy.value = false;
        emit('busy', false);
    }
}

onBeforeUnmount(clearPhotos);
</script>
