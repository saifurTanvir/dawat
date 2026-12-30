import { createRouter, createWebHistory } from 'vue-router';
import { FLAVOR_MODE, openOutside } from './lib/native';
import { MODES, modeOfRoute } from './lib/mode';
import { useAuthStore } from './stores/auth';
import { pageView } from './lib/pixel';

const routes = [
    {
        path: '/',
        name: 'feed',
        component: () => import('./pages/FeedPage.vue'),
    },
    {
        // F36: install the PWA; this link is what gets sent on WhatsApp.
        path: '/app',
        name: 'install',
        component: () => import('./pages/InstallPage.vue'),
    },
    {
        path: '/q/:code',
        name: 'qr',
        component: () => import('./pages/QrPage.vue'),
    },
    {
        path: '/p/:id(\\d+)',
        name: 'post',
        component: () => import('./pages/PostPage.vue'),
    },
    {
        // F53: apply to work as a shahidar (public)
        path: '/join/area-manager',
        alias: '/join/shahidar', // older link, already sent to many people
        name: 'shahidar-apply',
        component: () => import('./pages/ShahidarApplyPage.vue'),
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('./pages/LoginPage.vue'),
        meta: { guestOnly: true },
    },
    // Simple cook journey (owner, 3 Dec; staging first). Plates are set by the admin; her
    // address, pin and more numbers are in সেটিংস (F151); the old pages lead here.
    {
        // F210 (owner, 18 Dec): "এখন" — only the job at hand, so she isn't confused.
        path: '/cook',
        name: 'cook',
        component: () => import('./pages/CookNowPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // F210: the whole day ("আজ"), moved before দাম হিসাব
        path: '/cook/today',
        name: 'cook-today',
        component: () => import('./pages/CookTodayPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/cook/money',
        name: 'cook-money',
        component: () => import('./pages/CookMoneyPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/cook/paid',
        name: 'cook-paid',
        component: () => import('./pages/CookPaidPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // F175: build a plate, see its cost and a fair price
        path: '/cook/price',
        name: 'cook-price',
        component: () => import('./pages/CookPricePage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // F151: her address, home pin and more numbers
        path: '/cook/settings',
        name: 'cook-settings',
        component: () => import('./pages/CookSettingsPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // Sign-up for someone who is not a cook yet.
        path: '/cook/join',
        name: 'cook-join',
        component: () => import('./pages/CookPage.vue'),
        // F168: open to everyone — apply with just a number
        meta: {},
    },
    { path: '/cook/setup', name: 'cook-setup', redirect: '/cook/settings' },
    { path: '/cook/new', name: 'new-post', redirect: '/cook' },
    { path: '/cook/sales', name: 'sales', redirect: '/cook/money' },
    {
        // F145
        path: '/cook/prices',
        name: 'price-guide',
        component: () => import('./pages/PriceGuidePage.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/history',
        name: 'history',
        component: () => import('./pages/HistoryPage.vue'),
        meta: { requiresAuth: true },
    },
    { path: '/cook/posts', name: 'my-posts', redirect: '/cook' },
    {
        // Simple customer journey: four pages for a regular customer.
        path: '/regular',
        name: 'regular',
        component: () => import('./pages/CustomerTodayPage.vue'),
        meta: { requiresAuth: true },
    },
    { path: '/regular/money', name: 'regular-money', component: () => import('./pages/CustomerMoneyPage.vue'), meta: { requiresAuth: true } },
    { path: '/regular/paid', name: 'regular-paid', component: () => import('./pages/CustomerPaidPage.vue'), meta: { requiresAuth: true } },
    { path: '/regular/settings', name: 'regular-settings', component: () => import('./pages/CustomerSettingsPage.vue'), meta: { requiresAuth: true } },
    {
        // Sign-up for someone who is not a regular customer yet (or whose food is stopped).
        path: '/regular/join',
        name: 'regular-join',
        component: () => import('./pages/RegularPage.vue'),
        // F168: open to everyone — apply with just a number
        meta: {},
    },
    {
        path: '/orders',
        name: 'orders',
        component: () => import('./pages/OrdersPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // Simple area-manager journey: four pages.
        path: '/shahidar',
        name: 'shahidar',
        component: () => import('./pages/AmTodayPage.vue'),
        meta: { requiresAuth: true },
    },
    { path: '/shahidar/box-round/:id(\\d+)', name: 'shahidar-box-round', component: () => import('./pages/AmBoxRoundPage.vue'), meta: { requiresAuth: true } },
    { path: '/shahidar/boxes', name: 'shahidar-boxes', component: () => import('./pages/AmBoxesPage.vue'), meta: { requiresAuth: true } },
    { path: '/shahidar/cash', name: 'shahidar-cash', component: () => import('./pages/AmCashPage.vue'), meta: { requiresAuth: true } },
    { path: '/shahidar/income', name: 'shahidar-income', component: () => import('./pages/AmIncomePage.vue'), meta: { requiresAuth: true } },
    { path: '/shahidar/people', name: 'shahidar-people', component: () => import('./pages/AmPeoplePage.vue'), meta: { requiresAuth: true } },
    { path: '/shahidar/map', name: 'shahidar-map', component: () => import('./pages/AmMapPage.vue'), meta: { requiresAuth: true } }, // F259
    {
        // The old full list, kept for the team while the simple pages settle in.
        path: '/shahidar/all',
        name: 'shahidar-all',
        component: () => import('./pages/ShahidarPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // F95: one office's round, house by house on the map
        path: '/shahidar/round/:id(\\d+)',
        name: 'shahidar-round',
        component: () => import('./pages/RoundPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // F110: the evening return round — empty boxes back, cooks paid at the door
        path: '/shahidar/return/:id(\\d+)',
        name: 'shahidar-return',
        component: () => import('./pages/ReturnRoundPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // F46: a shahidar acts for one cook
        path: '/shahidar/kitchens/:id',
        name: 'shahidar-kitchen',
        component: () => import('./pages/ShahidarKitchenPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // F51: open the app as someone else
        path: '/as/:code',
        name: 'view-as',
        component: () => import('./pages/ViewAsPage.vue'),
    },
    {
        // F50: one-time login link
        path: '/l/:token',
        name: 'link-login',
        component: () => import('./pages/LinkLoginPage.vue'),
    },
    {
        // F66: the 🔔 list, and where a tapped phone notification lands
        path: '/notifications',
        name: 'notifications',
        component: () => import('./pages/NotificationsPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/n/:id(\\d+)',
        name: 'open-notification',
        component: () => import('./pages/OpenNotificationPage.vue'),
        meta: { requiresAuth: true },
    },
    {
        // Owner (24 Dec): box stickers are gone; an old sticker's link opens the home page.
        path: '/s/:code',
        name: 'sticker',
        redirect: '/',
    },
    // Owner (24 Dec): sign out and delete the account (the store apps' "বের হন" opens this)
    { path: '/account', name: 'account', component: () => import('./pages/AccountPage.vue'), meta: { requiresAuth: true } },
    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('./pages/NotFoundPage.vue'),
    },
];

export const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior: () => ({ top: 0 }),
});

// F54: one PageView per screen, for the Facebook pixel.
router.afterEach(() => pageView());

router.beforeEach(async (to) => {
    const auth = useAuthStore();
    await auth.load();

    // Owner (24 Dec): a store app is one side of Dawat. Another side's page → its own home;
    // a page that lives on the site only (a bill, /about) opens in the phone's browser.
    if (FLAVOR_MODE) {
        const home = MODES[FLAVOR_MODE].home;
        if (to.name === 'not-found') {
            openOutside(to.fullPath);
            return { path: home, replace: true };
        }
        if (to.path === '/app') return { path: home, replace: true };
        const side = modeOfRoute(to.path);
        if (side && side !== FLAVOR_MODE) return { path: home, replace: true };
        if (FLAVOR_MODE !== 'customer' && to.path === '/') return { path: home, replace: true };
    }

    if (to.meta.requiresAuth && !auth.isSignedIn) {
        // F168: a newcomer to the cook or regular-food pages applies first; no SMS code yet.
        if (to.path === '/cook') return { name: 'cook-join' };
        if (to.path === '/regular') return { name: 'regular-join' };
        return { name: 'login', query: { next: to.fullPath } };
    }
    // The delivery app for someone who is not an area manager yet: the page to apply.
    if (FLAVOR_MODE === 'shahidar' && auth.isSignedIn && to.path.startsWith('/shahidar') && !(auth.user?.roles ?? []).includes('shahidar')) {
        return { path: '/join/area-manager', replace: true };
    }
    if (to.meta.guestOnly && auth.isSignedIn) {
        return { name: 'feed' };
    }
    return true;
});
