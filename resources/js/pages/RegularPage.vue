<template>
    <section class="pt-4" aria-labelledby="regular-title">
        <h1 id="regular-title" class="font-serif text-2xl font-bold">{{ booking ? 'নিয়মিত ঘরোয়া খাবার' : 'নিয়মিত ঘরোয়া খাবার বুক করুন' }}</h1>
        <template v-if="auth.isSignedIn">
            <PushToggle off-title="বক্স বুক হলে বা দাম জিজ্ঞেস করলে ফোনে জানুন" />
            <ContactHours />
        </template>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <!-- F168: applied without an SMS code -->
        <div v-else-if="applied" class="mt-4 rounded-[var(--radius-plate)] border-2 border-leaf bg-plate p-5" role="status">
            <p class="text-lg font-semibold text-leaf-deep">✅ {{ applied }}</p>
            <p class="mt-2 text-sm text-muted">পরে অ্যাপে আপনার খাবার দেখতে ওপরের "লগইন করুন" চেপে এই নম্বর দিয়ে লগইন করবেন — তখন একবার SMS-এ কোড আসবে।</p>
            <RouterLink to="/" class="btn-quiet -ml-4 mt-2">হোমে ফিরুন</RouterLink>
        </div>

        <!-- Booked already: who feeds and delivers -->
        <div v-else-if="booking && !editing" class="mt-4 space-y-4">
            <div class="rounded-[var(--radius-plate)] border-2 bg-plate p-5" :class="booking.status === 'active' ? 'border-leaf' : booking.status === 'waiting' ? 'border-turmeric' : 'border-rule'">
                <p class="text-lg font-semibold" :class="booking.status === 'active' ? 'text-leaf' : 'text-ink'">{{ booking.status_label }}</p>
                <p class="mt-1 text-muted">{{ statusMessage }}</p>
                <dl class="mt-4 space-y-2">
                    <div>
                        <dt class="text-sm text-muted">বুকিং</dt>
                        <dd>{{ booking.booking_summary }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted">ঠিকানা</dt>
                        <dd>{{ booking.address }}, {{ booking.area.name }}</dd>
                    </div>
                    <div v-if="booking.kitchen">
                        <dt class="text-sm text-muted">রান্না করবেন</dt>
                        <dd class="font-semibold">{{ booking.kitchen.name }}</dd>
                    </div>
                </dl>
            </div>

            <RouterLink :to="{ name: 'history' }" class="flex items-center justify-between rounded-[var(--radius-plate)] bg-plate p-4">
                <span><span class="block font-semibold">যা পেয়েছি</span><span class="text-sm text-muted">আগের সব বক্স, টাকা, রিভিউ দিন</span></span>
                <span aria-hidden="true" class="text-leaf">›</span>
            </RouterLink>

            <!-- F61: today's dish, and the customer's answer -->
            <TodayMenuCard v-if="booking.today_menu?.length" :meals="booking.today_menu" @updated="onChoice" />

            <!-- F64: extra plates for guests -->
            <GuestMealCard v-if="booking.kitchen && booking.status === 'active'" :rows="booking.guest_meals || []" :slots="booking.meal_slots || ['lunch']" @updated="onGuest" />

            <!-- F45: meals of the booking with no box yet today, and why -->
            <div v-if="booking.today_missing?.length" class="rounded-[var(--radius-plate)] bg-plate p-5">
                <h2 class="font-semibold">আজ যে বেলায় বক্স নেই</h2>
                <p v-for="m in booking.today_missing" :key="m.label" class="mt-2 text-sm"><span class="font-semibold">{{ m.label }}:</span> {{ m.line }}</p>
            </div>

            <!-- F26: today's boxes -->
            <div v-if="booking.today?.length" class="rounded-[var(--radius-plate)] bg-plate p-5">
                <h2 class="font-semibold">আজকের খাবার</h2>
                <div v-for="o in booking.today" :key="o.id" class="mt-3 border-t border-rule pt-3 first:border-0 first:pt-0">
                    <p class="font-semibold">{{ o.meal_slot_label }}<template v-if="o.title"> · {{ o.title }}</template></p>
                    <p class="text-sm text-muted">বক্স {{ o.code }} · {{ bn(o.plates) }} প্লেট · <PriceTag :total="o.total_paisa" :full="o.full_paisa" :off="o.offer_paisa" inline /> · {{ o.status_label }}</p>
                    <!-- F79: where the box sits at the office -->
                    <p v-if="o.spot" class="mt-1 inline-block rounded-lg border-2 border-leaf px-3 py-1 font-semibold text-leaf">অফিসে আপনার বক্স: {{ o.spot }}</p>
                    <BoxSteps :order="o" />
                    <div v-if="o.can_accept" class="mt-2 rounded-lg bg-turmeric-soft p-3 text-sm">
                        <p>আজকের দাম আপনার সীমার বেশি। {{ clockText(o.ask_until) }}-এর মধ্যে না জানালে আজ আসবে না।</p>
                        <button type="button" class="btn-primary mt-2" :disabled="busy" @click="accept(o)">নেব ({{ taka(o.total_paisa) }})</button>
                    </div>
                    <button v-if="o.can_skip" type="button" class="btn-quiet -ml-4 mt-1 text-chili" :disabled="busy" @click="skip(o)">আজ লাগবে না</button>
                </div>
                <template v-for="o in booking.today" :key="`code-${o.id}`">
                    <p v-if="o.delivery_code" class="mt-3 rounded-lg bg-steel/60 p-3 text-sm">
                        {{ o.meal_food }} হাতে পেলে এলাকা ম্যানেজারকে এই কোডটা বলবেন: <strong class="text-lg tracking-widest">{{ bn(o.delivery_code) }}</strong>
                    </p>
                </template>
                <!-- Delivered: what matters now is how it was -->
                <RouterLink v-if="booking.today.some((o) => o.status === 'delivered')" to="/history" class="btn-primary mt-3">কেমন লাগল? তারা দিন</RouterLink>
            </div>

            <div v-if="booking.shahidar" class="rounded-[var(--radius-plate)] bg-plate p-5">
                <p class="text-sm text-muted">আপনার এলাকা ম্যানেজার · খাবার নেওয়া ও পৌঁছানো</p>
                <p class="mt-1 text-lg font-semibold">{{ booking.shahidar.name }}</p>
                <a :href="`tel:${booking.shahidar.phone}`" class="btn-primary mt-3">কল করুন · {{ bn(booking.shahidar.phone) }}</a>
                <p class="mt-3 text-sm text-muted">খাবার ভালো না লাগলে বা গৃহিণী বদলাতে চাইলে এলাকা ম্যানেজারকে বলুন।</p>
            </div>

            <!-- F26: days off -->
            <div v-if="booking.status === 'active'" class="rounded-[var(--radius-plate)] bg-plate p-5">
                <h2 class="font-semibold">কোনো দিন লাগবে না?</h2>
                <ul v-if="booking.pauses?.length" class="mt-2 space-y-1">
                    <li v-for="p in booking.pauses" :key="p.id" class="flex items-center justify-between gap-2">
                        <span>{{ dateText(p.starts_on) }} – {{ dateText(p.ends_on) }}</span>
                        <button type="button" class="text-sm font-semibold text-leaf" :disabled="busy" @click="unpause(p)">তুলে নিন</button>
                    </li>
                </ul>
                <div class="mt-3 grid grid-cols-2 gap-3">
                    <label class="text-sm">
                        <span class="mb-1 block text-muted">কবে থেকে</span>
                        <input v-model="pauseForm.starts_on" type="date" class="field" :min="todayIso" />
                    </label>
                    <label class="text-sm">
                        <span class="mb-1 block text-muted">কবে পর্যন্ত</span>
                        <input v-model="pauseForm.ends_on" type="date" class="field" :min="pauseForm.starts_on || todayIso" />
                    </label>
                </div>
                <button type="button" class="btn-quiet -ml-4 mt-2" :disabled="busy || !pauseForm.starts_on || !pauseForm.ends_on" @click="pause">এই দিনগুলোতে বন্ধ রাখুন</button>
                <p v-if="pauseError" class="error-text">{{ pauseError }}</p>
            </div>

            <button type="button" class="btn-quiet w-full border border-rule" @click="startEdit">
                {{ booking.status === 'stopped' ? 'আবার চালু করতে চাই' : 'বুকিং বদলান' }}
            </button>
        </div>

        <!-- Ask / change -->
        <form v-else class="mt-4 space-y-5" novalidate @submit.prevent="save">
            <p v-if="!booking" class="text-muted">
                আপনার এলাকার গৃহিণীর রান্না করা খাবার পৌঁছে দেবেন দাওয়াতের এলাকা ম্যানেজার। খাবার হাতে পেয়ে টাকা দিন, বা চাইলে সপ্তাহে/মাসে একবারে।
            </p>

            <div>
                <label for="r-name" class="mb-1 block font-semibold">আপনার নাম</label>
                <input id="r-name" v-model="form.name" class="field" type="text" maxlength="60" autocomplete="name" placeholder="আপনার নাম লিখুন" />
                <p v-if="err('name')" class="error-text">{{ err('name') }}</p>
            </div>

            <!-- F168 (owner, 8 Dec): no SMS code before applying — just the number; the team checks it when they call. -->
            <div v-if="!auth.isSignedIn">
                <label for="r-phone" class="mb-1 block font-semibold">মোবাইল নম্বর</label>
                <input id="r-phone" v-model.trim="form.phone" class="field" type="tel" inputmode="tel" maxlength="14" autocomplete="tel" placeholder="01XXXXXXXXX" />
                <p class="mt-1 text-sm text-muted">আপনার খাবারের বুকিং নিয়ে কথা বলতে দাওয়াত টিম এই নম্বরে ফোন করবে।</p>
                <p v-if="err('phone')" class="error-text">{{ err('phone') }}</p>
            </div>

            <div>
                <label for="r-area" class="mb-1 block font-semibold">ডেলিভারির এলাকা</label>
                <AreaPicker id="r-area" v-model="form.area_id" :areas="areas" placeholder="এলাকা বেছে নিন" />
                <p v-if="err('area_id')" class="error-text">{{ err('area_id') }}</p>
            </div>

            <div>
                <label for="r-address" class="mb-1 block font-semibold">ডেলিভারির ঠিকানা</label>
                <textarea id="r-address" v-model="form.address" class="field min-h-20" rows="2" maxlength="255" placeholder="বাসা/অফিস নম্বর, রোড, ফ্ল্যাট ও কাছের পরিচিত স্থান"></textarea>
                <p class="mt-1 text-sm text-muted">আপনার ঠিকানা শুধু দাওয়াত টিম ও আপনার এলাকার ম্যানেজার দেখতে পাবেন।</p>
                <p v-if="err('address')" class="error-text">{{ err('address') }}</p>
            </div>

            <!-- F55: an optional home pin, so Dawat can find the nearest free cook. -->
            <details class="rounded-xl border border-rule bg-plate p-4" :open="pinOpen" @toggle="pinOpen = $event.target.open">
                <summary class="cursor-pointer font-semibold">
                    ম্যাপে ডেলিভারির স্থান দেখান (ঐচ্ছিক)
                    <span v-if="booking?.has_location && !point" class="ml-1 text-sm font-normal text-leaf">· দেওয়া আছে</span>
                    <span v-else-if="point" class="ml-1 text-sm font-normal text-leaf">· পিন দেওয়া হয়েছে</span>
                </summary>
                <p class="mt-2 text-sm text-muted">আপনার সবচেয়ে কাছের গৃহিণী খুঁজে দিতে কাজে লাগে। শুধু দাওয়াত টিম দেখবে, গৃহিণী বা আর কেউ না।</p>
                <MapPicker v-if="pinOpen" v-model="point" :fallback-center="mapFallback" class="mt-3" />
                <p v-if="err('lat')" class="error-text">{{ err('lat') }}</p>
            </details>

            <fieldset>
                <legend class="mb-2 font-semibold">কোন বেলার খাবার চান?</legend>
                <div class="flex flex-wrap gap-2">
                    <ChoiceChip
                        v-for="slot in mealSlots"
                        :key="slot.value"
                        type="checkbox"
                        name="meal_slots"
                        :value="true"
                        :model-value="form.meal_slots.includes(slot.value)"
                        @update:model-value="toggle(form.meal_slots, slot.value)"
                    >{{ slot.label }}</ChoiceChip>
                </div>
                <p v-if="err('meal_slots')" class="error-text">{{ err('meal_slots') }}</p>
            </fieldset>

            <div>
                <span id="r-plates" class="mb-1 block font-semibold">প্রতি বেলায় কত প্লেট লাগবে?</span>
                <div class="flex w-44 items-center rounded-xl border border-rule bg-plate" role="group" aria-labelledby="r-plates">
                    <button type="button" class="size-12 text-2xl text-leaf disabled:text-rule" :disabled="form.plates <= 1" aria-label="প্লেট কমান" @click="form.plates--">−</button>
                    <output class="flex-1 text-center text-lg font-semibold" aria-live="polite">{{ bn(form.plates) }}</output>
                    <button type="button" class="size-12 text-2xl text-leaf disabled:text-rule" :disabled="form.plates >= 10" aria-label="প্লেট বাড়ান" @click="form.plates++">+</button>
                </div>
            </div>

            <div>
                <label for="r-max" class="mb-1 block font-semibold">প্রতি প্লেটের সর্বোচ্চ বাজেট (ঐচ্ছিক)</label>
                <input id="r-max" v-model.number="form.max_price_taka" class="field w-44" type="number" inputmode="numeric" min="20" max="2000" placeholder="যেমন: ১৮০" />
                <p class="mt-1 text-sm text-muted">কোনো দিন খাবারের দাম আপনার বাজেটের চেয়ে বেশি হলে আগে আপনার অনুমতি নেওয়া হবে। অনুমতি ছাড়া বুকিং হবে না।</p>
                <p v-if="err('max_price_taka')" class="error-text">{{ err('max_price_taka') }}</p>
            </div>

            <fieldset>
                <legend class="mb-2 font-semibold">সপ্তাহের কোন দিনগুলোতে খাবার চান?</legend>
                <div class="flex flex-wrap gap-2">
                    <ChoiceChip
                        v-for="(day, i) in weekdays"
                        :key="i"
                        type="checkbox"
                        name="weekdays"
                        :value="true"
                        :model-value="form.weekdays.includes(i)"
                        @update:model-value="toggle(form.weekdays, i)"
                    >{{ day }}</ChoiceChip>
                </div>
                <!-- F153: say in words what the chosen days mean, so a tap's effect is clear. -->
                <p class="mt-2 text-sm font-semibold" :class="form.weekdays.length ? 'text-leaf-deep' : 'text-muted'" aria-live="polite">{{ daysSummary }}</p>
                <button v-if="form.weekdays.length < 7" type="button" class="mt-1 text-sm font-semibold text-leaf underline" @click="form.weekdays = [0, 1, 2, 3, 4, 5, 6]">সব দিন বেছে নিন</button>
                <p class="mt-2 text-sm text-muted">কোনো দিন খাবার না লাগলে আগে থেকেই এলাকা ম্যানেজারকে জানিয়ে দিন। সেদিনের খাবার বন্ধ রাখা হবে।</p>
                <p v-if="err('weekdays')" class="error-text">{{ err('weekdays') }}</p>
            </fieldset>

            <div>
                <label for="r-note" class="mb-1 block font-semibold">খাবার নিয়ে বিশেষ পছন্দ বা নির্দেশনা (ঐচ্ছিক)</label>
                <textarea id="r-note" v-model="form.note" class="field min-h-20" rows="2" maxlength="300" placeholder="যেমন: ঝাল কম, চিনি ছাড়া, কোনো খাবারে অ্যালার্জি"></textarea>
            </div>

            <p v-if="error" class="error-text" role="alert">{{ error }}</p>

            <div class="flex gap-3">
                <button v-if="booking" type="button" class="btn-quiet flex-1 border border-rule" :disabled="busy" @click="editing = false">বাতিল</button>
                <button type="submit" class="btn-primary flex-[2]" :disabled="busy">
                    {{ busy ? 'পাঠানো হচ্ছে…' : booking ? 'বদল সংরক্ষণ করুন' : 'খাবারের বুকিং অনুরোধ পাঠান' }}
                </button>
            </div>
        </form>

        <p v-if="notice" class="mt-4 rounded-xl bg-leaf-soft p-3" role="status">{{ notice }}</p>

        <!-- F39: what is owed, and the weekly/monthly bills -->
        <section v-if="bills && (bills.unbilled_paisa || bills.bills.length)" class="mt-6 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="bills-title">
            <h2 id="bills-title" class="text-lg font-semibold">বিল ও বাকি</h2>
            <p class="text-sm text-muted">টাকা দেওয়ার নিয়ম: {{ bills.billing === 'each' ? bills.billing_label : `${bills.billing_label}, ${bills.pay_day_label}` }}</p>
            <!-- F219: when the next bill comes; the delivery man takes it that day -->
            <p v-if="bills.next_bill" class="mt-1 text-sm font-semibold">পরের বিল: {{ bills.next_bill }} — সেদিন এলাকা ম্যানেজার বিলের টাকা নেবেন।</p>
            <p v-if="bills.unbilled_paisa" class="mt-2">
                এখনো বিল হয়নি: <strong>{{ taka(bills.unbilled_paisa) }}</strong> ({{ bn(bills.unbilled_boxes) }}টা বক্স)
            </p>
            <ul class="mt-3 divide-y divide-rule">
                <li v-for="b in bills.bills" :key="b.number" class="flex items-center justify-between gap-3 py-2">
                    <span>
                        <span class="font-semibold">{{ b.number }}</span>
                        <span class="block text-sm text-muted">মোট {{ taka(b.total_paisa) }}<template v-if="b.due_paisa"> · বাকি <strong class="text-chili">{{ taka(b.due_paisa) }}</strong></template> · {{ b.status_label }}</span>
                    </span>
                    <a :href="b.url" class="shrink-0 font-semibold text-leaf">দেখুন</a>
                </li>
            </ul>
        </section>
    </section>
</template>

<script setup>
import PriceTag from '@/components/PriceTag.vue';
import AreaPicker from '@/components/AreaPicker.vue';
import { ask } from '@/lib/ask';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import BoxSteps from '@/components/BoxSteps.vue';
import ContactHours from '@/components/ContactHours.vue';
import PushToggle from '@/components/PushToggle.vue';
import ChoiceChip from '@/components/ChoiceChip.vue';
import MapPicker from '@/components/MapPicker.vue';
import TodayMenuCard from '@/components/TodayMenuCard.vue';
import GuestMealCard from '@/components/GuestMealCard.vue';
import { api, errorMessage } from '@/lib/api';
import { useRouter } from 'vue-router';
import { bn } from '@/lib/bn';
import { clockText, taka } from '@/lib/format';
import { useAuthStore } from '@/stores/auth';

const auth = useAuthStore();
const router = useRouter();
const mealSlots = [
    { value: 'breakfast', label: 'সকালের নাশতা' },
    { value: 'lunch', label: 'দুপুরের খাবার' },
    { value: 'snack', label: 'বিকেলের নাশতা' },
    { value: 'dinner', label: 'রাতের খাবার' },
];
const weekdays = ['রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহস্পতি', 'শুক্র', 'শনি'];
const daysSummary = computed(() => {
    const picked = [...form.weekdays].sort((x, y) => x - y).map((i) => `${weekdays[i]}বার`);
    if (!picked.length) return 'যেসব দিন খাবার চান, সেসব দিন বেছে নিন।';
    if (picked.length === 7) return 'আপনি প্রতিদিন খাবার পাবেন।';
    const list = picked.length === 1 ? picked[0] : `${picked.slice(0, -1).join(', ')} আর ${picked.at(-1)}`;
    return `আপনি ${list} খাবার পাবেন।`;
});

const loading = ref(true);
const busy = ref(false);
const editing = ref(false);
const booking = ref(null);
const applied = ref(''); // F168
const areas = ref([]);
// F55: optional home pin
const point = ref(null);
const pinOpen = ref(false);
const mapFallback = computed(() => areas.value.find((a) => a.id === form.area_id)?.center ?? undefined);
const error = ref('');
const errors = ref({});
const notice = ref('');
const pauseError = ref('');
const pauseForm = reactive({ starts_on: '', ends_on: '' });
// Dhaka date, YYYY-MM-DD
const todayIso = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Dhaka' }).format(new Date());

function dateText(iso) {
    return new Intl.DateTimeFormat('bn-BD', { day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`));
}

function onGuest(data) {
    booking.value.guest_meals = data.data;
    notice.value = data.message;
}

function onChoice(data) {
    booking.value = data.data;
    notice.value = data.message;
}

async function act(request) {
    busy.value = true;
    pauseError.value = '';
    try {
        const { data } = await request();
        booking.value = data.data;
        notice.value = data.message;
        return true;
    } catch (e) {
        pauseError.value = errorMessage(e);
        notice.value = '';
        return false;
    } finally {
        busy.value = false;
    }
}

function accept(order) {
    act(() => api.post(`/regular/orders/${order.id}/accept`));
}

async function skip(order) {
    if (!(await ask(`আজ ${order.meal_slot_label} খাবার লাগবে না?`, { danger: true }))) return;
    act(() => api.post(`/regular/orders/${order.id}/skip`));
}

async function pause() {
    if (await act(() => api.post('/regular/pauses', { ...pauseForm }))) {
        pauseForm.starts_on = '';
        pauseForm.ends_on = '';
    }
}

function unpause(p) {
    act(() => api.delete(`/regular/pauses/${p.id}`));
}

const form = reactive({ phone: '', name: '', area_id: null, address: '', note: '', meal_slots: ['lunch'], plates: 1, max_price_taka: null, weekdays: [] }); // F153: no day is chosen until the customer taps one

const statusMessage = computed(() => ({
    waiting: 'দাওয়াত টিম আপনার এলাকার একজন গৃহিণী আর এলাকা ম্যানেজার ঠিক করে ফোন দেবে।',
    active: 'বুকিংয়ের দিনগুলোতে খাবার নিজে থেকেই আসবে।',
    stopped: 'নিয়মিত খাবার এখন বন্ধ আছে।',
})[booking.value?.status] ?? '');

function err(key) {
    return errors.value[key]?.[0] ?? '';
}

function toggle(list, value) {
    const i = list.indexOf(value);
    if (i >= 0) list.splice(i, 1);
    else list.push(value);
}

function fill(b) {
    Object.assign(form, {
        name: b?.name ?? auth.user?.name ?? '',
        area_id: b?.area?.id ?? null,
        address: b?.address ?? '',
        note: b?.note ?? '',
        meal_slots: [...(b?.meal_slots ?? ['lunch'])],
        plates: b?.plates ?? 1,
        max_price_taka: b?.max_price_paisa ? b.max_price_paisa / 100 : null,
        weekdays: [...(b?.weekdays ?? [])],
    });
}

function startEdit() {
    fill(booking.value);
    notice.value = '';
    editing.value = true;
}

// F45: today's boxes move along while the page is open.
let refreshTimer = null;
async function refreshToday() {
    if (document.visibilityState !== 'visible' || editing.value || busy.value || !booking.value) return;
    try {
        const { data } = await api.get('/regular');
        if (data.data && !editing.value) booking.value = data.data;
    } catch {
        /* try again next minute */
    }
}
onBeforeUnmount(() => {
    clearInterval(refreshTimer);
    document.removeEventListener('visibilitychange', refreshToday);
});

onMounted(async () => {
    refreshTimer = setInterval(refreshToday, 60000);
    document.addEventListener('visibilitychange', refreshToday);
    try {
        if (!auth.isSignedIn) {
            areas.value = (await api.get('/areas')).data.data;
            return;
        }
        const [{ data: a }, { data: r }] = await Promise.all([api.get('/areas'), api.get('/regular')]);
        areas.value = a.data;
        // Simple customer journey: a regular customer's home is /regular; this page is the
        // sign-up form, and the way back for someone whose food is stopped.
        if (r.data && r.data.status !== 'stopped') {
            router.replace('/regular');
            return;
        }
        booking.value = r.data;
        fill(r.data);
        if (r.data) startEdit();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});

const bills = ref(null);
async function loadBills() {
    try {
        const { data } = await api.get('/regular/bills');
        bills.value = data.data;
    } catch {
        bills.value = null;
    }
}

async function save() {
    busy.value = true;
    error.value = '';
    errors.value = {};
    try {
        if (!auth.isSignedIn) {
            const payload = { ...form, note: form.note || null, max_price_taka: form.max_price_taka || null, ...(point.value ? { lat: point.value.lat, lng: point.value.lng } : {}) };
            const { data } = await api.post('/apply/regular', payload);
            applied.value = data.message;
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
        }
        const { data } = await api.put('/regular', { ...form, note: form.note || null, max_price_taka: form.max_price_taka || null, ...(point.value ? { lat: point.value.lat, lng: point.value.lng } : {}) });
        booking.value = data.data;
        router.replace('/regular');
    } catch (e) {
        errors.value = e.response?.data?.errors ?? {};
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
</script>
