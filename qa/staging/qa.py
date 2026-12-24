# Owner (24 Dec): run the test-case sheet's automatable cases against staging.dawat.cloud.
# Runs in GitHub Actions ("Staging QA"). Server-side checks go over SSH to /var/www/dawat-staging
# (refuses unless APP_ENV=staging). Writes qa-out/results.json and screenshots; prints only IDs and pass/fail.
import base64, json, os, re, subprocess, time, traceback
from playwright.sync_api import sync_playwright

BASE = os.environ.get('QA_BASE', 'https://staging.dawat.cloud').rstrip('/')
OUT = os.environ.get('QA_OUT', 'qa-out')
os.makedirs(OUT + '/shots', exist_ok=True)
SSH = os.environ.get('QA_SSH')
_auth = os.environ.get('STAGING_AUTH', '')  # staging sits behind basic auth ("user:password"); never printed
HTTP_CREDS = {'username': _auth.split(':', 1)[0], 'password': _auth.split(':', 1)[1]} if ':' in _auth else None  # "ssh -i … user@host" — empty = no server checks
ADMIN, CX, OPS = '01300000001', '01500000001', '01600000001'
COOK, CUST, RIDER = '01700000001', '01800000001', '01400000001'
PW = '123456'
BN = str.maketrans('০১২৩৪৫৬৭৮৯', '0123456789')
RESULTS = []


def srv(code):
    """Run PHP on staging with the app booted; returns stdout."""
    local = os.environ.get('QA_LOCAL_APP')
    if not SSH and not local:
        raise RuntimeError('no SSH')
    php = ("<?php require 'vendor/autoload.php'; $app = require 'bootstrap/app.php';"
           " $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();\n" + code)
    if local:
        import tempfile
        with tempfile.NamedTemporaryFile('w', suffix='.php', delete=False) as f:
            f.write(php)
        r = subprocess.run(['php', f.name], cwd=local, capture_output=True, text=True, timeout=180)
        os.unlink(f.name)
        if r.returncode != 0:
            raise RuntimeError('server: ' + (r.stderr or r.stdout)[-300:])
        return r.stdout.strip()
    b64 = base64.b64encode(php.encode()).decode()
    remote = ("cd /var/www/dawat-staging/current && grep -q '^APP_ENV=staging' .env && f=$(mktemp) && "
              f"echo {b64} | base64 -d > $f && php $f; rc=$?; rm -f $f; exit $rc")
    for _ in range(3):
        r = subprocess.run(SSH.split() + [remote], capture_output=True, text=True, timeout=180)
        if r.returncode != 255:
            break
        time.sleep(10)
    if r.returncode != 0:
        raise RuntimeError('server: ' + (r.stderr or r.stdout)[-300:])
    return r.stdout.strip()


def num(text):
    return [int(x.replace(',', '')) for x in re.findall(r'[\d,]+', text.translate(BN)) if x.replace(',', '')]


class Fail(Exception):
    pass


class NotApplicable(Exception):
    """The feature was taken out on purpose (e.g. F238 stickers) — the case is 'প্রযোজ্য নয়'."""


def check(cond, msg):
    if not cond:
        raise Fail(msg)


def case(ids, title, full=True):
    """full=True: passing this check passes the sheet case(s). False: it only proves a part (noted, not marked)."""
    def wrap(fn):
        def run(ctx):
            t0 = time.time()
            page = ctx['page']
            try:
                note = fn(ctx) or ''
                status = 'পাস'
            except Fail as e:
                status, note = 'ফেল', str(e)
            except NotApplicable as e:
                status, note = 'প্রযোজ্য নয়', str(e)
            except Exception as e:
                status, note = 'আটকে আছে', f'{type(e).__name__}: {str(e)[:300]}'
                if os.environ.get('QA_TRACE'):
                    import traceback
                    tb = [f for f in traceback.extract_tb(e.__traceback__) if 'staging' in f.filename]
                    note += ' @ ' + ' > '.join(f'{os.path.basename(f.filename)}:{f.lineno}' for f in tb[-3:])
            shot = None
            if status != 'পাস':
                shot = f'shots/{ids[0]}.png'
                try:
                    page.screenshot(path=f'{OUT}/{shot}', full_page=True)
                except Exception:
                    shot = None
            RESULTS.append({'ids': ids, 'title': title, 'status': status, 'note': note, 'full': full,
                            'shot': shot, 'secs': round(time.time() - t0, 1)})
            # the note too: the artifact may be out of reach; staging holds dummy data only, and no secret goes in a note
            print(f"{'/'.join(ids)}: {status}" + (f" — {note[:400]}" if note else ''), flush=True)
        run.ids = ids
        return run
    return wrap


# ── helpers ──
def goto(page, path, wait='networkidle'):
    r = page.goto(BASE + path, wait_until='domcontentloaded', timeout=90000)
    try:
        page.wait_for_load_state(wait, timeout=20000)
    except Exception:
        pass
    return r


def app_login(page, phone):
    if os.environ.get('QA_LOCAL_APP'):  # local copy: forget the last codes (staging lets test numbers ask any time)
        srv("App\\Models\\OtpCode::query()->delete(); Illuminate\\Support\\Facades\\Cache::flush();")
    page.context.clear_cookies()
    goto(page, '/login')
    page.evaluate("() => { try { localStorage.clear(); sessionStorage.clear(); } catch(e){} }")
    goto(page, '/login')
    page.wait_for_selector('#phone', timeout=20000)
    page.fill('#phone', phone)
    page.click('button[type=submit]')
    page.wait_for_selector('#code', timeout=20000)
    page.fill('#code', '123456')
    page.click('button[type=submit]')
    page.wait_for_url(lambda u: '/login' not in u, timeout=40000, wait_until='commit')
    page.wait_for_load_state('networkidle')


