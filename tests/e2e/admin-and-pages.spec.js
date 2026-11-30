// Smaller changes since 27 Nov: home doors (F117), no 404 on app screens (F118),
// status-page counts open the filtered kitchen list (F124), the price
// calculator (F116), and the lunch-time promise (F122/F123).
import { test, expect } from '@playwright/test';
import { php } from './helpers.js';

async function adminLogin(page) {
    await page.goto('/admin/login');
    await page.locator('input[type=email]').fill('admin@dawat.test');
    await page.locator('input[type=password]').fill('123456');
    await page.locator('button[type=submit]').click();
    await page.waitForURL(/\/admin\/?$/);
}

test('F117: হোমের দরজার ক্রম — রোজ দুপুরের লাঞ্চ, রান্না করে আয়, আজকের খাবার, এলাকা ম্যানেজার', async ({ page }) => {
    await page.goto('/');
    const doors = ['রোজ দুপুরের লাঞ্চ নিন', 'রান্না করে আয় করুন', 'আজকের খাবার কিনুন', 'এলাকা ম্যানেজার হয়ে আয় করুন'];
    const ys = [];
    for (const d of doors) {
        const el = page.getByText(d).first();
        await expect(el).toBeVisible();
        ys.push((await el.boundingBox()).y);
    }
    expect([...ys].sort((a, b) => a - b)).toEqual(ys);
});

test('F118: অ্যাপের পাতাগুলো সার্ভারে সরাসরি খুললে ২০০ দেয়, ৪০৪ নয়', async ({ request }) => {
    const paths = ['/join/area-manager', '/join/shahidar', '/notifications', '/shahidar', '/shahidar/round/1', '/shahidar/return/1', '/orders', '/regular', '/cook', '/cook/new', '/history', '/login'];
    const bad = [];
    for (const p of paths) {
        const r = await request.get(p, { maxRedirects: 0 });
        if (![200, 301, 302].includes(r.status())) bad.push(`${p} → ${r.status()}`);
    }
    expect(bad).toEqual([]);
    const missing = await request.get('/this-page-does-not-exist-e2e');
    expect(missing.status()).toBe(404);
});

test('F118: এলাকা ম্যানেজারের আবেদন পাতার নিজের শিরোনাম আছে', async ({ page }) => {
    await page.goto('/join/area-manager');
    await expect(page).toHaveTitle(/এলাকা ম্যানেজার/);
});

test('F124: "চালু আছে কি" পাতার "মোট অনুমোদিত" চাপলে রান্নাঘরের তালিকা খোলে, সংখ্যা মেলে', async ({ page }) => {
    await adminLogin(page);
    await page.goto('/admin/status');
    const link = page.locator('a.os-link').filter({ hasText: 'মোট অনুমোদিত' });
    await expect(link).toBeVisible();
    const shown = (await link.locator('b').innerText()).replace(/[০-৯]/g, (d) => '০১২৩৪৫৬৭৮৯'.indexOf(d));
    await link.click();
    await page.waitForURL(/\/admin\/kitchens/);
    const approved = await php(`return App\\Models\\Kitchen::where('status', 'approved')->count();`);
    expect(Number(shown)).toBe(approved);
    await expect(page.getByText(/ফলাফল|results/).first()).toBeVisible();
});

test('F124: "পিন ছাড়া" আর "প্লেট জানা" লিংকেও তালিকা খোলে, ফিল্টার বাছাই করা', async ({ page }) => {
    await adminLogin(page);
    for (const label of ['পিন ছাড়া', 'প্লেট জানা', 'আজ নতুন রান্নাঘর']) {
        await page.goto('/admin/status');
        await page.locator('a.os-link').filter({ hasText: label }).click();
        await page.waitForURL(/\/admin\/kitchens.*filters/);
    }
});

test('F116: অ্যাডমিনে দামের ক্যালকুলেটর খোলে, ৳১৫ আর ৳২৫-এর চূড়ান্ত প্ল্যান দেখায়', async ({ page }) => {
    await adminLogin(page);
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto('/admin/price-calculator');
    await expect(page.getByRole('heading').first()).toBeVisible();
    await expect(page.locator('main')).toContainText('১৫');
    await expect(page.locator('main')).toContainText('২৫');
    expect(errors).toEqual([]);
});

test('F122/F123: বট আর অফিস লাঞ্চের কথায় "দুপুর ১টার মধ্যে", "সাড়ে ১২টা" নেই', async () => {
    const facts = await php(`return App\\Models\\BotFact::where('active', true)->pluck('body')->implode("\\n");`).catch(async () => php(`return App\\Models\\BotFact::pluck('body')->implode("\\n");`));
    expect(facts).toContain('১টার মধ্যে');
    expect(facts).not.toContain('সাড়ে ১২টা থেকে ১টা');
});
