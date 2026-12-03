<template>
    <section class="pt-2" aria-labelledby="today-title">
        <CookTabs />
        <h1 id="today-title" class="sr-only">আজকের কাজ</h1>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error && !day" class="error-text" role="alert">{{ error }}</p>

        <div v-else-if="kitchen && kitchen.status !== 'approved'" class="rounded-[var(--radius-plate)] bg-plate p-5">
            <p class="font-semibold">{{ kitchen.display_name }}</p>
            <p class="mt-2 text-muted">আপনার নিবন্ধন হয়েছে। দাওয়াত টিম শিগগির ফোন করে কথা বলে চালু করে দেবে।</p>
        </div>

        <template v-else-if="day">
            <p v-if="message" class="mb-4 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
            <p v-if="error" class="error-text mb-4" role="alert">{{ error }}</p>

            <!-- Tomorrow: yes / no, 3pm–midnight -->
            <section class="rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="tomorrow-title">
                <h2 id="tomorrow-title" class="font-semibold">{{ day.tomorrow.label }}: খাবার দেবেন?</h2>
                <div class="mt-3 grid grid-cols-2 gap-2" role="radiogroup" aria-labelledby="tomorrow-title">
                    <button
                        v-for="opt in [{ v: true, t: 'হ্যাঁ, দেব' }, { v: false, t: 'না, দেব না' }]"
                        :key="String(opt.v)"
                        type="button"
                        role="radio"
                        :aria-checked="day.tomorrow.serving === opt.v"
                        class="min-h-12 rounded-xl border-2 px-3 font-semibold"
                        :class="day.tomorrow.serving === opt.v ? (opt.v ? 'border-leaf bg-leaf text-white' : 'border-chili bg-chili text-white') : 'border-rule bg-steel text-ink'"
                        :disabled="!day.tomorrow.editable || busy === 'tomorrow'"
                        @click="setTomorrow(opt.v)"
                    >
                        {{ opt.t }}
                    </button>
                </div>
                <p class="mt-2 text-sm text-muted">
                    <template v-if="day.tomorrow.editable">রাত ১২টা পর্যন্ত বদলাতে পারবেন।</template>
                    <template v-else>কালকের কথা আজ {{ day.tomorrow.opens }} থেকে রাত ১২টা পর্যন্ত বদলানো যাবে।</template>
                </p>
                <ul v-if="day.tomorrow.serving && tomorrowSlots.length" class="mt-2 space-y-0.5 text-sm font-semibold">
                    <li v-for="t in tomorrowSlots" :key="t.label">কাল {{ t.label }}: {{ bn(t.people) }} জন গ্রাহক</li>
                </ul>
            </section>

            <!-- Today -->
            <section class="mt-6" aria-labelledby="today-h">
                <h2 id="today-h" class="sr-only">আজ</h2>

                <p v-if="!day.today.serving" class="mt-2 text-muted">আজ আপনি খাবার দিচ্ছেন না।</p>
                <p v-else-if="!day.has_customers" class="mt-2 rounded-[var(--radius-plate)] bg-plate p-4 text-muted">
                    আপনার জন্য এখনো গ্রাহক ঠিক হয়নি। ঠিক হলেই জানানো হবে।
                </p>
                <p v-else-if="!day.today.slots.length" class="mt-2 text-muted">আজ আপনার কোনো গ্রাহক খাবার নিচ্ছেন না।</p>

                <article v-for="s in day.today.slots" :key="s.meal_slot" class="mt-3 rounded-[var(--radius-plate)] bg-plate p-5" :aria-labelledby="`slot-${s.meal_slot}`">
                    <h3 :id="`slot-${s.meal_slot}`" class="font-semibold">{{ s.label }}</h3>
                    <p class="text-sm text-muted">{{ bn(s.people) }} জন গ্রাহক · {{ bn(s.plates) }} প্লেট</p>

                    <!-- What she is cooking, until 10am -->
                    <form class="mt-3" novalidate @submit.prevent="sendMenu(s)">
                        <label :for="`menu-${s.meal_slot}`" class="mb-1 block text-sm font-semibold">আজ {{ s.label }}ে কী রান্না করবেন?</label>
                        <!-- What her customers don't eat or like, before she decides -->
                        <template v-if="s.tastes?.length">
                            <button
                                type="button"
                                class="mb-2 text-sm font-semibold text-leaf-deep underline"
                                :aria-expanded="!!tastesOpen[s.meal_slot]"
                                @click="tastesOpen[s.meal_slot] = !tastesOpen[s.meal_slot]"
                            >
                                🥗 গ্রাহকের পছন্দ-অপছন্দ দেখুন ({{ bn(s.tastes.length) }} জন)
                            </button>
                            <ul v-if="tastesOpen[s.meal_slot]" class="mb-3 space-y-2 rounded-xl bg-turmeric-soft p-3 text-sm">
                                <li v-for="(t, i) in s.tastes" :key="i">
                                    <p class="font-semibold">গ্রাহক {{ bn(i + 1) }}</p>
                                    <p v-if="t.avoid">খান না: {{ t.avoid }}</p>
                                    <p v-if="t.prefs">পছন্দ: {{ t.prefs }}</p>
                                </li>
                            </ul>
                        </template>
                        <template v-if="s.can_send">
                            <p v-if="!s.menu" class="mb-2 rounded-xl border border-chili/40 bg-chili/10 p-2.5 text-sm font-semibold text-chili" role="note">
                                {{ day.menu_until }}-এর মধ্যে না পাঠালে “আজকের ঘরের খাবার” নামে আপনার আগের দামে চলে যাবে।
                            </p>
                            <textarea
                                :id="`menu-${s.meal_slot}`"
                                v-model="drafts[s.meal_slot].text"
                                rows="2"
                                maxlength="100"
                                class="field"
                                placeholder="যেমন: ভাত, মুরগির ঝোল, ডাল"
                            />

                            <!-- Her price per plate: required; what she gets shows as she types -->
                            <label :for="`price-${s.meal_slot}`" class="mt-3 mb-1 block text-sm font-semibold">এক প্লেটের দাম (টাকা)</label>
                            <div class="flex items-center gap-2">
                                <span class="text-lg font-semibold" aria-hidden="true">৳</span>
                                <input
                                    :id="`price-${s.meal_slot}`"
                                    v-model="drafts[s.meal_slot].price"
                                    type="number"
                                    inputmode="numeric"
                                    min="1"
                                    step="1"
                                    class="field max-w-40"
                                    placeholder="যেমন: ১২০"
                                />
                            </div>
                            <p v-if="share(s)" class="mt-1 rounded-xl bg-leaf-soft p-2.5 text-sm" aria-live="polite">
                                আপনি পাবেন <strong>৳{{ bn(share(s).cook) }}</strong>
                                <span class="text-muted"> (দাওয়াতের অংশ ৳{{ bn(share(s).fee) }})</span>
                            </p>

                            <!-- Photos: optional, up to 2 -->
                            <p class="mt-3 mb-1 text-sm font-semibold">খাবারের ছবি <span class="font-normal text-muted">(ইচ্ছা হলে, সর্বোচ্চ ২টা)</span></p>
                            <div class="flex flex-wrap gap-2">
                                <figure v-for="(ph, i) in shownPhotos(s)" :key="ph.url" class="relative size-24 overflow-hidden rounded-xl bg-leaf-soft">
                                    <img :src="ph.url" :alt="`খাবারের ছবি ${bn(i + 1)}`" class="size-full object-cover" />
                                    <button
                                        v-if="ph.file"
                                        type="button"
                                        class="absolute inset-x-0 bottom-0 bg-ink/70 py-1 text-xs text-white"
                                        :aria-label="`ছবি ${bn(i + 1)} বাদ দিন`"
                                        @click="removePhoto(s, i)"
                                    >
                                        বাদ দিন
                                    </button>
                                </figure>
                                <template v-if="drafts[s.meal_slot].photos.length < 2">
                                    <label class="flex size-24 cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-leaf/40 bg-steel text-center text-leaf">
                                        <span class="text-2xl leading-none" aria-hidden="true">📷</span>
                                        <span class="mt-1 px-1 text-xs font-semibold">{{ s.images.length && !drafts[s.meal_slot].photos.length ? 'নতুন ছবি তুলুন' : 'ছবি তুলুন' }}</span>
                                        <input type="file" accept="image/*" capture="environment" class="sr-only" @change="addPhotos(s, $event)" />
                                    </label>
                                    <label v-if="!shownPhotos(s).length" class="flex size-24 cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-rule bg-steel text-center text-muted">
                                        <span class="px-1 text-xs font-semibold">গ্যালারি থেকে</span>
                                        <input type="file" accept="image/*" multiple class="sr-only" @change="addPhotos(s, $event)" />
                                    </label>
                                </template>
                            </div>
                            <p v-if="preparing === s.meal_slot" class="mt-1 text-sm text-muted">ছবি ছোট করা হচ্ছে…</p>

                            <button type="submit" class="btn-primary mt-3" :disabled="busy === s.meal_slot || !canSend(s)">
                                {{ busy === s.meal_slot ? 'পাঠানো হচ্ছে…' : s.menu ? 'বদলে পাঠান' : 'পাঠান' }}
                            </button>
                            <p class="mt-1 text-sm text-muted">
                                <template v-if="s.menu">পাঠানো হয়েছে: “{{ s.menu }}”, ৳{{ bn(s.price_taka) }}। </template>{{ day.menu_until }} পর্যন্ত পাঠানো বা বদলানো যাবে।
                            </p>
                        </template>
                        <p v-else class="rounded-xl bg-steel p-3">
                            <template v-if="s.menu">“{{ s.menu }}” · ৳{{ bn(s.price_taka) }}</template>
                            <template v-else-if="s.auto_posted">রান্নার কথা আসেনি — গ্রাহককে “আজকের ঘরের খাবার” জানানো হয়েছে।</template>
                            <template v-else>সময় পেরিয়ে গেছে।</template>
                        </p>
                    </form>

                    <!-- Food ready -->
                    <div class="mt-4 border-t border-rule pt-4">
                        <p v-if="s.ready_at" class="font-semibold text-leaf-deep">✅ খাবার তৈরি জানানো হয়েছে ({{ clockText(s.ready_at) }})। এলাকা ম্যানেজার এসে নিয়ে যাবেন।</p>
                        <template v-else>
                            <button type="button" class="btn-primary" :disabled="!s.ready_open || !s.can_ready || busy === `ready-${s.meal_slot}`" @click="ready(s)">
                                ✅ খাবার তৈরি
                            </button>
                            <p class="mt-1 text-sm text-muted">
                                <template v-if="!s.ready_open">{{ s.ready_from }} থেকে {{ s.ready_to }}-এর মধ্যে চাপা যাবে।</template>
                                <template v-else-if="!s.can_ready">বক্স বুক হলে চাপা যাবে।</template>
                                <template v-else>রান্না শেষ হলে চাপুন — এলাকা ম্যানেজার জানবেন।</template>
                            </p>
                        </template>
                    </div>
                </article>

                <!-- A regular customer asked for extra meals -->
                <CookGuestRequests v-if="day.today.serving" class="mt-4" />
            </section>

            <PushToggle class="mt-6" off-title="সকালে মনে করিয়ে দেওয়া আর জরুরি খবর ফোনে পেতে চালু করুন" />
        </template>
    </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import CookGuestRequests from '@/components/CookGuestRequests.vue';
