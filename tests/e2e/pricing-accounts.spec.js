// Pricing and accounts after F120/F121 (owner, 30 Nov): the cook pays Dawat ৳15 a
// plate and nothing else; customers see ONE price per plate — the cook's price
// with the area's ৳25 delivery inside — with no breakdown anywhere; picking up
// from the cook is her own price with nothing taken off.
//
// Example used throughout: cook's price ৳160 →
//   cook gets ৳145 a plate · delivered plate ৳185 · picked-up plate ৳160.
//   2 delivered plates: customer ৳370, cook ৳290, Dawat keeps ৳80 (2×৳15 + 2×৳25).
import { test, expect } from '@playwright/test';
import { answerYes, apiPost, bn, makeAreaManager, makeBuyer, makeCook, php, signIn } from './helpers.js';

test.describe.configure({ mode: 'serial' });

const P = { cook: '01756000001', am: '01756000002', buyer: '01756000003', pickupBuyer: '01756000004' };
const KITCHEN = 'দামের রান্নাঘর (E2E)';
const DISH = 'খিচুড়ি, ডিম ভুনা (E2E দাম)';
const AM_NAME = 'জসিম (E2E দামের এলাকা ম্যানেজার)';

/** @type {Record<string, import('@playwright/test').Page>} */
const as = {};
let cookToken;
let postId;
let orderId;

test.beforeAll(async ({ browser }) => {
    await makeCook(P.cook, { name: 'রোকসানা (E2E)', kitchen: KITCHEN, lat: 23.7868, lng: 90.4262 });
    await makeAreaManager(P.am, { name: AM_NAME });
    await makeBuyer(P.buyer, 'মিতু (E2E)');
    await makeBuyer(P.pickupBuyer, 'রাশেদ (E2E)');
    for (const role of ['cook', 'am', 'buyer', 'pickupBuyer', 'admin']) {
        as[role] = await (await browser.newContext()).newPage();
    }
});

test.afterAll(async () => {
    for (const page of Object.values(as)) await page.context().close();
});

test('গৃহিণী: দাম ৳১৬০ লিখলে দেখেন "আপনি পাবেন ৳১৪৫" — শুধু ৳১৫ কাটা, ডেলিভারির ভাগ নেই', async () => {
    const page = as.cook;
    cookToken = await signIn(page, P.cook, '/cook/new');
    await page.locator('input[type=file]').last().setInputFiles('bhat.jpg');
    await page.getByRole('button', { name: 'পরের ধাপ' }).click();
    await page.locator('input[type=number]').fill('160');
    await expect(page.getByText('আপনি পাবেন ৳১৪৫ / প্লেট')).toBeVisible();
    await expect(page.getByText(/৳১৫/).first()).toBeVisible();
    await expect(page.getByText(/ডেলিভারি খরচ ৳[১-৯]/)).toHaveCount(0);
});

test('পোস্ট: ৳১৬০-এর খাবার API দিয়ে পোস্ট হয়', async ({ request }) => {
    const r = await apiPost(request, cookToken, { title: DISH, price: 160, plates: 5, slot: 'dinner' });
    expect(r.status, JSON.stringify(r.json)).toBe(201);
    postId = r.json.data.id;
});

test('ক্রেতা: ফিড, হোম আর পোস্টের পাতায় একটাই দাম ৳১৮৫ — ডেলিভারির আলাদা লাইন নেই', async () => {
    const page = as.buyer;
    await page.goto('/');
    await page.getByRole('button', { name: 'আমার কাছের খাবার দেখুন' }).click();
    const card = page.locator('article').filter({ hasText: DISH }).first();
    await expect(card).toContainText('৳১৮৫');
    await expect(card).not.toContainText('৳১৬০');
    await expect(card).not.toContainText('ডেলিভারি');

    await page.goto(`/p/${postId}`);
    await expect(page.getByText('৳১৮৫').first()).toBeVisible();
    await expect(page.getByText(/ডেলিভারি চার্জ/)).toHaveCount(0);
});

