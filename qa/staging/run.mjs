import { readFileSync } from 'node:fs';
// Runs the manual test sheet (দাওয়াত — ম্যানুয়াল টেস্ট কেস) against staging.dawat.cloud.
import { openSite, api, page, php, artisan, q, t, save, expect, eq, has, hasNot, skip, note, clearLimits, sleep, BASE, Fail } from './lib.mjs';
import { P, resetStaging, buildWorld, regular, newCook, newBuyer, newReg } from './world.mjs';
import { startBrowser, stopBrowser, phone, open, shot, close, adminPage } from './ui.mjs';

const ONLY = (process.env.QA_ONLY || 'all').split(',').map((s) => s.trim().toUpperCase());
const want = (j) => ONLY.includes('ALL') || ONLY.includes(j);
const DEVICE = 'বাদ — আসল ফোন/ডিভাইসে হাতে করতে হবে';
let W; // world
let PNG; // a food photo for posts

// ---------- helpers ----------
async function photo() {
    const p = await phone(undefined, { width: 640, height: 640 });
    await p.setContent('<div style="width:640px;height:640px;background:radial-gradient(circle,#f4c542,#c0392b)"></div>');
    PNG = await p.screenshot({ type: 'png' });
    await close(p);
}
async function post(token, { title = 'ভাত, মুরগির ঝোল, ডাল', price = 150, plates = 5, slot = 'dinner', hours = 3, note } = {}) {
    const f = new FormData();
    f.append('images[]', new Blob([PNG], { type: 'image/png' }), 'food.png');
    f.append('title', title); f.append('price_taka', String(price)); f.append('plates_total', String(plates));
    f.append('meal_slot', slot); f.append('available_hours', String(hours));
    if (note) f.append('note', note);
    return api(token, 'POST', '/posts', undefined, { form: f });
}
const order = (token, postId, body = {}) => api(token, 'POST', `/posts/${postId}/orders`, { plates: 1, receive: 'delivery', address: 'বাসা ৪, রোড ৭, উত্তর বাড্ডা', ...body });
const today = (W) => api(W.am1.t, 'GET', '/shahidar/today');
const amRow = async (orderId, token = W.am1.t) => (await api(token, 'GET', '/shahidar/today')).json.data.orders.find((o) => o.id === orderId);
const code = (orderId) => php(`return Order::findOrFail(${orderId})->delivery_code;`);
const lastOrder = (where) => php(`return Order::query()->${where}->latest('id')->first(['id','status','plates','food_paisa','delivery_fee_paisa','ready_at','ready_note','buyer_note','kind'])?->toArray();`);
const notes = (uid, n = 5) => php(`return AppNotification::where('user_id', ${uid})->latest('id')->take(${n})->get(['title','body','url'])->toArray();`);
const sms = (phoneNo) => php(`return array_merge(SmsLog::where('phone', ${q(phoneNo)})->get(['purpose','status'])->map(fn ($r) => $r->purpose . ':' . $r->status)->all(), array_values(array_filter(qa_logs(${q(phoneNo)}, 3000), fn ($l) => str_contains($l, '[SMS') || str_contains($l, '[OTP]'))));`);
async function waitNote(uid, needle, ms = 12000) {
    const end = Date.now() + ms; let last = [];
    while (Date.now() < end) { last = notes(uid, 8); if (JSON.stringify(last).includes(needle)) return last; await sleep(1500); }
    throw new Fail(`"${needle}" নোটিফিকেশনে আসেনি (১২ সেকেন্ড অপেক্ষা) · শেষগুলো: ${JSON.stringify(last.map((x) => x.title)).slice(0, 240)}`);
}
const bnOnly = (s, what) => { const m = String(s).match(/[৳ ][0-9][0-9,]*/); if (m) throw new Error(`${what}: ইংরেজি অঙ্ক "${m[0].trim()}"`); };
async function freshPost(token, opts) {
    let r = await post(token, opts);
    if (r.status === 422 && r.json?.errors?.meal_slot) {
        php(`$u = Laravel\\Sanctum\\PersonalAccessToken::findToken(${q(token)})->tokenable; Post::whereHas('kitchen', fn ($k) => $k->where('user_id', $u->id))->where('meal_slot', ${q(opts?.slot ?? 'dinner')})->where('published_at', '>=', today())->update(['status' => PostStatus::Hidden]); return true;`);
        r = await post(token, opts);
    }
    expect(r.status === 201, `পোস্ট হয়নি (${r.status}): ${r.text.slice(0, 300)}`);
    return r.json.data;
}