import CookTabs from '@/components/CookTabs.vue';
import PushToggle from '@/components/PushToggle.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { clockText } from '@/lib/format';
import { ask } from '@/lib/ask';
import { compressPhoto } from '@/lib/image';
import { useAuthStore } from '@/stores/auth';
import { useRouter } from 'vue-router';

const auth = useAuthStore();
const router = useRouter();
const loading = ref(true);
const day = ref(null);
const kitchen = ref(null);
const error = ref('');
const message = ref('');
const busy = ref('');
const drafts = reactive({}); // meal_slot => { text, price, photos: [{ file, url }] }
const preparing = ref('');
const tastesOpen = reactive({});

const tomorrowSlots = computed(() => Object.values(day.value?.tomorrow?.customers ?? {}).filter((x) => x.people));

function show(data) {
    day.value = data;
    for (const s of data.today.slots) {
        const d = drafts[s.meal_slot];
        if (d === undefined) drafts[s.meal_slot] = { text: s.menu ?? '', price: s.price_taka ?? '', photos: [] };
        else if (d.sent) {
            // just sent: the server's photos now show
            d.photos.forEach((p) => URL.revokeObjectURL(p.url));
            d.photos = [];
            d.sent = false;
        }
    }
}

/** Same rule as the server (CookFees): a fixed paisa amount per plate, or a percent in basis points. */
function cut(rule, food) {
    if (!rule) return 0;
    return rule.type === 'percent' ? Math.round((food * rule.value) / 10000) : rule.value;
}

