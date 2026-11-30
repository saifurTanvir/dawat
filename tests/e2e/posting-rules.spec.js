// Who may post, and how often.
// F119: food posts only where area managers work (now Badda); outside cooks
//       see why, customers never see outside posts, admin opens areas.
// F125: one meal from a cook per meal of the day; admin can allow 2–5;
//       hidden posts do not count; the post form closes a used slot.
import { test, expect } from '@playwright/test';
import { apiPost, makeCook, php, signIn } from './helpers.js';

test.describe.configure({ mode: 'serial' });

const P = { badda: '01757000001', mirpur: '01757000002', buyer: '01757000003' };
const MIRPUR = { area: 'mirpur-10', lat: 23.8069, lng: 90.3687 };
const CLOSED = 'এখন শুধু বাড্ডার রান্নাঘর খাবার পোস্ট দিতে পারেন';

/** @type {Record<string, import('@playwright/test').Page>} */
const as = {};
const tokens = {};
let closedPostId;

test.beforeAll(async ({ browser }) => {
    await makeCook(P.badda, { name: 'নাজমা (E2E)', kitchen: 'বাড্ডার রান্নাঘর (E2E নিয়ম)', lat: 23.7879, lng: 90.4275 });
    await makeCook(P.mirpur, { name: 'শিরিন (E2E)', kitchen: 'মিরপুরের রান্নাঘর (E2E)', ...MIRPUR });
    for (const role of ['badda', 'mirpur', 'buyer']) as[role] = await (await browser.newContext()).newPage();
});

test.afterAll(async () => {
    for (const page of Object.values(as)) await page.context().close();
});

// ---------- F119 ----------

test('F119: বাড্ডার বাইরের গৃহিণী "পোস্ট করুন" পান না, কারণ লেখা দেখেন', async () => {
    const page = as.mirpur;
    tokens.mirpur = await signIn(page, P.mirpur, '/cook');
    await expect(page.getByText(CLOSED)).toBeVisible();
    await expect(page.getByRole('link', { name: 'আজকের রান্না পোস্ট করুন' })).toHaveCount(0);
});

test('F119: বাইরের গৃহিণী সরাসরি API-তে পোস্ট দিলেও ৪২২, একই কারণ', async ({ request }) => {
    const r = await apiPost(request, tokens.mirpur, { slot: 'lunch' });
    expect(r.status).toBe(422);
    expect(r.json.message).toContain(CLOSED);
});

test('F119: অ্যাডমিন এলাকা খুললে পোস্ট হয়; বন্ধ করলে ফিড থেকে সরে, লিংকে খুললেও অর্ডার করা যায় না', async ({ request, browser }) => {
    await php(`App\\Models\\Area::where('slug','mirpur-10')->update(['posts_open' => true]); Illuminate\\Support\\Facades\\Cache::flush(); return true;`);
    let postId;
    try {
        const r = await apiPost(request, tokens.mirpur, { title: 'মিরপুরের পোলাও (E2E)', slot: 'lunch' });
        expect(r.status, JSON.stringify(r.json)).toBe(201);
        postId = r.json.data.id;
    } finally {
        await php(`App\\Models\\Area::where('slug','mirpur-10')->update(['posts_open' => false]); Illuminate\\Support\\Facades\\Cache::flush(); return true;`);
    }

    // A customer standing in Mirpur, widest distance.
    const ctx = await browser.newContext({ geolocation: { latitude: MIRPUR.lat, longitude: MIRPUR.lng }, permissions: ['geolocation'] });
    const page = await ctx.newPage();
    await page.goto('/');
    await page.getByRole('button', { name: 'আমার কাছের খাবার দেখুন' }).click();
    await page.getByRole('button', { name: 'পুরো এলাকা' }).click().catch(() => {});
    await page.waitForLoadState('networkidle');
    await expect(page.getByText('মিরপুরের পোলাও (E2E)')).toHaveCount(0);

    // A shared link still opens the post, but nobody can order it.
    await page.goto(`/p/${postId}`);
    await page.waitForLoadState('networkidle');
    await expect(page.getByText('মিরপুরের পোলাও (E2E)')).toBeVisible();
    await expect(page.getByRole('button', { name: 'নিতে চাই' })).toHaveCount(0);
    closedPostId = postId;
    await ctx.close();
});

test('জানা সমস্যা: বন্ধ এলাকার পোস্টের পাতায় "শেষ হয়ে গেছে" লেখা, অথচ নিচে "৩ প্লেট বাকি"', async () => {
    // The page says the food is finished or expired, then shows plates left and a time —
    // and the cook's own price (৳১৬০), not the one price customers see elsewhere (৳১৮৫).
    test.fail();
    const page = as.buyer;
    await page.goto(`/p/${closedPostId}`);
    await expect(page.getByText('এই খাবারটি শেষ হয়ে গেছে বা সময় পেরিয়ে গেছে।')).toBeVisible();
    await expect(page.getByText(/প্লেট বাকি/)).toHaveCount(0, { timeout: 3_000 });
});

