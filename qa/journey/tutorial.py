"""Three how-to videos (owner, 18 Dec): গৃহিণী, গ্রাহক, ডেলিভারি ম্যান — each one's own app, step by step,
with the Microsoft Bangla voice and Bangla subtitles burned in. Runs on a local copy with the journey demo.

    python3 tutorial.py cook|customer|delivery     (VIDEO=dir VOICE=dir SLOW=1)
"""
import os, sys, time, json, html
from lib import *
import video
from video import speak, SLOW

CUTOFFS = ('App\\Models\\AppSetting::put("cutoffs", ["cook_tomorrow_from"=>"00:00","cook_tomorrow_until"=>"24:00","menu_reminder"=>"23:58",'
           '"menu_until"=>"24:00","menu_publish"=>"07:00","ready_lunch_from"=>"00:00","ready_lunch_to"=>"24:00","ready_dinner_from"=>"00:00",'
           '"ready_dinner_to"=>"24:00","customer_tomorrow_until"=>"24:00"]);')

COOK, CUSTOMER, RIDER = '01700000004', '01800000019', '01400000001'   # শাহনাজ → ফাহিম (বাসা) ← রাসেল


class T(video.Show):
    """Narration a sentence at a time; each sentence is one subtitle."""

    def __init__(self, page):
        super().__init__(page)
        self.subs = []
        self.gaps = []

    def gap(self, fn):
        """Run slow setup off camera: the frozen seconds are cut from the video (finish.py)."""
        a = time.time() - self.t0
        fn()
        b = time.time() - self.t0
        self.gaps.append([round(a, 2), round(b, 2)])
        if os.environ.get('VOICE'):
            json.dump(self.gaps, open(os.path.join(os.environ['VOICE'], 'gaps.json'), 'w'))

    def line(self, text, after=0.5):
        wav, dur = speak(text)
        start = round(time.time() - self.t0, 2)
        if wav:
            self.cues.append([start, wav])
            json.dump(self.cues, open(os.path.join(os.environ['VOICE'], 'cues.json'), 'w'))
        self.subs.append([start, round(dur or 2.5, 2), text])
        if os.environ.get('VOICE'):
            json.dump(self.subs, open(os.path.join(os.environ['VOICE'], 'subs.json'), 'w'), ensure_ascii=False)
        print(f'  » {text}', flush=True)
        self.wait((dur or 2.5) + after)

    def say(self, text, secs=0, **_):
        """Several sentences, split on । ? !"""
        parts, cur = [], ''
        for ch in text:
            cur += ch
            if ch in '।?!':
                parts.append(cur.strip()); cur = ''
        if cur.strip():
            parts.append(cur.strip())
        for p in parts:
            self.line(p)
        if secs:
            self.wait(secs)
        self.step += 1
        self.shot()

    def card(self, title, lines, secs=1.5, setup=None):
        body = ''.join(f'<li>{html.escape(l)}</li>' for l in lines)
        self.page.set_content(f'''<html><body style="margin:0;background:#1f4d33;color:#fff;font-family:'Noto Sans Bengali',sans-serif;display:flex;align-items:center;min-height:100vh">
            <div style="padding:28px"><div style="font-size:14px;opacity:.75">দাওয়াত · অ্যাপ শেখা</div>
            <h1 style="font-size:30px;line-height:1.3;margin:10px 0 18px">{html.escape(title)}</h1>
            <ul style="font-size:18px;line-height:1.7;padding-left:20px;margin:0">{body}</ul></div></body></html>''')
        if setup:
            self.wait(0.5)
            self.gap(setup)
        self.say(title + '।')
        for l in lines:
            self.line(l + '।', 0.3)
        self.wait(secs)
        self.shot('card')

    # ── helpers ──
    def login(self, phone, who):
        self.page.context.clear_cookies()
        try:
            self.page.evaluate("() => { try { localStorage.clear(); sessionStorage.clear(); } catch(e){} }")
        except Exception:
            pass
        php('App\\Models\\OtpCode::query()->delete(); Illuminate\\Support\\Facades\\Cache::flush();')
        self.goto('/login', 1)
        self.page.wait_for_selector('#phone')
        self.say(f'প্রথমে অ্যাপে ঢুকবেন। ব্রাউজারে dawat.cloud খুলে লগইন পাতায় আপনার মোবাইল নম্বর লিখুন।'.replace('dawat.cloud', 'দাওয়াত ডট ক্লাউড'))
        self.page.locator('#phone').type(phone, delay=90 if SLOW else 0)
        self.wait(0.6)
        self.tap(self.page.locator('button[type=submit]').first, 1)
        self.page.wait_for_selector('#code')
        self.say('ফোনে একটা এসএমএস আসবে, তাতে একটা কোড থাকবে। কোডটা এখানে লিখে ঢুকুন।')
        self.page.locator('#code').type('482915', delay=120 if SLOW else 0)
        self.tap(self.page.locator('button[type=submit]').first, 1)
        self.page.wait_for_url(lambda u: '/login' not in u, timeout=15000)
        self.page.wait_for_load_state('networkidle')
        self.goto(self.page.url.replace(BASE, ''), 0.5)
        self.say(f'ঢুকে গেলেন। একবার ঢুকলে বারবার কোড লাগবে না।')

    def goto(self, path, settle=1.5):
        for attempt in range(3):
            self.page.goto(BASE + path)
            self.page.wait_for_load_state('networkidle')
            self.page.wait_for_timeout(400)
            if not self.page.get_by_text('ইন্টারনেট সংযোগ পাওয়া যাচ্ছে না').count() and not self.page.get_by_text('লোড হচ্ছে').count():
                break
            print('reload', path, flush=True)
            self.page.wait_for_timeout(1500)
        self.wait(settle)

    def quiet_login(self, phone):
        self.gap(lambda: app_login(self.page, phone))

    def btn(self, name):
        return self.page.get_by_role('button', name=name)

    def confirm(self, *labels):
        for l in labels:
            b = self.page.get_by_role('button', name=l)
            if b.count():
                self.tap(b.last, 1.2)
                self.page.wait_for_load_state('networkidle')
                return True
        return False

    def hilite(self, text, secs=0):
        """Scroll to a piece of text and ring it for a moment."""
        try:
            el = self.page.get_by_text(text, exact=False).first
            el.scroll_into_view_if_needed(timeout=5000)
            el.evaluate("e => { e.style.outline = '3px solid #f59e0b'; e.style.outlineOffset = '3px'; e.style.borderRadius = '8px'; setTimeout(() => { e.style.outline = ''; }, 6000); }")
        except Exception as e:
            print('hilite miss', text, e)
        self.wait(0.6 + secs)