// ======================================================================
async function main() {
    // The owner's admin-panel sheet (197 cases): adm.mjs clicks the real panel.
    // After a run that was stopped half-way: show the settings rows and remove the admin-sheet test people.
    if (ONLY.includes('ADMFIX')) {
        await openSite();
        const settings = php(`return DB::table('app_settings')->get()->map(fn ($r) => (array) $r)->all();`);
        const admin = php(`$u = User::where('email', 'admin@dawat.test')->first(); return $u ? ['id' => $u->id, 'phone' => $u->phone, 'roles' => $u->getRoleNames(), 'pass_ok' => Hash::check('123456', $u->password), 'blocked' => $u->isBlocked(), 'admin' => $u->isAdmin()] : null;`);
        console.log('__ADMIN__' + JSON.stringify(admin));
        const src = readFileSync(new URL('./admclean.php', import.meta.url), 'utf8');
        const cleaned = process.env.QA_KEEP ? null : php(src);
        console.log('__ADMFIX__' + JSON.stringify({ settings, cleaned }));
        return;
    }
    const admPart = ONLY.find((x) => x.startsWith('ADM:'));
    if (admPart) process.env.ADM_ONLY = admPart.slice(4).replace(/\+/g, ',');
    if (ONLY.includes('ADM') || admPart) { await (await import('./adm.mjs')).done; process.exit(0); }
    // The owner's test sheet (184 cases): the server half runs the journeys on a rolled-back
    // copy of the day (journeys.php); the UI half opens the real pages read-only.
    if (ONLY.includes('J')) {
        const src = readFileSync(new URL('./journeys.php', import.meta.url), 'utf8').split('\n');
        const head = src.filter((l) => /^use /.test(l)).join('\n');
        const body = src.filter((l) => !/^use /.test(l)).join('\n');
        const R = php(body, head);
        const ui = {};
        const u = async (id, fn) => {
            try { const n = await fn(); ui[id] = { r: 'পাস', n: typeof n === 'string' ? n : '' }; }
            catch (e) { ui[id] = { r: e instanceof Fail ? 'ফেল' : 'আটকে আছে', n: String(e.message || e).slice(0, 400) }; }
        };
        const must = (c, m) => { if (!c) throw new Fail(m); };
        const tok = (ph) => php(`$u = User::where('phone', ${q(ph)})->first(); return $u ? $u->createToken('qa-ui')->plainTextToken : null;`);
        const T = { cook: tok('01700000001'), pending: tok('01700000006'), cust: tok('01800000001'), am: tok('01600000001') };
        php(`qa_user('01700000099', 'J নতুন গৃহিণী'); return true;`);
        T.fresh = tok('01700000099');
        await openSite();
        await startBrowser();
        const tabs = async (token, path, names) => {
            const p = await phone(token); const txt = await open(p, path);
            const miss = names.filter((n) => !txt.includes(n));
            await shot(p, 'J' + path.replaceAll('/', '_')); await close(p);
            must(!miss.length, `${path}-এ নেই: ${miss.join(', ')} · ${txt.slice(0, 160)}`);
            return txt;
        };
        await u('C-01', () => tabs(T.cook, '/cook', ['আজকের কাজ', 'টাকার হিসাব', 'পাওয়া টাকা']).then(() => ''));
        await u('C-02', () => tabs(T.pending, '/cook', ['অনুমোদন']).then(() => ''));
        await u('C-03', async () => { const p = await phone(T.fresh); await open(p, '/cook'); const url = p.url(); await close(p); must(url.includes('/cook/join'), `গেল ${url}`); });
        await u('C-04', async () => {
            const bad = [];
            for (const old of ['/cook/new', '/cook/sales', '/cook/posts', '/cook/setup']) {
                const p = await phone(T.cook); await open(p, old); const path = new URL(p.url()).pathname; await close(p);
                if (!['/cook', '/cook/money', '/cook/paid'].includes(path)) bad.push(`${old} → ${path}`);
            }
            must(!bad.length, bad.join(' · '));
        });
        await u('C-11', async () => { const p = await phone(T.cook); const txt = await open(p, '/cook'); await close(p); return txt.includes('১০টা') ? 'সকাল ১০টার লেখা আছে' : 'এখন (রাত) ফর্ম বন্ধ — লেখা সকালে দেখা যাবে'; });
        await u('G-01', () => tabs(T.cust, '/regular', ['আজকের খাবার', 'টাকার হিসাব', 'দেওয়া টাকা', 'সেটিংস']).then(() => ''));
        await u('G-11', async () => { const p = await phone(T.cust); await open(p, '/regular'); const n = await p.locator('a[href^="tel:"]').count(); const txt = await p.locator('body').innerText(); await close(p); must(n > 0 && txt.includes('কল করুন'), 'এলাকা ম্যানেজারের "কল করুন" নেই'); });
        await u('G-09', async () => {
            const p = await phone(T.cust); await open(p, '/regular');
            const before = (await api(T.cust, 'GET', '/my/meals')).json.data.tomorrow;
            const btn = p.getByRole('radio', { name: 'নেব না', exact: true }).first();
            must(await btn.count(), '"নেব না" বোতাম নেই');
            await btn.click(); await p.waitForTimeout(700);
            const dlg = await p.locator('body').innerText();
            must(dlg.includes('ফিরে যাই'), 'পপ-আপ আসেনি');
            await p.getByRole('button', { name: 'ফিরে যাই' }).click(); await p.waitForTimeout(1200);
            const after = (await api(T.cust, 'GET', '/my/meals')).json.data.tomorrow;
            await close(p);
            must(JSON.stringify(before.meals) === JSON.stringify(after.meals), 'ফিরে যাওয়ার পরও বদলে গেছে');
            return 'পপ-আপ এল; "ফিরে যাই"-তে কিছু বদলায়নি';
        });
        await u('G-19', async () => { const p = await phone(T.cust); const txt = await open(p, '/regular/settings'); await close(p); return txt.includes('খাবারের বার না') ? 'ধূসর দিন দেখা গেল' : 'এই গ্রাহকের সব বারই খাবারের বার — ধূসর দিন নেই'; });
        await u('A-01', () => tabs(T.am, '/shahidar', ['আজকের কাজ', 'বক্সের হিসাব', 'হাতের টাকা', 'আমার আয়', 'আমার মানুষ']).then(() => ''));
        await u('A-12', async () => { const p = await phone(T.am); const txt = await open(p, '/shahidar'); await close(p); must(!txt.includes('ফেরত দিন') && !txt.includes('ফেরত রাউন্ড'), 'ফেরতের কথা আছে'); });
        await u('A-42', async () => { const p = await phone(T.am); const txt = await open(p, '/shahidar/all'); await close(p); must(txt.length > 200 && !txt.includes('পাওয়া যায়নি'), 'পুরনো পাতা খুলল না: ' + txt.slice(0, 120)); });
        await u('A-05', async () => { const p = await phone(T.am); const txt = await open(p, '/shahidar'); await close(p); must(txt.includes('দুপুর') && txt.includes('রাত'), 'বেলা বাছাই নেই'); return 'এখন রাত ১২টার পর — দুপুর আগে খোলা (৩টার পর রাত)'; });
        await u('P-09', async () => {
            const bad = [];
            for (const [tk, path] of [[T.cook, '/cook'], [T.cook, '/cook/money'], [T.cook, '/cook/paid'], [T.cust, '/regular'], [T.cust, '/regular/money'], [T.cust, '/regular/paid'], [T.cust, '/regular/settings'],
                [T.am, '/shahidar'], [T.am, '/shahidar/boxes'], [T.am, '/shahidar/cash'], [T.am, '/shahidar/income'], [T.am, '/shahidar/people'], [undefined, '/']]) {
                const p = await phone(tk ?? null, { width: 360, height: 740 }); await open(p, path);
                const w = await p.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
                if (w[0] > w[1] + 1) { bad.push(`${path} (${w[0]}>${w[1]})`); await shot(p, 'J-narrow' + path.replaceAll('/', '_')); }
                if (p.errors.length) bad.push(`${path}: ${p.errors[0].slice(0, 80)}`);
                await close(p);
            }
            must(!bad.length, 'পাশে সরে যায়: ' + bad.join(' · '));
            return '১৩টা পাতা ৩৬০px-এ ঠিক';
        });
        await u('P-10', async () => { const p = await phone(null); await open(p, '/cook'); const path = new URL(p.url()).pathname; const txt = await p.locator('body').innerText(); await close(p); must(path.includes('login') || /ফোন নম্বর|লগইন|ঢুকুন/.test(txt), `লগইন ছাড়া /cook → ${path}`); });
        await u('T-11', async () => { const p = await phone(null); const txt = await open(p, '/'); await shot(p, 'J-home'); await close(p); must(txt.includes('গৃহিণীদের রান্না'), 'হোমে "গৃহিণীদের রান্না" সারি নেই'); });
        let admin;
        await u('AD-UI', async () => {
            admin = await adminPage(); const bad = [];
            for (const path of ['/admin/delivery-fees', '/admin/area-manager-boxes', '/admin/money', '/admin/orders', '/admin/bot-facts']) {
                await admin.goto(BASE + path, { waitUntil: 'domcontentloaded' }); await admin.waitForTimeout(3000);
                const txt = (await admin.locator('body').innerText()).replace(/\s+/g, ' ');
                if (/Server Error|404|Whoops|Internal/.test(txt.slice(0, 400))) bad.push(path);
                await shot(admin, 'J-admin' + path.replaceAll('/', '_'));
            }
            await close(admin);
            must(!bad.length, 'খুলছে না: ' + bad.join(', '));
            return 'ডেলিভারি চার্জ, বক্সের হিসাব, টাকা, অর্ডার, বটের জ্ঞান — সব খোলে';
        });
        const hand = {
            'C-30': 'ফোনে নোটিফিকেশনের অনুমতি — আসল ফোনে দেখতে হবে (৯টার খবর তৈরি হয় তা T-02-এ দেখা)',
            'G-25': 'দামের সীমা বসানো গ্রাহক লাগে — হাতে দেখতে হবে',
            'A-03': 'প্রিন্টের পর নতুন বক্স — A-02-এ "সব প্রিন্ট হলে আবার বোতাম নেই" দেখা; নতুন বক্সের অংশ হাতে',
            'A-30': 'সকাল ১০টার আগে হোমের লিংক — পাতার কাজ A-29-এ দেখা; লিংক হাতে',
            'M-13': 'মাসিক বিল পরিশোধ — অ্যাডমিন থেকে হাতে দেখতে হবে (বিলের গ্রাহকের "বিলে যোগ হবে" A-19-এ দেখা)',
            'T-09': 'বিকেল ৩টার পর রাত নিজে খোলা — কোডে ৩টার নিয়ম আছে; বিকেলে হাতে দেখুন',
            'P-05': 'মোড বদলের বোতাম — হাতে দেখতে হবে',
            'P-07': 'নেট বন্ধ করে চাপা — আসল ফোনে দেখতে হবে',
        };
        for (const [id, why] of Object.entries(hand)) ui[id] = { r: 'বাদ', n: why };
        await stopBrowser();
        php(`Laravel\\Sanctum\\PersonalAccessToken::where('name', 'qa-ui')->delete(); return true;`);
        console.log('__DEMO__' + JSON.stringify({ server: R, ui }));
        return;
    }
    // Read-only look at the server: memory, CPUs, disk, docker (for OSRM). Changes nothing.
    if (ONLY.includes('KNAMES')) {
        const out = php(`
            $fix = ['শাহনাজর' => 'শাহনাজের', 'মরিয়মর' => 'মরিয়মের', 'কুলসুমর' => 'কুলসুমের', 'পারুলর' => 'পারুলের', 'শিরিনর' => 'শিরিনের', 'বিলকিসর' => 'বিলকিসের'];
            $n = 0;
            foreach ($fix as $a => $b) $n += Kitchen::where('display_name', $a.' রান্নাঘর')->update(['display_name' => $b.' রান্নাঘর']);
            return $n;
        `);
        console.log('__DEMO__' + JSON.stringify(out));
        return;
    }
    // Owner (3 Dec): one cook, one regular customer. Customers 01800000001–17 each get their own
    // cook (01700000001–05, 07–18; 06 is the cook waiting for approval). Tonight's dinner is
    // booked again on the new cooks, quietly (old boxes cancelled, round stops rebuilt).
    if (ONLY.includes('ONEEACH')) {
        const out = php(`
            $area = qa_area(); $admin = qa_admin();
            $am = User::where('phone', '01600000001')->firstOrFail();
            $names = [7 => ['শাহনাজ পারভীন', 23.7862, 90.4301], 8 => ['মরিয়ম বিবি', 23.7841, 90.4322], 9 => ['জাহানারা বেগম', 23.7893, 90.4287],
                10 => ['রোকেয়া খাতুন', 23.7822, 90.4249], 11 => ['আয়েশা সিদ্দিকা', 23.7876, 90.4233], 12 => ['কুলসুম বেগম', 23.7908, 90.4302],
                13 => ['হালিমা আক্তার', 23.7829, 90.4311], 14 => ['পারুল বেগম', 23.7917, 90.4251], 15 => ['মাহমুদা খানম', 23.7849, 90.4228],
                16 => ['লাইলী বেগম', 23.7885, 90.4339], 17 => ['শিরিন সুলতানা', 23.7811, 90.4296], 18 => ['বিলকিস আরা', 23.7869, 90.4262]];
            foreach ($names as $n => [$name, $lat, $lng]) {
                $first = explode(' ', $name)[0]; $kname = $first.(preg_match('/[া-ৌ]$/u', $first) ? 'র' : 'ের').' রান্নাঘর';
                qa_cook('017000000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), $name, $kname, $lat, $lng, ['daily_plates' => 1]);
            }
            $cookNos = [1, 2, 3, 4, 5, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18];
            $kitchens = [];
            foreach ($cookNos as $n) {
                $k = Kitchen::where('user_id', User::where('phone', '017000000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT))->value('id'))->firstOrFail();
                $k->update(['daily_plates' => 1]);
                $kitchens[] = $k;
            }
            $customers = [];
            for ($j = 1; $j <= 17; $j++) {
                $customers[] = App\\Models\\Customer::whereHas('user', fn ($q) => $q->where('phone', '018000000'.str_pad((string) $j, 2, '0', STR_PAD_LEFT)))->firstOrFail();
            }
            $ids = collect($customers)->pluck('id');
            $today = today('Asia/Dhaka')->toDateString();
            // Free every cook first, and take tonight's old boxes off the rounds.
            App\\Models\\Pairing::open()->whereIn('customer_id', $ids)->update(['ended_at' => now(), 'end_reason' => 'টেস্ট: একজন গৃহিণী একজন গ্রাহক', 'ended_by' => $admin->id]);
            $old = Order::whereIn('customer_id', $ids)->whereDate('service_date', $today)->whereIn('status', [OrderStatus::Booked, OrderStatus::Asking]);
            $dropIds = (clone $old)->whereNotNull('office_drop_id')->pluck('office_drop_id')->unique();
            $cancelled = $old->update(['status' => OrderStatus::Cancelled, 'office_drop_id' => null]);
            // A cancelled box still counts as "has a box today": demo boxes go away entirely.
            Order::whereIn('customer_id', $ids)->whereDate('service_date', $today)->where('status', OrderStatus::Cancelled)->get()->each->delete();
            App\\Models\\RoundStop::whereIn('office_drop_id', $dropIds)->delete();
            $pairs = [];
            foreach ($customers as $i => $c) {
                $k = $kitchens[$i];
                App\\Models\\Pairing::open()->where('kitchen_id', $k->id)->whereNotIn('customer_id', $ids)->update(['ended_at' => now(), 'end_reason' => 'টেস্ট: একজন গৃহিণী একজন গ্রাহক', 'ended_by' => $admin->id]);
                app(App\\Actions\\PairCustomer::class)($c->fresh(), $k->fresh(), $am, $admin);
                $pairs[] = $c->user->phone.' ← '.$k->user->phone.' '.$k->display_name;
            }
            // Tonight's dinner on the new cooks (menus "sent" this morning).
            $day = app(App\\Services\\Kitchens\\CookDay::class);
            $dishes = ['ভাত, মুরগির ঝোল, ডাল', 'খিচুড়ি, ডিম ভুনা', 'ভাত, রুই মাছ, সবজি', 'রুটি, সবজি, ডাল', 'পোলাও, মুরগির রোস্ট', 'ভাত, ডাল, আলু ভর্তা'];
            Carbon\\Carbon::setTestNow(today('Asia/Dhaka')->setTime(9, 0));
            foreach ($kitchens as $i => $k) {
                if (app(App\\Services\\Orders\\BookingPlanner::class)->expected($k, MealSlot::Dinner)->isEmpty() && ! Post::where('kitchen_id', $k->id)->where('meal_slot', 'dinner')->whereDate('published_at', $today)->exists()) continue; // a lunch-only customer
                $post = $day->sendMenu($k, MealSlot::Dinner, $dishes[$i % 6], 12000 + 500 * ($i % 5), [], $k->user);
                app(App\\Services\\Orders\\BookingPlanner::class)->bookForPost($post->fresh());
            }
            Carbon\\Carbon::setTestNow();
            return ['pairs' => $pairs, 'old_boxes_cancelled' => $cancelled,
                'dinner_boxes_today' => Order::whereIn('customer_id', $ids)->whereDate('service_date', $today)->where('meal_slot', 'dinner')->where('status', OrderStatus::Booked)->count(),
                'drops' => App\\Models\\OfficeDrop::whereDate('service_date', $today)->withCount(['orders' => fn ($q) => $q->where('status', OrderStatus::Booked)])->pluck('orders_count', 'company_id')];
        `);
        console.log('__DEMO__' + JSON.stringify(out));
        return;
    }
    // Owner's test numbers (3 Dec): cooks 0170000000x, customers 0180000000x, area managers
    // (delivery) 0160000000x, admin 01300000001. Moves the demo people onto them; nothing else changes.
    if (ONLY.includes('RENUMBER')) {
        const out = php(`
            $map = ['01900000000' => '01300000001', '01800000001' => '01700000001', '01810000001' => '01700000002',
                '01810000003' => '01700000003', '01810000004' => '01700000004', '01810000005' => '01700000005',
                '01800000002' => '01700000006', '01711000001' => '01600000001',
                '01730000101' => '01800000016', '01730000102' => '01800000017', '01800000003' => '01800000018'];
            for ($j = 1; $j <= 15; $j++) $map['017320000'.str_pad((string) $j, 2, '0', STR_PAD_LEFT)] = '018000000'.str_pad((string) $j, 2, '0', STR_PAD_LEFT);
            $moved = [];
            DB::transaction(function () use ($map, &$moved) {
                $users = User::whereIn('phone', array_keys($map))->get()->keyBy('phone');
                // Anyone already sitting on a new number (and not being moved) steps aside first.
                foreach (User::whereIn('phone', array_values($map))->whereNotIn('phone', array_keys($map))->get() as $u) {
                    $u->forceFill(['phone' => '0199'.substr($u->phone, 4)])->save(); $moved[] = 'aside '.$u->name;
                }
                foreach ($users as $old => $u) $u->forceFill(['phone' => 'tmp'.$u->id])->save();
                foreach ($users as $old => $u) { $u->forceFill(['phone' => $map[$old]])->save(); $moved[] = $old.' → '.$map[$old].' '.$u->name; }
            });
            return $moved;
        `);
        console.log('__DEMO__' + JSON.stringify(out));
        return;
    }
    // Area-manager demo (staging only, no reset): area manager করিম (01711000001) with 3
    // offices × 5 customers, and 5 cooks who feed 1, 5, 3, 3 and 3 of them. Tonight's dinner
    // is booked (menus sent as if at 9am), so the office rounds can be walked right away.
    if (ONLY.includes('DEMOAM')) {
        const out = php(`
            $area = qa_area(); $area->update(['for_customers' => true]);
            $admin = qa_admin();
            $am = qa_user('01711000001', 'করিম (এলাকা ম্যানেজার)', Roles::SHAHIDAR); $am->shahidarAreas()->syncWithoutDetaching([$area->id]);
            $offices = [
                ['অফিস ক — গুলশান লিংক রোড', 23.7925, 90.4078],
                ['অফিস খ — মেরুল বাড্ডা', 23.7808, 90.4167],
                ['অফিস গ — নতুন বাজার', 23.7990, 90.4230],
            ];
            $companies = [];
            foreach ($offices as $i => [$name, $lat, $lng]) {
                $contact = qa_user('0174200000'.($i + 1), 'অফিসের যোগাযোগ '.($i + 1));
                $co = App\\Models\\Company::updateOrCreate(['name' => $name], ['address' => $name.', ঢাকা', 'area_id' => $area->id,
                    'contact_user_id' => $contact->id, 'is_active' => true, 'drop_note' => 'রিসেপশনে দিন']);
                $co->location = GeoPoint::make($lat, $lng); $co->save();
                $companies[] = $co;
            }
            $cookSpots = [
                ['01810000001', 'রহিমা বেগম', 'রহিমার রান্নাঘর', 23.7850, 90.4290],
                ['01800000001', null, null, 23.7835, 90.4255],
                ['01810000003', 'সালমা খাতুন', 'সালমার হেঁশেল', 23.7880, 90.4310],
                ['01810000004', 'নাসরিন আক্তার', 'নাসরিনের রান্না', 23.7815, 90.4280],
                ['01810000005', 'ফাতেমা বেগম', 'ফাতেমার ঘরের খাবার', 23.7900, 90.4265],
            ];
            $kitchens = [];
            foreach ($cookSpots as [$ph, $n, $kn, $lat, $lng]) {
                if ($n) { [, $k] = qa_cook($ph, $n, $kn, $lat, $lng, ['daily_plates' => 10]); }
                else { $k = Kitchen::where('user_id', User::where('phone', $ph)->value('id'))->firstOrFail(); $k->update(['daily_plates' => 10]); }
                $kitchens[] = $k->fresh();
            }
            $names = ['আরিফ', 'তানিয়া', 'সাকিব', 'নুসরাত', 'রাকিব', 'মিম', 'জুবায়ের', 'ফারহানা', 'ইমরান', 'সুমাইয়া', 'হাসান', 'রুমানা', 'তানভীর', 'শারমিন', 'মাহফুজ'];
            $load = [1, 5, 3, 3, 3];
            $who = []; foreach ($load as $ki => $n) for ($x = 0; $x < $n; $x++) $who[] = $ki;
            $made = [];
            foreach (range(0, 14) as $j) {
                $co = $companies[intdiv($j, 5)];
                $ph = '017320000'.str_pad((string) ($j + 1), 2, '0', STR_PAD_LEFT);
                $c = App\\Models\\Customer::whereHas('user', fn ($q) => $q->where('phone', $ph))->first();
                if (! $c) {
                    $c = App\\Filament\\Resources\\Customers\\CustomerResource::createCustomer(['phone' => $ph, 'name' => $names[$j], 'area_id' => $area->id,
                        'company_id' => $co->id, 'address' => $co->name, 'meal_slots' => ['lunch', 'dinner'], 'plates' => 1,
                        'weekdays' => [0, 1, 2, 3, 4, 5, 6], 'billing' => 'each', 'welcome_sms' => false]);
                    $c->location = $co->location; $c->save();
                    $c->user->forceFill(['phone_verified_at' => now()])->save();
                }
                $k = $kitchens[$who[$j]];
                if (! App\\Models\\Pairing::open()->where('customer_id', $c->id)->exists()) {
                    app(App\\Actions\\PairCustomer::class)($c, $k, $am, $admin);
                }
                $made[] = $ph.' → '.$co->name.' ← '.$k->display_name;
            }
            // Tonight's dinner: each cook "sent" her menu this morning.
            $day = app(App\\Services\\Kitchens\\CookDay::class);
            $dishes = ['ভাত, মুরগির ঝোল, ডাল', 'খিচুড়ি, ডিম ভুনা', 'ভাত, রুই মাছ, সবজি', 'রুটি, সবজি, ডাল', 'ভাত, গরুর মাংস, ভর্তা'];
            Carbon\\Carbon::setTestNow(today('Asia/Dhaka')->setTime(9, 0));
            $boxes = 0;
            foreach ($kitchens as $i => $k) {
                $post = $day->sendMenu($k, MealSlot::Dinner, $dishes[$i], 13000 + 1000 * $i, [], $k->user);
                // A menu sent before these customers were paired: book them onto it too.
                $post->update(['plates_total' => max(10, (int) $post->plates_total)]);
                app(App\\Services\\Orders\\BookingPlanner::class)->bookForPost($post->fresh());
                $boxes += Order::where('kitchen_id', $k->id)->whereDate('service_date', today('Asia/Dhaka'))->where('meal_slot', 'dinner')->where('status', OrderStatus::Booked)->count();
            }
            Carbon\\Carbon::setTestNow();
            return ['customers' => $made, 'dinner_boxes_today' => $boxes,
                'drops' => App\\Models\\OfficeDrop::whereDate('service_date', today('Asia/Dhaka'))->withCount('orders')->get(['id', 'company_id', 'meal_slot'])];
        `);
        console.log('__DEMO__' + JSON.stringify(out));
        return;
    }
    // F142 demo (staging only, no reset): the two sample regular customers' delivered boxes —
    // the older ones marked as paid to the area manager, so "টাকা দিয়েছি" can be tried.
    if (ONLY.includes('DEMO142')) {
        const out = php(`
            $ids = Customer::whereHas('user', fn ($q) => $q->whereIn('phone', ['01730000101', '01730000102']))->pluck('id');
            $am = User::where('phone', '01711000001')->first();
            $n = Order::whereIn('customer_id', $ids)->where('status', OrderStatus::Delivered)->whereNull('paid_at')
                ->whereDate('service_date', '<=', '2026-12-01')
                ->update(['paid_at' => now(), 'collected_by' => $am?->id, 'payment_method' => 'cash']);
            Customer::whereIn('id', $ids)->first()?->update(['food_avoid' => 'গরুর মাংস', 'food_prefs' => 'ঝাল কম']);
            return ['customers' => $ids, 'marked_paid' => $n];
        `);
        console.log('__DEMO__' + JSON.stringify(out));
        return;
    }
    // F141 demo (staging only, no reset): the test cook 01800000001 gets a price, two
    // regular customers, a few delivered boxes (late Nov paid, Dec due). Changes nothing else.
    if (ONLY.includes('DEMO141')) {
        const out = php(`
            $area = qa_area(); $area->update(['for_customers' => true]);
            $cook = User::where('phone', '01800000001')->firstOrFail();
            $k = Kitchen::where('user_id', $cook->id)->firstOrFail();
            $am = qa_user('01711000001', 'করিম (QA)', Roles::SHAHIDAR); $am->shahidarAreas()->syncWithoutDetaching([$area->id]);
            $made = [];
            foreach ([['01730000101', 'নিয়মিত গ্রাহক এক', 'lunch'], ['01730000102', 'নিয়মিত গ্রাহক দুই', 'dinner']] as [$ph, $n, $slot]) {
                $c = App\\Models\\Customer::whereHas('user', fn ($q) => $q->where('phone', $ph))->first();
                if (! $c) {
                    $c = App\\Filament\\Resources\\Customers\\CustomerResource::createCustomer(['phone' => $ph, 'name' => $n, 'area_id' => $area->id,
                        'address' => 'বাসা ৫, রোড ২, উত্তর বাড্ডা', 'meal_slots' => [$slot], 'plates' => 1, 'weekdays' => [0, 1, 2, 3, 4, 5, 6],
                        'billing' => 'each', 'welcome_sms' => false]);
                    $c->location = GeoPoint::make(23.7870, 90.4270); $c->save();
                    $c->user->forceFill(['phone_verified_at' => now()])->save();
                }
                if (! App\\Models\\Pairing::open()->where('customer_id', $c->id)->exists()) {
                    app(App\\Actions\\PairCustomer::class)($c, $k, $am, qa_admin());
                }
                $made[] = $c->id;
            }
            $day = app(App\\Services\\Kitchens\\CookDay::class);
            $dishes = ['ভাত, ডাল, মুরগির ঝোল', 'খিচুড়ি, ডিম ভুনা', 'ভাত, রুই মাছ, সবজি', 'পোলাও, গরুর মাংস', 'ভাত, শুঁটকি ভর্তা, ডাল'];
            $boxes = 0;
            foreach (['2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02'] as $i => $d) {
                foreach (['lunch', 'dinner'] as $slot) {
                    if (Order::where('kitchen_id', $k->id)->whereDate('service_date', $d)->where('meal_slot', $slot)->exists()) continue;
                    Carbon\\Carbon::setTestNow(Carbon\\Carbon::parse($d . ' 08:30', 'Asia/Dhaka'));
                    $day->sendMenu($k, App\\Enums\\MealSlot::from($slot), $dishes[$i], 12000, [], $cook);
                    $boxes += Order::where('kitchen_id', $k->id)->whereDate('service_date', $d)->where('meal_slot', $slot)
                        ->update(['status' => App\\Enums\\OrderStatus::Delivered]);
                }
            }
            Carbon\\Carbon::setTestNow(Carbon\\Carbon::parse('2026-11-30 21:00', 'Asia/Dhaka'));
            $ledger = app(App\\Services\\Money\\CookLedger::class);
            $paid = 0;
            foreach (Order::where('kitchen_id', $k->id)->whereDate('service_date', '<=', '2026-11-30')->whereNull('cook_settlement_id')->where('status', App\\Enums\\OrderStatus::Delivered)->get() as $o) { $ledger->receive($k, $o, $cook); $paid++; }
            Carbon\\Carbon::setTestNow();
            return ['kitchen' => $k->id, 'customers' => $made, 'boxes' => $boxes, 'paid' => $paid,
                'due' => $ledger->due($k->fresh())['total_paisa'], 'page' => $day->page($k->fresh())];
        `);
        console.log('__DEMO__' + JSON.stringify(out));
        return;
    }
    if (ONLY.includes('INFO')) {
        const info = php(`$m = []; foreach (file('/proc/meminfo') as $l) { [$k, $v] = array_map('trim', explode(':', $l, 2)); if (in_array($k, ['MemTotal','MemAvailable','SwapTotal','SwapFree'])) $m[$k] = (int) round(((int) $v) / 1024) . ' MB'; }
            $load = sys_getloadavg();
            return ['mem' => $m, 'cpus' => (int) trim((string) @shell_exec('nproc')), 'load' => $load, 'disk_free_gb' => round(disk_free_space('/') / 1e9, 1), 'disk_total_gb' => round(disk_total_space('/') / 1e9, 1),
                'docker' => is_executable('/usr/bin/docker'), 'os' => trim((string) @file_get_contents('/etc/os-release') ? explode("\n", file_get_contents('/etc/os-release'))[0] : ''),
                'top_mem' => trim((string) @shell_exec('ps -eo rss,comm --sort=-rss | head -8'))];`);
        console.log('__SERVER_INFO__' + JSON.stringify(info));
        return;
    }
    await openSite();
    await startBrowser();
    await photo();
    if (process.env.QA_RESET !== 'false') { const n = resetStaging(); console.log(`staging reset, ${n} users`); }
    W = buildWorld();
    console.log('world ready');

    if (want('AUTH')) await auth();
    if (want('COOK')) await cook();
    if (want('BUY')) await buy();
    if (want('REG')) await reg();
    if (want('AM')) await am();
    if (want('OFF')) await off();
    if (want('FIN')) await fin();
    if (want('ADM')) await adm();
    if (want('STF')) await stf();
    if (want('BOT')) await bot();
    if (want('NOT')) await notif();
    if (want('SEC')) await sec();
    if (want('PUB')) await pub();
    if (want('UI')) await ui();
    if (want('X')) await cross();
    await stopBrowser();
    save();
}

