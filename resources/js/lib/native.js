// Owner (24 Dec): the same app in the Play Store / App Store, built with Capacitor. One build per
// app — customer, cook, delivery — set by VITE_APP_FLAVOR at build time (mobile/). On the web
// NATIVE is null and nothing here changes anything.
export const NATIVE = import.meta.env.VITE_APP_FLAVOR || null;

/** Where the server is: the site itself on the web, dawat.cloud inside an app. */
export const API_ORIGIN = NATIVE ? import.meta.env.VITE_API_ORIGIN || 'https://dawat.cloud' : '';

/** The side of the app each store app opens on (lib/mode.js MODES). */
export const FLAVOR_MODE = { customer: 'customer', cook: 'cook', delivery: 'shahidar' }[NATIVE] ?? null;

/** A path on the site (a bill, the about page): inside an app it opens in the phone's browser. */
export function siteUrl(path) {
    return /^https?:/i.test(path) ? path : `${API_ORIGIN}${path}`;
}

export async function openOutside(url) {
    const { Browser } = await import('@capacitor/browser');
    await Browser.open({ url: siteUrl(url) });
}

/**
 * The phone's back button (Android): close an open box first, then go back a page; on the first
 * page it puts the app away, as other apps do.
 */
export async function startNativeBack(router) {
    const { SystemBars, SystemBarsStyle } = await import('@capacitor/core');
    SystemBars.setStyle({ style: SystemBarsStyle.Light }).catch(() => {}); // dark icons on our light page
    const { App } = await import('@capacitor/app');
    App.addListener('backButton', () => {
        const open = document.querySelector('[aria-modal="true"]');
        if (open) {
            open.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
            return;
        }
        if (window.history.state?.back) router.back();
        else App.minimizeApp();
    });
}