_ADMIN_COOKIES = {}


def admin_login(page, who):
    """Filament lets one address try to log in only a few times a minute, so reuse a session per person."""
    page.context.clear_cookies()
    if who in _ADMIN_COOKIES:
        page.context.add_cookies(_ADMIN_COOKIES[who])
        goto(page, '/admin')
        if '/admin/login' not in page.url:
            return
        page.context.clear_cookies()
    goto(page, '/admin/login')
    page.fill('input[id$="email"]', who)
    page.fill('input[type=password]', PW)
    page.click('button[type=submit]')
    page.wait_for_url(lambda u: '/admin/login' not in u, timeout=40000, wait_until='commit')
    page.wait_for_load_state('networkidle')
    _ADMIN_COOKIES[who] = page.context.cookies()


def body(page):
    return page.locator('body').inner_text()


def no_error(page, where):
    t = body(page)
    for bad in ['Server Error', 'Internal Server Error', 'Whoops', 'SQLSTATE', 'ইন্টারনেট সংযোগ পাওয়া যাচ্ছে না', 'Page Expired']:
        check(bad not in t, f'{where}: "{bad}" দেখাচ্ছে')


def nav_labels(page):
    return [x.strip() for x in page.locator('.fi-sidebar-nav a, .fi-sidebar-item a, nav a').all_inner_texts() if x.strip()]


# ── ওয়েবসাইট ──
@case(['WEB-01'], 'হোম পেজ লগইন ছাড়া')
def t_home(c):
    p = c['page']; p.context.clear_cookies()
    r = goto(p, '/')
    check(r.status == 200, f'HTTP {r.status}')
    no_error(p, 'হোম')
    t = body(p)
    for w in ['রান্না করে আয়', 'দুপুরের খাবার']:
        check(w in t, f'"{w}" নেই')
    check(p.evaluate('document.documentElement.scrollWidth') <= 400, 'ফোনের পর্দায় পাশে কেটে যায়')


@case(['WEB-16'], 'গোপনীয়তা নীতি')
def t_privacy(c):
    p = c['page']; r = goto(p, '/privacy')
    check(r.status == 200, f'HTTP {r.status}'); check('তথ্য' in body(p), 'লেখা নেই')


@case(['WEB-17'], 'এলাকার পাতা ও /lunch')
def t_area(c):
    p = c['page']
    for path in ['/area/uttar-badda', '/lunch']:
        r = goto(p, path); check(r.status == 200, f'{path}: HTTP {r.status}'); no_error(p, path)


@case(['XW-02'], '/about, /rannaghor, sitemap, robots')
def t_seo(c):
    p = c['page']
    for path in ['/about', '/rannaghor', '/robots.txt']:
        r = goto(p, path, 'domcontentloaded'); check(r.status == 200, f'{path}: HTTP {r.status}')
    r = p.request.get(BASE + '/sitemap.xml'); check(r.status == 200 and '/area/' in r.text(), 'sitemap-এ এলাকার পাতা নেই')


@case(['XW-03'], 'ভুল ঠিকানা')
def t_404(c):
    p = c['page']
    r = p.request.get(BASE + '/area/xyz-nai'); check(r.status == 404, f'/area/xyz-nai: HTTP {r.status} (৪০৪ হওয়ার কথা)')
    goto(p, '/kichu-nei-ekhane'); check('পাওয়া যায়নি' in body(p), 'অ্যাপের "পাতা পাওয়া যায়নি" দেখায় না')


@case(['XW-06'], '/app পাতা')
def t_app(c):
    p = c['page']; r = goto(p, '/app'); check(r.status == 200, f'HTTP {r.status}'); no_error(p, '/app')
    q = p.request.get(BASE + '/app/qr.svg'); check(q.status == 200 and '<svg' in q.text(), 'QR নেই')


@case(['WEB-19'], 'লগইন ছাড়া ক্যালকুলেটর')
def t_calc(c):
    p = c['page']; r = goto(p, '/calculator'); check(r.status == 200, f'HTTP {r.status}')
    check(p.locator('input[name="d[]"]:checked').count() >= 1, 'শুরুতে কিছু বাছা নেই')
    check('দামের হিসাব' in body(p), '"দামের হিসাব" নেই')
    goto(p, '/dam'); check('/calculator' in p.url, '/dam থেকে /calculator-এ যায় না')


def bill_numbers(p):
    rows = {}
    for tr in p.locator('#result table.bill tr').all():
        tds = tr.locator('td').all_inner_texts()
        if len(tds) == 2:
            v = num(tds[1]); rows[tds[0].split('\n')[0].strip()] = v[0] if v else None
    return rows


@case(['WEB-20', 'WEB-21'], 'ক্যালকুলেটরে খাবার বাছলে হিসাব বদলায় ও মেলে')
def t_calc2(c):
    p = c['page']; goto(p, '/calculator?d[]=0')
    boxes = p.locator('input[name="d[]"]')
    check(boxes.count() >= 3, 'খাবারের তালিকা নেই')
    boxes.nth(0).check(); boxes.nth(2).check()
    sel = p.locator('select[name=area]')
    if sel.locator('option').count() > 1:
        sel.select_option(index=1)
    p.wait_for_timeout(2500)
    rows = bill_numbers(p)
    total = next((v for k, v in rows.items() if 'আপনি দেবেন' in k), None)
    food = next((v for k, v in rows.items() if 'খাবারের দাম' in k), None)
    box = next((v for k, v in rows.items() if 'বক্স' in k), 0) or 0
    deliv = next((v for k, v in rows.items() if 'ডেলিভারি' in k), None)
    cost = next((v for k, v in rows.items() if 'মোট রান্নার খরচ' in k), None)
    work = next((v for k, v in rows.items() if 'পরিশ্রম' in k), None)
    check(None not in (total, food, deliv, cost, work), f'হিসাবের লাইন নেই: {rows}')
    check(cost + work == food, f'রান্নার খরচ {cost} + পরিশ্রম {work} ≠ খাবারের দাম {food}')
    check(abs(food + box + deliv - total) <= 1, f'খাবার {food} + বক্স {box} + ডেলিভারি {deliv} ≠ মোট {total}')
    return f'খাবার ৳{food} + বক্স ৳{box} + ডেলিভারি ৳{deliv} = ৳{total}'


