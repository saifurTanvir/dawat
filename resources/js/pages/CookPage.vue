<template>
    <section class="pt-4" aria-labelledby="cook-title">
        <h1 id="cook-title" class="font-serif text-2xl font-bold">আমার রান্নাঘর</h1>
        <template v-if="auth.isSignedIn">
            <PushToggle off-title="নতুন অর্ডার এলে ফোনে জানুন" />
            <ContactHours />
        </template>

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <!-- F168: applied without an SMS code -->
        <div v-else-if="applied" class="mt-4 rounded-[var(--radius-plate)] border-2 border-leaf bg-plate p-5" role="status">
            <p class="text-lg font-semibold text-leaf-deep">✅ {{ applied }}</p>
            <p class="mt-2 text-sm text-muted">অনুমোদনের পর অ্যাপে আপনার রান্নাঘর দেখতে ওপরের "লগইন করুন" চেপে এই নম্বর দিয়ে লগইন করবেন — তখন একবার SMS-এ কোড আসবে।</p>
            <RouterLink to="/" class="btn-quiet -ml-4 mt-2">হোমে ফিরুন</RouterLink>
        </div>

        <!-- Not registered yet -->
        <form v-else-if="!kitchen" class="mt-4" novalidate @submit.prevent="register">
            <p class="text-muted">
                পরিবারের জন্য রান্না থেকে এক-দুই প্লেট আলাদা করে পাড়ার মানুষের কাছে বিক্রি করুন।
                দাওয়াত টিম আপনার সাথে কথা বলে অনুমোদন দেবে।
            </p>
            <p class="mt-3 rounded-[var(--radius-plate)] bg-plate p-3 text-sm">{{ LAUNCH_NOTICE }}</p>
            <!-- How it works, before she signs up -->
            <div class="mt-4 rounded-[var(--radius-plate)] bg-leaf-soft p-4 text-sm">
                <p class="font-semibold">কীভাবে চলে</p>
                <ul class="mt-1 list-disc space-y-1 pl-5">
                    <li>প্রতি প্লেট আপনি একটা ঠিক করা টাকা পান — কিছু কাটা হয় না। কত, দাওয়াত টিম ফোনে জানিয়ে দেয়।</li>
                    <li>দিনে ১–২ প্লেট দিয়েও শুরু করা যায়। পাশের বাসার নিয়মিত গ্রাহক পেলে রোজ তাঁর জন্য আলাদা রাখবেন।</li>
                    <li>এলাকা ম্যানেজার বাসা থেকে খাবার নিয়ে যান, আর টাকা নগদে দেন — প্রতিদিন, বা সপ্তাহে একদিন।</li>
                    <li>নিবন্ধনের পর দাওয়াত টিম ফোন করে কথা বলে অনুমোদন দেয়।</li>
                </ul>
            </div>
            <!-- F168 (owner, 8 Dec): no SMS code before applying — just the number; the team checks it when they call. -->
            <template v-if="!auth.isSignedIn">
                <label for="cook_phone" class="mt-6 mb-2 block font-semibold">মোবাইল নম্বর</label>
                <input id="cook_phone" v-model.trim="phone" class="field" type="tel" inputmode="tel" maxlength="14" autocomplete="tel" placeholder="01XXXXXXXXX" />
                <p class="mt-2 text-sm text-muted">দাওয়াত টিম এই নম্বরে ফোন করে কথা বলবে।</p>
            </template>
            <template v-if="!auth.user?.name">
                <label for="own_name" class="mt-6 mb-2 block font-semibold">আপনার নাম</label>
                <input id="own_name" v-model="ownName" class="field" type="text" maxlength="60" autocomplete="name" placeholder="যেমন: সালমা আক্তার" />
                <p class="mt-2 text-sm text-muted">দাওয়াত টিম ফোনে এই নামে ডাকবে। ক্রেতারা দেখবেন রান্নাঘরের নাম।</p>
            </template>
            <label for="display_name" class="mt-6 mb-2 block font-semibold">রান্নাঘরের নাম</label>
            <input
                id="display_name"
                v-model="displayName"
                class="field"
                type="text"
                maxlength="60"
                placeholder="যেমন: রহিমা খালার রান্নাঘর"
                :aria-invalid="Boolean(error)"
                aria-describedby="name-help name-error"
            />
            <p id="name-help" class="mt-2 text-sm text-muted">ক্রেতারা এই নামটা দেখবেন। নিজের নাম না দিতে চাইলে ডাকনাম দিন।</p>
            <!-- F151 (owner, 5 Dec): address and home pin at sign-up; her area comes from the pin. -->
            <label for="pickup_address" class="mt-6 mb-2 block font-semibold">বাসার ঠিকানা</label>
            <textarea id="pickup_address" v-model="address" class="field" rows="2" maxlength="255" placeholder="যেমন: বাড়ি ১২, রোড ৩, মেরুল বাড্ডা"></textarea>
            <p class="mt-2 text-sm text-muted">এলাকা ম্যানেজার এখান থেকে খাবার নেবেন। কোনো ক্রেতা দেখবেন না।</p>
            <p class="mt-6 mb-2 font-semibold">ম্যাপে বাসার লোকেশন</p>
            <p class="mb-2 text-sm text-muted">আপনার এলাকা এই লোকেশন থেকে নিজে থেকেই ঠিক হবে। ক্রেতারা শুধু দেখবেন খাবারটা কত দূরে।</p>
            <MapPicker v-model="point" />
            <p v-if="error" id="name-error" class="error-text" role="alert">{{ error }}</p>
            <button type="submit" class="btn-primary mt-6" :disabled="busy || !point || address.trim().length < 5 || (!auth.isSignedIn && phone.length < 11)">
                {{ busy ? 'নিবন্ধন হচ্ছে…' : 'দাওয়াতে যোগ দিন' }}
            </button>
        </form>

        <!-- Registered: show where they stand -->
        <div v-else class="mt-4">
            <!-- Today's orders first: a "নতুন অর্ডার" notification lands here -->
            <!-- F95: the area manager is coming for office boxes -->
            <CookRoundCard v-if="kitchen?.status === 'approved'" />
            <!-- F110: when she takes her money -->
            <CookPayCard v-if="kitchen?.status === 'approved'" />
            <!-- F26: regular customers today -->
            <section v-if="bookings && (bookings.regular_customers || bookings.slots.length)" class="mb-6 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="regular-title">
                <h2 id="regular-title" class="font-semibold">আজকের অর্ডার</h2>
                <p v-if="bookings.regular_customers" class="text-sm text-muted">নিয়মিত গ্রাহক {{ bn(bookings.regular_customers) }} জন</p>
                <p v-if="!bookings.slots.length" class="mt-3 text-muted">আজ কারো বুকিং নেই।</p>
                <div v-for="slot in bookings.slots" :key="slot.meal_slot" class="mt-4 border-t border-rule pt-3">
                    <p class="font-semibold">আজ {{ slot.label }}</p>
                    <p v-if="slot.waiting_plates" class="mt-1">
                        নিয়মিত গ্রাহকদের জন্য রান্না করতে হবে <strong>{{ bn(slot.waiting_plates) }} প্লেট</strong> ({{ bn(slot.waiting_people) }} জন)।
                        পোস্ট দিলে এই প্লেটগুলো আগে যাবে, বাকিটা ফিডে।
                    </p>
                    <ul v-if="slot.orders.length" class="mt-1 space-y-0.5 text-sm text-muted">
                        <li v-for="o in slot.orders" :key="o.code">
                            বক্স {{ o.code }} · {{ o.name }} · {{ bn(o.plates) }} প্লেট · {{ o.status_label }}
                            <template v-if="o.can_hand"> · নেবেন <PriceTag :total="o.total_paisa" :full="o.full_paisa" :off="o.offer_paisa" inline /></template>
                            <span v-if="o.note" class="mt-0.5 block rounded-lg bg-turmeric-soft px-2 py-1 text-ink">ক্রেতা লিখেছেন: “{{ o.note }}”</span>
                            <span v-if="o.kind === 'oneoff'" class="ml-1 rounded-full bg-turmeric-soft px-2 text-xs text-ink">{{ o.receive === 'self' ? 'নিজে নেবেন' : 'একবারের' }}</span>
                            <span class="mt-0.5 flex flex-wrap gap-x-3">
                                <a v-if="o.phone" :href="`tel:${o.phone}`" class="font-semibold text-leaf">ক্রেতাকে ফোন</a>
                                <button v-if="o.can_hand" type="button" class="font-semibold text-leaf" :disabled="busy" @click="orderAct(o, 'handed', `${taka(o.total_paisa)}${o.offer_paisa ? ` (অফারে ${taka(o.offer_paisa)} ছাড়)` : ''} পেয়ে খাবার দিয়েছেন?`)">দিয়েছি</button>
                                <button v-if="o.can_decline" type="button" class="font-semibold text-chili" :disabled="busy" @click="orderAct(o, 'decline', 'এই অর্ডার দিতে পারছেন না? ক্রেতাকে জানানো হবে।')">দিতে পারছি না</button>
                            </span>
                        </li>
                    </ul>
                    <!-- F38: tell the shahidar the food is ready -->
                    <div v-if="slot.can_ready" class="mt-3 rounded-xl bg-leaf-soft p-3">
                        <p v-if="slot.ready_at" class="text-sm">
                            ✅ এলাকা ম্যানেজারকে জানানো হয়েছে {{ clockText(slot.ready_at) }}<template v-if="slot.ready_note"> · “{{ slot.ready_note }}”</template>
                        </p>
                        <template v-if="readySlot === slot.meal_slot">
                            <label :for="`ready-${slot.meal_slot}`" class="mb-1 block text-sm font-semibold">এলাকা ম্যানেজারের জন্য কিছু বলবেন? (ঐচ্ছিক)</label>
                            <input
                                :id="`ready-${slot.meal_slot}`"
                                v-model="readyNote"
                                class="field text-base"
                                maxlength="200"
                                placeholder="যেমন: ২টা পর্যন্ত বাসায় আছি, তারপর দারোয়ানের কাছে"
                            />
                            <div class="mt-2 flex gap-2">
                                <button type="button" class="btn-primary w-auto px-4" :disabled="busy" @click="sendReady(slot)">জানান</button>
                                <button type="button" class="btn-quiet" @click="readySlot = null">থাক</button>
                            </div>
                        </template>
                        <button v-else type="button" class="btn-primary mt-1" :disabled="busy" @click="openReady(slot)">
                            {{ slot.ready_at ? 'আবার জানান' : `${placeOf(slot.label)} খাবার রেডি — এলাকা ম্যানেজারকে জানান` }}
                        </button>
                    </div>
                    <button
                        v-if="slot.waiting_plates"
                        type="button"
                        class="btn-quiet -ml-4 mt-1 text-chili"
                        :disabled="busy"
                        @click="cookOff(slot)"
                    >আজ {{ slot.label }} রান্না নেই</button>
                </div>
                <p v-if="bookingNotice" class="mt-3 rounded-lg bg-leaf-soft p-3 text-sm" role="status">{{ bookingNotice }}</p>
            </section>
            <template v-if="kitchen.can_post">
                <CookGuestRequests @booked="loadBookings" />
                <RouterLink v-if="kitchen.posts_open !== false" :to="{ name: 'new-post' }" class="btn-primary">আজকের রান্না পোস্ট করুন</RouterLink>
                <!-- F119: posts only where area managers work (Badda for now) -->
                <p v-else class="rounded-[var(--radius-plate)] bg-turmeric-soft p-4 text-sm leading-relaxed" role="status">{{ kitchen.posts_closed_message }}</p>
                <RouterLink :to="{ name: 'my-posts' }" class="btn-quiet mt-2 w-full border border-rule">আমার পোস্ট ও প্লেট বাকি</RouterLink>
                <RouterLink :to="{ name: 'sales' }" class="btn-quiet mt-2 w-full border border-rule">যা বিক্রি করেছি · পাওনা · রিভিউ</RouterLink>
                <!-- F145 -->
                <RouterLink v-if="kitchen?.fees?.flat == null" :to="{ name: 'price-guide' }" class="btn-quiet mt-2 mb-6 w-full border border-rule">💡 কোন খাবারের সম্ভাব্য দাম কত রাখবেন</RouterLink>
                <MenuNoticeCard v-if="kitchen?.status === 'approved' && notices" :rows="notices" endpoint="/my/menu-notices" @saved="notices = $event" />
                <DailyMenu :fees="kitchen?.fees" :fixed-price="kitchen?.fixed_price_taka" />
            </template>
            <!-- F46: what the team or a shahidar did for her today -->
            <section v-if="bookings?.acted_for?.length" class="mb-6 rounded-[var(--radius-plate)] bg-turmeric-soft p-5">
                <h2 class="font-semibold">আজ আপনার হয়ে যা করা হয়েছে</h2>
                <p v-for="(a, i) in bookings.acted_for" :key="i" class="mt-1 text-sm"><span class="text-muted">{{ clockText(a.at) }}</span> · {{ a.who }} · {{ a.details }}</p>
            </section>

            <div class="rounded-[var(--radius-plate)] bg-plate p-5" :class="statusTone.border">
                <p class="text-sm text-muted">{{ kitchen.display_name }}</p>
                <p class="mt-1 text-lg font-semibold" :class="statusTone.text">{{ kitchen.status_label }}</p>
                <p class="mt-2 text-muted">{{ statusMessage }}</p>
                <p v-if="kitchen.rejection_reason" class="mt-3 rounded-lg bg-steel p-3 text-sm">
                    কারণ: {{ kitchen.rejection_reason }}
                </p>
            </div>

            <!-- Waiting for approval: what happens next, and what she can do now -->
            <section v-if="kitchen.status === 'pending'" class="mt-6 rounded-[var(--radius-plate)] bg-plate p-5" aria-labelledby="wait-title">
                <h2 id="wait-title" class="font-semibold">অনুমোদনের আগে</h2>
                <p class="mt-2 text-sm"><span aria-hidden="true">📞</span> দাওয়াত টিম আপনার বেছে নেওয়া সময়ে ফোন করবে — উপরে “কখন ফোন করা যাবে” ঠিক করে রাখুন। ফোনে রান্না, এলাকা আর প্লেট নিয়ে কথা হবে।</p>

                <p class="mt-4 font-semibold">দিনে কত প্লেট দিতে পারবেন?</p>
                <p class="text-sm text-muted">১ প্লেট মানে একজনের পুরো এক বেলার খাবার। শুরুতে সাধারণত ১ প্লেট।</p>
                <div class="mt-2 flex gap-2" role="group" aria-label="দিনে কত প্লেট">
                    <button
                        v-for="n in [1, 2]"
                        :key="n"
                        type="button"
                        class="flex-1 rounded-xl border-2 px-4 py-3 font-semibold"
                        :class="kitchen.daily_plates === n ? 'border-leaf bg-leaf-soft text-leaf-deep' : 'border-rule'"
                        :aria-pressed="kitchen.daily_plates === n"
                        :disabled="busy"
                        @click="setPlates(n)"
                    >{{ bn(n) }} প্লেট</button>
                </div>
                <p v-if="platesNotice" class="mt-2 text-sm" :class="platesError ? 'text-chili' : 'text-leaf'" role="status">{{ platesNotice }}</p>

                <p class="mt-4 font-semibold">অনুমোদনের পর পোস্ট দেখতে এমন হবে</p>
                <div class="mt-2 rounded-xl border border-rule p-3 text-sm">
                    <p class="font-semibold">দুপুর · ভাত, মুরগির ঝোল, ডাল</p>
                    <p class="text-muted">১ প্লেট · বাসার রান্নার একটা ছবি</p>
                </div>
                <p class="mt-2 text-sm text-muted">নিজের পরিবারের জন্য যা রাঁধেন, তা থেকেই এক প্লেট — আলাদা কিছু রাঁধতে হবে না।</p>
            </section>

            <div v-if="!kitchen.is_set_up" class="mt-6 rounded-[var(--radius-plate)] bg-turmeric-soft p-5">
                <p class="font-semibold">সেটআপ বাকি আছে</p>
                <p class="mt-1 text-muted">বাসার লোকেশন আর এলাকা দিন। এটা ছাড়া খাবার পোস্ট করা যাবে না।</p>
                <RouterLink :to="{ name: 'cook-setup' }" class="btn-primary mt-4">সেটআপ করুন</RouterLink>
            </div>
            <RouterLink v-else :to="{ name: 'cook-setup' }" class="btn-quiet -ml-4 mt-4">
                লোকেশন ও এলাকা বদলান
            </RouterLink>
        </div>
    </section>
