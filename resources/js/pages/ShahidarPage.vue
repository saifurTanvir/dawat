<template>
    <section class="pt-4" aria-labelledby="sh-title">
        <h1 id="sh-title" class="font-serif text-2xl font-bold">আজকের তালিকা</h1>
        <p class="text-muted">{{ dateLabel }}</p>
        <PushToggle off-title="নতুন বক্স বা দাম জিজ্ঞেস করার কাজ এলে ফোনে জানুন" />

        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>
        <p v-else-if="error" class="error-text mt-6" role="alert">{{ error }}</p>

        <template v-else>
            <p v-if="notice" class="mt-4 rounded-xl bg-leaf-soft p-3" role="status">{{ notice }}</p>

            <!-- F79: named stickers for today's boxes, printed before leaving -->
            <BoxLabelPrint v-if="day.orders.length" :orders="day.orders" @printed="onPrinted" />

            <!-- F67: which box is this? Scan its sticker, hand it over from there -->
            <button v-if="day.orders.length" type="button" class="btn-quiet mt-4 w-full border-2 border-leaf font-semibold text-leaf" :disabled="busy" @click="openFind">
                <span aria-hidden="true" class="mr-1">📷</span>বক্স স্ক্যান করুন — কোন বক্স কার
            </button>

            <!-- F110: today's money, and cooks paid at their door -->
            <ShahidarMoneyCard :money="day.money" @updated="day.money = $event" />

            <!-- F64: guest plates -->
            <ShahidarGuestMeals v-if="day.guest_meals?.length" :rows="day.guest_meals" @updated="onGuest" />

            <!-- F61: customers who will not eat today's dish — call, arrange, then mark it -->
            <section v-if="day.meal_requests?.length" class="mt-4 rounded-[var(--radius-plate)] bg-turmeric-soft p-4" aria-labelledby="req-title">
                <h2 id="req-title" class="font-semibold">আজ অন্য খাবার চান ({{ bn(day.meal_requests.filter((r) => !r.handled).length) }} জন বাকি)</h2>
                <div v-for="r in day.meal_requests" :key="r.id" class="mt-3 border-t border-rule pt-3 first:mt-2 first:border-0 first:pt-0">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold">{{ r.customer }} · {{ r.meal_slot_label }}</p>
                            <p class="text-sm text-muted">{{ r.area }} · {{ r.address }}</p>
                            <p class="mt-1 text-sm">রান্না ছিল: {{ r.menu_title || '—' }} <span class="text-muted">({{ r.kitchen }})</span></p>
                            <p class="text-sm">চান: <strong>{{ r.wish }}</strong></p>
                        </div>
                        <CallButtons :phone="r.phone" :contact="r.contact" />
                    </div>
                    <p v-if="r.handled" class="mt-2 rounded-lg bg-leaf-soft px-3 py-2 text-sm">ব্যবস্থা হয়েছে<template v-if="r.handled_by"> ({{ r.handled_by }})</template><template v-if="r.handled_note">: {{ r.handled_note }}</template></p>
                    <form v-else class="mt-2 flex gap-2" @submit.prevent="handleRequest(r)">
                        <input v-model.trim="requestNotes[r.id]" class="field flex-1 text-base" maxlength="300" placeholder="কী ব্যবস্থা হলো, যেমন: সালমার মাছ-ভাত" aria-label="কী ব্যবস্থা হলো" />
                        <button type="submit" class="btn-primary w-auto shrink-0 px-4 text-sm" :disabled="busy">ব্যবস্থা হয়েছে</button>
                    </form>
                </div>
            </section>

            <!-- F38: what is waiting right now, meal by meal -->
            <div class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4">
                <p class="font-semibold">এখন: তুলতে {{ bn(pickupCount) }}টা বক্স · পৌঁছাতে {{ bn(onTheWay.length) }}টা<template v-if="asking.length"> · ফোন {{ bn(asking.length) }}টা</template></p>
                <p v-if="newCount" class="mt-1 text-sm font-semibold text-leaf">🆕 শেষবার দেখার পর নতুন {{ bn(newCount) }}টা বক্স</p>
                <div v-if="slotChips.length > 1" class="-mx-1 mt-3 flex flex-wrap gap-2" role="group" aria-label="বেলা">
                    <button
                        v-for="c in slotChips"
                        :key="c.value"
                        type="button"
                        class="min-h-10 rounded-full border px-4 text-sm font-semibold"
                        :class="slotFilter === c.value ? 'border-leaf bg-leaf text-white' : 'border-rule bg-plate text-ink'"
                        :aria-pressed="slotFilter === c.value"
                        @click="slotFilter = c.value"
                    >{{ c.label }} ({{ bn(c.count) }})</button>
                </div>
                <p class="mt-2 text-xs text-muted">তালিকা প্রতি মিনিটে নিজে হালনাগাদ হয় · শেষ {{ loadedAt ? clockText(loadedAt) : '' }}</p>
            </div>

            <!-- Cooks who have not posted yet -->
            <div v-if="day.waiting.length" class="mt-4 rounded-[var(--radius-plate)] bg-turmeric-soft p-4">
                <p class="font-semibold">এখনো পোস্ট আসেনি</p>
                <div v-for="g in waitingGroups" :key="g.key" class="mt-2 border-t border-turmeric/40 pt-2 text-sm first-of-type:border-0">
                    <div class="flex items-start justify-between gap-3">
                        <p>
                            <span class="font-semibold">{{ g.meal_slot_label }} · <RouterLink :to="{ name: 'shahidar-kitchen', params: { id: g.kitchen_id } }" class="underline decoration-rule underline-offset-4">{{ g.kitchen }}</RouterLink></span>
                            <span class="block text-muted">{{ g.customers.join(', ') }} · {{ bn(g.plates) }} প্লেট লাগবে</span>
                        </p>
                        <CallButtons :phone="g.kitchen_phone" :contact="g.kitchen_contact" />
                    </div>
                    <!-- F43: the cook told you on the phone: post it for her -->
                    <form v-if="posting?.key === g.key" class="mt-2 space-y-2 rounded-xl bg-plate p-3" @submit.prevent="postFor(g)">
                        <input v-model="posting.title" class="field text-base" maxlength="100" placeholder="কী রান্না, যেমন: ভাত, মাছের ঝোল, ডাল" />
                        <div class="grid grid-cols-3 gap-2">
                            <label class="text-xs text-muted">দাম (৳)<input v-model.number="posting.price_taka" class="field text-base" type="number" inputmode="numeric" min="20" max="2000" /></label>
                            <label class="text-xs text-muted">প্লেট<input v-model.number="posting.plates_total" class="field text-base" type="number" inputmode="numeric" min="1" max="20" /></label>
                            <label class="text-xs text-muted">কতক্ষণ<select v-model.number="posting.available_hours" class="field text-base"><option v-for="h in 6" :key="h" :value="h">{{ bn(h) }} ঘণ্টা</option></select></label>
                        </div>
                        <label class="flex items-center gap-2 text-sm">
                            <span class="rounded-lg border border-rule px-3 py-1.5 font-semibold text-leaf">📷 ছবি দিন</span>
                            <span class="text-xs text-muted">{{ posting.images.length ? `${bn(posting.images.length)}টা ছবি বাছা হয়েছে` : 'ইচ্ছা হলে; না দিলে গৃহিণীর আগের ছবি' }}</span>
                            <input type="file" accept="image/*" multiple class="sr-only" @change="posting.images = [...$event.target.files].slice(0, 4)" />
                        </label>
                        <p v-if="posting.preview" class="rounded-lg bg-leaf-soft px-3 py-2 text-xs" role="status">{{ posting.preview }}</p>
                        <CookShare :price-taka="posting.price_taka" :fees="posting.fees" :for-cook="false" />
                        <p v-if="posting.error" class="error-text" role="alert">{{ posting.error }}</p>
                        <div class="flex gap-2">
                            <button type="submit" class="btn-primary w-auto px-5" :disabled="busy">{{ busy ? 'পোস্ট হচ্ছে…' : 'পোস্ট দিন' }}</button>
                            <button type="button" class="btn-quiet w-auto" @click="posting = null">থাক</button>
                        </div>
                    </form>
                    <button v-else type="button" class="mt-1 font-semibold text-leaf" @click="startPost(g)">+ গৃহিণীর হয়ে পোস্ট দিন</button>
                </div>
            </div>

            <!-- F44: today's posts from my cooks and where the plates went -->
            <div v-if="day.posts?.length" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4">
                <p class="font-semibold">আজকের পোস্ট</p>
                <div v-for="p in day.posts" :key="p.id" class="mt-3 border-t border-rule pt-3 text-sm first-of-type:border-0">
                    <p><span class="font-semibold">{{ p.meal_slot_label }} · <RouterLink :to="{ name: 'shahidar-kitchen', params: { id: p.kitchen_id } }" class="underline decoration-rule underline-offset-4">{{ p.kitchen }}</RouterLink></span> · {{ p.title }}</p>
                    <p class="text-xs text-muted">
                        {{ clockText(p.published_at) }}-এ পোস্ট · {{ p.source_label }}<template v-if="p.posted_by"> ({{ p.posted_by }})</template>
                        <template v-if="p.mine"> · আপনার {{ bn(p.mine) }}টা বক্স</template>
                    </p>
                    <PlateSplitBar class="mt-2" :split="p.split" />
                    <details v-if="p.people.length" class="mt-1">
                        <summary class="cursor-pointer text-xs font-semibold text-leaf">কারা পেয়েছেন ({{ bn(p.people.length) }})</summary>
                        <ul class="mt-1 space-y-0.5 text-xs">
                            <li v-for="x in p.people" :key="x.code">বক্স {{ x.code }} · {{ x.name }} · {{ x.kind }} · {{ bn(x.plates) }} প্লেট · {{ x.status }}<template v-if="x.shahidar"> · {{ x.shahidar }}</template></li>
                        </ul>
                    </details>
                </div>
            </div>

            <!-- F30: price above the customer's limit: call and ask -->
            <div v-if="asking.length" class="mt-4 rounded-[var(--radius-plate)] border-2 border-turmeric bg-plate p-4">
                <p class="font-semibold">ফোন করুন: আজ দাম বেশি</p>
                <div v-for="o in asking" :key="o.id" class="mt-3 border-t border-rule pt-3 first:border-0 first:pt-0">
                    <div class="flex items-start justify-between gap-3">
                        <p>
                            <span class="font-semibold">{{ o.customer.name }}</span> · {{ o.meal_slot_label }} · {{ o.kitchen.name }}
                            <span class="block text-sm text-muted">প্লেট {{ taka(o.price_paisa) }}, সীমা {{ taka(o.max_price_paisa) }} · {{ clockText(o.ask_until) }} পর্যন্ত</span>
                        </p>
                        <CallButtons :phone="o.customer.phone" :contact="o.customer.contact" />
                    </div>
                    <div class="mt-2 flex gap-4 text-sm">
                        <button type="button" class="font-semibold text-leaf" :disabled="busy" @click="act(o, 'accept')">নেবেন</button>
                        <button type="button" class="font-semibold text-chili" :disabled="busy" @click="act(o, 'skip', { reason: 'দাম বেশি, নেবেন না' })">নেবেন না</button>
                    </div>
                </div>
            </div>

            <!-- F68: office drops — a cook's boxes picked up together, the office takes them all at once -->
            <OfficeDropCard v-for="d in day.office_drops || []" :key="`drop-${d.id}`" :drop="d" @updated="onDrop" @notice="notice = $event" />

            <!-- Pickups, cook by cook -->
            <h2 class="mt-6 text-lg font-semibold">পিকআপ</h2>
            <p v-if="!pickups.length" class="mt-1 text-muted">এখন তোলার মতো কিছু নেই।</p>
            <div v-for="g in pickups" :key="g.key" class="mt-3 rounded-[var(--radius-plate)] bg-plate p-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="font-semibold"><span class="text-leaf">{{ g.orders[0].meal_slot_label }}</span> · <RouterLink :to="{ name: 'shahidar-kitchen', params: { id: g.kitchen.id } }" class="underline decoration-rule underline-offset-4">{{ g.kitchen.name }}</RouterLink></p>
                        <p class="text-sm text-muted">{{ g.kitchen.address }}</p>
                        <a v-if="g.kitchen.map_url" :href="g.kitchen.map_url" target="_blank" rel="noopener" class="text-sm font-semibold text-leaf"><span aria-hidden="true">🗺️</span> ম্যাপে পথ</a>
                    </div>
                    <CallButtons :phone="g.kitchen.phone" :contact="g.kitchen.contact" />
                </div>
                <p v-if="g.ready" class="mt-2 rounded-lg bg-leaf-soft px-3 py-2 text-sm">
                    ✅ <strong>খাবার রেডি</strong> · {{ clockText(g.ready.ready_at) }}<template v-if="g.ready.ready_note"> · “{{ g.ready.ready_note }}”</template>
                </p>
                <p v-else class="mt-2 text-sm text-muted">গৃহিণী এখনো "রেডি" জানাননি।</p>
                <ul class="mt-2 divide-y divide-rule">
                    <li v-for="o in g.orders" :key="o.id" class="flex items-center justify-between gap-3 py-2">
                        <span>
                            <span class="font-semibold">বক্স {{ o.code }}</span>
                            <span v-if="isNew(o)" class="ml-1 rounded-full bg-leaf px-2 text-xs text-white">নতুন</span>
                            <span v-if="o.kind === 'oneoff'" class="ml-1 rounded-full bg-turmeric-soft px-2 text-xs">একবারের</span>
                            <span class="block text-sm text-muted">{{ o.meal_slot_label }} · {{ o.customer.name }} · {{ bn(o.plates) }} প্লেট</span>
                        </span>
                        <span class="flex shrink-0 flex-col items-end gap-1">
                            <button type="button" class="btn-primary min-h-10 w-auto px-4" :disabled="busy" @click="startPickup(o)">পিকআপ</button>
                            <button type="button" class="text-xs text-muted underline" :disabled="busy" @click="skip(o)">আজ লাগবে না</button>
                        </span>
                    </li>
                </ul>
            </div>

            <!-- Deliveries -->
            <h2 class="mt-8 text-lg font-semibold">ডেলিভারি</h2>
            <p v-if="!onTheWay.length" class="mt-1 text-muted">পিকআপ করা বক্স এখানে আসবে।</p>
            <div v-for="o in onTheWay" :key="o.id" class="mt-3 rounded-[var(--radius-plate)] border-2 border-leaf bg-plate p-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="font-semibold">বক্স {{ o.code }} · {{ o.customer.name }}<span v-if="o.kind === 'oneoff'" class="ml-1 rounded-full bg-turmeric-soft px-2 text-xs font-normal">একবারের</span></p>
                        <p class="text-sm text-muted">{{ o.customer.address }}</p>
                        <a v-if="o.customer.map_url" :href="o.customer.map_url" target="_blank" rel="noopener" class="text-sm font-semibold text-leaf"><span aria-hidden="true">🗺️</span> ম্যাপে পথ</a>
                        <p v-if="o.customer.note" class="text-sm">{{ o.customer.note }}</p>
                        <p class="mt-1 text-sm">
                            {{ bn(o.plates) }} প্লেট ·
                            <template v-if="o.pays_by_bill"><strong>বিলে যোগ হবে — টাকা নেবেন না</strong></template>
                            <template v-else>নেবেন <strong><PriceTag :total="o.total_paisa" :full="o.full_paisa" :off="o.offer_paisa" inline /></strong></template>
                            <template v-if="o.sticker"> · স্টিকার {{ o.sticker }}</template><template v-if="o.spot"> · <strong>{{ o.spot }}</strong></template>
                        </p>
                    </div>
                    <CallButtons :phone="o.customer.phone" :contact="o.customer.contact" />
                </div>

                <div v-if="handing === o.id && o.sticker" class="mt-3">
                    <!-- F67: scan this box's own sticker; another box's sticker is caught here -->
                    <button type="button" class="btn-primary" :disabled="busy" @click="openDoorScan(o)"><span aria-hidden="true" class="mr-1">📷</span>বক্সের স্টিকার স্ক্যান করে দিন</button>
                    <p class="mt-1 text-xs text-muted">ভুল বক্স হলে এখানেই ধরা পড়বে। অথবা নিচে গ্রাহকের কোড দিন।</p>
                </div>
                <p v-if="handing === o.id && scanAlert" class="mt-3 rounded-xl border-2 border-chili bg-chili/10 p-3 font-semibold text-chili" role="alert">{{ scanAlert }}</p>
                <form v-if="handing === o.id" class="mt-3" @submit.prevent="deliver(o, code)">
                    <label :for="`code-${o.id}`" class="mb-1 block text-sm font-semibold">গ্রাহকের SMS-এর ৪ অঙ্কের কোড</label>
                    <div class="flex gap-2">
                        <input :id="`code-${o.id}`" v-model="code" class="field flex-1" inputmode="numeric" maxlength="4" autocomplete="one-time-code" />
                        <button type="submit" class="btn-primary w-auto px-5" :disabled="busy || code.length !== 4">দিয়েছি</button>
                    </div>
                    <!-- A wrong code is said right here, in red: at the door, the top of the page is out of sight -->
                    <p v-if="cardError && cardError.id === o.id" class="mt-2 rounded-xl border-2 border-chili bg-chili/10 p-3 font-semibold text-chili" role="alert">{{ cardError.text }}</p>
                    <label v-if="!o.pays_by_bill" class="mt-2 flex items-center gap-2 text-sm">
                        <input v-model="cash" type="checkbox" class="size-5 accent-leaf" />
                        {{ taka(o.total_paisa) }} নগদ পেয়েছি
                    </label>
                    <div class="mt-2 flex flex-wrap gap-x-4 text-sm">
                        <button type="button" class="font-semibold text-leaf" :disabled="busy" @click="deliver(o, '')">কোড ছাড়া দিয়েছি</button>
                        <button type="button" class="font-semibold text-chili" :disabled="busy" @click="fail(o)">পৌঁছানো যায়নি</button>
                    </div>
                    <p class="mt-1 text-xs text-muted">গ্রাহক নিজে বক্সের স্টিকার স্ক্যান করলেও চলবে।</p>
                </form>
                <button v-else type="button" class="btn-primary mt-3" @click="openHand(o)">হাতে দিচ্ছি</button>
            </div>

            <!-- Done -->
            <details v-if="finished.length" class="mt-8">
                <summary class="cursor-pointer font-semibold">শেষ হয়েছে ({{ bn(finished.length) }})</summary>
                <ul class="mt-2 divide-y divide-rule rounded-[var(--radius-plate)] bg-plate px-4">
                    <li v-for="o in finished" :key="o.id" class="py-2 text-sm">
                        বক্স {{ o.code }} · {{ o.customer.name }} · {{ o.status_label }}<template v-if="o.cancel_reason"> ({{ o.cancel_reason }})</template>
                        <template v-if="o.status === 'delivered' && o.pays_by_bill">
                            <span class="text-muted"> · বিলে যোগ হবে</span>
                        </template>
                        <template v-else-if="o.status === 'delivered'">
                            <span v-if="o.paid" class="text-muted"> · টাকা পেয়েছি</span>
                            <button v-else type="button" class="ml-1 font-semibold text-leaf" :disabled="busy" @click="act(o, 'paid')">{{ taka(o.total_paisa) }} পেয়েছি</button>
                        </template>
                    </li>
                </ul>
            </details>
        </template>

        <StickerScanner v-if="scanning" allow-skip @close="scanning = null" @found="finishPickup" />
        <StickerScanner v-if="doorScan" title="এই বক্সের স্টিকার স্ক্যান করুন" @close="doorScan = null" @found="finishDoorScan" />
        <StickerScanner v-if="finding" title="কোন বক্স? স্টিকার স্ক্যান করুন" @close="finding = false" @found="finishFind" />

        <!-- F67: the scanned box, handed over from here -->
        <div v-if="found" class="fixed inset-0 z-40 flex items-end justify-center bg-ink/50 p-3" role="dialog" aria-modal="true" aria-labelledby="found-title" @click.self="closeFound">
            <div class="w-full max-w-lg rounded-[var(--radius-plate)] bg-plate p-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-sm text-muted">স্টিকার {{ found.sticker }} · {{ found.meal_slot_label }}</p>
                        <h2 id="found-title" class="text-lg font-semibold">বক্স {{ found.code }} · {{ found.customer.name }}</h2>
                        <p class="text-sm">{{ found.customer.address }}</p>
                        <p v-if="found.customer.note" class="text-sm text-muted">{{ found.customer.note }}</p>
                        <p class="mt-1 text-sm">
                            {{ bn(found.plates) }} প্লেট · {{ found.kitchen.name }} ·
                            <template v-if="found.pays_by_bill"><strong>বিলে যোগ হবে — টাকা নেবেন না</strong></template>
                            <template v-else>নেবেন <strong><PriceTag :total="found.total_paisa" :full="found.full_paisa" :off="found.offer_paisa" inline /></strong></template>
                        </p>
                    </div>
                    <CallButtons :phone="found.customer.phone" :contact="found.customer.contact" />
                </div>
                <p v-if="scanAlert" class="mt-3 rounded-xl border-2 border-chili bg-chili/10 p-3 font-semibold text-chili" role="alert">{{ scanAlert }}</p>
                <template v-if="found.status === 'picked_up'">
                    <label v-if="!found.pays_by_bill" class="mt-3 flex items-center gap-2 text-sm">
                        <input v-model="cash" type="checkbox" class="size-5 accent-leaf" />
                        {{ taka(found.total_paisa) }} নগদ পেয়েছি
                    </label>
                    <button type="button" class="btn-primary mt-3" :disabled="busy" @click="deliverScanned(found, foundSticker)">দিয়েছি</button>
                </template>
                <p v-else class="mt-3 rounded-lg bg-steel px-3 py-2 text-sm">{{ found.status === 'booked' ? 'এই বক্স এখনো পিকআপ হয়নি।' : found.status_label }}</p>
                <button type="button" class="btn-quiet mt-2 w-full" @click="closeFound">বন্ধ</button>
            </div>
        </div>
    </section>
