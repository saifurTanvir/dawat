import { expect } from '@playwright/test';

/** Dummy numbers used by the tests (never real people). */
export const PHONES = {
    admin: '01900000000',
    newCook: '01711000001',
    feedBuyer: '01722000001',
    areaManager: '01733000001',
    regular: '01744000001',
};

export const ADMIN = { email: 'admin@dawat.test', password: '123456' };

/** Browser dialogs (if any are left) are accepted, like a user tapping "OK". */
export function acceptDialogs(page) {
    page.on('dialog', (d) => d.accept());
}

/** Answer the app's own yes/no question (AskDialog) with its yes button. */
export async function answerYes(page) {
    const dialog = page.getByRole('alertdialog');
    await dialog.waitFor();
    await dialog.getByRole('button').first().click();
    await expect(dialog).toBeHidden();
}

/**
 * App login with phone. A new number opens an account without a code (F57);
 * an existing account asks for the SMS code — any 6 digits work locally.
 */
export async function appLogin(page, phone, next = null) {
    // Without `next`, log in from the login page we were sent to (keeps its ?next=).
    if (next !== null || !new URL(page.url()).pathname.startsWith('/login')) {
        await page.goto(`/login?next=${encodeURIComponent(next ?? '/')}`);
    }
    await page.locator('input[type=tel]').fill(phone);
    await page.getByRole('button', { name: 'এগিয়ে যান' }).click();
    // Either we land on the app (new number) or the code screen shows up (existing account).
    const codeScreen = page.getByRole('heading', { name: 'SMS-এর কোডটি দিন' });
    await Promise.race([
        page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 10_000 }).catch(() => null),
        codeScreen.waitFor({ timeout: 10_000 }).catch(() => null),
    ]);
    if (await codeScreen.isVisible()) {
        await page.getByRole('textbox', { name: 'কোড' }).fill('123456');
        await page.getByRole('button', { name: 'ঢুকুন' }).click();
        await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    }
    await page.waitForLoadState('networkidle');
}

export async function adminLogin(page) {
    await page.goto('/admin/login');
    await page.locator('input[type=email]').fill(ADMIN.email);
    await page.locator('input[type=password]').fill(ADMIN.password);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(/\/admin\/?$/);
}

/** The visible Filament modal whose heading contains `title`. */
export function modal(page, title) {
    return page.locator('.fi-modal-window').filter({ hasText: title }).last();
}

/** Pick an option in a searchable Filament select inside `scope`. */
export async function filamentSearchSelect(page, scope, index, text) {
    await scope.locator('.fi-select-input-btn').nth(index).click();
    await page.keyboard.type(text);
    await page.locator('[role=option]:visible').filter({ hasText: text }).first().click();
}

export async function expectFilamentNotification(page, text) {
    await expect(page.locator('.fi-no-notification').filter({ hasText: text }).first()).toBeVisible();
}

/** The 4-digit delivery code in the latest booking SMS the log driver wrote for a phone (dummy SMS only). */
export async function lastSmsCode(phone) {
    const { readFileSync } = await import('node:fs');
    const log = readFileSync('storage/logs/laravel.log', 'utf8').split('\n').reverse();
    const line = log.find((l) => l.includes(` ${phone}: `) && /কোড বলবেন: \d{4}/.test(l));
    return line?.match(/কোড বলবেন: (\d{4})/)?.[1] ?? null;
}

// ---------- server-side setup (local dummy DB only) ----------

/**
 * Run PHP inside the app (artisan tinker) against the E2E database and return
 * what `code` returns, decoded from JSON. Setup and book-keeping checks only —
 * what people see is always checked in the browser.
 */
export async function php(code) {
    const { execFileSync } = await import('node:child_process');
    const { E2E_ENV } = await import('../../playwright.config.js');
    const wrapped = `$__r = (function () { ${code} })(); echo "\\n@@".json_encode($__r, JSON_UNESCAPED_UNICODE)."@@\\n";`;
    const out = execFileSync('php', ['artisan', 'tinker', '--execute', wrapped], { env: { ...process.env, ...E2E_ENV }, encoding: 'utf8' });
    const m = out.match(/@@([\s\S]*)@@/);
    if (!m) throw new Error(`php() gave no result:\n${out.slice(-800)}`);
    return JSON.parse(m[1]);
}