@case(['WEB-22'], 'ক্যালকুলেটরে কিছু না বাছলে')
def t_calc3(c):
    p = c['page']; goto(p, '/calculator?d[]=0'); check('অন্তত একটা খাবার' in body(p), 'বার্তা নেই')


@case(['WEB-06'], 'ভুল নম্বরে লগইন')
def t_badphone(c):
    p = c['page']; p.context.clear_cookies(); goto(p, '/login')
    p.fill('#phone', '0170000001'); p.click('button[type=submit]'); p.wait_for_timeout(2000)
    check(not p.locator('#code').count(), 'ভুল নম্বরেও কোড চাইল'); check('/login' in p.url, 'লগইন পাতা থেকে সরে গেল')


def people():
    """A cook, a regular customer and a delivery man of today's set (journey demo), by phone."""
    if 'people' not in PEOPLE:
        PEOPLE['people'] = json.loads(srv("""
          $cook = App\\Models\\Kitchen::where('status','approved')->whereHas('user', fn($q) => $q->where('phone','like','017%'))->with('user')->orderBy('id')->first()?->user?->phone;
          $cust = App\\Models\\Order::whereDate('service_date', today())->whereNotNull('customer_id')->with('customer.user')->orderBy('id')->get()->map(fn($o) => $o->customer?->user?->phone)->filter(fn($p) => str_starts_with((string) $p, '018'))->first();
          $rider = App\\Models\\User::role('shahidar')->where('phone','like','014%')->orderBy('phone')->value('phone');
          echo json_encode(['cook' => $cook, 'cust' => $cust, 'rider' => $rider]);"""))
    return PEOPLE['people']


PEOPLE = {}


@case(['WEB-05'], 'তিন ভূমিকার লগইন ঠিক অ্যাপে')
def t_logins(c):
    p = c['page']; got = []; pp = people()
    for phone, path in [(pp['cook'], '/cook'), (pp['cust'], '/regular'), (pp['rider'], '/shahidar')]:
        app_login(p, phone); got.append(p.url.replace(BASE, ''))
        check(p.url.replace(BASE, '').startswith(path), f'{phone} লগইনে {p.url} খুলল ({path} হওয়ার কথা)')
        no_error(p, phone)
    return ', '.join(got)


@case(['WEB-07'], '+880 নম্বরে লগইন')
def t_plus880(c):
    p = c['page']; ph = people()['cook']; app_login(p, f'+880 {ph[1:5]}-{ph[5:]}'); check(p.url.replace(BASE, '').startswith('/cook'), f'{p.url}')


@case(['XW-08'], 'নতুন নম্বরে কোড ছাড়া অ্যাকাউন্ট')
def t_newacct(c):
    p = c['page']; phone = '018999999' + time.strftime('%M')[-2:]
    srv(f"App\\Models\\User::where('phone','{phone}')->forceDelete();")
    p.context.clear_cookies(); goto(p, '/login'); p.fill('#phone', phone); p.click('button[type=submit]')
    p.wait_for_timeout(4000)
    out = srv(f"$u=App\\Models\\User::where('phone','{phone}')->first(); echo $u ? 'yes '.($u->phone_verified_at ? 'verified' : 'unverified') : 'no';")
    check(out.startswith('yes'), f'অ্যাকাউন্ট খোলেনি ({out})')
    return out


def pages_load(p, paths, who):
    bad = []
    for path in paths:
        goto(p, path)
        if '/login' in p.url:
            bad.append(f'{path}: লগইনে ফেরত গেল')
            continue
        t = body(p)
        if any(b in t for b in ['Server Error', 'SQLSTATE', 'ইন্টারনেট সংযোগ পাওয়া যাচ্ছে না', 'পাওয়া যায়নি']):
            bad.append(f'{path}: ভুল দেখাচ্ছে')
    check(not bad, f'{who}: ' + '; '.join(bad))
    return f'{len(paths)}টা পাতা খোলে'


@case(['CK-02'], 'গৃহিণীর সব ট্যাব খোলে')
def t_cook_pages(c):
    p = c['page']; app_login(p, people()['cook'])
    return pages_load(p, ['/cook', '/cook/today', '/cook/price', '/cook/money', '/cook/paid', '/cook/settings', '/cook/prices', '/history', '/notifications', '/account'], 'গৃহিণী')


@case(['CU-01', 'XW-14', 'GN-01'], 'গ্রাহকের সব পাতা খোলে', full=False)
def t_cust_pages(c):
    p = c['page']; app_login(p, people()['cust'])
    return pages_load(p, ['/regular', '/regular/money', '/regular/paid', '/regular/settings', '/history', '/notifications', '/account'], 'গ্রাহক')


@case(['DM-01'], 'ডেলিভারি ম্যানের সব পাতা খোলে', full=False)
def t_dm_pages(c):
    p = c['page']; app_login(p, people()['rider'])
    return pages_load(p, ['/shahidar', '/shahidar/boxes', '/shahidar/cash', '/shahidar/income', '/shahidar/people', '/shahidar/all', '/notifications'], 'ডেলিভারি ম্যান')


