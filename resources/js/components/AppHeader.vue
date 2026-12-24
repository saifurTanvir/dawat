<template>
    <header class="flex items-center justify-between gap-2 px-4 pt-5 pb-3">
        <!-- The full logo always shows; when signed in it gets a little smaller on narrow phones so the role button fits. -->
        <RouterLink to="/" class="flex min-w-0 shrink-0 items-center" :class="auth.isSignedIn ? 'gap-2 max-[419px]:gap-1' : 'gap-2'" aria-label="দাওয়াত — হোম">
            <img src="/brand/mark.png" alt="" width="63" height="32" class="w-auto shrink-0 self-center" :class="auth.isSignedIn ? 'h-8 max-[419px]:h-7 max-[359px]:h-5' : 'h-8'" />
            <img src="/brand/wordmark.png" alt="দাওয়াত" width="100" height="32" class="w-auto shrink-0 self-center" :class="auth.isSignedIn ? 'h-8 max-[419px]:h-7 max-[359px]:h-5' : 'h-8'" />
            <span v-if="!auth.isSignedIn" class="hidden text-sm text-muted min-[440px]:inline">ঘরের রান্না, আপনার পাড়ায়</span>
        </RouterLink>

        <!-- F48: which role the app is used as, and switching -->
        <ModeMenu v-if="auth.isSignedIn" />
        <NotificationBell v-if="auth.isSignedIn" />
        <RouterLink v-if="!auth.isSignedIn && route.name !== 'login'" to="/login" class="btn-quiet -mr-4 min-h-10">
            লগইন করুন
        </RouterLink>
        <button v-else-if="auth.isSignedIn" type="button" class="btn-quiet -mr-4 min-h-10 w-auto shrink-0 whitespace-nowrap px-3 max-[419px]:-mr-2 max-[419px]:px-2" aria-label="বের হন" title="বের হন" @click="logout">
            <span class="max-[419px]:hidden">বের হন</span>
            <!-- F66: on narrow phones the bell needs the room; a door icon instead -->
            <svg viewBox="0 0 24 24" class="hidden size-6 max-[419px]:block" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M14 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4" /><path d="M10 16l-4-4 4-4" /><path d="M6 12h10" />
            </svg>
        </button>
    </header>
</template>

<script setup>
import { useRoute, useRouter } from 'vue-router';
import ModeMenu from '@/components/ModeMenu.vue';
import NotificationBell from '@/components/NotificationBell.vue';
import { useNotificationsStore } from '@/stores/notifications';
import { useAuthStore } from '@/stores/auth';
import { NATIVE } from '@/lib/native';

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

async function logout() {
    // A store app: the account page (sign out, delete the account — the stores ask for both).
    if (NATIVE) return router.push('/account');
    await auth.logout();
    useNotificationsStore().setUnread(0);
    router.push('/');
}
</script>
