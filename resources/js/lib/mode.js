// F48: which role the app is being used as — গ্রাহক, গৃহিণী, এলাকা ম্যানেজার or অ্যাডমিন —
// and the pages of each. Someone with several roles switches between them.
import { ref } from 'vue';
import { FLAVOR_MODE } from './native';

const KEY = 'dawat.mode';

export const MODES = {
    customer: {
        label: 'গ্রাহক',
        icon: '🍽️',
        home: '/',
        links: [
            { to: '/', label: 'আশেপাশের খাবার' },
            { to: '/orders', label: 'আমার খাবার' },
            { to: '/regular', label: 'প্রতিদিন ঘরের খাবার' },
            { to: '/history', label: 'যা পেয়েছি · রিভিউ' },
        ],
    },
    cook: {
        label: 'গৃহিণী',
        icon: '🍳',
        home: '/cook',
        links: [
            { to: '/cook', label: 'এখন' },
            { to: '/cook/money', label: 'টাকার হিসাব' },
            { to: '/cook/paid', label: 'পাওয়া টাকা' },
            { to: '/cook/today', label: 'আজ' },
        ],
    },
    shahidar: {
        label: 'এলাকা ম্যানেজার',
        short: 'ম্যানেজার', // narrow phones: the full label pushes the header off screen
        icon: '🛵',
        home: '/shahidar',
        links: [
            { to: '/shahidar', label: 'আজকের কাজ' },
            { to: '/shahidar/cash', label: 'হাতের টাকা' },
            // F259: only when he is paid per parcel (a monthly salary is the default)
            { to: '/shahidar/income', label: 'আমার আয়', perParcel: true },
            { to: '/shahidar/people', label: 'আমার মানুষ' },
            { to: '/shahidar/map', label: 'ম্যাপ সেটআপ' },
        ],
    },
    admin: {
        label: 'অ্যাডমিন',
        icon: '🛠️',
        home: '/admin',
        external: true,
        links: [{ to: '/admin', label: 'অ্যাডমিন প্যানেল', external: true }],
    },
};

/** Where to land after signing in, when no page asked: an area manager's day list, a cook's kitchen, else the feed. */
export function homeAfterLogin(user) {
    if (FLAVOR_MODE) return FLAVOR_MODE === 'customer' && user?.is_regular ? '/regular' : MODES[FLAVOR_MODE].home; // a store app opens on its own side
    const roles = user?.roles ?? [];
    if (roles.includes('shahidar')) return '/shahidar';
    if (roles.includes('cook') || user?.kitchen) return '/cook';
    if (user?.is_regular) return '/regular';
    return '/';
}

/** Roles this user can view the app as, in a fixed order. */
export function availableModes(user) {
    if (!user) return [];
    if (FLAVOR_MODE) return [FLAVOR_MODE]; // each store app is one side only (the others are their own apps)
    const roles = user.roles ?? [];
    const out = ['customer'];
    if (roles.includes('cook') || user.kitchen) out.push('cook');
    if (roles.includes('shahidar')) out.push('shahidar');
    if (roles.includes('admin')) out.push('admin');
    return out;
}

/** The role a page belongs to, or null for shared pages (feed, a post, the install page…). */
export function modeOfRoute(path) {
    if (path.startsWith('/cook')) return 'cook';
    if (path.startsWith('/shahidar')) return 'shahidar';
    if (['/orders', '/regular', '/history'].some((p) => path.startsWith(p))) return 'customer';
    return null;
}

function read() {
    try {
        return localStorage.getItem(KEY);
    } catch {
        return null;
    }
}

export const chosenMode = ref(read());

export function rememberMode(mode) {
    chosenMode.value = mode;
    try {
        localStorage.setItem(KEY, mode);
    } catch {
        /* the choice just won't survive a reload */
    }
}

/** What to show now: the page's own role, else the last chosen one, else the most specific role. */
export function currentMode(user, path) {
    if (FLAVOR_MODE) return FLAVOR_MODE;
    const modes = availableModes(user);
    const fromRoute = modeOfRoute(path);
    if (fromRoute && modes.includes(fromRoute)) return fromRoute;
    // Someone setting up a kitchen is already a cook to us, before the kitchen exists.
    if (fromRoute === 'cook' && user) return 'cook';
    if (chosenMode.value && modes.includes(chosenMode.value)) return chosenMode.value;
    return modes.find((m) => m === 'shahidar') ?? modes.find((m) => m === 'cook') ?? 'customer';
}