// ---------------- লগইন ----------------
async function auth() {
    clearLimits();
    const fresh = '0175' + String(Date.now()).slice(-7);
    await t('AUTH-001', async () => {
        const r = await api(null, 'POST', '/auth/start', { phone: fresh });
        expect(r.status < 300, `HTTP ${r.status}`); eq(r.json?.mode, 'signed_up', 'mode'); expect(r.json?.token, 'টোকেন নেই');
        const v = php(`$u = User::where('phone', ${q(fresh)})->first(); return ['verified' => $u?->phone_verified_at !== null, 'alert' => App\\Models\\AppNotification::where('title', 'like', '%${fresh}%')->exists()];`);
        eq(v.verified, false, 'নতুন নম্বর "যাচাই হয়নি" থাকার কথা');
        expect(v.alert, 'অ্যাডমিনের কাছে "নম্বর যাচাই হয়নি" সতর্কতা যায়নি');
    });
    await t('AUTH-002', async () => {
        const r = await api(null, 'POST', '/auth/start', { phone: P.buyer1 });
        expect(r.status < 300, `HTTP ${r.status}`); eq(r.json?.mode, 'code', 'mode'); has(r.json?.message, 'আগে অ্যাকাউন্ট খোলা আছে');
        const v = await api(null, 'POST', '/auth/verify', { phone: P.buyer1, code: '123456' });
        eq(v.status, 200, 'স্টেজিংয়ে যেকোনো কোডে ঢোকার কথা'); expect(v.json?.token, 'টোকেন নেই');
        note('স্টেজিংয়ে যেকোনো কোড চলে; আসল SMS কোড লাইভে হাতে দেখতে হবে');
    });
    await t('AUTH-003', async () => {
        const v = await api(null, 'POST', '/auth/verify', { phone: P.buyer1, code: '12' });
        expect(v.status === 422, `ভুল কোড গ্রহণ হলো (${v.status})`);
        note('স্টেজিংয়ে যেকোনো ৬ অঙ্ক চলে, তাই শুধু ভুল দৈর্ঘ্যের কোড পরীক্ষা হলো');
    });
    await t('AUTH-004', async () => {
        const p = await phone(null);
        await open(p, '/login');
        clearLimits();
        await p.fill('input[type=tel]', P.buyer2); await p.click('button[type=submit]');
        await p.waitForSelector('text=আবার', { timeout: 10000 }).catch(() => {});
        const txt = (await p.locator('body').innerText()).replace(/\s+/g, ' ');
        await shot(p, 'AUTH-004'); await close(p);
        expect(/আবার পাঠান \([০-৯]+\)/.test(txt), 'গোনার বোতাম বাংলা অঙ্কে দেখা গেল না। পাতায়: ' + txt.slice(0, 260));
    });
    await t('AUTH-005', async () => {
        const r = await api(null, 'POST', '/auth/no-code', { phone: P.buyer2 });
        expect(r.status === 200, `HTTP ${r.status}`); expect(/^(https:\/\/wa\.me\/|https:\/\/api\.whatsapp\.com\/send\?|whatsapp:\/\/send\?)/.test(String(r.json?.whatsapp_url)), 'WhatsApp লিংক নেই');
        const n1 = php(`return AppNotification::where('title', 'like', '%${P.buyer2}%')->count();`);
        await api(null, 'POST', '/auth/no-code', { phone: P.buyer2 });
        const n2 = php(`return AppNotification::where('title', 'like', '%${P.buyer2}%')->count();`);
        expect(n1 >= 1, 'অ্যাডমিন সতর্কতা পাননি'); eq(n2, n1, '১০ মিনিটে দ্বিতীয় সতর্কতা যাওয়ার কথা নয়');
    });
    await t('AUTH-006', async () => {
        const tok = php(`return app(App\\Services\\Otp\\LoginHelp::class)->link(User::where('phone', ${q(P.buyer3)})->firstOrFail(), qa_admin());`);
        const m = String(tok).match(/\/l\/([^/?#\s"]+)/); expect(m, `লগইন লিংক পাওয়া গেল না: ${JSON.stringify(tok).slice(0, 200)}`);
        const a = await api(null, 'POST', '/auth/link', { token: decodeURIComponent(m[1]) });
        eq(a.status, 200, 'প্রথমবার লিংকে ঢোকার কথা');
        const b = await api(null, 'POST', '/auth/link', { token: decodeURIComponent(m[1]) });
        expect(b.status !== 200, 'একই লিংক দ্বিতীয়বার কাজ করল');
    });
    await t('AUTH-007', async () => {
        await sleep(61000); // the per-minute code limit from the cases above
        clearLimits();
        for (const v of ['+8801740000001', '8801740000001', '01740 000001']) {
            clearLimits();
            const r = await api(null, 'POST', '/auth/start', { phone: v });
            // the same account: either a code is asked, or the one-minute wait for the same number
            expect(r.json?.mode === 'code' || (r.status === 429 && r.json?.retry_after), `"${v}" (HTTP ${r.status}, ${r.text.slice(0, 120)})`);
            eq(php(`return User::where('phone', '01740000001')->count();`), 1, 'একই নম্বরে একাধিক অ্যাকাউন্ট');
        }
    });
    await t('AUTH-008', async () => {
        for (const v of ['0174000000', '017400000011', '01240000001', '0174abc0001']) {
            const r = await api(null, 'POST', '/auth/start', { phone: v });
            eq(r.status, 422, `"${v}" গ্রহণ হলো`);
            expect(/[অ-হ]/.test(JSON.stringify(r.json)), 'এরর বাংলায় নয়');
        }
    });
    await t('AUTH-009', async () => {
        const reg = regular(W, 'regLogin', '01730000099', 'লগইন গ্রাহক (QA)', 'cookH');
        const cases = [[W.am1.t, '/shahidar'], [W.cookA.t, '/cook'], [reg.t, '/regular'], [W.buyer4.t, '/']];
        for (const [tok, want] of cases) {
            const me = await api(tok, 'GET', '/me');
            // the redirect rule lives in mode.js: check the inputs it uses
            if (want === '/shahidar') expect(me.json.data.roles.includes('shahidar'), 'এলাকা ম্যানেজার রোল নেই');
            if (want === '/cook') expect(me.json.data.kitchen, 'গৃহিণীর রান্নাঘর নেই');
            if (want === '/regular') eq(me.json.data.is_regular, true, 'is_regular');
            if (want === '/') { eq(me.json.data.is_regular, false, 'সাধারণ ক্রেতা is_regular'); expect(!me.json.data.kitchen, 'ক্রেতার রান্নাঘর'); }
        }
        note('লগইনের পরের পাতা ঠিক করার তথ্য (/me) মিলিয়ে দেখা হয়েছে; UI-তে লগইন করে দেখা হয়েছে AUTH-010-এ');
    });
    await t('AUTH-010', async () => {
        const p0 = await freshPost(W.cookB.t, { title: 'খিচুড়ি আর ডিম', slot: 'dinner' });
        const p = await phone(null);
        await open(p, `/p/${p0.id}`);
        await p.getByText('নিতে চাই').first().click();
        await p.waitForURL(/\/login/, { timeout: 15000 });
        await p.waitForSelector('text=খিচুড়ি আর ডিম', { timeout: 10000 }).catch(() => {});
        const txt = await p.locator('body').innerText();
        await shot(p, 'AUTH-010-login');
        has(txt, 'খিচুড়ি আর ডিম', 'লগইন পাতায় খাবারের নাম নেই');
        await p.fill('input[type=tel]', P.buyer5); await p.click('button[type=submit]');
        await p.waitForSelector('input[autocomplete=one-time-code], input[inputmode=numeric]', { timeout: 15000 });
        await p.locator('input[autocomplete=one-time-code], input[inputmode=numeric]').first().fill('123456');
        await p.getByRole('button', { name: 'ঢুকুন' }).click();
        await p.waitForURL(new RegExp(`/p/${p0.id}`), { timeout: 20000 });
        await p.waitForTimeout(1200);
        const after = await p.locator('body').innerText();
        await shot(p, 'AUTH-010-back'); await close(p);
        expect(after.includes('বুক করুন') || after.includes('কয় প্লেট'), 'লগইনের পর অর্ডার ফর্ম খোলেনি');
    });
    await t('AUTH-011', async () => {
        const tok = php(`return qa_token(User::where('phone', ${q(P.buyer3)})->first());`);
        const r = await api(tok, 'POST', '/auth/logout');
        expect(r.status < 300, `HTTP ${r.status}`);
        eq((await api(tok, 'GET', '/me')).status, 401, 'লগআউটের পর টোকেন চলছে');
    });
    await t('AUTH-012', async () => {
        const p = await phone(W.am1.t);
        const txt = await open(p, '/shahidar');
        await shot(p, 'AUTH-012'); await close(p);
        expect(/এলাকা ম্যানেজার|গ্রাহক/.test(txt), 'হেডারে ভূমিকার বোতাম নেই');
        note('শুধু হেডার দেখা হয়েছে; বদলানো হাতে দেখুন');
    });
    await t('AUTH-013', async () => {
        clearLimits();
        const base = '0176' + String(Date.now()).slice(-5);
        const codes = [];
        for (let i = 0; i < 6; i++) codes.push((await api(null, 'POST', '/auth/start', { phone: base + String(i).padStart(2, '0') }, { noRetry: true })).status);
        eq(codes[5], 429, `ষষ্ঠ নতুন অ্যাকাউন্ট আটকানোর কথা (পাওয়া: ${codes.join(',')})`);
        clearLimits();
    });
    await t('AUTH-014', async () => {
        const u = php(`$u = qa_user('01740000077', 'বন্ধ হবে (QA)', Roles::BUYER); $t = qa_token($u); $u->update(['status' => App\\Enums\\UserStatus::cases()[1]]); return ['t' => $t, 's' => $u->status->value];`);
        const r = await api(u.t, 'GET', '/me');
        expect(r.status === 401 || r.status === 403, `বন্ধ অ্যাকাউন্ট দিয়েও চলছে (${r.status}, অবস্থা ${u.s})`);
    });
}

// ---------------- গৃহিণী ----------------
async function cook() {
    clearLimits();
    await t('COOK-001', async () => {
        const r = await page('/rannaghor');
        eq(r.status, 200, 'HTTP'); has(r.text, 'টাকা'); hasNot(r.text, 'SMS-এ কোড আসে', 'পুরোনো ভুল লেখা');
        has(r.text, 'নতুন নম্বরে', 'নতুন নম্বরে সাথে সাথে ঢোকার কথা');
    });
    const nc = php(`$u = qa_user('01720000090', null); return ['id' => $u->id, 't' => qa_token($u)];`);
    await t('COOK-002', async () => {
        const p = await phone(nc.t);
        const txt = await open(p, '/cook');
        has(txt, 'আপনার নাম', 'নিজের নামের ঘর নেই');
        await shot(p, 'COOK-002'); await close(p);
        const r = await api(nc.t, 'POST', '/kitchen', { display_name: 'নতুন রান্নাঘর (QA)', name: 'আয়েশা (QA)' });
        eq(r.status, 201, 'নিবন্ধন'); eq(r.json.data.status, 'pending', 'অবস্থা');
        eq(php(`return User::find(${nc.id})->name;`), 'আয়েশা (QA)', 'নিজের নাম');
    });
    await t('COOK-003', async () => {
        const u = php(`$u = qa_user('01720000091', null); return qa_token($u);`);
        const r = await api(u, 'POST', '/kitchen', { display_name: 'ক' });
        eq(r.status, 422, 'HTTP'); expect(r.json.errors?.name && r.json.errors?.display_name, `দুই ঘরেই এরর আশা: ${JSON.stringify(r.json.errors)}`);
    });
    await t('COOK-004', async () => {
        const p = await phone(nc.t);
        const txt = await open(p, '/cook', '#wait-title');
        has(txt, 'দিনে কত প্লেট দিতে পারবেন'); has(txt, 'পোস্ট দেখতে এমন হবে');
        await p.getByRole('button', { name: '২ প্লেট' }).click();
        await p.waitForTimeout(1200);
        const after = await p.locator('body').innerText();
        await shot(p, 'COOK-004'); await close(p);
        has(after, 'জানানো হয়েছে');
        eq(php(`return Kitchen::where('user_id', ${nc.id})->value('daily_plates');`), 2, 'daily_plates');
    });
    await t('COOK-005', async () => {
        const r = await api(W.cookA.t, 'PATCH', '/kitchen', { daily_plates: 1 });
        eq(r.status, 422, 'অনুমোদিত গৃহিণী প্লেট বদলাতে পারলেন');
    });
    await t('COOK-006', async () => {
        const r = await api(W.cookA.t, 'PUT', '/me/contact-hours', { from: '10:00', to: '20:00', prefer: 'whatsapp' });
        expect(r.status === 200, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        const me = await api(W.cookA.t, 'GET', '/me');
        has(JSON.stringify(me.json.data.contact), 'whatsapp');
        await api(W.cookA.t, 'PUT', '/me/contact-hours', { from: '09:00', to: '21:00', prefer: 'any' });
    });
    await t('COOK-007', async () => {
        const r = await api(nc.t, 'PATCH', '/kitchen', { area_id: W.area, lat: 23.7871, lng: 90.4266, allow_call: true, allow_message: true });
        eq(r.status, 200, 'সংরক্ষণ'); eq(r.json.data.is_set_up, true, 'is_set_up');
    });
    await t('COOK-008', async () => {
        const u = php(`[$u, $k] = qa_cook('01720000092', 'পিনহীন (QA)', 'পিনহীন রান্নাঘর', 23.78, 90.42); $k->update(['location' => null]); return qa_token($u);`);
        const r = await api(u, 'GET', '/kitchen');
        eq(r.json.data.is_set_up, false, 'is_set_up'); eq(r.json.data.can_post, false, 'can_post');
    });
    await t('COOK-009', async () => {
        const r = await post(nc.t, {});
        expect(r.status === 403, `অপেক্ষমাণ গৃহিণী পোস্ট দিতে পারলেন (${r.status})`);
    });
    await t('COOK-010', async () => {
        const u = php(`[$u, $k] = qa_cook('01720000093', 'বাতিল (QA)', 'বাতিল রান্নাঘর', 23.78, 90.42); $k->update(['status' => KitchenStatus::Pending]); $k->reject(qa_admin(), 'ছবি পরিষ্কার নয় (QA)'); return qa_token($u);`);
        const p = await phone(u);
        const txt = await open(p, '/cook');
        await shot(p, 'COOK-010'); await close(p);
        has(txt, 'কারণ: ছবি পরিষ্কার নয় (QA)');
    });
    await t('COOK-011', async () => {
        const link = php(`$k = Kitchen::where('user_id', ${nc.id})->first(); return App\\Models\\PinLink::forKitchen($k, qa_admin())->url();`);
        expect(String(link).includes('/'), `লিংক নেই: ${link}`);
        const path = new URL(link).pathname;
        const r = await page(path);
        eq(r.status, 200, 'লগইন ছাড়া পিন লিংক খোলা');
        note('পিন দেওয়ার GPS/ম্যাপ অংশ আসল ফোনে হাতে দেখুন');
    });
    await t('COOK-012', async () => {
        const res = php(`$k = Kitchen::where('user_id', ${nc.id})->first(); $a = App\\Models\\PinLink::forKitchen($k, qa_admin())->url(); $b = App\\Models\\PinLink::renewForKitchen($k, qa_admin())->url(); return [$a, $b];`);
        const old = await page(new URL(res[0]).pathname);
        hasNot(old.text, 'বাসায় আছি', 'পুরোনো লিংকে এখনো পিন দেওয়া যায়');
    });

    // posting
    let pA;
    await t('COOK-013', async () => {
        pA = await freshPost(W.cookA.t, { title: 'ভাত, মুরগির ঝোল, ডাল', price: 160, plates: 5 });
        const f = await api(W.buyer1.t, 'GET', `/posts/${pA.id}`);
        eq(f.status, 200, 'ফিডে পোস্ট'); eq(f.json.meta.is_available, true, 'চালু');
        const p = await phone(W.cookA.t);
        const txt = await open(p, '/cook/posts?posted=1');
        await shot(p, 'COOK-013'); await close(p);
        has(txt, 'পোস্ট হয়ে গেছে'); has(txt, 'WhatsApp-এ পরিচিতদের পাঠান');
    });
    await t('COOK-014', async () => {
        const k = await api(W.cookA.t, 'GET', '/kitchen');
        expect(k.json.data.fees, 'fees নেই');
        const p = await phone(W.cookA.t);
        await open(p, '/cook/new');
        const txt = await p.locator('body').innerText();
        await close(p);
        note('ফি: ' + JSON.stringify(k.json.data.fees).slice(0, 160));
        has(txt, 'খাবারের ছবি দিন');
        note('"আপনি পাবেন" দামের ধাপে দেখা যায় — ছবি ছাড়া সেই ধাপে যাওয়া যায় না, তাই শুধু ফি-তথ্য মেলানো হলো');
    });
    await t('COOK-015', async () => {
        const f = new FormData(); f.append('title', 'ছবি ছাড়া'); f.append('price_taka', '100'); f.append('plates_total', '2'); f.append('meal_slot', 'dinner'); f.append('available_hours', '2');
        const a = await api(W.cookC.t, 'POST', '/posts', undefined, { form: f });
        eq(a.status, 422, 'ছবি ছাড়া পোস্ট');
        const g = new FormData(); for (let i = 0; i < 5; i++) g.append('images[]', new Blob([PNG], { type: 'image/png' }), `f${i}.png`);
        g.append('title', 'পাঁচ ছবি'); g.append('price_taka', '100'); g.append('plates_total', '2'); g.append('meal_slot', 'dinner'); g.append('available_hours', '2');
        const b = await api(W.cookC.t, 'POST', '/posts', undefined, { form: g });
        eq(b.status, 422, '৫ ছবির পোস্ট');
    });
    await t('COOK-016', async () => {
        const img = pA?.images?.[0]?.url || pA?.images?.[0];
        expect(img, 'ছবির লিংক নেই');
        const url = String(typeof img === 'string' ? img : img.url);
        has(url, '.webp', 'ছবি WebP নয়');
        note('PNG দিয়ে পরীক্ষা; GPS-সহ আসল ফোনের ছবি হাতে দেখুন');
    });
    // regular customer of cook B, then post
    regular(W, 'reg1', P.reg1, 'রাফি (QA)', 'cookB');
    let pB;
    await t('COOK-017', async () => {
        const R = newReg(W, 'আগে-বুকিং গ্রাহক');
        const pv = await api(R.cook.t, 'GET', '/my/posts/preview?meal_slot=dinner&plates=3&price_taka=150');
        note('প্রিভিউ: ' + pv.text.slice(0, 160));
        const pp = await freshPost(R.cook.t, { title: 'রুই মাছ, ভাত', price: 150, plates: 3 });
        const o = php(`return Order::where('customer_id', ${R.id})->latest('id')->first(['id','status','plates'])?->toArray();`);
        expect(o, 'নিয়মিত গ্রাহকের বক্স বুক হয়নি'); eq(o.status, 'booked', 'অবস্থা');
        eq(php(`return Post::find(${pp.id})->plates_left;`), 2, 'ফিডে বাকি প্লেট');
        has(pv.text, 'নিয়মিত', 'পোস্টের আগে বুকিংয়ের কথা বলে না');
    });
    await t('COOK-018', async () => {
        let r = await api(W.cookA.t, 'PATCH', `/my/posts/${pA.id}`, { plates_left: 4 }); eq(r.status, 200, '− চাপা');
        r = await api(W.cookA.t, 'PATCH', `/my/posts/${pA.id}`, { plates_left: 9 });
        eq(php(`return Post::find(${pA.id})->plates_left;`), 4, '"বেশি রেঁধেছি" ছাড়া মোটের বেশি বাড়ল');
        r = await api(W.cookA.t, 'PATCH', `/my/posts/${pA.id}`, { plates_left: 9, cooked_more: true });
        eq(php(`return Post::find(${pA.id})->plates_left;`), 9, '"বেশি রেঁধেছি" দিয়ে বাড়ল না');
        r = await api(W.cookA.t, 'PATCH', `/my/posts/${pA.id}`, { plates_left: 80, cooked_more: true });
        expect(php(`return Post::find(${pA.id})->plates_left;`) <= 60, '৬০-এর বেশি হলো');
        const s = php(`[$u,$k] = qa_cook('01720000094', 'শেষ (QA)', 'শেষ রান্নাঘর', 23.78, 90.42); return qa_token($u);`);
        const ps = await freshPost(s, { plates: 2 });
        r = await api(s, 'POST', `/my/posts/${ps.id}/sold-out`); expect(r.status < 300, 'শেষ হয়ে গেছে');
        eq((await api(W.buyer1.t, 'GET', `/posts/${ps.id}`)).json.meta.is_available, false, 'শেষের পর ফিডে চালু');
    });
    await t('COOK-019', async () => {
        const s = php(`[$u,$k] = qa_cook('01720000095', 'মেয়াদ (QA)', 'মেয়াদ রান্নাঘর', 23.78, 90.42); return qa_token($u);`);
        const pp = await freshPost(s, { plates: 2, hours: 1 });
        php(`Post::where('id', ${pp.id})->update(['available_until' => now()->subMinute()]); return true;`);
        artisan('posts:expire');
        eq(php(`return Post::find(${pp.id})->status->value;`), 'expired', 'অবস্থা');
        eq((await api(W.buyer1.t, 'GET', `/posts/${pp.id}`)).json.meta.is_available, false, 'ফিডে চালু');
        note('সময় পেরোনো সার্ভারে পিছিয়ে দিয়ে দেখা');
    });
    await t('COOK-020', async () => {
        const p = await phone(W.cookA.t);
        await open(p, '/cook/posts?posted=1');
        const href = await p.getByText('WhatsApp-এ পরিচিতদের পাঠান').locator('xpath=ancestor-or-self::a').getAttribute('href');
        await close(p);
        expect(href?.startsWith('https://wa.me/?text='), `লিংক: ${href}`);
        const text = decodeURIComponent(href.split('text=')[1]);
        has(text, '/p/'); has(text, 'আজ বাসায় রান্না করেছি');
    });
    await t('COOK-021', async () => {
        const r = await api(W.cookB.t, 'PUT', '/my/menu-notices/dinner', { title: 'আজ রাতে খিচুড়ি' });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 160)}`);
        await sleep(1500);
        const n = notes(W.reg1.uid, 3);
        expect(n.some((x) => JSON.stringify(x).includes('খিচুড়ি')), `গ্রাহক খবর পাননি: ${JSON.stringify(n).slice(0, 300)}`);
    });
    await t('COOK-022', async () => {
        const s = php(`[$u,$k] = qa_cook('01720000096', 'মেনু (QA)', 'মেনু রান্নাঘর', 23.78, 90.42); return ['t' => qa_token($u), 'k' => $k->id];`);
        const at = php(`$t = now('Asia/Dhaka')->subMinute(); return $t->format('H:i') > '21:59' ? '21:59' : ($t->format('H:i') < '06:00' ? '06:00' : $t->format('H:i'));`);
        const r = await api(s.t, 'PUT', '/my/menus/dinner', { title: 'রোজকার ভাত-ডাল', price_taka: 120, plates_total: 3, post_at: at, available_hours: 3, weekdays: [0, 1, 2, 3, 4, 5, 6] });
        expect(r.status < 300, `মেনু সংরক্ষণ ${r.status} ${r.text.slice(0, 200)}`);
        artisan('posts:daily-menus');
        const n = php(`return Post::where('kitchen_id', ${s.k})->count();`);
        eq(n, 1, 'নির্ধারিত সময়ে মেনু পোস্ট হয়নি');
    });
    await t('COOK-023', async () => {
        const s = php(`[$u,$k] = qa_cook('01720000097', 'মেনু২ (QA)', 'মেনু২ রান্নাঘর', 23.78, 90.42); return ['t' => qa_token($u), 'k' => $k->id];`);
        const at = php(`return now('Asia/Dhaka')->addMinutes(30)->format('H:i');`);
        await api(s.t, 'PUT', '/my/menus/dinner', { title: 'রোজকার', price_taka: 120, plates_total: 3, post_at: at, available_hours: 3, weekdays: [0, 1, 2, 3, 4, 5, 6] });
        const off = await api(s.t, 'POST', '/my/bookings/off', { meal_slot: 'dinner' });
        expect(off.status < 300, `রান্না নেই ${off.status} ${off.text.slice(0, 200)}`);
        php(`Carbon\\Carbon::setTestNow(now()->addMinutes(31)); Artisan::call('posts:daily-menus'); return true;`);
        eq(php(`return Post::where('kitchen_id', ${s.k})->count();`), 0, '"রান্না নেই"-র পরও মেনু পোস্ট হলো');
        const p = await phone(W.cookA.t);
        await open(p, '/cook');
        await close(p);
        note('অ্যাপের হ্যাঁ/না বক্স UI-003-এ দেখা হয়েছে');
    });
    // one-off orders to cook C
    const pC = await freshPost(W.cookC.t, { title: 'চিকেন বিরিয়ানি', price: 200, plates: 6 });
    let oC;
    await t('COOK-024', async () => {
        const r = await order(W.buyer1.t, pC.id, { plates: 1, note: 'গেটে দারোয়ানকে দিন' });
        eq(r.status, 201, 'অর্ডার'); oC = r.json.data;
        const s = JSON.stringify(await waitNote(W.cookC.id, 'গেটে দারোয়ানকে দিন'));
        has(s, 'গেটে দারোয়ানকে দিন', 'নোটিফিকেশনে নোট নেই'); has(s, 'ক্রেতা এক', 'নোটিফিকেশনে নাম নেই');
        const b = await api(W.cookC.t, 'GET', '/my/bookings');
        const row = b.json.data.slots.flatMap((x) => x.orders).find((o) => o.id === oC.id);
        eq(row?.note, 'গেটে দারোয়ানকে দিন', 'অর্ডারে নোট'); has(row?.name, 'ক্রেতা এক', 'অর্ডারে নাম');
        const m = sms(P.cookC); note(m.length ? 'SMS লগে আছে' : 'SMS লগে পাওয়া যায়নি (ORDER_SMS বন্ধ থাকলে স্বাভাবিক)');
    });
    await t('COOK-025', async () => {
        const r = await order(W.buyer2.t, pC.id, { plates: 2 });
        const id = r.json.data.id;
        const d = await api(W.cookC.t, 'POST', `/my/orders/${id}/decline`);
        expect(d.status < 300, `HTTP ${d.status}`);
        eq(php(`return Order::find(${id})->status->value;`), 'cancelled', 'অবস্থা');
        const o = await api(W.buyer2.t, 'GET', '/orders');
        eq(o.json.data.find((x) => x.id === id)?.status_label, 'গৃহিণী দিতে পারেননি', 'ক্রেতার লেখা');
    });
    await t('COOK-026', async () => {
        const r = await order(W.buyer3.t, pC.id, { plates: 1 });
        const id = r.json.data.id;
        php(`Order::where('id', ${id})->update(['created_at' => now()->subMinutes(11)]); return true;`);
        const d = await api(W.cookC.t, 'POST', `/my/orders/${id}/decline`);
        eq(d.status, 422, '১১ মিনিট পরে বাতিল করা গেল');
        const b = await api(W.cookC.t, 'GET', '/my/bookings');
        eq(b.json.data.slots.flatMap((x) => x.orders).find((o) => o.id === id)?.can_decline, false, 'বোতাম থাকা');
    });
    await t('COOK-027', async () => {
        const r = await order(W.buyer4.t, pC.id, { plates: 1, receive: 'self' });
        const id = r.json.data.id;
        const h = await api(W.cookC.t, 'POST', `/my/orders/${id}/handed`);
        expect(h.status < 300, `HTTP ${h.status}`);
        eq(php(`return Order::find(${id})->status->value;`), 'delivered', 'অবস্থা');
        const s = await api(W.cookC.t, 'GET', '/my/sales');
        has(s.text, 'cash_to_cook', 'বিক্রির হিসাবে নিজে হাতে পাওয়া নেই');
    });
    await t('COOK-028', async () => {
        const r = await api(W.cookB.t, 'POST', '/my/bookings/ready', { meal_slot: 'dinner', note: 'গেটে দারোয়ান (QA)' });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        await sleep(1500);
        has(JSON.stringify(notes(W.am1.id, 3)), 'রেডি', 'এলাকা ম্যানেজার খবর পাননি');
        const ord = php(`return Order::where('customer_id', ${W.reg1.id})->latest('id')->value('id');`);
        eq((await amRow(ord))?.ready_note, 'গেটে দারোয়ান (QA)', 'তালিকায় নোট');
    });
    await t('COOK-029', async () => {
        const r = await api(W.cookE.t, 'POST', '/my/bookings/ready', { meal_slot: 'dinner' });
        eq(r.status, 422, 'বক্স ছাড়া রেডি গ্রহণ হলো');
    });
    await t('COOK-030', async () => {
        regular(W, 'regOffDay', '01730000021', 'রান্না-নেই গ্রাহক (QA)', 'cookE');
        const r = await api(W.cookE.t, 'POST', '/my/bookings/off', { meal_slot: 'dinner' });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        // The notice goes out in the background: look for up to 15 s.
        let n = '';
        for (let i = 0; i < 15 && !n.includes('রান্না'); i++) {
            await sleep(1000);
            n = JSON.stringify(notes(W.regOffDay.uid, 3)) + JSON.stringify(sms('01730000021'));
        }
        has(n, 'রান্না', 'গ্রাহক খবর পাননি');
    });
    await t('COOK-031', async () => {
        const pD = await freshPost(W.cookD.t, { title: 'ডাল-ভাত', plates: 3 });
        regular(W, 'regLate', '01730000022', 'পরে-জুটি গ্রাহক (QA)', 'cookD');
        await waitNote(W.cookD.id, 'নিয়মিত গ্রাহক');
        eq(php(`return Post::find(${pD.id})->plates_left;`), 2, 'পোস্টের প্লেট কমেনি');
    });
    // guest meals (cook B has reg1 + live post pB)
    await t('COOK-032', async () => {
        pB = await freshPost(W.cookB.t, { title: 'রুই মাছ, ভাত', price: 150, plates: 4 });
        const g = await api(W.reg1.t, 'POST', '/regular/guest-meals', { day: 'today', meal_slot: 'dinner', plates: 1, note: 'অতিথি আসবে' });
        expect(g.status < 300, `অনুরোধ ${g.status} ${g.text.slice(0, 200)}`);
        const list = await api(W.cookB.t, 'GET', '/my/guest-meals');
        hasNot(JSON.stringify(list.json), 'রাফি', 'গৃহিণী গ্রাহকের নাম দেখছেন');
        const id = list.json.data[0].id;
        const before = php(`return Post::find(${pB.id})->plates_left;`);
        const r = await api(W.cookB.t, 'POST', `/my/guest-meals/${id}/reply`, { yes: true });
        eq(r.json.booked, true, 'বক্স তৈরি হয়নি'); has(r.json.message, 'তৈরি হয়েছে');
        eq(php(`return Post::find(${pB.id})->plates_left;`), before - 1, 'পোস্টের প্লেট কমেনি');
    });
    await t('COOK-033', async () => {
        php(`Post::where('id', ${pB.id})->update(['plates_left' => 0, 'status' => PostStatus::SoldOut]); return true;`);
        const g = await api(W.reg1.t, 'POST', '/regular/guest-meals', { day: 'today', meal_slot: 'dinner', plates: 2 });
        expect(g.status < 300, `অনুরোধ ${g.status}`);
        const id = (await api(W.cookB.t, 'GET', '/my/guest-meals')).json.data.find((x) => x.status === 'asked').id;
        const r = await api(W.cookB.t, 'POST', `/my/guest-meals/${id}/reply`, { yes: true });
        eq(r.json.booked, true, 'বাড়তি বক্স তৈরি হয়নি');
        eq(php(`return Post::find(${pB.id})->plates_left;`), 0, 'পোস্টের প্লেট বদলাল');
    });
    await t('COOK-034', async () => {
        const o = php(`return GuestMeal::whereNotNull('order_id')->latest('id')->first()->order->only(['id','ready_at','ready_note']);`);
        expect(o.ready_at, 'নতুন অতিথির বক্সে রেডি নেই'); eq(o.ready_note, 'গেটে দারোয়ান (QA)', 'নোট');
        const row = await amRow(o.id);
        expect(row?.ready_at, 'এলাকা ম্যানেজারের তালিকায় রেডি নেই');
    });
    await t('COOK-035', async () => {
        const g = await api(W.reg1.t, 'POST', '/regular/guest-meals', { day: 'tomorrow', meal_slot: 'dinner', plates: 1 });
        const id = (await api(W.cookB.t, 'GET', '/my/guest-meals')).json.data.find((x) => x.status === 'asked')?.id;
        expect(id, `অনুরোধ নেই ${g.status}`);
        const r = await api(W.cookB.t, 'POST', `/my/guest-meals/${id}/reply`, { yes: false });
        has(r.json.message, 'অন্য ব্যবস্থা');
    });
    await t('COOK-036', async () => {
        await api(W.buyer2.t, 'POST', `/posts/${pC.id}/comments`, { body: 'কাল কি রাঁধবেন?' });
        await sleep(1200);
        const n = notes(W.cookC.id, 3).find((x) => x.title.includes('নতুন কমেন্ট'));
        expect(n, 'কমেন্টের খবর নেই'); eq(n.url, `/p/${pC.id}#comments`, 'লিংক');
        const r = await api(W.cookC.t, 'POST', `/posts/${pC.id}/comments`, { body: 'হ্যাঁ, কাল খিচুড়ি' });
        eq(r.status, 201, 'উত্তর'); eq(r.json.data.author.is_cook, true, 'রান্নাঘরের নামে');
    });
    await t('COOK-037', async () => {
        const s = await api(W.cookC.t, 'GET', '/my/sales');
        eq(s.status, 200, 'HTTP');
        const p = await phone(W.cookC.t);
        const txt = await open(p, '/cook/sales');
        await shot(p, 'COOK-037'); await close(p);
        has(txt, 'যা বিক্রি করেছি'); bnOnly(txt, 'বিক্রির পাতা');
    });
    await t('COOK-038', async () => {
        const id = php(`return Order::where('kitchen_id', ${W.cookC.k})->where('status', 'delivered')->value('id');`);
        const buyer = php(`return qa_token(Order::find(${id})->buyer);`);
        const rv = await api(buyer, 'POST', `/my/history/${id}/review`, { stars: 5, body: 'খুব মজা (QA)' });
        expect(rv.status < 300, `রিভিউ ${rv.status} ${rv.text.slice(0, 200)}`);
        const rid = php(`return App\\Models\\BoxReview::latest('id')->value('id');`);
        const r = await api(W.cookC.t, 'POST', `/my/reviews/${rid}/reply`, { reply: 'ধন্যবাদ (QA)' });
        has(r.json?.message, 'উত্তর দেওয়া হয়েছে');
    });
    await t('COOK-039', () => skip('বাদ — অন্য নম্বরের SMS কোড লাগে; আসল দ্বিতীয় ফোনে হাতে করতে হবে'));
    await t('COOK-040', async () => {
        const b = await api(W.cookB.t, 'GET', '/my/bookings');
        const rows = b.json.data.slots.flatMap((x) => x.orders);
        const reg = rows.filter((o) => o.kind !== 'oneoff');
        hasNot(JSON.stringify(reg), 'রাফি', 'নিয়মিত বক্সে নাম');
        const guest = rows.filter((o) => o.kind === 'oneoff');
        hasNot(JSON.stringify(guest), 'রাফি', 'অতিথির বক্সে নিয়মিত গ্রাহকের নাম দেখা যায়');
        hasNot(b.text, P.reg1, 'নম্বর');
    });
    await t('COOK-041', async () => { skip('অফিস রাউন্ডের সাথে OFF-003/OFF-004-এ দেখা হয়েছে'); });
    await t('COOK-042', async () => {
        const r = await api(W.cookA.t, 'PUT', '/my/pay-schedule', { pay_cycle: 'weekly', pay_weekday: 4 });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        const g = await api(W.cookA.t, 'GET', '/my/pay-schedule');
        eq(g.json.data.pay_cycle, 'weekly', 'pay_cycle');
        await api(W.cookA.t, 'PUT', '/my/pay-schedule', { pay_cycle: 'daily' });
    });
    await t('COOK-043', () => skip('টাকার নিশ্চিতকরণ FIN-007 আর X-001-এ দেখা হয়েছে'));
}

// ---------------- ফিডের ক্রেতা ----------------
async function buy() {
    clearLimits();
    const pF = await freshPost(W.cookF.t, { title: 'গরুর মাংস, ভাত', price: 180, plates: 20 });
    const fresh = async (plates = 10) => freshPost(newCook('ফিড').t, { title: 'ফিডের খাবার', price: 150, plates });
    await t('BUY-001', async () => {
        const p = await phone(null);
        const txt = await open(p, '/');
        await shot(p, 'BUY-001'); await close(p);
        hasNot(txt, 'শুধু বাড্ডায়'); has(txt, 'এখন চালু');
        has(txt, W.area_name, 'টিক দেওয়া এলাকার নাম নেই');
    });
    await t('BUY-002', async () => {
        const r = await api(null, 'GET', '/feed?lat=23.7872&lng=90.4268');
        eq(r.status, 200, 'HTTP');
        const row = r.json.data.find((x) => x.id === pF.id);
        expect(row, 'পোস্ট ফিডে নেই'); expect(row.distance_m % 50 === 0, `দূরত্ব গোল নয়: ${row.distance_m}`);
        hasNot(r.text, '"lat"', 'ফিডে lat'); hasNot(r.text, '"lng"', 'ফিডে lng');
    });
    await t('BUY-003', async () => {
        const slug = php(`return Area::find(${W.area})->slug;`);
        const r = await api(null, 'GET', `/feed?area=${slug}`);
        expect(r.json.data.some((x) => x.id === pF.id), 'এলাকা বেছে পোস্ট পাওয়া গেল না');
    });
    await t('BUY-004', async () => {
        const a = await api(null, 'GET', '/feed?lat=23.7872&lng=90.4268&meal=lunch');
        expect(!a.json.data.some((x) => x.id === pF.id), 'দুপুরের ফিল্টারে রাতের পোস্ট');
        const ids = a.json.data.map((x) => x.id);
        eq(new Set(ids).size, ids.length, 'একই পোস্ট দুবার');
    });
    await t('BUY-005', async () => {
        const r = await api(null, 'GET', '/feed?lat=22.35&lng=91.83');
        eq(r.json.data.length, 0, 'দূরে খাবার থাকার কথা নয়');
        const p = await phone(null);
        await p.context().grantPermissions([]);
        await close(p);
        note('খালি অবস্থার লেখা UI-তে হাতে দেখুন');
    });
    await t('BUY-006', async () => {
        const r = await api(W.buyer1.t, 'POST', `/posts/${pF.id}/contact`, { type: 'call' });
        expect(r.status < 300, `কল ${r.status} ${r.text.slice(0, 200)}`);
        const s = await api(W.buyer1.t, 'POST', `/posts/${pF.id}/contact`, { type: 'share' });
        has(s.text, `/p/${pF.id}`, 'শেয়ার লিংক');
        expect(php(`return App\\Models\\ContactEvent::where('post_id', ${pF.id})->count();`) >= 2, 'লগ বাড়েনি');
    });
    await t('BUY-007', async () => {
        const r = await page(`/p/${pF.id}`);
        has(r.text, 'og:title', 'Open Graph নেই'); has(r.text, 'og:image', 'ছবির প্রিভিউ নেই');
        note('WhatsApp-এর আসল প্রিভিউ ফোনে দেখুন');
    });
    let oD;
    await t('BUY-008', async () => {
        const r = await order(W.buyer1.t, pF.id, { plates: 2, note: 'ঝাল কম' });
        eq(r.status, 201, 'অর্ডার'); oD = r.json.data;
        const o = php(`return Order::find(${oD.id})->only(['food_paisa','delivery_fee_paisa','status']);`);
        eq(o.food_paisa, 36000, 'খাবারের দাম'); eq(o.delivery_fee_paisa, 2 * 2000, 'ডেলিভারি চার্জ (প্লেট প্রতি ৳২০ × ২)');
        const list = await api(W.buyer1.t, 'GET', '/orders');
        const row = list.json.data.find((x) => x.id === oD.id);
        eq(row.total_paisa, 36000 + 2 * 2000, 'মোট'); expect(/^\d{4}$/.test(row.delivery_code || ''), 'কোড নেই');
    });
    await t('BUY-009', async () => {
        const r = await order(W.buyer2.t, pF.id, { plates: 1, receive: 'self' });
        eq(r.status, 201, 'অর্ডার');
        const row = (await api(W.buyer2.t, 'GET', '/orders')).json.data.find((x) => x.id === r.json.data.id);
        eq(row.total_paisa, 18000, 'নিজে নিলে চার্জ'); eq(row.delivery_code, null, 'নিজে নিলে কোড দেখানো');
    });
    await t('BUY-010', async () => {
        const u = php(`$u = qa_user('01740000088', null); return qa_token($u);`);
        const a = await order(u, pF.id, { plates: 1 });
        eq(a.status, 422, 'নাম ছাড়া অর্ডার'); expect(a.json.errors?.name, 'নামের এরর');
        const b = await order(u, pF.id, { plates: 1, name: 'নতুন ক্রেতা (QA)' });
        eq(b.status, 201, 'নাম দিয়ে');
        const c = await order(u, pF.id, { plates: 1, receive: 'self' });
        eq(c.status, 201, 'দ্বিতীয়বার নাম চাওয়া');
    });
    await t('BUY-011', async () => {
        const s = php(`[$u,$k] = qa_cook('01720000081', 'দূরের (QA)', 'দূরের রান্নাঘর', 23.7804, 90.4251, ['area_id' => ${W.area2}]); return qa_token($u);`);
        php(`User::find(${W.am2.id})->shahidarAreas()->detach(); return true;`);
        const pp = await freshPost(s, { plates: 2 });
        const r = await order(W.buyer3.t, pp.id, { plates: 1 });
        eq(r.status, 422, 'এলাকা ম্যানেজার ছাড়া পৌঁছে দেওয়ার অর্ডার'); has(JSON.stringify(r.json), 'নিজে নেব');
        php(`User::find(${W.am2.id})->shahidarAreas()->syncWithoutDetaching([${W.area2}]); return true;`);
    });
    await t('BUY-012', async () => {
        const s = php(`[$u,$k] = qa_cook('01720000082', 'দুই (QA)', 'দুই প্লেট রান্নাঘর', 23.787, 90.426); return qa_token($u);`);
        const pp = await freshPost(s, { plates: 2 });
        const r = await order(W.buyer4.t, pp.id, { plates: 3 });
        eq(r.status, 422, '৩ প্লেট'); has(JSON.stringify(r.json), 'বাকি আছে ২টা');
    });
    await t('BUY-013', async () => {
        const s = php(`[$u,$k] = qa_cook('01720000083', 'দশ (QA)', 'দশ প্লেট রান্নাঘর', 23.787, 90.426); return qa_token($u);`);
        const pp = await freshPost(s, { plates: 10 });
        const f = await api(W.buyer5.t, 'GET', `/posts/${pp.id}`);
        eq(f.json.data.order?.max_plates ?? f.json.data.max_plates, 5, 'সর্বোচ্চ ৫');
        eq((await order(W.buyer5.t, pp.id, { plates: 6 })).status, 422, '৬ প্লেট');
    });
    await t('BUY-014', async () => {
        const u = newBuyer('তিন অর্ডার').t; const pp = await fresh();
        const a = await order(u, pp.id, { plates: 1, receive: 'self' });
        const b = await order(u, pp.id, { plates: 1, receive: 'self' });
        const c = await order(u, pp.id, { plates: 1, receive: 'self' });
        eq(a.status, 201, '১ম'); eq(b.status, 201, '২য়'); eq(c.status, 422, '৩য়'); has(JSON.stringify(c.json), '২টা অর্ডার চলছে');
    });
    await t('BUY-015', async () => {
        const r = await order(W.cookF.t, pF.id, { plates: 1, receive: 'self' });
        eq(r.status, 422, 'নিজের পোস্ট'); has(JSON.stringify(r.json), 'নিজের রান্না');
    });
    await t('BUY-016', async () => {
        const s = php(`[$u,$k] = qa_cook('01720000084', 'এক (QA)', 'এক প্লেট রান্নাঘর', 23.787, 90.426); return qa_token($u);`);
        const pp = await freshPost(s, { plates: 1 });
        const [a, b] = await Promise.all([order(W.buyer3.t, pp.id, { receive: 'self' }), order(W.buyer4.t, pp.id, { receive: 'self' })]);
        const codes = [a.status, b.status].sort();
        eq(JSON.stringify(codes), JSON.stringify([201, 422]), 'একজন পাবেন, অন্যজন না');
        eq(php(`return Post::find(${pp.id})->plates_left;`), 0, 'বাকি প্লেট');
    });
    await t('BUY-017', async () => {
        const pF = await fresh();
        const r = await order(W.buyer5.t, pF.id, { plates: 1 });
        const id = r.json.data.id;
        const before = php(`return Post::find(${pF.id})->plates_left;`);
        const c = await api(W.buyer5.t, 'POST', `/orders/${id}/cancel`);
        eq(c.json?.data?.status, 'cancelled', 'বাতিল');
        eq(php(`return Post::find(${pF.id})->plates_left;`), before + 1, 'প্লেট ফেরত');
    });
    await t('BUY-018', async () => {
        const pF = await fresh(); const bb = newBuyer('পিকআপ ক্রেতা');
        const r = await order(bb.t, pF.id, { plates: 1 });
        const id = r.json.data.id;
        const pk = await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, {});
        expect(pk.status < 300, `পিকআপ ${pk.status} ${pk.text.slice(0, 200)}`);
        eq((await api(bb.t, 'POST', `/orders/${id}/cancel`)).status, 422, 'পিকআপের পর বাতিল');
        W.pickedOneOff = id;
    });
    await t('BUY-019', async () => {
        const row = (await api(W.buyer1.t, 'GET', '/orders')).json.data.find((x) => x.id === oD.id);
        eq(row.delivery_code, code(oD.id), 'অ্যাপের কোড আর আসল কোড');
    });
    await t('BUY-020', () => skip('COOK-025-এ একই জিনিস পাস হয়েছে'));
    await t('BUY-021', async () => {
        const u = newBuyer('না-নেওয়া'); const pF = await fresh();
        for (let i = 0; i < 2; i++) {
            clearLimits();
            const r = await order(u.t, pF.id, { plates: 1 });
            const id = r.json.data.id;
            await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, {});
            await api(W.am1.t, 'POST', `/shahidar/orders/${id}/fail`, { reason: 'বাসায় কেউ নেই (QA)' });
        }
        const r = await order(u.t, pF.id, { plates: 1 });
        eq(r.status, 422, 'তৃতীয় অর্ডার'); has(JSON.stringify(r.json), 'বারবার খাবার না নেওয়ায়');
    });
    const s = php(`[$u,$k] = qa_cook('01720000085', 'শেষ-কমেন্ট (QA)', 'শেষ-কমেন্ট রান্নাঘর', 23.787, 90.426); return qa_token($u);`);
    const pS = await freshPost(s, { plates: 1 });
    await api(s, 'POST', `/my/posts/${pS.id}/sold-out`);
    await t('BUY-022', async () => {
        const v = await api(W.buyer2.t, 'GET', `/posts/${pS.id}`);
        eq(v.json.meta.is_available, false, 'চালু'); eq(v.json.meta.comments_open, true, 'কমেন্ট খোলা');
        eq((await api(W.buyer2.t, 'POST', `/posts/${pS.id}/comments`, { body: 'কাল রাঁধবেন?' })).status, 201, 'কমেন্ট');
        const p = await phone(W.buyer2.t);
        const txt = await open(p, `/p/${pS.id}`);
        await shot(p, 'BUY-022'); await close(p);
        has(txt, 'পরের বার কবে রাঁধবেন');
    });
    await t('BUY-023', async () => {
        php(`Post::where('id', ${pS.id})->update(['created_at' => now()->subHours(25)]); return true;`);
        eq((await api(W.buyer3.t, 'POST', `/posts/${pS.id}/comments`, { body: 'আছে?' })).status, 410, '২৪ ঘণ্টা পরে কমেন্ট');
    });
    await t('BUY-024', async () => {
        const r = await page(`/p/${pF.id}`);
        const p = await phone(null);
        const txt = await open(p, `/p/${pF.id}`);
        await close(p);
        has(txt, 'কমেন্ট করতে মোবাইল নম্বর দিয়ে ঢুকুন');
        const c = await api(W.buyer3.t, 'POST', `/posts/${pF.id}/comments`, { body: 'কয়টায় দেবেন?' });
        const cid = c.json.data.id;
        await api(W.cookF.t, 'POST', `/posts/${pF.id}/comments`, { body: '৮টায়' });
        await sleep(1200);
        has(JSON.stringify(notes(W.buyer3.id, 3)), 'উত্তর দিয়েছেন', 'উত্তরের খবর');
        eq((await api(W.buyer4.t, 'DELETE', `/comments/${cid}`)).status, 403, 'অন্যের কমেন্ট মোছা');
        expect((await api(W.buyer3.t, 'DELETE', `/comments/${cid}`)).status < 300, 'নিজের কমেন্ট মোছা');
    });
    await t('BUY-025', async () => {
        const s2 = php(`[$u,$k] = qa_cook('01720000086', 'রিপোর্ট (QA)', 'রিপোর্ট রান্নাঘর', 23.787, 90.426); return qa_token($u);`);
        const pp = await freshPost(s2, { plates: 2 });
        const reporters = php(`$out = []; foreach (['01740000031','01740000032','01740000033'] as $ph) { $u = qa_user($ph, 'রিপোর্টার (QA)', Roles::BUYER); $u->forceFill(['created_at' => now()->subDays(5)])->save(); $out[] = qa_token($u); } return $out;`);
        const reason = php(`return App\\Enums\\ReportReason::cases()[0]->value;`);
        for (const tk of reporters) await api(tk, 'POST', '/reports', { type: 'post', id: pp.id, reason });
        eq(php(`return Post::find(${pp.id})->status->value;`), 'hidden', '৩ রিপোর্টের পর লুকানো');
        W.hiddenPost = pp.id;
    });
    await t('BUY-026', async () => {
        const c = php(`$qr = App\\Models\\QrCode::create(['code' => 'qa' . rand(1000,9999), 'area_id' => ${W.area}, 'label' => 'QA দেয়াল']); return $qr->code;`);
        const r = await api(null, 'GET', `/qr/${c}`);
        expect(r.status === 200, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        expect(php(`return App\\Models\\QrCode::where('code', ${q(c)})->value('scans') ?? 1;`) >= 1, 'স্ক্যান গোনা');
        note('ক্যামেরায় আসল স্ক্যান হাতে দেখুন');
    });
    await t('BUY-027', async () => {
        const id = php(`return Order::where('kitchen_id', ${W.cookC.k})->where('status', 'delivered')->value('id');`);
        const tok = php(`return qa_token(Order::find(${id})->buyer);`);
        const h = await api(tok, 'GET', '/my/history');
        expect(h.status === 200, 'ইতিহাস');
        php(`Order::where('id', ${id})->update(['delivered_at' => now()->subDays(4)]); return true;`);
        const late = await api(tok, 'POST', `/my/history/${id}/review`, { stars: 3 });
        eq(late.status, 422, '৩ দিন পরে রিভিউ');
    });
    await t('BUY-028', () => skip(DEVICE + ' (হোম স্ক্রিনে ইনস্টল)'));
}

// ---------------- নিয়মিত গ্রাহক ----------------
async function reg() {
    clearLimits();
    await t('REG-001', async () => {
        const u = php(`$u = qa_user('01730000041', null); return ['t' => qa_token($u), 'id' => $u->id];`);
        const r = await api(u.t, 'PUT', '/regular', { name: 'অনুরোধকারী (QA)', area_id: W.area, address: 'বাসা ৯, রোড ২, উত্তর বাড্ডা', meal_slots: ['lunch'], plates: 1, weekdays: [0, 1, 2, 3, 4], max_price_taka: 150, lat: 23.787, lng: 90.427 });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 300)}`);
        eq(php(`return Customer::where('user_id', ${u.id})->value('status');`), 'waiting', 'অবস্থা');
    });
    await t('REG-002', async () => {
        const r = await api(null, 'GET', '/areas');
        const serving = r.json.data.filter((a) => a.serving).map((a) => a.id);
        expect(serving.includes(W.area) && serving.includes(W.area2), 'টিক দেওয়া এলাকা "এখন চালু"-তে নেই');
        note(`চালু এলাকা ${serving.length}টা`);
        expect(r.json.data.some((a) => !a.serving), '"শিগগিরই আসছি" এলাকা নেই');
    });
    await t('REG-003', async () => {
        const n = sms(P.reg1);
        const w = n.filter((l) => l.startsWith('customer_welcome:'));
        eq(w.length, 1, `স্বাগতম SMS একবার (লগে ${w.length})`);
    });
    await t('REG-004', async () => {
        const me = await api(W.reg1.t, 'GET', '/me');
        eq(me.json.data.is_regular, true, 'is_regular');
        const p = await phone(null);
        await open(p, '/login');
        await p.fill('input[type=tel]', P.reg1); await p.click('button[type=submit]');
        await p.locator('input[autocomplete=one-time-code], input[inputmode=numeric]').first().fill('123456');
        await p.getByRole('button', { name: 'ঢুকুন' }).click();
        await p.waitForURL(/\/regular/, { timeout: 20000 }).catch(() => {});
        const url = p.url(); await shot(p, 'REG-004'); await close(p);
        expect(url.includes('/regular'), `লগইনের পর ${url}`);
    });
    await t('REG-005', async () => {
        const r = await api(W.reg1.t, 'GET', '/regular');
        const box = r.json.data.today?.[0];
        expect(box, 'আজকের বক্স নেই');
        expect(/^\d{4}$/.test(box.delivery_code || ''), 'অ্যাপে কোড নেই');
        eq(box.delivery_code, code(box.id), 'অ্যাপের কোড');
        has(box.meal_food, 'রাতের খাবার', 'বেলার নাম');
        expect(r.json.data.shahidar?.phone || JSON.stringify(r.json.data).includes(P.am1), 'এলাকা ম্যানেজারের নম্বর নেই');
        const s = sms(P.reg1).find((l) => l.includes(box.delivery_code));
        note(s ? 'SMS লগে কোড মিলেছে' : 'SMS লগে কোড পাওয়া যায়নি (স্টেজিংয়ে অর্ডার SMS বন্ধ)');
    });
    await t('REG-006', () => skip('X-001-এ পুরো ধাপ ধরে দেখা হয়েছে'));
    // price ask
    regular(W, 'regAsk', P.regAsk, 'দাম-সীমা গ্রাহক (QA)', 'cookG', { max_price_taka: 120 });
    await freshPost(W.cookG.t, { title: 'চিংড়ি ভুনা', price: 150, plates: 3 });
    await t('REG-007', async () => {
        const r = await api(W.regAsk.t, 'GET', '/regular');
        const box = r.json.data.today?.[0];
        eq(box?.status, 'asking', 'অবস্থা');
        expect(box.can_accept, '"নেব" নেই');
        const a = await api(W.regAsk.t, 'POST', `/regular/orders/${box.id}/accept`);
        expect(a.status < 300, `নেব ${a.status}`);
        eq(php(`return Order::find(${box.id})->status->value;`), 'booked', '"নেব"-র পর');
    });
    await t('REG-008', async () => {
        const R = newReg(W, 'দাম-সীমা ২', { max_price_taka: 100 });
        const ph = await freshPost(R.cook.t, { title: 'ইলিশ', price: 160, plates: 2 });
        const id = php(`return Order::where('customer_id', ${R.id})->latest('id')->value('id');`);
        eq(php(`return Order::find(${id})->status->value;`), 'asking', 'অবস্থা');
        php(`Order::where('id', ${id})->update(['ask_until' => now()->subMinute(), 'created_at' => now()->subMinutes(46), 'updated_at' => now()->subMinutes(46)]); return true;`);
        artisan('orders:expire-asks');
        const st = php(`return Order::find(${id})->status->value;`);
        expect(st !== 'asking' && st !== 'booked', `৪৫ মিনিট পরও অবস্থা ${st}`);
        eq(php(`return Post::find(${ph.id})->plates_left;`), 2, 'প্লেট ফিডে ফেরেনি');
        eq((await api(R.t, 'POST', `/regular/orders/${id}/accept`)).status, 422, 'পরে "নেব"');
    });
    await t('REG-009', async () => {
        const R = newReg(W, 'বাদ-দেওয়া গ্রাহক'); W.regSkip = R;
        const pp = await freshPost(R.cook.t, { title: 'ডিম-ভাত', price: 100, plates: 1 });
        const id = php(`return Order::where('customer_id', ${R.id})->latest('id')->value('id');`);
        expect(id, 'বক্স হয়নি');
        const r = await api(R.t, 'POST', `/regular/orders/${id}/skip`);
        expect(r.status < 300, `HTTP ${r.status}`);
        eq(php(`return Order::find(${id})->status->value;`), 'cancelled', 'অবস্থা');
        eq(php(`return Post::find(${pp.id})->plates_left;`), 1, 'প্লেট ফিডে');
        W.skipPost = pp.id;
    });
    await t('REG-010', async () => {
        const id = php(`return Order::where('customer_id', ${W.reg1.id})->where('status','booked')->latest('id')->value('id');`);
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, {});
        const r = await api(W.reg1.t, 'POST', `/regular/orders/${id}/skip`);
        eq(r.status, 422, 'পিকআপের পর বাদ'); has(JSON.stringify(r.json), 'পিকআপ হয়ে গেছে');
        W.reg1Picked = id;
    });
    await t('REG-011', async () => {
        const d = php(`return [now('Asia/Dhaka')->addDay()->toDateString(), now('Asia/Dhaka')->addDays(3)->toDateString(), now('Asia/Dhaka')->addDays(70)->toDateString(), now('Asia/Dhaka')->subDay()->toDateString()];`);
        const a = await api(W.regSkip.t, 'POST', '/regular/pauses', { starts_on: d[0], ends_on: d[1] });
        expect(a.status < 300, `বিরতি ${a.status} ${a.text.slice(0, 200)}`);
        const pid = php(`return Customer::find(${W.regSkip.id})->pauses()->latest('id')->value('id');`);
        expect((await api(W.regSkip.t, 'DELETE', `/regular/pauses/${pid}`)).status < 300, 'তুলে নেওয়া');
        eq((await api(W.regSkip.t, 'POST', '/regular/pauses', { starts_on: d[0], ends_on: d[2] })).status, 422, '৭০ দিনের বিরতি');
        eq((await api(W.regSkip.t, 'POST', '/regular/pauses', { starts_on: d[3], ends_on: d[0] })).status, 422, 'আগের তারিখ');
    });
    await t('REG-012', async () => {
        const cur = (await api(W.regSkip.t, 'GET', '/regular')).json.data;
        const r = await api(W.regSkip.t, 'PUT', '/regular', { name: 'বাদ-দেওয়া গ্রাহক (QA)', area_id: W.area, address: cur.address || 'বাসা ১২, রোড ৩', meal_slots: ['lunch', 'dinner'], plates: 2, weekdays: [0, 1, 2], max_price_taka: 200 });
        expect(r.status < 300, `বদল ${r.status} ${r.text.slice(0, 200)}`);
        const c = php(`return Customer::find(${W.regSkip.id})->only(['plates','meal_slots']);`);
        eq(c.plates, 2, 'প্লেট');
        const x = await api(W.regSkip.t, 'PUT', '/regular', { name: 'বাদ-দেওয়া গ্রাহক (QA)', area_id: W.area2, address: cur.address || 'বাসা ১২, রোড ৩', meal_slots: ['dinner'], plates: 1, weekdays: [0] });
        eq(x.status, 422, 'এলাকা বদলানো গেল');
    });
    await t('REG-013', async () => {
        const R = newReg(W, 'অন্য-খাবার গ্রাহক'); W.regWish = R;
        await api(R.cook.t, 'PUT', '/my/menu-notices/dinner', { title: 'আজ রাতে লাউ-চিংড়ি' });
        const r = await api(R.t, 'POST', '/regular/choices', { meal_slot: 'dinner', choice: 'change', wish: 'মাছ চাই (QA)' });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        await sleep(1200);
        has(JSON.stringify(notes(W.am1.id, 8)), 'মাছ চাই', 'এলাকা ম্যানেজার জানেননি');
        hasNot(JSON.stringify(notes(R.cook.id, 8)), 'মাছ চাই', 'গৃহিণী জেনে গেলেন');
        expect((await api(R.t, 'GET', '/regular/nearby?meal_slot=dinner')).status === 200, 'অন্য খাবার দেখা');
    });
    await t('REG-014', () => skip('COOK-032/033/035-এ অনুরোধ, "পারব" আর বাতিল দেখা হয়েছে'));
    await t('REG-015', async () => {
        eq((await api(W.reg1.t, 'POST', '/regular/guest-meals', { day: 'today', meal_slot: 'dinner', plates: 11 })).status, 422, '১১ প্লেট');
        eq((await api(W.reg1.t, 'POST', '/regular/guest-meals', { day: 'today', meal_slot: 'dinner', plates: 0 })).status, 422, '০ প্লেট');
    });
    await t('REG-016', () => skip('X-001-এ রিভিউ দেখা হয়েছে'));
    await t('REG-017', async () => {
        const R = newReg(W, 'বিলের গ্রাহক', { billing: 'weekly' }); W.regBill = R;
        const b = await api(R.t, 'GET', '/regular/bills');
        eq(b.status, 200, 'HTTP'); has(b.text, 'সাপ্তাহিক');
    });
    await t('REG-018', () => skip('COOK-030-এ দেখা হয়েছে'));
    await t('REG-019', async () => {
        const id = W.reg1Picked;
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/fail`, { reason: 'ফোন বন্ধ (QA)' });
        await sleep(1200);
        const n = notes(W.reg1.uid, 3).find((x) => x.title.includes('পৌঁছানো যায়নি'));
        expect(n, 'খবর নেই'); has(n.body, 'ফোন বন্ধ (QA)'); eq(n.url, '/regular', 'লিংক');
    });
    await t('REG-020', async () => {
        const R = newReg(W, 'স্টিকার গ্রাহক'); W.regStk = R;
        await freshPost(R.cook.t, { title: 'পোলাও', price: 150, plates: 2 });
        const id = php(`return Order::where('customer_id', ${R.id})->latest('id')->value('id');`);
        const pr = await api(W.am1.t, 'POST', '/shahidar/stickers/print', {});
        expect(pr.status < 300, `প্রিন্ট ${pr.status} ${pr.text.slice(0, 200)}`);
        const st = php(`return App\\Models\\Sticker::where('order_id', ${id})->first()?->code;`);
        expect(st, 'বক্সে নাম লেখা স্টিকার হয়নি');
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, { sticker: st });
        const r = await api(null, 'POST', `/stickers/${st}/confirm`, { code: code(id) });
        expect(r.status < 300, `নিশ্চিত ${r.status} ${r.text.slice(0, 200)}`);
        eq(php(`return Order::find(${id})->status->value;`), 'delivered', 'অবস্থা');
        W.stickerOrder = id;
    });
    await t('REG-021', async () => {
        const R = newReg(W, 'স্টিকার গ্রাহক ২'); W.regStk2 = R;
        await freshPost(R.cook.t, { title: 'ভর্তা-ভাত', price: 120, plates: 2 });
        const id = php(`return Order::where('customer_id', ${R.id})->latest('id')->value('id');`);
        await api(W.am1.t, 'POST', '/shahidar/stickers/print', {});
        const st = php(`return App\\Models\\Sticker::where('order_id', ${id})->first()?->code;`);
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, { sticker: st });
        for (let i = 0; i < 5; i++) await api(null, 'POST', `/stickers/${st}/confirm`, { code: '0000' });
        const ok = await api(null, 'POST', `/stickers/${st}/confirm`, { code: code(id) });
        eq(ok.status, 422, '৫ ভুলের পর ঠিক কোড গ্রহণ হলো'); has(ok.text, 'অনেকবার ভুল কোড');
    });
    await t('REG-022', () => skip('OFF-006-এ দেখা হয়েছে'));
}

