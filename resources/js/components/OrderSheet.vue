<template>
    <!-- F29: "নিতে চাই" — book plates from this post -->
    <div class="fixed inset-0 z-40 flex items-end justify-center bg-ink/50" @click.self="$emit('close')">
        <form
            class="max-h-[92dvh] w-full max-w-lg overflow-y-auto rounded-t-[var(--radius-plate)] bg-plate p-5 pb-8"
            role="dialog"
            aria-modal="true"
            aria-labelledby="order-title"
            novalidate
            @submit.prevent="submit"
        >
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 id="order-title" class="text-lg font-semibold">{{ post.title }}</h2>
                    <p class="text-sm text-muted">{{ post.kitchen.name }} · প্লেট {{ taka(unit) }}</p>
                </div>
                <button type="button" class="btn-quiet -mr-4 min-h-10 w-auto" @click="$emit('close')">বন্ধ</button>
            </div>

            <template v-if="done">
                <p class="mt-4 rounded-xl bg-leaf-soft p-4" role="status">{{ done.message }}</p>
                <p class="mt-2 text-sm">বক্স {{ done.data.code }} · {{ bn(done.data.plates) }} প্লেট · <PriceTag :total="done.data.total_paisa" :full="done.data.full_paisa" :off="done.data.offer_paisa" inline /></p>
                <RouterLink to="/orders" class="btn-primary mt-4">আমার অর্ডার দেখুন</RouterLink>
            </template>

            <template v-else>
                <div class="mt-5">
                    <span id="o-plates" class="mb-1 block font-semibold">কয় প্লেট</span>
                    <div class="flex w-44 items-center rounded-xl border border-rule bg-plate" role="group" aria-labelledby="o-plates">
                        <button type="button" class="size-12 text-2xl text-leaf disabled:text-rule" :disabled="plates <= 1" aria-label="এক প্লেট কম" @click="plates--">−</button>
                        <output class="flex-1 text-center text-lg font-semibold" aria-live="polite">{{ bn(plates) }}</output>
                        <button type="button" class="size-12 text-2xl text-leaf disabled:text-rule" :disabled="plates >= post.order.max_plates" aria-label="এক প্লেট বেশি" @click="plates++">+</button>
                    </div>
                </div>

                <fieldset class="mt-5">
                    <legend class="mb-2 font-semibold">কীভাবে নেবেন</legend>
                    <div class="space-y-2">
                        <label v-if="post.order.delivery" class="flex cursor-pointer items-start gap-3 rounded-xl border p-3" :class="receive === 'delivery' ? 'border-leaf bg-leaf-soft' : 'border-rule'">
                            <input v-model="receive" type="radio" value="delivery" class="mt-1 size-5 accent-leaf" />
                            <span>
                                <span class="block font-semibold">এলাকা ম্যানেজার পৌঁছে দেবেন</span>
                                <span class="text-sm text-muted">প্লেট {{ taka(deliveredUnit) }}, বাসা বা অফিসে<template v-if="plates > 1"> ({{ bn(plates) }} প্লেট একসাথে নিলে)</template></span>
                            </span>
                        </label>
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-3" :class="receive === 'self' ? 'border-leaf bg-leaf-soft' : 'border-rule'">
                            <input v-model="receive" type="radio" value="self" class="mt-1 size-5 accent-leaf" />
                            <span>
                                <span class="block font-semibold">নিজে নেব</span>
                                <span class="text-sm text-muted">প্লেট {{ taka(post.order.pickup_price_paisa) }} · গৃহিণী ফোন করে জানাবেন কোথায় নিতে হবে</span>
                            </span>
                        </label>
                    </div>
                    <p v-if="!post.order.delivery" class="mt-2 text-sm text-muted">এই গৃহিণীর এলাকায় এখনো এলাকা ম্যানেজার নেই, তাই আপাতত শুধু নিজে নেওয়া যাবে। শিগগিরই পৌঁছে দেওয়াও চালু হবে।</p>
                    <p v-if="err('receive')" class="error-text">{{ err('receive') }}</p>
                </fieldset>

                <div v-if="receive === 'delivery'" class="mt-5">
                    <label for="o-address" class="mb-1 block font-semibold">কোথায় পৌঁছাবে</label>
                    <textarea id="o-address" v-model="address" class="field min-h-20" rows="2" maxlength="255" placeholder="বাসা, রোড, ফ্ল্যাট, চেনার মতো কিছু"></textarea>
                    <p v-if="err('address')" class="error-text">{{ err('address') }}</p>
                </div>

                <!-- The cook needs to know who is coming: asked once, when the account has no name -->
                <div v-if="needName" class="mt-4">
                    <label for="o-name" class="mb-1 block font-semibold">আপনার নাম</label>
                    <input id="o-name" v-model="name" class="field" maxlength="60" autocomplete="name" placeholder="গৃহিণী জানবেন কার জন্য রাখছেন" />
                    <p v-if="err('name')" class="error-text">{{ err('name') }}</p>
                </div>

                <div class="mt-4">
                    <label for="o-note" class="mb-1 block text-sm font-semibold">কিছু বলার থাকলে (ইচ্ছা হলে)</label>
                    <input id="o-note" v-model="note" class="field" maxlength="200" placeholder="যেমন: গেটে এসে ফোন দেবেন" />
                </div>

                <p class="mt-5 flex items-baseline justify-between border-t border-rule pt-4">
                    <span class="text-muted">মোট, খাবার হাতে পেয়ে দেবেন</span>
                    <span class="text-xl font-semibold">{{ taka(total) }}</span>
                </p>
                <p v-if="error" class="error-text mt-2" role="alert">{{ error }}</p>
                <button type="submit" class="btn-primary mt-4" :disabled="busy">{{ busy ? 'বুক হচ্ছে…' : 'বুক করুন' }}</button>
            </template>
        </form>
    </div>