function share(s) {
    const taka = Number(drafts[s.meal_slot]?.price);
    if (!Number.isInteger(taka) || taka < 1) return null;
    const food = taka * 100;
    const platform = Math.min(food, cut(day.value.fees?.platform, food));
    const delivery = Math.min(food - platform, cut(day.value.fees?.delivery, food));
    const taka2 = (p) => Math.round(p) / 100;
    return { cook: taka2(food - platform - delivery), fee: taka2(platform + delivery) };
}

const canSend = (s) => (drafts[s.meal_slot].text || '').trim().length >= 2 && !!share(s);

/** New photos picked replace what was sent; otherwise the sent ones show. */
function shownPhotos(s) {
    const d = drafts[s.meal_slot];
    return d.photos.length ? d.photos : s.images.map((url) => ({ url }));
}

async function addPhotos(s, event) {
    const d = drafts[s.meal_slot];
    const files = [...event.target.files].slice(0, 2 - d.photos.length);
    event.target.value = '';
    preparing.value = s.meal_slot;
    try {
        for (const file of files) {
            const small = await compressPhoto(file);
            d.photos.push({ file: small, url: URL.createObjectURL(small) });
        }
    } finally {
        preparing.value = '';
    }
}

function removePhoto(s, i) {
    const [p] = drafts[s.meal_slot].photos.splice(i, 1);
    URL.revokeObjectURL(p.url);
}