# ── দাম সব জায়গায় একই ──
@case(['MN-01', 'CU-02'], 'আজকের বক্সের দাম গ্রাহক আর অ্যাডমিনের পাতায় একই', full=False)
def t_prices(c):
    p = c['page']
    raw = srv("""$o = App\\Models\\Order::whereDate('service_date', today())->whereNotIn('status', ['cancelled'])->whereNull('office_drop_id')->whereHas('customer', fn ($q) => $q->where('billing', 'each'))->with(['customer.user','kitchen.user','shahidar'])->latest('id')->get()
      ->first(fn ($o) => $o->customer?->user && $o->kitchen?->user && $o->shahidar);
      if (! $o) { echo '{}'; return; }
      echo json_encode(['cust' => $o->customer->user->phone, 'cook' => $o->kitchen->user->phone, 'rider' => $o->shahidar->phone ?? null,
        'total' => $o->totalPaisa(), 'id' => $o->id]);""")
    o = json.loads(raw or '{}')
    check(o, 'আজকের কোনো বক্স নেই (ডেমো সেট বসেছে কিনা দেখুন)')
    pay = round(o['total'] / 100)
    app_login(p, o['cust']); goto(p, '/regular')
    seen_c = num(body(p))
    found_c = any(abs(v - pay) <= 1 for v in seen_c)
    note = f"গ্রাহক {o['cust']}: হিসাবে ৳{pay}"
    check(found_c, note + ' — গ্রাহকের "আজ" পাতায় এই টাকা নেই')
    admin_login(p, ADMIN); goto(p, f"/admin/orders/{o['id']}")
    check(any(abs(v - pay) <= 1 for v in num(body(p))), note + f" — অ্যাডমিনের বক্সের পাতায় (#{o['id']}) এই টাকা নেই")
    return note + '; গ্রাহকের "আজ" আর অ্যাডমিনের বক্সের পাতায় মেলে (ডেলিভারি ম্যানের কার্ডে তোলার আগে দাম দেখায় না)'


# ── অ্যাডমিন ──
ADMIN_PAGES = ['/admin', '/admin/pairings', '/admin/my-tasks', '/admin/staff-tasks', '/admin/orders', '/admin/posts', '/admin/dispatch',
               '/admin/customers', '/admin/kitchens', '/admin/shahidars', '/admin/shahidar-applications', '/admin/companies', '/admin/import-people',
               '/admin/taka/control', '/admin/taka/money', '/admin/taka/cash-box', '/admin/taka/reconcile', '/admin/taka/bills', '/admin/taka/history',
               '/admin/ops-cash', '/admin/ops-head-income', '/admin/area-manager-boxes', '/admin/offers', '/admin/offer-candidates', '/admin/facebook-menu',
               '/admin/ad-leads', '/admin/qr-codes', '/admin/zones', '/admin/cx-issues', '/admin/call-list', '/admin/messenger', '/admin/call-recordings',
               '/admin/bot-facts', '/admin/bot-fact-changes', '/admin/phone-contacts', '/admin/stats', '/admin/badda-ads', '/admin/delivery-quality',
               '/admin/round-routes', '/admin/status', '/admin/cook-fees', '/admin/delivery-fees', '/admin/prices/meal-calculator', '/admin/prices/meal-ingredients',
               '/admin/prices/meal-dishes', '/admin/prices/price-guides', '/admin/cutoffs', '/admin/contact-info', '/admin/store-review', '/admin/areas',
               '/admin/tags', '/admin/staff', '/admin/staff-roles', '/admin/users', '/admin/activity-log', '/admin/staff-activity', '/admin/reports',
               '/admin/price-calculator']


@case(['AD-01'], 'অ্যাডমিন লগইন ও মেনুর ভাগ')
def t_admin_login(c):
    p = c['page']; admin_login(p, ADMIN); no_error(p, 'ড্যাশবোর্ড')
    t = body(p)
    for g in ['আজকের কাজ', 'মানুষ', 'অ্যাকাউন্টস']:
        check(g in t, f'মেনুর ভাগ "{g}" নেই')


@case(['ADM-007'], f'অ্যাডমিনের সব {len(ADMIN_PAGES)}টা পাতা খোলে', full=False)
def t_admin_pages(c):
    p = c['page']; admin_login(p, ADMIN); bad = []; slow = []
    for path in ADMIN_PAGES:
        t0 = time.time()
        r = goto(p, path)
        secs = time.time() - t0
        if r is None or r.status >= 400:
            bad.append(f'{path} HTTP {r.status if r else "?"}'); continue
        t = body(p)
        if any(b in t for b in ['Server Error', 'SQLSTATE', 'Whoops']):
            bad.append(f'{path} ভুল')
        if secs > 8:
            slow.append(f'{path} {secs:.0f}s')
    check(not bad, '; '.join(bad))
    return 'সব খোলে' + (('; ধীর: ' + ', '.join(slow)) if slow else '')


@case(['ADM-009', 'AD-29', 'TM-14'], 'CX অ্যাডমিন-শুধু পাতায় ঢুকতে পারেন না')
def t_cx_forbidden(c):
    p = c['page']; admin_login(p, CX); bad = []
    for path in ['/admin/offers', '/admin/staff-tasks', '/admin/price-calculator', '/admin/taka/cash-box', '/admin/staff', '/admin/cutoffs']:
        r = goto(p, path)
        if r and r.status < 400 and 'admin/login' not in p.url:
            bad.append(path)
    check(not bad, 'CX ঢুকতে পারছেন: ' + ', '.join(bad))


