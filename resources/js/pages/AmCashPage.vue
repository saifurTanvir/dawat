<template>
    <section class="pt-2" aria-labelledby="amcash-title">
        <AmTabs />
        <h1 id="amcash-title" class="font-serif text-xl font-bold">হাতের টাকা</h1>
        <p class="text-sm text-muted">গ্রাহকের কাছ থেকে যা পেয়েছেন, আর {{ c?.head ? 'অপারেশন হেডকে' : 'দাওয়াতে' }} যা দেবেন।</p>

        <p v-if="message" class="mt-3 rounded-xl bg-leaf-soft p-3 text-sm" role="status">{{ message }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <p v-if="loading" class="mt-6 text-muted">লোড হচ্ছে…</p>

        <template v-else-if="c">
            <!-- The one number that matters (F186: it goes to the Operation Head, who confirms) -->
            <div class="mt-4 rounded-[var(--radius-plate)] bg-leaf p-5 text-white">
                <p class="text-sm opacity-90">{{ c.head ? `অপারেশন হেড ${c.head.name}-কে দেবেন` : 'দাওয়াতে জমা দেবেন' }}</p>
                <p class="font-serif text-3xl font-bold">{{ c.held_paisa < 0 ? '—' : taka(c.held_paisa) }}</p>
                <p v-if="c.held_paisa < 0" class="text-sm">দাওয়াত আপনাকে {{ taka(-c.held_paisa) }} দেবে।</p>
                <p v-if="c.paid_cooks_paisa" class="mt-1 text-sm opacity-90">পেয়েছেন {{ taka(c.collected_paisa) }} − গৃহিণীদের দিয়েছেন {{ taka(c.paid_cooks_paisa) }}</p>
                <p v-if="c.waiting_paisa" class="mt-2 rounded-lg bg-white/20 px-3 py-1.5 text-sm">{{ taka(c.waiting_paisa) }} দিয়েছেন — {{ c.head?.name }} "বুঝে পেয়েছি" চাপলে এখান থেকে কমবে।</p>
                <button v-if="c.head && c.not_given_paisa > 0" type="button" class="mt-3 w-full rounded-xl bg-white px-4 py-3 font-bold text-leaf-deep" :disabled="busy === 'give'" @click="give">
                    ✔ {{ c.head.name }}-কে {{ taka(c.not_given_paisa) }} দিলাম
                </button>
            </div>

            <!-- F186: what he gave the Operation Head -->
            <section v-if="c.given?.length" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4" aria-labelledby="given-h">
                <h2 id="given-h" class="font-semibold">অপারেশন হেডকে দেওয়া টাকা</h2>
                <ul class="mt-2 divide-y divide-rule text-sm">
                    <li v-for="h in c.given" :key="h.id" class="flex justify-between gap-3 py-2">
                        <span>{{ h.day }} · {{ h.to }} <span class="text-muted">· {{ h.state }}</span></span>
                        <strong class="shrink-0">{{ taka(h.amount_paisa) }}</strong>
                    </li>
                </ul>
            </section>

            <!-- Cooks to pay at their door -->
            <section v-if="c.cooks_due.length" class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4" aria-labelledby="due-h">
                <h2 id="due-h" class="font-semibold">গৃহিণীদের দিতে হবে</h2>
                <ul class="mt-2 divide-y divide-rule">
                    <li v-for="k in c.cooks_due" :key="k.kitchen_id" class="py-3">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <p class="font-semibold">{{ k.name }}</p>
                                <p class="text-xs text-muted">{{ bn(k.orders) }}টা বক্স · {{ k.pay_label }}<span v-if="k.pay_today" class="font-semibold text-leaf-deep"> · আজ দেওয়ার দিন</span></p>
                            </div>
                            <p class="shrink-0 text-lg font-bold">{{ taka(k.due_paisa) }}</p>
                        </div>
                        <button type="button" class="btn-quiet mt-2 w-full border-2 border-leaf font-semibold text-leaf-deep" :disabled="busy === k.kitchen_id" @click="payCook(k)">
                            ✔ টাকা দিয়েছি
                        </button>
                    </li>
                </ul>
            </section>

            <!-- Where the money came from -->
            <details class="mt-4 rounded-[var(--radius-plate)] bg-plate p-4" :open="c.collected.length <= 5">
                <summary class="cursor-pointer font-semibold">গ্রাহকের কাছ থেকে পেয়েছেন ({{ bn(c.collected.length) }}টা)</summary>
                <p v-if="!c.collected.length" class="mt-2 text-sm text-muted">জমা দেওয়ার পর থেকে কোনো টাকা পাননি।</p>
                <ul class="mt-2 divide-y divide-rule text-sm">
                    <li v-for="r in c.collected" :key="r.order_id" class="flex justify-between gap-3 py-2">
                        <span>{{ r.customer }} <span class="text-muted">· {{ r.day }}, {{ r.meal }}</span></span>
                        <span class="shrink-0 font-semibold"><PriceTag :total="r.amount_paisa" :full="r.full_paisa" :off="r.offer_paisa" /></span>
                    </li>
                </ul>
            </details>

            <details v-if="c.paid_cooks.length" class="mt-3 rounded-[var(--radius-plate)] bg-plate p-4">
                <summary class="cursor-pointer font-semibold">গৃহিণীদের দিয়েছেন ({{ bn(c.paid_cooks.length) }})</summary>
                <ul class="mt-2 divide-y divide-rule text-sm">
                    <li v-for="p in c.paid_cooks" :key="p.id" class="flex justify-between gap-3 py-2">
                        <span>{{ p.kitchen }} <span class="text-muted">· {{ p.day }} · {{ p.confirmed ? 'গৃহিণী নিশ্চিত করেছেন' : 'গৃহিণীর নিশ্চিত বাকি' }}</span></span>
                        <span class="shrink-0 font-semibold">{{ taka(p.amount_paisa) }}</span>
                    </li>
                </ul>
            </details>

            <!-- Handed over to Dawat -->
            <section class="mt-6" aria-labelledby="ho-h">
                <h2 id="ho-h" class="font-semibold">দাওয়াতে জমা দেওয়া টাকা</h2>
                <p class="text-sm text-muted">দাওয়াত টিম "টাকা বুঝে পেয়েছি" লিখলে এখানে আসে।</p>
                <p v-if="!c.handovers.length" class="mt-2 rounded-[var(--radius-plate)] bg-plate p-4 text-sm text-muted">এখনো জমা দেওয়া হয়নি।</p>
                <details v-for="(m, i) in c.handovers" :key="m.month" class="mt-2 rounded-[var(--radius-plate)] bg-plate p-4" :open="i === 0">
                    <summary class="flex cursor-pointer justify-between font-semibold"><span>{{ m.label }}</span><span>{{ taka(m.total_paisa) }}</span></summary>
                    <ul class="mt-2 divide-y divide-rule text-sm">
                        <li v-for="h in m.rows" :key="h.id" class="py-2">
                            <p class="flex justify-between gap-3"><span>{{ h.day }}</span><strong>{{ taka(h.amount_paisa) }}</strong></p>
                            <p class="text-xs text-muted">{{ bn(h.boxes) }}টা বক্সে পেয়েছিলেন {{ taka(h.collected_paisa) }}<template v-if="h.cooks_paisa">, গৃহিণীদের দিয়েছিলেন {{ taka(h.cooks_paisa) }}</template></p>
                        </li>
                    </ul>
                </details>
            </section>
        </template>
    </section>
</template>

<script setup>
import PriceTag from '@/components/PriceTag.vue';
import { onMounted, ref } from 'vue';
import AmTabs from '@/components/AmTabs.vue';
import { api, errorMessage } from '@/lib/api';
import { ask } from '@/lib/ask';
import { bn } from '@/lib/bn';
import { taka } from '@/lib/format';

const loading = ref(true);
const c = ref(null);
const error = ref('');
const message = ref('');
const busy = ref(null);

async function load() {
    c.value = (await api.get('/shahidar/cash')).data.data;
}

async function give() {
    if (!(await ask(`${c.value.head.name}-কে ${taka(c.value.not_given_paisa)} হাতে দিয়েছেন?`, { yes: 'হ্যাঁ, দিয়েছি' }))) return;
    error.value = '';
    busy.value = 'give';
    try {
        const { data } = await api.post('/shahidar/cash/handover');
        c.value = data.data;
        message.value = data.message;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = null;
    }
}

async function payCook(k) {
    if (!(await ask(`${k.name}-কে হাতের টাকা থেকে ${taka(k.due_paisa)} দিয়েছেন?`, { yes: 'হ্যাঁ, দিয়েছি' }))) return;
    error.value = '';
    busy.value = k.kitchen_id;
    try {
        const { data } = await api.post(`/shahidar/kitchens/${k.kitchen_id}/pay`);
        message.value = data.message;
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = null;
    }
}

onMounted(async () => {
    try {
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
});
</script>