async function load() {
    const { data } = await api.get('/my/day');
    show(data.data);
}

async function run(key, fn) {
    error.value = '';
    message.value = '';
    busy.value = key;
    try {
        const { data } = await fn();
        show(data.data);
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = '';
    }
}

async function setTomorrow(serving) {
    if (day.value.tomorrow.serving === serving) return;
    // Owner, 3 Dec: both answers are confirmed, so a slip of the finger doesn't count.
    const ok = serving
        ? await ask(`${day.value.tomorrow.label} খাবার দেবেন?`, { yes: 'হ্যাঁ, দেব', no: 'ফিরে যাই' })
        : await ask(`${day.value.tomorrow.label} খাবার দেবেন না?`, { yes: 'না, দেব না', no: 'ফিরে যাই', danger: true });
    if (!ok) return;
    run('tomorrow', () => api.put('/my/day/tomorrow', { serving }));
}

function sendMenu(s) {
    const d = drafts[s.meal_slot];
    const body = new FormData();
    body.append('meal_slot', s.meal_slot);
    body.append('text', d.text);
    body.append('price_taka', String(Number(d.price)));
    d.photos.forEach((p) => body.append('images[]', p.file));
    return run(s.meal_slot, async () => {
        const r = await api.post('/my/day/menu', body, { timeout: 60000 });
        d.sent = true;
        return r;
    });
}
const ready = (s) => run(`ready-${s.meal_slot}`, () => api.post('/my/day/ready', { meal_slot: s.meal_slot }));

onBeforeUnmount(() => Object.values(drafts).forEach((d) => d.photos.forEach((p) => URL.revokeObjectURL(p.url))));

onMounted(async () => {
    // No kitchen yet: the sign-up page.
    if (auth.user && !auth.user.kitchen) {
        router.replace('/cook/join');
        return;
    }
    try {
        kitchen.value = (await api.get('/kitchen')).data.data;
        if (kitchen.value.status === 'approved') await load();
    } catch (e) {
        if (e.response?.status === 404) router.replace('/cook/join');
        else error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
