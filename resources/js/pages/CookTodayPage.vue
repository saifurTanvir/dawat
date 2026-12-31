<template>
    <section class="pt-2" aria-labelledby="today-title">
        <CookTabs />
        <h1 id="today-title" class="sr-only">আজ</h1>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error && !day" class="error-text" role="alert">{{ error }}</p>

        <div v-else-if="kitchen && kitchen.status !== 'approved'" class="rounded-[var(--radius-plate)] bg-plate p-5">
            <p class="font-semibold">{{ kitchen.display_name }}</p>
            <p class="mt-2 text-muted">আপনার নিবন্ধন হয়েছে। দাওয়াত টিম শিগগির ফোন করে কথা বলে চালু করে দেবে।</p>
        </div>

        <template v-else-if="day">
            <p v-for="t in day.offers || []" :key="t" class="mb-3 rounded-xl border-2 border-leaf bg-leaf-soft p-3 text-sm font-semibold text-leaf-deep">🎁 অফার · {{ t }}</p>
            <p v-if="message" class="mb-4 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
            <p v-if="error" class="error-text mb-4" role="alert">{{ error }}</p>

            <!-- F170 (owner, 8 Dec): three closable parts — today first and open, then tomorrow, then the post for people nearby -->
            <!-- F171 (owner, 8 Dec): the part at hand is open and on top; a meal whose boxes are all taken folds to one line. -->
            <div class="flex flex-col">
            <FoldCard title="🍳 আজকের রান্না ও খাবার তৈরি" :hint="todayHint" :open="!todayDone" :style="{ order: todayDone ? 2 : 1 }">
                <p v-if="!day.today.serving" class="mt-2 text-muted">আজ আপনি খাবার দিচ্ছেন না।</p>
                <p v-else-if="!day.has_customers" class="mt-2 text-muted">
                    আপনার জন্য এখনো নিয়মিত গ্রাহক ঠিক হয়নি। ঠিক হলেই জানানো হবে। তবে নিচে আশেপাশের সবার জন্য পোস্ট দিতে পারেন।
                </p>
                <p v-else-if="!day.today.slots.length" class="mt-2 text-muted">আজ আপনার কোনো গ্রাহক খাবার নিচ্ছেন না।</p>

                <article v-for="s in day.today.slots" :key="s.meal_slot" class="mt-3 overflow-hidden rounded-xl border" :class="mealTone(s.meal_slot).border" :aria-labelledby="`slot-${s.meal_slot}`">
                    <!-- F210 (owner, 18 Dec): each meal under its own coloured header, as in the customer's app -->
                    <details v-if="day.meals?.[s.meal_slot]?.done" class="group">
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-3 py-2.5" :class="mealTone(s.meal_slot).head">
                            <span class="font-semibold">{{ day.meals[s.meal_slot].summary }}</span>
                            <span class="shrink-0 text-sm" aria-hidden="true"><span class="group-open:hidden">খুলুন ▾</span><span class="hidden group-open:inline">বন্ধ ▴</span></span>
                        </summary>
                        <p class="px-3 py-2 text-sm text-muted">{{ bn(s.people) }} জন গ্রাহক · {{ bn(s.plates) }} প্লেট<template v-if="s.ready_at"> · খাবার তৈরি জানিয়েছেন {{ clockText(s.ready_at) }}</template></p>
                    </details>
                    <template v-else>
                    <div class="px-3 py-2.5" :class="mealTone(s.meal_slot).head">
                        <h3 :id="`slot-${s.meal_slot}`" class="font-bold">{{ s.label }}</h3>
                        <p v-if="s.cook_offer" class="text-sm font-semibold text-leaf-deep">🎁 অফার: {{ s.cook_offer }}<template v-if="s.cook_offer_paisa"> (+{{ taka(s.cook_offer_paisa) }})</template></p>
                        <p class="text-sm">{{ bn(s.people) }} জন গ্রাহক · {{ bn(s.plates) }} প্লেট</p>
                    </div>
                    <div class="px-3 pt-2 pb-3">

                    <!-- What she is cooking, until 10am -->
                    <MenuSlotForm
                        :slot="s"
                        :fees="day.fees"
                        :menu-until="day.menu_until"
                        endpoint="/my/day/menu"
                        :question="`আজ ${s.label}ে যা রাঁধছেন`"
                        :plates-field="null"
                        @sent="onSent"
                        @failed="(e) => (error = errorMessage(e))"
                    />

                    <!-- Food ready -->
                    <div class="mt-4 border-t border-rule pt-4">
                        <p v-if="s.ready_at" class="font-semibold text-leaf-deep">✅ খাবার তৈরি জানানো হয়েছে ({{ clockText(s.ready_at) }})। এলাকা ম্যানেজার এসে নিয়ে যাবেন।</p>
                        <template v-else>
                            <button type="button" class="btn-primary" :disabled="!s.ready_open || !s.can_ready || busy === `ready-${s.meal_slot}`" @click="ready(s)">
                                ✅ খাবার তৈরি
                            </button>
                            <p class="mt-1 text-sm" :class="!s.ready_open || !s.can_ready ? 'locked-note' : 'text-muted'">
                                <template v-if="!s.ready_open">{{ s.ready_from }} থেকে {{ s.ready_to }}-এর মধ্যে চাপা যাবে।</template>
                                <template v-else-if="!s.can_ready">বক্স বুক হলে চাপা যাবে।</template>
                                <template v-else>রান্না শেষ হলে চাপুন — এলাকা ম্যানেজার জানবেন।</template>
                            </p>
                        </template>
                    </div>
                    </div>
                    </template>
                </article>

                <!-- A regular customer asked for extra meals -->
                <CookGuestRequests v-if="day.today.serving" class="mt-4" />
            </FoldCard>

            <FoldCard :title="`📅 ${day.tomorrow.label}: খাবার দেবেন?`" :hint="tomorrowHint" :open="todayDone && day.tomorrow.editable" :style="{ order: todayDone ? 1 : 2 }">
                <p id="tomorrow-title" class="sr-only">{{ day.tomorrow.label }}: খাবার দেবেন?</p>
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
                <p class="mt-2 text-sm" :class="day.tomorrow.editable ? 'text-muted' : 'locked-note'">
                    <template v-if="day.tomorrow.editable">{{ day.tomorrow.closes || 'রাত ১২টা' }} পর্যন্ত বদলাতে পারবেন।</template>
                    <template v-else>কালকের কথা আজ {{ day.tomorrow.opens }} থেকে {{ day.tomorrow.closes || 'রাত ১২টা' }} পর্যন্ত বদলানো যাবে।</template>
                </p>
                <ul v-if="day.tomorrow.serving && tomorrowSlots.length" class="mt-2 space-y-0.5 text-sm font-semibold">
                    <li v-for="t in tomorrowSlots" :key="t.label">কাল {{ t.label }}: {{ bn(t.people) }} জন গ্রাহক</li>
                </ul>

                <!-- F162 (owner, 7 Dec): tomorrow's dish and price, the day before -->
                <article v-for="s in day.tomorrow.serving ? day.tomorrow.slots || [] : []" :key="`t-${s.meal_slot}`" class="mt-4 border-t border-rule pt-4">
                    <p v-if="s.cook_offer" class="mb-2 text-sm font-semibold text-leaf-deep">🎁 আগামীকাল {{ s.label }}: {{ s.cook_offer }}</p>
                    <MenuSlotForm
                        :slot="s"
                        :fees="day.fees"
                        :menu-until="day.menu_until"
                        endpoint="/my/day/menu"
                        :question="`কাল ${s.label}ে কী রান্না করবেন?`"
                        :plates-field="
                            s.free > 0
                                ? { name: 'extra_plates', label: 'আশেপাশের সবার জন্য বাড়তি প্লেট (ইচ্ছা হলে)', min: 0, max: s.free, value: s.extra, hint: `নিয়মিত গ্রাহকের পরে আপনি সর্বোচ্চ ${bn(s.free)}টা বাড়তি প্লেট দিতে পারেন — কাল “খাবার তৈরি” চাপলে আশেপাশের ক্রেতারা দেখবেন।` }
                                : null
                        "
                        @sent="onSent"
                        @failed="(e) => (error = errorMessage(e))"
                    />
                </article>
                <p v-if="day.tomorrow.serving && day.tomorrow.slots?.length" class="mt-3 text-sm text-muted">
                    আজ {{ day.menu_until }}-এর মধ্যে পাঠালে আপনার গ্রাহক রাতেই দেখবেন কাল কী খাবার{{ flat ? '' : ', কত দাম' }}। কাল {{ day.menu_publish }} পোস্ট হবে, আর আপনি “খাবার তৈরি” চাপলে আশেপাশের ক্রেতারা বাড়তি প্লেট দেখবেন।
                </p>

                <!-- F145: which meal might sell for how much -->
                <RouterLink v-if="!flat" :to="{ name: 'price-guide' }" class="btn-quiet mt-4 w-full border border-rule">💡 কোন খাবারের সম্ভাব্য দাম কত রাখবেন</RouterLink>
            </FoldCard>

            <FoldCard v-if="day.public?.length" title="🍽️ আশেপাশের সবার জন্য পোস্ট" :hint="publicHint" :style="{ order: 3 }">
                <p class="text-sm text-muted">“আজকের দাওয়াত”-এ আশেপাশের ক্রেতারা দেখেন। আপনার প্রতি বেলার সীমা থেকে নিয়মিত গ্রাহকের প্লেট বাদ দিয়ে যা থাকে, শুধু সেটুকুই দেওয়া যায়।</p>
                <div v-for="p in day.public" :key="p.meal_slot" class="mt-4 border-t border-rule pt-3">
                    <p class="font-semibold">{{ p.label }}</p>
                    <p v-if="p.why" class="mt-1 rounded-xl border border-chili/40 bg-chili/10 p-3 text-sm font-semibold text-chili" role="note">{{ p.why }}</p>
                    <p v-else-if="p.regular" class="mt-1 text-sm">বাড়তি প্লেট আগের দিন “কাল {{ p.label }}ে কী রান্না করবেন?” ফর্মে দিতে হয় (সর্বোচ্চ {{ bn(p.free) }}টা)। ওপরের “খাবার তৈরি” চাপলে সেগুলো আশেপাশের ক্রেতারা দেখবেন।</p>
                    <template v-else-if="p.post">
                        <p class="mt-1 rounded-xl bg-leaf-soft p-3 text-sm">
                            “{{ p.post.title }}” · ৳{{ bn(p.post.price_taka) }} ·
                            <template v-if="p.post.held">{{ bn(p.post.plates_total) }} প্লেট — খাবার তৈরি হলে নিচের বোতাম চাপুন, তখন আশেপাশের ক্রেতারা দেখবেন।</template>
                            <template v-else>{{ bn(p.post.plates_left) }}/{{ bn(p.post.plates_total) }} প্লেট বাকি — আশেপাশের ক্রেতারা দেখছেন।</template>
                        </p>
                        <!-- F162: the feed sees her food once it is ready -->
                        <template v-if="p.post.held">
                            <button type="button" class="btn-primary mt-2" :disabled="!p.ready_open || busy === `ready-${p.meal_slot}`" @click="ready(p)">✅ খাবার তৈরি</button>
                            <p v-if="!p.ready_open" class="locked-note mt-1 text-sm">{{ p.ready_from }} থেকে {{ p.ready_to }}-এর মধ্যে চাপা যাবে।</p>
                        </template>
                    </template>
                    <MenuSlotForm
                        v-else-if="p.can_post"
                        :slot="p"
                        :fees="day.fees"
                        :menu-until="p.until"
                        endpoint="/my/day/public"
                        :question="`আজ ${p.label}ে সবার জন্য কী রান্না করবেন?`"
                        :plates-field="{ name: 'plates', label: 'কত প্লেট', min: 1, max: p.free, value: p.free, hint: `আপনার সীমা ${bn(p.cap)} প্লেট।` }"
                        submit-label="সবার জন্য পোস্ট করুন"
                        @sent="onSent"
                        @failed="(e) => (error = errorMessage(e))"
                    />
                    <p v-else class="locked-note mt-1 text-sm">আজ {{ p.label }}ের পোস্টের সময় পেরিয়ে গেছে।</p>
                </div>
            </FoldCard>
            </div>

            <PushToggle class="mt-6" off-title="সকালে মনে করিয়ে দেওয়া আর জরুরি খবর ফোনে পেতে চালু করুন" />
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import CookGuestRequests from '@/components/CookGuestRequests.vue';
import CookTabs from '@/components/CookTabs.vue';
import FoldCard from '@/components/FoldCard.vue';
import MenuSlotForm from '@/components/MenuSlotForm.vue';
import PushToggle from '@/components/PushToggle.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { clockText } from '@/lib/format';
import { mealTone } from '@/lib/mealTone';
import { taka } from '@/lib/format';
import { ask } from '@/lib/ask';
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
// F262: on flat pay she never talks price
const flat = computed(() => day.value?.fees?.flat != null);
const tomorrowSlots = computed(() => Object.values(day.value?.tomorrow?.customers ?? {}).filter((x) => x.people));

