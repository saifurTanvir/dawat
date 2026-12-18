<template>
    <section class="pt-2" aria-labelledby="ampeople-title">
        <AmTabs />
        <h1 id="ampeople-title" class="font-serif text-xl font-bold">আমার মানুষ</h1>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="p">
            <!-- Tomorrow at a glance -->
            <div class="mt-3 rounded-[var(--radius-plate)] bg-plate p-4">
                <p class="font-semibold">{{ p.tomorrow_label }}</p>
                <ul class="mt-1 text-sm">
                    <li v-for="t in p.tomorrow" :key="t.label">
                        {{ t.label }}: <strong>{{ bn(t.boxes) }}টা বক্স</strong><span v-if="t.off" class="text-chili"> · {{ bn(t.off) }} জন খাবেন না</span>
                    </li>
                </ul>
            </div>

            <!-- Who -->
            <div class="mt-4 grid grid-cols-2 gap-2" role="radiogroup" aria-label="তালিকা">
                <button
                    v-for="t in [{ v: 'cooks', l: `গৃহিণী (${bn(p.cooks.length)})` }, { v: 'customers', l: `গ্রাহক (${bn(p.customers.length)})` }]"
                    :key="t.v"
                    type="button"
                    role="radio"
                    :aria-checked="tab === t.v"
                    class="min-h-11 rounded-xl border-2 font-semibold"
                    :class="tab === t.v ? 'border-leaf bg-leaf text-white' : 'border-rule bg-plate text-ink'"
                    @click="tab = t.v"
                >
                    {{ t.l }}
                </button>
            </div>

            <!-- Cooks -->
            <ul v-if="tab === 'cooks'" class="mt-3 space-y-3">
                <li v-for="k in p.cooks" :id="`cook-${k.id}`" :key="k.id" class="rounded-[var(--radius-plate)] bg-plate p-4" :class="openCook === k.id ? 'ring-2 ring-leaf' : ''">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold">{{ k.name }}</p>
                            <p class="text-xs text-muted">{{ k.owner }} · {{ bn(k.customers) }} জন গ্রাহক</p>
                        </div>
                        <a :href="`tel:${k.phone}`" class="shrink-0 rounded-lg border-2 border-leaf px-3 py-1 text-sm font-semibold text-leaf">কল</a>
                    </div>
                    <p class="mt-2 flex flex-wrap gap-1 text-xs">
                        <span v-for="s in k.today" :key="s.meal_slot" class="rounded-full px-2 py-0.5" :class="s.sent ? 'bg-leaf-soft text-leaf-deep' : 'bg-chili/10 text-chili'">
                            আগামীকাল {{ s.label }}: {{ s.sent ? 'খাবার-দাম পাঠিয়েছেন' : 'খাবার-দাম পাঠাননি' }}
                        </span>
                        <span class="rounded-full px-2 py-0.5" :class="k.serving_tomorrow ? 'bg-steel' : 'bg-chili/10 text-chili'">আগামীকাল: {{ k.serving_tomorrow ? 'খাবার দেবেন' : 'খাবার দেবেন না' }}</span>
                    </p>
                    <button type="button" class="mt-3 text-sm font-semibold text-leaf-deep underline" :aria-expanded="openCook === k.id" @click="toggleCook(k)">
                        {{ openCook === k.id ? 'বন্ধ করুন' : 'এঁর হয়ে আগামীকালের খাবার পাঠান' }}
                    </button>
                    <button type="button" class="ml-4 mt-3 text-sm font-semibold text-chili underline" :aria-expanded="override === `k${k.id}`" @click="toggleOverride(`k${k.id}`)">
                        {{ override === `k${k.id}` ? 'বন্ধ করুন' : 'আজ/আগামীকাল বদলান' }}
                    </button>
                    <DayOverrideForm v-if="override === `k${k.id}`" :endpoint="`/shahidar/kitchens/${k.id}/override`" cook @done="onOverride" />
                    <div v-if="openCook === k.id" class="mt-2 border-t border-rule pt-2">
                        <p v-if="!cookDay" class="text-sm text-muted">লোড হচ্ছে…</p>
                        <template v-else>
                            <p v-if="!cookDay.tomorrow.serving" class="text-sm text-muted">আগামীকাল উনি খাবার দিচ্ছেন না।</p>
                            <p v-else-if="!cookDay.tomorrow.slots?.length" class="text-sm text-muted">আগামীকাল ওনার কোনো গ্রাহক নেই।</p>
                            <MenuSlotForm
                                v-for="s in cookDay.tomorrow.slots || []"
                                :key="`${k.id}-${s.meal_slot}`"
                                :slot="s"
                                :fees="cookDay.fees"
                                :menu-until="cookDay.menu_until"
                                :endpoint="`/shahidar/kitchens/${k.id}/menu`"
                                :for-cook="false"
                                :question="`আগামীকাল ${s.label}ে উনি কী রান্না করবেন?`"
                                :plates-field="s.free > 0 ? { name: 'extra_plates', label: 'আশেপাশের সবার জন্য বাড়তি প্লেট (ইচ্ছা হলে)', min: 0, max: s.free, value: s.extra, hint: `সর্বোচ্চ ${bn(s.free)}টা।` } : null"
                                @sent="onSent"
                                @failed="(e) => (error = errorMessage(e))"
                            />
                        </template>
                    </div>
                </li>
            </ul>

            <!-- Customers -->
            <ul v-else class="mt-3 space-y-3">
                <li v-for="c in p.customers" :key="c.id" class="rounded-[var(--radius-plate)] bg-plate p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold">{{ c.name }}</p>
                            <p class="text-xs text-muted">{{ c.office ? `🏢 ${c.office}` : `🏠 ${c.address}` }} · গৃহিণী: {{ c.cook }}</p>
                        </div>
                        <a :href="`tel:${c.phone}`" class="shrink-0 rounded-lg border-2 border-leaf px-3 py-1 text-sm font-semibold text-leaf">কল</a>
                    </div>
                    <p class="mt-2 flex flex-wrap gap-1 text-xs">
                        <span v-for="m in c.meals" :key="m.meal_slot" class="rounded-full px-2 py-0.5" :class="m.coming ? 'bg-leaf-soft text-leaf-deep' : 'bg-chili/10 text-chili'">
                            আগামীকাল {{ m.label }}: {{ m.coming ? 'নেবেন' : 'নেবেন না' }}
                        </span>
                    </p>
                    <p v-if="c.tomorrow_note" class="mt-1 text-xs text-chili">{{ c.tomorrow_note }}</p>
                    <p v-if="c.avoid || c.prefs" class="mt-2 rounded-lg bg-turmeric-soft px-3 py-2 text-xs">
                        <template v-if="c.avoid">খান না: {{ c.avoid }}</template><template v-if="c.avoid && c.prefs"> · </template><template v-if="c.prefs">পছন্দ: {{ c.prefs }}</template>
                    </p>
                    <button type="button" class="mt-3 text-sm font-semibold text-chili underline" :aria-expanded="override === `c${c.id}`" @click="toggleOverride(`c${c.id}`)">
                        {{ override === `c${c.id}` ? 'বন্ধ করুন' : 'আজ/আগামীকাল বদলান' }}
                    </button>
                    <DayOverrideForm v-if="override === `c${c.id}`" :endpoint="`/shahidar/customers/${c.id}/override`" @done="onOverride" />
                </li>
            </ul>
        </template>
    </section>