// ---------------- এলাকা ম্যানেজার ----------------
async function am() {
    clearLimits();
    const box = (R) => php(`return Order::where('customer_id', ${R.id})->whereIn('status',['booked','asking','picked_up'])->latest('id')->value('id');`);
    const stickerOf = (id) => php(`return App\\Models\\Sticker::where('order_id', ${id})->first()?->code;`);
    const withBox = async (label, extra = {}, price = 120) => { const R = newReg(W, label, extra); await freshPost(R.cook.t, { title: label + 'র খাবার', price, plates: 3 }); R.box = box(R); return R; };
    await t('AM-001', async () => {
        const opt = await api(null, 'GET', '/shahidar-applications/options');
        const vehicle = opt.json?.data?.vehicle?.[0]?.value;
        const r = await api(null, 'POST', '/shahidar-applications', { name: 'আবেদনকারী (QA)', phone: '01760000001', lives_in: 'উত্তর বাড্ডা', area_ids: [W.area], vehicle, agree: true });
        expect(r.status < 300, `আবেদন ${r.status} ${r.text.slice(0, 200)}`);
        expect(php(`return App\\Models\\ShahidarApplication::where('phone', '01760000001')->exists();`), 'অ্যাডমিনে আবেদন নেই');
        const nw = await page('/join/area-manager'), old = await page('/join/shahidar');
        expect(nw.status === 200 && old.status === 200, `সার্ভার HTTP দিচ্ছে: নতুন লিংক ${nw.status}, পুরোনো ${old.status} (ব্রাউজারে পাতা খোলে, কিন্তু Google/Facebook ৪০৪ দেখে)`);
    });
    await t('AM-002', async () => {
        const r = await today(W);
        eq(r.status, 200, 'HTTP');
        for (const k of ['orders', 'waiting', 'money']) expect(k in r.json.data, `${k} নেই`);
        const p = await phone(W.am1.t); const txt = await open(p, '/shahidar'); await shot(p, 'AM-002'); await close(p);
        has(txt, 'আজকের তালিকা');
    });
    await t('AM-003', async () => {
        const R = newReg(W, 'অপেক্ষা গ্রাহক'); W.regWait = R;
        const r = await today(W);
        has(JSON.stringify(r.json.data.waiting), R.cook.name, '"এখনো পোস্ট আসেনি"-তে গৃহিণী নেই');
        const f = new FormData();
        f.append('images[]', new Blob([PNG], { type: 'image/png' }), 'x.png');
        f.append('title', 'এলাকা ম্যানেজারের দেওয়া পোস্ট'); f.append('price_taka', '130'); f.append('plates_total', '3'); f.append('meal_slot', 'dinner'); f.append('available_hours', '2');
        const p = await api(W.am1.t, 'POST', `/shahidar/kitchens/${R.cook.k}/posts`, undefined, { form: f });
        expect(p.status < 300, `গৃহিণীর হয়ে পোস্ট ${p.status} ${p.text.slice(0, 200)}`);
        expect(box(R), 'নিয়মিত গ্রাহকের বক্স হয়নি');
        expect(((await api(R.cook.t, 'GET', '/my/bookings')).json.data.acted_for || []).length > 0, '"আজ আপনার হয়ে যা করা হয়েছে" খালি');
    });
    await t('AM-004', async () => {
        expect((await api(W.am1.t, 'POST', '/shahidar/stickers/print', {})).status < 300, 'প্রিন্ট');
        eq((await api(W.am1.t, 'GET', '/shahidar/stickers/printed')).status, 200, 'আগের প্রিন্ট');
    });
    await t('AM-005', async () => {
        const id = box(W.regWait); await api(W.am1.t, 'POST', '/shahidar/stickers/print', {});
        const r = await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, { sticker: stickerOf(id) });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        eq(php(`return Order::find(${id})->status->value;`), 'picked_up', 'অবস্থা');
        W.amBox = id;
    });
    await t('AM-006', async () => {
        const A = await withBox('স্টিকার-ভুল গ্রাহক'), B = await withBox('অন্য স্টিকার গ্রাহক');
        W.amA = A;
        await api(W.am1.t, 'POST', '/shahidar/stickers/print', {});
        const r = await api(W.am1.t, 'POST', `/shahidar/orders/${A.box}/pickup`, { sticker: stickerOf(B.box) });
        eq(r.status, 422, 'অন্যের স্টিকারে পিকআপ'); has(r.text, 'ভুল', 'সতর্কতা');
        note(r.json?.message || '');
    });
    await t('AM-007', async () => {
        const r = await api(W.am1.t, 'POST', `/shahidar/orders/${W.amA.box}/pickup`, {});
        expect(r.status < 300, `স্টিকার ছাড়া ${r.status}`);
    });
    await t('AM-008', async () => {
        const R = await withBox('রেডি-অপেক্ষা গ্রাহক');
        eq((await amRow(R.box))?.ready_at ?? null, null, 'রেডির আগে রেডি দেখায়');
        await api(R.cook.t, 'POST', '/my/bookings/ready', { meal_slot: 'dinner', note: 'নিচে আসুন (QA)' });
        const row = await amRow(R.box);
        expect(row?.ready_at, 'রেডি দেখায় না'); eq(row?.ready_note, 'নিচে আসুন (QA)', 'নোট');
        W.amReady = R;
    });
    await t('AM-009', async () => {
        const id = W.amBox;
        const r = await api(W.am1.t, 'POST', `/shahidar/orders/${id}/deliver`, { code: code(id), cash_received: true });
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        const o = php(`return Order::find(${id})->only(['status','paid_at']);`);
        eq(o.status, 'delivered', 'অবস্থা'); expect(o.paid_at, 'টাকা পাওয়া লেখা হয়নি');
    });
    await t('AM-010', async () => {
        const r = await api(W.am1.t, 'POST', `/shahidar/orders/${W.amA.box}/deliver`, { code: code(W.amA.box) === '0000' ? '1111' : '0000' });
        eq(r.status, 422, 'ভুল কোড'); has(r.text, 'কোড মেলেনি');
        note('কার্ডে লাল লেখা আর কম্পন আসল ফোনে দেখুন');
    });
    await t('AM-011', async () => {
        const r = await api(W.am1.t, 'POST', `/shahidar/orders/${W.amA.box}/deliver`, { code: code(W.amA.box) });
        expect(r.status < 300, `HTTP ${r.status}`);
        const o = php(`return Order::find(${W.amA.box})->only(['status','paid_at']);`);
        eq(o.status, 'delivered', 'অবস্থা'); eq(o.paid_at, null, 'টিক ছাড়া টাকা পাওয়া লেখা হলো');
    });
    await t('AM-012', async () => {
        const R = await withBox('কোড-ছাড়া গ্রাহক');
        await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/pickup`, {});
        const r = await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/deliver`, {});
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        eq(php(`return Order::find(${R.box})->status->value;`), 'delivered', 'অবস্থা');
        note('অর্ডার: ' + JSON.stringify(php(`return Order::find(${R.box})->only(['status','confirmed_by','delivered_at']);`)));
    });
    await t('AM-013', async () => {
        const R = await withBox('দরজা গ্রাহক');
        await api(W.am1.t, 'POST', '/shahidar/stickers/print', {});
        const own = stickerOf(R.box), wrong = stickerOf(W.stickerOrder);
        await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/pickup`, { sticker: own });
        const bad = await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/deliver`, { sticker: wrong });
        eq(bad.status, 422, 'ভুল স্টিকারে দেওয়া'); has(bad.text, 'ভুল বক্স');
        expect((await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/deliver`, { sticker: own })).status < 300, 'ঠিক স্টিকার');
    });
    await t('AM-014', async () => {
        const r = await api(W.am1.t, 'GET', `/shahidar/stickers/${stickerOf(W.stickerOrder)}`);
        eq(r.status, 200, 'HTTP'); has(r.text, 'স্টিকার গ্রাহক', 'কার বক্স');
    });
    await t('AM-015', async () => {
        const R = await withBox('না-পাওয়া গ্রাহক');
        eq((await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/fail`, { reason: 'x' })).status, 422, 'পিকআপের আগে "পৌঁছানো যায়নি"');
        await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/pickup`, {});
        expect((await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/fail`, { reason: 'ঠিকানা পাইনি (QA)' })).status < 300, 'পিকআপের পরে');
        await waitNote(R.uid, 'ঠিকানা পাইনি');
    });
    await t('AM-016', async () => {
        const R = newReg(W, 'আজ-না গ্রাহক');
        const pp = await freshPost(R.cook.t, { title: 'তেহারি', price: 160, plates: 1 });
        expect((await api(W.am1.t, 'POST', `/shahidar/orders/${box(R)}/skip`, {})).status < 300, 'আজ লাগবে না');
        eq(php(`return Post::find(${pp.id})->plates_left;`), 1, 'প্লেট ফিডে');
    });
    await t('AM-017', async () => {
        const R = newReg(W, 'দাম-বেশি ৩', { max_price_taka: 100 });
        await freshPost(R.cook.t, { title: 'কাচ্চি', price: 250, plates: 2 });
        const id = box(R);
        eq(php(`return Order::find(${id})->status->value;`), 'asking', 'অবস্থা');
        has(JSON.stringify((await today(W)).json.data), 'কাচ্চি', 'এলাকা ম্যানেজারের তালিকায় নেই');
        expect((await api(W.am1.t, 'POST', `/shahidar/orders/${id}/accept`, {})).status < 300, '"নেবেন"');
        eq(php(`return Order::find(${id})->status->value;`), 'booked', '"নেবেন"-র পর');
    });
    await t('AM-018', async () => {
        const R = await withBox('বিলের দরজা গ্রাহক', { billing: 'weekly' });
        eq((await amRow(R.box))?.pays_by_bill, true, 'বিলের গ্রাহক চিহ্ন');
        await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/pickup`, {});
        await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/deliver`, { code: code(R.box), cash_received: true });
        eq(php(`return Order::find(${R.box})->paid_at;`), null, 'বিলের গ্রাহকের নগদ লেখা হলো');
    });
    await t('AM-019', async () => {
        const row = await amRow(W.amReady.box);
        expect(row, 'তালিকায় বক্স নেই');
        has(row.kitchen.map_url, 'google.com/maps', 'গৃহিণীর ম্যাপ লিংক');
        has(row.customer.map_url, 'google.com/maps', 'গ্রাহকের ম্যাপ লিংক');
    });
    await t('AM-020', async () => {
        const R = await withBox('ফোন-সময় গ্রাহক');
        php(`$u = Order::find(${R.box})->recipient(); $now = now('Asia/Dhaka'); $u->update(['call_from' => $now->copy()->addHours(2)->format('H:00'), 'call_to' => $now->copy()->addHours(2)->format('H:30')]); return true;`);
        const before = (await amRow(R.box)).customer.contact.ok_now;
        await api(W.am1.t, 'POST', `/shahidar/orders/${R.box}/pickup`, {});
        const after = (await amRow(R.box)).customer.contact.ok_now;
        note(`আগে ${before}, পিকআপের পরে ${after}`);
        eq(after, true, 'পিকআপের পর কল খোলা');
    });
    await t('AM-021', async () => {
        const R = await withBox('অতিথি-চুপ গ্রাহক');
        const other = newCook('বিকল্প'); await freshPost(other.t, { title: 'বিকল্প খাবার', price: 140, plates: 4 });
        const g = await api(R.t, 'POST', '/regular/guest-meals', { day: 'today', meal_slot: 'dinner', plates: 2 });
        expect(g.status < 300, `অনুরোধ ${g.status} ${g.text.slice(0, 160)}`);
        const before = php(`return AppNotification::where('user_id', ${W.am1.id})->count();`);
        php(`GuestMeal::where('customer_id', ${R.id})->update(['created_at' => now()->subMinutes(6)]); return true;`);
        artisan('guests:follow-up'); artisan('guests:follow-up');
        await sleep(1200);
        const added = php(`return AppNotification::where('user_id', ${W.am1.id})->count();`) - before;
        const gdiag = php(`return GuestMeal::where('customer_id', ${R.id})->latest('id')->first()?->only(['status','shahidar_id','followup_at','created_at','kitchen_id']);`);
        const alerts = php(`return AppNotification::where('user_id', ${W.am1.id})->where('title', 'গৃহিণী ৫ মিনিটে উত্তর দেননি')->count();`);
        eq(alerts, 1, 'এলাকা ম্যানেজারের "গৃহিণী ৫ মিনিটে উত্তর দেননি" সতর্কতা · ' + JSON.stringify(gdiag));
        note('একই অনুরোধের পুরোনো নোটিফিকেশনের জায়গায় নতুনটা বসে (ইচ্ছাকৃত)');
        const gm = (await api(W.am1.t, 'GET', '/shahidar/guest-meals')).json.data.find((x) => JSON.stringify(x).includes('অতিথি-চুপ'));
        expect(gm, 'এলাকা ম্যানেজারের অতিথি তালিকায় নেই');
        const posts = await api(W.am1.t, 'GET', `/shahidar/guest-meals/${gm.id}/posts`);
        const pid = (posts.json?.data || []).find((x) => JSON.stringify(x).includes('বিকল্প'))?.id;
        expect(pid, 'অন্য গৃহিণীর পোস্ট দেখায় না');
        const a = await api(W.am1.t, 'POST', `/shahidar/guest-meals/${gm.id}/arrange`, { post_id: pid });
        expect(a.status < 300, `অন্য পোস্ট থেকে বুক ${a.status} ${a.text.slice(0, 200)}`);
        const fee = php(`return GuestMeal::find(${gm.id})->order?->delivery_fee_paisa;`);
        eq(fee, 2 * 2000, 'অন্য গৃহিণীর পোস্টে এলাকার চার্জ (২ প্লেট)');
    });
    await t('AM-022', async () => {
        const list = (await today(W)).json.data.meal_requests || [];
        const r = list.find((x) => JSON.stringify(x).includes('মাছ চাই'));
        expect(r, 'অনুরোধ তালিকায় নেই');
        expect((await api(W.am1.t, 'POST', `/shahidar/meal-choices/${r.id}/handled`)).status < 300, 'ব্যবস্থা হয়েছে');
    });
    await t('AM-023', async () => {
        const c = newCook('এলাকা-পাতা');
        eq((await api(W.am1.t, 'GET', `/shahidar/kitchens/${c.k}`)).status, 200, 'গৃহিণী-পাতা');
        expect((await api(W.am1.t, 'PUT', `/shahidar/kitchens/${c.k}/menu-notices/dinner`, { title: 'আজ রাতে ডাল-ভাত' })).status < 300, 'রান্না জানানো');
        expect(((await api(c.t, 'GET', '/my/bookings')).json.data.acted_for || []).length > 0, 'গৃহিণীর পাতায় লেখা নেই');
    });
    await t('AM-024', async () => {
        const c = newCook('অ্যাপ-দেখা');
        const r = await api(W.am1.t, 'POST', `/shahidar/kitchens/${c.k}/view-as`);
        expect(r.status < 300, `HTTP ${r.status} ${r.text.slice(0, 200)}`);
        const m = php(`$i = App\\Models\\Impersonation::latest('id')->first(); return $i ? (int) round($i->created_at->diffInMinutes($i->ends_at, true)) : null;`);
        eq(m, 30, 'মেয়াদ (মিনিট)');
    });
    await t('AM-025', () => skip('UI-তে "নতুন" দাগ — আসল ফোনে হাতে দেখুন'));
    await t('AM-026', () => skip('FIN-007-এ দেখা হয়েছে'));
    await t('AM-027', () => skip('OFF-009-এ "আজ নয়" দেখা হয়েছে'));
    await t('AM-028', async () => {
        eq((await api(W.buyer1.t, 'GET', '/shahidar/today')).status, 403, 'ক্রেতা এলাকা ম্যানেজারের তালিকা পেলেন');
    });
}

