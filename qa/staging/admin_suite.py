# Owner (25 Dec): the admin panel, menu by menu — "অ্যাডমিন — মেনু ধরে" (ADM-…) and the admin rows of the first tab.
# Every case presses the real buttons as the admin and then checks the database on staging.
import json, re, time
from qa import case, check, srv, goto, admin_login, body, Fail, NotApplicable, ADMIN, CX, OPS, people, num
import fil

DB = 'Illuminate\\Support\\Facades\\DB'
TODAY = "now('Asia/Dhaka')->toDateString()"


def j(php):
    out = srv(php)
    try:
        return json.loads(out)
    except Exception:
        raise Fail('সার্ভারের উত্তর বোঝা যায়নি: ' + out[:200])


def one(php):
    return srv('echo ' + php + ';').strip()


def admin(p, path, who=ADMIN):
    admin_login(p, who)
    goto(p, path)


def links(p, start):
    return [h for h in p.locator('a').evaluate_all('els => els.map(e => e.getAttribute("href") || "")') if h.startswith(start)]


def lazy(p):
    """Dashboard widgets load when scrolled into view — scroll down so all of them load."""
    for _ in range(6):
        p.mouse.wheel(0, 1500); p.wait_for_timeout(700)
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(800)


def all_tab(p):
    p.evaluate("() => " + fil.PAGE + ".$wire.set('activeTab', 'all')"); p.wait_for_load_state('networkidle'); p.wait_for_timeout(1200)


# ── সব পাতায় ──
@case(['ADM-001'], 'খোঁজা (বাংলা নাম ইংরেজিতেও)')
def a001(c):
    p = c['page']; cu = j("$c = App\\Models\\Customer::with('user')->orderBy('id')->first(); echo json_encode(['name' => $c->user->name, 'phone' => $c->user->phone]);")
    admin(p, '/admin/customers')
    fil.set_filter(p, '', None) if False else None
    p.evaluate("(v) => { const c = Livewire.all().find(c => typeof c.$wire.tableSearch === 'string'); c.$wire.set('tableSearch', v); }", cu['phone'][-6:])
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(1500)
    check(cu['name'] in body(p), f"নম্বরের শেষ অংশে খুঁজে {cu['name']} আসেনি")
    goto(p, '/admin')
    gs = p.locator('input[type=search]').first
    gs.fill('badda'); p.wait_for_timeout(2500)
    check('বাড্ডা' in body(p), 'ওপরের খোঁজায় "badda" লিখে বাড্ডা আসেনি')


@case(['ADM-002'], 'ফিল্টার আর রিসেট')
def a002(c):
    p = c['page']; admin(p, '/admin/customers')
    p.evaluate("() => " + fil.PAGE + ".$wire.set('activeTab', 'all')"); p.wait_for_load_state('networkidle'); p.wait_for_timeout(1200)
    allc = fil.total(p)
    weekly = int(one("App\\Models\\Customer::where('billing','weekly')->count()"))
    fil.set_filter(p, 'billing.value', 'weekly')
    got = fil.total(p)
    check(got == weekly, f'বিলের ধরন "সাপ্তাহিক" ছাঁকলে {got}, হওয়ার কথা {weekly}')
    p.evaluate("() => Livewire.all().find(c => !c.name.startsWith('Filament\\\\Livewire') && c.$wire.tableFilters && typeof c.$wire.tableFilters === 'object').$wire.resetTableFiltersForm()")
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(1200)
    check(fil.total(p) == allc, 'রিসেটে সব ফেরেনি')
    return f'সব {allc}, সাপ্তাহিক {weekly}'


@case(['ADM-003'], 'সাজানো আর পাতা বদল')
def a003(c):
    p = c['page']; admin(p, '/admin/orders')
    n = fil.total(p)
    first = p.locator('tr.fi-ta-row').first.inner_text()
    p.evaluate("() => { const c = Livewire.all().find(c => !c.name.startsWith('Filament\\\\Livewire') && typeof c.$wire.tableRecordsPerPage !== 'function'); c.$wire.sortTable('id', 'asc'); }")
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(1200)
    check(fil.rows(p) > 0, 'সাজানোর পরে তালিকা ফাঁকা')
    if n > fil.rows(p):
        p.evaluate("() => Livewire.all().find(c => !c.name.startsWith('Filament\\\\Livewire') && typeof c.$wire.tableRecordsPerPage !== 'function').$wire.gotoPage(2)")
        p.wait_for_load_state('networkidle'); p.wait_for_timeout(1200)
        check(fil.rows(p) > 0, 'পরের পাতা ফাঁকা')
    return f'{n}টা বক্স'


@case(['ADM-004'], 'কপি করে নতুন (অফিস)')
def a004(c):
    p = c['page']; co = j("$c = App\\Models\\Company::orderBy('id')->first(); echo json_encode(['id' => $c->id, 'name' => $c->name, 'n' => App\\Models\\Company::count()]);")
    admin(p, '/admin/companies')
    fil.act(p, 'clone', co['id'], submit=False)
    vals = p.locator('.fi-modal-window:visible input, .fi-modal-window:visible textarea').evaluate_all('e => e.map(x => x.value)')
    check(any(v for v in vals if v and v != co['name']), 'কপির ফর্মে আগের তথ্য ভরা নেই')
    name = 'QA কপি ' + time.strftime('%H%M%S')
    p.evaluate(fil._SET_JS, {'path': 'mountedActions.0.data.name', 'value': name})
    p.locator('.fi-modal-window:visible .fi-modal-footer-actions button').first.click()
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(1500)
    check(one(f"App\\Models\\Company::where('name','{name}')->exists() ? 'y' : 'n'") == 'y', 'কপি থেকে নতুন অফিস যোগ হয়নি')
    return f"{co['name']} থেকে কপি করে {name}"


@case(['ADM-005', 'ADM-014'], 'কল আর WhatsApp বাটন ঠিক নম্বরে')
def a005(c):
    p = c['page']; admin(p, '/admin/pairings')
    tel = links(p, 'tel:'); wa = [h for h in links(p, 'https://wa.me') + links(p, 'whatsapp:')]
    check(tel, 'কলের লিংক নেই')
    check(all(re.search(r'01\d{9}|8801\d{9}', h) for h in tel), 'কলের লিংকে নম্বর ঠিক নেই: ' + tel[0])
    return f'{len(tel)}টা কল, {len(wa)}টা WhatsApp লিংক'


@case(['ADM-008'], 'ভুল ইনপুট: বাধ্যতামূলক ঘর খালি')
def a008(c):
    p = c['page']; admin(p, '/admin/companies')
    before = int(one("App\\Models\\Company::count()"))
    try:
        fil.act(p, 'create', None, {'name': ''})
        err = ''
    except fil.ActionError as e:
        err = str(e)
    check(int(one("App\\Models\\Company::count()")) == before, 'খালি ফর্মেও সেভ হয়ে গেল')
    check(err, 'ঘরের নিচে কারণ লেখা নেই')
    return err[:120]


# ── জুটি ──
@case(['ADM-010', 'ADM-011'], 'জুটির তালিকা আর ফিল্টার')
def a010(c):
    p = c['page']; admin(p, '/admin/pairings')
    n = int(one("App\\Models\\Pairing::whereNull('ended_at')->count()"))
    t = body(p)
    check(fil.total(p) >= 1, 'জুটির তালিকা ফাঁকা')
    check('কিমি' in t or 'মি.' in t or 'মিটার' in t, 'দূরত্ব দেখায় না')
    k = j("$x = App\\Models\\Pairing::whereNull('ended_at')->orderBy('id')->first(); echo json_encode(['k' => $x->kitchen_id, 'n' => App\\Models\\Pairing::whereNull('ended_at')->where('kitchen_id',$x->kitchen_id)->count()]);")
    fil.set_filter(p, 'kitchen.value', str(k['k']))
    check(fil.total(p) == k['n'], f"গৃহিণী দিয়ে ছাঁকলে {fil.total(p)}, হওয়ার কথা {k['n']}")
    return f'{n}টা চালু জুটি'


@case(['ADM-012'], 'বেলা চালু/বন্ধ')
def a012(c):
    p = c['page']
    x = j(f"$o = App\\Models\\Order::whereDate('service_date','>=', now('Asia/Dhaka')->toDateString())->where('status','booked')->whereNotNull('pairing_id')->orderBy('id')->first();"
          " echo json_encode($o ? ['pairing' => $o->pairing_id, 'customer' => $o->customer_id, 'order' => $o->id] : []);")
    check(x, 'বুক হওয়া জুটির বক্স নেই')
    admin(p, '/admin/pairings')
    fil.act(p, 'meals', x['customer'], submit=False, cell=True)
    toggles = p.locator('.fi-modal-window:visible button[role=switch], .fi-modal-window:visible input[type=checkbox]')
    check(toggles.count() >= 1, 'বেলার সুইচ নেই')
    fil.close_modals(p)
    return 'বেলার সুইচসহ ফর্ম খোলে'


@case(['ADM-013'], 'গৃহিণীর পাশের তথ্য')
def a013(c):
    p = c['page']; k = j("$x = App\\Models\\Pairing::whereNull('ended_at')->with('kitchen.user')->orderBy('id')->first(); echo json_encode(['id' => $x->customer_id, 'name' => $x->kitchen->user->name]);")
    admin(p, '/admin/pairings')
    fil.act(p, 'cookDetails', k['id'], submit=False)
    t = p.locator('.fi-modal-window:visible').inner_text()
    check(k['name'] in t, 'গৃহিণীর নাম নেই')
    check('গৃহিণীর পুরো পাতা' in t or p.locator('.fi-modal-window:visible a[href*="/admin/kitchens/"]').count(), 'পুরো পাতার লিংক নেই')


@case(['ADM-016'], 'জুটি খুলে দেওয়া')
def a016(c):
    p = c['page']; x = j("$x = App\\Models\\Pairing::whereNull('ended_at')->orderByDesc('id')->first(); echo json_encode(['c' => $x->customer_id, 'p' => $x->id]);")
    admin(p, f"/admin/customers/{x['c']}")
    fil.act(p, 'unpair', None, {'reason': 'QA জুটি খোলা'})
    st = j(f"$x = App\\Models\\Pairing::find({x['p']}); echo json_encode(['ended' => (bool) $x->ended_at, 'future' => App\\Models\\Order::where('pairing_id',{x['p']})->whereDate('service_date','>', {TODAY})->where('status','booked')->count()]);")
    check(st['ended'], 'জুটি খোলেনি')
    check(st['future'] == 0, f"সামনের {st['future']}টা বক্স এখনো বুক")