def fresh():
    art('demo:training', 'journey')
    php(CUTOFFS)


def order_of(phone, slot='lunch'):
    return (f'$o = App\\Models\\Order::whereDate("service_date", today())->where("meal_slot", "{slot}")'
            f'->whereHas("customer.user", fn($q) => $q->where("phone", "{phone}"))->first();')


def sim_ready(slot='lunch'):
    php(f'foreach (App\\Models\\Kitchen::whereIn("id", App\\Models\\Order::whereDate("service_date", today())->whereNull("ready_at")->where("status", "booked")->where("meal_slot", "{slot}")->pluck("kitchen_id"))->get() as $k) {{ try {{ app(App\\Services\\Kitchens\\CookActions::class)->ready($k, App\\Enums\\MealSlot::from("{slot}"), null); }} catch (Throwable $e) {{ echo $e->getMessage(); }} }}')


def sim_pickup(phone=CUSTOMER):
    print(php(order_of(phone) + f'$r = App\\Models\\User::where("phone", "{RIDER}")->first(); $o->forceFill(["shahidar_id" => $r->id])->save();'
              '$o = app(App\\Services\\Orders\\Delivery::class)->pickup($o, $r, null); App\\Services\\Kitchens\\CookPickupNotice::tell($o->kitchen, collect([$o]), $r); echo "picked";'))