// F171: today is finished when every meal's boxes have been taken (or there is nothing today).
const todayDone = computed(() => {
    const t = day.value?.today;
    if (!t?.serving || !t.slots?.length) return true;
    return t.slots.every((s) => day.value?.meals?.[s.meal_slot]?.done);
});

// F170: one line under each closed part, so she knows what's inside without opening it.
const todayHint = computed(() => {
    const t = day.value?.today;
    if (!t?.serving) return 'আজ খাবার দিচ্ছেন না';
    if (!t.slots?.length) return 'আজ কোনো নিয়মিত গ্রাহক নেই';
    return t.slots.map((s) => `${s.label}: ${bn(s.plates)} প্লেট${s.ready_at ? ' ✅' : ''}`).join(' · ');
});
const tomorrowHint = computed(() => {
    const t = day.value?.tomorrow;
    if (!t) return '';
    if (t.serving === true) return tomorrowSlots.value.length ? 'হ্যাঁ · ' + tomorrowSlots.value.map((x) => `${x.label}: ${bn(x.people)} জন`).join(' · ') : 'হ্যাঁ, দেবেন';
    if (t.serving === false) return 'না, দেবেন না';
    return 'এখনো জানাননি';
});
const publicHint = computed(() =>
    (day.value?.public ?? [])
        .map((p) =>
            p.post ? `${p.label}: পোস্ট দেওয়া হয়েছে` : p.regular ? `${p.label}: কালকের ফর্মে বাড়তি প্লেট` : p.why ? `${p.label}: দেওয়া যাবে না` : p.can_post ? `${p.label}: দিতে পারেন` : `${p.label}: সময় শেষ`,
        )
        .join(' · '),
);

function show(data) {
    day.value = data;
}

function onSent(data) {
    error.value = '';
    show(data.data);
    message.value = data.message;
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

const ready = (s) => run(`ready-${s.meal_slot}`, () => api.post('/my/day/ready', { meal_slot: s.meal_slot }));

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