const q = (s) => `'${String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;

/** An approved cook with a house pin (default: North Badda, next to the demo kitchens). Returns { userId, kitchenId }. */
export async function makeCook(phone, { name = 'E2E গৃহিণী', kitchen = 'E2E রান্নাঘর', area = 'uttar-badda', lat = 23.7875, lng = 90.4271 } = {}) {
    return php(`
        $u = App\\Models\\User::firstOrNew(['phone' => ${q(phone)}]);
        $u->forceFill(['name' => ${q(name)}, 'phone_verified_at' => now(), 'status' => App\\Enums\\UserStatus::Active])->save();
        $u->syncRoles([App\\Support\\Roles::COOK]);
        $areaModel = App\\Models\\Area::where('slug', ${q(area)})->firstOrFail();
        $k = App\\Models\\Kitchen::updateOrCreate(['user_id' => $u->id], ['display_name' => ${q(kitchen)}, 'area_id' => $areaModel->id,
            'location' => App\\Support\\Geo\\GeoPoint::make(${lat}, ${lng}), 'allow_call' => true, 'allow_message' => true, 'allow_comment' => true]);
        $admin = App\\Models\\User::where('email', 'admin@dawat.test')->first();
        if (! $k->fresh()->isApproved()) { $k->approve($admin); }
        return ['userId' => $u->id, 'kitchenId' => $k->id];
    `);
}

/** Sign a phone number in without the OTP screen (dummy users only): puts an app token where the PWA keeps it. */
export async function signIn(page, phone, path = '/') {
    const token = await php(`return App\\Models\\User::where('phone', ${q(phone)})->firstOrFail()->createToken('e2e')->plainTextToken;`);
    await page.goto('/');
    await page.evaluate((t) => localStorage.setItem('dawat.token', t), token);
    await page.goto(path);
    await page.waitForLoadState('networkidle');
    return token;
}

/** Post food through the app's own API, as that cook. Returns the API response { status, json }. */
export async function apiPost(request, token, { title = 'ভাত, মুরগির ঝোল, ডাল', price = 160, plates = 3, slot = 'dinner', hours = 6 } = {}) {
    const { readFileSync } = await import('node:fs');
    const res = await request.post('/api/v1/posts', {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
        multipart: {
            'images[]': { name: 'food.jpg', mimeType: 'image/jpeg', buffer: readFileSync('bhat.jpg') },
            title, price_taka: String(price), plates_total: String(plates), meal_slot: slot, available_hours: String(hours),
        },
    });
    return { status: res.status(), json: await res.json().catch(() => null) };
}

/** Bangla digits, as the app writes money: bn(185) → "১৮৫". */
export const bn = (n) => String(n).replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[d]);

/** A dummy area manager working in one area (default North Badda). */
export async function makeAreaManager(phone, { name = 'E2E এলাকা ম্যানেজার', area = 'uttar-badda' } = {}) {
    return php(`
        $u = App\\Models\\User::firstOrNew(['phone' => ${q(phone)}]);
        $u->forceFill(['name' => ${q(name)}, 'phone_verified_at' => now(), 'status' => App\\Enums\\UserStatus::Active])->save();
        $u->syncRoles([App\\Support\\Roles::BUYER, App\\Support\\Roles::SHAHIDAR]);
        $u->shahidarAreas()->syncWithoutDetaching([App\\Models\\Area::where('slug', ${q(area)})->firstOrFail()->id]);
        return ['userId' => $u->id];
    `);
}

/** A dummy buyer account. */
export async function makeBuyer(phone, name = 'E2E ক্রেতা') {
    return php(`
        $u = App\\Models\\User::firstOrNew(['phone' => ${q(phone)}]);
        $u->forceFill(['name' => ${q(name)}, 'phone_verified_at' => now(), 'status' => App\\Enums\\UserStatus::Active])->save();
        $u->syncRoles([App\\Support\\Roles::BUYER]);
        return ['userId' => $u->id];
    `);
}