def sim_deliver(phone=CUSTOMER):
    print(php(order_of(phone) + f'$r = App\\Models\\User::where("phone", "{RIDER}")->first();'
              '$o = app(App\\Services\\Orders\\Delivery::class)->deliverByShahidar($o, $r, $o->delivery_code); app(App\\Services\\Orders\\Settlements::class)->markPaid($o, $r); echo "delivered";'))


def sim_pay_cook(phone=COOK, note='বিকাশে পাঠানো হলো'):
    print(php(f'$k = App\\Models\\Kitchen::whereHas("user", fn($q) => $q->where("phone", "{phone}"))->first(); $a = App\\Models\\User::where("phone", "01300000001")->first();'
              f'$s = app(App\\Services\\Orders\\Settlements::class)->payCook($k, $a, "{note}");'
              'App\\Services\\Push\\Push::toUser($k->user_id, "দাওয়াত আপনাকে ".App\\Support\\BnDate::taka((int) $s->amount_paisa)." দিয়েছে 💰", "কীভাবে: ' + note + '", "/cook/paid", "cook-paid-".$s->id); echo "paid";'))


def night_and_morning():
    print(art('demo:training', 'journey', '--night'))
    print(art('demo:training', 'journey', '--morning'))
    php(CUTOFFS)


# ─────────────────────────── গৃহিণী ───────────────────────────
def prep_cook():
    fresh()