@case(['CX-01'], 'CX-এর মেনু')
def t_cx_menu(c):
    p = c['page']; admin_login(p, CX); t = body(p)
    for w in ['সমস্যা ও অনুরোধ', 'অ্যাডের লিড', 'আমার কাজ']:
        check(w in t, f'"{w}" নেই')
    for w in ['টাকার নিয়ন্ত্রণ', 'ক্যাশবাক্স', 'সময়সীমা', 'টিমের কাজ']:
        check(w not in t, f'"{w}" দেখা যাচ্ছে (থাকার কথা নয়)')


@case(['OH-01'], 'অপারেশন হেডের মেনু')
def t_oh_menu(c):
    p = c['page']; admin_login(p, OPS); t = body(p)
    for w in ['রাইডার বণ্টন', 'আমার কাজ']:
        check(w in t, f'"{w}" নেই')
    for w in ['টাকার নিয়ন্ত্রণ', 'ক্যাশবাক্স', 'অফার কাকে দেবেন', 'টিমের কাজ']:
        check(w not in t, f'"{w}" দেখা যাচ্ছে (থাকার কথা নয়)')


PARTS = ['contacts', 'kitchens', 'customers', 'orders', 'shahidars', 'money', 'import', 'reports', 'stats', 'dispatch', 'cutoffs', 'facebook', 'cx']


def make_part_tests():
    out = []
    for i, key in enumerate(PARTS, 1):
        @case([f'PM-{i:02d}'], f'শুধু "{key}" ভাগের স্টাফ')
        def t(c, key=key, i=i):
            p = c['page']; phone = f'015000000{50 + i}'
            info = json.loads(srv(f"""
              $role = Spatie\\Permission\\Models\\Role::findOrCreate('QA ভাগ {key}', 'web');
              $role->syncPermissions([Spatie\\Permission\\Models\\Permission::findOrCreate(App\\Support\\AdminFeatures::PREFIX.'{key}', 'web')]);
              $u = App\\Models\\User::firstOrCreate(['phone' => '{phone}'], ['name' => 'QA স্টাফ {key}', 'email' => 'qa-{key}@dawat.test', 'password' => '{PW}']);
              $u->forceFill(['password' => '{PW}'])->save(); $u->syncRoles([$role]);
              $allowed = []; $blocked = [];
              foreach (array_keys(App\\Support\\AdminMenu::items()) as $cls) {{
                if (! method_exists($cls, 'getUrl')) continue;
                try {{ $url = parse_url($cls::getUrl(), PHP_URL_PATH); }} catch (Throwable $e) {{ continue; }}
                auth()->setUser($u->fresh());
                ($cls::canAccess() ? $allowed[] = $url : $blocked[] = $url);
              }}
              echo json_encode(['allowed' => $allowed, 'blocked' => $blocked]);"""))
            admin_login(p, phone); bad = []
            for path in info['allowed'][:12]:
                r = goto(p, path)
                if not r or r.status >= 400:
                    bad.append(f'খোলে না: {path}')
            for path in info['blocked'][:8]:
                r = goto(p, path)
                if r and r.status < 400 and 'admin/login' not in p.url:
                    bad.append(f'ঢোকা যায়: {path}')
            check(not bad, '; '.join(bad))
            return f"{len(info['allowed'])}টা খোলে, {len(info['blocked'])}টা বন্ধ (প্রথম ১২/৮ দেখা)"
        out.append(t)
    return out


# ── টিমের কাজ ──
@case(['TM-03', 'TM-04', 'TM-05'], 'কর্মী অনলাইন হয়ে কাজ শুরু ও শেষ করেন', full=False)
def t_tasks(c):
    p = c['page']
    ids = json.loads(srv(f"""$a = App\\Models\\User::where('phone','{ADMIN}')->first(); $u = App\\Models\\User::where('phone','{CX}')->first();
      App\\Models\\StaffTask::where('user_id',$u->id)->where('title','like','QA %')->delete(); App\\Models\\StaffSession::where('user_id',$u->id)->delete();
      $t = App\\Services\\Staff\\StaffTasks::assign($u, App\\Services\\Staff\\StaffTasks::today(), "QA ফোন করা\\nQA পিন নেওয়া", $a);
      echo json_encode($t->pluck('id'));"""))
    admin_login(p, CX); goto(p, '/admin/my-tasks')
    check('QA ফোন করা' in body(p), 'দেওয়া কাজ "আমার কাজ"-এ নেই')
    p.get_by_role('button', name='অনলাইন — কাজ শুরু').first.click(); p.wait_for_timeout(2500)
    check('অনলাইন,' in body(p), 'অনলাইন হয়নি')
    p.get_by_role('button', name='শুরু করলাম').first.click(); p.wait_for_timeout(2500)
    p.get_by_role('button', name='শেষ', exact=True).first.click(); p.wait_for_timeout(2500)
    st = srv(f"echo json_encode(App\\Models\\StaffTask::whereIn('id', {json.dumps(ids)})->orderBy('position')->pluck('status')); echo ' '; echo App\\Models\\StaffTaskUpdate::whereIn('staff_task_id', {json.dumps(ids)})->count();")
    check('"done"' in st, f'কাজ শেষ হয়নি ({st})')
    p.get_by_role('button', name='অফলাইন — বিরতি / শেষ').first.click(); p.wait_for_timeout(2000)
    check('অফলাইন' in body(p), 'অফলাইন হয়নি')
    return st


@case(['TM-08', 'TM-11'], 'অ্যাডমিনের বোর্ড আর আগের দিনের কাজ লালে')
def t_board(c):
    p = c['page']
    srv(f"""$a = App\\Models\\User::where('phone','{ADMIN}')->first(); $u = App\\Models\\User::where('phone','{CX}')->first();
      $y = now('Asia/Dhaka')->subDay()->toDateString();
      App\\Services\\Staff\\StaffTasks::assign($u, $y, "QA গতকালের বাকি কাজ", $a);
      echo App\\Services\\Staff\\StaffTasks::carryForward();""")
    admin_login(p, ADMIN); goto(p, '/admin/staff-tasks'); t = body(p)
    check('QA গতকালের বাকি কাজ' in t, 'আগের দিনের কাজ আজকের তালিকায় আসেনি')
    check('আগের দিনের' in t, '"আগের দিনের" চিহ্ন নেই')
    check('কাজের সময়' in t, 'কর্মীর কার্ড নেই')


