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
