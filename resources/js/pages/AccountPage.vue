<template>
    <main class="mx-auto max-w-lg px-4 pb-16">
        <h1 class="mt-2 text-xl font-semibold">আমার অ্যাকাউন্ট</h1>
        <p class="mt-1 text-sm text-muted">{{ auth.user?.name }} · {{ auth.user?.phone }}</p>

        <button type="button" class="btn-primary mt-6" @click="logout">বের হন</button>

        <section class="mt-10 rounded-xl border border-chili/30 p-4">
            <h2 class="font-semibold text-chili">অ্যাকাউন্ট মুছুন</h2>
            <p class="mt-1 text-sm text-muted">
                আপনার নাম, ফোন নম্বর, ঠিকানা আর বুকিং মুছে যাবে, সব ফোন থেকে বের হয়ে যাবেন। আগের লেনদেনের হিসাব আইন অনুযায়ী কিছুদিন রাখা হয়। ৭ দিনের মধ্যে মুছে দেওয়া হবে।
            </p>
            <template v-if="!asked">
                <button type="button" class="btn-quiet mt-3 text-chili" @click="asked = true">অ্যাকাউন্ট মুছতে চাই</button>
            </template>
            <template v-else>
                <p class="mt-3 text-sm font-semibold">নিশ্চিত? এটা ফেরানো যাবে না।</p>
                <div class="mt-2 flex gap-2">
                    <button type="button" class="btn-primary w-auto bg-chili px-4" :disabled="busy" @click="remove">হ্যাঁ, মুছে দিন</button>
                    <button type="button" class="btn-quiet w-auto px-4" @click="asked = false">না</button>
                </div>
            </template>
            <p v-if="message" class="mt-3 text-sm" role="status">{{ message }}</p>
        </section>
    </main>
</template>

<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';
import { useNotificationsStore } from '@/stores/notifications';

const auth = useAuthStore();
const router = useRouter();
const asked = ref(false);
const busy = ref(false);
const message = ref('');

async function logout() {
    await auth.logout();
    useNotificationsStore().setUnread(0);
    router.push('/login');
}

async function remove() {
    busy.value = true;
    try {
        const { data } = await api.post('/me/delete-request');
        message.value = data.message;
        setTimeout(logout, 2500);
    } catch {
        message.value = 'হয়নি — একটু পরে আবার চেষ্টা করুন।';
    } finally {
        busy.value = false;
    }
}
</script>
