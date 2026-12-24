import { api } from '@/lib/api';
import { NATIVE } from '@/lib/native';

/**
 * Owner (24 Dec): inside a store app, notifications come the phone's own way (Firebase / Apple),
 * not through the browser. The token goes to the server with which app it is.
 */
let nativeState = 'prompt';
async function nativePush() {
    const { PushNotifications } = await import('@capacitor/push-notifications');
    return PushNotifications;
}

export async function startNativePush(router) {
    if (!NATIVE) return;
    const PN = await nativePush();
    PN.addListener('registration', ({ value }) => api.post('/push/device', { token: value, app: NATIVE, platform: /iphone|ipad/i.test(navigator.userAgent) ? 'ios' : 'android' }).catch(() => {}));
    PN.addListener('pushNotificationActionPerformed', ({ notification }) => {
        const url = notification?.data?.url;
        if (url && url.startsWith('/')) router.push(url);
    });
    const { receive } = await PN.checkPermissions();
    nativeState = receive;
    if (receive === 'granted') await PN.register();
}

/** F37: free phone notifications through the browser / installed app. */
export function pushSupported() {
    return Boolean(NATIVE) || ('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window);
}

export function pushPermission() {
    if (NATIVE) return nativeState;
    return pushSupported() ? Notification.permission : 'unsupported';
}

function keyBytes(base64) {
    const pad = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = atob((base64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, (c) => c.charCodeAt(0));
}

/** Is this device already subscribed? */
export async function pushActive() {
    if (NATIVE) return nativeState === 'granted';
    if (!pushSupported()) return false;
    const reg = await navigator.serviceWorker.getRegistration('/');
    return Boolean(reg && (await reg.pushManager.getSubscription()));
}

/** Asks permission, subscribes, and tells the server. Returns '' or a Bangla error. */
export async function enablePush() {
    if (NATIVE) {
        const PN = await nativePush();
        const { receive } = await PN.requestPermissions();
        nativeState = receive;
        if (receive !== 'granted') return 'অনুমতি দেওয়া হয়নি। ফোনের সেটিংস থেকে দাওয়াতের নোটিফিকেশন চালু করুন।';
        await PN.register();
        return '';
    }
    if (!pushSupported()) return 'এই ফোনের ব্রাউজারে নোটিফিকেশন চলে না। দাওয়াত অ্যাপ ইনস্টল করে আবার চেষ্টা করুন।';
    const { data } = await api.get('/push/key');
    if (!data.enabled || !data.key) return 'নোটিফিকেশন এখনো চালু করা হয়নি। একটু পরে চেষ্টা করুন।';

    const permission = await Notification.requestPermission();
    if (permission !== 'granted') return 'অনুমতি দেওয়া হয়নি। ফোনের সেটিংস থেকে দাওয়াতের নোটিফিকেশন চালু করুন।';

    const reg = (await navigator.serviceWorker.getRegistration('/')) || (await navigator.serviceWorker.register('/sw.js', { scope: '/' }));
    await navigator.serviceWorker.ready;
    const sub = (await reg.pushManager.getSubscription())
        || (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(data.key) }));
    await api.post('/push/subscribe', sub.toJSON());
    return '';
}

export async function disablePush() {
    if (NATIVE) {
        await (await nativePush()).unregister();
        nativeState = 'prompt';
        await api.delete('/push/device', { data: { app: NATIVE } }).catch(() => {});
        return;
    }
    const reg = await navigator.serviceWorker.getRegistration('/');
    const sub = reg && (await reg.pushManager.getSubscription());
    if (!sub) return;
    await api.delete('/push/subscribe', { data: { endpoint: sub.endpoint } });
    await sub.unsubscribe();
}