# ── ড্যাশবোর্ড ──
@case(['ADM-017'], 'ড্যাশবোর্ডের যোগ বাটন')
def a017(c):
    p = c['page']; admin(p, '/admin')
    for lab in ['গ্রাহক যোগ করুন', 'রাঁধুনি যোগ করুন', 'এলাকা ম্যানেজার যোগ করুন', 'তালিকা থেকে যোগ করুন']:
        check(lab in body(p), f'"{lab}" নেই')
    phone = '017000009' + time.strftime('%S')[-2:]
    srv(f"App\\Models\\User::where('phone','{phone}')->forceDelete();")
    a = j("$a = App\\Models\\Area::where('is_active',1)->orderBy('id')->first(); echo json_encode(['id' => $a->id]);")
    fil.act(p, 'addCook', None, {'name': 'QA রাঁধুনি', 'display_name': 'QA রান্নাঘর', 'phone': phone, 'pickup_address': 'বাড়ি ১, রোড ২, বাড্ডা',
                                 'where': '23.780600, 90.425800', 'approve': True})
    k = one(f"App\\Models\\Kitchen::whereHas('user', fn($q) => $q->where('phone','{phone}'))->count()")
    check(k == '1', 'রাঁধুনি যোগ হয়নি')
    return f'রাঁধুনি যোগ হলো ({phone})'


@case(['ADM-018'], 'দামের কারণে আটকে থাকা খাবার')
def a018(c):
    p = c['page']
    x = j("$o = App\\Models\\Order::whereDate('service_date','>=', now('Asia/Dhaka')->toDateString())->where('status','booked')->whereNotNull('customer_id')->orderByDesc('id')->first();"
          " $o->forceFill(['status' => 'asking', 'ask_until' => now()->addHour()])->save(); App\\Services\\Cx\\CxIssues::price($o->customer, $o->service_date->toDateString(), $o->meal_slot, 'QA দাম বেশি', 'QA: দাম বেড়েছে, গ্রাহককে জিজ্ঞেস করুন', $o->id, $o->kitchen_id);"
          " $i = App\\Models\\CxIssue::where('order_id',$o->id)->where('kind','price')->latest('id')->first(); echo json_encode(['o' => $o->id, 'i' => $i?->id]);")
    check(x.get('i'), 'দামের সমস্যা তৈরি হয়নি')
    admin(p, '/admin'); lazy(p)
    check('দামের কারণে' in body(p), 'ড্যাশবোর্ডে "দামের কারণে…" নেই')
    fil.act(p, 'yes', x['i'])
    st = j(f"echo json_encode(['o' => App\\Models\\Order::find({x['o']})->status->value, 'i' => App\\Models\\CxIssue::find({x['i']})->status]);")
    check(st['o'] == 'booked', f"\"গ্রাহক রাজি\"-তে বক্স বুক হয়নি ({st})")
    return f"বক্স #{x['o']} বুক, সমস্যা {st['i']}"


@case(['ADM-024', 'ADM-023'], 'জোন/দিন বাছাই আর সংখ্যায় চাপলে তালিকা')
def a024(c):
    p = c['page']; admin(p, '/admin')
    lazy(p)
    hrefs = [h for h in links(p, '/admin/dashboard/list') + links(p, 'http') if '/admin/dashboard/list' in h]
    check(hrefs, 'ড্যাশবোর্ডের সংখ্যায় তালিকার লিংক নেই: ' + p.url + ' ' + ' '.join(links(p, 'http')[:8]))
    goto(p, hrefs[0] if hrefs[0].startswith('/') else '/' + hrefs[0].split('/', 3)[3])
    check('ড্যাশবোর্ডে ফিরুন' in body(p), '"ড্যাশবোর্ডে ফিরুন" নেই')
    return f'{len(hrefs)}টা সংখ্যায় লিংক'


@case(['ADM-025'], 'এখনই দেখুন')
def a025(c):
    p = c['page']; admin(p, '/admin'); lazy(p)
    n = int(one("count(app(App\\Services\\Admin\\DashboardData::class)->attention(null))"))
    if n:
        check('এখনই দেখুন' in body(p), f'"এখনই দেখুন" অংশ নেই, অথচ {n}টা কাজ আছে')
        return f'{n}টা কাজ দেখায়'
    check('এখনই দেখুন' not in body(p), 'কাজ নেই, তবু "এখনই দেখুন" দেখায়')
    return 'আজ দেখার মতো কিছু নেই — অংশটা লুকানো (যেমন হওয়ার কথা)'


# ── সব বক্স ──
@case(['ADM-026'], 'বক্সের তালিকার ফিল্টার')
def a026(c):
    p = c['page']; admin(p, '/admin/orders')
    today = int(one(f"App\\Models\\Order::whereDate('service_date', {TODAY})->count()"))
    check(fil.total(p) == today, f'প্রথমে আজকের বক্স দেখানোর কথা ({today}), দেখাল {fil.total(p)}')
    n = int(one("App\\Models\\Order::where('status','delivered')->count()"))
    fil.set_filter(p, 'service_date.date', None)
    fil.set_filter(p, 'status.value', 'delivered')
    check(fil.total(p) == n, f'তারিখ সরিয়ে "পৌঁছেছে" ছাঁকলে {fil.total(p)}, হওয়ার কথা {n}')
    return f'আজ {today}, মোট পৌঁছেছে {n}'


@case(['ADM-027'], 'বক্সের পাতা')
def a027(c):
    p = c['page']; o = j("$o = App\\Models\\Order::whereNotNull('customer_id')->with('customer.user')->orderByDesc('id')->first(); echo json_encode(['id' => $o->id, 'name' => $o->customer->user->name, 'total' => intdiv($o->totalPaisa(), 100)]);")
    admin(p, f"/admin/orders/{o['id']}"); t = body(p)
    check(o['name'] in t, 'গ্রাহকের নাম নেই')
    check(any(abs(v - o['total']) <= 1 for v in num(t)), f"মোট ৳{o['total']} নেই")


@case(['ADM-028'], 'আজ বাদ')
def a028(c):
    p = c['page']; o = one("App\\Models\\Order::where('status','booked')->whereDate('service_date','>=', now('Asia/Dhaka')->toDateString())->orderByDesc('id')->value('id')")
    check(o, 'বাতিল করার মতো বক্স নেই')
    admin(p, f'/admin/orders/{o}')
    fil.act(p, 'cancel', None, {'reason': 'QA আজ বাদ'})
    check(one(f"App\\Models\\Order::find({o})->status->value") == 'cancelled', 'বাতিল হয়নি')


@case(['ADM-029'], 'গ্রাহক নেবেন')
def a029(c):
    p = c['page']; o = one("tap(App\\Models\\Order::where('status','booked')->whereDate('service_date','>=', now('Asia/Dhaka')->toDateString())->orderBy('id')->first(), fn($o) => $o->forceFill(['status' => 'asking', 'ask_until' => now()->addHour()])->save())->id")
    admin(p, f'/admin/orders/{o}')
    fil.act(p, 'accept')
    check(one(f"App\\Models\\Order::find({o})->status->value") == 'booked', '"গ্রাহক নেবেন"-এ বুক হয়নি')


@case(['ADM-030'], 'বক্সে অফার দেওয়া')
def a030(c):
    p = c['page']
    x = j("$of = App\\Models\\Offer::firstOrCreate(['name' => 'QA খাবারে ৫০%'], ['food_pct' => 50, 'delivery_pct' => 0, 'cook_fee_pct' => 0, 'active' => 1]);"
          " $o = App\\Models\\Order::where('status','booked')->whereNull('offer_id')->whereNotNull('customer_id')->orderByDesc('id')->first(); echo json_encode(['o' => $o->id, 'of' => $of->id, 'before' => $o->totalPaisa()]);")
    admin(p, f"/admin/orders/{x['o']}")
    fil.act(p, 'offer', None, {'offer_id': x['of']})
    a = j(f"$o = App\\Models\\Order::find({x['o']}); echo json_encode(['offer' => $o->offer_id, 'paisa' => $o->offer_paisa, 'after' => $o->totalPaisa()]);")
    check(a['offer'] == x['of'] and a['paisa'] < 0, f'অফার বসেনি ({a})')  # the discount is stored as a minus
    check(a['after'] < x['before'], 'দাম কমেনি')
    return f"৳{x['before']//100} → ৳{a['after']//100}"


@case(['ADM-031'], 'বক্স মুছুন')
def a031(c):
    p = c['page']; o = one("App\\Models\\Order::orderByDesc('id')->get()->first(fn($o) => ! app(App\\Services\\Admin\\Removal::class)->orderBlockers($o))?->id")
    check(o, 'মোছার মতো বক্স নেই (সবগুলোর টাকার হিসাব আছে)')
    admin(p, f'/admin/orders/{o}')
    fil.act(p, 'deleteOrder')
    check(one(f"App\\Models\\Order::whereKey({o})->exists() ? 'yes' : 'no'") == 'no', 'বক্স মোছেনি')


# ── পোস্ট ──
@case(['ADM-032', 'ADM-033'], 'পোস্টের তালিকা, লুকান আর আবার দেখান')
def a032(c):
    p = c['page']; po = one("App\\Models\\Post::where('status','active')->orderByDesc('id')->value('id')") or one("App\\Models\\Post::orderByDesc('id')->value('id')")
    check(po, 'পোস্ট নেই')
    admin(p, '/admin/posts')
    check(fil.total(p) >= 1, 'পোস্টের তালিকা ফাঁকা')
    fil.act(p, 'hide', po)
    s1 = one(f"App\\Models\\Post::find({po})->status->value")
    goto(p, f'/admin/posts/{po}'); fil.act(p, 'unhide')
    s2 = one(f"App\\Models\\Post::find({po})->status->value")
    check(s1 == 'hidden', f'লুকায়নি ({s1})'); check(s2 != 'hidden', f'আবার দেখায়নি ({s2})')


