import axios from 'axios';
import { trackServerEvent } from './pixel';
import { locateBest } from './locate';
import { API_ORIGIN } from './native';

const TOKEN_KEY = 'dawat.token';

export function getToken() {
    try {
        return localStorage.getItem(TOKEN_KEY);
    } catch {
        return null;
    }
}

export function setToken(token) {
    try {
        if (token) {
            localStorage.setItem(TOKEN_KEY, token);
        } else {
            localStorage.removeItem(TOKEN_KEY);
        }
    } catch {
        // Private mode or storage blocked: the session simply won't persist.
    }
}

export const api = axios.create({
    baseURL: `${API_ORIGIN}/api/v1`, // inside a store app: https://dawat.cloud/api/v1
    headers: { Accept: 'application/json' },
    timeout: 20000,
});

api.interceptors.request.use((config) => {
    const token = getToken();
    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }
    return config;
});

// F54: the server says when something worth counting for the ads happened.
// F206: the first pickup at a cook, or handover at a home or office, with no map yet —
// the server answers pin_needed; take the phone's location here and send the same request again.
api.interceptors.response.use(
    (response) => {
        trackServerEvent(response.data?.meta_event);
        return response;
    },
    async (error) => {
        const need = error.response?.status === 422 ? error.response.data?.pin_needed : null;
        const config = error.config;
        if (!need || !config || (config._pinTries ?? 0) >= 3) {
            throw error;
        }
        const ok = window.confirm(
            `${error.response.data.message}\n\n${need.name} — আপনি কি এখন ঠিক সেখানে (গেটের সামনে) আছেন? "OK" চাপলে ফোনের লোকেশন নেওয়া হবে।`,
        );
        if (!ok) throw error;
        let here;
        try {
            here = await locateBest({ good: 20, maxWait: 15000 });
        } catch {
            error.response.data.message = 'ফোনের লোকেশন পাওয়া যায়নি। ফোনের Location চালু করে, ব্রাউজারকে লোকেশনের অনুমতি দিয়ে আবার চাপুন।';
            throw error;
        }
        let body = config.data;
        if (typeof body === 'string') {
            try { body = JSON.parse(body); } catch { body = {}; }
        }
        const pin = { pin_lat: here.lat, pin_lng: here.lng, pin_accuracy: here.accuracy };
        if (body instanceof FormData) {
            Object.entries(pin).forEach(([k, v]) => body.set(k, String(v)));
        } else {
            body = { ...(body || {}), ...pin };
        }
        return api.request({ ...config, data: body, _pinTries: (config._pinTries ?? 0) + 1 });
    },
);

/**
 * Turns an axios error into a message a person can act on.
 * The API sends Bangla messages; fall back to a generic one for network trouble.
 */
export function errorMessage(error, fallback = 'কিছু একটা ঠিকমতো হয়নি। আবার চেষ্টা করুন।') {
    if (!error.response) {
        return 'ইন্টারনেট সংযোগ পাওয়া যাচ্ছে না। নেট চালু আছে কিনা দেখে আবার চেষ্টা করুন।';
    }
    const data = error.response.data || {};
    if (data.errors) {
        const first = Object.values(data.errors)[0];
        if (Array.isArray(first) && first.length) {
            return first[0];
        }
    }
    return data.message || fallback;
}