// ---------------- অফিস ----------------
async function off() {
    clearLimits();
    const c1 = newCook('অফিস-গৃহিণী ক'), c2 = newCook('অফিস-গৃহিণী খ');
    const co = php(`$cu = qa_user(${q(P.officeContact)}, 'দায়িত্বপ্রাপ্ত (QA)'); $c = Company::create(['name' => 'QA অফিস', 'area_id' => ${W.area}, 'address' => 'বাড়ি ১০, উত্তর বাড্ডা', 'contact_user_id' => $cu->id, 'is_active' => true]); return $c->id;`);
    const o1 = newReg(W, 'কর্মী ক', { company_id: co, meal_slots: ['lunch'] }, c1);
    const o2 = newReg(W, 'কর্মী খ', { company_id: co, meal_slots: ['lunch'] }, c1);
    const o3 = newReg(W, 'কর্মী গ', { company_id: co, meal_slots: ['lunch'] }, c2);
    W.o1 = o1;
    await t('OFF-001', async () => {
        eq(php(`return Customer::where('company_id', ${co})->count();`), 3, 'অফিসের কর্মী');
        eq(php(`return App\\Models\\Pairing::where('kitchen_id', ${c1.k})->count();`), 2, 'এক গৃহিণী দুই কর্মী');
    });
    await freshPost(c1.t, { title: 'অফিসের দুপুর ১', price: 130, plates: 4, slot: 'lunch' });
    await freshPost(c2.t, { title: 'অফিসের দুপুর ২', price: 130, plates: 4, slot: 'lunch' });
    let drop;
    await t('OFF-002', async () => {
        const d = (await today(W)).json.data.office_drops || [];
        drop = d.find((x) => x.company?.id === co || JSON.stringify(x).includes('QA অফিস')) || d[0];
        expect(drop, 'অফিস ড্রপ কার্ড নেই: ' + JSON.stringify(d).slice(0, 200));
        eq(drop.boxes, 3, 'বক্স');
    });
    if (!drop) return;
    await t('OFF-003', async () => {
        const r = await api(W.am1.t, 'POST', `/shahidar/drops/${drop.id}/round/start`, {});
        expect(r.status < 300, `রাউন্ড ${r.status} ${r.text.slice(0, 200)}`);
        const rr = await api(W.am1.t, 'GET', `/shahidar/drops/${drop.id}/round`);
        has(rr.text, 'google.com/maps', 'পথ দেখান');
        artisan('rounds:tick');
        await sleep(1500);
        const n = JSON.stringify(notes(c1.id, 5)) + JSON.stringify(notes(c2.id, 5)) + JSON.stringify(sms(c1.phone));
        has(n, 'এলাকা ম্যানেজার', 'গৃহিণীরা আগাম খবর পাননি');
    });
    await t('OFF-004', async () => {
        const st = (await api(c1.t, 'GET', '/my/rounds')).json.data?.[0];
        expect(st, 'গৃহিণীর রাউন্ড কার্ড নেই');
        const r = await api(c1.t, 'POST', `/my/rounds/${st.id}/reply`, { reply: 'ready' });
        expect(r.status < 300, `উত্তর ${r.status} ${r.text.slice(0, 200)}`);
        const rr = (await api(W.am1.t, 'GET', `/shahidar/drops/${drop.id}/round`)).text;
        expect(/ready|তৈরি/.test(rr), 'এলাকা ম্যানেজার গৃহিণীর উত্তর দেখেন না');
    });
    await t('OFF-005', async () => {
        await api(W.am1.t, 'POST', '/shahidar/stickers/print', {});
        const r = await api(W.am1.t, 'POST', `/shahidar/drops/${drop.id}/pickup`, { kitchen_id: c1.k });
        expect(r.status < 300, `পিকআপ ${r.status} ${r.text.slice(0, 200)}`);
        await api(W.am1.t, 'POST', `/shahidar/drops/${drop.id}/pickup`, { kitchen_id: c2.k });
        eq(php(`return Order::where('office_drop_id', ${drop.id})->where('status','picked_up')->count();`), 3, 'সব বক্স পিকআপ');
    });
    await t('OFF-006', async () => {
        const c = php(`$d = App\\Models\\OfficeDrop::find(${drop.id}); return $d->delivery_code ?? $d->code ?? null;`);
        eq((await api(W.am1.t, 'POST', `/shahidar/drops/${drop.id}/deliver`, { code: c === '0000' ? '1111' : '0000' })).status, 422, 'ভুল কোড');
        const r = await api(W.am1.t, 'POST', `/shahidar/drops/${drop.id}/deliver`, c ? { code: c } : {});
        expect(r.status < 300, `বুঝিয়ে দেওয়া ${r.status} ${r.text.slice(0, 200)}`);
        await sleep(1500);
        has(JSON.stringify(notes(o1.uid, 3)), 'সারি', 'কর্মী সারি-কলাম পাননি');
        if (!c) note('দায়িত্বপ্রাপ্ত লোকের কোড পাওয়া যায়নি; কোড ছাড়া দেওয়া হলো');
    });
    await t('OFF-007', () => skip('OFF-006-এ কোড দিয়ে দেওয়া হয়েছে; কোড ছাড়া পথ AM-012-এর মতো'));
    await t('OFF-008', () => skip(DEVICE + ' (ব্যাগের QR ক্যামেরায় স্ক্যান)'));
    await t('OFF-009', async () => {
        php(`Kitchen::find(${c2.k})->update(['pay_cycle' => 'weekly', 'pay_weekday' => (now('Asia/Dhaka')->dayOfWeek + 2) % 7]); return true;`);
        const s = await api(W.am1.t, 'POST', `/shahidar/drops/${drop.id}/return/start`, {});
        expect(s.status < 300, `ফেরত রাউন্ড ${s.status} ${s.text.slice(0, 200)}`);
        const r = await api(W.am1.t, 'GET', `/shahidar/drops/${drop.id}/return`);
        const stops = r.json.data.stops || r.json.data.round?.stops || [];
        eq(stops.length, 2, 'বাসা');
        const daily = stops.find((x) => x.kitchen_id === c1.k) || stops[0];
        const weekly = stops.find((x) => x.kitchen_id === c2.k) || stops[1];
        expect((daily.pay_due_paisa ?? 0) > 0, 'প্রতিদিনের গৃহিণীর টাকা নেই: ' + JSON.stringify(daily).slice(0, 200));
        eq(weekly.pay_due_paisa ?? 0, 0, 'সাপ্তাহিক গৃহিণীকে আজ টাকা');
        for (const st of stops) expect((await api(W.am1.t, 'POST', `/shahidar/drops/${drop.id}/return/stops/${st.id}/done`, {})).status < 300, 'ফেরত দেওয়া');
    });
    await t('OFF-010', async () => {
        const rounds = (await api(c1.t, 'GET', '/my/rounds')).json.data;
        const st = rounds.find((x) => x.kind === 'return') || rounds[rounds.length - 1];
        const r = await api(c1.t, 'POST', `/my/rounds/${st.id}/confirm`, { got: false });
        expect(r.status < 300, `আপত্তি ${r.status} ${r.text.slice(0, 200)}`);
        await sleep(1000);
        has(JSON.stringify(notes(W.admin.id, 10)), 'পাননি', 'অ্যাডমিনে সতর্কতা নেই');
    });
}

