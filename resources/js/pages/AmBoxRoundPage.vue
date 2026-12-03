<template>
    <section class="pt-2" aria-labelledby="br-title">
        <AmTabs />
        <RouterLink to="/shahidar/boxes" class="text-sm text-leaf underline">‹ বক্সের হিসাব</RouterLink>
        <h1 id="br-title" class="mt-1 font-serif text-xl font-bold">বক্স দেওয়ার রাউন্ড</h1>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="!r" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else>
            <p class="text-sm text-muted">
                মোট {{ bn(r.total) }}টা বক্স · দেওয়া হয়েছে {{ bn(r.given) }}টা · {{ bn(doneCount) }}/{{ bn(r.stops.length) }} বাসা
            </p>

            <!-- The next house -->
            <article v-if="next && !r.finished" class="mt-4 rounded-[var(--radius-plate)] border-2 border-leaf bg-plate p-4" aria-labelledby="next-h">
                <p class="text-sm font-semibold text-leaf">এখন যান · {{ bn(next.position) }} নম্বর</p>
                <h2 id="next-h" class="text-xl font-bold">{{ next.name }}</h2>
                <p class="text-sm text-muted">{{ next.owner }}<template v-if="next.address"> · {{ next.address }}</template></p>
                <a v-if="next.map_url" :href="next.map_url" target="_blank" rel="noopener" class="btn-primary mt-3 flex items-center justify-center gap-2">
                    <span aria-hidden="true">🗺️</span> ম্যাপে পথ দেখান
                </a>
                <p v-if="!next.has_pin" class="mt-1 text-xs text-muted">বাসার পিন নেই — ঠিকানা দিয়ে খোঁজা হবে।</p>
                <a :href="`tel:${next.phone}`" class="btn-quiet mt-2 w-full border-2 border-leaf font-semibold text-leaf-deep">📞 কল করুন</a>

                <form class="mt-4 border-t border-rule pt-3" @submit.prevent="give(next)">
                    <label :for="`give-${next.id}`" class="block text-sm font-semibold">কতটা বক্স দিলেন?</label>
                    <input :id="`give-${next.id}`" v-model.number="count" type="number" inputmode="numeric" min="0" max="500" class="field mt-1 text-2xl" />
                    <button type="submit" class="btn-primary mt-2" :disabled="busy || !(count >= 0)">✓ {{ bn(count || 0) }}টা বক্স দিয়েছি</button>
                    <button type="button" class="mt-2 w-full text-sm text-muted underline" :disabled="busy" @click="skip(next)">এবার দেওয়া হলো না, পরের জনের কাছে যাই</button>
                </form>
            </article>

            <!-- All done: back to where he started -->
            <article v-else class="mt-4 rounded-[var(--radius-plate)] bg-leaf p-5 text-white">
                <p class="text-lg font-bold">✅ সব বাসায় যাওয়া হয়েছে</p>
                <p class="text-sm opacity-90">মোট {{ bn(r.given) }}টা বক্স দিয়েছেন।</p>
                <a v-if="r.back_url" :href="r.back_url" target="_blank" rel="noopener" class="mt-3 block rounded-xl bg-white px-4 py-3 text-center font-semibold text-leaf-deep">🗺️ যেখান থেকে শুরু করেছিলেন, সেখানে ফেরার পথ</a>
                <RouterLink to="/shahidar/boxes" class="mt-2 block text-center text-sm underline">বক্সের হিসাবে ফিরে যান</RouterLink>
            </article>

            <!-- The whole list -->
            <h2 class="mt-6 font-semibold">সব বাসা</h2>
            <ol class="mt-2 space-y-2">
                <li v-for="s in r.stops" :key="s.id" class="flex items-start justify-between gap-3 rounded-xl bg-plate p-3" :class="s.done ? 'opacity-60' : s.id === r.next_id ? 'ring-2 ring-leaf' : ''">
                    <div>
                        <p class="font-semibold">{{ bn(s.position) }}. {{ s.name }} <span v-if="s.done" class="text-leaf">✓</span></p>
                        <p class="text-xs text-muted">
                            <template v-if="s.done">{{ s.given ? `${bn(s.given)}টা দিয়েছেন` : 'এবার দেওয়া হয়নি' }}</template>
                            <template v-else>{{ bn(s.boxes) }}টা দিতে হবে</template>
                        </p>
                    </div>
                    <a v-if="!s.done && s.map_url" :href="s.map_url" target="_blank" rel="noopener" class="shrink-0 text-sm font-semibold text-leaf">ম্যাপ</a>
                </li>
                <li v-if="r.back_url" class="rounded-xl border-2 border-dashed border-rule p-3 text-sm font-semibold">🏁 শেষে যেখান থেকে শুরু, সেখানে ফেরা</li>
            </ol>

            <button v-if="!r.finished" type="button" class="mt-6 w-full text-sm text-chili underline" @click="finish">রাউন্ড এখানেই শেষ করুন</button>
        </template>
    </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AmTabs from '@/components/AmTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';

const route = useRoute();
const r = ref(null);
const error = ref('');
const message = ref('');
const busy = ref(false);
const count = ref(0);

const next = computed(() => r.value?.stops.find((s) => s.id === r.value.next_id) ?? null);
const doneCount = computed(() => r.value?.stops.filter((s) => s.done).length ?? 0);
watch(next, (s) => (count.value = s?.boxes ?? 0), { immediate: true });

async function send(url, body = {}, okNote = true) {
    error.value = '';
    busy.value = true;
    try {
        const { data } = await api.post(url, body);
        r.value = data.data;
        if (okNote) message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

const give = (s) => send(`/shahidar/box-round/stops/${s.id}/give`, { boxes: count.value });
const skip = (s) => send(`/shahidar/box-round/stops/${s.id}/skip`);

async function finish() {
    if (!(await ask('বাকি বাসায় না গিয়ে রাউন্ড শেষ করবেন?', { yes: 'হ্যাঁ, শেষ', no: 'ফিরে যাই', danger: true }))) return;
    send(`/shahidar/box-rounds/${r.value.id}/finish`);
}

onMounted(async () => {
    try {
        r.value = (await api.get(`/shahidar/box-rounds/${route.params.id}`)).data.data;
    } catch (e) {
        error.value = errorMessage(e);
    }
});
</script>