@case(['WEB-15'], 'অফিস লাঞ্চের ফর্ম জমা')
def t_office(c):
    p = c['page']; p.context.clear_cookies(); goto(p, '/office?src=wa')
    phone = '018999998' + time.strftime('%S')[-2:]
    inputs = p.locator('form input:visible, form select:visible, form textarea:visible')
    check(inputs.count() >= 3, 'ফর্ম নেই')
    for el in inputs.all():
        tag = el.evaluate('e => e.tagName'); typ = (el.get_attribute('type') or '').lower(); name = el.get_attribute('name') or ''
        if name in ('website', 'src'):
            continue
        if tag == 'SELECT':
            el.select_option(index=1)
        elif typ in ('radio', 'checkbox'):
            try: el.check()
            except Exception: pass
        elif 'phone' in name or typ == 'tel':
            el.fill(phone)
        elif typ == 'number':
            el.fill('5')
        elif typ == 'date':
            el.fill(time.strftime('%Y-%m-%d'))
        elif typ not in ('hidden', 'submit'):
            el.fill('QA টেস্ট')
    p.locator('form button[type=submit], form input[type=submit]').first.click()
    p.wait_for_timeout(4000)
    out = srv(f"$l = App\\Models\\FormLead::where('phone','{phone}')->latest('id')->first(); echo $l ? 'yes '.$l->campaign_name : 'no';")
    check(out.startswith('yes'), f'লিড আসেনি ({out})')
    return out


# ── সারাদিনের কাজ (round 2): staging-এর সময়সীমা সারাদিন খোলা রেখে ──
WIDE = {'cook_tomorrow_from': '00:00', 'cook_tomorrow_until': '23:59', 'menu_reminder': '23:50', 'menu_until': '23:55',
        'customer_tomorrow_until': '23:59', 'menu_publish': '07:00', 'ready_lunch_from': '07:30', 'ready_lunch_to': '23:59',
        'ready_dinner_from': '07:30', 'ready_dinner_to': '23:59'}


def widen_times():
    """Owner (24 Dec, 22:04): open every window on staging so the day's work can be tested at any hour."""
    out = srv("$old = App\\Services\\Settings\\Cutoffs::all(); $a = App\\Models\\User::where('phone','" + ADMIN + "')->first();"
              " $err = App\\Services\\Settings\\Cutoffs::save(json_decode('" + json.dumps(WIDE) + "', true), $a);"
              " echo json_encode(['old' => $old, 'errors' => $err, 'now' => App\\Services\\Settings\\Cutoffs::all()]);")
    print('times: ' + out, flush=True)
    return json.loads(out)


def app_confirm(p, *labels):
    p.wait_for_timeout(600)
    for l in labels:
        b = p.get_by_role('button', name=l, exact=True)
        if b.count():
            b.last.click(); p.wait_for_load_state('networkidle'); p.wait_for_timeout(1200)
            return True
    return False


def admin_confirm(p):
    p.wait_for_selector('.fi-modal-window', timeout=15000)
    p.locator('.fi-modal-window .fi-modal-footer-actions button').last.click()
    p.wait_for_timeout(2500)


HOME = {}


def home_box():
    if 'o' not in HOME:
        HOME['o'] = json.loads(srv("""$o = App\\Models\\Order::whereDate('service_date', today())->where('meal_slot','lunch')->where('status','booked')
          ->whereNull('office_drop_id')->whereHas('customer', fn ($q) => $q->where('billing','each'))->with(['customer.user','kitchen.user','shahidar'])->orderBy('id')->get()
          ->first(fn ($o) => $o->shahidar && $o->kitchen?->user);
          echo $o ? json_encode(['id' => $o->id, 'code' => $o->delivery_code, 'cust' => $o->customer->user->name, 'cust_phone' => $o->customer->user->phone,
            'cook' => $o->kitchen->user->phone, 'rider' => $o->shahidar->phone, 'total' => $o->totalPaisa()]) : '{}';"""))
    return HOME['o']


def order_state(oid):
    return json.loads(srv(f"$o = App\\Models\\Order::find({oid}); echo json_encode(['status' => $o->status->value, 'ready' => (bool) $o->ready_at, 'paid' => (bool) ($o->paid_at ?? $o->customer_paid_at), 'handover' => $o->handover_id]);"))


@case(['CK-11'], 'গৃহিণী "খাবার তৈরি" চাপেন')
def t_ready(c):
    p = c['page']; o = home_box(); check(o, 'বাসার নগদের বক্স নেই')
    app_login(p, o['cook']); goto(p, '/cook')
    b = p.get_by_role('button', name='খাবার তৈরি').first
    check(b.count(), '"খাবার তৈরি" বাটন নেই')
    b.click(); app_confirm(p, 'হ্যাঁ, তৈরি', 'হ্যাঁ')
    st = order_state(o['id'])
    check(st['ready'], f'বক্স রেডি হয়নি ({st})')
    return f"বক্স #{o['id']} রেডি"


def rider_card(p, name, has):
    return p.locator('div').filter(has_text=name).filter(has=has).last