def cook(s):
    s.card('গৃহিণীদের জন্য: দাওয়াত অ্যাপ', [
        'প্রতি সন্ধ্যায় কালকের খাবার আর দাম পাঠাবেন',
        'রান্না শেষে "খাবার তৈরি" চাপবেন',
        'ডেলিভারি ম্যান বক্স নিলে খবর পাবেন, কত টাকা পাবেন',
        'দাওয়াতের দেওয়া টাকা মিলিয়ে নেবেন',
    ])
    s.login(COOK, 'গৃহিণী')
    s.say('এটা আপনার প্রথম পাতা, নাম "এখন"। নিচে কয়েকটা ঘর আছে: এখন, টাকার হিসাব, পাওয়া টাকা, আজ, দাম হিসাব আর সেটিংস।')
    s.hilite('নোটিফিকেশন চালু করুন')
    s.say('প্রথমবার "নোটিফিকেশন চালু করুন" চেপে দিন। তাহলে গ্রাহক, ডেলিভারি ম্যান আর টাকার সব খবর ফোনে আসবে, একদম ফ্রি।')

    # Evening: tomorrow's menu
    s.goto('/cook', 1)
    form = s.page.locator('form').filter(has=s.page.locator('textarea')).first
    form.scroll_into_view_if_needed()
    s.say('প্রতিদিন সন্ধ্যায় এখানে লিখবেন কাল দুপুরে কী রান্না করবেন।')
    s.tap(form.locator('textarea'), 0.3)
    form.locator('textarea').type('ভাত, রুই মাছের ঝোল, আলু ভাজি, ডাল', delay=45 if SLOW else 0)
    s.wait(0.5)
    price = form.locator('input[type=number]').first
    price.scroll_into_view_if_needed()
    price.fill('')
    price.type('150', delay=150 if SLOW else 0)
    s.wait(0.8)
    s.hilite('আপনি পাবেন')
    s.say('তারপর এক প্লেটের দাম লিখুন। নিচেই দেখাবে আপনি নিজে কত পাবেন। দাওয়াতের অংশ প্রতি প্লেটে পনেরো টাকা।')
    s.hilite('সম্ভাব্য দাম দেখুন')
    s.say('দাম ঠিক করতে না পারলে "সম্ভাব্য দাম দেখুন" চাপুন, আশেপাশের দাম দেখতে পাবেন। চাইলে খাবারের ছবিও দিতে পারেন।')
    sub = form.locator('button[type=submit]')
    sub.scroll_into_view_if_needed()
    s.tap(sub, 1.5)
    s.page.wait_for_load_state('networkidle')
    print('menu saved:', php('echo App\\Models\\CookMenu::count();'), flush=True)
    s.say('"পাঠান" চাপলেই হয়ে গেল। রাত নয়টা পর্যন্ত বদলাতে পারবেন। রাতেই আপনার গ্রাহক কালকের খাবার আর দাম জেনে যাবেন।')
    s.say('রাত নয়টার মধ্যে না পাঠালে "আজকের ঘরের খাবার" নামে আপনার আগের দামে চলে যাবে। তাই রোজ সময়মতো পাঠাবেন।')
    s.say('কোনো দিন রান্না করতে না পারলে আগের দিন ডেলিভারি ম্যান বা দাওয়াতকে ফোনে জানিয়ে দিন, তাহলে গ্রাহককে আগেই জানানো হবে।')

    # Next day
    s.card('পরের দিন দুপুর', ['আজ কয়টা বক্স, কার জন্য', 'বক্সে খাবারের নাম লেখা', '"খাবার তৈরি" চাপা'], 0.5, setup=night_and_morning)
    s.quiet_login(COOK)
    s.goto('/cook/today', 1.5)
    s.say('"আজ" ঘরে দেখবেন আজ কয়জন গ্রাহক, কয় প্লেট, কোন খাবার।')
    s.scroll_down(350)
    s.say('প্রতিটা বক্সের ওপর খাবারের নাম লিখে রাখবেন, যাতে গ্রাহক বুঝতে পারেন কী আছে।')
    s.goto('/cook', 1)
    b = s.page.get_by_role('button', name='খাবার তৈরি').first
    if b.count():
        b.scroll_into_view_if_needed()
        s.hilite('খাবার তৈরি')
        s.say('রান্না শেষ হলে, বক্সে ভরে, এই সবুজ "খাবার তৈরি" বোতাম চাপুন।')
        s.tap(b, 1.2)
        s.confirm('হ্যাঁ', 'হ্যাঁ, তৈরি')
        s.say('সাথে সাথে ডেলিভারি ম্যান খবর পান যে খাবার তৈরি। তিনি এসে বক্স নিয়ে যাবেন।')
    else:
        print('!! no ready button')
    s.gap(sim_pickup)
    s.goto('/notifications', 1.5)
    s.say('ডেলিভারি ম্যান বক্স নেওয়ার সময় অ্যাপে চাপ দেন। তখন আপনার ফোনে খবর আসে, কয়টা বক্স গেল আর আপনি কত টাকা পাবেন।')
    s.say('ঘণ্টার চিহ্নে চাপলে সব খবর এখানে একসাথে দেখা যায়।')

    # Money
    s.gap(sim_deliver)
    s.card('টাকা', ['কত পাওনা হলো', 'দাওয়াত টাকা দিলে খবর', 'টাকা বুঝে পেয়েছি'], 0.5)
    s.goto('/cook/money', 1.5)
    s.say('"টাকার হিসাব" ঘরে দেখবেন কোন দিনের কোন খাবারে কত টাকা পাওনা হলো।')
    s.gap(sim_pay_cook)
    s.goto('/notifications', 1.5)
    s.say('দাওয়াত আপনার টাকা বিকাশে বা হাতে দিলে ফোনে খবর আসবে, কত দিল আর কীভাবে দিল।')
    s.goto('/cook/money', 1.5)
    btn = s.page.locator('button').filter(has_text='সব টাকা একসাথে বুঝে পেয়েছি')
    if not btn.count():
        btn = s.page.locator('button').filter(has_text='বুঝে পেয়েছি')
    if btn.count():
        btn.first.scroll_into_view_if_needed()
        s.say('টাকা হাতে পেয়ে মিলিয়ে নিন, তারপর "বুঝে পেয়েছি" চাপুন। এতে দাওয়াতও জানবে আপনি টাকা পেয়েছেন।')
        s.tap(btn.first, 1.2)
        s.confirm('হ্যাঁ, সব পেয়েছি', 'হ্যাঁ, পেয়েছি', 'হ্যাঁ')
    s.goto('/cook/paid', 1.5)
    s.say('"পাওয়া টাকা" ঘরে লেখা থাকে কবে কত টাকা পেয়েছেন।')
    s.card('মনে রাখবেন', [
        'রোজ রাত ৯টার মধ্যে কালকের খাবার আর দাম পাঠাবেন',
        'রান্না শেষে বক্সে খাবারের নাম লিখে "খাবার তৈরি" চাপবেন',
        'রান্না করতে না পারলে আগের দিনই জানাবেন',
        'টাকা পেলে "বুঝে পেয়েছি" চাপবেন',
        'কোনো সমস্যায় আপনার ডেলিভারি ম্যান বা দাওয়াতকে ফোন করবেন',
    ], 2)