</template>

<script setup>
import PriceTag from '@/components/PriceTag.vue';
import { computed, onMounted, ref } from 'vue';
import { api, errorMessage } from '@/lib/api';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';
import { useAuthStore } from '@/stores/auth';
import { useFeedStore } from '@/stores/feed';

const props = defineProps({ post: { type: Object, required: true } });
const emit = defineEmits(['close', 'ordered']);

const plates = ref(1);
const receive = ref(props.post.order.delivery ? 'delivery' : 'self');
const address = ref('');
const note = ref('');
const auth = useAuthStore();
const feed = useFeedStore();
const needName = !auth.user?.name;
const name = ref('');
const busy = ref(false);
const error = ref('');
const errors = ref({});
const done = ref(null);

// F121: one price per plate, delivery inside; picking up herself pays the cook's own price.
// F180: delivery is one trip for the box, shared by its plates (each share rounded up to a taka).
const deliveredUnit = computed(() => {
    const fare = props.post.order.trip_fare_paisa;
    if (fare == null) return props.post.price_paisa;
    return props.post.order.pickup_price_paisa + Math.ceil(fare / Math.max(1, plates.value) / 100) * 100;
});
const unit = computed(() => (receive.value === 'delivery' ? deliveredUnit.value : props.post.order.pickup_price_paisa));
const total = computed(() => unit.value * plates.value);

function err(key) {
    return errors.value[key]?.[0] ?? '';
}

onMounted(async () => {
    try {
        const { data } = await api.get('/orders');
        // Never overwrite what the buyer has already started typing.
        if (!address.value) address.value = data.last_address ?? '';
        if (!data.can_order) error.value = 'বারবার খাবার না নেওয়ায় "নিতে চাই" কিছুদিনের জন্য বন্ধ। দাওয়াত টিমের সাথে যোগাযোগ করুন।';
    } catch {
        // Prefill only.
    }
});

async function submit() {
    busy.value = true;
    error.value = '';
    errors.value = {};
    try {
        const { data } = await api.post(`/posts/${props.post.id}/orders`, {
            plates: plates.value,
            receive: receive.value,
            address: receive.value === 'delivery' ? address.value : null,
            note: note.value || null,
            // F180: where the buyer is, only to measure the delivery trip.
            ...(receive.value === 'delivery' && feed.position ? { lat: feed.position.lat, lng: feed.position.lng } : {}),
            ...(needName ? { name: name.value } : {}),
        });
        done.value = data;
        if (needName && auth.user) auth.user.name = name.value.trim();
        emit('ordered', plates.value);
    } catch (e) {
        errors.value = e.response?.data?.errors ?? {};
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
</script>