</template>

<script setup>
import PriceTag from '@/components/PriceTag.vue';
import { ask } from '@/lib/ask';
import { LAUNCH_NOTICE } from '@/lib/contact';
import { computed, onMounted, ref } from 'vue';
import ContactHours from '@/components/ContactHours.vue';
import DailyMenu from '@/components/DailyMenu.vue';
import MenuNoticeCard from '@/components/MenuNoticeCard.vue';
import CookGuestRequests from '@/components/CookGuestRequests.vue';
import CookRoundCard from '@/components/CookRoundCard.vue';
import CookPayCard from '@/components/CookPayCard.vue';
import MapPicker from '@/components/MapPicker.vue';
import PushToggle from '@/components/PushToggle.vue';
import { api, errorMessage } from '@/lib/api';
import { bn, placeOf } from '@/lib/bn';
import { clockText, taka } from '@/lib/format';
import { useAuthStore } from '@/stores/auth';
import { useRouter } from 'vue-router';

const auth = useAuthStore();
const router = useRouter();
const kitchen = ref(null);
const notices = ref(null); // F61: today's dish, told to the regular customer
const loading = ref(true);
const displayName = ref('');
const ownName = ref('');
const phone = ref(''); // F168
const applied = ref('');
const address = ref('');
const point = ref(null);
const error = ref('');
const busy = ref(false);
const bookings = ref(null);
const bookingNotice = ref('');