</template>

<script setup>
import PriceTag from '@/components/PriceTag.vue';
import { ask } from '@/lib/ask';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CookShare from '@/components/CookShare.vue';
import CallButtons from '@/components/CallButtons.vue';
import ShahidarGuestMeals from '@/components/ShahidarGuestMeals.vue';
import ShahidarMoneyCard from '@/components/ShahidarMoneyCard.vue';
import BoxLabelPrint from '@/components/BoxLabelPrint.vue';
import OfficeDropCard from '@/components/OfficeDropCard.vue';
import PlateSplitBar from '@/components/PlateSplitBar.vue';
import PushToggle from '@/components/PushToggle.vue';
import StickerScanner from '@/components/StickerScanner.vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { clockText, taka } from '@/lib/format';

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const day = ref({ orders: [], waiting: [], date: '' });
const posting = ref(null); // F43: a post being made for a cook

// One row per cook and meal, with the customers waiting on it.
const waitingGroups = computed(() => {
    const groups = new Map();
    for (const w of day.value.waiting) {
        const key = `${w.kitchen_id}-${w.meal_slot}`;
        if (!groups.has(key)) groups.set(key, { ...w, key, customers: [], plates: 0 });
        const g = groups.get(key);
        g.customers.push(w.customer);
        g.plates += w.plates;
    }
    return [...groups.values()];
});