@case(['DM-04', 'DM-05'], 'ডেলিভারি ম্যান বক্স তোলেন, ভুল কোডে হয় না, ঠিক কোডে দেন, টাকা নেন')
def t_deliver(c):
    p = c['page']; o = home_box(); check(o, 'বাসার নগদের বক্স নেই')
    app_login(p, o['rider']); goto(p, '/shahidar')
    pick = p.get_by_role('button', name='গৃহিণীর কাছ থেকে বক্স তুলেছি')
    card = rider_card(p, o['cust'], pick)
    check(card.count(), f"{o['cust']}-এর কার্ডে \"তুলেছি\" বাটন নেই")
    card.get_by_role('button', name='গৃহিণীর কাছ থেকে বক্স তুলেছি').first.click(); app_confirm(p, 'হ্যাঁ, তুলেছি', 'হ্যাঁ')
    st = order_state(o['id']); check(st['status'] == 'picked_up', f'তোলা হয়নি ({st})')
    goto(p, '/shahidar')
    inp_sel = p.locator('input[placeholder="••••"]')
    card = rider_card(p, o['cust'], inp_sel)
    check(card.count(), 'কোড লেখার ঘর নেই')
    wrong = '0000' if o['code'] != '0000' else '1111'
    card.locator('input[placeholder="••••"]').first.fill(wrong)
    card.get_by_role('button', name='কোড দিয়ে বক্স দিয়েছি').first.click(); p.wait_for_timeout(2500)
    st = order_state(o['id']); check(st['status'] == 'picked_up', f'ভুল কোডেও দেওয়া হয়ে গেল ({st})')
    goto(p, '/shahidar'); card = rider_card(p, o['cust'], p.locator('input[placeholder="••••"]'))
    card.locator('input[placeholder="••••"]').first.fill(o['code'])
    cash = card.get_by_text('টাকা পেয়েছি', exact=False)
    if cash.count():
        cash.first.click()
    card.get_by_role('button', name='কোড দিয়ে বক্স দিয়েছি').first.click(); p.wait_for_timeout(3000)
    st = order_state(o['id']); check(st['status'] == 'delivered', f'পৌঁছেছে হয়নি ({st})')
    return f"বক্স #{o['id']}: ভুল কোডে আটকায়, ঠিক কোডে পৌঁছেছে"


@case(['JR-05'], 'গ্রাহকের পাতায় বক্স পৌঁছেছে দেখায়', full=False)
def t_cust_after(c):
    p = c['page']; o = home_box(); check(o, 'বাসার বক্স নেই')
    app_login(p, o['cust_phone']); goto(p, '/regular')
    t = body(p); check('পৌঁছেছে' in t or 'পৌঁছে' in t, 'গ্রাহকের "আজ" পাতায় "পৌঁছেছে" নেই')


@case(['DM-09', 'DM-11', 'JR-06'], 'অফিস রাউন্ড: রওনা, বাসায় বাসায় বক্স নেওয়া, অফিসে কোড দিয়ে বুঝিয়ে দেওয়া')
def t_round(c):
    p = c['page']
    info = json.loads(srv("""foreach (App\\Models\\Kitchen::whereIn('id', App\\Models\\Order::whereDate('service_date', today())->whereNull('ready_at')->where('status','booked')->where('meal_slot','lunch')->whereNotNull('office_drop_id')->pluck('kitchen_id'))->get() as $k) {
        try { app(App\\Services\\Kitchens\\CookActions::class)->ready($k, App\\Enums\\MealSlot::Lunch, null); } catch (Throwable $e) {} }
      $d = App\\Models\\OfficeDrop::whereDate('service_date', today())->where('meal_slot','lunch')->whereNull('delivered_at')->with('company')->orderBy('id')->get()
        ->first(fn ($d) => App\\Models\\Order::where('office_drop_id', $d->id)->whereNotNull('shahidar_id')->exists());
      $r = $d ? App\\Models\\User::find(App\\Models\\Order::where('office_drop_id', $d->id)->whereNotNull('shahidar_id')->value('shahidar_id')) : null;
      echo $d ? json_encode(['id' => $d->id, 'code' => $d->code, 'office' => $d->company->name, 'rider' => $r->phone]) : '{}';"""))
    check(info, 'আজ কোনো অফিসের ট্রিপ নেই')
    app_login(p, info['rider']); goto(p, f"/shahidar/round/{info['id']}")
    p.wait_for_selector('#next-title, #office-title', timeout=20000)
    p.context.grant_permissions(['geolocation']); p.context.set_geolocation({'latitude': 23.7866, 'longitude': 90.4255})
    go = p.get_by_role('button', name='রওনা দিচ্ছি')
    if go.count():
        go.first.click(); p.wait_for_load_state('networkidle'); p.wait_for_timeout(1500)
    n = 0
    for _ in range(12):
        pick = p.locator('button').filter(has_text='বক্স নিয়েছি')
        if not pick.count():
            break
        pick.first.click(); app_confirm(p, 'হ্যাঁ'); n += 1; p.wait_for_timeout(1500)
    check(n >= 1, 'একটাও বাসায় "বক্স নিয়েছি" করা যায়নি')
    hb = p.get_by_role('button', name='বক্স বুঝিয়ে দিচ্ছি')
    if hb.count():
        hb.first.click(); p.wait_for_timeout(1500)
    inp = p.locator('input[inputmode=numeric][maxlength="4"]').first
    inp.fill(info['code'])
    if p.get_by_text('নগদ পেয়েছি').count():
        p.get_by_text('নগদ পেয়েছি').first.click()
    p.get_by_role('button', name='বুঝিয়ে দিয়েছি').first.click(); p.wait_for_timeout(3000)
    done = srv(f"$d = App\\Models\\OfficeDrop::find({info['id']}); echo ($d->delivered_at ? 'yes' : 'no').' '.App\\Models\\Order::where('office_drop_id',{info['id']})->where('status','delivered')->count().'/'.App\\Models\\Order::where('office_drop_id',{info['id']})->count();")
    check(done.startswith('yes'), f'অফিসে বুঝিয়ে দেওয়া হয়নি ({done})')
    return f"{info['office']}: {n}টা বাসা থেকে নেওয়া, বক্স পৌঁছেছে {done.split()[1]}"