async function loadBookings() {
    try {
        const { data } = await api.get('/my/bookings');
        bookings.value = data.data;
    } catch {
        bookings.value = null;
    }
}

async function orderAct(order, path, question) {
    if (!(await ask(question))) return;
    busy.value = true;
    try {
        const { data } = await api.post(`/my/orders/${order.id}/${path}`);
        bookingNotice.value = data.message;
        await loadBookings();
    } catch (e) {
        bookingNotice.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

// F38
const readySlot = ref(null);
const readyNote = ref('');

function openReady(slot) {
    readySlot.value = slot.meal_slot;
    readyNote.value = slot.ready_note ?? '';
}

async function sendReady(slot) {
    busy.value = true;
    try {
        const { data } = await api.post('/my/bookings/ready', { meal_slot: slot.meal_slot, note: readyNote.value || null });
        bookingNotice.value = data.message;
        readySlot.value = null;
        await loadBookings();
    } catch (e) {
        bookingNotice.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function cookOff(slot) {
    if (!(await ask(`আজ ${slot.label} রান্না নেই? নিয়মিত গ্রাহকদের SMS-এ জানানো হবে।`, { danger: true }))) return;
    busy.value = true;
    try {
        const { data } = await api.post('/my/bookings/off', { meal_slot: slot.meal_slot });
        bookingNotice.value = data.message;
        await loadBookings();
    } catch (e) {
        bookingNotice.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

const messages = {
    pending: 'দাওয়াত টিম শীঘ্রই আপনার সাথে ফোনে যোগাযোগ করবে। অনুমোদনের পর রান্না পোস্ট করতে পারবেন।',
    approved: 'অনুমোদন হয়ে গেছে। রান্না হলেই ছবি তুলে পোস্ট দিন।',
    rejected: 'এখন অনুমোদন দেওয়া যায়নি। প্রশ্ন থাকলে দাওয়াত টিমের সাথে যোগাযোগ করুন।',
    suspended: 'আপনার রান্নাঘর সাময়িক বন্ধ আছে। দাওয়াত টিমের সাথে যোগাযোগ করুন।',
};

const platesNotice = ref('');
const platesError = ref(false);
async function setPlates(n) {
    busy.value = true;
    platesNotice.value = '';
    try {
        const { data } = await api.patch('/kitchen', { daily_plates: n });
        kitchen.value = { ...kitchen.value, daily_plates: data.data.daily_plates };
        platesError.value = false;
        platesNotice.value = 'জানানো হয়েছে। দাওয়াত টিম ফোনে চূড়ান্ত করবে।';
    } catch (e) {
        platesError.value = true;
        platesNotice.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

const statusMessage = computed(() => messages[kitchen.value?.status] ?? '');
const statusTone = computed(() => {
    switch (kitchen.value?.status) {
        case 'approved':
            return { border: 'border-2 border-leaf', text: 'text-leaf' };
        case 'pending':
            return { border: 'border-2 border-turmeric', text: 'text-ink' };
        default:
            return { border: 'border-2 border-chili', text: 'text-chili' };
    }
});

onMounted(async () => {
    // No kitchen yet, or not signed in (F168): show the sign-up form without asking the server.
    if (!auth.isSignedIn || (auth.user && !auth.user.kitchen)) {
        loading.value = false;
        return;
    }
    try {
        await api.get('/kitchen');
        // Simple cook journey: a cook who already signed up uses the three pages.
        router.replace('/cook');
    } catch (e) {
        if (e.response?.status !== 404) {
            error.value = errorMessage(e);
        }
    } finally {
        loading.value = false;
    }
});

async function register() {
    error.value = '';
    busy.value = true;
    try {
        if (!auth.isSignedIn) {
            const { data } = await api.post('/apply/cook', {
                phone: phone.value,
                name: ownName.value,
                display_name: displayName.value,
                pickup_address: address.value,
                ...(point.value ?? {}),
            });
            applied.value = data.message;
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
        }
        const { data } = await api.post('/kitchen', {
            display_name: displayName.value,
            pickup_address: address.value,
            ...(point.value ?? {}),
            ...(auth.user?.name ? {} : { name: ownName.value }),
        });
        kitchen.value = data.data;
        auth.loaded = false;
        await auth.load();
        router.replace('/cook');
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
</script>