</template>

<script setup>
import { nextTick, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import AmTabs from '@/components/AmTabs.vue';
import DayOverrideForm from '@/components/DayOverrideForm.vue';
import MenuSlotForm from '@/components/MenuSlotForm.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';

const route = useRoute();
const loading = ref(true);
const p = ref(null);
const error = ref('');
const message = ref('');
const tab = ref('cooks');
const openCook = ref(null);
const cookDay = ref(null);
const override = ref(null);

function toggleOverride(key) {
    override.value = override.value === key ? null : key;
}

// F176: changed outside the usual times.
function onOverride(data) {
    error.value = '';
    message.value = data.message;
    p.value = data.data;
    override.value = null;
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

async function toggleCook(k) {
    if (openCook.value === k.id) {
        openCook.value = null;
        return;
    }
    openCook.value = k.id;
    cookDay.value = null;
    try {
        cookDay.value = (await api.get(`/shahidar/kitchens/${k.id}/day`)).data.data;
    } catch (e) {
        error.value = errorMessage(e);
    }
}

async function onSent(data) {
    error.value = '';
    message.value = data.message;
    cookDay.value = data.data;
    p.value = (await api.get('/shahidar/people')).data.data;
}

onMounted(async () => {
    try {
        p.value = (await api.get('/shahidar/people')).data.data;
        // From "আজকের কাজ": "এঁর হয়ে পাঠান" opens that cook.
        const id = Number(route.query.cook);
        const k = id && p.value.cooks.find((x) => x.id === id);
        if (k) {
            await toggleCook(k);
            await nextTick();
            document.getElementById(`cook-${id}`)?.scrollIntoView({ block: 'start' });
        }
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