function startPost(g) {
    posting.value = { key: g.key, kitchen_id: g.kitchen_id, meal_slot: g.meal_slot, title: '', price_taka: 120, plates_total: g.plates, available_hours: 3, images: [], error: '', preview: '', fees: null };
}

// F44: as the numbers change, show where the plates will go.
let previewTimer = null;
watch(() => posting.value && [posting.value.plates_total, posting.value.price_taka], () => {
    clearTimeout(previewTimer);
    const p = posting.value;
    if (!p) return;
    previewTimer = setTimeout(async () => {
        try {
            const { data } = await api.get(`/shahidar/kitchens/${p.kitchen_id}/preview`, { params: { meal_slot: p.meal_slot, plates: p.plates_total || 0, price_taka: p.price_taka || undefined } });
            if (posting.value === p) {
                p.preview = data.data.line;
                p.fees = data.data.fees ?? null;
            }
        } catch {
            /* the preview is a hint only */
        }
    }, 300);
}, { immediate: false });

async function postFor(g) {
    busy.value = true;
    posting.value.error = '';
    const form = new FormData();
    for (const k of ['title', 'price_taka', 'plates_total', 'available_hours']) form.append(k, posting.value[k] ?? '');
    form.append('meal_slot', g.meal_slot);
    for (const f of posting.value.images) form.append('images[]', f);
    try {
        const { data } = await api.post(`/shahidar/kitchens/${g.kitchen_id}/posts`, form);
        notice.value = data.message;
        posting.value = null;
        await load();
    } catch (e) {
        posting.value.error = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
const scanning = ref(null); // order being picked up
const handing = ref(null); // order id being handed over
const code = ref('');
// Nothing is marked paid unless he ticks it (taking cash is a deliberate act).
const cash = ref(false);
const cardError = ref(null); // { id, text }: an error shown inside that box's card

const dateLabel = computed(() => day.value.date
    ? new Intl.DateTimeFormat('bn-BD', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(`${day.value.date}T00:00:00Z`))
    : '');

// F38: meal filter, newest boxes, cook's "ready".
const SLOT_ORDER = ['breakfast', 'lunch', 'snack', 'dinner'];
const slotFilter = ref('all');
const active = computed(() => day.value.orders.filter((o) => ['asking', 'booked', 'picked_up'].includes(o.status)));
const slotChips = computed(() => {
    const chips = [{ value: 'all', label: 'সব', count: active.value.length }];
    for (const s of SLOT_ORDER) {
        const list = active.value.filter((o) => o.meal_slot === s);
        if (list.length) chips.push({ value: s, label: list[0].meal_slot_label, count: list.length });
    }
    return chips;
});
const inSlot = (o) => slotFilter.value === 'all' || o.meal_slot === slotFilter.value;

const SEEN_KEY = 'dawat.shahidar.seenAt';
const seenBefore = ref(null);
function isNew(o) {
    return Boolean(seenBefore.value && o.created_at && new Date(o.created_at) > new Date(seenBefore.value));
}
const newCount = computed(() => active.value.filter(isNew).length);

// F68: an office's boxes are handled together in its drop card, not one by one.
const ownOrders = computed(() => day.value.orders.filter((o) => !o.office_drop_id));
const pickups = computed(() => {
    const groups = new Map();
    const booked = ownOrders.value.filter((x) => x.status === 'booked' && inSlot(x))
        .sort((a, b) => SLOT_ORDER.indexOf(a.meal_slot) - SLOT_ORDER.indexOf(b.meal_slot));
    for (const o of booked) {
        const key = `${o.meal_slot}-${o.kitchen.id}`;
        if (!groups.has(key)) groups.set(key, { key, kitchen: o.kitchen, orders: [], ready: null });
        const g = groups.get(key);
        g.orders.push(o);
        if (o.ready_at && (!g.ready || o.ready_at > g.ready.ready_at)) g.ready = o;
    }
    // Ready kitchens first: that food is waiting.
    return [...groups.values()].sort((a, b) => Number(Boolean(b.ready)) - Number(Boolean(a.ready)));
});
const pickupCount = computed(() => ownOrders.value.filter((o) => o.status === 'booked' && inSlot(o)).length);
const onTheWay = computed(() => ownOrders.value.filter((o) => o.status === 'picked_up' && inSlot(o)));
const asking = computed(() => day.value.orders.filter((o) => o.status === 'asking' && inSlot(o)));
const finished = computed(() => ownOrders.value.filter((o) => !['asking', 'booked', 'picked_up'].includes(o.status)));

const loadedAt = ref(null);
let timer = null;

async function load() {
    try {
        const { data } = await api.get('/shahidar/today');
        day.value = data.data;
        loadedAt.value = new Date().toISOString();
        error.value = '';
    } catch (e) {
        if (!day.value.date) error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

function refreshIfVisible() {
    // Don't redraw while the shahidar is typing a delivery code or scanning.
    if (document.visibilityState === 'visible' && !handing.value && !scanning.value && !busy.value) load();
}

onMounted(async () => {
    try {
        seenBefore.value = localStorage.getItem(SEEN_KEY);
    } catch {
        seenBefore.value = null;
    }
    await load();
    try {
        localStorage.setItem(SEEN_KEY, new Date().toISOString());
    } catch {
        // private mode: no "new" badges next time
    }
    timer = setInterval(refreshIfVisible, 60_000);
    document.addEventListener('visibilitychange', refreshIfVisible);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', refreshIfVisible);
});

// F79: the boxes now carry their sticker codes
async function onPrinted(message) {
    notice.value = message;
    try {
        const { data: fresh } = await api.get('/shahidar/today');
        day.value.orders = fresh.data.orders;
        // F182: a trip handed to another rider leaves this list.
        if (!data.data) day.value.office_drops = fresh.data.office_drops;
        day.value.office_drops = fresh.data.office_drops;
    } catch {
        /* the next refresh brings them */
    }
}

// F68
async function onDrop(data) {
    notice.value = data.message;
    const i = (day.value.office_drops || []).findIndex((d) => d.id === data.data?.id);
    if (i >= 0) day.value.office_drops.splice(i, 1, data.data);
    refreshCash();
    // The drop's boxes changed status in the plain list too.
    try {
        const { data: fresh } = await api.get('/shahidar/today');
        day.value.orders = fresh.data.orders;
        // F182: a trip handed to another rider leaves this list.
        if (!data.data) day.value.office_drops = fresh.data.office_drops;
    } catch {
        /* the next refresh brings them */
    }
}

// F64
function onGuest(data) {
    day.value.guest_meals = data.data;
    notice.value = data.message;
}

// F61
const requestNotes = ref({});
async function handleRequest(r) {
    busy.value = true;
    try {
        const { data } = await api.post(`/shahidar/meal-choices/${r.id}/handled`, { note: requestNotes.value[r.id] || null });
        notice.value = data.message;
        const fresh = await api.get('/shahidar/today');
        day.value.meal_requests = fresh.data.data.meal_requests;
    } catch (e) {
        notice.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

async function refreshCash() {
    try {
        const { data } = await api.get('/shahidar/today');
        day.value.cash_held_paisa = data.data.cash_held_paisa;
        day.value.money = data.data.money;
    } catch {
        // the list still works without the total
    }
}

async function act(order, path, body = {}) {
    busy.value = true;
    notice.value = '';
    cardError.value = null;
    try {
        const { data } = await api.post(`/shahidar/orders/${order.id}/${path}`, body);
        const i = day.value.orders.findIndex((o) => o.id === order.id);
        if (i >= 0) day.value.orders.splice(i, 1, data.data);
        notice.value = `বক্স ${order.code}: ${data.message}`;
        if (path === 'paid') refreshCash();
        return true;
    } catch (e) {
        if (handing.value === order.id) {
            // At the door: in the card itself, in red, with a buzz.
            cardError.value = { id: order.id, text: errorMessage(e) };
            if (navigator.vibrate) navigator.vibrate([120, 60, 120]);
        } else {
            notice.value = `বক্স ${order.code}: ${errorMessage(e)}`;
        }
        return false;
    } finally {
        busy.value = false;
    }
}

function startPickup(order) {
    scanning.value = order;
}

async function finishPickup(sticker) {
    const order = scanning.value;
    scanning.value = null;
    await act(order, 'pickup', { sticker: sticker || null });
}

function openHand(order) {
    handing.value = order.id;
    code.value = '';
    cash.value = false;
    cardError.value = null;
    scanAlert.value = '';
}

// F67: scanning at the door
const doorScan = ref(null); // order being handed over by scanning its sticker
const finding = ref(false);
const found = ref(null); // a box found by its sticker
const foundSticker = ref('');
const scanAlert = ref(''); // a wrong box, in red

function buzz() {
    try {
        navigator.vibrate?.([200, 100, 200]);
    } catch {
        /* no vibration */
    }
}

function openDoorScan(order) {
    scanAlert.value = '';
    doorScan.value = order;
}

async function finishDoorScan(sticker) {
    const order = doorScan.value;
    doorScan.value = null;
    await deliverScanned(order, sticker);
}

/** Hands a box over with its own sticker; a wrong box comes back as a red alert. */
async function deliverScanned(order, sticker) {
    busy.value = true;
    scanAlert.value = '';
    try {
        const { data } = await api.post(`/shahidar/orders/${order.id}/deliver`, { sticker, cash_received: cash.value });
        const i = day.value.orders.findIndex((o) => o.id === order.id);
        if (i >= 0) day.value.orders.splice(i, 1, data.data);
        notice.value = `বক্স ${order.code}: ${data.message}`;
        handing.value = null;
        found.value = null;
        refreshCash();
    } catch (e) {
        scanAlert.value = errorMessage(e);
        buzz();
    } finally {
        busy.value = false;
    }
}

function openFind() {
    scanAlert.value = '';
    finding.value = true;
}

async function finishFind(sticker) {
    finding.value = false;
    if (!sticker) return;
    busy.value = true;
    try {
        const { data } = await api.get(`/shahidar/stickers/${encodeURIComponent(sticker)}`);
        found.value = data.data;
        foundSticker.value = sticker;
        cash.value = true;
        scanAlert.value = '';
    } catch (e) {
        notice.value = errorMessage(e);
        buzz();
    } finally {
        busy.value = false;
    }
}

function closeFound() {
    found.value = null;
    scanAlert.value = '';
}

async function deliver(order, c) {
    if (!c && !(await ask('কোড ছাড়া "দিয়েছি" দিলে দাওয়াত টিম পরে যাচাই করবে। ঠিক আছে?', { danger: true }))) return;
    if (await act(order, 'deliver', { ...(c ? { code: c } : {}), cash_received: cash.value })) {
        handing.value = null;
        refreshCash();
    }
}

async function fail(order) {
    const reason = window.prompt('কী হয়েছিল? (যেমন: বাসায় কেউ নেই)');
    if (!reason) return;
    if (await act(order, 'fail', { reason })) handing.value = null;
}

async function skip(order) {
    if ((await ask(`বক্স ${order.code}: গ্রাহক আজ নেবেন না? প্লেট ফিডে ফিরে যাবে।`, { danger: true }))) act(order, 'skip');
}
</script>