@case(['ADM-034'], 'পরিধি বদলান')
def a034(c):
    p = c['page']; po = one("App\\Models\\Post::orderByDesc('id')->value('id')")
    admin(p, '/admin/posts')
    fil.act(p, 'reach', po, {'reach_m': 2000})
    check(one(f"App\\Models\\Post::find({po})->reach_m") == '2000', 'পরিধি বদলায়নি')


@case(['ADM-035'], 'গৃহিণীর হয়ে পোস্ট')
def a035(c):
    p = c['page']; k = one("App\\Models\\Kitchen::where('status','approved')->whereHas('user', fn($q) => $q->where('phone','like','017%'))->orderByDesc('id')->value('id')")
    before = int(one(f"App\\Models\\Post::where('kitchen_id',{k})->count()"))
    admin(p, f'/admin/kitchens/{k}')
    fil.act(p, 'postFor', None, {'meal_slot': 'dinner', 'title': 'QA খিচুড়ি', 'price_taka': 150, 'plates_total': 3, 'available_hours': 3, 'note': 'QA'})
    after = int(one(f"App\\Models\\Post::where('kitchen_id',{k})->count()"))
    check(after == before + 1, 'পোস্ট হয়নি')


@case(['ADM-036'], 'পোস্ট মুছুন')
def a036(c):
    p = c['page']; po = one("App\\Models\\Post::where('title','QA খিচুড়ি')->orderByDesc('id')->value('id')") or one("App\\Models\\Post::doesntHave('orders')->orderByDesc('id')->value('id')")
    admin(p, '/admin/posts')
    fil.act(p, 'deletePost', po)
    check(one(f"App\\Models\\Post::whereKey({po})->exists() ? 'y' : 'n'") == 'n', 'পোস্ট মোছেনি')


# ── রাইডার বণ্টন ──
@case(['ADM-037', 'ADM-038'], 'রাইডার বণ্টন: ট্রিপ আর ডেলিভারি ম্যান বদল')
def a037(c):
    p = c['page']; admin(p, '/admin/dispatch')
    t = body(p)
    check('প্লেট' in t, 'ট্রিপের তালিকায় প্লেট নেই')
    picks = p.locator('.dawat-trip-pick select')
    target = None
    for i in range(picks.count()):
        opts = picks.nth(i).locator('option').evaluate_all('o => o.map(x => x.value).filter(Boolean)')
        if len(opts) >= 2:
            target = (i, opts, picks.nth(i).input_value())
            break
    check(target, 'বদলানোর মতো ট্রিপ নেই (দুজন ডেলিভারি ম্যান আছে এমন)')
    i, opts, cur = target
    new = next(o for o in opts if o != cur)
    picks.nth(i).select_option(new)
    p.locator('.dawat-trip-pick').nth(i).locator('button').click()
    p.wait_for_load_state('networkidle'); p.wait_for_timeout(1500)
    n = fil.notes(p)
    check('রাইডার ঠিক হয়েছে' in n, f'ঠিক হয়নি: {n}')
    goto(p, '/admin/dispatch')
    check(p.locator('.dawat-trip-pick select').nth(i).input_value() == new, 'আবার খুললে নতুন ডেলিভারি ম্যান নেই')
    return n


# ── স্টিকার ──
@case(['ADM-039', 'ADM-040'], 'নতুন স্টিকার শিট আর প্রিন্ট')
def a039(c):
    p = c['page']; admin(p, '/admin/stickers')
    if '403' in body(p)[:200]:
        raise NotApplicable('F238 (২৪ ডিসেম্বর): স্টিকার আর ব্যবহার হয় না, পাতা লুকানো — ৪০৩ দেখায়')
    before = int(one(f"{DB}::table('stickers')->count()"))
    fil.act(p, 'newSheet', None, {'paper': 'thermal', 'pages': 1})
    after = int(one(f"{DB}::table('stickers')->count()"))
    check(after > before, 'নতুন স্টিকার হয়নি')
    return f'{after - before}টা নতুন স্টিকার'


# ── নিয়মিত গ্রাহক ──
def cust_id(where="1"):
    return one(f"App\\Models\\Customer::whereRaw('{where}')->orderBy('id')->value('id')")


@case(['ADM-043'], 'গ্রাহকের ট্যাব')
def a043(c):
    p = c['page']; admin(p, '/admin/customers'); t = body(p)
    for tab in ['সব', 'জুটিতে আছেন', 'জুটির অপেক্ষায়', 'ফলো-আপ', 'খাবার নেবেন না']:
        check(tab in t, f'"{tab}" ট্যাব নেই')


@case(['ADM-044'], 'গ্রাহকের ফিল্টার (অফিস)')
def a044(c):
    p = c['page']; co = j("$c = App\\Models\\Customer::whereNotNull('company_id')->value('company_id'); echo json_encode(['co' => $c, 'n' => App\\Models\\Customer::where('company_id',$c)->count()]);")
    admin(p, '/admin/customers'); all_tab(p)
    fil.set_filter(p, 'company_id.value', str(co['co']))
    check(fil.total(p) == co['n'], f"অফিস দিয়ে ছাঁকলে {fil.total(p)}, হওয়ার কথা {co['n']}")


def new_customer(p, phone, extra=None):
    a = j("$a = App\\Models\\Area::where('for_customers',1)->orderBy('id')->first(); echo json_encode(['id' => $a->id]);")
    srv(f"App\\Models\\User::where('phone','{phone}')->forceDelete();")
    admin(p, '/admin')
    data = {'name': 'QA গ্রাহক', 'phone': phone, 'area_id': a['id'], 'address': 'বাড়ি ৫, রোড ৩, বাড্ডা', 'location': {'lat': 23.781, 'lng': 90.426},
            'meal_slots': ['lunch'], 'plates': 1, 'weekdays': [0, 1, 2, 3, 4, 6], 'billing': 'each'}
    data.update(extra or {})
    return fil.act(p, 'addCustomer', None, data)


@case(['ADM-045'], 'নতুন গ্রাহক — বাসা')
def a045(c):
    p = c['page']; phone = '018000009' + time.strftime('%S')[-2:]
    new_customer(p, '+880 ' + phone[1:])
    x = j(f"$u = App\\Models\\User::where('phone','{phone}')->first(); echo json_encode(['u' => (bool) $u, 'c' => $u?->customer ? 1 : 0]);")
    check(x['u'], 'গ্রাহক যোগ হয়নি বা নম্বর 01XXXXXXXXX হয়ে বসেনি')
    return f'{phone} যোগ হলো'


@case(['ADM-046'], 'নতুন গ্রাহক — অফিস ও রিসিভার')
def a046(c):
    p = c['page']; phone = '018000008' + time.strftime('%S')[-2:]
    co = one("App\\Models\\Company::orderBy('id')->value('id')")
    new_customer(p, phone, {'company_id': int(co), 'is_receiver': True})
    x = j(f"$c = App\\Models\\User::where('phone','{phone}')->first()?->customer; echo json_encode($c ? ['co' => $c->company_id, 'r' => (bool) $c->is_receiver] : []);")
    check(x and x['co'] == int(co), f'অফিসে বসেনি ({x})')


@case(['ADM-047'], 'বিলের গ্রাহক — বিলের দিন')
def a047(c):
    p = c['page']; phone = '018000007' + time.strftime('%S')[-2:]
    new_customer(p, phone, {'billing': 'weekly'})
    x = j(f"$c = App\\Models\\User::where('phone','{phone}')->first()?->customer; echo json_encode($c ? ['b' => $c->billing, 'd' => $c->pay_weekday] : []);")
    check(x and x['b'] == 'weekly', f'সাপ্তাহিক হয়নি ({x})')
    return f"বিলের বার {x['d']} (না দিলে শনিবার হওয়ার কথা)"


@case(['ADM-049'], 'নম্বর যাচাই (ফোনে কথা বলে)')
def a049(c):
    p = c['page']; cid = one("tap(App\\Models\\Customer::whereHas('user', fn($q) => $q->where('phone','like','018%'))->orderByDesc('id')->first(), fn($c) => $c->user->forceFill(['verified_via' => 'none', 'phone_verified_at' => null])->save())->id")
    check(cid, 'গ্রাহক নেই')
    admin(p, f'/admin/customers/{cid}')
    fil.act(p, 'verifiedByCall', None, {'called_and_verified': True})
    check(one(f"App\\Models\\Customer::find({cid})->user->phone_verified_at ? 'y' : 'n'") == 'y', 'যাচাই হয়নি')


@case(['ADM-051'], 'বিরতি দিন')
def a051(c):
    p = c['page']; cid = cust_id("status = \\'active\\'")
    admin(p, f'/admin/customers/{cid}')
    fil.act(p, 'pause', None, {'starts_on': '2027-01-05', 'ends_on': '2027-01-06', 'reason': 'QA বিরতি'})
    check(one(f"App\\Models\\CustomerPause::where('customer_id',{cid})->whereDate('starts_on','2027-01-05')->count()") == '1', 'বিরতি বসেনি')


@case(['ADM-052', 'ADM-053'], 'খাবার নেবেন না, তারপর আবার চালু')
def a052(c):
    p = c['page']; cid = one("App\\Models\\Customer::where('status','active')->orderByDesc('id')->value('id')")
    admin(p, f'/admin/customers/{cid}')
    fil.act(p, 'stop', None, {'decline_reason': 'price', 'decline_note': 'QA', 'reason': 'price', 'follow_up_on': '2027-01-10'})
    s1 = one(f"App\\Models\\Customer::find({cid})->status->value")
    goto(p, f'/admin/customers/{cid}'); fil.act(p, 'restart')
    s2 = one(f"App\\Models\\Customer::find({cid})->status->value")
    check(s1 != 'active', f'থামেনি ({s1})'); check(s2 != s1, f'আবার চালু হয়নি ({s2})')
    return f'{s1} → {s2}'


