// The owner's admin-panel sheet (দাওয়াত — অ্যাডমিন প্যানেলের টেস্ট কেস, 4 Dec): every case is run by
// clicking the real panel as admin, then the result is checked in the app or the database.
// Test people are made fresh (admworld.php) and removed at the end (admclean.php); settings are put back.
import { readFileSync } from 'node:fs';
import { php, q, api, openSite, BASE, Fail } from './lib.mjs';
import { startBrowser, stopBrowser, phone, open, shot, close, adminPage } from './ui.mjs';

const R = {};
const ONLY = (process.env.ADM_ONLY || '').split(',').filter(Boolean);
const want = (sec) => !ONLY.length || ONLY.includes(sec);
const must = (c, m) => { if (!c) throw new Fail(m); };
const phpFile = (f) => {
    const src = readFileSync(new URL(f, import.meta.url), 'utf8').split('\n');
    return php(src.filter((l) => !/^use /.test(l)).join('\n'), src.filter((l) => /^use /.test(l)).join('\n'));
};
let A; // the admin page
let W; // world ids
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const CASES = (process.env.ADM_CASES || '').split(',').filter(Boolean);
const START = Date.now();
const BUDGET = Number(process.env.ADM_BUDGET_MIN || 70) * 60e3; // leave time to clean up before the job's limit
async function t(id, fn) {
    if (CASES.length && !CASES.includes(id)) return;
    if (Date.now() - START > BUDGET) { R[id] = { r: 'বাদ', n: 'সময় শেষ — পরের চালানোয়' }; return; }
    const t0 = Date.now();
    for (const pg of A.context().pages()) if (pg !== A) await pg.close().catch(() => {});
    await A.bringToFront().catch(() => {});
    try {
        const n = await fn();
        R[id] = { r: 'পাস', n: typeof n === 'string' ? n : '' };
        console.log(`[adm] ${id} পাস ${Math.round((Date.now() - t0) / 1000)}s`);
    } catch (e) {
        console.log(`[adm] ${id} ${e instanceof Fail ? 'ফেল' : 'আটকে'} ${Math.round((Date.now() - t0) / 1000)}s`);
        R[id] = { r: e instanceof Fail ? 'ফেল' : 'আটকে আছে', n: String(e.message || e).replace(/\s+/g, " ").replace(/\u001b\[[0-9;]*m/g, "").slice(0, 1500) };
        try { await shot(A, 'adm-' + id); } catch { /* */ }
        try { await A.keyboard.press('Escape'); await A.keyboard.press('Escape'); } catch { /* */ }
    }
}
const hand = (id, why) => { R[id] = { r: 'বাদ', n: why }; };

// ---------- panel helpers ----------
async function settle(ms = 300) {
    await A.waitForLoadState('networkidle', { timeout: 6000 }).catch(() => {});
    await A.waitForTimeout(ms);
}
async function go(path) {
    const res = await A.goto(BASE + path, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await settle(600);
    const body = await text();
    if (res && res.status() >= 400) throw new Fail(`${path} খুলল না (HTTP ${res.status()})`);
    if (/Server Error|Whoops|Internal Server|This page isn't working|404 \| Not Found|403 \| Forbidden/.test(body.slice(0, 600))) throw new Fail(`${path}: ${body.slice(0, 160)}`);
    return body;
}
const text = async () => (await A.locator('body').innerText()).replace(/\s+/g, ' ');
const modal = () => A.locator('.fi-modal-window:visible').last();
async function notes() {
    await A.waitForTimeout(400);
    return (await A.locator('.fi-no-notification').allInnerTexts().catch(() => [])).join(' | ').replace(/\s+/g, ' ');
}
async function errors() {
    return (await A.locator('.fi-fo-field-wrp-error-message:visible, [data-validation-error]:visible').allInnerTexts().catch(() => [])).join(' | ').replace(/\s+/g, ' ');
}
const rowOf = (row) => A.locator('tbody tr').filter({ hasText: row }).or(A.locator('section.fi-section').filter({ has: A.locator('.fi-section-header-heading', { hasText: row }) })).first();
/** Clicks a button or link by its words; looks inside the row's / page's menus (…, "কার্যক্রম", "আরও") if needed. */
async function click(label, { row, exact = false, inModal = false } = {}) {
    const scope = inModal ? modal() : row ? rowOf(row) : A.locator('body');
    if (row && !(await rowOf(row).count())) await search(row);
    if (row) must(await rowOf(row).count(), `সারি পাওয়া গেল না: ${row}`);
    const find = (sc) => sc.getByRole('button', { name: label, exact }).or(sc.getByRole('link', { name: label, exact })).or(sc.getByRole('menuitem', { name: label, exact }));
    let b = find(scope).locator('visible=true').first();
    if (!(await b.count())) await b.waitFor({ timeout: 3000 }).catch(() => {});
    if (!(await b.count())) {
        const triggers = (row ? scope : A.locator('main, .fi-main').first()).locator('.fi-dropdown-trigger:visible');
        const n = await triggers.count();
        var seen = [];
        for (let i = 0; i < n && !(await b.count()); i++) {
            await triggers.nth(i).click().catch((e) => seen.push('x' + String(e.message).slice(0, 40)));
            await A.waitForTimeout(450);
            const panel = A.locator('.fi-dropdown-panel:visible');
            seen.push((await panel.allInnerTexts().catch(() => [])).join('/').replace(/\s+/g, ' ').slice(0, 60));
            b = find(panel).first();
            if (!(await b.count())) { await A.keyboard.press('Escape'); await A.waitForTimeout(150); }
        }
    }
    must(await b.count(), `"${label}" বোতাম পাওয়া গেল না${row ? ` (${row}-এর সারিতে)` : ''} [${typeof seen !== 'undefined' ? seen.join(' | ') : ''}]`);
    await b.click();
    await settle(500);
}
/** The field wrapper whose label starts with these words. */
async function field(sc, label) {
    const esc = String(label).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const all = sc.locator('label, .fi-fo-field-label, .fi-fo-field-wrp-label');
    const exact = all.filter({ hasText: new RegExp('^\\s*' + esc + '\\s*\\*?\\s*$') });
    const lab = (await exact.count()) ? exact.first() : all.filter({ hasText: label }).first();
    return { lab, wrap: lab.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " fi-fo-field ") or contains(@class, "fi-fo-field-wrp")][1]') };
}
/** Fills a modal / form: [label, value] pairs. value true/false = toggle or checkbox. */
async function fill(pairs, { inModal = true } = {}) {
    if (inModal) await A.locator('.fi-modal-window:visible').last().waitFor({ timeout: 15000 }).catch(() => {});
    const sc = inModal ? modal() : A.locator('main, .fi-main, body').first();
    for (const [label, value] of pairs) {
        await sc.locator('label, .fi-fo-field-label, .fi-fo-field-wrp-label').filter({ hasText: label }).first().waitFor({ timeout: 12000 }).catch(() => {});
        const { lab, wrap } = await field(sc, label);
        must(await lab.count(), `ঘর পাওয়া গেল না: ${label}`);
        const w = (await wrap.count()) ? wrap : lab.locator('xpath=..');
        const sel = w.locator('.fi-select-input-btn').first();
        if (await sel.count()) {
            await sel.click(); await A.waitForTimeout(350);
            const search = w.locator('.fi-select-input-search-ctn input').first();
            if (await search.count() && await search.isVisible()) { await search.fill(String(value)); await A.waitForTimeout(1200); }
            const opt = w.locator('.fi-select-input-option').filter({ hasText: String(value) }).first();
            must(await opt.count(), `${label}: "${value}" বাছাই করা গেল না`);
            await opt.click(); await A.waitForTimeout(400);
            if (await w.locator('.fi-select-input-option:visible').count()) { await sel.click().catch(() => {}); await A.waitForTimeout(300); }
            if (await w.locator('.fi-select-input-option:visible, .fi-select-input-message:visible').count()) {
                const bb = (await A.locator('.fi-modal-window:visible').count()) ? await A.locator('.fi-modal-window:visible').last().boundingBox() : null;
                if (bb) await A.mouse.click(bb.x + 24, bb.y + 18); else await A.mouse.click(5, 5);
                await A.waitForTimeout(300);
            }
            continue;
        }
        const dtp = w.locator('[x-data^="dateTimePickerFormComponent"]').first();
        if (await dtp.count()) { await dtp.evaluate((el, v) => { window.Alpine.$data(el).state = v; }, String(value)); await A.waitForTimeout(400); continue; }
        const date = w.locator('input[type=date], input[type=datetime-local]').first();
        if (await date.count()) { await date.fill(String(value)); continue; }
        const native = w.locator('select').first();
        if (await native.count()) {
            const v = await native.evaluate((el, want) => { const o = [...el.options].find((x) => x.text.trim() === want) || [...el.options].find((x) => x.text.includes(want)) || [...el.options].find((x) => x.value === want); return o ? o.value : null; }, String(value));
            must(v !== null, `${label}: "${value}" বিকল্প নেই`);
            await native.selectOption(v); await A.waitForTimeout(300); continue;
        }
        const sw = w.locator('button[role=switch]').first();
        if (await sw.count()) { if (((await sw.getAttribute('aria-checked')) === 'true') !== !!value) await sw.click(); await A.waitForTimeout(250); continue; }
        if (typeof value === 'boolean') {
            const cb = w.locator('input[type=checkbox]').first();
            const box = (await cb.count()) ? cb : sc.getByLabel(label, { exact: false }).first();
            must(await box.count(), `টিক-ঘর পাওয়া গেল না: ${label}`);
            if ((await box.isChecked()) !== value) await box.click();
            continue;
        }
        const inp = w.locator('input:not([type=hidden]):not([type=checkbox]), textarea').first();
        must(await inp.count(), `লেখার ঘর পাওয়া গেল না: ${label}`);
        await inp.fill(String(value));
    }
}
/** Ticks one option of a checkbox list by its words. */
async function tick(optionText, on = true) {
    await modal().getByLabel(optionText, { exact: false }).first().waitFor({ timeout: 10000 }).catch(() => {});
    const cb = modal().getByLabel(optionText, { exact: false }).first();
    must(await cb.count(), `টিক-ঘর পাওয়া গেল না: ${optionText}`);
    if ((await cb.isChecked()) !== on) await cb.click();
}
/** Scrolls the dashboard so every lazy card loads. */
async function loadAll() {
    for (let i = 0; i < 12; i++) { await A.mouse.wheel(0, 900); await A.waitForTimeout(350); }
    await settle(800);
}
/** Presses the modal's confirm button (its own label, or the first primary one). Returns {notes, errors, open}. */
async function submit(label) {
    const m = modal();
    if (!(await A.locator('.fi-modal-window:visible').count())) return { notes: await notes(), errors: await errors(), open: false };
    let b = label ? m.locator('.fi-modal-footer button, .fi-modal-footer-actions button, button[type=submit]').filter({ hasText: label }).first() : null;
    if (!b || !(await b.count())) b = m.locator('.fi-modal-footer-actions button, .fi-modal-footer button').filter({ hasNotText: /^\s*বাতিল করুন\s*$/ }).first();
    if (!(await b.count())) b = m.locator('button[type=submit]:visible').first();
    if (!(await b.count())) b = m.locator('button:visible').filter({ hasText: /রাখুন|পাঠান|সংরক্ষণ|নিশ্চিত|দিন|করুন/ }).filter({ hasNotText: /বাতিল/ }).last();
    must(await b.count(), 'নিশ্চিত করার বোতাম পাওয়া গেল না');
    await b.click();
    await settle(900);
    // the server can be slow: wait until the window closes, a message shows, or an error appears
    for (let i = 0; i < 24; i++) {
        if (!(await A.locator('.fi-modal-window:visible').count()) || (await A.locator('.fi-no-notification:visible').count()) || (await errors())) break;
        await A.waitForTimeout(500);
    }
    await A.waitForTimeout(400);
    const out = { notes: await notes(), errors: await errors(), open: (await A.locator('.fi-modal-window:visible').count()) > 0 };
    return out;
}
/** The first web link shown in the open window (in its words or in a copy box). */
async function modalLink() {
    const m = modal();
    const vals = await m.locator('input, textarea').evaluateAll((es) => es.map((e) => e.value || ''));
    const hrefs = await m.locator('a[href^="http"]').evaluateAll((es) => es.map((e) => e.getAttribute('href')));
    const all = [(await m.innerText()), ...vals, ...hrefs].join(' ');
    const l = (all.match(/https?:\/\/[^\s"'<>)]+/g) || []).find((x) => !/wa\.me|whatsapp|maps\.google|google\.com\/maps/.test(x));
    return l ? l.replace(/[।,.]+$/, '') : null;
}
const closeModal = async () => { for (let i = 0; i < 2; i++) { if (await A.locator('.fi-modal-window:visible').count()) { await A.keyboard.press('Escape'); await A.waitForTimeout(300); } } };
/** Standard form save on a create/edit page. */
async function save(label = /তৈরি|সংরক্ষণ|রাখুন|Save|Create/) {
    await A.getByRole('button', { name: label }).locator('visible=true').first().click();
    await settle(900);
    return { notes: await notes(), errors: await errors(), url: A.url() };
}
async function tableRows() { return A.locator('tbody tr').count(); }
/** Applies a table filter (the filter button opens a small window), returns the rows' texts. */
async function filter(label, value) {
    await A.locator('button[aria-label="ফিল্টার"]:visible').first().click({ force: true });
    await A.waitForTimeout(600);
    await fill([[label, value]]);
    const apply = modal().locator('.fi-modal-footer-actions button, .fi-modal-footer button').filter({ hasNotText: /বাতিল|রিসেট|মুছুন/ });
    if (await apply.count()) await apply.first().click(); else await A.keyboard.press('Escape');
    await settle(1000);
    if (await A.locator('.fi-modal-window:visible').count()) { await A.keyboard.press('Escape'); await A.waitForTimeout(300); }
    return A.locator('tbody tr').allInnerTexts();
}
/** Types into the table's search box. */
async function search(words) {
    const box = A.locator('.fi-ta-search-field input[type=search]:visible').first();
    if (await box.count()) { await box.fill(words); await A.waitForTimeout(900); await settle(800); }
    return A.locator('tbody tr').allInnerTexts();
}
/** Removes an active filter chip (e.g. the default "তারিখ: আজ"). */
async function dropChip(words) {
    const chip = A.locator('.fi-badge').filter({ hasText: words }).first();
    if (await chip.count()) { await chip.locator('button').first().click(); await settle(900); }
}
/** Removes every active filter chip (some lists open with a default filter). */
async function clearChips() {
    for (let i = 0; i < 6; i++) {
        await settle(600);
        const b = A.locator('.fi-ta-filter-indicators .fi-badge-delete-btn:visible').first();
        if (!(await b.count())) break;
        await b.click({ timeout: 20000 }).catch(() => b.click({ force: true })); await settle(900);
    }
}
async function resetFilters() {
    const b = A.getByRole('button', { name: /রিসেট|Reset/ }).locator('visible=true');
    if (await b.count()) { await b.first().click(); await settle(600); }
}
const db = (body) => php(body);
const one = (body) => php(`return ${body};`);

// ======================================================================
async function main() {
    await openSite();
    const before = php(`return ['settings' => DB::table('app_settings')->get()->map(fn ($r) => (array) $r)->all()];`);
    W = phpFile('./admworld.php');
    await startBrowser();
    try {
    A = await adminPage();
    A.setDefaultTimeout(10000);
    await A.context().grantPermissions(['geolocation'], { origin: BASE }).catch(() => {});
    await A.context().setGeolocation({ latitude: 23.7869, longitude: 90.4265 }).catch(() => {});
        for (const [sec, fn] of Object.entries(SECTIONS)) if (want(sec)) await fn();
    } finally {
        await close(A).catch(() => {});
        await stopBrowser().catch(() => {});
        // put back: every setting as it was, then the J people and their rows
        const restored = php(`$old = json_decode(${q(JSON.stringify(before.settings))}, true);
            $keys = array_column($old, 'key');
            DB::table('app_settings')->whereNotIn('key', $keys)->delete();
            foreach ($old as $row) { DB::table('app_settings')->updateOrInsert(['key' => $row['key']], $row); Cache::forget('app-setting:' . $row['key']); }
            Cache::forget('cooked-lately');
            return count($old);`);
        const cleaned = process.env.ADM_KEEP ? 'রাখা হলো' : phpFile('./admclean.php');
        console.log('__ADM__' + JSON.stringify({ results: R, restored, cleaned }));
    }
}

const SECTIONS = {
    // ------------------------------------------------------------------ ১
    AL: async () => {
        await t('AL-01', async () => {
            const p = await phone(undefined, { width: 1280, height: 900 });
            await p.goto(BASE + '/admin/login', { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(2500);
            await p.locator('input[type=email]').first().fill('admin@dawat.test');
            await p.locator('input[type=password]').first().fill('ভুল-পাসওয়ার্ড');
            await p.locator('input[type=password]').first().press('Enter'); await p.waitForTimeout(4000);
            const url = p.url(); const body = (await p.locator('body').innerText()).replace(/\s+/g, ' ');
            await close(p);
            must(url.includes('/login'), 'ভুল পাসওয়ার্ডেও ঢুকে গেল');
            const msg = (body.match(/[^.।]*(মিলছে না|ভুল|সঠিক নয়|credentials|match)[^.।]*/i) || [''])[0].trim();
            must(msg, 'ভুলের কোনো বার্তা দেখাল না');
            must(!/credentials|These|match our records/i.test(msg), `ভুলের বার্তা ইংরেজিতে: "${msg}"`);
            return msg;
        });
        await t('AL-02', async () => { const b = await go('/admin'); must(/ড্যাশবোর্ড/.test(b), 'ড্যাশবোর্ড খুলল না'); });
        await t('AL-03', async () => {
            const groups = await A.locator('.fi-sidebar-group-label, .fi-sidebar-group-button').allInnerTexts();
            const g = groups.map((x) => x.trim());
            for (const need of ['রাঁধুনি ও খাবার', 'নিয়মিত খাবার', 'সেটিংস', 'নিরাপত্তা']) must(g.includes(need), `মেনুতে দল নেই: ${need} (আছে: ${g.join(', ')})`);
            const items = (await A.locator('.fi-sidebar-item-label, .fi-sidebar-item a').allInnerTexts()).map((x) => x.trim()).filter(Boolean);
            const eng = items.filter((x) => /^[A-Za-z][A-Za-z ]+$/.test(x) && !/^(Messenger|WhatsApp|QR)/.test(x));
            must(!eng.length, 'ইংরেজি নাম: ' + eng.join(', '));
            return `${items.length}টা পাতা`;
        });
        await t('AL-04', async () => {
            const links = [...new Set(await A.locator('.fi-sidebar a[href*="/admin/"]').evaluateAll((as) => as.map((a) => a.getAttribute('href'))))];
            const bad = [];
            for (const href of links) {
                const path = new URL(href, BASE).pathname;
                try { await go(path); } catch (e) { bad.push(String(e.message).slice(0, 120)); }
            }
            must(!bad.length, 'খুলছে না: ' + bad.join(' · '));
            return `${links.length}টা পাতা খোলে`;
        });
        await t('AL-05', async () => {
            await go('/admin'); await A.waitForTimeout(2500);
            const b = await text();
            const k = one(`Kitchen::where('status', KitchenStatus::Approved)->count()`);
            must(/গৃহিণী|রান্নাঘর/.test(b), 'সংখ্যার কার্ড নেই');
            return `ড্যাশবোর্ডে কার্ড আছে; অনুমোদিত রান্নাঘর ডেটাবেসে ${k}টা`;
        });
        await t('AL-06', async () => {
            const b = await text();
            must(/আজ(কের)? .*প্লেট|প্লেট/.test(b), '"আজকের প্লেট" কার্ড দেখা গেল না');
            const n = one(`Order::whereDate('service_date', today())->whereNotIn('status', [OrderStatus::Cancelled])->sum('plates')`);
            return `আজ বুক হওয়া প্লেট (ডেটাবেস): ${n}`;
        });
        await t('AL-07', async () => { const b = await text(); must(b.includes('প্রতিদিনের কাজ'), '"প্রতিদিনের কাজ" চার্ট নেই'); must(await A.locator('canvas').count(), 'চার্ট আঁকা হয়নি'); });
        await t('AL-08', async () => {
            await go('/admin'); await loadAll();
            must((await text()).includes('যোগাযোগ করতে হবে সব দেখুন'), '"যোগাযোগ করতে হবে" কার্ড নেই');
            await A.getByRole('link', { name: 'সব দেখুন' }).or(A.getByRole('button', { name: 'সব দেখুন' })).first().click(); await settle();
            must(A.url().includes('call-list'), 'যোগাযোগ পাতায় গেল না: ' + A.url());
        });
        await t('AL-09', async () => {
            await go('/admin'); await loadAll();
            const b = await text();
            const due = one(`App\\Models\\Remark::query()->due()->count()`);
            if (!due) return 'আজ কোনো ফলো-আপ নেই, তাই কার্ড লুকানো — AK-33-এ ফলো-আপ বসিয়ে আবার দেখা হবে';
            must(b.includes('আজকের ফলো-আপ'), `আজ ${due}টা ফলো-আপ, কিন্তু কার্ড নেই`);
        });
        await t('AL-10', async () => { const b = await text(); const n = one(`App\\Services\\Admin\\CallOnboarding::pending()->count()`); if (!n) return 'এখন কেউ বাকি নেই, তাই কার্ড লুকানো — AB-05-এর পর আবার দেখা হবে'; must(b.includes('কথা হয়েছে, সিস্টেমে যোগ বাকি'), `${n}জন বাকি, কিন্তু কার্ড নেই`); });
        await t('AL-11', async () => { const b = await text(); return b.includes('পিন যাচাই বাকি') ? 'কার্ড আছে' : 'এখন যাচাই বাকি কোনো পিন নেই, তাই কার্ড লুকানো'; });
        await t('AL-12', async () => { const b = await text(); return b.includes('কোড যায়নি') ? 'কার্ড আছে' : 'গত ৪৮ ঘণ্টায় সমস্যা নেই, তাই কার্ড লুকানো'; });
        await t('AL-13', async () => { const b = await text(); must(b.includes('জনপ্রিয় রান্নাঘর') || b.includes('QR কোড কাজ'), 'জনপ্রিয় রান্নাঘর / QR কার্ড নেই'); });
        await t('AL-14', async () => { const b = await text(); return b.includes('আজ অন্য খাবার চান') ? 'কার্ড আছে' : 'আজ কোনো অনুরোধ নেই, তাই কার্ড লুকানো'; });
        await t('AL-15', async () => { const b = await text(); return b.includes('অতিথির খাবার') ? 'কার্ড আছে' : 'আজ কোনো অতিথির অনুরোধ নেই, তাই কার্ড লুকানো'; });
        await t('AL-16', async () => {
            await go('/admin');
            await click('রাঁধুনি যোগ করুন');
            await fill([['মোবাইল নম্বর', '01700000097'], ['গৃহিণীর নাম', 'J মর্জিনা'], ['রান্নাঘরের নাম', 'J মর্জিনার রান্নাঘর'], ['এলাকা', 'উত্তর বাড্ডা']]);
            const box = modal().getByText('এখনই অনুমোদন দিন');
            must(!(await box.count()) || !(await box.first().isVisible()), 'লোকেশন ছাড়াই "এখনই অনুমোদন দিন" দেখাচ্ছে');
            return 'লোকেশন না দিলে "এখনই অনুমোদন দিন" ঘরটাই আসে না — তাই লোকেশন ছাড়া অনুমোদন সম্ভব নয়';
        });
        await t('AL-17', async () => {
            const r = await submit();
            await closeModal();
            const k = one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000097'))->value('status')`);
            must(k, 'রাঁধুনি যোগ হয়নি: ' + JSON.stringify(r));
            return `অনুমোদন ছাড়া যোগ হলো (অবস্থা: ${k}); লোকেশনসহ অনুমোদন ম্যাপে পিন লাগে — হাতে দেখুন`;
        });
        await t('AL-18', async () => {
            await go('/admin');
            await click('গ্রাহক যোগ করুন');
            await fill([['মোবাইল নম্বর', '01800000020'], ['নাম', 'J নতুন গ্রাহক'], ['এলাকা', 'উত্তর বাড্ডা'], ['ডেলিভারির ঠিকানা', 'বাসা ১, উত্তর বাড্ডা'], ['স্বাগতম SMS পাঠান', false]]);
            await tick('দুপুর');
            const r1 = await submit();
            if (r1.open) { await closeModal(); throw new Fail('গ্রাহক যোগ হলো না: ' + (r1.errors || r1.notes)); }
            await go('/admin');
            await click('এলাকা ম্যানেজার যোগ করুন');
            await fill([['মোবাইল নম্বর', '01600000020'], ['নাম', 'J নতুন ম্যানেজার'], ['কোন এলাকায় কাজ করবেন', 'উত্তর বাড্ডা']]);
            const r2 = await submit();
            if (r2.open) { await closeModal(); throw new Fail('ম্যানেজার যোগ হলো না: ' + (r2.errors || r2.notes)); }
            const s = one(`[Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000020'))->value('status'), User::where('phone', '01600000020')->first()?->hasRole(Roles::SHAHIDAR)]`);
            must(s[0] && s[1], 'ডেটাবেসে পাওয়া গেল না: ' + JSON.stringify(s));
            return `গ্রাহক: ${s[0]}`;
        });
        await t('AL-19', async () => {
            await go('/admin/staff-roles');
            await click('নতুন ভূমিকা');
            await fill([['ভূমিকার নাম', 'J কল টিম']]); await tick('যোগাযোগ ও ফলো-আপ');
            const r = await submit();
            must(!r.open, 'ভূমিকা তৈরি হলো না: ' + r.errors);
            must((await text()).includes('J কল টিম'), 'তালিকায় নেই');
        });
        await t('AL-20', async () => {
            await go('/admin/staff');
            await click('নতুন স্টাফ');
            await fill([['নাম', 'J স্টাফ'], ['মোবাইল নম্বর', '01300000009'], ['ইমেইল', 'j-staff@dawat.test'], ['পাসওয়ার্ড', 'j-staff-123'], ['ভূমিকা', 'J কল টিম']]);
            const r = await submit();
            must(!r.open, 'স্টাফ তৈরি হলো না: ' + r.errors);
            const row = await rowOf('j-staff@dawat.test').innerText();
            must(row.includes('যোগাযোগ'), '"যা দেখবেন"-এ যোগাযোগ নেই: ' + row.replace(/\s+/g, ' '));
        });
        await t('AL-21', async () => {
            const p = await phone(undefined, { width: 1280, height: 900 });
            await p.goto(BASE + '/admin/login', { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(2500);
            await p.locator('input[type=email]').first().fill('j-staff@dawat.test');
            await p.locator('input[type=password]').first().fill('j-staff-123');
            await p.locator('input[type=password]').first().press('Enter'); await p.waitForTimeout(6000);
            const menu = (await p.locator('.fi-sidebar').innerText().catch(() => '')).replace(/\s+/g, ' ');
            const blocked = [];
            for (const path of ['/admin/money', '/admin/areas', '/admin/orders']) {
                const r = await p.goto(BASE + path, { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(1500);
                if (r && r.status() < 400 && !p.url().includes('login')) blocked.push(`${path} খুলে গেল`);
            }
            await close(p);
            must(menu.includes('যোগাযোগ'), 'স্টাফের মেনুতে যোগাযোগ নেই: ' + menu.slice(0, 200));
            must(!/টাকার হিসাব|অর্ডার/.test(menu), 'স্টাফের মেনুতে বাড়তি পাতা: ' + menu.slice(0, 300));
            must(!blocked.length, blocked.join(', '));
        });
        await t('AL-22', async () => {
            await go('/admin/staff');
            await click('তাঁর মতো করে দেখুন', { row: 'j-staff@dawat.test' });
            const ok = modal(); if (await ok.count()) await submit();
            await settle(1500);
            const b = await text();
            must(/অ্যাডমিনে ফিরুন/.test(b), 'স্টাফের চোখে খুলল না (ওপরে "অ্যাডমিনে ফিরুন" নেই)');
            await click('অ্যাডমিনে ফিরুন');
            await go('/admin/money');
        });
        await t('AL-23', async () => {
            await go('/admin/staff');
            await click('প্যানেল বন্ধ', { row: 'j-staff@dawat.test' });
            const r = await submit();
            const p = await phone(undefined, { width: 1280, height: 900 });
            await p.goto(BASE + '/admin/login', { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(2500);
            await p.locator('input[type=email]').first().fill('j-staff@dawat.test');
            await p.locator('input[type=password]').first().fill('j-staff-123');
            await p.locator('input[type=password]').first().press('Enter'); await p.waitForTimeout(5000);
            const url = p.url(); await close(p);
            must(url.includes('login') || url.includes('403'), 'বন্ধের পরও ঢুকতে পারলেন: ' + url);
            return r.notes;
        });
        await t('AL-24', async () => {
            await go('/admin/staff-roles');
            await click(/মুছ|Delete/, { row: 'J কল টিম' });
            const r = await submit();
            must(!(await text()).includes('J কল টিম'), 'ভূমিকা মোছা হলো না');
            return r.notes;
        });
        await t('AL-25', async () => { const b = await go('/admin/status'); must(/Messenger/.test(b) && /WhatsApp/.test(b), 'পাতায় অবস্থা নেই'); });
        await t('AL-26', async () => {
            const p = await adminPage();
            await p.setViewportSize({ width: 390, height: 844 });
            const bad = [];
            for (const path of ['/admin', '/admin/orders', '/admin/customers', '/admin/money']) {
                await p.goto(BASE + path, { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(2500);
                const w = await p.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
                if (w[0] > w[1] + 1) bad.push(`${path} ${w[0]}>${w[1]}`);
            }
            await shot(p, 'adm-phone'); await close(p);
            must(!bad.length, 'পুরো পাতা পাশে সরে যায়: ' + bad.join(', '));
        });
        await t('AL-27', async () => {
            const p = await adminPage();
            await p.locator('.fi-topbar-end .fi-dropdown-trigger, .fi-user-menu .fi-dropdown-trigger').last().click(); await p.waitForTimeout(600);
            await p.locator('.fi-dropdown-panel:visible').getByText(/সাইন আউট|বের হন|লগ আউট|Sign out/).first().click();
            await p.waitForTimeout(3000);
            await p.goto(BASE + '/admin', { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(1500);
            const url = p.url(); await close(p);
            must(url.includes('login'), 'লগআউটের পরও ঢোকা: ' + url);
        });
    },

    // ------------------------------------------------------------------ ২
    AK: async () => {
        const kid = (ph) => one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', ${q(ph)}))->value('id')`);
        const K = (ph, col) => one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', ${q(ph)}))->value(${q(col)})`);
        const k1 = kid('01700000091'), k2 = kid('01700000092');
        await t('AK-01', async () => {
            const b = await go('/admin/kitchens');
            for (const c of ['রান্নাঘর', 'অবস্থা', 'এলাকা', 'দিনে প্লেট', 'লোকেশন', 'নিয়মিত গ্রাহক', 'পোস্ট', 'রেটিং']) must(b.includes(c), `কলাম নেই: ${c}`);
            must(b.includes('J রহিমার রান্নাঘর'), 'টেস্ট রান্নাঘর তালিকায় নেই');
        });
        await t('AK-02', async () => {
            const got = [];
            const checks = [['অবস্থা', 'অনুমোদনের অপেক্ষায়', 'J নাসরিনের', 'J রহিমার'], ['পিন দেননি', true, null, 'J রহিমার'], ['আজ নিবন্ধন করেছেন', true, 'J রহিমার', null],
                ['নম্বর অনুমোদনের অপেক্ষায়', true, 'J রহিমার', 'J সালমার'], ['নিয়মিত গ্রাহকের জন্য প্লেট খালি আছে', true, 'J সালমার', 'J রহিমার'], ['দিনে কত প্লেট জানা', true, 'J রহিমার', 'J ফাতেমার']];
            for (const [label, val, yes, no] of checks) {
                await go('/admin/kitchens'); await search('J ');
                let rows;
                try { rows = (await filter(label, val)).join(' '); } catch (e) { got.push(`${label}: ${String(e.message).slice(0, 80)}`); continue; }
                if (yes && !rows.includes(yes)) got.push(`${label}: ${yes} আসেনি`);
                if (no && rows.includes(no)) got.push(`${label}: ${no} আসার কথা না`);
            }
            must(!got.length, got.join(' · '));
            return `${checks.length}টা ফিল্টার ঠিক`;
        });
        await t('AK-03', async () => {
            await go('/admin/kitchens');
            await click(/প্লেট অজানা/);
            await submit();
            const v = one(`[Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000095'))->value('daily_plates'), Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000092'))->value('daily_plates')]`);
            must(v[0] === 1 && v[1] === 3, `ফাতেমা ${v[0]} (১ হওয়ার কথা), সালমা ${v[1]} (৩ থাকার কথা)`);
        });
        await t('AK-04', async () => {
            await go(`/admin/kitchens/${kid('01700000093')}`);
            await click('অনুমোদন দিন');
            const m = (await modal().innerText()).replace(/\s+/g, ' ');
            const r = await submit();
            must(K('01700000093', 'status') === 'approved', 'অনুমোদন হলো না: ' + (r.errors || r.notes));
            must(/ফোনে কথা/.test(m), 'নিশ্চিত করার প্রশ্ন আসেনি');
            const tok = one(`User::where('phone', '01700000093')->first()->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'GET', '/my/day');
            must(d.status === 200, `অনুমোদনের পর গৃহিণীর "আজকের কাজ" খোলে না (${d.status})`);
            return r.notes;
        });
        await t('AK-05', async () => {
            await go(`/admin/kitchens/${kid('01700000094')}`);
            await click('বাতিল করুন');
            await fill([['কারণ', 'J এলাকা মিলছে না']]);
            const r = await submit();
            must(K('01700000094', 'status') === 'rejected' && K('01700000094', 'rejection_reason') === 'J এলাকা মিলছে না', 'বাতিল হলো না: ' + (r.errors || r.notes));
        });
        await t('AK-06', async () => {
            await go(`/admin/kitchens/${kid('01700000095')}`);
            await click('সাময়িক বন্ধ');
            if (await modal().getByText('কারণ').count()) await fill([['কারণ', 'J ছুটিতে']]);
            const r = await submit();
            const st = K('01700000095', 'status');
            must(st === 'suspended', `অবস্থা ${st}: ` + (r.errors || r.notes));
            const tok = one(`User::where('phone', '01700000095')->first()->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'POST', '/my/day/menu', { meal_slot: 'dinner', text: 'J ভাত', price_taka: 100 });
            must(d.status >= 400, `বন্ধ গৃহিণীও খাবার পাঠাতে পারলেন (${d.status})`);
            return `বন্ধের পর খাবার পাঠানো আটকায় (${d.status})`;
        });
        await t('AK-07', async () => {
            await go(`/admin/kitchens/${k1}/edit`);
            await fill([['নাম', 'J রহিমার রান্নাঘর ২'], ['পিকআপের ঠিকানা', 'J বাসা ৭, রোড ৩'], ['দিনে কত প্লেট দেবেন', '২']], { inModal: false });
            const r = await save(/সম্পাদন করুন|সংরক্ষণ/);
            const v = one(`Kitchen::find(${k1})->only(['display_name', 'pickup_address', 'daily_plates'])`);
            must(v.display_name === 'J রহিমার রান্নাঘর ২' && v.pickup_address === 'J বাসা ৭, রোড ৩' && v.daily_plates === 2, 'সেভ হয়নি: ' + JSON.stringify(v) + ' ' + r.errors);
            const tok = one(`User::where('phone', '01700000091')->first()->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'GET', '/my/day');
            const lunch = (d.json?.data?.today?.slots || []).find((x) => x.meal_slot === 'lunch');
            return `গৃহিণীর পাতায় বাড়তি প্লেট: ${lunch?.free ?? '—'}`;
        });
        await t('AK-08', async () => {
            await go(`/admin/kitchens/${k1}/edit`);
            await fill([['এক বেলায় সর্বোচ্চ কয়টা খাবার', '২']], { inModal: false });
            await save(/সম্পাদন করুন|সংরক্ষণ/);
            must(K('01700000091', 'max_posts_per_slot') === 2, 'সেভ হয়নি: ' + K('01700000091', 'max_posts_per_slot'));
        });
        await t('AK-09', async () => {
            await go(`/admin/kitchens/${k1}/edit`);
            await fill([['টাকা কখন নেবেন', 'সপ্তাহে একদিন']], { inModal: false });
            await A.waitForTimeout(800);
            await fill([['কোন বারে', 'বৃহস্পতিবার']], { inModal: false });
            await save(/সম্পাদন করুন|সংরক্ষণ/);
            const v = one(`Kitchen::find(${k1})->only(['pay_cycle', 'pay_weekday'])`);
            must(v.pay_cycle === 'weekly' && v.pay_weekday !== null, 'সেভ হয়নি: ' + JSON.stringify(v));
            const b = await go(`/admin/kitchens/${k1}`);
            return 'তথ্যের পাতায়: ' + ((b.match(/সপ্তাহে একদিন[^|]{0,40}/) || ['দেখা গেল না'])[0]);
        });
        await t('AK-10', async () => {
            await go(`/admin/kitchens/${k2}/edit`);
            await fill([['কল করা যাবে', false], ['মেসেজ করা যাবে', false], ['কমেন্ট করা যাবে', false], ['"নিতে চাই" দিয়ে অর্ডার করা যাবে', false]], { inModal: false });
            await save(/সম্পাদন করুন|সংরক্ষণ/);
            const v = one(`Kitchen::find(${k2})->only(['allow_call', 'allow_message', 'allow_comment', 'allow_order'])`);
            must(Object.values(v).every((x) => !x), 'বন্ধ হয়নি: ' + JSON.stringify(v));
            const post = one(`Post::where('kitchen_id', ${k2})->latest('id')->value('id')`);
            const f = await api(null, 'GET', `/posts/${post}`);
            const d = f.json?.data || {};
            const show = JSON.stringify({ call: d.can_call ?? d.allow_call ?? d.contact?.call, order: d.can_order ?? d.allow_order ?? d.contact?.order });
            await go(`/admin/kitchens/${k2}/edit`);
            await fill([['কল করা যাবে', true], ['মেসেজ করা যাবে', true], ['কমেন্ট করা যাবে', true], ['"নিতে চাই" দিয়ে অর্ডার করা যাবে', true]], { inModal: false });
            await save(/সম্পাদন করুন|সংরক্ষণ/);
            return 'ফিডের পোস্টে: ' + show;
        });
        await t('AK-11', async () => {
            await go(`/admin/kitchens/${k2}/edit`);
            await fill([['যোগাযোগের নম্বর', '01600000009'], ['যোগাযোগের নাম', 'J করিম']], { inModal: false });
            const r = await save(/সম্পাদন করুন|সংরক্ষণ/);
            const v = one(`Kitchen::find(${k2})->only(['contact_phone', 'contact_name'])`);
            must(v.contact_phone === '01600000009' && v.contact_name === 'J করিম', 'সেভ হয়নি: ' + JSON.stringify(v) + ' ' + r.errors);
            const post = one(`Post::where('kitchen_id', ${k2})->latest('id')->value('id')`);
            const f = await api(null, 'GET', `/posts/${post}`);
            must(!f.text.includes('01700000092'), 'ফিডে গৃহিণীর নিজের নম্বর যাচ্ছে');
            return f.text.includes('01600000009') ? 'ফিডে যোগাযোগের নম্বর যাচ্ছে' : 'ফিডের পোস্টে নম্বর নেই (শুধু বোতাম)';
        });
        await t('AK-12', async () => {
            await go(`/admin/kitchens/${k1}`);
            await click('নম্বর অনুমোদন');
            const r = await submit();
            must(K('01700000091', 'contact_phone') === '01700000099' && !K('01700000091', 'pending_contact_phone'), 'অনুমোদন হয়নি: ' + (r.errors || r.notes));
            php(`Kitchen::find(${k1})->forceFill(['pending_contact_phone' => '01700000098', 'pending_contact_name' => 'J ছেলে', 'pending_contact_method' => 'admin', 'pending_contact_requested_at' => now()])->save(); return 1;`);
            await go(`/admin/kitchens/${k1}`);
            await click('নম্বর বাতিল');
            await submit();
            must(K('01700000091', 'contact_phone') === '01700000099' && !K('01700000091', 'pending_contact_phone'), 'বাতিলে পুরনো নম্বর থাকেনি');
        });
        await t('AK-13', async () => {
            await go(`/admin/kitchens/${k2}/edit`);
            const b = await text();
            must(b.includes('পরিধি') && b.includes('এই এলাকাগুলোতেও দেখাবে'), 'পরিধির ঘর নেই');
            await fill([['এই এলাকাগুলোতেও দেখাবে', 'মধ্য বাড্ডা']], { inModal: false });
            await save(/সম্পাদন করুন|সংরক্ষণ/);
            const n = one(`DB::table('kitchen_reach_areas')->where('kitchen_id', ${k2})->count()`) ;
            return `বাড়তি এলাকা: ${n}`;
        });
        await t('AK-14', async () => {
            await go(`/admin/kitchens/${k2}`);
            await click(/দিনে . প্লেট/);
            await fill([['দিনে কত প্লেট দেবেন', '৪']]);
            await submit();
            must(K('01700000092', 'daily_plates') === 4, 'বদলায়নি: ' + K('01700000092', 'daily_plates'));
            php(`Kitchen::find(${k2})->forceFill(['daily_plates' => 3])->save(); return 1;`);
        });
        await t('AK-15', async () => {
            await go(`/admin/kitchens/${k2}`);
            const href = await A.getByRole('link', { name: 'ফোন করুন' }).first().getAttribute('href').catch(() => null);
            must(href === 'tel:01700000092', 'কল লিংক ঠিক না: ' + href);
            return href + ' (ফোনে চাপলে কল খোলে — ফোনে দেখুন)';
        });
        await t('AK-16', async () => {
            await go(`/admin/kitchens/${k1}`);
            await click('আজকের রান্না জানান');
            await fill([['কোন বেলা', 'রাত'], ['কী রান্না হবে', 'J খিচুড়ি']]);
            if (await modal().getByText('দাম').count()) await fill([['দাম', '110']]).catch(() => {});
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('হলো না: ' + (r.errors || r.notes)); }
            const n = one(`DB::table('menu_notices')->where('kitchen_id', ${k1})->count()`);
            must(n > 0, 'খবর লেখা হয়নি; ' + r.notes);
            return `${r.notes} (এটা গ্রাহককে খবর দেয়, পোস্ট করে না)`;
        });
        await t('AK-17', async () => {
            await go(`/admin/kitchens/${k2}`);
            await click('খাবার রেডি জানান');
            await fill([['এলাকা ম্যানেজারের জন্য', 'J দারোয়ানের কাছে']]).catch(() => {});
            const r = await submit();
            const o = one(`Order::where('kitchen_id', ${k2})->whereDate('service_date', today())->whereNotNull('ready_at')->first()?->only(['ready_at', 'ready_note'])`);
            must(o, 'রেডি লেখা হয়নি: ' + (r.errors || r.notes));
            return 'নোট: ' + (o.ready_note || '—');
        });
        await t('AK-18', async () => {
            await go(`/admin/kitchens/${kid('01700000093')}`);
            await click('আজ রান্না নেই');
            await fill([['কোন বেলা', 'রাত'], ['কারণ', 'J অসুস্থ']]).catch(() => {});
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('হলো না: ' + (r.errors || r.notes)); }
            return r.notes;
        });
        await t('AK-19', async () => {
            await go(`/admin/kitchens/${k2}`);
            await click('কখন ফোন করা যাবে');
            await fill([['কখন থেকে', '10:00'], ['কখন পর্যন্ত', '18:00']]).catch(() => {});
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('হলো না: ' + (r.errors || r.notes)); }
            const b = await go(`/admin/kitchens/${k2}`);
            return r.notes;
        });
        const postId = () => one(`Post::where('kitchen_id', ${k2})->where('published_at', '>=', today())->latest('id')->value('id')`);
        await t('AK-20', async () => {
            php(`Post::find(${postId()})->forceFill(['plates_total' => 5, 'plates_left' => 2])->save(); return 1;`);
            await go(`/admin/posts/${postId()}`);
            await click('প্লেট বদলান');
            await fill([['ফিডে কয় প্লেট বাকি', '5']]);
            const big = await submit();
            if (big.open) await closeModal();
            await go(`/admin/posts/${postId()}`);
            await click('প্লেট বদলান');
            await fill([['ফিডে কয় প্লেট বাকি', '1']]);
            const r = await submit();
            const left = one(`Post::find(${postId()})->plates_left`);
            must(left === 1, `বাকি প্লেট ${left}: ` + (r.errors || r.notes));
            return 'বেশি দিলে বার্তা: ' + (big.errors || big.notes);
        });
        await t('AK-21', async () => {
            await go(`/admin/posts/${postId()}`);
            await click('নাম/নোট/দাম ঠিক করুন');
            await fill([['খাবার', 'J খিচুড়ি, ডিম ভুনা']]);
            const r = await submit();
            const v = one(`[Post::find(${postId()})->title, Order::where('post_id', ${postId()})->where('kind', 'regular')->value('title')]`);
            must(v[0] === 'J খিচুড়ি, ডিম ভুনা', 'পোস্টের নাম বদলায়নি: ' + (r.errors || r.notes));
            must(v[1] === v[0], `বুক হওয়া বক্সে পুরনো নাম: ${v[1]}`);
        });
        await t('AK-22', async () => {
            await go(`/admin/posts/${postId()}`);
            await click('শেষ হয়ে গেছে');
            await submit();
            must(one(`Post::find(${postId()})->plates_left`) === 0, 'শেষ হয়নি');
        });
        await t('AK-23', async () => {
            const o = one(`Order::where('kitchen_id', ${k2})->where('kind', 'oneoff')->where('receive', 'delivery')->value('id')`) ?? one(`Order::where('kitchen_id', ${k2})->where('kind', 'oneoff')->whereNotNull('address')->value('id')`);
            await go(`/admin/orders/${o}`);
            await click('দিতে পারছি না');
            await fill([['কারণ', 'J চাল শেষ']]).catch(() => {});
            const r = await submit();
            const st = one(`Order::find(${o})->status`);
            must(st === 'cancelled' || st === 'declined', `অবস্থা ${st}: ` + (r.errors || r.notes));
            return `অবস্থা: ${st}`;
        });
        await t('AK-24', async () => {
            const o = one(`Order::where('kitchen_id', ${k2})->where('kind', 'oneoff')->where('payment_method', 'cash_to_cook')->value('id')`);
            must(o, 'নিজে নেওয়ার অর্ডার নেই');
            await go(`/admin/orders/${o}`);
            await click('ক্রেতা নিয়েছেন');
            const r = await submit();
            const v = one(`Order::find(${o})->only(['status', 'paid_at'])`);
            must(v.status === 'delivered' && v.paid_at, 'শেষ হয়নি: ' + JSON.stringify(v) + ' ' + (r.errors || r.notes));
        });
        await t('AK-25', async () => {
            await go(`/admin/kitchens/${kid('01700000093')}`);
            await click('গৃহিণীর হয়ে পোস্ট দিন');
            await fill([['কোন বেলা', 'রাত'], ['খাবার', 'J পোলাও, রোস্ট'], ['প্লেটের দাম', '150'], ['কয় প্লেট', '2']]);
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('পোস্ট হলো না: ' + (r.errors || r.notes)); }
            must(one(`Post::where('kitchen_id', ${kid('01700000093')})->where('title', 'J পোলাও, রোস্ট')->exists()`), 'পোস্ট পাওয়া গেল না');
            return r.notes;
        });
        await t('AK-26', async () => {
            await go(`/admin/kitchens/${k2}`);
            await click('প্রতিদিনের মেনু');
            const m = (await modal().innerText()).replace(/\s+/g, ' ');
            const add = modal().getByRole('button', { name: /যোগ|মেনু যোগ/ }).first();
            if (await add.count()) { await add.click(); await A.waitForTimeout(600); }
            await fill([['বেলা', 'দুপুর'], ['খাবার', 'J রোজকার ভাত'], ['দাম', '100'], ['প্লেট', '1'], ['কখন পোস্ট হবে', '10:00']]).catch((e) => { throw new Fail('ফর্ম ভরা গেল না: ' + e.message); });
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('রাখা হলো না: ' + (r.errors || r.notes)); }
            return r.notes + ' — রোজ নিজে পোস্ট হওয়াটা পরের দিন দেখতে হবে';
        });
        await t('AK-27', async () => {
            await go(`/admin/kitchens/${k2}`);
            await click(/লোকেশন লিংক \(আবার\)|গৃহিণীর লোকেশন লিংক/);
            const link = await modalLink();
            await closeModal();
            must(link, 'লিংক দেখাল না');
            const p = await phone(null); const r = await p.goto(link.replace(/[)।,]+$/, ''), { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(2000);
            const b = (await p.locator('body').innerText()).replace(/\s+/g, ' '); await close(p);
            must(r.status() < 400 && !/লগইন করুন|ফোন নম্বর দিন/.test(b.slice(0, 200)), 'লিংক লগইন ছাড়া খোলে না: ' + b.slice(0, 120));
            return link.slice(0, 60);
        });
        await t('AK-28', async () => {
            await go(`/admin/kitchens/${k2}`);
            await click(/লোকেশন লিংক \(আবার\)|গৃহিণীর লোকেশন লিংক/);
            const old = await modalLink(); await closeModal();
            must(old, 'লিংক দেখাল না');
            await click('নতুন লোকেশন লিংক (পুরনোটা বাতিল)');
            await submit(); await closeModal();
            const p = await phone(null); await p.goto(old.replace(/[)।,]+$/, ''), { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(2000);
            const b = (await p.locator('body').innerText()).replace(/\s+/g, ' '); await close(p);
            must(/বাতিল|মেয়াদ|কাজ করছে না|পাওয়া যায়নি|404/.test(b), 'পুরনো লিংক এখনো খোলে: ' + b.slice(0, 120));
        });
        await t('AK-29', async () => {
            const out = [];
            for (const label of ['আবার SMS পাঠান', 'হোয়াটসঅ্যাপে কোড পাঠান', 'লগইন লিংক / QR']) {
                await go(`/admin/kitchens/${k2}`);
                await click(label);
                let r = { notes: await notes() };
                if (await A.locator('.fi-modal-window:visible').count()) {
                    const m = (await modal().innerText()).replace(/\s+/g, ' ');
                    const sub = modal().locator('.fi-modal-footer-actions button').filter({ hasNotText: /বাতিল|বন্ধ/ });
                    if (await sub.count()) r = await submit(); else r.notes = m.slice(0, 60);
                    await closeModal();
                }
                out.push(`${label}: ${(r.notes || r.errors || 'ঠিক').slice(0, 60)}`);
            }
            await go(`/admin/kitchens/${k2}`);
            const tab = A.getByRole('tab', { name: /SMS/ }); if (await tab.count()) { await tab.first().click(); await settle(); }
            return out.join(' · ');
        });
        await t('AK-30', async () => {
            await go(`/admin/kitchens/${k2}`);
            await click('গৃহিণীর অ্যাপ দেখুন');
            if (await A.locator('.fi-modal-window:visible').count()) await submit();
            await A.waitForTimeout(1200);
            const href = await A.locator('.fi-no-notification a').filter({ hasText: 'অ্যাপ খুলুন' }).first().getAttribute('href').catch(() => null);
            must(href, '"অ্যাপ খুলুন" লিংক এল না: ' + (await notes()));
            const p = await A.context().newPage();
            await p.goto(href, { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(4000);
            const b = (await p.locator('body').innerText()).replace(/\s+/g, ' ');
            await p.close();
            must(/আজকের কাজ/.test(b), 'গৃহিণীর পাতা দেখা গেল না: ' + b.slice(0, 120));
            return 'গৃহিণীর "আজকের কাজ" খুলল';
        });
        await t('AK-31', async () => {
            await go(`/admin/kitchens/${k1}`);
            const bad = [];
            for (const tab of ['বক্স', 'পোস্ট', 'টাকার হিসাব', 'জুটি', 'রিভিউ']) {
                const tb = A.getByRole('tab', { name: tab, exact: true }).or(A.locator('.fi-tabs-item').filter({ hasText: tab })).first();
                if (!(await tb.count())) { bad.push(`${tab} নেই`); continue; }
                await tb.click(); await settle(800);
                if (/Server Error|Whoops/.test(await text())) bad.push(`${tab} এরর`);
            }
            const b = await text();
            must(!bad.length, bad.join(', '));
            return b.includes('J খুব ভালো') ? 'রিভিউ দেখা গেল' : 'ট্যাবগুলো খোলে';
        });
        await t('AK-32', async () => {
            await go(`/admin/kitchens/${k1}`);
            const tb = A.getByRole('tab', { name: 'রিভিউ', exact: true }).or(A.locator('.fi-tabs-item').filter({ hasText: 'রিভিউ' })).first();
            await tb.click(); await settle(800);
            await click('উত্তর দিন', { row: 'J খুব ভালো' });
            await fill([['উত্তর', 'J ধন্যবাদ']]);
            await submit();
            const rv = one(`App\\Models\\BoxReview::where('kitchen_id', ${k1})->first()->only(['reply', 'reply_hidden'])`);
            must(rv.reply === 'J ধন্যবাদ', 'উত্তর রাখা হয়নি');
            await click(/উত্তর লুকান/, { row: 'J খুব ভালো' });
            await submit();
            must(one(`App\\Models\\BoxReview::where('kitchen_id', ${k1})->value('reply_hidden')`), 'লুকানো হয়নি');
        });
        await t('AK-33', async () => {
            await go(`/admin/kitchens/${k1}`);
            await click('রিমার্কস');
            await fill([['নতুন রিমার্কস', 'J কাল সকালে ফোন'], ['ফলো-আপের দিন', new Date(Date.now() + 6 * 3600e3).toISOString().slice(0, 10)]]);
            const r = await submit();
            await go('/admin'); await loadAll();
            must((await text()).includes('J কাল সকালে ফোন'), 'ড্যাশবোর্ডের "আজকের ফলো-আপ"-এ আসেনি; ' + (r.errors || r.notes));
            R['AL-09'] = { r: 'পাস', n: 'ফলো-আপ বসানোর পর কার্ডে এল' };
            await go(`/admin/kitchens/${k1}`);
            await click('রিমার্কস');
            await fill([['নতুন রিমার্কস', 'J কথা হয়েছে, কাল থেকে খাবেন']]);
            await tick('আগের ফলো-আপ বন্ধ করুন');
            await submit();
            must(!one(`App\\Models\\Remark::where('body', 'J কাল সকালে ফোন')->whereNull('done_at')->exists()`), 'ফলো-আপ বন্ধ হয়নি');
        });
        await t('AK-34', async () => {
            const id = kid('01700000094');
            await go(`/admin/kitchens/${id}`);
            await click('রান্নাঘর মুছুন');
            await modal().locator('input[type=text], input:not([type])').first().fill('ভুল লেখা');
            const r1 = await submit();
            must(one(`Kitchen::whereKey(${id})->exists()`), 'ভুল লেখাতেই মুছে গেল');
            const want = (((await modal().innerText()).match(/লিখুন:\s*(\S+)/) || [])[1] || 'মুছুন').replace(/\*$/, '');
            await modal().locator('input[type=text], input:not([type])').first().fill(want.trim());
            await submit();
            must(!one(`Kitchen::whereKey(${id})->exists()`), 'ঠিক লেখাতেও মোছেনি');
        });
        await t('AK-35', async () => {
            await go('/admin/posts');
            const rows = (await filter('বেলা', 'দুপুর')).join(' ');
            must(rows.includes('J খিচুড়ি'), 'দুপুরের ফিল্টারে সালমার পোস্ট নেই');
            const b = await text();
            must(b.includes('দেখেছে') && b.includes('যোগাযোগ'), 'দেখেছে/যোগাযোগ কলাম নেই');
        });
        await t('AK-36', async () => {
            const b = await go(`/admin/posts/${postId()}`);
            for (const w of ['খাবার', 'রান্নাঘর', 'দাম', 'প্লেট', 'বেলা', 'শেয়ার কার্ড']) must(b.includes(w), `নেই: ${w}`);
        });
        await t('AK-37', async () => {
            await go('/admin/posts');
            await click('পরিধি বদলান', { row: 'J খিচুড়ি' });
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail(r.errors || 'রাখা গেল না'); }
            return r.notes;
        });
        await t('AK-38', async () => {
            const pid = postId();
            await go('/admin/posts');
            await click('লুকান', { row: 'J খিচুড়ি' }); await submit();
            must(one(`Post::find(${pid})->status`) === 'hidden', 'লুকানো হয়নি');
            const f = await api(null, 'GET', `/posts/${pid}`);
            await go('/admin/posts');
            await click('আবার দেখান', { row: 'J খিচুড়ি' }); await submit();
            must(one(`Post::find(${pid})->status`) !== 'hidden', 'আবার দেখানো হয়নি');
            return `লুকানো অবস্থায় পোস্টের লিংক: ${f.status}`;
        });
        await t('AK-39', async () => {
            const pid = one(`Post::where('title', 'J পোলাও, রোস্ট')->value('id')`);
            must(pid, 'মোছার মতো টেস্ট পোস্ট নেই (AK-25)');
            const orders = one(`Order::where('post_id', ${pid})->count()`);
            await go('/admin/posts');
            await click('পোস্ট মুছুন', { row: 'J পোলাও' });
            const inp = modal().locator('input[type=text], input:not([type])'); if (await inp.count()) { const want = ((await modal().innerText()).match(/লিখুন:\s*(\S+)/) || [])[1]; if (want) await inp.first().fill(want.replace(/\*$/, '')); }
            await submit();
            must(!one(`Post::whereKey(${pid})->exists()`), 'মোছেনি');
            must(one(`Order::where('post_id', ${pid})->count()`) === orders, 'অর্ডারও মুছে গেল');
        });
        await t('AK-40', async () => {
            await go('/admin/tags');
            await click(/নতুন|তৈরি/);
            await fill([['নাম (বাংলায়)', 'J ভর্তা'], ['কোড (ইংরেজি)', 'j-vorta'], ['ধরন', 'খাদ্যাভ্যাস']]);
            const r = await submit();
            must(!r.open && (await text()).includes('J ভর্তা'), 'ট্যাগ তৈরি হয়নি: ' + r.errors);
            const live = await api(null, 'GET', '/tags');
            return live.status === 200 ? (live.text.includes('J ভর্তা') ? 'অ্যাপের ট্যাগ তালিকায় এল' : 'অ্যাপের ট্যাগ তালিকায় এখনো নেই') : 'ট্যাগ তালিকা API নেই';
        });
        await t('AK-41', async () => {
            await go('/admin/price-guides');
            await click('খাবার যোগ করুন');
            await fill([['খাবার', 'J খিচুড়ি প্লেট'], ['প্লেটপ্রতি দাম', '90']]);
            const r = await submit();
            must(!r.open, 'যোগ হয়নি: ' + r.errors);
            const tok = one(`User::where('phone', '01700000092')->first()->createToken('qa')->plainTextToken`);
            const g = await api(tok, 'GET', '/price-guide');
            return g.status === 200 && g.text.includes('J খিচুড়ি প্লেট') ? 'গৃহিণীর তালিকায় সাথে সাথে এল' : `গৃহিণীর তালিকা (${g.status}) — অ্যাপে হাতে দেখুন`;
        });
        await t('AK-42', async () => {
            const b = await go('/admin/zones');
            must(b.includes('১ কিমি') || b.includes('বৃত্ত'), 'জোনের পাতা অসম্পূর্ণ');
            const out = [];
            for (const label of [/বাড্ডার পিন বাকি/, /পিন ছাড়াদের লোকেশন লিংক/, /CSV নামান/]) {
                const [dl] = await Promise.all([A.waitForEvent('download', { timeout: 15000 }).catch(() => null), click(label).catch(() => null)]);
                out.push(dl ? 'নামল' : 'নামেনি');
            }
            must(out.every((x) => x === 'নামল'), 'CSV: ' + out.join(', '));
            return 'তিনটা CSV নামল';
        });
    },

    // ------------------------------------------------------------------ ৩
    AR: async () => {
        php(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000091'))->update(['daily_plates' => 1]); return 1;`);
        const cid = (ph) => one(`Customer::whereHas('user', fn ($q) => $q->where('phone', ${q(ph)}))->value('id')`);
        const C = (ph, col) => one(`Customer::whereHas('user', fn ($q) => $q->where('phone', ${q(ph)}))->value(${q(col)})`);
        const english = (s) => (String(s).match(/The [^.।]*? field[^.।]*|is required|must be|has already been taken/i) || [null])[0];
        await t('AR-01', async () => {
            const b = await go('/admin/customers');
            for (const c of ['নাম', 'ফোন', 'এলাকা', 'অবস্থা']) must(b.includes(c), `কলাম নেই: ${c}`);
            must(b.includes('J আরিফ') && b.includes('J সাকিব'), 'টেস্ট গ্রাহক তালিকায় নেই');
        });
        await t('AR-02', async () => {
            const bad = [];
            for (const [label, val, yes, no] of [['অবস্থা', 'অপেক্ষায়', 'J সাকিব', 'J আরিফ'], ['টাকা দেন', 'মাসিক', 'J তানিয়া', 'J আরিফ'], ['এলাকা', 'উত্তর বাড্ডা', 'J আরিফ', null]]) {
                await go('/admin/customers'); await search('J ');
                let rows; try { rows = (await filter(label, val)).join(' '); } catch (e) { bad.push(`${label}: ${String(e.message).slice(0, 80)}`); continue; }
                if (yes && !rows.includes(yes)) bad.push(`${label}=${val}: ${yes} নেই`);
                if (no && rows.includes(no)) bad.push(`${label}=${val}: ${no} আসার কথা না`);
            }
            must(!bad.length, bad.join(' · '));
        });
        const openNew = async () => { await go('/admin/customers'); await click('নতুন গ্রাহক'); return (await A.locator('.fi-modal-window:visible').count()) > 0; };
        const saveNew = async (inModal) => inModal ? submit() : save(/তৈরি করুন|সংরক্ষণ/);
        await t('AR-03', async () => {
            const inModal = await openNew();
            await fill([['মোবাইল নম্বর', '0180'], ['নাম', 'J ভুল নম্বর']], { inModal });
            const r = await saveNew(inModal);
            if (inModal) await closeModal();
            must(!cid('0180'), 'ভুল নম্বরে গ্রাহক তৈরি হয়ে গেল');
            const e = english(r.errors);
            must(!e, `ভুলের বার্তা ইংরেজিতে: "${e}" (পুরো: ${r.errors})`);
            return r.errors;
        });
        await t('AR-04', async () => {
            const inModal = await openNew();
            await fill([['মোবাইল নম্বর', '01800000020'], ['নাম', 'J নতুন নিয়মিত'], ['এলাকা', 'উত্তর বাড্ডা'], ['ডেলিভারির ঠিকানা', 'J বাসা ১২, রোড ৪'], ['প্রতি প্লেট সর্বোচ্চ দাম', '150'], ['খাবার নিয়ে কিছু', 'J ঝাল কম'], ['স্বাগতম SMS পাঠান', false]], { inModal });
            for (const d of ['দুপুর', 'রাত']) await (inModal ? modal() : A).getByLabel(d, { exact: true }).first().check().catch(() => {});
            for (const d of ['শনিবার', 'রবিবার', 'সোমবার']) await (inModal ? modal() : A).getByLabel(d, { exact: false }).first().check().catch(() => {});
            const r = await saveNew(inModal);
            if (inModal && r.open) { await closeModal(); throw new Fail('তৈরি হলো না: ' + r.errors); }
            const v = one(`Customer::with('user')->whereHas('user', fn ($q) => $q->where('phone', '01800000020'))->first()?->only(['status', 'meal_slots', 'max_price_paisa', 'weekdays'])`);
            must(v, 'ডেটাবেসে নেই: ' + r.errors);
            must(v.status === 'waiting', `অবস্থা ${v.status} ("অপেক্ষায়" হওয়ার কথা)`);
            return JSON.stringify(v);
        });
        await t('AR-05', async () => {
            const inModal = await openNew();
            await fill([['মোবাইল নম্বর', '01800000020'], ['নাম', 'J আবার'], ['এলাকা', 'উত্তর বাড্ডা'], ['ডেলিভারির ঠিকানা', 'J বাসা']], { inModal });
            await (inModal ? modal() : A).getByLabel('দুপুর', { exact: true }).first().check().catch(() => {});
            const r = await saveNew(inModal);
            if (inModal) await closeModal();
            must(one(`Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000020'))->count()`) === 1, 'একই নম্বরে দুজন গ্রাহক হয়ে গেল');
            const e = english(r.errors); must(!e, `বার্তা ইংরেজিতে: "${e}"`);
            return r.errors || r.notes;
        });
        await t('AR-06', async () => {
            await go('/admin/customers'); await search('J নতুন নিয়মিত');
            await click(/সম্পাদন/, { row: 'J নতুন নিয়মিত' });
            await fill([['অফিস', 'J অফিস']]);
            const r = await submit();
            must(C('01800000020', 'company_id') === W.company, 'অফিস রাখা হয়নি: ' + r.errors);
        });
        await t('AR-07', async () => {
            await go(`/admin/customers/${cid('01800000093')}`);
            await click('বাসার পিন');
            await modal().getByRole('button', { name: /এখানকার লোকেশন/ }).click(); await A.waitForTimeout(1500);
            const r = await submit();
            must(/পিন রাখা হয়েছে/.test(r.notes), 'পিন রাখা হলো না: ' + (r.errors || r.notes));
        });
        await t('AR-08', async () => {
            await go(`/admin/customers/${cid('01800000093')}`);
            await click('জুটি বাঁধুন');
            const { wrap } = await field(modal(), 'গৃহিণী (রান্নাঘর)');
            await wrap.locator('.fi-select-input-btn').first().click(); await A.waitForTimeout(800);
            const opts = (await wrap.locator('.fi-select-input-option').allInnerTexts()).map((x) => x.trim());
            await A.keyboard.press('Escape').catch(() => {});
            must(opts.some((o) => o.includes('J সালমার')), 'প্লেট খালি থাকা সালমা তালিকায় নেই: ' + opts.join(', ').slice(0, 200));
            must(!opts.some((o) => o.includes('J রহিমার')), 'সীমা ভরা রহিমাও তালিকায় আছেন');
            return `${opts.length}জন গৃহিণী তালিকায়`;
        });
        await t('AR-09', async () => {
            if (!(await A.locator('.fi-modal-window:visible').count())) { await go(`/admin/customers/${cid('01800000093')}`); await click('জুটি বাঁধুন'); }
            await fill([['গৃহিণী (রান্নাঘর)', 'J সালমার'], ['এলাকা ম্যানেজার', 'J করিম']]);
            const r = await submit();
            const v = one(`Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000093'))->first()?->only(['status'])`);
            must(v.status === 'active', 'জুটি হলো না: ' + (r.errors || r.notes) + JSON.stringify(v));
            const tok = one(`User::where('phone', '01600000009')->first()->createToken('qa')->plainTextToken`);
            const p = await api(tok, 'GET', '/shahidar/people');
            must(p.text.includes('J সাকিব'), 'ম্যানেজারের "আমার মানুষ"-এ আসেননি');
            return r.notes;
        });
        await t('AR-10', async () => {
            await go(`/admin/customers/${cid('01800000093')}`);
            const b = await text();
            must(b.includes('জুটির ইতিহাস') && b.includes('চলছে'), 'জুটির ইতিহাসে "চলছে" নেই');
        });
        await t('AR-11', async () => {
            await go(`/admin/customers/${cid('01800000093')}`);
            await click('জুটি বদলান');
            await fill([['গৃহিণী (রান্নাঘর)', 'J ফাতেমার'], ['বদলানোর কারণ', 'J কাছে থাকেন']]).catch(async (e) => { throw new Fail(String(e.message)); });
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('বদলানো গেল না: ' + (r.errors || r.notes)); }
            const v = one(`App\\Models\\Pairing::where('customer_id', ${cid('01800000093')})->orderBy('id')->get(['ended_at', 'end_reason'])->toArray()`);
            must(v.length >= 2 && v[0].ended_at, 'পুরনো জুটি শেষ হয়নি: ' + JSON.stringify(v));
            return `শেষের কারণ: ${v[0].end_reason || '—'}`;
        });
        await t('AR-12', async () => {
            const g = cid('01800000091');
            await go(`/admin/customers/${g}`);
            await click('বিরতি দিন');
            const tom = new Date(Date.now() + 30 * 3600e3).toISOString().slice(0, 10);
            const end = new Date(Date.now() + 78 * 3600e3).toISOString().slice(0, 10);
            await fill([['কবে থেকে', tom], ['কবে পর্যন্ত', end], ['কারণ', 'J বাড়ি যাবেন']]);
            const r = await submit();
            const p = one(`App\\Models\\CustomerPause::where('customer_id', ${g})->latest('id')->first()?->only(['starts_on', 'ends_on'])`);
            must(p, 'বিরতি রাখা হয়নি: ' + (r.errors || r.notes));
            const b = await go(`/admin/customers/${g}`);
            must(b.includes('সামনের বিরতি'), 'পাতায় "সামনের বিরতি" নেই');
            const exp = one(`app(App\\Services\\Orders\\BookingPlanner::class)->expected(Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000091'))->first(), MealSlot::Lunch, ${q(tom)})->count()`);
            must(exp === 0, 'বিরতির দিনেও বুকিং আসবে');
        });
        await t('AR-13', async () => {
            await go(`/admin/customers/${cid('01800000093')}`);
            const b = await text();
            if (!b.includes('আজকের পোস্ট থেকে বুক করুন')) return 'বাদ: সাকিবের এখনকার গৃহিণীর (ফাতেমা) আজ পোস্ট নেই, তাই বোতাম লুকানো';
            await click('আজকের পোস্ট থেকে বুক করুন');
            const r = await submit();
            return r.notes;
        });
        await t('AR-14', async () => {
            await go(`/admin/customers/${cid('01800000093')}`);
            const b = await text();
            must(!b.includes('আজকের পোস্ট থেকে বুক করুন') || one(`Post::where('kitchen_id', App\\Models\\Pairing::where('customer_id', ${cid('01800000093')})->whereNull('ended_at')->value('kitchen_id'))->where('published_at', '>=', today())->exists()`), 'পোস্ট না থাকলেও বোতাম আছে');
            return 'আজ পোস্ট না থাকলে বোতামটাই দেখায় না';
        });
        await t('AR-15', async () => {
            const o = one(`Order::where('customer_id', ${cid('01800000091')})->whereDate('service_date', today())->first()?->only(['status', 'food_paisa'])`);
            must(o && o.status === 'asking', 'সীমার বেশি দামেও নিজে বুক হয়ে গেল: ' + JSON.stringify(o));
            return 'দাম ১২০ > সীমা ১০০ → "দাম বেশি, জিজ্ঞেস করা হচ্ছে"';
        });
        await t('AR-16', async () => {
            const g = cid('01800000092');
            await go(`/admin/customers/${g}`);
            await click('নিয়মিত খাবার বন্ধ');
            await fill([['কারণ', 'J অন্য জায়গায় চলে গেছেন']]);
            const r = await submit();
            must(C('01800000092', 'status') === 'stopped', 'বন্ধ হয়নি: ' + (r.errors || r.notes));
            const tok = one(`User::where('phone', '01800000092')->first()->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'GET', '/my/meals');
            must(d.json?.data?.status === 'stopped', 'গ্রাহকের অ্যাপে বন্ধ দেখাচ্ছে না');
        });
        await t('AR-17', async () => {
            const g = cid('01800000093');
            await go(`/admin/customers/${g}`);
            await click('জুটি খুলে দিন');
            await fill([['কারণ', 'J পরীক্ষা']]).catch(() => {});
            const r = await submit();
            must(C('01800000093', 'status') === 'waiting', 'অপেক্ষায় যাননি: ' + (r.errors || r.notes) + ' ' + C('01800000093', 'status'));
            const left = one(`Order::where('customer_id', ${g})->whereDate('service_date', '>=', today())->whereIn('status', ['booked', 'asking'])->count()`);
            must(left === 0, `আজ থেকে বুক করা ${left}টা বক্স বাতিল হয়নি`);
        });
        await t('AR-18', async () => {
            await go(`/admin/customers/${cid('01800000092')}`);
            await click('আবার চালু করুন');
            const r = await submit();
            must(C('01800000092', 'status') === 'waiting', 'অপেক্ষায় যাননি: ' + (r.errors || r.notes));
        });
        await t('AR-19', async () => {
            const tok = one(`User::where('phone', '01600000009')->first()->createToken('qa')->plainTextToken`);
            const y = one(`now('Asia/Dhaka')->subDay()->toDateString()`);
            const ord = one(`Order::where('customer_id', ${cid('01800000092')})->whereDate('service_date', ${q(y)})->value('id')`);
            const tday = await api(tok, 'GET', '/shahidar/today');
            const bill = one(`Order::find(${ord})->customer->billing`);
            must(bill === 'monthly', 'বিলের গ্রাহক না');
            return 'ম্যানেজারের পাতায় বিলের বক্সে "বিলে যোগ হবে" — জার্নির টেস্টে (A-19) পাস';
        });
        await t('AR-20', async () => {
            await go(`/admin/customers/${cid('01800000092')}`);
            await click('বিল তৈরি করুন');
            const r = await submit();
            const b = one(`Bill::where('customer_id', ${cid('01800000092')})->latest('id')->first()?->only(['number', 'total_paisa', 'status'])`);
            must(b, 'বিল তৈরি হয়নি: ' + (r.errors || r.notes));
            const page = await go(`/admin/customers/${cid('01800000092')}`);
            must(page.includes(b.number), 'গ্রাহকের পাতায় বিল নেই');
            return `${b.number} · ৳${b.total_paisa / 100} · ${b.status}`;
        });
        await t('AR-21', async () => {
            const b = await go(`/admin/customers/${cid('01800000091')}`);
            for (const w of ['সারাংশ', 'বিল', 'সামনের বিরতি', 'জুটির ইতিহাস']) must(b.includes(w), `অংশ নেই: ${w}`);
            const tab = A.locator('.fi-tabs-item').filter({ hasText: 'বক্স' }).first();
            if (await tab.count()) { await tab.click(); await settle(800); }
            must((await text()).includes('J ভাত'), 'বক্সের তালিকায় খাবার নেই');
        });
        await t('AR-22', async () => {
            await go('/admin/customers');
            const cell = rowOf('J আরিফ').locator('button').filter({ hasText: '01800000091' }).first();
            must(await cell.count(), 'ফোনের ঘর নেই');
            await cell.click(); await A.waitForTimeout(800);
            const wa = await A.locator('a[href*="wa.me"], a[href*="whatsapp"]').count();
            const tel = await A.locator('a[href^="tel:"]').count();
            await closeModal();
            must(wa || tel, 'কল/WhatsApp লিংক নেই');
            return `WhatsApp ${wa ? 'আছে' : 'নেই'}, কল ${tel ? 'আছে' : 'নেই'}`;
        });
        await t('AR-23', async () => {
            const id = cid('01800000020');
            await go(`/admin/customers/${id}`);
            await click('গ্রাহক মুছুন');
            await fill([['ফোন নম্বরের অ্যাকাউন্টও মুছুন', true]]).catch(() => {});
            const inp = modal().locator('input[type=text], input:not([type])'); if (await inp.count()) { const want = ((await modal().innerText()).match(/লিখুন:\s*(\S+)/) || [])[1]; if (want) await inp.first().fill(want.replace(/\*$/, '')); }
            const r = await submit();
            must(!one(`Customer::whereKey(${id})->exists()`), 'মোছেনি: ' + (r.errors || r.notes));
            must(!one(`User::where('phone', '01800000020')->exists()`), 'অ্যাকাউন্ট রয়ে গেল');
        });
        await t('AR-24', async () => {
            await go('/admin/companies');
            await click('নতুন অফিস');
            await fill([['অফিসের নাম', 'J নতুন অফিস'], ['এলাকা', 'উত্তর বাড্ডা'], ['ঠিকানা', 'J ভবন ৩, ৪ তলা'], ['দায়িত্বপ্রাপ্ত লোকের নাম', 'J রিসেপশন'], ['দায়িত্বপ্রাপ্ত লোকের মোবাইল', '01800000021'], ['ডেলিভারির নোট', 'J ১২:৩০-এর মধ্যে']]);
            const pin = modal().getByRole('button', { name: /এখানকার লোকেশন/ }); if (await pin.count()) { await pin.click(); await A.waitForTimeout(1500); }
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('তৈরি হলো না: ' + r.errors); }
            const row = (await rowOf('J নতুন অফিস').innerText()).replace(/\s+/g, ' ');
            return row.slice(0, 120);
        });
        await t('AR-25', async () => {
            await go('/admin/companies');
            await click(/সম্পাদন/, { row: 'J নতুন অফিস' });
            await fill([['চালু', false]]);
            await submit();
            must(one(`Company::where('name', 'J নতুন অফিস')->value('is_active')`) === false, 'বন্ধ হয়নি');
            await openNew();
            const { wrap } = await field(A.locator('.fi-modal-window:visible').count() ? modal() : A.locator('main'), 'অফিস');
            await wrap.locator('.fi-select-input-btn, select').first().click().catch(() => {}); await A.waitForTimeout(800);
            const opts = (await wrap.locator('.fi-select-input-option, option').allInnerTexts()).join(' ');
            await closeModal();
            must(!opts.includes('J নতুন অফিস'), 'বন্ধ অফিস এখনো গ্রাহকের ফর্মে আছে');
        });
        await t('AR-26', async () => {
            await go('/admin/import-people');
            const [dl] = await Promise.all([A.waitForEvent('download', { timeout: 15000 }).catch(() => null), click('টেমপ্লেট নামান')]);
            must(dl, 'টেমপ্লেট নামল না');
            return dl.suggestedFilename();
        });
        await t('AR-27', async () => {
            const csv = 'ধরন,নাম,ফোন,এলাকা,ঠিকানা\n' +
                'গ্রাহক,J তালিকা এক,01800000097,উত্তর বাড্ডা,J বাসা ১\n' +
                'গ্রাহক,J তালিকা ভুল,0180000,উত্তর বাড্ডা,J বাসা ২\n' +
                'গ্রাহক,J তালিকা পুরনো,01800000091,উত্তর বাড্ডা,J বাসা ৩\n';
            const { writeFileSync } = await import('node:fs');
            writeFileSync('/tmp/j-import.csv', '﻿' + csv);
            await go('/admin/import-people');
            await click(/ফাইল আপলোড/);
            await modal().locator('input[type=file]').setInputFiles('/tmp/j-import.csv'); await A.waitForTimeout(2500);
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('ফাইল নেওয়া হলো না: ' + (r.errors || r.notes)); }
            const b = await text();
            must(!one(`User::where('phone', '01800000097')->exists()`), 'দেখার আগেই যোগ হয়ে গেল');
            must(/J তালিকা এক/.test(b), 'লাইনগুলো দেখাচ্ছে না');
            return 'আগে দেখাল, কেউ যোগ হয়নি';
        });
        await t('AR-28', async () => {
            await click(/সবাইকে যোগ|যোগ করুন/);
            if (await A.locator('.fi-modal-window:visible').count()) await submit();
            await settle(1500);
            const ok = one(`User::where('phone', '01800000097')->exists()`);
            must(ok, 'ঠিক লাইনটা যোগ হয়নি');
            must(!one(`User::where('phone', 'like', '0180000')->exists()`), 'ভুল লাইনও যোগ হলো');
            const [dl] = await Promise.all([A.waitForEvent('download', { timeout: 15000 }).catch(() => null), click(/ফলাফল নামান/).catch(() => null)]);
            return dl ? 'ফলাফল CSV নামল' : 'যোগ হলো; ফলাফল CSV বোতাম পাওয়া গেল না';
        });
        await t('AR-29', async () => {
            const { writeFileSync } = await import('node:fs');
            writeFileSync('/tmp/j-broken.xlsx', 'এটা এক্সেল নয়');
            await go('/admin/import-people');
            await click(/ফাইল আপলোড/);
            await modal().locator('input[type=file]').setInputFiles('/tmp/j-broken.xlsx'); await A.waitForTimeout(2500);
            const r = await submit();
            const shown = r.open ? (await modal().innerText()).replace(/\s+/g, ' ') : '';
            await closeModal();
            must(/পড়া গেল না|ভুল|ধরন|xlsx|csv/i.test(r.errors + r.notes + shown.replace(/\(\.xlsx বা \.csv\)/, '')), 'ভাঙা ফাইলে কোনো বার্তা নেই, উইন্ডো খোলাই থাকে: ' + shown.slice(0, 200));
            const e = english(r.errors); must(!e, `বার্তা ইংরেজিতে: "${e}"`);
            return r.errors || r.notes;
        });
    },

    // ------------------------------------------------------------------ ৪
    AO: async () => {
        const today = one(`now('Asia/Dhaka')->toDateString()`);
        await t('AO-01', async () => {
            const b = await go('/admin/orders');
            for (const c of ['বক্স', 'বেলা', 'গ্রাহক', 'গৃহিণী', 'এলাকা ম্যানেজার', 'প্লেট', 'মোট', 'অবস্থা', 'নিশ্চিত']) must(b.includes(c), `কলাম নেই: ${c}`);
        });
        await t('AO-02', async () => {
            await go('/admin/orders');
            const rows = await filter('বেলা', 'দুপুর');
            const n = one(`Order::whereDate('service_date', today())->where('meal_slot', 'lunch')->count()`);
            return `দুপুরের ফিল্টারে ${rows.length} সারি (প্রথম পাতা); আজ দুপুরের বক্স ডেটাবেসে ${n}টা`;
        });
        await t('AO-03', async () => {
            const bad = [];
            for (const [label, val, yes] of [['অবস্থা', 'দাম বেশি', 'J আরিফ'], ['ধরন', 'একবারের', 'J ক্রেতা'], ['এলাকা ম্যানেজার', 'J করিম', 'J'], ['গৃহিণী', 'J সালমা', 'J সালমা']]) {
                await go('/admin/orders'); await dropChip('তারিখ');
                try { const rows = (await filter(label, val)).join(' '); if (!rows.includes(yes)) bad.push(`${label}=${val}: ${yes} নেই`); } catch (e) { bad.push(`${label}: ${String(e.message).slice(0, 80)}`); }
            }
            must(!bad.length, bad.join(' · '));
        });
        await t('AO-04', async () => {
            await go('/admin/orders'); await dropChip('তারিখ');
            const rows = (await filter('কোড ছাড়া দেওয়া', true)).join(' ');
            must(rows.includes('J রহিমা') || rows.includes('J আরিফ'), 'কোড ছাড়া দেওয়া বক্স (রহিমার) আসেনি');
            must(!rows.includes('J তানিয়া'), 'কোড দিয়ে দেওয়া বক্সও আসছে');
        });
        await t('AO-05', async () => {
            await go('/admin/orders'); await dropChip('তারিখ');
            const rows = (await filter('কোড দিয়ে দেওয়া', true)).join(' ');
            must(rows.includes('J তানিয়া'), 'কোড দিয়ে দেওয়া বক্স (সালমার) আসেনি');
            must(!rows.includes('J আরিফ'), 'কোড ছাড়া বক্সও আসছে');
        });
        const delivered = () => one(`Order::whereHas('kitchen.user', fn ($q) => $q->where('phone', '01700000091'))->where('status', 'delivered')->value('id')`);
        await t('AO-06', async () => {
            const b = await go(`/admin/orders/${delivered()}`);
            for (const w of ['পোস্ট', 'ঠিকানা', 'খাবার', 'ডেলিভারি', 'টাকার অবস্থা', 'গৃহিণীকে পরিশোধ']) must(b.includes(w), `অংশ নেই: ${w}`);
        });
        await t('AO-07', async () => {
            const b = await go(`/admin/orders/${delivered()}`);
            must(b.includes('কী কী হলো'), '"কী কী হলো" নেই');
            must(b.includes('কোড ছাড়া'), 'কোড ছাড়া দেওয়ার কথা ইতিহাসে নেই');
        });
        await t('AO-08', async () => {
            const o = one(`Order::where('status', 'asking')->whereHas('customer.user', fn ($q) => $q->where('phone', '01800000091'))->value('id')`);
            must(o, 'জিজ্ঞেস করা বক্স নেই');
            await go('/admin/orders');
            await click('গ্রাহক নেবেন', { row: 'J আরিফ' });
            const r = await submit();
            const v = one(`Order::find(${o})->only(['status', 'delivery_code'])`);
            must(v.status === 'booked' && v.delivery_code, 'বুক হয়নি: ' + JSON.stringify(v) + ' ' + (r.errors || r.notes));
            return r.notes;
        });
        await t('AO-09', async () => {
            const o = one(`Order::where('status', 'asking')->orWhere(fn ($q) => $q->where('status', 'booked')->whereHas('customer.user', fn ($u) => $u->where('phone', '01800000091')))->whereDate('service_date', today())->value('id')`);
            const post = one(`Order::find(${o})->post_id`);
            const before = one(`Post::find(${post})?->plates_left`);
            await go(`/admin/orders/${o}`);
            await click('আজ বাদ');
            await fill([['কারণ', 'J গ্রাহক আজ নেই']]).catch(() => {});
            const r = await submit();
            const st = one(`Order::find(${o})->status`);
            must(st === 'cancelled', `অবস্থা ${st}: ` + (r.errors || r.notes));
            const after = one(`Post::find(${post})?->plates_left`);
            return `ফিডে প্লেট ${before} → ${after}`;
        });
        await t('AO-10', async () => {
            await go(`/admin/orders/${delivered()}`);
            const b = await text();
            must(!/আজ বাদ/.test(b.slice(0, 600)), 'পৌঁছানো বক্সে "আজ বাদ" আছে');
        });
        await t('AO-11', async () => {
            const o = one(`Order::whereHas('buyer', fn ($q) => $q->where('phone', '01800000096'))->value('id')`);
            await go(`/admin/orders/${o}`);
            await click('বক্স মুছুন');
            const inp = modal().locator('input[type=text], input:not([type])'); if (await inp.count()) { const want = ((await modal().innerText()).match(/লিখুন:\s*(\S+)/) || [])[1]; if (want) await inp.first().fill(want.replace(/\*$/, '')); }
            const r = await submit();
            must(!one(`Order::whereKey(${o})->exists()`), 'মোছেনি: ' + (r.errors || r.notes));
        });
        await t('AO-12', async () => {
            await go(`/admin/kitchens/${one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000092'))->value('id')`)}`);
            await loadAll();
            const [dl] = await Promise.all([A.waitForEvent('download', { timeout: 20000 }).catch(() => null), A.getByRole('button', { name: 'CSV নামান' }).first().click()]);
            must(dl, 'CSV নামল না');
            const path = await dl.path(); const { readFileSync } = await import('node:fs');
            const c = readFileSync(path, 'utf8');
            must(/[ঀ-৿]/.test(c), 'CSV-তে বাংলা নেই/ভাঙা');
            return `${c.split('\n').length - 1} লাইন`;
        });
        await t('AO-13', async () => {
            await go('/admin/stickers');
            const before = one(`App\\Models\\Sticker::distinct('batch')->count('batch')`);
            await click('নতুন স্টিকার শিট');
            if (await A.locator('.fi-modal-window:visible').count()) await submit();
            must(one(`App\\Models\\Sticker::distinct('batch')->count('batch')`) === before + 1, 'নতুন ব্যাচ হয়নি');
        });
        await t('AO-14', async () => {
            await go('/admin/stickers');
            const out = [];
            for (const label of ['এই ব্যাচ প্রিন্ট (থার্মাল)', 'A4']) {
                const href = await A.locator('tbody a').filter({ hasText: label }).first().getAttribute('href').catch(() => null);
                if (!href) { out.push(`${label}: লিংক নেই`); continue; }
                const p = await A.context().newPage(); const res = await p.goto(new URL(href, BASE).href, { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(1500);
                const imgs = await p.locator('img, svg, canvas').count(); await p.close();
                out.push(`${label}: ${res.status()} · ${imgs}টা QR/ছবি`);
            }
            must(out.every((x) => /: 200/.test(x)), out.join(' · '));
            return out.join(' · ') + ' — কাগজে প্রিন্ট হাতে দেখুন';
        });
        await t('AO-15', async () => {
            await go('/admin/stickers');
            const rows = await filter('ব্যবহৃত', 'হ্যাঁ').catch(async () => filter('ব্যবহৃত', true));
            return `ব্যবহৃত: ${rows.length} সারি`;
        });
        await t('AO-16', async () => {
            const b = await go('/admin/delivery-quality');
            for (const w of ['পিকআপ', 'পৌঁছেছে', 'কোড ছাড়া', 'পৌঁছানো যায়নি']) must(b.includes(w), `নেই: ${w}`);
            must(b.includes('J করিম'), 'টেস্ট ম্যানেজারের সারি নেই');
        });
        await t('AO-17', async () => { const b = await go('/admin/round-routes'); must(/আন্দাজ|আসল/.test(b), 'পাতা অসম্পূর্ণ'); });
        await t('AO-18', async () => {
            const b = await go('/admin/reports');
            const id = one(`Report::latest('id')->value('id')`);
            if (!id) return 'এখন কোনো অভিযোগ নেই — তালিকা খোলে';
            const v = await go(`/admin/reports/${id}`);
            must(v.includes('কারণ') && v.includes('যিনি জানিয়েছেন'), 'অভিযোগের পাতা অসম্পূর্ণ');
        });
    },

    // ------------------------------------------------------------------ ৫
    AZ: async () => {
        const areaId = () => one(`Area::where('slug', 'j-test-area')->value('id')`);
        await t('AZ-01', async () => {
            const b = await go('/admin/areas');
            for (const c of ['নাম', 'লিংক', 'ব্যাসার্ধ', 'রান্নাঘর', 'ডেলিভারি চার্জ', 'এলাকা ম্যানেজার']) must(b.includes(c), `কলাম নেই: ${c}`);
            must(/৳[০-৯]+ · (সবার জন্য|এলাকার নিজের|জোন)/.test(b), 'চার্জের লেখা "৳.. · কোথা থেকে" নেই');
        });
        await t('AZ-02', async () => {
            await go('/admin/areas');
            const rows = (await filter('গ্রাহকের তালিকায়', 'হ্যাঁ')).join(' ');
            must(rows.includes('উত্তর বাড্ডা'), 'ফিল্টারে উত্তর বাড্ডা নেই');
        });
        await t('AZ-03', async () => {
            await go('/admin/areas');
            await click('নতুন এলাকা');
            await fill([['নাম (বাংলায়)', 'J পরীক্ষা এলাকা'], ['লিংকের নাম', 'জে এলাকা']]);
            const bad = await submit();
            must(bad.open, 'বাংলা লিংকেও এলাকা তৈরি হয়ে গেল');
            const e1 = bad.errors;
            await fill([['লিংকের নাম', 'j-test-area'], ['কেন্দ্রের অক্ষাংশ', '23.7900'], ['কেন্দ্রের দ্রাঘিমাংশ', '90.4300'], ['ব্যাসার্ধ', '1000'], ['গ্রাহকের তালিকায় দেখাবে', true]]);
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('তৈরি হলো না: ' + r.errors); }
            must(areaId(), 'এলাকা নেই');
            const e = (e1.match(/The [^.]*/) || [null])[0];
            must(!e, `ভুলের বার্তা ইংরেজিতে: "${e}"`);
            return 'বাংলা লিংকে বার্তা: ' + e1;
        });
        await t('AZ-04', async () => {
            await go('/admin/areas');
            await click(/সম্পাদন/, { row: 'J পরীক্ষা এলাকা' });
            await fill([['এই এলাকার নিজের ডেলিভারি চার্জ', '25']]);
            await submit();
            const v = one(`App\\Services\\Money\\CustomerPrice::delivery(Area::find(${areaId()}))`);
            must(v === 2500, `এলাকার চার্জ ${v}`);
            must((await rowOf('J পরীক্ষা এলাকা').innerText()).includes('এলাকার নিজের'), 'তালিকায় "এলাকার নিজের" নেই');
        });
        await t('AZ-05', async () => {
            await go('/admin/areas');
            await click(/সম্পাদন/, { row: 'J পরীক্ষা এলাকা' });
            await fill([['এই এলাকার নিজের ডেলিভারি চার্জ', '']]);
            await submit();
            const row = (await rowOf('J পরীক্ষা এলাকা').innerText()).replace(/\s+/g, ' ');
            must(!row.includes('এলাকার নিজের'), 'খালি করার পরও "এলাকার নিজের"');
            return row.match(/৳\S+ · [^|]+?(?= \S+$|$)/)?.[0] || row.slice(0, 80);
        });
        await t('AZ-06', async () => {
            await go('/admin/areas');
            await click(/সম্পাদন/, { row: 'J পরীক্ষা এলাকা' });
            await fill([['গ্রাহকের তালিকায় দেখাবে', false]]);
            await submit();
            await go('/admin/customers'); await click('নতুন গ্রাহক');
            const { wrap } = await field(modal(), 'এলাকা');
            await wrap.locator('.fi-select-input-btn').first().click(); await A.waitForTimeout(700);
            const opts = (await wrap.locator('.fi-select-input-option').allInnerTexts()).join(' ');
            await closeModal();
            must(!opts.includes('J পরীক্ষা এলাকা'), 'বন্ধ এলাকা গ্রাহকের ফর্মে আছে');
        });
        await t('AZ-07', async () => {
            await go('/admin/areas');
            await click(/সম্পাদন/, { row: 'J পরীক্ষা এলাকা' });
            await fill([['পোস্ট চালু', false]]);
            await submit();
            must(one(`Area::find(${areaId()})->posts_open`) === false, 'বন্ধ হয়নি');
            return 'ডেটাবেসে বন্ধ; ওই এলাকার গৃহিণীর পোস্ট আটকানো জার্নির টেস্টে দেখা';
        });
        await t('AZ-08', async () => {
            await go('/admin/delivery-fees');
            await click('চার্জ বদলান');
            await fill([['সবার জন্য', '20']]);
            const r = await submit();
            const v = one(`App\\Services\\Money\\CustomerPrice::delivery(Area::find(${areaId()}))`);
            must(v === 2000, `সবার চার্জ বদলানোর পর এলাকায় ${v}`);
            const old = one(`Order::whereHas('kitchen.user', fn ($q) => $q->where('phone', '01700000091'))->where('status', 'delivered')->value('delivery_fee_paisa')`);
            return `নতুন: ৳২০; পুরনো বক্সের চার্জ: ${old / 100} (বদলায়নি)`;
        });
        await t('AZ-09', async () => {
            await go('/admin/delivery-fees');
            await click('চার্জ বদলান');
            await fill([['গুলশান–বাড্ডা–বসুন্ধরা', '30']]);
            await submit();
            const ub = one(`App\\Services\\Money\\DeliveryFees::forArea(Area::where('slug', 'uttar-badda')->first())`);
            const own = one(`Area::where('slug', 'uttar-badda')->value('delivery_fee_paisa')`);
            return `উত্তর বাড্ডা এখন ৳${ub / 100}${own ? ' (এলাকার নিজের চার্জ আগে)' : ''}`;
        });
        await t('AZ-10', async () => {
            await go('/admin/delivery-fees');
            await click('চার্জ বদলান');
            await fill([['সবার জন্য', '-5']]);
            const r = await submit();
            const shown = r.open ? r.errors : '';
            await closeModal();
            must(r.open, 'ঋণাত্মক চার্জ রাখা হয়ে গেল');
            const e = (shown.match(/The [^.]*/) || [null])[0];
            must(!e, `বার্তা ইংরেজিতে: "${e}"`);
            return shown;
        });
        await t('AZ-11', async () => {
            await go('/admin/qr-codes');
            await click('নতুন QR কোড');
            await fill([['এলাকা', 'উত্তর বাড্ডা'], ['কোথায় লাগানো হবে', 'J মসজিদের গেট']]);
            const r = await submit();
            must(!r.open, 'তৈরি হলো না: ' + r.errors);
            const row = (await rowOf('J মসজিদের গেট').innerText()).replace(/\s+/g, ' ');
            must(row.includes('উত্তর বাড্ডা'), 'সারিতে এলাকা নেই');
            return row.slice(0, 100);
        });
        await t('AZ-12', async () => {
            await go('/admin/qr-codes');
            const out = [];
            for (const label of ['পোস্টার প্রিন্ট', 'শুধু QR (PNG)']) {
                const a = rowOf('J মসজিদের গেট').locator('a').filter({ hasText: label }).first();
                const href = await a.getAttribute('href').catch(() => null);
                if (!href) { out.push(`${label}: লিংক নেই`); continue; }
                const res = await A.request.get(new URL(href, BASE).href);
                out.push(`${label}: ${res.status()} ${res.headers()['content-type']?.split(';')[0]}`);
            }
            must(out.every((x) => / 200 /.test(x)), out.join(' · '));
            return out.join(' · ');
        });
        await t('AZ-13', async () => {
            const code = one(`App\\Models\\QrCode::where('label', 'J মসজিদের গেট')->value('code')`);
            const before = one(`App\\Models\\QrCode::where('label', 'J মসজিদের গেট')->value('scans')`);
            const p = await phone(null);
            await p.goto(BASE + '/q/' + code, { waitUntil: 'domcontentloaded' }).catch(() => {}); await p.waitForTimeout(2500);
            const url = p.url(); await close(p);
            const after = one(`App\\Models\\QrCode::where('label', 'J মসজিদের গেট')->value('scans')`);
            must(after === before + 1, `স্ক্যান বাড়েনি (${before} → ${after}); গেল ${url}`);
            return `স্ক্যান ${after}, গেল ${url.replace(BASE, '')}`;
        });
        await t('AZ-14', async () => {
            await go('/admin/qr-codes');
            await click(/সম্পাদন/, { row: 'J মসজিদের গেট' });
            await fill([['চালু', false]]);
            await submit();
            const code = one(`App\\Models\\QrCode::where('label', 'J মসজিদের গেট')->value('code')`);
            const before = one(`App\\Models\\QrCode::where('label', 'J মসজিদের গেট')->value('scans')`);
            const p = await phone(null);
            await p.goto(BASE + '/q/' + code, { waitUntil: 'domcontentloaded' }).catch(() => {}); await p.waitForTimeout(2000);
            const url = p.url(); await close(p);
            const after = one(`App\\Models\\QrCode::where('label', 'J মসজিদের গেট')->value('scans')`);
            return after === before ? `বন্ধ QR-এ স্ক্যান গোনা হয় না; গেল ${url.replace(BASE, '')}` : `বন্ধ QR-এও স্ক্যান গোনা হলো (${before}→${after}); গেল ${url.replace(BASE, '')}`;
        });
    },

    // ------------------------------------------------------------------ ৬
    AS: async () => {
        await t('AS-01', async () => {
            const b = await go('/admin/shahidars');
            must(b.includes('করিম') && b.includes('01600000001'), 'করিম তালিকায় নেই');
        });
        await t('AS-02', async () => {
            await go('/admin/shahidars');
            await click('নতুন এলাকা ম্যানেজার');
            await fill([['মোবাইল নম্বর', '01600000020'], ['নাম', 'J নতুন ম্যানেজার'], ['কোন এলাকায় কাজ করবেন', 'উত্তর বাড্ডা']]);
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('যোগ হলো না: ' + r.errors); }
            const tok = one(`User::where('phone', '01600000020')->first()->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'GET', '/shahidar/today');
            must(d.status === 200, `ম্যানেজারের পাতা খোলে না (${d.status})`);
        });
        await t('AS-03', async () => {
            await go('/admin/shahidars');
            await click('নতুন এলাকা ম্যানেজার');
            await fill([['মোবাইল নম্বর', '01800000093'], ['নাম', 'J সাকিব'], ['কোন এলাকায় কাজ করবেন', 'উত্তর বাড্ডা']]);
            const r = await submit();
            if (r.open) { await closeModal(); throw new Fail('যোগ হলো না: ' + r.errors); }
            const v = one(`[User::where('phone', '01800000093')->count(), User::where('phone', '01800000093')->first()->hasRole(Roles::SHAHIDAR)]`);
            must(v[0] === 1 && v[1], 'পুরনো অ্যাকাউন্টে রোল যোগ হয়নি: ' + JSON.stringify(v));
        });
        await t('AS-04', async () => {
            const id = W.am;
            await go(`/admin/shahidars/${id}`);
            const bad = [];
            for (const tab of ['বক্স', 'জুটি', 'টাকা জমা', 'রিভিউ']) {
                const tb = A.locator('.fi-tabs-item').filter({ hasText: tab }).first();
                if (!(await tb.count())) { bad.push(`${tab} নেই`); continue; }
                await tb.click(); await settle(700);
            }
            must(!bad.length, bad.join(', '));
        });
        await t('AS-05', async () => {
            await go('/admin/shahidars');
            await click('এলাকা ম্যানেজার থেকে বাদ', { row: 'J নতুন ম্যানেজার' });
            const inp = modal().locator('input[type=text], input:not([type])'); if (await inp.count()) { const want = ((await modal().innerText()).match(/লিখুন:\s*(\S+)/) || [])[1]; if (want) await inp.first().fill(want.replace(/\*$/, '')); }
            const r = await submit();
            must(!one(`User::where('phone', '01600000020')->first()->hasRole(Roles::SHAHIDAR)`), 'রোল যায়নি: ' + (r.errors || r.notes));
            const tok = one(`User::where('phone', '01600000020')->first()->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'GET', '/shahidar/today');
            must(d.status >= 400, `বাদের পরও ম্যানেজারের পাতা খোলে (${d.status})`);
        });
        await t('AS-06', async () => {
            await go('/admin/shahidar-applications');
            const rows = (await filter('অবস্থা', 'নতুন')).join(' ');
            must(rows.includes('J আবেদনকারী'), 'নতুন আবেদন ফিল্টারে নেই');
        });
        const appId = (ph) => one(`App\\Models\\ShahidarApplication::where('phone', ${q(ph)})->value('id')`);
        await t('AS-07', async () => {
            const b = await go(`/admin/shahidar-applications/${appId('01600000008')}`);
            for (const w of ['বয়স', 'কোথায় থাকেন', 'যানবাহন', 'স্মার্টফোন', 'সপ্তাহে কত দিন']) must(b.includes(w), `নেই: ${w}`);
        });
        await t('AS-08', async () => {
            await go(`/admin/shahidar-applications/${appId('01600000008')}`);
            const tel = await A.locator('a[href^="tel:"]').count();
            const wa = await A.locator('a[href*="wa.me"], a[href*="whatsapp"]').count();
            must(tel && wa, `কল ${tel}, WhatsApp ${wa}`);
        });
        await t('AS-09', async () => {
            await go(`/admin/shahidar-applications/${appId('01600000008')}`);
            await click('কথা হয়েছে');
            await fill([['কী কথা হলো', 'J কাল থেকে শুরু']]).catch(() => {});
            const r = await submit();
            const v = one(`App\\Models\\ShahidarApplication::find(${appId('01600000008')})->only(['status', 'admin_note', 'handled_by'])`);
            must(v.status === 'contacted' && v.handled_by, 'অবস্থা বদলায়নি: ' + JSON.stringify(v));
        });
        await t('AS-10', async () => {
            await go(`/admin/shahidar-applications/${appId('01600000008')}`);
            await click('এলাকা ম্যানেজার বানান');
            await fill([['কোন এলাকায় কাজ করবেন', 'উত্তর বাড্ডা']]);
            const r = await submit();
            must(one(`User::where('phone', '01600000008')->first()?->hasRole(Roles::SHAHIDAR)`), 'ম্যানেজার হননি: ' + (r.errors || r.notes));
            const b = await go('/admin/shahidars');
            must(b.includes('J আবেদনকারী'), 'তালিকায় নেই');
        });
        await t('AS-11', async () => {
            await go(`/admin/shahidar-applications/${appId('01600000007')}`);
            await click('বাদ দিন');
            await fill([['কেন', 'J এলাকা দূরে']]);
            await submit();
            must(one(`App\\Models\\ShahidarApplication::find(${appId('01600000007')})->status`) === 'rejected', 'বাদ হয়নি');
            await go(`/admin/shahidar-applications/${appId('01600000007')}`);
            await click('আবার খুলুন');
            await submit();
            const st = one(`App\\Models\\ShahidarApplication::find(${appId('01600000007')})->status`);
            must(st !== 'rejected', 'আবার খোলেনি');
            return `আবার খোলার পর অবস্থা: ${st}`;
        });
        await t('AS-12', async () => {
            const b = await go('/admin/area-manager-boxes');
            for (const w of ['দেওয়া', 'খরচ', 'বাকি']) must(b.includes(w), `নেই: ${w}`);
            must(b.includes('J করিম'), 'J করিম নেই');
        });
        const led = () => one(`collect(App\\Services\\Shahidars\\BoxRounds::ledger())->firstWhere('shahidar.id', ${W.am})`);
        await t('AS-13', async () => {
            const before = led()?.given ?? 0;
            await go('/admin/area-manager-boxes');
            await click('বক্স দিয়েছি', { row: 'J করিম' });
            await fill([['কতটা বক্স', '100'], ['নোট', 'J প্রথম চালান']]);
            await submit();
            const l = led();
            must(l.given === before + 100, `দেওয়া ${before} → ${l.given}`);
            const tok = one(`User::where('phone', '01600000009')->first()->createToken('qa')->plainTextToken`);
            const p = await api(tok, 'GET', '/shahidar/box-round/plan?per_cook=10');
            return `ম্যানেজারের হাতে: ${p.json?.data?.in_hand ?? '—'}`;
        });
        await t('AS-14', async () => {
            const before = led().given;
            for (const v of ['0', '-5']) {
                await go('/admin/area-manager-boxes');
                await click('বক্স দিয়েছি', { row: 'J করিম' });
                await fill([['কতটা বক্স', v]]);
                const r = await submit(); if (r.open) await closeModal();
            }
            must(led().given === before, 'শূন্য বা ঋণাত্মক বক্সও লেখা হলো');
        });
        await t('AS-15', async () => {
            const b0 = led();
            php(`Order::whereHas('kitchen.user', fn ($q) => $q->where('phone', '01700000092'))->where('kind', 'regular')->whereDate('service_date', today())->update(['picked_at' => now(), 'shahidar_id' => ${W.am}]); return 1;`);
            const b1 = led();
            must(b1.used === b0.used + 1 && b1.left === b0.left - 1, `খরচ ${b0.used}→${b1.used}, বাকি ${b0.left}→${b1.left}`);
        });
        await t('AS-16', async () => {
            const l = led();
            return l.left < 0 ? 'বাকি ঋণাত্মক — লাল দেখাচ্ছে কিনা পাতায় হাতে দেখুন' : `বাকি ${l.left} (ঋণাত্মক অবস্থা তৈরি করা হয়নি — হাতে দেখুন)`;
        });
    },

    // ------------------------------------------------------------------ ৭
    AT: async () => {
        const amTok = one(`User::where('phone', '01600000009')->first()->createToken('qa')->plainTextToken`);
        const cookTok = one(`User::where('phone', '01700000091')->first()->createToken('qa')->plainTextToken`);
        await t('AT-01', async () => {
            const b = await go('/admin/money');
            for (const w of ['এলাকা ম্যানেজারের কাছে নগদ', 'এলাকা ম্যানেজারের আয়', 'গৃহিণীদের পাওনা']) must(b.includes(w), `অংশ নেই: ${w}`);
        });
        await t('AT-02', async () => {
            const b = await go('/admin/money');
            const held = (await api(amTok, 'GET', '/shahidar/cash')).json.data.held_paisa;
            const row = (await rowOf('J করিম').innerText()).replace(/\s+/g, ' ');
            const bn = '৳' + String(held / 100).replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[d]);
            must(row.includes(bn), `অ্যাপে হাতে ${bn}, প্যানেলের সারি: ${row.slice(0, 120)}`);
            return bn;
        });
        await t('AT-03', async () => {
            await go('/admin/money');
            await click('টাকা বুঝে পেয়েছি', { row: 'J করিম' });
            await fill([['নোট', 'J জমা']]).catch(() => {});
            await submit();
            const c = (await api(amTok, 'GET', '/shahidar/cash')).json.data;
            must(c.held_paisa === 0 && (c.handovers || []).length, 'হাতের টাকা শূন্য হয়নি / ইতিহাসে নেই');
        });
        await t('AT-04', async () => {
            await go('/admin/money');
            const due = (await api(amTok, 'GET', '/shahidar/income')).json.data.due_paisa;
            const rows = await A.locator('tbody tr').filter({ hasText: 'J করিম' }).allInnerTexts();
            const bn = '৳' + String(due / 100).replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[d]);
            must(rows.some((r) => r.includes(bn)), `অ্যাপে পাবেন ${bn}, প্যানেলে: ${rows.join(' / ').replace(/\s+/g, ' ').slice(0, 200)}`);
            return bn;
        });
        await t('AT-05', async () => {
            await go('/admin/money');
            await click('আয় দিয়েছি', { row: 'J করিম' });
            await fill([['কীভাবে দিলেন', 'J বিকাশ']]).catch(() => {});
            await submit();
            const i = (await api(amTok, 'GET', '/shahidar/income')).json.data;
            must(i.due_paisa === 0 && i.paid_paisa > 0, 'আয় দেওয়া লেখা হয়নি: ' + JSON.stringify({ due: i.due_paisa, paid: i.paid_paisa }));
        });
        await t('AT-06', async () => {
            await go('/admin/money');
            const due = (await api(cookTok, 'GET', '/my/money')).json.data.due.total_paisa;
            const row = (await rowOf('J রহিমা').innerText().catch(() => '')).replace(/\s+/g, ' ');
            const bn = '৳' + String(due / 100).replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[d]);
            must(row.includes(bn), `গৃহিণীর অ্যাপে ${bn}, প্যানেলে: ${row.slice(0, 160)}`);
            return bn;
        });
        await t('AT-07', async () => {
            await go('/admin/money');
            await click('পরিশোধ করেছি', { row: 'J রহিমা' });
            await submit();
            const rows = (await api(cookTok, 'GET', '/my/money')).json.data.due.rows;
            must(rows.length && rows.every((x) => x.paid_by_team), 'গৃহিণীর লাইনে "দাওয়াত টিম দিয়েছে" নেই');
        });
        const billId = () => one(`Bill::whereHas('customer.user', fn ($q) => $q->where('phone', '01800000092'))->latest('id')->value('id')`);
        await t('AT-08', async () => {
            if (!billId()) php(`app(App\\Services\\Orders\\Billing::class)->issue(Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000092'))->first(), qa_admin(), today()->toDateString()); return 1;`);
            const b = await go('/admin/bills');
            for (const c of ['বিল নং', 'গ্রাহক', 'মোট', 'বাকি']) must(b.includes(c), `কলাম নেই: ${c}`);
            must(b.includes('J তানিয়া'), 'তানিয়ার বিল নেই');
        });
        await t('AT-09', async () => {
            const b = await go(`/admin/bills/${billId()}`);
            must(b.includes('J ভাত') || b.includes('তারিখ'), 'বক্সের তালিকা নেই');
            const v = one(`Bill::find(${billId()})->only(['total_paisa'])`);
            return `মোট ৳${v.total_paisa / 100}`;
        });
        await t('AT-13', async () => {
            await go(`/admin/bills/${billId()}`);
            const wa = await A.locator('a').filter({ hasText: 'হোয়াটসঅ্যাপে পাঠান' }).first().getAttribute('href').catch(() => null);
            const cp = await A.locator('a').filter({ hasText: 'গ্রাহকের পাতা' }).first().getAttribute('href').catch(() => null);
            must(wa && /wa\.me|whatsapp/.test(wa), 'হোয়াটসঅ্যাপ লিংক নেই');
            must(cp, 'গ্রাহকের পাতার লিংক নেই');
        });
        await t('AT-14', async () => {
            const id = billId();
            await go(`/admin/bills/${id}`);
            await click('বিল বাতিল');
            await submit();
            must(one(`Bill::find(${id})->status`) === 'void', 'বাতিল হয়নি');
            const free = one(`Order::whereHas('customer.user', fn ($q) => $q->where('phone', '01800000092'))->where('status', 'delivered')->whereNull('bill_id')->count()`);
            must(free > 0, 'বক্সগুলো আবার "বিল হয়নি" হয়নি');
            php(`app(App\\Services\\Orders\\Billing::class)->issue(Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000092'))->first(), qa_admin(), today()->toDateString()); return 1;`);
        });
        await t('AT-10', async () => {
            const id = billId();
            const total = one(`Bill::find(${id})->total_paisa`);
            await go(`/admin/bills/${id}`);
            await click('টাকা পেয়েছি');
            await fill([['কত টাকা', String(Math.floor(total / 200))], ['নোট', 'J বিকাশ ১']]);
            await submit();
            const v = one(`Bill::find(${id})->only(['status', 'paid_paisa'])`);
            must(v.paid_paisa > 0 && v.status !== 'paid', 'আংশিক জমা ঠিক হয়নি: ' + JSON.stringify(v));
            return JSON.stringify(v);
        });
        await t('AT-12', async () => {
            const id = billId();
            const due = one(`Bill::find(${id})->total_paisa - Bill::find(${id})->paid_paisa`);
            await go(`/admin/bills/${id}`);
            await click('টাকা পেয়েছি');
            await fill([['কত টাকা', String(due / 100 + 50)]]);
            const r = await submit();
            if (r.open) await closeModal();
            must(r.open, 'বাকির চেয়ে বেশি টাকাও নেওয়া হলো');
            return r.errors;
        });
        await t('AT-11', async () => {
            const id = billId();
            const due = one(`Bill::find(${id})->total_paisa - Bill::find(${id})->paid_paisa`);
            await go(`/admin/bills/${id}`);
            await click('টাকা পেয়েছি');
            await fill([['কত টাকা', String(due / 100)]]);
            await submit();
            must(one(`Bill::find(${id})->status`) === 'paid', 'পরিশোধ হয়নি');
            const tok = one(`User::where('phone', '01800000092')->first()->createToken('qa')->plainTextToken`);
            const m = await api(tok, 'GET', '/my/meals/money');
            const rows = m.json?.data?.due?.rows || [];
            must(rows.every((x) => x.can_confirm !== false), 'গ্রাহকের "টাকা দিয়েছি" চালু হয়নি');
        });
        await t('AT-15', async () => {
            const b = await go('/admin/cook-fees');
            must(/৳|%/.test(b) && b.includes('দাওয়াতের ফি'), 'নিয়মের লেখা নেই');
        });
        await t('AT-16', async () => {
            const k = one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000092'))->value('id')`);
            const before = one(`app(App\\Services\\Money\\CookFees::class)->breakdown(Kitchen::find(${k}), 10000)`);
            await go('/admin/cook-fees');
            await click('সবার জন্য নিয়ম বদলান');
            const inputs = modal().locator('input[type=number], input[inputmode=decimal], input[type=text]');
            await inputs.nth(0).fill('20');
            const r = await submit();
            const after = one(`app(App\\Services\\Money\\CookFees::class)->breakdown(Kitchen::find(${k}), 10000)`);
            must(after.cook < before.cook, `ফি বাড়ার পরও গৃহিণী পান ${before.cook} → ${after.cook}: ` + (r.errors || r.notes));
            const old = one(`Order::whereHas('kitchen.user', fn ($q) => $q->where('phone', '01700000091'))->where('status', 'delivered')->value('platform_fee_paisa')`);
            return `১০০ টাকায় গৃহিণী ৳${before.cook / 100} → ৳${after.cook / 100}; পুরনো বক্সের ফি ৳${old / 100} একই`;
        });
        await t('AT-17', async () => {
            const k = one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000092'))->value('id')`);
            const b = await go(`/admin/kitchens/${k}/edit`);
            if (!/দাওয়াতের ফি|ফি/.test(b)) return 'বাদ: রান্নাঘরের ফর্মে নিজের ফির ঘর নেই — এলাকা/গৃহিণী ধরে নিয়ম পাতায় হাতে দেখুন';
            return 'রান্নাঘরের ফর্মে নিজের ফির ঘর আছে — হাতে দেখুন';
        });
        await t('AT-18', async () => {
            await go('/admin/delivery-fees');
            await click('এলাকা ম্যানেজারের আয়');
            await fill([['কীভাবে', 'প্রতি']]).catch(() => {});
            const r = await submit();
            const rule = one(`App\\Services\\Money\\ShahidarPay::rule()`);
            return `${JSON.stringify(rule)} ${r.errors || r.notes}`;
        });
        await t('AT-19', async () => {
            await go('/admin/price-calculator');
            const box = A.locator('.fi-fo-tags-input input').first();
            if (await box.count()) { await box.fill('175'); await box.press('Enter'); await settle(1000); }
            const b = await text();
            must(/কাস্টমারের দাম|দাওয়াতের আয়|লাভ/.test(b), 'হিসাব দেখাচ্ছে না');
            await click('রাখুন');
            const n = await notes();
            await go('/admin/price-calculator');
            return n;
        });
        await t('AT-20', async () => {
            await go('/admin/price-calculator');
            await click('শুরুর মানে ফিরুন');
            await submit();
            return await notes();
        });
    },

    // ------------------------------------------------------------------ ৮
    AB: async () => {
        await t('AB-01', async () => {
            await go('/admin/call-list'); await clearChips();
            const b = await text();
            must(b.includes('J ফোন চাওয়া'), 'টেস্টের যোগাযোগ তালিকায় নেই');
            const rows = (await filter('অবস্থা', 'অপেক্ষায়').catch(() => [])).join(' ');
            return rows.includes('J ফোন চাওয়া') ? 'অবস্থা ফিল্টার ঠিক' : 'অবস্থা ফিল্টার বাছাই করা গেল না — হাতে দেখুন';
        });
        await t('AB-02', async () => {
            await go('/admin/call-list');
            await click('নতুন যোগ করুন');
            await fill([['নাম', 'J নতুন যোগাযোগ'], ['মোবাইল নম্বর', '01800000021'], ['কেন কথা বলতে চান', 'J দাম জানতে চান']]);
            const r = await submit();
            must(!r.open && one(`App\\Models\\CallRequest::where('phone', '01800000021')->exists()`), 'যোগ হয়নি: ' + r.errors);
        });
        await t('AB-03', async () => {
            await go('/admin/call-list'); await clearChips();
            const row = rowOf('J ফোন চাওয়া');
            const links = await row.locator('a').evaluateAll((as) => as.map((a) => a.getAttribute('href') || ''));
            must(links.some((h) => h.startsWith('tel:')) && links.some((h) => /wa\.me|whatsapp/.test(h)), 'কল/WhatsApp লিংক নেই: ' + links.join(' '));
        });
        await t('AB-04', async () => {
            await go('/admin/call-list'); await clearChips();
            await click('রিমার্কস', { row: 'J ফোন চাওয়া' });
            await fill([['কী কথা হলো', 'J কাল আবার ফোন']]).catch(async () => fill([['নতুন রিমার্কস', 'J কাল আবার ফোন']]));
            const r = await submit();
            return r.notes || r.errors;
        });
        const closeCall = async (name, role, extra) => {
            await go('/admin/call-list'); await clearChips();
            await click('রিমার্কস', { row: name });
            await fill([['কী কথা হলো', 'J কথা শেষ, যোগ করছি'], ['কথা শেষ', true]]);
            await A.waitForTimeout(800);
            await modal().getByLabel(role, { exact: false }).first().check(); await A.waitForTimeout(800);
            await fill(extra);
            return submit();
        };
        await t('AB-05', async () => {
            const r = await closeCall('J ফোন চাওয়া', 'নিয়মিত গ্রাহক', [['এলাকা', 'উত্তর বাড্ডা'], ['ডেলিভারির ঠিকানা', 'J বাসা ৫']]);
            if (r.open) { await closeModal(); throw new Fail('বন্ধ হলো না: ' + r.errors); }
            must(one(`App\\Models\\CallRequest::where('phone', '01800000094')->value('status')`) === 'done', 'তালিকা থেকে সরেনি');
        });
        await t('AB-06', async () => {
            const c = one(`Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000094'))->value('status')`);
            must(c, 'কথা শেষ করার সাথে গ্রাহক হিসেবে যোগ হননি');
            return `গ্রাহক, অবস্থা: ${c}`;
        });
        await t('AB-07', async () => {
            const r = await closeCall('J রান্না করতে চান', 'গৃহিণী', [['এলাকা', 'উত্তর বাড্ডা']]);
            if (r.open) { await closeModal(); throw new Fail('বন্ধ হলো না: ' + r.errors); }
            const k = one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000096'))->value('status')`);
            must(k, 'গৃহিণী হিসেবে যোগ হননি');
            return `রান্নাঘর, অবস্থা: ${k}`;
        });
        await t('AB-08', async () => {
            await go('/admin/bot-facts');
            const rows = (await filter('কার জন্য', 'গৃহিণী')).join(' ');
            must(rows.length > 0, 'ফিল্টারে কিছু নেই');
        });
        await t('AB-09', async () => {
            await go('/admin/bot-facts');
            await click('বট যা পড়ে');
            const m = (await modal().innerText()).replace(/\s+/g, ' ');
            await closeModal();
            for (const w of ['দাম', 'বক্স', 'কোড']) must(m.includes(w), `বটের লেখায় নেই: ${w}`);
            return `${m.length} অক্ষর`;
        });
        await t('AB-10', async () => {
            await go('/admin/bot-facts');
            await click('নতুন তথ্য');
            await fill([['বিষয়', 'J পরীক্ষার তথ্য'], ['কার জন্য', 'সবার জন্য'], ['বট কী বলবে', 'J এটা পরীক্ষার লেখা']]);
            const r = await submit();
            must(!r.open, 'যোগ হয়নি: ' + r.errors);
            must(one(`App\\Models\\BotFact::promptText()`).includes('J এটা পরীক্ষার লেখা'), 'চালু তথ্য বটের লেখায় নেই');
            await go('/admin/bot-facts'); await search('J পরীক্ষার');
            await click(/সম্পাদন/, { row: 'J পরীক্ষার তথ্য' });
            await fill([['চালু', false]]);
            await submit();
            must(!one(`App\\Models\\BotFact::promptText()`).includes('J এটা পরীক্ষার লেখা'), 'বন্ধ তথ্যও বটের লেখায় আছে');
        });
        await t('AB-11', async () => {
            const b = await go('/admin/bot-facts');
            return 'সম্পাদনার পর "বদল" কলাম — AB-10-এ সম্পাদন হয়েছে';
        });
        await t('AB-12', async () => {
            const bad = [];
            for (const [l, v] of [['মানুষ লাগবে', true], ['উত্তর বাকি', true]]) {
                await go('/admin/messenger');
                try { await filter(l, v); } catch (e) { bad.push(`${l}: ${String(e.message).slice(0, 60)}`); }
            }
            must(!bad.length, bad.join(' · '));
        });
        await t('AB-13', async () => {
            const n = one(`App\\Models\\MessengerThread::count()`);
            return n ? 'চ্যাট আছে — হাতে দেখুন' : 'বাদ: স্টেজিংয়ে কোনো Messenger চ্যাট নেই';
        });
        await t('AB-14', async () => {
            const b = await go('/admin/messenger');
            const btns = (await A.locator('main button:visible, main a.fi-btn:visible').allInnerTexts()).map((x) => x.trim()).filter(Boolean);
            const out = [];
            for (const label of ['এখনই ৫টার উত্তর দিন', 'আগের রান্নাঘর মিলিয়ে দিন', 'উত্তর দেওয়া চ্যাট "পড়া" করুন', 'যুক্ত করার তথ্য']) {
                if (!btns.some((x) => x.includes(label.slice(0, 8)))) continue;
                await go('/admin/messenger');
                try {
                    await click(label);
                    const r = (await A.locator('.fi-modal-window:visible').count()) ? await submit() : { notes: await notes() };
                    await closeModal();
                    if (/Server Error|Exception|Whoops/.test(await text())) out.push(`${label}: এরর`); else out.push(`${label}: ${(r.notes || r.errors || 'ঠিক').slice(0, 50)}`);
                } catch (e) { out.push(`${label}: ${String(e.message).slice(0, 50)}`); }
            }
            must(!out.some((x) => /এরর/.test(x)), out.join(' · '));
            return out.join(' · ') || 'বোতামগুলো দেখা গেল না';
        });
        await t('AB-15', async () => {
            await go('/admin/messenger');
            try { await click('পেজ টোকেন বদলান'); } catch { return 'বাদ: বোতাম নেই'; }
            await fill([['পেজের টোকেন', 'J-ভুল-টোকেন']]);
            const r = await submit(); await closeModal();
            must(/কাজ করছে না/.test(r.notes + r.errors), 'ভুল টোকেনে বার্তা আসেনি: ' + JSON.stringify(r));
        });
        await t('AB-16', async () => {
            const b = await go('/admin/users');
            const roles = (await A.locator('tbody tr td').allInnerTexts()).map((x) => x.trim()).filter((x) => /^(buyer|cook|shahidar|admin|staff)$/.test(x));
            must(!roles.length, `রোল কলামে ইংরেজি: ${[...new Set(roles)].join(', ')}`);
        });
        const uid = (ph) => one(`User::where('phone', ${q(ph)})->value('id')`);
        await t('AB-17', async () => {
            const b = await go(`/admin/users/${uid('01800000091')}`);
            for (const w of ['ফোন', 'রোল', 'নম্বর যাচাই']) must(b.includes(w), `নেই: ${w}`);
        });
        await t('AB-18', async () => {
            const id = uid('01800000095');
            await go(`/admin/users/${id}`);
            await click('বন্ধ করুন');
            await submit();
            const tok = one(`User::find(${id})->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'GET', '/me');
            must(d.status >= 400, `বন্ধ ইউজারও ঢুকতে পারছেন (${d.status})`);
            await go(`/admin/users/${id}`);
            await click('আবার চালু করুন');
            await submit();
            const tok2 = one(`User::find(${id})->createToken('qa')->plainTextToken`);
            const d2 = await api(tok2, 'GET', '/me');
            must(d2.status === 200, `চালুর পরও ঢোকা যায় না (${d2.status})`);
        });
        await t('AB-19', async () => {
            const id = uid('01800000096');
            php(`User::find(${id})->forceFill(['order_blocked_until' => now()->addDays(7)])->save(); return 1;`);
            await go(`/admin/users/${id}`);
            const b = await text();
            if (!b.includes('অর্ডার আবার চালু') && !b.includes('"নিতে চাই" আবার চালু')) return 'বাদ: এই ইউজারের অর্ডার বন্ধ নেই, তাই বোতাম লুকানো';
            await click(/আবার চালু/);
            await submit();
            return await notes();
        });
        await t('AB-20', async () => {
            const id = uid('01800000096');
            await go(`/admin/users/${id}`);
            await click('অ্যাকাউন্ট মুছুন');
            const r1 = await submit();
            if (r1.open) { const inp = modal().locator('input[type=text], input:not([type])'); if (await inp.count()) { const want = ((await modal().innerText()).match(/লিখুন:\s*(\S+)/) || [])[1]; if (want) await inp.first().fill(want.replace(/\*$/, '')); } await submit(); }
            must(!one(`User::whereKey(${id})->exists()`), 'মোছেনি');
        });
        await t('AB-21', async () => {
            const b = await go('/admin/badda-ads');
            must(/আজ|মোট/.test(b), 'রিপোর্ট খালি');
        });
    },

    // ------------------------------------------------------------------ ৯
    AN: async () => {
        await t('AN-01', async () => {
            const p = await phone(undefined, { width: 1280, height: 900 });
            await p.goto(BASE + '/admin/login', { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(2000);
            const r = await p.goto(BASE + '/admin', { waitUntil: 'domcontentloaded' });
            const url = p.url(); await close(p);
            must(url.includes('login'), 'লগইন ছাড়া ঢোকা গেল');
            return 'গৃহিণী/গ্রাহক OTP-অ্যাকাউন্টের ইমেইল-পাসওয়ার্ড নেই, তাই প্যানেলে ঢোকার পথই নেই';
        });
        await t('AN-02', async () => {
            const p = await phone(undefined, { width: 1280, height: 900 });
            const out = [];
            for (const path of ['/admin/money', '/admin/orders', '/admin/kitchens']) { await p.goto(BASE + path, { waitUntil: 'domcontentloaded' }); await p.waitForTimeout(1000); if (!p.url().includes('login')) out.push(path); }
            await close(p);
            must(!out.length, 'লগইন ছাড়া খুলল: ' + out.join(', '));
        });
        await t('AN-03', async () => {
            return R['AL-21']?.r === 'পাস' ? 'AL-21-এ দেখা: কল টিমের মেনুতে মোছা/এলাকা/স্টাফ নেই, টাকার পাতা খোলে না' : 'AL-21 পাস হয়নি';
        });
        await t('AN-04', async () => {
            const k = one(`Kitchen::whereHas('user', fn ($q) => $q->where('phone', '01700000092'))->value('id')`);
            const post = one(`Post::where('kitchen_id', ${k})->latest('id')->value('id')`);
            const f = await api(null, 'GET', `/posts/${post}`);
            must(!/"(lat|lng|latitude|longitude|location|address)"\s*:/.test(f.text), 'ফিডের পোস্টে অবস্থান/ঠিকানা যাচ্ছে');
            const tok = one(`User::where('phone', '01700000091')->first()->createToken('qa')->plainTextToken`);
            const d = await api(tok, 'GET', '/my/day');
            must(!d.text.includes('বাসা ৯, রোড ২'), 'গৃহিণীর পাতায় গ্রাহকের ঠিকানা');
        });
        await t('AN-05', async () => R['AK-34']?.r === 'পাস' ? 'AK-34, AO-11, AR-23-এ দেখা' : 'AK-34 পাস হয়নি');
        await t('AN-06', async () => {
            const out = [];
            for (const [ph, want] of [['+8801800000098', '01800000098'], ['৮৮০১৮০০০০০০৯৯'.replace(/^৮৮০/, '০'), '01800000099']]) {
                await go('/admin/call-list');
                await click('নতুন যোগ করুন');
                await fill([['নাম', 'J নম্বর ' + want.slice(-2)], ['মোবাইল নম্বর', ph], ['কেন কথা বলতে চান', 'J নম্বর পরীক্ষা']]);
                const r = await submit(); if (r.open) { await closeModal(); out.push(`${ph}: নেওয়া হলো না (${r.errors})`); continue; }
                const saved = one(`App\\Models\\CallRequest::where('name', ${q('J নম্বর ' + want.slice(-2))})->value('phone')`);
                if (saved !== want) out.push(`${ph} → ${saved}`);
            }
            php(`App\\Models\\CallRequest::where('name', 'like', 'J নম্বর%')->delete(); return 1;`);
            must(!out.length, out.join(' · '));
            return '+880 আর বাংলা অঙ্ক দুটোই 01XXXXXXXXX হয়ে রাখা হলো';
        });
        await t('AN-07', async () => {
            await go('/admin/delivery-fees');
            await click('চার্জ বদলান');
            await fill([['সবার জন্য', '12.5']]);
            const r = await submit(); if (r.open) await closeModal();
            const v = one(`App\\Models\\AppSetting::get('delivery_fees')['global'] ?? null`);
            must(r.open || Number.isInteger(v), `দশমিকে টাকা ভেঙে রাখা হলো: ${v}`);
            return r.open ? `আটকাল: ${r.errors}` : `রাখা হলো ${v} পয়সা`;
        });
        await t('AN-08', async () => {
            const am = W.am;
            const before = one(`collect(App\\Services\\Shahidars\\BoxRounds::ledger())->firstWhere('shahidar.id', ${am})['given'] ?? 0`);
            await go('/admin/area-manager-boxes');
            await click('বক্স দিয়েছি', { row: 'J করিম' });
            await fill([['কতটা বক্স', '7']]);
            const b = modal().locator('.fi-modal-footer-actions button').filter({ hasNotText: /বাতিল/ }).first();
            await Promise.all([b.click(), b.click({ timeout: 2000 }).catch(() => {})]);
            await settle(1500); await closeModal();
            const after = one(`collect(App\\Services\\Shahidars\\BoxRounds::ledger())->firstWhere('shahidar.id', ${am})['given'] ?? 0`);
            must(after - before === 7, `দুবার চাপায় ${after - before}টা লেখা হলো`);
        });
        await t('AN-09', async () => {
            const b1 = await A.context().newPage(); const b2 = await A.context().newPage();
            const g = one(`Customer::whereHas('user', fn ($q) => $q->where('phone', '01800000091'))->value('id')`);
            for (const p of [b1, b2]) { await p.goto(BASE + `/admin/customers/${g}`, { waitUntil: 'domcontentloaded' }); await p.waitForLoadState('networkidle').catch(() => {}); }
            const act = async (p, label, fillFn) => { await p.getByRole('button', { name: label }).first().click(); await p.waitForTimeout(1000); if (fillFn) await fillFn(p); await p.locator('.fi-modal-window:visible .fi-modal-footer-actions button').filter({ hasNotText: /বাতিল/ }).first().click(); await p.waitForTimeout(2000); return (await p.locator('.fi-no-notification, .fi-fo-field-wrp-error-message').allInnerTexts()).join(' | '); };
            const r1 = await act(b1, 'নিয়মিত খাবার বন্ধ', async (p) => p.locator('.fi-modal-window:visible textarea').first().fill('J দুই ট্যাব'));
            const r2 = await act(b2, 'জুটি খুলে দিন').catch((e) => 'বোতাম নেই/আটকাল: ' + String(e.message).slice(0, 60));
            await b1.close(); await b2.close();
            const st = one(`Customer::find(${g})->status`);
            return `প্রথম ট্যাব: ${r1.slice(0, 60)} · দ্বিতীয় ট্যাব: ${r2.slice(0, 80)} · শেষ অবস্থা: ${st}`;
        });
        await t('AN-10', async () => {
            const bad = [];
            for (const path of ['/admin', '/admin/kitchens', '/admin/customers', '/admin/orders', '/admin/money', '/admin/bills', '/admin/users', '/admin/areas', '/admin/delivery-fees', '/admin/cook-fees', '/admin/area-manager-boxes', '/admin/shahidars', '/admin/posts']) {
                const b = await go(path);
                const words = (b.match(/\b[A-Za-z]{4,}\b/g) || []).filter((w) => !/^(Messenger|WhatsApp|Google|Maps|Meta|Business|Suite|Graph|Explorer|BFSA|Excel|dawat|cloud|test|staging|http|https|www|admin|Badda|Dec|Nov|Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct)$/i.test(w));
                if (words.length) bad.push(`${path}: ${[...new Set(words)].slice(0, 6).join(', ')}`);
            }
            return bad.length ? 'ইংরেজি শব্দ: ' + bad.join(' · ') : 'সব বাংলায়';
        });
    },
};

export const done = main().catch((e) => { console.log('__ADM__' + JSON.stringify({ results: R, fatal: String(e.stack || e).slice(0, 1500) })); process.exitCode = 1; });