# ─────────────────────────── গ্রাহক ───────────────────────────
def prep_customer():
    fresh()
    cook_quick_menu()


def customer(s):
    s.card('গ্রাহকদের জন্য: দাওয়াত অ্যাপ', [
        'আজকের খাবার আর ডেলিভারি কোড',
        'কাল খাবার নেবেন কি না জানানো',
        'খাবার পৌঁছানো আর টাকা দেওয়া',
        'টাকার হিসাব দেখা',
    ])
    s.login(CUSTOMER, 'গ্রাহক')
    s.say('এটা আপনার প্রথম পাতা, "আজকের খাবার"।')
    s.hilite('নোটিফিকেশন চালু করুন')
    s.say('প্রথমবার "নোটিফিকেশন চালু করুন" চেপে দিন। খাবার পথে, খাবার পৌঁছেছে, বিল, সব খবর ফোনে আসবে।')
    s.hilite('খাবার নেবেন?')
    s.say('এখানে দেখবেন কাল দুপুরে আর রাতে খাবার নেবেন কি না। নিয়মিত গ্রাহক হলে কিছু না চাপলেও খাবার আসবে।')
    b = s.page.get_by_text('বদলান', exact=False).first
    if b.count():
        s.tap(b, 1.5)
        s.say('কোনো দিন বাইরে থাকলে "বদলান" চেপে ওই বেলায় "নেব না" দিন। রাতেই জানাতে হবে, তাহলে সেদিন বক্স আসবে না, টাকাও লাগবে না।')
        s.scroll_down(250)
        s.wait(1.5)
    s.hilite('এলাকা ম্যানেজার')
    s.say('নিচে আপনার এলাকার ডেলিভারি ম্যানের নাম আর ফোন আছে। অ্যাপে লেখা "এলাকা ম্যানেজার"। দরকার হলে "কল করুন" চাপুন।')

    s.card('পরের দিন', ['সকালে বক্স বুক হয়', 'ডেলিভারি কোড', 'খাবার হাতে নেওয়া'], 0.5, setup=night_and_morning)
    s.quiet_login(CUSTOMER)
    s.goto('/regular', 1.5)
    s.hilite('ডেলিভারি কোড')
    s.say('সকালে আপনার বক্স বুক হয়ে যায়। এখানে দেখবেন কোন খাবার, দাম কত, আর চার অঙ্কের একটা ডেলিভারি কোড।')
    s.gap(sim_ready)
    s.gap(sim_pickup)
    s.goto('/regular', 1.5)
    s.say('ডেলিভারি ম্যান গৃহিণীর বাসা থেকে বক্স নিলেই আপনি খবর পাবেন, খাবার পথে।')
    s.say('খাবার হাতে পেলে ডেলিভারি ম্যানকে কোডটা বলবেন, আর খাবারের দাম তাঁর হাতে নগদে দেবেন।')
    s.gap(sim_deliver)
    s.goto('/notifications', 1.5)
    s.say('তিনি কোড লিখে দিলেই আপনার ফোনে খবর আসে, খাবার পৌঁছেছে।')
    s.goto('/regular/money', 1.5)
    s.say('"টাকার হিসাব" ঘরে থাকে যে খাবারগুলোর টাকা এখনো দাওয়াতের খাতায় বাকি। টাকা দিয়ে থাকলে "টাকা দিয়েছি" চাপতে পারেন।')
    s.scroll_down(350)
    s.say('সাপ্তাহিক বা মাসিক বিলে দিলে এখানেই বিল আসবে, বিকাশে টাকা দেবেন।')
    s.card('মনে রাখবেন', [
        'কাল খাবার না নিলে আগের রাতেই "নেব না" দেবেন',
        'খাবার হাতে পেয়ে ডেলিভারি কোডটা বলবেন',
        'নগদে দিলে ডেলিভারি ম্যানের হাতেই দেবেন',
        'কোনো সমস্যায় ডেলিভারি ম্যান বা দাওয়াতকে ফোন করবেন',
    ], 2)