test('অর্ডার শীট: পৌঁছে দেওয়া প্লেট ৳১৮৫, নিজে নিলে ৳১৬০; ২ প্লেটে মোট ৳৩৭০', async () => {
    const page = as.buyer;
    await signIn(page, P.buyer, `/p/${postId}?order=1`);
    const sheet = page.getByRole('dialog');
    await expect(sheet.getByText('প্লেট ৳১৮৫, বাসা বা অফিসে')).toBeVisible();
    await expect(sheet.getByText(/প্লেট ৳১৬০ · গৃহিণী ফোন করে/)).toBeVisible();

    await sheet.getByRole('button', { name: 'এক প্লেট বেশি' }).click();
    await expect(sheet.getByText('৳৩৭০')).toBeVisible();
    await sheet.getByText('নিজে নেব', { exact: true }).click();
    await expect(sheet.getByText('৳৩২০')).toBeVisible();

    await sheet.getByText('এলাকা ম্যানেজার পৌঁছে দেবেন').click();
    await sheet.getByPlaceholder('বাসা, রোড, ফ্ল্যাট, চেনার মতো কিছু').fill('বাসা ৭, রোড ২, উত্তর বাড্ডা (E2E)');
    await sheet.getByRole('button', { name: 'বুক করুন' }).click();
    await expect(sheet.getByText(/২ প্লেট · ৳৩৭০/)).toBeVisible();

    const o = await php(`return App\\Models\\Order::where('post_id', ${postId})->latest('id')->first(['id','food_paisa','delivery_fee_paisa','plates']);`);
    orderId = o.id;
    expect(o).toMatchObject({ plates: 2, food_paisa: 32000, delivery_fee_paisa: 5000 });
});

test('SMS: ক্রেতার বুকিং SMS-এ শুধু মোট ৳৩৭০, ভাগ বা ডেলিভারি চার্জ লেখা নেই', async () => {
    const { readFileSync } = await import('node:fs');
    const line = readFileSync('storage/logs/laravel.log', 'utf8').split('\n').reverse().find((l) => l.includes(` ${P.buyer}: `));
    expect(line, 'booking SMS for the buyer').toBeTruthy();
    expect(line).toContain('৳৩৭০');
    expect(line).not.toMatch(/ডেলিভারি চার্জ|৳৩২০|৳৫০/);
});

test('এলাকা ম্যানেজার: "নেবেন ৳৩৭০", ডেলিভারি দিয়ে নগদ নেন, গৃহিণীকে ৳২৯০ দেন, দাওয়াতকে দেবেন ৳৮০', async () => {
    const page = as.am;
    await signIn(page, P.am, '/shahidar');
    await page.getByRole('button', { name: 'পিকআপ', exact: true }).first().click();
    await page.getByRole('button', { name: 'স্টিকার ছাড়াই পিকআপ' }).click();
    await expect(page.getByText(/নেবেন ৳৩৭০/)).toBeVisible();
    await page.getByRole('button', { name: 'হাতে দিচ্ছি' }).first().click();
    const form = page.locator('form').filter({ has: page.getByRole('button', { name: 'দিয়েছি', exact: true }) });
    const code = await php(`return App\\Models\\Order::findOrFail(${orderId})->delivery_code;`);
    await form.locator('input:not([type=checkbox]):not([type=hidden])').last().fill(String(code));
    await form.locator('xpath=..').locator('input[type=checkbox]').check();
    await form.getByRole('button', { name: 'দিয়েছি', exact: true }).click();

    await expect(page.getByText(/তুলেছেন\s*৳৩৭০/)).toBeVisible();
    await page.getByRole('button', { name: '৳২৯০ হাতে দিয়েছি' }).click();
    await answerYes(page);
    await expect(page.getByText(/গৃহিণীদের দিয়েছেন\s*৳২৯০/)).toBeVisible();
    await expect(page.getByText(/দাওয়াতকে দেবেন\s*৳৮০/)).toBeVisible();
});

test('অ্যাডমিন "টাকার হিসাব": ৳৩৭০ তোলা, ৳২৯০ গৃহিণীকে, ৳৮০ জমা দেবেন — দুই পক্ষের অঙ্ক মেলে', async () => {
    const page = as.admin;
    await page.goto('/admin/login');
    await page.locator('input[type=email]').fill('admin@dawat.test');
    await page.locator('input[type=password]').fill('123456');
    await page.locator('button[type=submit]').click();
    await page.waitForURL(/\/admin\/?$/);
    await page.goto('/admin/money');
    const row = page.locator('tr').filter({ hasText: AM_NAME }).first(); // the cash-held table comes first
    await expect(row).toContainText('৳৩৭০');
    await expect(row).toContainText('৳২৯০');
    await expect(row).toContainText('৳৮০');

    const books = await php(`return App\\Models\\Order::findOrFail(${orderId})->only(['food_paisa','delivery_fee_paisa','platform_fee_paisa','cook_delivery_paisa']);`);
    expect(books).toEqual({ food_paisa: 32000, delivery_fee_paisa: 5000, platform_fee_paisa: 3000, cook_delivery_paisa: 0 });
});