@case(['DM-14', 'OH-04', 'OH-05', 'MN-11'], 'নগদ: ডেলিভারি ম্যান → অপারেশন হেড → দাওয়াত')
def t_cash(c):
    p = c['page']; o = home_box(); check(o, 'বাসার বক্স নেই')
    app_login(p, o['rider']); goto(p, '/shahidar/cash')
    give = p.locator('button').filter(has_text='দিলাম')
    check(give.count(), '"…-কে ৳… দিলাম" বাটন নেই (হাতে নগদ নেই?)')
    give.first.click(); app_confirm(p, 'হ্যাঁ, দিয়েছি', 'হ্যাঁ')
    h = json.loads(srv(f"$r = App\\Models\\User::where('phone','{o['rider']}')->first(); $h = App\\Models\\CashHandover::where('from_user_id',$r->id)->latest('id')->first(); echo json_encode($h ? ['id' => $h->id, 'amount' => $h->amount_paisa, 'to' => App\\Models\\User::find($h->to_user_id)?->phone, 'confirmed' => (bool) $h->confirmed_at] : []);"))
    check(h, 'অপারেশন হেডকে দেওয়ার খাতা হয়নি')
    admin_login(p, h['to']); goto(p, '/admin/ops-cash')
    p.get_by_role('button', name='বুঝে পেয়েছি').first.click(); admin_confirm(p)
    ok = srv(f"echo App\\Models\\CashHandover::find({h['id']})->confirmed_at ? 'yes' : 'no';")
    check(ok == 'yes', 'অপারেশন হেড "বুঝে পেয়েছি" দিলেও হয়নি')
    goto(p, '/admin/ops-cash')
    p.get_by_role('button', name='দাওয়াতকে দিলাম').first.click(); admin_confirm(p)
    d = srv(f"$head = App\\Models\\User::where('phone','{h['to']}')->first(); $x = App\\Models\\CashHandover::where('from_user_id',$head->id)->whereNull('to_user_id')->latest('id')->first(); echo $x ? $x->amount_paisa : 'none';")
    check(d != 'none', 'দাওয়াতকে দেওয়ার খাতা হয়নি')
    return f"৳{h['amount'] // 100} ডেলিভারি ম্যান → {h['to']} → দাওয়াত (৳{int(d) // 100})"


TESTS = [t_home, t_privacy, t_area, t_seo, t_404, t_app, t_calc, t_calc2, t_calc3, t_badphone, t_logins, t_plus880, t_newacct,
         t_cook_pages, t_cust_pages, t_dm_pages, t_prices, t_admin_login, t_admin_pages, t_cx_forbidden, t_cx_menu, t_oh_menu,
         *make_part_tests(), t_tasks, t_board, t_office,
         t_ready, t_deliver, t_cust_after, t_round, t_cash]


def main():
    only = set(filter(None, os.environ.get('QA_ONLY', '').split(',')))
    if os.environ.get('QA_WIDE_TIMES') == '1':
        widen_times()
    if re.fullmatch(r'\d+:\d+', os.environ.get('QA_BOX', '')):  # owner (24 Dec): box price on staging, "paisa:cook_pct"
        paisa, pct = os.environ['QA_BOX'].split(':')
        print('box: ' + srv(f"$a = App\\Models\\User::where('phone','{ADMIN}')->first(); App\\Models\\AppSetting::put(App\\Services\\Money\\BoxCost::KEY, ['paisa' => {int(paisa)}, 'cook_pct' => {int(pct)}], $a);"
                            " echo json_encode(App\\Services\\Money\\BoxCost::setting() + App\\Services\\Money\\BoxCost::perPlate());"), flush=True)
    with sync_playwright() as pw:
        b = pw.chromium.launch()
        suite = os.environ.get('QA_SUITE', '')
        tests = TESTS
        if suite:
            import importlib, sys
            sys.modules.setdefault('qa', sys.modules['__main__'])  # the suites use this run's helpers and results
            tests = importlib.import_module(f'{suite}_suite').TESTS
        for t in tests:
            if only and not (set(t.ids) & only):
                continue
            phone = not any(x.startswith(('AD', 'ADM', 'CX', 'OH', 'PM', 'TM')) for x in t.ids)
            ctx = b.new_context(viewport={'width': 390, 'height': 844} if phone else {'width': 1280, 'height': 900},
                                locale='bn-BD', timezone_id='Asia/Dhaka', http_credentials=HTTP_CREDS)
            if os.environ.get('QA_LOCAL_APP'):
                ctx.route(re.compile(r'fonts\.bunny\.net|fonts\.googleapis|arcgisonline|tile\.openstreetmap'), lambda r: r.abort())  # blocked in the sandbox
            page = ctx.new_page(); page.set_default_timeout(25000)
            try:
                t({'page': page})
            except Exception:
                traceback.print_exc()
            ctx.close()
        b.close()
    json.dump(RESULTS, open(f'{OUT}/results.json', 'w'), ensure_ascii=False, indent=1)
    passed = sum(r['status'] == 'পাস' for r in RESULTS)
    summary = [f'### Staging QA: {passed}/{len(RESULTS)} পাস', '']
    summary += [f"- {'/'.join(r['ids'])}: {r['status']}" for r in RESULTS if r['status'] != 'পাস']
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        open(os.environ['GITHUB_STEP_SUMMARY'], 'a').write('\n'.join(summary) + '\n')
    print('\n'.join(summary))


if __name__ == '__main__':
    main()