def cook_quick_menu():
    php('$k = App\\Models\\Kitchen::whereHas("user", fn($q) => $q->where("phone", "' + COOK + '"))->first();'
        'foreach (["lunch" => ["ভাত, রুই মাছের ঝোল, আলু ভাজি, ডাল", 15000], "dinner" => ["রুটি, মুরগি ভুনা, সালাদ", 14000]] as $slot => [$d, $p]) {'
        ' try { app(App\\Services\\Kitchens\\CookDay::class)->sendMenu($k, App\\Enums\\MealSlot::from($slot), $d, $p, [], null); } catch (Throwable $e) { echo $e->getMessage(); } }')


# ─────────────────────────── ডেলিভারি ম্যান ───────────────────────────
def prep_delivery():
    fresh()
    cook_quick_menu()
    night_and_morning()


def delivery(s):
    s.card('ডেলিভারি ম্যানদের জন্য: দাওয়াত অ্যাপ', [
        'আজকের কাজ: কোন বক্স, কোন গৃহিণী, কোন গ্রাহক',
        'গৃহিণীর বাসা থেকে বক্স নেওয়া',
        'গ্রাহকের কোড দিয়ে বক্স দেওয়া, নগদ নেওয়া',
        'অফিসের রাউন্ড',
        'হাতের টাকা অপারেশন হেডকে দেওয়া, নিজের আয়',
    ])
    s.login(RIDER, 'ডেলিভারি ম্যান')
    s.say('এটা আপনার প্রথম পাতা, "আজকের কাজ"। ওপরে দুপুর আর রাত আলাদা করে দেখা যায়।')
    s.hilite('নোটিফিকেশন চালু করুন')
    s.say('প্রথমবার "নোটিফিকেশন চালু করুন" চেপে দিন। অপারেশন হেড আপনাকে কোনো ট্রিপ দিলে, বা গৃহিণী খাবার তৈরি জানালে, সাথে সাথে ফোনে খবর আসবে।')
    s.hilite('অফিস')
    s.say('অফিসের বক্স একসাথে একটা কার্ডে থাকে, কোন কোন গৃহিণীর বাসা থেকে তুলবেন লেখা থাকে।')
    s.hilite('ফাহিম')
    s.say('বাসার গ্রাহকের প্রতিটা বক্স আলাদা কার্ডে থাকে: গ্রাহকের নাম, ঠিকানা, কোন গৃহিণী। ম্যাপ আর কল বোতামও আছে।')

    s.card('বাসার বক্স', ['গৃহিণীর বাসা থেকে নেওয়া', 'গ্রাহকের দরজায় কোড', 'নগদ টাকা'], 0.5, setup=sim_ready)
    s.quiet_login(RIDER)
    s.goto('/shahidar', 1.5)
    s.hilite('ফাহিম')
    s.say('গৃহিণী খাবার তৈরি চাপলে আপনি খবর পাবেন। তাঁর বাসায় গিয়ে বক্স নিন। বক্সের ওপর গ্রাহকের নাম আর ফোন নম্বর লিখে নেবেন।')
    pick = s.page.get_by_role('button', name='গৃহিণীর কাছ থেকে বক্স তুলেছি').first
    pick.scroll_into_view_if_needed()
    s.say('তারপর "গৃহিণীর কাছ থেকে বক্স তুলেছি" চাপুন। গৃহিণী জানবেন বক্স গেছে, আর গ্রাহক জানবেন খাবার পথে।')
    s.tap(pick, 1.5)
    s.confirm('হ্যাঁ', 'হ্যাঁ, তুলেছি')
    s.page.wait_for_load_state('networkidle')
    s.wait(1)
    code = php(order_of(CUSTOMER) + 'echo $o->delivery_code;')
    inp = s.page.locator('input[placeholder="••••"]').first
    inp.scroll_into_view_if_needed()
    s.say('গ্রাহকের দরজায় পৌঁছে বক্স দিন, আর গ্রাহকের কাছ থেকে চার অঙ্কের কোডটা জেনে এখানে লিখুন।')
    inp.type(code, delay=250 if SLOW else 0)
    s.wait(0.8)
    cash = s.page.get_by_text('টাকা পেয়েছি', exact=False).first
    if cash.count():
        cash.click()
        s.say('গ্রাহক নগদে দিলে টাকা নিয়ে "টাকা পেয়েছি" টিক দিন।')
    s.tap(s.page.get_by_role('button', name='কোড দিয়ে বক্স দিয়েছি').first, 1.5)
    s.page.wait_for_load_state('networkidle')
    s.say('শেষে "কোড দিয়ে বক্স দিয়েছি" চাপুন। বক্স পৌঁছানো হলো, গ্রাহক সাথে সাথে খবর পেলেন।')

    s.card('অফিসের রাউন্ড', ['এক অফিসের সব বক্স একসাথে', 'বাসায় বাসায় তোলা', 'অফিসে কোড দিয়ে বুঝিয়ে দেওয়া'], 0.5)
    s.goto('/shahidar', 1.5)
    s.tap(s.page.locator('a').filter(has_text='রাউন্ড').first, 2)
    s.page.wait_for_load_state('networkidle')
    s.page.wait_for_selector('#next-title, #office-title', timeout=15000)
    s.say('অফিসের কার্ডে "রাউন্ড শুরু করুন" চাপলে এই পাতা খোলে। কোন ক্রমে কোন গৃহিণীর বাসায় যাবেন, ম্যাপসহ লেখা থাকে।')
    s.page.context.grant_permissions(['geolocation'])
    s.page.context.set_geolocation({'latitude': 23.7866, 'longitude': 90.4255})
    if s.btn('রওনা দিচ্ছি').count():
        s.tap(s.btn('রওনা দিচ্ছি'), 2)
        s.page.wait_for_load_state('networkidle')
        s.say('বের হওয়ার সময় "রওনা দিচ্ছি" চাপুন। প্রথম গৃহিণী জানবেন আপনি আসছেন।')
    pick = s.page.locator('button').filter(has_text='বক্স নিয়েছি')
    s.page.wait_for_selector('button:has-text("বক্স নিয়েছি"), #office-title', timeout=15000)
    first = True
    while pick.count():
        name = s.page.locator('#next-title').inner_text().strip() if s.page.locator('#next-title').count() else ''
        s.hilite('প্রতিটা বক্সে লিখুন')
        if first:
            s.say('প্রত্যেক বাসায় বক্স নেওয়ার সময় নিচের তালিকা দেখে প্রতিটা বক্সে গ্রাহকের নাম আর ফোন নম্বর লিখবেন। তারপর "বক্স নিয়েছি" চাপুন।')
        s.tap(pick.first, 1.2)
        s.confirm('হ্যাঁ')
        s.page.wait_for_load_state('networkidle')
        for _ in range(40):
            t = s.page.locator('#next-title')
            if not t.count() or t.inner_text().strip() != name:
                break
            time.sleep(0.25)
        s.wait(1)
        if first:
            s.say('গৃহিণী সাথে সাথে খবর পান কয়টা বক্স গেল। এভাবে পরের বাসায়।')
        first = False
    s.hilite('অফিসে')
    s.say('সব বাসার বক্স তোলা হলে অফিসে যান।')
    hb = s.btn('বক্স বুঝিয়ে দিচ্ছি')
    if hb.count():
        s.tap(hb.first, 1.5)
    code = php('echo App\\Models\\OfficeDrop::whereDate("service_date", today())->whereHas("company", fn($q) => $q->where("name", "like", "সবুজ%"))->value("code");')
    inp = s.page.locator('input[inputmode=numeric][maxlength="4"]').first
    inp.scroll_into_view_if_needed()
    s.say('অফিসে যিনি বক্স বুঝে নেন, তাঁর কাছে সকালে একটা কোড যায়। কোডটা জেনে এখানে লিখুন।')
    inp.type(code, delay=250 if SLOW else 0)
    if s.page.get_by_text('নগদ পেয়েছি').count():
        s.page.get_by_text('নগদ পেয়েছি').first.click()
        s.say('গ্রাহকরা নগদে দিলে টাকা গুনে নিয়ে "নগদ পেয়েছি" টিক দিন।')
    s.tap(s.btn('বুঝিয়ে দিয়েছি').first, 2)
    s.page.wait_for_load_state('networkidle')
    s.say('"বুঝিয়ে দিয়েছি" চাপলে সব গ্রাহক খবর পান খাবার পৌঁছেছে।')

    s.card('দিনের শেষে', ['হাতের টাকা অপারেশন হেডকে', 'আমার আয়'], 0.5)
    s.goto('/shahidar/cash', 1.5)
    s.say('"হাতের টাকা" ঘরে দেখবেন আজ গ্রাহকদের কাছ থেকে মোট কত নগদ নিয়েছেন।')
    give = s.page.locator('button').filter(has_text='দিলাম')
    if give.count():
        give.first.scroll_into_view_if_needed()
        s.say('দিনের শেষে টাকাটা অপারেশন হেডের হাতে দিন, তারপর "দিলাম" চাপুন। তিনি গুনে বুঝে নিলে আপনার হাতের হিসাব শূন্য হবে।')
        s.tap(give.first, 1.2)
        s.confirm('হ্যাঁ, দিয়েছি', 'হ্যাঁ')
    s.goto('/shahidar/income', 1.5)
    s.say('"আমার আয়" ঘরে দেখবেন প্রতিটা পৌঁছানো বক্সের ডেলিভারি ভাড়া থেকে আপনার আয় কত হলো।')
    s.card('মনে রাখবেন', [
        'বক্স নেওয়ার সময় প্রতিটা বক্সে গ্রাহকের নাম আর ফোন লিখবেন',
        'অ্যাপে "তুলেছি" আর "দিয়েছি" সময়মতো চাপবেন',
        'কোড ছাড়া বক্স দেবেন না',
        'নগদ টাকা দিনের শেষেই অপারেশন হেডকে দেবেন',
    ], 2)