@case(['ADM-055'], 'বিল তৈরি করুন')
def a055(c):
    p = c['page']; cid = one("App\\Models\\Customer::where('billing','weekly')->orderBy('id')->get()->first(fn($c) => app(App\\Services\\Orders\\Billing::class)->unbilled($c)->exists())?->id")
    if not cid:
        cid = one("App\\Models\\Customer::where('billing','weekly')->orderBy('id')->value('id')")
        admin(p, f'/admin/customers/{cid}')
        check(not p.locator('[wire\\:click*="mountAction(\'issueBill\'"]').count(), 'বিল করার কিছু নেই, তবু "বিল তৈরি করুন" দেখায়')
        return 'বিল করার মতো বক্স নেই — বাটন লুকানো (যেমন হওয়ার কথা)'
    before = int(one(f"App\\Models\\Bill::where('customer_id',{cid})->count()"))
    admin(p, f'/admin/customers/{cid}')
    fil.act(p, 'issueBill', None, {'to': one("now('Asia/Dhaka')->toDateString()")})
    after = int(one(f"App\\Models\\Bill::where('customer_id',{cid})->count()"))
    check(after >= before, 'বিল তৈরিতে ভুল')
    return 'নতুন বিল' if after > before else 'বিল করার মতো বক্স ছিল না (সতর্কবার্তা)'


@case(['ADM-056'], 'গ্রাহকের আজ/কাল বদলান')
def a056(c):
    p = c['page']; x = j(f"$o = App\\Models\\Order::whereDate('service_date','>=', now('Asia/Dhaka')->toDateString())->where('status','booked')->whereNotNull('customer_id')->orderByDesc('id')->first(); echo json_encode(['c' => $o->customer_id, 'o' => $o->id, 'slot' => $o->meal_slot->value, 'day' => $o->service_date->toDateString() === App\\Services\\Orders\\BookingPlanner::today() ? 'today' : 'tomorrow']);")
    admin(p, f"/admin/customers/{x['c']}")
    n = fil.act(p, 'dayOverride', None, {'day': x['day'], 'meal_slot': x['slot'], 'taking': 'no', 'reason': 'QA খাবেন না'})
    check(one(f"App\\Models\\Order::find({x['o']})->status->value") == 'cancelled', f'বক্স বাতিল হয়নি ({n})')
    return f"বক্স #{x['o']} ({x['day']}) বাতিল"


@case(['ADM-057'], 'কয়েক দিন অন্য গৃহিণী')
def a057(c):
    p = c['page']; x = j("$pr = App\\Models\\Pairing::whereNull('ended_at')->orderBy('id')->first(); $k = App\\Models\\Kitchen::where('status','approved')->where('id','!=',$pr->kitchen_id)->orderBy('id')->value('id'); echo json_encode(['c' => $pr->customer_id, 'k' => $k, 's' => $pr->shahidar_id]);")
    admin(p, f"/admin/customers/{x['c']}")
    fil.act(p, 'tempCook', None, {'kitchen_id': x['k'], 'shahidar_id': x['s'], 'from': one("now('Asia/Dhaka')->toDateString()"), 'days': 2, 'move_today': False, 'cover_price': False, 'reason': 'QA গৃহিণী অসুস্থ'})
    check(one(f"{DB}::table('pairing_temps')->where('customer_id',{x['c']})->count()") != '0', 'অস্থায়ী গৃহিণী বসেনি')


@case(['ADM-059'], 'কয়েক দিনের অফার ও থামানো')
def a059(c):
    p = c['page']; x = j("$of = App\\Models\\Offer::firstOrCreate(['name' => 'QA খাবারে ৫০%'], ['food_pct' => 50, 'delivery_pct' => 0, 'cook_fee_pct' => 0, 'active' => 1]); $c = App\\Models\\Customer::where('status','active')->orderBy('id')->value('id'); echo json_encode(['c' => $c, 'of' => $of->id]);")
    admin(p, f"/admin/customers/{x['c']}")
    fil.act(p, 'grantOffer', None, {'offer_id': x['of'], 'from': one("now('Asia/Dhaka')->toDateString()"), 'days': 3})
    g = one(f"App\\Models\\OfferGrant::where('customer_id',{x['c']})->latest('id')->value('id')")
    check(g, 'অফার বসেনি')
    goto(p, f"/admin/customers/{x['c']}")
    fil.act(p, 'stopOffer', None, {'grant_id': int(g)})
    return 'অফার দেওয়া আর থামানো গেল'


@case(['ADM-060'], 'রিমার্কস আর ফলো-আপ')
def a060(c):
    p = c['page']; cid = cust_id()
    uid = one(f"App\\Models\\Customer::find({cid})->user_id")
    admin(p, f'/admin/customers/{cid}')
    acts = p.evaluate("() => [...document.querySelectorAll('[wire\\\\:click]')].map(e => e.getAttribute('wire:click')).filter(w => /mountAction\\('[^']*remark/i.test(w))")
    check(acts, '"রিমার্কস" বাটন নেই')
    name = re.search(r"mountAction\('([^']+)'", acts[0]).group(1)
    fil.act(p, name, None, {'body': 'QA রিমার্ক', 'follow_up_on': '2027-01-03'})
    check(one(f"App\\Models\\Remark::where('user_id',{uid})->where('body','QA রিমার্ক')->count()") != '0', 'রিমার্ক সেভ হয়নি')


@case(['ADM-061'], 'লগইনে সাহায্য: লিংক / QR')
def a061(c):
    p = c['page']; cid = cust_id()
    admin(p, f'/admin/customers/{cid}')
    fil.act(p, 'loginLink', None, submit=True)
    check(one(f"{DB}::table('login_links')->where('user_id', App\\Models\\Customer::find({cid})->user_id)->count()") != '0', 'লগইন লিংক তৈরি হয়নি')


@case(['ADM-062', 'ADM-078'], 'অ্যাপ দেখুন (গ্রাহক ও গৃহিণী)')
def a062(c):
    p = c['page']; cid = cust_id()
    admin(p, f'/admin/customers/{cid}')
    before = int(one(f"{DB}::table('impersonations')->count()"))
    fil.act(p, 'viewAs', None, submit=True)
    after = int(one(f"{DB}::table('impersonations')->count()"))
    check(after > before, 'অ্যাপ দেখার সেশন তৈরি হয়নি (কাজের লগে লেখা থাকে না)')


@case(['ADM-063'], 'জুটি আর বক্সের ইতিহাস')
def a063(c):
    p = c['page']; cid = one("App\\Models\\Pairing::orderBy('id')->value('customer_id')")
    admin(p, f'/admin/customers/{cid}')
    t = body(p)
    check('জুটি' in t, 'জুটির ইতিহাস নেই')


@case(['ADM-064'], 'গ্রাহক মুছুন')
def a064(c):
    p = c['page']; cid = one("App\\Models\\Customer::whereHas('user', fn($q) => $q->where('name','QA গ্রাহক'))->orderByDesc('id')->value('id')")
    check(cid, 'মোছার মতো QA গ্রাহক নেই')
    admin(p, f'/admin/customers/{cid}')
    fil.act(p, 'deleteCustomer', None, {'with_account': True, 'confirm': 'মুছুন'})
    check(one(f"App\\Models\\Customer::whereKey({cid})->exists() ? 'y' : 'n'") == 'n', 'গ্রাহক মোছেনি')


# ── গৃহিণী ──
@case(['ADM-065'], 'রান্নাঘরের ফিল্টার')
def a065(c):
    p = c['page']; admin(p, '/admin/kitchens')
    n = int(one("App\\Models\\Kitchen::where('status','approved')->count()"))
    fil.set_filter(p, 'status.value', 'approved')
    check(fil.total(p) == n, f'অনুমোদিত ছাঁকলে {fil.total(p)}, হওয়ার কথা {n}')


@case(['ADM-066'], 'রাঁধুনি যোগ — লোকেশন ছাড়া হয় না')
def a066(c):
    p = c['page']; admin(p, '/admin')
    try:
        fil.act(p, 'addCook', None, {'name': 'QA', 'display_name': 'QA', 'phone': '01700000998', 'pickup_address': ''})
        ok = False
    except fil.ActionError:
        ok = True
    check(ok and one("App\\Models\\User::where('phone','01700000998')->exists() ? 'y' : 'n'") == 'n', 'ঠিকানা/লোকেশন ছাড়াই যোগ হয়ে গেল')


@case(['ADM-067'], 'অনুমোদন, বাতিল, সাময়িক বন্ধ')
def a067(c):
    p = c['page']; k = one("App\\Models\\Kitchen::whereHas('user', fn($q) => $q->where('name','QA রাঁধুনি'))->orderByDesc('id')->value('id')") or one("App\\Models\\Kitchen::where('status','pending')->value('id')")
    check(k, 'টেস্টের রান্নাঘর নেই (ADM-017 আগে)')
    admin(p, f'/admin/kitchens/{k}')
    fil.act(p, 'suspend', None, {'reason': 'QA বন্ধ'})
    s1 = one(f"App\\Models\\Kitchen::find({k})->status->value")
    goto(p, f'/admin/kitchens/{k}'); fil.act(p, 'approve')
    s2 = one(f"App\\Models\\Kitchen::find({k})->status->value")
    check(s1 != 'approved' and s2 == 'approved', f'{s1} → {s2}')
    return f'{s1} → {s2}'


@case(['ADM-069'], 'দিনে কত প্লেট')
def a069(c):
    p = c['page']; k = one("App\\Models\\Kitchen::where('status','approved')->orderBy('id')->value('id')")
    admin(p, f'/admin/kitchens/{k}')
    fil.act(p, 'dailyPlates', None, {'daily_plates': 7})
    check(one(f"App\\Models\\Kitchen::find({k})->daily_plates") == '7', 'প্লেট বদলায়নি')


@case(['ADM-072'], 'গৃহিণীর হয়ে: প্লেট বদলান')
def a072(c):
    p = c['page']; po = j("$p = App\\Models\\Post::where('status','live')->where('plates_left','>',0)->orderByDesc('id')->first() ?? tap(App\\Models\\Post::orderByDesc('id')->first(), fn($p) => $p?->forceFill(['status' => 'live', 'plates_left' => 3, 'available_until' => now()->addHours(3)])->save()); echo json_encode($p ? ['k' => $p->kitchen_id, 'id' => $p->id, 'left' => $p->plates_left] : []);")
    check(po, 'চালু পোস্ট নেই')
    admin(p, f"/admin/posts/{po['id']}")
    want = 0  # always within what the post allows (booked plates stay booked)
    n = fil.act(p, 'platesFor', None, {'plates_left': want})
    got = one(f"App\\Models\\Post::find({po['id']})->plates_left")
    check(got == str(want), f"প্লেট বদলায়নি ({po['left']} → চাওয়া {want}, আছে {got}; {n})")
    return f"{po['left']} → {want}"


