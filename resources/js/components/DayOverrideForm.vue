<template>
    <form class="mt-2 space-y-3 border-t border-rule pt-3" @submit.prevent="send">
        <p class="text-xs text-muted">{{ cook ? 'সময় পেরিয়ে গেলেও বদলানো যায়। উনি, আর দরকার হলে গ্রাহক, ফোনে জানবেন।' : 'সময় পেরিয়ে গেলেও, ওনার দিন না হলেও। গৃহিণীর প্লেট ভরা থাকলে বাড়িয়ে বক্স বুক হবে।' }}</p>

        <fieldset>
            <legend class="text-sm font-semibold">কবে</legend>
            <div class="mt-1 grid grid-cols-2 gap-2">
                <ChoiceChip v-for="d in days" :key="d.v" v-model="form.day" :value="d.v" :name="`${uid}-day`">{{ d.l }}</ChoiceChip>
            </div>
        </fieldset>
        <fieldset v-if="!(cook && form.day === 'tomorrow' && !form.yes)">
            <legend class="text-sm font-semibold">কোন বেলা</legend>
            <div class="mt-1 grid grid-cols-2 gap-2">
                <ChoiceChip v-for="s in slots" :key="s.v" v-model="form.meal_slot" :value="s.v" :name="`${uid}-slot`">{{ s.l }}</ChoiceChip>
            </div>
        </fieldset>
        <fieldset>
            <legend class="text-sm font-semibold">{{ cook ? 'খাবার দেবেন?' : 'খাবেন?' }}</legend>
            <div class="mt-1 grid grid-cols-2 gap-2">
                <ChoiceChip v-model="form.yes" :value="true" :name="`${uid}-yes`">হ্যাঁ</ChoiceChip>
                <ChoiceChip v-model="form.yes" :value="false" :name="`${uid}-yes`">না</ChoiceChip>
            </div>
            <p class="mt-1 text-xs text-muted">{{ hint }}</p>
        </fieldset>
        <template v-if="cook && form.yes">
            <label class="block text-sm font-semibold">
                কী রান্না
                <input v-model="form.title" type="text" maxlength="100" class="field mt-1" placeholder="যেমন: খিচুড়ি, ডিম ভুনা" />
            </label>
            <label class="block text-sm font-semibold">
                প্লেটের দাম (৳)
                <input v-model.number="form.price_taka" type="number" inputmode="numeric" min="1" max="2000" class="field mt-1" />
            </label>
        </template>
        <label class="block text-sm font-semibold">
            কারণ
            <input v-model="form.reason" type="text" maxlength="200" required class="field mt-1" placeholder="যেমন: গৃহিণী ফোনে বললেন" />
        </label>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <button type="submit" class="btn-primary w-full" :disabled="busy">{{ busy ? 'পাঠানো হচ্ছে…' : 'বদলান' }}</button>
    </form>
</template>

<script setup>
import { computed, reactive, ref } from 'vue';
import ChoiceChip from '@/components/ChoiceChip.vue';
import { api, errorMessage } from '@/lib/api';

// F176: the area manager changes a cook's or a customer's today/tomorrow outside the usual times.
const props = defineProps({
    endpoint: { type: String, required: true },
    cook: { type: Boolean, default: false },
});
const emit = defineEmits(['done']);

const days = [
    { v: 'today', l: 'আজ' },
    { v: 'tomorrow', l: 'আগামীকাল' },
];
const slots = [
    { v: 'lunch', l: 'দুপুর' },
    { v: 'dinner', l: 'রাত' },
];
const form = reactive({ day: 'today', meal_slot: 'lunch', yes: true, title: '', price_taka: null, reason: '' });
const busy = ref(false);
const uid = `ovr-${Math.random().toString(36).slice(2, 8)}`;
const error = ref('');

const hint = computed(() => {
    if (!props.cook) {
        return form.yes ? 'বক্স বুক হবে, গৃহিণী জানবেন।' : 'বক্স থাকলে বাতিল হবে।';
    }
    if (form.day === 'today') {
        return form.yes ? 'পোস্ট থাকলে খাবার/দাম বদলাবে; না থাকলে এখনই পোস্ট হয়ে গ্রাহকের বক্স বুক হবে।' : 'এই বেলার বুক হওয়া বক্স বাতিল হবে, গ্রাহক জানবেন।';
    }
    return form.yes ? 'আগামীকালের খাবার/দাম। গ্রাহককে জানানো হয়ে থাকলে নতুনটা আবার জানবেন।' : 'আগামীকাল সারাদিন খাবার দেবেন না।';
});

async function send() {
    error.value = '';
    busy.value = true;
    try {
        const body = { day: form.day, meal_slot: form.meal_slot, reason: form.reason };
        if (props.cook) {
            Object.assign(body, { serve: form.yes, title: form.yes ? form.title : null, price_taka: form.yes ? form.price_taka : null });
        } else {
            body.taking = form.yes;
        }
        emit('done', (await api.post(props.endpoint, body)).data);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
</script>