def main(name):
    globals()['prep_' + name]()
    with sync_playwright() as p:
        b = p.chromium.launch(executable_path=os.environ.get('CHROME', '/usr/bin/google-chrome'))
        ctx_args = {'viewport': {'width': 390, 'height': 844}, 'device_scale_factor': 1, 'locale': 'bn-BD', 'timezone_id': 'Asia/Dhaka'}
        if os.environ.get('VIDEO'):
            ctx_args['record_video_dir'] = os.environ['VIDEO']
            ctx_args['record_video_size'] = {'width': 390, 'height': 844}
        ctx = b.new_context(**ctx_args)
        # The local copy's "any code works" note is not part of the real app.
        # The copy runs with all-day cutoffs so it can be filmed any time; show the real app's 9pm.
        ctx.add_init_script("setInterval(() => { const w = document.createTreeWalker(document.body || document.documentElement, NodeFilter.SHOW_TEXT); let n; while ((n = w.nextNode())) { if (n.nodeValue.includes('রাত ১২টা')) n.nodeValue = n.nodeValue.replaceAll('রাত ১২টা', 'রাত ৯টা'); } }, 150);")
        ctx.add_init_script("setInterval(() => document.querySelectorAll('div,p').forEach(e => { const t = e.textContent.trim(); if (t.startsWith('লোকাল ডেভেলপমেন্ট') && t.length < 200) e.style.display = 'none'; }), 200);")
        ctx.route(lambda url: not url.startswith(BASE) and not url.startswith('data:') and not url.startswith('blob:'), lambda r: r.abort())
        page = ctx.new_page()
        page.set_default_timeout(15000)
        s = T(page)
        try:
            globals()[name](s)
        finally:
            s.shot('end')
            ctx.close()
            b.close()


if __name__ == '__main__':
    main(sys.argv[1])