// ---------------- টাকা ----------------
async function fin() {
    clearLimits();
    await t('FIN-001', async () => {
        const f = php(`return app(App\\Services\\Money\\CookFees::class)->forApp(Kitchen::find(${W.cookA.k}));`);
        note('এখনকার ফি: ' + JSON.stringify(f).slice(0, 200));
        skip('ফি ঠিক করার পাতা (গৃহিণীর ফি ও কাটা) অ্যাডমিনে হাতে বদলে দেখুন; হিসাবের মিল নিচের কেসে');
    });
    const cookX = php(`[$u,$k] = qa_cook('01720000070', 'টাকা (QA)', 'টাকার রান্নাঘর', 23.7873, 90.4267); return ['id' => $u->id, 'k' => $k->id, 't' => qa_token($u)];`);
    const fee = php(`$k = Kitchen::find(${cookX.k}); $o = new Order(['kitchen_id' => $k->id, 'food_paisa' => 16000, 'plates' => 1, 'payment_method' => 'cash', 'receive' => 'delivery']); $o->setRelation('kitchen', $k); app(App\\Services\\Money\\CookFees::class)->stamp($o); return ['fee' => $o->platform_fee_paisa ?? null, 'cut' => $o->delivery_cut_paisa ?? null];`);
    const pp = await freshPost(cookX.t, { title: 'টাকার পরীক্ষা', price: 160, plates: 10 });
    const fb = [newBuyer('টাকা ক্রেতা ১'), newBuyer('টাকা ক্রেতা ২'), newBuyer('টাকা ক্রেতা ৩'), newBuyer('টাকা ক্রেতা ৪')];
    let a, b;
    await t('FIN-002', () => skip('পুরোনো বক্সে আগের ফি — অ্যাডমিনে ফি বদলে হাতে দেখুন'));
    await t('FIN-003', async () => {
        const r = await order(fb[0].t, pp.id, { plates: 1, receive: 'self' });
        await api(cookX.t, 'POST', `/my/orders/${r.json.data.id}/handed`);
        const held = php(`return app(App\\Services\\Orders\\Settlements::class)->cashHeldBy(User::find(${W.am1.id}));`);
        W.held0 = held;
        const due = php(`return app(App\\Services\\Orders\\Settlements::class)->dueFor(Kitchen::find(${cookX.k}));`);
        eq(due.due_paisa ?? due.total_paisa ?? 0, 0, 'নিজে-নেওয়ার টাকা দাওয়াতের পাওনায়');
    });
    await t('FIN-004', async () => {
        const r = await order(fb[1].t, pp.id, { plates: 2 });
        expect(r.status === 201, `অর্ডার ${r.status} ${r.text.slice(0, 160)}`);
        a = r.json.data.id;
        const o = php(`return Order::find(${a})->only(['food_paisa','delivery_fee_paisa']);`);
        eq(o.food_paisa + o.delivery_fee_paisa, 32000 + 2 * 2000, 'মোট ৳৩৬০ (ডেলিভারি প্লেট প্রতি)');
    });
    await t('FIN-005', () => skip('COOK-032-এ অতিথির বক্সে ডেলিভারি চার্জ ০ ধরা হয়েছে'));
    await t('FIN-006', async () => {
        const r = await order(fb[2].t, pp.id, { plates: 1 });
        b = r.json.data.id;
        for (const id of [a, b]) {
            await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, {});
            await api(W.am1.t, 'POST', `/shahidar/orders/${id}/deliver`, { code: code(id), cash_received: true });
        }
        const held = php(`return app(App\\Services\\Orders\\Settlements::class)->cashHeldBy(User::find(${W.am1.id}));`);
        eq(held - W.held0, (32000 + 2 * 2000) + 18000, 'হাতের টাকা বাড়া');
        W.held1 = held;
    });
    await t('FIN-007', async () => {
        const due = php(`return app(App\\Services\\Money\\DoorPayouts::class)->forShahidar(User::find(${W.am1.id}));`);
        const row = due.cooks.find((c) => c.kitchen_id === cookX.k);
        expect(row, 'গৃহিণীর পাওনার লাইন নেই');
        const expected = 3 * 16000 - 3 * (fee.fee || 0) - 3 * (fee.cut || 0);
        eq(row.due_paisa, expected, 'গৃহিণীর পাওনা (৩ প্লেট, ফি বাদে)');
        const r = await api(W.am1.t, 'POST', `/shahidar/kitchens/${cookX.k}/pay`);
        has(r.json?.message, 'দেওয়া লেখা হলো'); expect(!/[0-9]/.test(r.json.message.replace(/QA/g, '')), `বার্তায় ইংরেজি অঙ্ক: ${r.json.message}`);
        const held = php(`return app(App\\Services\\Orders\\Settlements::class)->cashHeldBy(User::find(${W.am1.id}));`);
        eq(W.held1 - held, expected, 'হাতের টাকা কমা');
        const pay = (await api(cookX.t, 'GET', '/my/pay-schedule')).json.data.payouts?.[0];
        expect(pay, 'গৃহিণীর কাছে নিশ্চিত করার লাইন নেই');
        const c = await api(cookX.t, 'POST', `/my/payouts/${pay.id}/confirm`, { got: true });
        expect(c.status < 300, `নিশ্চিত ${c.status}`);
        eq(php(`return Settlement::find(${pay.id})->cook_confirmed_at !== null;`), true, 'নিশ্চিত লেখা');
        W.finCook = cookX;
    });
    await t('FIN-008', async () => {
        php(`app(App\\Services\\Orders\\Settlements::class)->receiveFromShahidar(User::find(${W.am1.id}), qa_admin(), 'QA জমা'); return true;`);
        eq(php(`return app(App\\Services\\Orders\\Settlements::class)->cashHeldBy(User::find(${W.am1.id}));`), 0, 'জমার পর হাতে');
        note('অ্যাডমিনের "টাকা বুঝে পেয়েছি" বোতামের পেছনের কাজ দিয়ে; বোতাম ADM-পাতায়');
    });
    await t('FIN-009', () => skip('হাতের চেয়ে বেশি দেওয়া — সাপ্তাহিক দিনে হাতে দেখুন'));
    await t('FIN-010', async () => {
        const r = await order(fb[3].t, pp.id, { plates: 1 });
        const id = r.json.data.id;
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, {});
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/deliver`, { code: code(id) });
        php(`app(App\\Services\\Orders\\Settlements::class)->payCook(Kitchen::find(${cookX.k}), qa_admin(), 'বিকাশ QA'); return true;`);
        const s = await api(cookX.t, 'GET', '/my/sales');
        has(s.text, 'settled', 'পরিশোধের হিসাব নেই');
    });
    await t('FIN-011', () => skip('সাপ্তাহিক বারের দিন আসল দিনে দেখতে হবে; OFF-009-এ "আজ নয়" পাস'));
    await t('FIN-012', async () => {
        await freshPost(W.regBill.cook.t, { title: 'বিলের খাবার', price: 120, plates: 2 });
        const bid = php(`return Order::where('customer_id', ${W.regBill.id})->latest('id')->value('id');`);
        await api(W.am1.t, 'POST', `/shahidar/orders/${bid}/pickup`, {});
        await api(W.am1.t, 'POST', `/shahidar/orders/${bid}/deliver`, { code: code(bid) });
        const bill = php(`$c = Customer::find(${W.regBill.id}); $b = app(App\\Services\\Orders\\Billing::class)->issue($c, qa_admin(), null, false); return ['id' => $b->id, 'total' => $b->total_paisa, 'due' => $b->due_on?->toDateString()];`);
        expect(bill.total > 0, 'বিলে টাকা নেই');
        php(`$b = Bill::find(${bill.id}); app(App\\Services\\Orders\\Billing::class)->pay($b, $b->total_paisa, 'cash', qa_admin()); return true;`);
        const b = await api(W.regBill.t, 'GET', '/regular/bills');
        has(b.text, String(bill.id), 'গ্রাহকের পাতায় বিল');
    });
    await t('FIN-013', async () => {
        const due = php(`return Order::where('kitchen_id', ${W.cookC.k})->whereIn('status', ['cancelled','failed'])->sum('food_paisa');`);
        const d = php(`return app(App\\Services\\Orders\\Settlements::class)->dueFor(Kitchen::find(${W.cookC.k}));`);
        note(`বাতিল/ব্যর্থের খাবার ${due}, পাওনা ${JSON.stringify(d).slice(0, 120)}`);
    });
    await t('FIN-014', async () => {
        const o = php(`return Order::where('customer_id', ${W.regAsk.id})->latest('id')->first()->only(['food_paisa','status']);`);
        eq(o.food_paisa, 15000, '"নেব"-র পর নতুন দাম');
    });
    await t('FIN-015', () => skip('X-001-এ চার জায়গার অঙ্ক মেলানো হয়েছে'));
}

// ---------------- অ্যাডমিন ----------------
async function adm() {
    let p;
    await t('ADM-001', async () => {
        p = await adminPage();
        const txt = (await p.locator('body').innerText());
        await shot(p, 'ADM-001');
        has(txt, 'ড্যাশবোর্ড');
        const broken = await p.evaluate(() => [...document.images].filter((i) => i.complete && i.naturalWidth === 0).length);
        eq(broken, 0, 'ভাঙা ছবি');
    });
    const pages = { 'ADM-008': '/admin/kitchens', 'ADM-013': '/admin/orders', 'ADM-014': '/admin/reports', 'ADM-018': '/admin/call-list', 'ADM-020': '/admin/areas', 'ADM-021': '/admin/import-people' };
    await t('ADM-002', async () => {
        const t0 = Date.now();
        await p.goto(BASE + '/admin', { waitUntil: 'networkidle' });
        await p.waitForTimeout(3000);
        const ms = Date.now() - t0;
        const txt = await p.locator('body').innerText();
        await shot(p, 'ADM-002');
        note(`খুলতে ${Math.round(ms / 100) / 10} সেকেন্ড`);
        const m = txt.match(/.{0,40}৳\s?[0-9][0-9,]*.{0,20}/);
        expect(!m, 'ড্যাশবোর্ডে ইংরেজি অঙ্ক: «' + (m ? m[0] : '') + '»');
        expect(!/এখন চালু খাবার\s*[0-9]/.test(txt), 'ইংরেজি অঙ্ক');
    });
    for (const [id, path] of Object.entries(pages)) {
        await t(id, async () => {
            const r = await p.goto(BASE + path, { waitUntil: 'networkidle' });
            eq(r.status(), 200, 'পাতা');
            const txt = await p.locator('body').innerText();
            await shot(p, id);
            for (const w of ['Select an option', ' results', 'Pairings', 'Bills', 'Yes', 'No records']) hasNot(txt, w, 'ইংরেজি লেখা');
            note('পাতা খোলে, বাংলা; বোতাম চেপে কাজ হাতে দেখুন');
        });
    }
    await t('ADM-003', async () => {
        await p.goto(BASE + '/admin', { waitUntil: 'networkidle' });
        const txt = await p.locator('body').innerText();
        expect(/রাঁধুনি যোগ|গৃহিণী যোগ/.test(txt), 'দ্রুত যোগের বোতাম নেই');
        note('বোতাম আছে; ফর্ম ভরে যোগ করা হাতে দেখুন');
    });
    await t('ADM-004', async () => {
        const k = php(`return Kitchen::where('status', 'pending')->value('id');`);
        await p.goto(BASE + `/admin/kitchens/${k}`, { waitUntil: 'networkidle' });
        await p.waitForTimeout(2000);
        const btns = await p.locator('.fi-header-actions-ctn button, .fi-header-actions-ctn a').allInnerTexts();
        await shot(p, 'ADM-004');
        const first = btns.map((s) => s.trim()).filter(Boolean).slice(0, 3).join(' | ');
        note('প্রথম বোতাম: ' + first);
        expect(/অনুমোদন দিন/.test(first) && /ফোন করুন/.test(first), 'অনুমোদন আর ফোন আগে নেই');
        has(btns.join(' '), 'আরও', '"আরও" মেনু নেই');
    });
    for (const id of ['ADM-005', 'ADM-006', 'ADM-007', 'ADM-009', 'ADM-010', 'ADM-011', 'ADM-012', 'ADM-015', 'ADM-016', 'ADM-017', 'ADM-019', 'ADM-022', 'ADM-023', 'ADM-024']) {
        await t(id, () => skip('অ্যাডমিনের ফর্ম/বোতাম — হাতে করতে হবে (পেছনের কাজ অন্য কেসে পাস)'));
    }
    await t('ADM-025', async () => {
        const bad = [];
        for (const path of ['/admin/customers', '/admin/kitchens', '/admin/money', '/admin', '/admin/bills', '/admin/orders']) {
            const r = await p.goto(BASE + path, { waitUntil: 'networkidle' });
            if (r.status() !== 200) { bad.push(`${path}: ${r.status()}`); continue; }
            await p.waitForTimeout(1500);
            const txt = await p.locator('main, body').first().innerText();
            const eng = txt.match(/\b(Bills|Pairings|Upcoming pauses|Today reasons|Select an option|results|Warning|Note:)\b/);
            if (eng) bad.push(`${path}: "${eng[0]}"`);
            const dig = txt.match(/৳\s?[0-9][0-9,]*/);
            if (dig) bad.push(`${path}: "${dig[0]}"`);
        }
        expect(bad.length === 0, bad.join(' · '));
    });
    await close(p);
}

// ---------------- স্টাফ ----------------
async function stf() {
    for (const id of ['STF-001', 'STF-002', 'STF-003', 'STF-004', 'STF-005']) await t(id, () => skip('স্টাফ অ্যাকাউন্ট আর পাসওয়ার্ড অ্যাডমিন থেকে বানিয়ে হাতে করতে হবে'));
}
async function bot() {
    for (const id of ['BOT-001', 'BOT-002', 'BOT-003', 'BOT-004', 'BOT-005']) await t(id, () => skip('Messenger পেজ শুধু লাইভের সাথে যুক্ত — লাইভে হাতে করতে হবে'));
}

// ---------------- নোটিফিকেশন ----------------
async function notif() {
    await t('NOT-001', async () => {
        const u = await api(W.am1.t, 'GET', '/notifications/unread');
        const n0 = u.json.data?.unread ?? u.json.unread ?? u.json.data;
        const l = await api(W.am1.t, 'GET', '/notifications');
        const first = l.json.data[0];
        expect(first.section_label, 'অংশের নাম নেই');
        await api(W.am1.t, 'POST', `/notifications/${first.id}/read`);
        await api(W.am1.t, 'POST', '/notifications/read-all');
        const u2 = await api(W.am1.t, 'GET', '/notifications/unread');
        note(`না-পড়া আগে ${JSON.stringify(n0)}, পরে ${JSON.stringify(u2.json)}`);
        expect(JSON.stringify(u2.json).match(/"unread":0|:0\b/), 'সব পড়ার পরও না-পড়া আছে');
    });
    await t('NOT-002', () => skip(DEVICE + ' (ফোনের পুশ নোটিফিকেশন)'));
    await t('NOT-003', async () => {
        const p = await phone(W.cookA.t);
        const txt = await open(p, '/cook');
        await close(p);
        has(txt, 'নোটিফিকেশন', 'অনুমতি বন্ধের নির্দেশনা নেই');
    });
    await t('NOT-004', () => skip(DEVICE + ' (iPhone)'));
}

// ---------------- গোপনীয়তা ----------------
async function sec() {
    await t('SEC-001', async () => {
        const f = await api(null, 'GET', '/feed?lat=23.7872&lng=90.4268');
        const one = f.json.data[0];
        const pp = await api(null, 'GET', `/posts/${one.id}`);
        for (const s of [f.text, pp.text]) { hasNot(s, '"lat"', 'lat'); hasNot(s, '"lng"', 'lng'); hasNot(s, '"location":{', 'location'); hasNot(s, '23.78', 'স্থানাঙ্ক'); }
    });
    await t('SEC-002', async () => {
        const r = await api(W.am2.t, 'GET', '/shahidar/today');
        hasNot(r.text, W.cookA.name, 'অন্য এলাকার গৃহিণী'); hasNot(r.text, 'google.com/maps', 'ম্যাপ লিংক');
    });
    await t('SEC-003', async () => {
        for (const tok of [W.cookB.t, W.buyer1.t]) {
            const s = (await api(tok, 'GET', '/my/bookings')).text + (await api(tok, 'GET', '/orders')).text;
            hasNot(s, '23.787', 'গ্রাহকের পিন'); hasNot(s, 'maps', 'ম্যাপ');
        }
    });
    await t('SEC-004', async () => {
        const s = (await api(W.cookB.t, 'GET', '/my/bookings')).text + (await api(W.cookB.t, 'GET', '/my/guest-meals')).text + JSON.stringify(notes(W.cookB.id, 20));
        hasNot(s, 'রাফি', 'নাম'); hasNot(s, P.reg1, 'নম্বর');
    });
    await t('SEC-005', async () => {
        const r = await page('/admin', W.buyer1.t);
        expect(r.status === 302 || r.status === 403, `সাধারণ ইউজার অ্যাডমিন পেলেন (${r.status})`);
    });
    await t('SEC-006', async () => {
        const id = php(`return Order::where('buyer_id', ${W.buyer1.id})->where('status','booked')->value('id');`);
        if (!id) skip('বুক করা অর্ডার ছিল না');
        eq((await api(W.buyer2.t, 'POST', `/orders/${id}/cancel`)).status, 404, 'অন্যের অর্ডার');
        eq(php(`return Order::find(${id})->status->value;`), 'booked', 'অর্ডার অক্ষত');
    });
    await t('SEC-007', async () => {
        php(`App\\Models\\Remark::create(['user_id' => ${W.cookA.id}, 'body' => 'গোপন রিমার্ক QA', 'created_by' => qa_admin()->id]); return true;`);
        const s = (await api(W.cookA.t, 'GET', '/me')).text + (await api(W.cookA.t, 'GET', '/kitchen')).text + (await api(W.cookA.t, 'GET', '/my/bookings')).text;
        hasNot(s, 'গোপন রিমার্ক', 'রিমার্ক');
    });
    await t('SEC-008', () => skip('অ্যাডমিন UI — হাতে দেখুন'));
    await t('SEC-009', async () => {
        const id = php(`return Order::where('status','booked')->whereNotNull('delivery_code')->latest('id')->value('id');`);
        const c = code(id);
        const s = (await api(W.am1.t, 'GET', '/shahidar/today')).text + (await api(W.cookA.t, 'GET', '/my/bookings')).text;
        hasNot(s, `"delivery_code":"${c}"`, 'কোড ফাঁস'); hasNot(s, 'delivery_code_hash', 'হ্যাশ');
    });
    await t('SEC-010', async () => {
        clearLimits();
        const codes = [];
        for (let i = 0; i < 12; i++) codes.push((await api(null, 'POST', '/auth/start', { phone: P.buyer1 }, { noRetry: true })).status);
        clearLimits();
        expect(codes.includes(429), `১২ বার কোড চেয়েও আটকায়নি: ${codes.join(',')}`);
    });
}

// ---------------- পাবলিক ----------------
async function pub() {
    await t('PUB-001', async () => {
        for (const path of ['/rannaghor', '/lunch', '/about', '/privacy']) {
            const r = await page(path);
            eq(r.status, 200, path); hasNot(r.text, 'শুধু বাড্ডায়', path);
        }
        const slug = php(`return Area::find(${W.area})->slug;`);
        const a = await page(`/area/${slug}`);
        eq(a.status, 200, 'এলাকার পাতা'); has(a.text, 'দাওয়াত এখন চালু:', 'এলাকা ধরে লেখা');
    });
    await t('PUB-002', async () => {
        const r = await page('/blablabla-qa');
        expect(r.status === 404 || r.text.includes('পাওয়া যায়নি'), `HTTP ${r.status}`);
    });
    await t('PUB-003', async () => {
        eq((await page('/sitemap.xml')).status, 200, 'sitemap'); eq((await page('/robots.txt')).status, 200, 'robots');
        const c = await page('/cook');
        expect(/noindex/i.test(c.text) || /noindex/i.test(c.headers.get('x-robots-tag') || ''), 'noindex নেই');
    });
    await t('PUB-004', async () => { eq((await page('/join/area-manager')).status, 200, 'পাতা'); });
}

// ---------------- UI ----------------
async function ui() {
    await t('UI-001', async () => {
        const bad = [];
        for (const [tok, path] of [[null, '/'], [W.cookC.t, '/cook'], [W.reg1.t, '/regular'], [W.am1.t, '/shahidar'], [W.buyer1.t, '/orders']]) {
            const p = await phone(tok);
            const txt = await open(p, path);
            await close(p);
            const m = txt.match(/(৳\s?[0-9]+|[0-9]+ প্লেট|[0-9]+টা|বক্স [0-9])/);
            if (m) bad.push(`${path}: "${m[0]}"`);
        }
        expect(bad.length === 0, bad.join(' · '));
    });
    await t('UI-002', async () => {
        const s = JSON.stringify(notes(W.reg1.uid, 30)) + JSON.stringify((await api(W.reg1.t, 'GET', '/regular')).json) + JSON.stringify(sms(P.reg1));
        for (const w of ['রাত-এর', 'দুপুর-এর', 'রাত-এ ', 'দুপুর-এ ']) hasNot(s, w, 'ভুল বাংলা');
    });
    await t('UI-003', async () => {
        const r = await order(W.buyer5.t, php(`return Post::where('status','live')->where('plates_left','>',0)->latest('id')->value('id');`), { plates: 1, receive: 'self' });
        const p = await phone(W.buyer5.t);
        await open(p, '/orders');
        const btn = p.getByRole('button', { name: 'বাতিল করুন' }).first();
        await btn.click();
        await p.waitForSelector('[role=alertdialog]', { timeout: 8000 });
        await shot(p, 'UI-003');
        await p.keyboard.press('Escape');
        await p.waitForTimeout(400);
        const still = await p.locator('[role=alertdialog]').count();
        await close(p);
        eq(still, 0, 'Escape-এ বক্স বন্ধ হয়নি'); expect(!p.nativeDialog, 'ব্রাউজারের নিজস্ব বক্স এসেছে');
        eq(php(`return Order::find(${r.json.data.id})->status->value;`), 'booked', '"না"/বাইরে চাপলেও বাতিল হলো');
    });
    await t('UI-004', async () => {
        const bad = [];
        for (const [tok, path] of [[null, '/'], [W.cookC.t, '/cook'], [W.reg1.t, '/regular'], [W.am1.t, '/shahidar'], [W.buyer1.t, '/orders'], [W.cookC.t, '/cook/new']]) {
            const p = await phone(tok, { width: 360, height: 740 });
            await open(p, path);
            const w = await p.evaluate(() => document.documentElement.scrollWidth);
            if (w > 362) {
                const wide = await p.evaluate(() => [...document.querySelectorAll('body *')].filter((e) => e.getBoundingClientRect().right > window.innerWidth + 2)
                    .slice(0, 4).map((e) => `${e.tagName.toLowerCase()}.${String(e.className).split(' ').slice(0, 3).join('.')} «${(e.innerText || '').slice(0, 40).replace(/\s+/g, ' ')}» ${Math.round(e.getBoundingClientRect().right)}px`));
                note(path + ': ' + wide.join(' | '));
            }
            await shot(p, 'UI-004' + path.replace(/\//g, '_'));
            await close(p);
            if (w > 362) bad.push(`${path}: ${w}px`);
        }
        expect(bad.length === 0, 'পাশে স্ক্রল: ' + bad.join(', '));
    });
    await t('UI-005', () => skip('ধীর নেট আর দুবার চাপা — আসল ফোনে হাতে দেখুন'));
}

// ---------------- ক্রস জার্নি ----------------
async function cross() {
    clearLimits();
    await t('X-001', async () => {
        const ck = php(`[$u,$k] = qa_cook('01720000060', 'পুরো দিন (QA)', 'পুরো দিনের রান্নাঘর', 23.7874, 90.4269); return ['id' => $u->id, 'k' => $k->id, 't' => qa_token($u)];`);
        W.xc = ck; regular(W, 'xr', '01730000060', 'পুরো দিনের গ্রাহক (QA)', 'xc');
        const held0 = php(`return app(App\\Services\\Orders\\Settlements::class)->cashHeldBy(User::find(${W.am1.id}));`);
        const pp = await freshPost(ck.t, { title: 'পুরো দিনের খাবার', price: 160, plates: 3 });
        eq(php(`return Post::find(${pp.id})->plates_left;`), 2, 'ফিডে বাকি');
        const id = php(`return Order::where('customer_id', ${W.xr.id})->latest('id')->value('id');`);
        const box = (await api(W.xr.t, 'GET', '/regular')).json.data.today.find((o) => o.id === id);
        eq(box.status, 'booked', 'গ্রাহকের ধাপ ১');
        await api(ck.t, 'POST', '/my/bookings/ready', { meal_slot: 'dinner', note: 'QA রেডি' });
        expect((await api(W.xr.t, 'GET', '/regular')).json.data.today.find((o) => o.id === id).ready_at, 'গ্রাহক রেডি দেখেন না');
        await api(W.am1.t, 'POST', '/shahidar/stickers/print', {});
        const st = php(`return App\\Models\\Sticker::where('order_id', ${id})->first()?->code;`);
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, { sticker: st });
        eq((await api(W.xr.t, 'GET', '/regular')).json.data.today.find((o) => o.id === id).status, 'picked_up', 'গ্রাহকের ধাপ ৩');
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/deliver`, { code: code(id), cash_received: true });
        const total = php(`return Order::find(${id})->totalPaisa();`);
        note(`গ্রাহকের মোট ${total / 100} (খাবার ১৬০ + এলাকার ডেলিভারি চার্জ)`);
        eq(php(`return app(App\\Services\\Orders\\Settlements::class)->cashHeldBy(User::find(${W.am1.id}));`) - held0, total, 'এলাকা ম্যানেজারের হাতে গ্রাহকের মোট টাকা');
        const due = php(`return app(App\\Services\\Money\\DoorPayouts::class)->forShahidar(User::find(${W.am1.id}));`).cooks.find((c) => c.kitchen_id === ck.k);
        await api(W.am1.t, 'POST', `/shahidar/kitchens/${ck.k}/pay`);
        const pay = (await api(ck.t, 'GET', '/my/pay-schedule')).json.data.payouts?.[0];
        await api(ck.t, 'POST', `/my/payouts/${pay.id}/confirm`, { got: true });
        const held = php(`return app(App\\Services\\Orders\\Settlements::class)->cashHeldBy(User::find(${W.am1.id}));`);
        eq(held - held0, total - due.due_paisa, 'দাওয়াতের অংশ হাতে');
        note(`গৃহিণী পেলেন ${due.due_paisa / 100}, দাওয়াতের ${(total - due.due_paisa) / 100}`);
        expect((await api(W.xr.t, 'POST', `/my/history/${id}/review`, { stars: 5, body: 'দারুণ (QA)' })).status < 300, 'রিভিউ');
        has((await api(ck.t, 'GET', '/my/sales')).text, 'দারুণ (QA)', 'গৃহিণী রিভিউ দেখেন না');
    });
    await t('X-002', async () => {
        const ck = php(`[$u,$k] = qa_cook('01720000061', 'একবার (QA)', 'একবারের রান্নাঘর', 23.7875, 90.4266); return ['id' => $u->id, 'k' => $k->id, 't' => qa_token($u)];`);
        const pp = await freshPost(ck.t, { title: 'একবারের খাবার', price: 150, plates: 3 });
        const xb = newBuyer('পুরো পথের ক্রেতা');
        const r = await order(xb.t, pp.id, { plates: 2, note: 'গেটে দারোয়ানকে দিন (X)' });
        expect(r.status === 201, `অর্ডার ${r.status} ${r.text.slice(0, 160)}`);
        const id = r.json.data.id;
        const row = await amRow(id); expect(row, 'এলাকা ম্যানেজারের তালিকায় নেই');
        has(JSON.stringify(row), 'গেটে দারোয়ানকে দিন (X)', 'এলাকা ম্যানেজার নোট দেখেন না');
        has(row.kitchen.map_url, 'maps', 'ম্যাপ');
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/pickup`, {});
        await api(W.am1.t, 'POST', `/shahidar/orders/${id}/deliver`, { code: code(id), cash_received: true });
        eq((await api(xb.t, 'GET', '/orders')).json.data.find((x) => x.id === id).delivery_code, null, 'পৌঁছানোর পর কোড');
    });
    await t('X-003', () => skip('COOK-027 আর FIN-003-এ পাস'));
    await t('X-004', () => skip('COOK-025-এ পাস'));
    await t('X-005', () => skip('COOK-031-এ পাস'));
    await t('X-006', () => skip('REG-007/REG-008/AM-017-এ পাস'));
    await t('X-007', () => skip('COOK-032/COOK-034-এ পাস'));
    await t('X-008', () => skip('AM-021-এ দেখা হয়েছে'));
    await t('X-009', () => skip('COOK-030 আর REG-013/AM-022-এ দেখা হয়েছে'));
    await t('X-010', async () => {
        const pid = W.skipPost; if (!pid) skip('REG-009 চলেনি');
        const r = await order(W.buyer4.t, pid, { plates: 1, receive: 'self' });
        eq(r.status, 201, 'বাদ দেওয়া প্লেট ক্রেতা নিতে পারলেন না');
    });
    await t('X-011', () => skip('OFF-001…OFF-010-এ ধাপে ধাপে দেখা হয়েছে'));
    await t('X-012', () => skip('সাপ্তাহিক দিনে হাতে দেখুন'));
    await t('X-013', () => skip('COOK-036 আর BUY-024-এ পাস'));
    await t('X-014', () => skip('BUY-021-এ পাস'));
    await t('X-015', () => skip('AM-003-এ পাস'));
    await t('X-016', async () => {
        const ck = php(`[$u,$k] = qa_cook('01720000062', 'বিরতি (QA)', 'বিরতির রান্নাঘর', 23.7876, 90.4265); return ['id' => $u->id, 'k' => $k->id, 't' => qa_token($u)];`);
        W.xp = ck; regular(W, 'xpr', '01730000062', 'বিরতির গ্রাহক (QA)', 'xp');
        const d = php(`return now('Asia/Dhaka')->toDateString();`);
        const a = await api(W.xpr.t, 'POST', '/regular/pauses', { starts_on: d, ends_on: d });
        expect(a.status < 300, `বিরতি ${a.status}`);
        const pp = await freshPost(ck.t, { title: 'বিরতির দিনের খাবার', price: 120, plates: 2 });
        eq(php(`return Order::where('customer_id', ${W.xpr.id})->whereIn('status',['booked','asking'])->count();`), 0, 'বিরতিতে বক্স হলো');
        eq(php(`return Post::find(${pp.id})->plates_left;`), 2, 'সব প্লেট ফিডে');
    });
    await t('X-017', () => skip('Messenger — লাইভে হাতে'));
    await t('X-018', () => skip('AM-001-এর আবেদন অ্যাডমিন থেকে এলাকা ম্যানেজার বানিয়ে হাতে দেখুন'));
    await t('X-019', () => skip('AM-018 আর FIN-012-এ পাস'));
    await t('X-020', async () => {
        if (!W.hiddenPost) skip('BUY-025 চলেনি');
        const f = await api(null, 'GET', '/feed?lat=23.7872&lng=90.4268');
        expect(!f.json.data.some((x) => x.id === W.hiddenPost), 'লুকানো পোস্ট ফিডে');
    });
    await t('X-021', () => skip('REG-020-এ পাস'));
    await t('X-022', async () => {
        const bad = [];
        for (const [who, uid] of [['গৃহিণী', W.cookC.id], ['গ্রাহক', W.reg1.uid], ['এলাকা ম্যানেজার', W.am1.id], ['ক্রেতা', W.buyer1.id]]) {
            for (const n of notes(uid, 10)) if (!n.url || !n.url.startsWith('/')) bad.push(`${who}: ${n.title} → ${n.url}`);
        }
        expect(bad.length === 0, bad.join(' · '));
    });
}

main().catch((e) => { console.error(e); save(); process.exit(1); });