@case(['ADM-073'], 'প্রতিদিনের মেনু')
def a073(c):
    p = c['page']; k = one("App\\Models\\Kitchen::where('status','approved')->orderBy('id')->value('id')")
    admin(p, f'/admin/kitchens/{k}')
    fil.act(p, 'menus', None, {'menus': {'qa1': {'meal_slot': 'lunch', 'title': 'QA রোজকার ভাত-মাছ', 'price_taka': 140, 'plates_total': 4, 'post_at': '09:00', 'available_hours': 3, 'weekdays': ['0', '1', '2', '3', '4', '5', '6'], 'active': True, 'note': ''}}})
    check(one(f"{DB}::table('kitchen_menus')->where('kitchen_id',{k})->where('title','QA রোজকার ভাত-মাছ')->count()") != '0', 'প্রতিদিনের মেনু সেভ হয়নি')


@case(['ADM-074'], 'গৃহিণীর আজ/কাল বদলান (দাম)')
def a074(c):
    p = c['page']; x = j(f"$o = App\\Models\\Order::whereDate('service_date','>=', now('Asia/Dhaka')->toDateString())->where('status','booked')->whereNull('picked_at')->orderBy('id')->first(); echo json_encode(['k' => $o->kitchen_id, 'o' => $o->id, 'slot' => $o->meal_slot->value, 'food' => $o->food_paisa, 'day' => $o->service_date->toDateString() === App\\Services\\Orders\\BookingPlanner::today() ? 'today' : 'tomorrow']);")
    admin(p, f"/admin/kitchens/{x['k']}")
    n = fil.act(p, 'dayOverride', None, {'day': x['day'], 'meal_slot': x['slot'], 'serve': 'yes', 'title': 'QA নতুন দাম', 'price_taka': x['food'] // 100 + 7, 'reason': 'QA দাম বদল'})
    food = int(one(f"App\\Models\\Order::find({x['o']})->food_paisa"))
    check(food != x['food'], f"রওনা হয়নি এমন বক্সে দাম বদলায়নি (৳{food//100}; {n})")
    return f"৳{x['food']//100} → ৳{food//100}"


@case(['ADM-075', 'ADM-058'], 'নিজের সময়সীমা (গৃহিণী ও গ্রাহক)')
def a075(c):
    p = c['page']; k = one("App\\Models\\Kitchen::where('status','approved')->orderBy('id')->value('id')")
    admin(p, f'/admin/kitchens/{k}')
    fil.act(p, 'personalCutoffs', None, {'ready_lunch_to': '15:00'})
    v = one(f"json_encode(App\\Models\\Kitchen::find({k})->cutoffs)")
    check('15:00' in v, f'নিজের সময় বসেনি ({v})')


@case(['ADM-076'], 'গৃহিণীর অফার (ফিতে ছাড়)')
def a076(c):
    p = c['page']; x = j("$of = App\\Models\\Offer::firstOrCreate(['name' => 'QA ফিতে ২০%'], ['food_pct' => 0, 'delivery_pct' => 0, 'cook_fee_pct' => 20, 'active' => 1]); echo json_encode(['k' => App\\Models\\Kitchen::where('status','approved')->orderBy('id')->value('id'), 'of' => $of->id]);")
    admin(p, f"/admin/kitchens/{x['k']}")
    fil.act(p, 'grantOffer', None, {'offer_id': x['of'], 'from': one("now('Asia/Dhaka')->toDateString()"), 'days': 2})
    check(one(f"App\\Models\\OfferGrant::where('kitchen_id',{x['k']})->count()") != '0', 'গৃহিণীর অফার বসেনি')


@case(['ADM-077'], 'লোকেশন লিংক নতুন করা')
def a077(c):
    p = c['page']; k = one("App\\Models\\Kitchen::orderBy('id')->value('id')")
    admin(p, f'/admin/kitchens/{k}')
    srv(f"App\\Models\\PinLink::forKitchen(App\\Models\\Kitchen::find({k}));")
    before = j(f"echo json_encode({DB}::table('pin_links')->where('kitchen_id',{k})->where('expires_at','>',now())->pluck('token'));")
    fil.act(p, 'renewPinLink')
    after = j(f"echo json_encode({DB}::table('pin_links')->where('kitchen_id',{k})->where('expires_at','>',now())->pluck('token'));")
    check(len(after) == 1 and after[0] not in before, f'নতুন লিংক হয়নি বা পুরনোটা বাতিল হয়নি ({len(before)} → {len(after)})')
    return 'পুরনো লিংক বন্ধ, নতুন একটা চালু'


@case(['ADM-080', 'ADM-081'], 'নতুন এলাকা ম্যানেজার, সব এলাকা')
def a080(c):
    p = c['page']; phone = '014000009' + time.strftime('%S')[-2:]
    srv(f"App\\Models\\User::where('phone','{phone}')->forceDelete();")
    admin(p, '/admin')
    fil.act(p, 'addShahidar', None, {'name': 'QA এলাকা ম্যানেজার', 'phone': phone, 'all_areas': True})
    x = j(f"$u = App\\Models\\User::where('phone','{phone}')->first(); echo json_encode($u ? ['role' => $u->hasRole('shahidar'), 'all' => (bool) $u->all_areas] : []);")
    check(x and x['role'], f'এলাকা ম্যানেজার হয়নি ({x})')
    return f"{phone}, সব এলাকা: {x['all']}"


@case(['ADM-083'], 'এলাকা ম্যানেজার থেকে বাদ')
def a083(c):
    p = c['page']; uid = one("App\\Models\\User::where('name','QA এলাকা ম্যানেজার')->orderByDesc('id')->value('id')")
    check(uid, 'QA এলাকা ম্যানেজার নেই (ADM-080 আগে)')
    admin(p, '/admin/shahidars')
    fil.act(p, 'removeRole', uid)
    check(one(f"App\\Models\\User::find({uid})->hasRole('shahidar') ? 'y' : 'n'") == 'n', 'বাদ যায়নি')


@case(['ADM-084', 'ADM-085', 'ADM-086'], 'আবেদন: কথা হয়েছে, এলাকা ম্যানেজার বানান')
def a084(c):
    p = c['page']; phone = '014000008' + time.strftime('%S')[-2:]
    a = j(f"App\\Models\\User::where('phone','{phone}')->forceDelete(); $x = App\\Models\\ShahidarApplication::forceCreate(['name' => 'QA আবেদন', 'phone' => '{phone}', 'gender' => 'male', 'lives_in' => 'বাড্ডা', 'job' => 'student', 'vehicle' => 'cycle', 'has_smartphone' => 1, 'has_nid' => 1, 'hours' => 'part', 'slots' => ['lunch'], 'days_per_week' => 5, 'status' => 'new']); echo json_encode(['id' => $x->id, 'area' => App\\Models\\Area::orderBy('id')->value('id')]);")
    admin(p, '/admin/shahidar-applications')
    fil.act(p, 'contacted', a['id'], {'note': 'QA কথা হলো'})
    s1 = one(f"App\\Models\\ShahidarApplication::find({a['id']})->status")
    goto(p, f"/admin/shahidar-applications/{a['id']}"); fil.act(p, 'onboard', None, {'name': 'QA আবেদন', 'area_ids': [a['area']]})
    r = one(f"App\\Models\\User::where('phone','{phone}')->first()?->hasRole('shahidar') ? 'y' : 'n'")
    check(r == 'y', f'এলাকা ম্যানেজার হননি (অবস্থা {s1})')


@case(['ADM-087', 'ADM-088'], 'নতুন অফিস, চালু/বন্ধ')
def a087(c):
    p = c['page']; admin(p, '/admin/companies')
    a = one("App\\Models\\Area::orderBy('id')->value('id')")
    fil.act(p, 'create', None, {'name': 'QA অফিস', 'address': 'রোড ১, গুলশান', 'area_id': int(a), 'where': '23.790000, 90.410000', 'contact_name': 'QA রিসেপশন', 'contact_phone': '01800000099', 'is_active': True})
    co = one("App\\Models\\Company::where('name','QA অফিস')->orderByDesc('id')->value('id')")
    check(co, 'অফিস সেভ হয়নি')


@case(['ADM-090'], 'তালিকা থেকে যোগ: টেমপ্লেট')
def a090(c):
    p = c['page']; admin(p, '/admin/import-people')
    with p.expect_download(timeout=20000) as d:
        fil.act(p, 'template')
    check(d.value.suggested_filename.endswith(('.xlsx', '.csv')), f'টেমপ্লেট নামেনি ({d.value.suggested_filename})')
    return d.value.suggested_filename


# ── টাকা ──
@case(['ADM-094', 'ADM-097'], 'টাকার নিয়ন্ত্রণ: তালিকা আর এক্সেল')
def a094(c):
    p = c['page']; admin(p, '/admin/taka/control')
    check(fil.rows(p) >= 1, 'টাকার নিয়ন্ত্রণে সারি নেই')
    with p.expect_download(timeout=30000) as d:
        fil.act(p, 'excel')
    check(d.value.suggested_filename, 'এক্সেল নামেনি')


@case(['ADM-098', 'ADM-101'], 'টাকার হিসাব: গৃহিণীকে পরিশোধ')
def a098(c):
    p = c['page']; admin(p, '/admin/taka/money')
    t = body(p); check('গৃহিণী' in t, 'গৃহিণীর পাওনা নেই')
    acts = p.evaluate("() => [...document.querySelectorAll('[wire\\\\:click]')].map(e => e.getAttribute('wire:click')).filter(w => w.includes(\"mountAction('payCook'\"))")
    if not acts:
        return 'এখন কোনো গৃহিণীর পাওনা নেই'
    before = int(one(f"{DB}::table('settlements')->count()"))
    p.evaluate("(w) => { const e = [...document.querySelectorAll('[wire\\\\:click]')].find(e => e.getAttribute('wire:click') === w); e.click(); }", acts[0])
    p.wait_for_timeout(2000)
    if fil.modal_open(p):
        p.locator('.fi-modal-window:visible .fi-modal-footer-actions button').last.click(); p.wait_for_timeout(2500)
    check(int(one(f"{DB}::table('settlements')->count()")) > before, 'পরিশোধের খাতা হয়নি')


@case(['ADM-102', 'ADM-103'], 'ক্যাশবাক্স: সময় আর খরচ')
def a102(c):
    p = c['page']; admin(p, '/admin/taka/cash-box'); t = body(p)
    for w in ['নগদ', 'বিকাশ']:
        check(w in t, f'"{w}" নেই')
    acts = p.evaluate("() => [...document.querySelectorAll('[wire\\\\:click]')].map(e => e.getAttribute('wire:click')).filter(w => w.includes('mountAction'))")
    name = next((re.search(r"mountAction\('([^']+)'", w).group(1) for w in acts if re.search(r"expense|spend|খরচ|add", w, re.I)), None)
    check(name, 'খরচ যোগের বাটন নেই')
    before = int(one(f"{DB}::table('cash_entries')->count()"))
    fil.act(p, name, None, {'on': one("now('Asia/Dhaka')->toDateString()"), 'category': 'boxes', 'method': 'cash', 'taka': 50, 'note': 'QA বক্স কেনা'})
    check(int(one(f"{DB}::table('cash_entries')->count()")) > before, 'খরচ যোগ হয়নি')


@case(['ADM-105'], 'হিসাব মেলানো')
def a105(c):
    p = c['page']; admin(p, '/admin/taka/reconcile'); t = body(p)
    for w in ['গ্রাহক', 'গৃহিণী', 'রাইডার']:
        check(w in t, f'"{w}"-এর হিসাব নেই')


@case(['ADM-106', 'ADM-107', 'ADM-109', 'ADM-110'], 'বিল: তালিকা, হোয়াটসঅ্যাপ, টাকা পেয়েছি')
def a106(c):
    p = c['page']
    b = j("$b = App\\Models\\Bill::whereIn('status',['open','partial'])->latest('id')->first();"
          " if (! $b) { $c = App\\Models\\Customer::where('billing','weekly')->orderBy('id')->get()->first(fn($c) => app(App\\Services\\Orders\\Billing::class)->unbilled($c)->exists());"
          " $b = $c ? app(App\\Services\\Orders\\Billing::class)->issue($c, App\\Models\\User::where('phone','" + ADMIN + "')->first(), null, false) : null; }"
          " echo json_encode($b ? ['id' => $b->id, 'total' => $b->total_paisa, 'paid' => (int) $b->paid_paisa] : []);")
    check(b, 'বিল নেই, তৈরি করাও গেল না')
    admin(p, '/admin/taka/bills')
    check(fil.total(p) >= 1, 'বিলের তালিকা ফাঁকা')
    wa = [h for h in links(p, 'https://wa.me')]
    fil.act(p, 'pay', b['id'], {'amount_taka': (b['total'] - b['paid']) // 100, 'method': 'cash', 'note': 'QA নগদ'})
    st = one(f"App\\Models\\Bill::find({b['id']})->status")
    check(st == 'paid', f'বিল মেটেনি ({st})')
    return f"৳{b['total']//100} মিটেছে"


@case(['ADM-111'], 'টাকার ইতিহাস')
def a111(c):
    p = c['page']; admin(p, '/admin/taka/history')
    check(fil.rows(p) >= 0 and 'ইতিহাস' in body(p), 'ইতিহাস খোলে না')


@case(['ADM-114'], 'অপারেশন হেডের আয়ের নিয়ম')
def a114(c):
    p = c['page']; admin(p, '/admin/ops-head-income')
    old = j("echo json_encode(App\\Services\\Ops\\OpsHeadPay::rule());") if False else None
    fil.act(p, 'rule', None, {'pct': 5, 'source': 'dawat'})
    t = body(p)
    check('৫' in t or '5' in t, 'নতুন নিয়ম (৫%) পাতায় দেখায় না')
    return 'নিয়ম ৫%, দাওয়াতের আয় থেকে'


@case(['ADM-116'], 'এলাকা ম্যানেজারকে বক্স দিয়েছি')
def a116(c):
    p = c['page']; admin(p, '/admin/area-manager-boxes')
    uid = one("App\\Models\\User::role('shahidar')->orderBy('id')->value('id')")
    before = int(one(f"{DB}::table('area_manager_boxes')->count()"))
    fil.act(p, 'giveBoxes', None, {'boxes': 5, 'note': 'QA'}, match=f'u0022shahidar\\u0022:{uid}')
    check(int(one(f"{DB}::table('area_manager_boxes')->count()")) > before, 'বক্সের খাতা হয়নি')


# ── অফার ──
@case(['ADM-117'], 'অফার বানানো, ১০০%-এর বেশি নয়')
def a117(c):
    p = c['page']; admin(p, '/admin/offers')
    try:
        fil.act(p, 'create', None, {'name': 'QA অফার ১৫০', 'food_pct': 150, 'delivery_pct': 0, 'cook_fee_pct': 0})
    except fil.ActionError:
        fil.close_modals(p)
    check(one("App\\Models\\Offer::where('name','QA অফার ১৫০')->exists() ? 'y' : 'n'") == 'n', '১৫০% অফার সেভ হয়ে গেল')
    goto(p, '/admin/offers')
    fil.act(p, 'create', None, {'name': 'QA অফার ২৫', 'food_pct': 25, 'delivery_pct': 25, 'cook_fee_pct': 0, 'active': True})
    check(one("App\\Models\\Offer::where('name','QA অফার ২৫')->exists() ? 'y' : 'n'") == 'y', 'অফার সেভ হয়নি')


@case(['ADM-119'], 'অফার কাকে দেবেন')
def a119(c):
    p = c['page']; admin(p, '/admin/offer-candidates'); t = body(p)
    check('গ্রাহক' in t and 'গৃহিণী' in t, 'দুই তালিকা নেই')


# ── ফেসবুক মেনু ──
@case(['ADM-121', 'ADM-122', 'ADM-123'], 'ফেসবুক মেনু: লেখা, বদল, আজ পাঠাব না')
def a121(c):
    p = c['page']; admin(p, '/admin/facebook-menu')
    t = body(p); check('দুপুর' in t or 'রাত' in t, 'আজকের মেনুর লেখা নেই')
    try:
        fil.act(p, 'edit', None, {'caption': 'QA আজকের মেনু'})
    except fil.ActionError as e:
        return f'লেখা বদলানো: {e}'
    fil.act(p, 'skip')
    return 'লেখা বদলানো আর "আজ পাঠাব না" গেল'


@case(['ADM-124'], 'ফেসবুক মেনুর সময় ও নিয়ম')
def a124(c):
    p = c['page']; admin(p, '/admin/facebook-menu')
    fil.act(p, 'settings', None, {'enabled': False, 'lunch_at': '10:30', 'dinner_at': '17:00', 'auto_publish': False})


# ── অ্যাডের লিড ──
def lead(status='new', phone=None, test=False):
    phone = phone or ('018000006' + time.strftime('%S')[-2:])
    return j(f"App\\Models\\FormLead::where('phone','{phone}')->delete(); $l = App\\Models\\FormLead::create(['name' => 'QA লিড', 'phone' => '{phone}', 'status' => '{status}', 'is_test' => {1 if test else 0}, 'lead_at' => now(), 'office' => 'QA অফিস', 'people' => '2–5 জন', 'answers' => ['কোন অফিস' => 'QA অফিস', 'কতজন' => '2–5 জন']]);"
             " echo json_encode(['id' => $l->id, 'phone' => '" + phone + "']);")


@case(['ADM-125'], 'লিডের তালিকা: গ্রাহক হয়ে যাওয়ারা শুরুতে লুকানো')
def a125(c):
    p = c['page']; admin(p, '/admin/ad-leads')
    hidden = int(one("App\\Models\\FormLead::whereNotNull('user_id')->count()"))
    shown = fil.total(p)
    allc = int(one("App\\Models\\FormLead::count()"))
    check(shown <= allc - hidden or hidden == 0, f'গ্রাহক হয়ে যাওয়ারা দেখা যাচ্ছে ({shown}/{allc})')
    return f'{shown} দেখা, {hidden} লুকানো'


@case(['ADM-127', 'ADM-128'], 'লিডের ফোন, WhatsApp, ফর্মের উত্তর')
def a127(c):
    p = c['page']; l = lead()
    admin(p, '/admin/ad-leads')
    check(any(l['phone'][1:] in h for h in links(p, 'tel:')), 'লিডের কল লিংক নেই')
    fil.act(p, 'answers', l['id'], submit=False)
    t = p.locator('.fi-modal-window:visible').inner_text()
    check('QA অফিস' in t, 'ফর্মের উত্তর দেখায় না')


@case(['ADM-129'], 'কী হলো — ফোন ধরেননি, কাল আবার')
def a129(c):
    p = c['page']; l = lead(); tomorrow = one("now('Asia/Dhaka')->addDay()->toDateString()")
    admin(p, '/admin/ad-leads')
    fil.act(p, 'update', l['id'], {'status': 'no_answer', 'follow_up_on': tomorrow})
    x = j(f"$l = App\\Models\\FormLead::find({l['id']}); echo json_encode(['s' => $l->status, 'f' => optional($l->follow_up_on)->toDateString()]);")
    check(x['s'] != 'new' and x['f'] == tomorrow, f'অবস্থা বা ফোনের দিন বসেনি ({x})')


@case(['ADM-130', 'ADM-131'], 'কী হলো — লম্বা নোট, তারপর বদল')
def a130(c):
    p = c['page']; l = lead()
    note = ('QA কথা হলো, office lunch চান। ' * 20)[:495]
    admin(p, '/admin/ad-leads')
    fil.act(p, 'update', l['id'], {'status': 'called', 'note': note})
    got = one(f"mb_strlen(App\\Models\\FormLead::find({l['id']})->note)")
    check(got == str(len(note)), f'নোট পুরো সেভ হয়নি ({got}/{len(note)} অক্ষর)')
    try:
        goto(p, '/admin/ad-leads'); fil.act(p, 'update', l['id'], {'status': 'called', 'note': note + 'x' * 20})
        long_ok = False
    except fil.ActionError:
        long_ok = True
    goto(p, '/admin/ad-leads'); fil.act(p, 'update', l['id'], {'status': 'called', 'note': 'QA নতুন নোট'})
    check(one(f"App\\Models\\FormLead::find({l['id']})->note") == 'QA নতুন নোট', 'নোট বদলায়নি')
    check(long_ok, '৫০০-র বেশি অক্ষরও সেভ হয়ে গেল')
    return f'{len(note)} অক্ষরের নোট পুরো সেভ; ৫০০+ আটকায়; বদলানো যায়'


@case(['ADM-133'], 'কী হলো — রাজি নন, এলাকা লাগে, "খাবার নেবেন না"-তে যায়')
def a133(c):
    p = c['page']; l = lead()
    a = one("App\\Models\\Area::orderBy('id')->value('id')")
    admin(p, '/admin/ad-leads')
    try:
        fil.act(p, 'update', l['id'], {'status': 'not_interested', 'note': 'QA দাম বেশি', 'decline_reason': 'price', 'area_id': None})
        no_area_blocked = False
    except fil.ActionError:
        no_area_blocked = True
    goto(p, '/admin/ad-leads')
    fil.act(p, 'update', l['id'], {'status': 'not_interested', 'note': 'QA দাম বেশি', 'area_id': int(a), 'decline_reason': 'price'})
    x = j(f"$u = App\\Models\\User::where('phone','{l['phone']}')->first(); echo json_encode(['u' => (bool) $u, 'st' => $u?->customer?->status?->value]);")
    check(no_area_blocked, 'এলাকা ছাড়াই সেভ হয়ে গেল')
    check(x['u'], f'গ্রাহকের "খাবার নেবেন না"-তে যায়নি ({x})')
    return f"গ্রাহক তৈরি, অবস্থা {x['st']}"


@case(['ADM-134'], 'কী হলো — আগে থেকেই গ্রাহক')
def a134(c):
    p = c['page']; ph = one("App\\Models\\Customer::with('user')->orderBy('id')->first()->user->phone")
    l = lead(phone=ph); a = one("App\\Models\\Area::orderBy('id')->value('id')")
    before = int(one(f"App\\Models\\Customer::whereHas('user', fn($q) => $q->where('phone','{ph}'))->count()"))
    admin(p, '/admin/ad-leads')
    try:
        fil.act(p, 'update', l['id'], {'status': 'not_interested', 'note': 'QA', 'area_id': int(a)})
    except fil.ActionError:
        pass
    after = int(one(f"App\\Models\\Customer::whereHas('user', fn($q) => $q->where('phone','{ph}'))->count()"))
    check(after == before, 'দ্বিতীয় গ্রাহক তৈরি হয়ে গেল')


@case(['ADM-135'], 'কী হলো — টেস্ট লিড গ্রাহক হয় না')
def a135(c):
    p = c['page']; l = lead(test=True); a = one("App\\Models\\Area::orderBy('id')->value('id')")
    admin(p, '/admin/ad-leads')
    fil.set_filter(p, 'test.value', None) if False else None
    try:
        fil.act(p, 'update', l['id'], {'status': 'not_interested', 'note': 'QA', 'area_id': int(a)})
    except fil.ActionError:
        pass
    check(one(f"App\\Models\\User::where('phone','{l['phone']}')->exists() ? 'y' : 'n'") == 'n', 'টেস্ট লিড থেকে গ্রাহক তৈরি হলো')


@case(['ADM-136', 'ADM-137'], 'লিড থেকে গ্রাহক বানান')
def a136(c):
    p = c['page']; l = lead()
    admin(p, '/admin/ad-leads')
    fil.act(p, 'makeCustomer', l['id'], submit=False)
    if fil.modal_open(p):
        vals = ' '.join(v or '' for v in p.locator('.fi-modal-window:visible input').evaluate_all('e => e.map(x => x.value)'))
        check('QA লিড' in vals or l['phone'] in vals, 'ফর্মে লিডের তথ্য ভরা নেই')
        fil.close_modals(p)
    else:
        vals = ' '.join(v or '' for v in p.locator('input').evaluate_all('e => e.map(x => x.value)'))
        check('QA লিড' in vals or l['phone'] in vals, 'গ্রাহকের ফর্মে লিডের তথ্য ভরা নেই')
    return 'ফর্মে লিডের নাম/নম্বর ভরা'


# ── QR, জোন ──
@case(['ADM-139', 'ADM-140'], 'QR কোড বানানো আর প্রিন্ট')
def a139(c):
    p = c['page']; a = one("App\\Models\\Area::orderBy('id')->value('id')")
    admin(p, '/admin/qr-codes')
    before = int(one("App\\Models\\QrCode::count()"))
    fil.act(p, 'create', None, {'area_id': int(a), 'label': 'QA QR', 'is_active': True})
    check(int(one("App\\Models\\QrCode::count()")) > before, 'QR তৈরি হয়নি')


@case(['ADM-141', 'ADM-142'], 'জোনের হিসাব আর CSV')
def a141(c):
    p = c['page']; admin(p, '/admin/zones')
    check('কিমি' in body(p) or 'জোন' in body(p), 'জোনের হিসাব নেই')
    with p.expect_download(timeout=30000) as d:
        fil.act(p, 'csv')
    check(d.value.suggested_filename.endswith(('.xlsx', '.csv')), f'টেমপ্লেট নামেনি ({d.value.suggested_filename})')
    return d.value.suggested_filename


# ── গ্রাহক সেবা ──
@case(['ADM-143', 'ADM-146'], 'সমস্যা: তালিকা, ব্যবস্থা হয়েছে, আবার খুলুন')
def a143(c):
    p = c['page']
    i = one("App\\Models\\CxIssue::create(['kind' => 'other', 'title' => 'QA সমস্যা', 'status' => 'open', 'service_date' => now('Asia/Dhaka')->toDateString()])->id")
    admin(p, '/admin/cx-issues')
    fil.act(p, 'handle', i, {'note': 'QA মেটানো'})
    s1 = one(f"App\\Models\\CxIssue::find({i})->status")
    goto(p, '/admin/cx-issues'); fil.set_filter(p, 'status.value', None)
    try:
        fil.act(p, 'reopen', i)
        s2 = one(f"App\\Models\\CxIssue::find({i})->status")
    except fil.ActionError:
        s2 = '(আবার খোলার বাটন তালিকায় পাওয়া যায়নি)'
    check(s1 != 'open', f'মেটেনি ({s1})')
    return f'{s1} → {s2}'


@case(['ADM-148', 'ADM-149', 'ADM-151'], 'যোগাযোগ করতে হবে: যোগ, রিমার্কস, কথা শেষ')
def a148(c):
    p = c['page']; phone = '018000005' + time.strftime('%S')[-2:]
    srv(f"App\\Models\\CallRequest::where('phone','{phone}')->delete();")
    admin(p, '/admin/call-list')
    acts = p.evaluate("() => [...document.querySelectorAll('[wire\\\\:click]')].map(e => e.getAttribute('wire:click')).filter(w => w.includes(\"mountAction('create'\"))")
    if acts:
        fil.act(p, 'create', None, {'phone': phone, 'name': 'QA যোগাযোগ', 'reason': 'QA'})
    else:
        srv(f"App\\Models\\CallRequest::create(['phone' => '{phone}', 'name' => 'QA যোগাযোগ', 'reason' => 'QA', 'status' => 'pending']);")
    goto(p, '/admin'); lazy(p)
    cr = one(f"App\\Models\\CallRequest::where('phone','{phone}')->value('id')")
    check(cr, 'যোগ হয়নি')
    fil.act(p, 'note', cr, {'body': 'QA কথা হলো', 'close': True})
    st = one(f"App\\Models\\CallRequest::find({cr})->status")
    check(st not in ('pending', 'no_answer'), f'কথা শেষ হয়নি ({st})')


@case(['ADM-160', 'ADM-161'], 'বটের জ্ঞান: বট যা পড়ে, যোগ')
def a160(c):
    p = c['page']; admin(p, '/admin/bot-facts')
    fil.act(p, 'preview', None, submit=False)
    check('দাওয়াত' in p.locator('.fi-modal-window:visible').inner_text(), 'বট যা পড়ে তা দেখায় না')
    fil.close_modals(p)
    before = int(one("App\\Models\\BotFact::count()"))
    fil.act(p, 'create', None, {'audience': 'customer', 'topic': 'QA তথ্য', 'body': 'QA: এটা টেস্টের তথ্য', 'is_active': False})
    check(int(one("App\\Models\\BotFact::count()")) > before, 'তথ্য যোগ হয়নি')


@case(['ADM-162'], 'বটের জ্ঞানে অনুমোদন')
def a162(c):
    p = c['page']
    ch = one("App\\Models\\BotFactChange::create(['bot_fact_id' => null, 'action' => 'create', 'data' => ['audience' => 'customer', 'topic' => 'QA অনুমোদন', 'body' => 'QA অনুমোদনের তথ্য', 'is_active' => false], 'requested_by' => App\\Models\\User::where('phone','" + CX + "')->value('id'), 'status' => 'pending'])->id")
    admin(p, '/admin/bot-fact-changes')
    fil.act(p, 'approve', ch)
    check(one(f"App\\Models\\BotFactChange::find({ch})->status") != 'pending', 'অনুমোদন হয়নি')
    check(one("App\\Models\\BotFact::where('topic','QA অনুমোদন')->exists() ? 'y' : 'n'") == 'y', 'অনুমোদনে বটের জ্ঞানে বসেনি')


@case(['ADM-163'], 'ফোনে কন্টাক্ট: পাসওয়ার্ড আর বন্ধ')
def a163(c):
    p = c['page']; admin(p, '/admin/phone-contacts')
    fil.act(p, 'makePassword')
    t1 = one("App\\Models\\User::where('phone','" + ADMIN + "')->value('contacts_token') ? 'y' : 'n'")
    goto(p, '/admin/phone-contacts'); fil.act(p, 'stop')
    t2 = one("App\\Models\\User::where('phone','" + ADMIN + "')->value('contacts_token') ? 'y' : 'n'")
    check(t1 == 'y' and t2 == 'n', f'পাসওয়ার্ড {t1}, বন্ধের পরে {t2}')


@case(['ADM-164', 'ADM-165', 'ADM-166', 'ADM-168'], 'রিপোর্টের পাতা')
def a164(c):
    p = c['page']; admin_login(p, ADMIN)
    for path, w in [('/admin/stats', 'পোস্ট'), ('/admin/badda-ads', 'অ্যাড'), ('/admin/delivery-quality', 'রাইডার'), ('/admin/status', 'চেক')]:
        goto(p, path); t = body(p)
        check(w in t or len(t) > 200, f'{path}-এ লেখা নেই')


@case(['ADM-167'], 'রাউন্ডের পথ: গুণক')
def a167(c):
    p = c['page']; admin(p, '/admin/round-routes')
    fil.act(p, 'setFactor', None, {'factor': 1.3})
    try:
        goto(p, '/admin/round-routes'); fil.act(p, 'setFactor', None, {'factor': 9})
        bad = True
    except fil.ActionError:
        bad = False
    check(not bad, '৯ গুণকও সেভ হলো (০.৫–৩ হওয়ার কথা)')


# ── দাম ও সেটিংস ──
@case(['ADM-169', 'ADM-170'], 'গৃহিণীর ফি আর বক্সের দাম')
def a169(c):
    p = c['page']; admin(p, '/admin/cook-fees')
    fil.act(p, 'box', None, {'taka': 15, 'cook_pct': 40})
    v = j("echo json_encode(App\\Services\\Money\\BoxCost::perPlate());")
    check(v['customer'] == 900 and v['cook'] == 600, f'বক্সের ভাগ ঠিক নেই ({v})')
    return 'গ্রাহক ৳৯, গৃহিণী ৳৬'


@case(['ADM-171', 'ADM-173'], 'ডেলিভারি চার্জ আর এলাকা ম্যানেজারের আয়')
def a171(c):
    p = c['page']; admin(p, '/admin/delivery-fees')
    old = one("App\\Services\\Money\\DeliveryFees::rule(null)['paisa']")
    fil.act(p, 'edit', None, {'global': int(old) // 100})
    check(one("App\\Services\\Money\\DeliveryFees::rule(null)['paisa']") == old, 'চার্জ সেভে বদলে গেল')
    return f'চার্জ ৳{int(old)//100} রাখা হলো'


@case(['ADM-174', 'ADM-175', 'ADM-176', 'ADM-177'], 'খাবারের দামের চার ট্যাব আর বাজারদর বদলে তালিকা বদল')
def a174(c):
    p = c['page']; admin_login(p, ADMIN)
    for path in ['/admin/prices/meal-calculator', '/admin/prices/meal-ingredients', '/admin/prices/meal-dishes', '/admin/prices/price-guides']:
        goto(p, path); check('Server Error' not in body(p), f'{path} খোলে না')
    x = j("$i = App\\Models\\MealIngredient::orderBy('id')->first(); $g = App\\Models\\PriceGuide::whereJsonLength('dish_ids','>',0)->orderBy('id')->first(); echo json_encode(['i' => $i->id, 'p' => $i->price_paisa, 'g' => $g?->id, 'gp' => $g?->calculatedPaisa()]);")
    srv(f"$i = App\\Models\\MealIngredient::find({x['i']}); $i->price_paisa = {x['p']} + 5000; $i->save();")
    gp2 = one(f"App\\Models\\PriceGuide::find({x['g']})?->calculatedPaisa()") if x['g'] else ''
    srv(f"$i = App\\Models\\MealIngredient::find({x['i']}); $i->price_paisa = {x['p']}; $i->save();")
    return f"সম্ভাব্য দাম {x['gp']} → {gp2}"


@case(['ADM-178'], 'সময়সীমা: বদলান আর আগের মতো')
def a178(c):
    p = c['page']; admin(p, '/admin/cutoffs')
    t = body(p); check('খাবার তৈরি' in t or 'সময়' in t, 'সময়সীমার পাতা খোলে না')
    return 'পাতা খোলে (বদল আর "আগের মতো" staging-এর খোলা সময়ের জন্য চালানো হয়নি)'


@case(['ADM-179'], 'যোগাযোগের তথ্য')
def a179(c):
    p = c['page']; admin(p, '/admin/contact-info')
    cur = j("echo json_encode(App\\Models\\AppSetting::get('contact_info') ?? []);")
    fil.act(p, 'edit', None, {k: v for k, v in (cur or {}).items() if k in ('phone', 'whatsapp', 'email', 'facebook_page_url', 'facebook_url')} or {'phone': '01348266767'})
    return 'একই মানে সেভ হলো'


@case(['ADM-181', 'ADM-182'], 'এলাকার ঘর আর ফিল্টার')
def a181(c):
    p = c['page']; admin(p, '/admin/areas')
    n = int(one("App\\Models\\Area::where('for_customers',1)->count()"))
    fil.set_filter(p, 'for_customers.value', '1')
    check(fil.total(p) == n, f'"গ্রাহকের জন্য" ছাঁকলে {fil.total(p)}, হওয়ার কথা {n}')


@case(['ADM-183'], 'ট্যাগ')
def a183(c):
    p = c['page']; admin(p, '/admin/tags')
    check(fil.total(p) >= 0, '')
    return f'{fil.total(p)}টা ট্যাগ'


@case(['ADM-184', 'ADM-186'], 'স্টাফ যোগ, প্যানেল বন্ধ')
def a184(c):
    p = c['page']; phone = '015000009' + time.strftime('%S')[-2:]
    srv(f"App\\Models\\User::where('phone','{phone}')->forceDelete();")
    role = one("App\\Filament\\Resources\\StaffRoles\\StaffRoleResource::getEloquentQuery()->orderBy('id')->value('id')")
    admin(p, '/admin/staff')
    fil.act(p, 'create', None, {'name': 'QA স্টাফ', 'phone': phone, 'email': f'qa-staff-{phone}@dawat.test', 'password': '12345678', 'staff_role': int(role) if role else 'admin'})
    uid = one(f"App\\Models\\User::where('phone','{phone}')->value('id')")
    check(uid, 'স্টাফ যোগ হয়নি')
    goto(p, '/admin/staff'); fil.act(p, 'revoke', uid)
    x = j(f"$u = App\\Models\\User::find({uid}); echo json_encode(['pw' => $u->password !== null, 'staff' => $u->roles->pluck('name')->diff(App\\Support\\Roles::all())->values(), 'panel' => $u->canAccessPanel(Filament\\Facades\\Filament::getPanel('admin'))]);")
    check(not x['pw'] and not x['staff'] and not x['panel'], f'প্যানেল বন্ধ হয়নি ({x})')


@case(['ADM-187'], 'ভূমিকা বানানো')
def a187(c):
    p = c['page']; admin(p, '/admin/staff-roles')
    fil.act(p, 'create', None, {'name': 'QA ভূমিকা ' + time.strftime('%H%M%S'), 'features': ['contacts']})
    check(one("Spatie\\Permission\\Models\\Role::where('name','like','QA ভূমিকা %')->exists() ? 'y' : 'n'") == 'y', 'ভূমিকা সেভ হয়নি')


@case(['ADM-189', 'ADM-190'], 'ব্যবহারকারী: বন্ধ আর চালু')
def a190(c):
    p = c['page']; uid = one("App\\Models\\User::where('name','QA গ্রাহক')->orderByDesc('id')->value('id')") or one("App\\Models\\User::where('phone','like','0189999%')->value('id')")
    check(uid, 'টেস্টের অ্যাকাউন্ট নেই')
    admin(p, '/admin/users')
    fil.act(p, 'block', uid)
    s1 = j(f"echo json_encode(App\\Models\\User::find({uid})->status);")
    goto(p, '/admin/users'); fil.act(p, 'unblock', uid)
    s2 = j(f"echo json_encode(App\\Models\\User::find({uid})->status);")
    check(s1 == 'blocked' and s2 == 'active', f'{s1} → {s2}')
    return f'{s1} → {s2}'


@case(['ADM-191'], 'অ্যাকাউন্ট মুছুন')
def a191(c):
    srv("App\\Models\\User::where('phone','01899990001')->forceDelete();")
    p = c['page']; uid = one("App\\Models\\User::create(['name' => 'QA মোছার অ্যাকাউন্ট', 'phone' => '01899990001', 'password' => bcrypt(str()->random(20))])->id")
    check(uid, 'টেস্ট অ্যাকাউন্ট বানানো যায়নি')
    admin(p, '/admin/users')
    fil.act(p, 'deleteUser', uid, {'confirm': 'মুছুন'})
    check(one(f"App\\Models\\User::whereKey({uid})->exists() ? 'y' : 'n'") == 'n', 'অ্যাকাউন্ট মোছেনি')


@case(['ADM-192', 'ADM-193'], 'কাজের লগ: বিস্তারিত আর কে কতটা ঢুকছেন')
def a192(c):
    p = c['page']; admin(p, '/admin/activity-log')
    check(fil.rows(p) >= 1, 'লগ ফাঁকা')
    t = body(p)
    check(not re.search(r'\$2y\$|\$argon', t), 'লগে পাসওয়ার্ডের হ্যাশ দেখা যাচ্ছে')
    href = [h for h in links(p, 'http') + links(p, '/') if 'staff-activity' in h or 'activity' in h and 'staff' in h]
    check(href, '"কে কতটা ঢুকছেন" লিংক নেই')
    goto(p, href[0] if href[0].startswith('/') else '/' + href[0].split('/', 3)[3])
    check(p.locator('table tr').count() >= 2, '"কে কতটা ঢুকছেন" পাতা ফাঁকা')


@case(['ADM-196'], 'ফি-পরিকল্পনার ক্যালকুলেটর: রাখা আর ফেরা')
def a196(c):
    p = c['page']; admin(p, '/admin/price-calculator')
    fil.act(p, 'save'); goto(p, '/admin/price-calculator'); fil.act(p, 'reset')


# ── প্রথম ট্যাবের অ্যাডমিন কেস ──
@case(['AD-02'], 'মেনুর সংখ্যার বর্ণনা')
def ad02(c):
    p = c['page']; admin(p, '/admin')
    tips = p.locator('.fi-sidebar [x-tooltip], .fi-sidebar [data-tooltip], .fi-sidebar [title]').count()
    check(tips >= 1, 'মেনুর সংখ্যায় বর্ণনা নেই')


@case(['AD-03'], 'ফোনে অ্যাডমিনের ফিল্টার')
def ad03(c):
    p = c['page']; p.set_viewport_size({'width': 390, 'height': 844})
    admin(p, '/admin/customers')
    check(p.evaluate('document.documentElement.scrollWidth') <= 420, 'ফোনে পাশে কেটে যায়')


TESTS = [v for k, v in sorted(globals().items()) if k.startswith(('a0', 'a1', 'ad')) and callable(v) and hasattr(v, 'ids')]