test('গৃহিণী: টাকা পেয়েছেন নিশ্চিত করেন; বিক্রির পাতায় নিয়ম "৳১৫ প্রতি প্লেট, ডেলিভারি ৳০"', async () => {
    const page = as.cook;
    await page.goto('/cook');
    await expect(page.getByText(/এলাকা ম্যানেজার জানিয়েছেন: ৳২৯০ দিয়েছেন/)).toBeVisible();
    await page.getByRole('button', { name: 'হ্যাঁ, পেয়েছি' }).click();
    await expect(page.getByText('ধন্যবাদ — লেখা হলো আপনি পেয়েছেন।')).toBeVisible();

    await page.goto('/cook/sales');
    await expect(page.getByText(/দাওয়াতের ফি ৳১৫ প্রতি প্লেট/).first()).toBeVisible();
    await expect(page.getByText(/ডেলিভারি খরচ ৳০ প্রতি প্লেট/).first()).toBeVisible();
    await expect(page.getByText(/ক্রেতা নিজে এসে নিলে কিছু কাটা হয় না/).first()).toBeVisible();
});

test('নিজে নেওয়া: ক্রেতা ৳১৬০ দেন সরাসরি গৃহিণীকে; দাওয়াতের খাতায় কিছু ওঠে না', async () => {
    const page = as.pickupBuyer;
    await signIn(page, P.pickupBuyer, `/p/${postId}?order=1`);
    const sheet = page.getByRole('dialog');
    await sheet.getByText('নিজে নেব', { exact: true }).click();
    await expect(sheet.getByText('৳১৬০').last()).toBeVisible();
    await sheet.getByRole('button', { name: 'বুক করুন' }).click();
    await expect(sheet.getByText(/১ প্লেট · ৳১৬০/)).toBeVisible();

    const o = await php(`return App\\Models\\Order::where('post_id', ${postId})->latest('id')->first(['food_paisa','delivery_fee_paisa','platform_fee_paisa','payment_method','receive']);`);
    expect(o).toMatchObject({ food_paisa: 16000, delivery_fee_paisa: 0, receive: 'self', payment_method: 'cash_to_cook' });

    const cook = as.cook;
    await cook.goto('/cook');
    await cook.getByRole('button', { name: 'দিয়েছি', exact: true }).click();
    await answerYes(cook);
    await expect(cook.getByText('দেওয়া হয়েছে, লিখে রাখা হলো।')).toBeVisible();

    await as.admin.goto('/admin/money');
    await expect(as.admin.locator('tr').filter({ hasText: KITCHEN })).toHaveCount(0); // nothing owed to her through Dawat
});

test('এলাকার ডেলিভারি ৳৩০ করলে নতুন দাম ৳১৯০ দেখায়, আগের অর্ডারের ৳৩৭০ বদলায় না', async () => {
    await php(`App\\Models\\Area::where('slug','uttar-badda')->update(['delivery_fee_paisa' => 3000]); Illuminate\\Support\\Facades\\Cache::flush(); return true;`);
    try {
        const page = as.buyer;
        await page.goto(`/p/${postId}`);
        await expect(page.getByText('৳১৯০').first()).toBeVisible();
        const o = await php(`$o = App\\Models\\Order::findOrFail(${orderId}); return $o->food_paisa + $o->delivery_fee_paisa;`);
        expect(o).toBe(37000);
    } finally {
        await php(`App\\Models\\Area::where('slug','uttar-badda')->update(['delivery_fee_paisa' => 2500]); Illuminate\\Support\\Facades\\Cache::flush(); return true;`);
    }
});

test('সব এলাকায় ডেলিভারি ৳২৫, আর গৃহিণীর ফি ৳১৫ নির্দিষ্ট (সেটিংস)', async () => {
    const r = await php(`return ['fees' => App\\Models\\Area::distinct()->pluck('delivery_fee_paisa'), 'cook' => App\\Models\\AppSetting::get(App\\Services\\Money\\CookFees::KEY)];`);
    expect(r.fees).toEqual([2500]);
    expect(r.cook).toMatchObject({ platform_fee_type: 'fixed', platform_fee_value: 1500, delivery_cut_value: 0 });
});

void bn;