test('F119: অ্যাডমিনের এলাকার তালিকায় "পোস্ট চালু" কলাম, শুধু বাড্ডার ৫টা এলাকায় চালু', async () => {
    const open = await php(`return App\\Models\\Area::where('posts_open', true)->orderBy('slug')->pluck('slug');`);
    expect(open).toEqual(['dakkhin-badda', 'madhya-badda', 'merul-badda', 'shahjadpur', 'uttar-badda']);
});

// ---------- F125 ----------

test('F125: একই বেলায় দ্বিতীয় পোস্ট আটকায়, অন্য বেলায় চলে', async ({ request }) => {
    tokens.badda = await signIn(as.badda, P.badda, '/cook');
    const first = await apiPost(request, tokens.badda, { title: 'রাতের ভাত (E2E ১)', slot: 'dinner' });
    expect(first.status, JSON.stringify(first.json)).toBe(201);

    const second = await apiPost(request, tokens.badda, { title: 'রাতের ভাত (E2E ২)', slot: 'dinner' });
    expect(second.status).toBe(422);
    expect(JSON.stringify(second.json)).toContain('এক বেলায় একটাই খাবার');

    const lunch = await apiPost(request, tokens.badda, { title: 'দুপুরের খিচুড়ি (E2E)', slot: 'lunch' });
    expect(lunch.status, JSON.stringify(lunch.json)).toBe(201);
});

test('F125: পোস্টের ফর্মে দেওয়া বেলা বন্ধ, পাশে "আজ দেওয়া হয়েছে"', async () => {
    const page = as.badda;
    await page.goto('/cook/new');
    await page.locator('input[type=file]').last().setInputFiles('bhat.jpg');
    await page.getByRole('button', { name: 'পরের ধাপ' }).click();
    const dinner = page.locator('label').filter({ hasText: /^রাত/ }).first();
    await expect(dinner).toContainText('আজ দেওয়া হয়েছে');
    await expect(dinner.locator('input')).toBeDisabled();
    await expect(page.getByText('এক বেলায় একটাই খাবার নেওয়া হয়।').first()).toBeVisible();
});

test('F125: লুকানো পোস্ট গোনা হয় না — অ্যাডমিন লুকালে আবার পোস্ট দেওয়া যায়', async ({ request }) => {
    await php(`App\\Models\\Post::where('title', 'রাতের ভাত (E2E ১)')->update(['status' => 'hidden']); return true;`);
    const again = await apiPost(request, tokens.badda, { title: 'রাতের ভাত (E2E ৩)', slot: 'dinner' });
    expect(again.status, JSON.stringify(again.json)).toBe(201);
});

test('F125: অ্যাডমিন এক বেলায় ২টা দিলে দ্বিতীয়টা হয়, তৃতীয়টা আটকায় ("২টা" লেখা)', async ({ request }) => {
    await php(`App\\Models\\Kitchen::whereHas('user', fn ($q) => $q->where('phone', '${P.badda}'))->update(['max_posts_per_slot' => 2]); return true;`);
    const second = await apiPost(request, tokens.badda, { title: 'রাতের ভাত (E2E ৪)', slot: 'dinner' });
    expect(second.status, JSON.stringify(second.json)).toBe(201);
    const third = await apiPost(request, tokens.badda, { title: 'রাতের ভাত (E2E ৫)', slot: 'dinner' });
    expect(third.status).toBe(422);
    expect(JSON.stringify(third.json)).toContain('২টা');
});

test('F125: অ্যাডমিন প্যানেলে রান্নাঘরের ফর্মে "এক বেলায় সর্বোচ্চ কয়টা খাবার" আছে', async ({ browser }) => {
    const page = await (await browser.newContext()).newPage();
    await page.goto('/admin/login');
    await page.locator('input[type=email]').fill('admin@dawat.test');
    await page.locator('input[type=password]').fill('123456');
    await page.locator('button[type=submit]').click();
    await page.waitForURL(/\/admin\/?$/);
    const id = await php(`return App\\Models\\Kitchen::whereHas('user', fn ($q) => $q->where('phone', '${P.badda}'))->value('id');`);
    await page.goto(`/admin/kitchens/${id}/edit`);
    await expect(page.getByText('এক বেলায় সর্বোচ্চ কয়টা খাবার')).toBeVisible();
    await page.context().close();
});
