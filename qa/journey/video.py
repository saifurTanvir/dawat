"""F187: the owner's one-day journey video — run against a local copy of Dawat."""
import os, sys, time, html, json
from lib import *

SLOW = float(os.environ.get('SLOW', '1'))   # 0 = no pauses (testing)
SHOTS = os.environ.get('SHOTS')              # folder for screenshots while testing
VOICE = os.environ.get('VOICE')              # folder: narration wavs + timings for this clip

def speak(text):
    """Narration with Microsoft's Bangla voice (bn-BD-NabanitaNeural); returns (wav path, seconds)."""
    if not VOICE:
        return None, 0
    import hashlib, subprocess, asyncio, certifi, soundfile as sf
    from bnspeak import speakable
    t = speakable(text)
    voice = os.environ.get('NARRATOR', 'bn-BD-NabanitaNeural')
    os.makedirs(VOICE, exist_ok=True)
    cache = os.environ.get('TTS_CACHE', os.path.join(os.path.dirname(os.path.abspath(__file__)), 'tts-cache'))
    os.makedirs(cache, exist_ok=True)
    key = hashlib.md5((voice + t).encode()).hexdigest()[:12]
    path = os.path.join(cache, key + '.wav')
    if not os.path.exists(path):
        # The session's proxy re-signs TLS; edge-tts pins certifi's bundle, so point it at ours when set.
        if os.environ.get('SSL_CERT_FILE') and os.path.exists(os.environ['SSL_CERT_FILE']):
            certifi.where = lambda: os.environ['SSL_CERT_FILE']
        import edge_tts
        mp3 = os.path.join(cache, key + '.mp3')
        for attempt in range(4):
            try:
                # Playwright's sync API owns this thread's event loop: talk to the voice service from another thread.
                import threading
                err = []
                def run():
                    try:
                        asyncio.run(edge_tts.Communicate(t, voice, rate=os.environ.get('NARRATOR_RATE', '-5%')).save(mp3))
                    except Exception as e:
                        err.append(e)
                th = threading.Thread(target=run)
                th.start(); th.join(60)
                if err:
                    raise err[0]
                break
            except Exception as e:
                print('tts retry', e, flush=True)
                time.sleep(3)
        subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-i', mp3, '-ar', '44100', '-ac', '1', path], check=True)
        os.remove(mp3)
    info = sf.info(path)
    return path, info.frames / info.samplerate


CAPTION_JS = """
(() => {
  const draw = () => {
    let t = null; try { t = sessionStorage.getItem('cap'); } catch (e) {}
    let el = document.getElementById('__cap');
    if (!t) { if (el) el.remove(); return; }
    if (!document.body) return;
    if (!el) {
      el = document.createElement('div'); el.id = '__cap';
      el.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:2147483647;background:rgba(20,45,30,.94);color:#fff;font:600 15px/1.45 "Noto Sans Bengali",sans-serif;padding:10px 14px 14px;box-shadow:0 -4px 14px rgba(0,0,0,.3);pointer-events:none';
      document.body.appendChild(el);
      const pad = document.createElement('style'); pad.textContent = 'body{padding-bottom:120px !important}'; document.head.appendChild(pad);
    }
    el.innerHTML = t;
  };
  document.addEventListener('DOMContentLoaded', draw);
  setInterval(draw, 400);
})();
"""

class Show:
    def __init__(self, page):
        self.page = page
        self.t0 = time.time()
        self.cues = []
        try:
            self.step = int(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'step.txt')).read().strip())
        except Exception:
            self.step = 0

    def wait(self, s):
        if SLOW:
            time.sleep(s * SLOW)

    def narrate(self, text, secs):
        wav, dur = speak(text)
        if wav:
            self.cues.append([round(time.time() - self.t0, 2), wav])
            json.dump(self.cues, open(os.path.join(VOICE, 'cues.json'), 'w'))
            secs = max(secs, dur + 0.7)
        self.wait(secs)

    def say(self, who, text, secs=3.5, voice=None):
        self.step += 1
        cap = f'<div style="font-size:12px;opacity:.8">ধাপ {self.step} · {html.escape(who)}</div>{html.escape(text)}'
        try:
            self.page.evaluate("c => { try { sessionStorage.setItem('cap', c); } catch (e) {} }", cap)
        except Exception:
            pass
        print(f'[{self.step}] {who}: {text}', flush=True)
        open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'step.txt'), 'w').write(str(self.step))
        self.narrate(voice or text, secs)
        self.shot()

    def shot(self, name=None):
        if SHOTS:
            os.makedirs(SHOTS, exist_ok=True)
            try:
                self.page.screenshot(path=f'{SHOTS}/{self.step:03d}{"-" + name if name else ""}.png')
            except Exception as e:
                print('shot failed', e)

    def card(self, title, lines, secs=6):
        body = ''.join(f'<li>{html.escape(l)}</li>' for l in lines)
        self.page.set_content(f'''<html><body style="margin:0;background:#1f4d33;color:#fff;font-family:'Noto Sans Bengali',sans-serif;display:flex;align-items:center;min-height:100vh">
            <div style="padding:28px"><div style="font-size:13px;opacity:.75">দাওয়াত · একদিনের পুরো জার্নি</div>
            <h1 style="font-size:30px;line-height:1.3;margin:10px 0 18px">{html.escape(title)}</h1>
            <ul style="font-size:17px;line-height:1.6;padding-left:20px;margin:0">{body}</ul></div></body></html>''')
        print(f'== {title}', flush=True)
        self.narrate(title + '। ' + '। '.join(lines), secs)
        self.shot('card')

    def scroll_to(self, text):
        try:
            self.page.get_by_text(text, exact=False).first.scroll_into_view_if_needed(timeout=5000)
        except Exception:
            pass
        self.wait(0.8)

    def scroll_down(self, px=500):
        self.page.mouse.wheel(0, px)
        self.wait(1.2)

    def tap(self, locator, secs=1.2):
        locator.scroll_into_view_if_needed(timeout=8000)
        self.wait(0.6)
        locator.click()
        self.wait(secs)

    def yes(self, label):
        """The app's own confirm dialog."""
        self.tap(self.page.get_by_role('button', name=label).last)

    def goto(self, path, settle=1.5):
        self.page.goto(BASE + path)
        self.page.wait_for_load_state('networkidle')
        self.wait(settle)

    def bell(self, secs=4):
        """Open the bell (🔔) in the app to show what came."""
        self.goto('/notifications')
        self.wait(secs)

    # ── who is on the phone ─────────────────────────────────────────
    def as_app(self, phone, who):
        try:
            self.page.wait_for_load_state('networkidle')
        except Exception:
            pass
        app_login(self.page, phone)
        self.page.evaluate("() => { try { sessionStorage.removeItem('cap'); } catch (e) {} }")
        self.say(who, f'{who} অ্যাপে ঢুকলেন ({phone})', 2.5, voice=f'এখন {who}-এর ফোন।')

    def as_admin(self, phone, who):
        admin_login(self.page, phone)
        self.say(who, f'{who} অ্যাডমিন প্যানেলে ঢুকলেন ({phone})', 2.5, voice=f'এখন {who}, অ্যাডমিন প্যানেলে।')


def cook_sends_menu(s, phone, who, dish, price, extra=None):
    s.as_app(phone, who)
    s.goto('/cook')
    s.say(who, 'আজকের দুপুরের খাবার দেওয়া হয়ে গেছে — তাই পাতার ওপরে এখন "কাল খাবার দেবেন?"')
    form = s.page.locator('form').filter(has=s.page.locator('textarea')).first
    s.tap(form.locator('textarea'), 0.4)
    form.locator('textarea').fill('')
    form.locator('textarea').type(dish, delay=35 if SLOW else 0)
    form.locator('input[type=number]').first.fill(str(price))
    s.say(who, f'কাল দুপুরে কী রাঁধবেন আর এক প্লেটের দাম লিখলেন: {dish} · ৳{price}')
    s.tap(form.locator('button[type=submit]'))
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'পাঠিয়ে দিলেন — রাতেই তাঁর গ্রাহকরা কালকের খাবার আর দাম জানবেন')


def chapter_intro(s):
    s.card('দাওয়াত — একদিনের পুরো জার্নি', [
        'কারা আছেন (সবাই ডেমো, আসল মানুষ নন):',
        'অ্যাডমিন 01300000001 · অপারেশন হেড মাহফুজ 01600000001',
        'Customer Experience নাজমা 01500000001',
        'রাইডার রাসেল 01400000001 · রাইডার জুয়েল 01400000002',
        'গৃহিণী: রহিমা, সালমা, নাসরিন (শুধু দুপুর), শাহনাজ (দুপুর+রাত), রোকসানা — 0170000000১–৫',
        'অফিস ক "সবুজ সফটওয়্যার": ৫ জন, নগদে দেন · অফিস খ "নদী টেক্সটাইল": ১২ প্লেট, সাপ্তাহিক বিল, দলের রিসিভার',
        '২টা বাসার নিয়মিত গ্রাহক · ৩ জন নতুন লিড',
    ], 12)


def chapter_evening(s):
    s.card('পর্ব ১ · আগের দিন সন্ধ্যা', ['গৃহিণীরা কালকের খাবার আর দাম পাঠান', 'একজন গৃহিণী বলেন "কাল দেব না"', 'গ্রাহক জানান কাল নেবেন কিনা'])
    cook_sends_menu(s, '01700000001', 'গৃহিণী রহিমা', 'ভাত, মুরগির ঝোল, আলু ভর্তা, ডাল', 150)
    cook_sends_menu(s, '01700000002', 'গৃহিণী সালমা', 'খিচুড়ি, ডিম ভুনা, বেগুন ভাজা', 130)

    who = 'গৃহিণী রোকসানা'
    s.as_app('01700000005', who)
    s.goto('/cook')
    s.say(who, 'রোকসানার বাসায় কাল মেহমান — তিনি কাল খাবার দিতে পারবেন না')
    s.tap(s.page.get_by_role('radio', name='না', exact=False).first if s.page.get_by_role('radio').count() else s.page.get_by_text('না', exact=True).first)
    s.yes('না, দেব না')
    s.page.wait_for_load_state('networkidle')
    s.say(who, '"না" চাপলেন — রাত ১২টার পর তাঁর গ্রাহককে দাওয়াত নিজে থেকে জানাবে')

    who = 'গৃহিণী শাহনাজ (দুপুর আর রাত দুই বেলা দেন)'
    s.as_app('01700000004', who)
    s.goto('/cook')
    forms = s.page.locator('form').filter(has=s.page.locator('textarea'))
    for i, (dish, price) in enumerate([('ভাত, রুই মাছ, সবজি, ডাল', 150), ('রুটি, মুরগি ভুনা, সালাদ', 140)]):
        f = forms.nth(i)
        f.locator('textarea').scroll_into_view_if_needed()
        f.locator('textarea').fill(dish)
        f.locator('input[type=number]').first.fill(str(price))
        s.say(who, ('দুপুরের' if i == 0 else 'রাতের') + f' খাবার: {dish} · ৳{price}', 2.5)
        s.tap(f.locator('button[type=submit]'))
        s.page.wait_for_load_state('networkidle')
    s.say(who, 'দুই বেলার মেনুই পাঠালেন')

    who = 'গ্রাহক (অফিস ক)'
    s.as_app('01800000004', who)
    s.goto('/regular')
    s.say(who, 'গ্রাহক দেখছেন কাল কী খাবার আর দাম (গৃহিণী পাঠানোর পরেই দেখা যায়)')
    s.scroll_to('খাবার নেবেন?')
    s.say(who, 'কাল অফিসে থাকবেন না — তাই "নেব না" চাপবেন')
    s.tap(s.page.get_by_role('radio', name='নেব না').first)
    s.yes('না, নেব না')
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'কাল এনার বক্স আর বুক হবে না — দাম বা ট্রিপ থেকেও বাদ যাবেন')

    # Cook 3 never sends: the delivery man (for the Operation Head) calls her and sends it for her.
    who = 'রাইডার জুয়েল (অফিস খ-এর)'
    s.as_app('01400000002', who)
    s.goto('/shahidar')
    s.say(who, 'গৃহিণী নাসরিন এখনো কালকের মেনু পাঠাননি — লাল লেখায় দেখাচ্ছে')
    s.scroll_to('এঁর হয়ে পাঠান')
    s.say(who, 'ফোন করে শুনে নিয়ে "এঁর হয়ে পাঠান" চাপলেন')
    s.tap(s.page.get_by_text('এঁর হয়ে পাঠান').first, 2)
    s.page.wait_for_load_state('networkidle')
    f = s.page.locator('form').filter(has=s.page.locator('textarea')).first
    f.locator('textarea').scroll_into_view_if_needed()
    f.locator('textarea').fill('পোলাও, মুরগির রোস্ট, সালাদ')
    f.locator('input[type=number]').first.fill('160')
    s.say(who, 'নাসরিনের হয়ে লিখলেন: পোলাও, মুরগির রোস্ট, সালাদ · ৳১৬০', 3)
    s.tap(f.locator('button[type=submit]'))
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'পাঠানো হলো — গৃহিণীও তাঁর অ্যাপে দেখবেন')


def main(chapters):
    with sync_playwright() as p:
        b = p.chromium.launch(executable_path=os.environ.get('CHROME', '/usr/bin/google-chrome'))
        ctx_args = {'viewport': {'width': 390, 'height': 844}, 'device_scale_factor': 1, 'locale': 'bn-BD', 'timezone_id': 'Asia/Dhaka'}
        if os.environ.get('VIDEO'):
            ctx_args['record_video_dir'] = os.environ['VIDEO']
            ctx_args['record_video_size'] = {'width': 390, 'height': 844}
        ctx = b.new_context(**ctx_args)
        ctx.add_init_script(CAPTION_JS)
        # Nothing from outside (fonts, map tiles): the copy runs offline, and waiting on them only slows it.
        ctx.route(lambda url: not url.startswith(BASE) and not url.startswith('data:') and not url.startswith('blob:'), lambda r: r.abort())
        page = ctx.new_page()
        page.set_default_timeout(15000)
        s = Show(page)
        try:
            for ch in chapters:
                globals()['chapter_' + ch](s)
        finally:
            s.shot('end')
            ctx.close()
            b.close()


if __name__ == '__main__':
    main(sys.argv[1:])


def row_action(s, row_text, label):
    for attempt in range(4):
        try:
            s.page.wait_for_load_state('networkidle')
            time.sleep(0.8)
            row = s.page.locator('tr').filter(has_text=row_text).first
            row.scroll_into_view_if_needed()
            s.tap(row.locator('button, a').filter(has_text=label).first, 1.5)
            return
        except Exception:
            if attempt == 3:
                raise


def modal(s):
    return s.page.locator('.fi-modal-window:visible, [role=dialog]:visible').last


def chapter_cx(s):
    s.card('পর্ব ২ · রাতে Customer Experience', ['নতুন লিডদের ফোন — রিমার্ক, কেউ রাজি, কেউ না', 'রাজি গ্রাহককে অফিসে যোগ করে গৃহিণীর সাথে জোড়া', '"কাল দেব না" বলা গৃহিণীর গ্রাহককে ফোন', 'অফিসের রিসিভারকে ফোন করে ঠিক করা'])
    who = 'Customer Experience নাজমা'
    s.as_admin('01500000001', who)
    s.goto('/admin/call-list')
    s.say(who, '"যোগাযোগ করতে হবে" — আজকের নতুন ৩ জন লিড। একে একে ফোন করবেন')

    # 1) Imon agrees: remark, close, add as a regular customer.
    row_action(s, 'ইমন', 'রিমার্কস')
    m = modal(s)
    m.locator('textarea').first.fill('কথা হলো। সবুজ সফটওয়্যারে কাজ করেন, কাল থেকে দুপুরে খাবেন। দাম ১৫০-এর মধ্যে চান।')
    s.say(who, 'ইমন রাজি — কী কথা হলো লিখলেন', 3)
    m.get_by_label('কথা শেষ — তালিকা থেকে সরিয়ে দিন').check()
    s.wait(1.2)
    m.get_by_label('নিয়মিত গ্রাহক').check()
    s.wait(1)
    m.get_by_label('ডেলিভারির ঠিকানা').fill('সবুজ সফটওয়্যার লিমিটেড, উত্তর বাড্ডা')
    s.say(who, '"কথা শেষ" টিক দিয়ে ইমনকে নিয়মিত গ্রাহক হিসেবে যোগ করছেন', 3)
    m.get_by_role('button', name='রাখুন').click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'ইমন এখন দাওয়াতের গ্রাহক — তালিকা থেকে সরে গেছেন')

    # 2) Rubina: not now — a remark, stays on the list.
    row_action(s, 'রুবিনা', 'রিমার্কস')
    m = modal(s)
    m.locator('textarea').first.fill('দাম শুনেছেন, এখন নেবেন না। মাসের শুরুতে আবার ফোন করতে বলেছেন।')
    s.say(who, 'রুবিনা "এখন না" বললেন — কারণ লিখে রাখলেন, তালিকায় থেকে যাবেন', 3)
    m.get_by_role('button', name='রাখুন').click()
    s.page.wait_for_load_state('networkidle')

    # 3) Jahid: no answer, twice.
    for n in (1, 2):
        row_action(s, 'জাহিদ', 'রিমার্কস')
        m = modal(s)
        m.locator('textarea').first.fill(f'{"প্রথমবার" if n == 1 else "ফলো-আপে আবার"} ফোন করলাম — ধরেননি।')
        m.get_by_label('ফোন ধরেননি').check() if m.get_by_label('ফোন ধরেননি').count() else None
        s.say(who, f'জাহিদ ফোন ধরলেন না ({n} বার) — "ফোন ধরেননি" রেখে দিলেন, পরে আবার ফোন হবে', 3)
        m.get_by_role('button', name='রাখুন').click()
        s.page.wait_for_load_state('networkidle')
    s.say(who, 'তালিকায় রইলেন রুবিনা (এখন না) আর জাহিদ (ফোন ধরেননি) — অর্ডার ছাড়া')
    cx_part2(s, who)


def header_action(s, label):
    btn = s.page.locator('.fi-header button, .fi-header a').filter(has_text=label).first
    s.tap(btn, 1.5)


def customer_id(phone):
    return php(f'echo App\\Models\\Customer::whereHas("user", fn($q) => $q->where("phone", "{phone}"))->value("id");')


def chapter_cx2(s):
    s.as_admin('01500000001', 'Customer Experience নাজমা')
    cx_part2(s, 'Customer Experience নাজমা')


def cx_part2(s, who):
    # Imon: his office, then the cook the platform suggests.
    cid = customer_id('01800000021')
    php(f'App\\Models\\Customer::find({cid})->forceFill(["company_id" => App\\Models\\Company::orderBy("id")->value("id")])->save();')
    s.goto(f'/admin/customers/{cid}')
    s.say(who, 'ইমনের পাতা — অফিস "সবুজ সফটওয়্যার" বসানো হলো। এবার গৃহিণীর সাথে জোড়া')
    header_action(s, 'জুটি')
    m = modal(s)
    s.say(who, 'প্ল্যাটফর্ম কাছের গৃহিণী আর রাইডার নিজে থেকে বেছে দিয়েছে — গৃহিণীকে ফোন করে নিশ্চিত হয়ে "জমা দিন"', 4)
    m.get_by_role('button', name='জমা দিন').or_(m.get_by_role('button', name='Submit')).first.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'জোড়া হয়ে গেল — কাল সকালে ইমনের বক্স নিজে থেকেই বুক হবে')

    # The customer whose cook is off tomorrow.
    cid = customer_id('01800000020')
    s.goto(f'/admin/customers/{cid}')
    s.say(who, 'এই গ্রাহকের গৃহিণী রোকসানা কাল দেবেন না — গ্রাহককে ফোন করলেন')
    header_action(s, 'রিমার্কস')
    m = modal(s)
    m.locator('textarea').first.fill('জানালাম কাল গৃহিণী দেবেন না। উনি বললেন কাল বাইরে খেয়ে নেবেন, পরশু থেকে আবার নেবেন।')
    s.say(who, 'কী কথা হলো লিখলেন', 3)
    m.get_by_role('button', name='জমা দিন').or_(m.get_by_role('button', name='রাখুন')).or_(m.get_by_role('button', name='Submit')).first.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'রিমার্ক রইল — পরে যে-কেউ খুললে দেখবেন')

    # The office's receiver: called and set.
    s.goto('/admin/companies')
    s.say(who, 'অফিস "সবুজ সফটওয়্যার"-এর বক্স কে বুঝে নেবেন, এখনো ঠিক নেই — রিসেপশনে ফোন করলেন')
    row_action(s, 'সবুজ সফটওয়্যার', 'সম্পাদন করুন')
    m = modal(s)
    m.get_by_label('অফিসের যিনি নেবেন — নাম').fill('রিসেপশন — শারমিন')
    m.get_by_label('ওনার ফোন').fill('01800000001')
    s.say(who, 'রিসেপশনের শারমিন নেবেন, টাকা লাগবে না — নাম আর ফোন বসালেন। অফিসের কোড সকালে ওনার ফোনে যাবে', 4)
    m.get_by_role('button', name='সেভ').or_(m.get_by_role('button', name='Save')).or_(m.get_by_role('button', name='সংরক্ষণ')).first.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'রিসিভার ঠিক হলো')


def chapter_night(s):
    s.card('পর্ব ৩ · রাত — সিস্টেম নিজে', ['মেনু পাঠানোর সময় শেষ হলে যিনি পাঠাননি তাঁর আগের দামে "আজকের ঘরের খাবার" বসে', 'প্রত্যেক গ্রাহক কালকের খাবার আর দাম ফোনে পান'], 5)
    print(art('demo:training', 'journey', '--night'))
    who = 'গ্রাহক (অফিস খ)'
    s.as_app('01800000008', who)
    s.bell(1)
    s.say(who, 'ঘণ্টায় (🔔) রাতের বার্তা: কাল দুপুরে কোন খাবার আর দাম কত', 4.5)
    s.goto('/regular')
    s.scroll_to('খাবার নেবেন?')
    s.say(who, 'চাইলে "নেব না" চাপতে পারেন — কিছু না চাপলে খাবার আসবে', 3.5)


def chapter_morning(s):
    out = art('demo:training', 'journey', '--morning')
    print(out)
    lines = [l.strip() for l in out.splitlines() if 'কোড' in l]
    s.card('পর্ব ৪ · রাত ১২টা থেকে সকাল ৭টা — সিস্টেম নিজে', [
        'রাত ১২টা: গৃহিণী রোকসানার গ্রাহককে জানানো হলো "আজ খাবার নেই"',
        '"কাল নেব না" বলা গ্রাহকের বক্স বুক হয়নি',
        'সকাল ৭টা: সব গৃহিণীর আজকের মেনু পোস্ট হলো, নিয়মিত গ্রাহকদের বক্স বুক হলো',
        'অফিসের বক্স ১০ প্লেট করে ট্রিপে ভাগ হলো (অফিস খ: ১২ প্লেট → ২ ট্রিপ)',
        'প্রতি ট্রিপের রিসিভারের ফোনে অফিসের কোড গেল (SMS)',
    ] + lines, 9)
    who = 'গ্রাহক (বাসা, রোকসানার)'
    s.as_app('01800000020', who)
    s.bell(1)
    s.say(who, 'রোকসানা আজ দিচ্ছেন না — গ্রাহক রাতেই খবর পেয়েছেন', 4)


def assign(s, trip_text, rider):
    sec = s.page.locator('.dawat-trips section, .dawat-trips .fi-section').filter(has_text=trip_text).first
    sec.scroll_into_view_if_needed()
    s.wait(1)
    rid = php(f'echo App\\Models\\User::where("name", "like", "{rider}%")->value("id");')
    sec.locator('select').select_option(rid)
    s.wait(1)
    s.tap(sec.get_by_role('button', name='ঠিক আছে'), 2)
    s.page.wait_for_load_state('networkidle')


def chapter_dispatch(s):
    s.card('পর্ব ৫ · সকাল — অপারেশন হেড ট্রিপ ভাগ করেন', ['আজকের প্রতিটা ট্রিপ (অফিস) আর প্রতিটা বাসার বক্স', 'কোন রাইডার নেবেন ঠিক করেন', 'রাইডারের ফোনে সাথে সাথে নোটিফিকেশন'])
    who = 'অপারেশন হেড মাহফুজ'
    s.as_admin('01600000001', who)
    s.goto('/admin/dispatch')
    s.say(who, '"রাইডার বণ্টন" — আজকের সব ট্রিপ: কত প্লেট, ডেলিভারি চার্জ কত, কে নেবেন', 4.5)
    assign(s, 'সবুজ সফটওয়্যার', 'রাসেল')
    s.say(who, 'সবুজ সফটওয়্যারের ট্রিপ দিলেন রাসেলকে', 2.5)
    for t in ('ট্রিপ ১', 'ট্রিপ ২'):
        assign(s, 'নদী টেক্সটাইল (হেড অফিস) · ' + t, 'জুয়েল')
    s.say(who, 'নদী টেক্সটাইলের দুই ট্রিপ (১২ প্লেট) দিলেন জুয়েলকে', 2.5)
    assign(s, '· বাসা', 'রাসেল')
    s.say(who, 'বাসার বক্সটাও রাসেলকে — সব ট্রিপ "ঠিক করা"। এই ট্রিপগুলোর ডেলিভারি চার্জের ৫% ওনার আয়', 4.5)

    who = 'রাইডার রাসেল'
    s.as_app('01400000001', who)
    s.bell(1)
    s.say(who, 'ফোনে নোটিফিকেশন: কোন ট্রিপ, কত প্লেট, কয়টা বাসা থেকে তুলবেন', 5)


def cook_ready(s, phone, who):
    s.as_app(phone, who)
    s.goto('/cook')
    s.say(who, 'রান্না শেষ, প্রতিটা বক্সের ওপর খাবারের নাম লিখে রেখেছেন — এখন "খাবার তৈরি" চাপবেন', 4)
    s.tap(s.page.get_by_role('button', name='খাবার তৈরি').first, 2)
    if s.page.get_by_role('button', name='হ্যাঁ').count():
        s.yes('হ্যাঁ')
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'রাইডার সাথে সাথে খবর পেলেন — খাবার তৈরি', 3)


def chapter_noon(s):
    s.card('পর্ব ৬ · দুপুর — গৃহিণীরা খাবার তৈরি জানান', ['বক্সে খাবারের নাম গৃহিণী লেখেন', '"খাবার তৈরি" চাপলে রাইডার জানেন'])
    cook_ready(s, '01700000001', 'গৃহিণী রহিমা')
    cook_ready(s, '01700000002', 'গৃহিণী সালমা')
    php('foreach (App\\Models\\Kitchen::whereIn("id", App\\Models\\Order::whereDate("service_date", today())->whereNull("ready_at")->where("status", "booked")->where("meal_slot", "lunch")->pluck("kitchen_id"))->get() as $k) { try { app(App\\Services\\Kitchens\\CookActions::class)->ready($k, App\\Enums\\MealSlot::Lunch, null); } catch (Throwable $e) {} }')
    s.card('বাকি গৃহিণীরাও তৈরি জানালেন', ['নাসরিন আর শাহনাজও "খাবার তৈরি" চেপেছেন'], 3)


def office_round(s, phone, who, office, trip=None):
    s.as_app(phone, who)
    s.goto('/shahidar')
    s.say(who, f'আজকের কাজ: অফিসের কার্ড — {office}। কোন কোন গৃহিণীর বাসা থেকে তুলবেন লেখা আছে', 4)
    s.tap(s.page.locator('a').filter(has_text='রাউন্ড').first, 2.5)
    s.page.wait_for_load_state('networkidle')
    s.page.wait_for_selector('#next-title, #office-title', timeout=15000)
    s.say(who, 'রাউন্ডের পাতা: কোন ক্রমে কোন বাসায় যাবেন — ম্যাপসহ', 4)
    s.page.context.grant_permissions(['geolocation'])
    s.page.context.set_geolocation({'latitude': 23.7866, 'longitude': 90.4255})
    if s.page.get_by_role('button', name='রওনা দিচ্ছি').count():
        s.tap(s.page.get_by_role('button', name='রওনা দিচ্ছি'), 3)
        s.page.wait_for_load_state('networkidle')
        s.say(who, '"রওনা দিচ্ছি" চাপলেন — প্রথম গৃহিণী সাথে সাথে খবর পেলেন রাইডার আসছেন', 4)
    pick = s.page.locator('button').filter(has_text='বক্স নিয়েছি')
    s.page.wait_for_selector('button:has-text("বক্স নিয়েছি"), #office-title', timeout=15000)
    while pick.count():
        s.scroll_to('প্রতিটা বক্সে লিখুন')
        name = s.page.locator('#next-title').inner_text().strip()
        s.page.locator('#next-title').scroll_into_view_if_needed()
        s.say(who, f'{name}-এ পৌঁছেছেন। বক্স নিতে নিতে প্রতিটা বক্সে গ্রাহকের নাম আর ফোন নম্বর লিখছেন (তালিকা দেখে)', 5)
        s.tap(pick.first, 1.5)
        if s.page.locator('[role=dialog] button, dialog button').filter(has_text='হ্যাঁ').count():
            s.yes('হ্যাঁ')
        s.page.wait_for_load_state('networkidle')
        for _ in range(40):
            t = s.page.locator('#next-title')
            if not t.count() or t.inner_text().strip() != name:
                break
            time.sleep(0.25)
        s.wait(1)
        s.say(who, f'"বক্স নিয়েছি" — {name} সাথে সাথে খবর পেলেন কয়টা বক্স গেল আর কত টাকা পাবেন', 4)
    s.scroll_to('এখন অফিসে যান')
    s.say(who, 'সব বাসার বক্স তোলা শেষ — এখন অফিসের পথে', 3.5)


def office_handover(s, who, office, code, cash):
    s.tap(s.page.get_by_role('button', name='বক্স বুঝিয়ে দিচ্ছি').first, 2)
    s.say(who, f'{office}-এ পৌঁছে রিসিভারের কাছ থেকে ৪ অঙ্কের কোড চাইলেন (রিসিভার সকালে SMS-এ পেয়েছেন)', 4.5)
    inp = s.page.locator('input[inputmode=numeric][maxlength="4"]').first
    inp.scroll_into_view_if_needed()
    inp.type(code, delay=200 if SLOW else 0)
    if cash and s.page.get_by_text('নগদ পেয়েছি').count():
        s.page.get_by_text('নগদ পেয়েছি').first.click()
        s.say(who, 'গ্রাহকরা খাবারের দাম নগদে দিলেন — "নগদ পেয়েছি" টিক দিলেন', 4)
    s.tap(s.page.get_by_role('button', name='বুঝিয়ে দিয়েছি').first, 3)
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'বক্স বুঝিয়ে দেওয়া হলো — প্রত্যেক গ্রাহক খবর পেলেন খাবার পৌঁছেছে, আর ট্রিপের আসল ভাড়া বসে গেল', 5)


def drop_code(office, trip=1):
    return php(f'echo App\\Models\\OfficeDrop::whereHas("company", fn($q) => $q->where("name", "like", "{office}%"))->whereDate("service_date", today())->where("trip", {trip})->value("code");')


def chapter_rider(s):
    s.card('পর্ব ৭ · রাইডারের পুরো জার্নি', ['অফিসের কার্ড থেকে রাউন্ড শুরু', 'গৃহিণীর বাসায় বাসায় বক্স তোলা (বক্সে গ্রাহকের নাম লেখা)', 'অফিসে রিসিভারের কোড দিয়ে বুঝিয়ে দেওয়া, নগদ টাকা নেওয়া', 'বাসার বক্স গ্রাহকের কোড দিয়ে দেওয়া'])
    who = 'রাইডার রাসেল'
    office_round(s, '01400000001', who, 'সবুজ সফটওয়্যার')
    office_handover(s, who, 'সবুজ সফটওয়্যার', drop_code('সবুজ'), True)

    s.as_app('01700000001', 'গৃহিণী রহিমা')
    s.bell(1)
    s.say('গৃহিণী রহিমা', 'রহিমার ফোনে: "৩টা বক্স নিয়ে গেলেন রাসেল — আপনি পাবেন ৳…, দাওয়াত বিকাশে বা হাতে দেবে"', 5)
    s.as_app('01800000003', 'গ্রাহক (অফিস ক)')
    s.bell(1)
    s.say('গ্রাহক (অফিস ক)', 'গ্রাহকের ফোনে: খাবার পথে, তারপর পৌঁছেছে', 4.5)


def chapter_home(s):
    who = 'রাইডার রাসেল'
    s.as_app('01400000001', who)
    s.goto('/shahidar')
    s.scroll_to('গৃহিণীর কাছ থেকে বক্স তুলেছি')
    s.say(who, 'এবার বাসার বক্স: গৃহিণী শাহনাজের বাসা থেকে তুলবেন', 3.5)
    s.tap(s.page.get_by_role('button', name='গৃহিণীর কাছ থেকে বক্স তুলেছি').first, 2.5)
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'বক্স তুললেন — শাহনাজ খবর পেলেন, গ্রাহকও জানলেন খাবার পথে', 4)
    code = php('echo App\\Models\\Order::whereDate("service_date", today())->whereNull("office_drop_id")->where("status", "picked_up")->where("meal_slot", "lunch")->value("delivery_code");')
    inp = s.page.locator('input[placeholder="••••"]').first
    inp.scroll_into_view_if_needed()
    s.say(who, 'গ্রাহকের দরজায়: গ্রাহক অ্যাপে দেখা ৪ অঙ্কের কোড বললেন', 3.5)
    inp.type(code, delay=200 if SLOW else 0)
    s.page.get_by_text('টাকা পেয়েছি ·').first.click()
    s.say(who, 'কোড লিখলেন, নগদ টাকা নিলেন — "টাকা পেয়েছি" টিক', 3.5)
    s.tap(s.page.get_by_role('button', name='কোড দিয়ে বক্স দিয়েছি').first, 2.5)
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'বাসার বক্স পৌঁছে গেল', 3)


def chapter_rider2(s):
    s.card('অফিস খ — রাইডার জুয়েল', ['১২ প্লেট, তাই ২ ট্রিপ', 'প্রতি ট্রিপে দলের একজন রিসিভার — তিনি ২০% ছাড় পান', 'অফিস খ সাপ্তাহিক বিলে টাকা দেয় — রাইডার নগদ নেন না'], 6)
    who = 'রাইডার জুয়েল'
    office_round(s, '01400000002', who, 'নদী টেক্সটাইল')
    office_handover(s, who, 'নদী টেক্সটাইল', drop_code('নদী', 1), False)
    s.goto('/shahidar')
    if s.page.locator('a').filter(has_text='রাউন্ড শুরু').count():
        s.say(who, 'দ্বিতীয় ট্রিপটাও একইভাবে — বাসায় বাসায় তুলে অফিসে', 3)
        office_round(s, '01400000002', who, 'নদী টেক্সটাইল')
        office_handover(s, who, 'নদী টেক্সটাইল', drop_code('নদী', 2), False)


def chapter_accounts(s):
    s.card('পর্ব ৮ · হিসাব', ['ট্রিপের আসল ভাড়া আর প্রতি প্লেটে কত পড়ল', 'রাইডারের আয়', 'অপারেশন হেডের ভাগ (৫%)', 'রিসিভারের ছাড়'])
    who = 'রাইডার রাসেল'
    s.as_app('01400000001', who)
    s.goto('/shahidar/income')
    s.say(who, '"আমার আয়" — প্রতিটা পৌঁছানো বক্সের ডেলিভারি ভাড়া থেকে রাসেলের আয়', 4)
    s.tap(s.page.get_by_text('মোট পাবেন').first, 2)
    s.scroll_down(400)
    s.say(who, 'প্রতিটা বক্সে কত — নিচে দিনের হিসাব', 4)

    who = 'অপারেশন হেড মাহফুজ'
    s.as_admin('01600000001', who)
    s.goto('/admin/ops-head-income')
    s.say(who, '"অপারেশন হেডের আয়" — উনি যে ট্রিপগুলো ঠিক করেছেন, তার প্রতিটা পৌঁছানো বক্সের ডেলিভারি চার্জের ৫%', 5.5)
    s.scroll_down(500)
    s.wait(2)

    who = 'অ্যাডমিন'
    s.as_admin('01300000001', who)
    s.goto('/admin/delivery-fees')
    s.say(who, 'অ্যাডমিন: আজকের ট্রিপের ভাড়া — কিলোমিটার, গৃহিণীর বাড়ি, প্লেট, প্রতি প্লেটে কত', 5.5)
    s.scroll_down(600)
    s.wait(2.5)
    s.goto('/admin/orders')
    s.say(who, 'অর্ডার তালিকা: প্রতিটা বক্সের খাবারের দাম, ডেলিভারি, রিসিভারের ছাড়, অবস্থা', 5)


def chapter_cash(s):
    s.card('পর্ব ৯ · নগদ টাকা দাওয়াতে পৌঁছানো', ['রাইডার → অপারেশন হেড ("দিলাম" — "বুঝে পেয়েছি")', 'অপারেশন হেড → দাওয়াত (অ্যাডমিন "টাকা বুঝে পেয়েছি")'])
    who = 'রাইডার রাসেল'
    s.as_app('01400000001', who)
    s.goto('/shahidar/cash')
    s.say(who, '"হাতের টাকা": আজ গ্রাহকদের কাছ থেকে যত নগদ নিয়েছেন — অপারেশন হেড মাহফুজকে দেবেন', 5)
    s.tap(s.page.locator('button').filter(has_text='দিলাম').first, 1.5)
    s.yes('হ্যাঁ, দিয়েছি')
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'হাতে দিয়ে "দিলাম" চাপলেন — মাহফুজ বুঝে নিলে তবেই রাসেলের হাত থেকে কমবে', 5)

    who = 'অপারেশন হেড মাহফুজ'
    s.as_admin('01600000001', who)
    s.goto('/admin/ops-cash')
    s.say(who, '"হাতের টাকা (রাইডার থেকে)" — রাসেল কত দিয়েছেন দেখাচ্ছে; গুনে মিলিয়ে নিলেন', 5)
    s.tap(s.page.locator('button').filter(has_text='বুঝে পেয়েছি').first, 1.5)
    modal(s).get_by_role('button', name='নিশ্চিত').or_(modal(s).get_by_role('button', name='Confirm')).or_(modal(s).locator('button').filter(has_text='বুঝে পেয়েছি')).last.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, '"বুঝে পেয়েছি" — টাকা এখন মাহফুজের হাতে ধরা, রাসেল খবর পেলেন', 4.5)
    s.tap(s.page.locator('button').filter(has_text='দাওয়াতকে দিলাম').first, 1.5)
    m = modal(s)
    m.locator('input').first.fill('অফিসে হাতে দিলাম')
    s.say(who, 'দিনের শেষে সব টাকা দাওয়াতের অফিসে দিলেন — "দাওয়াতকে দিলাম"', 3.5)
    m.locator('button').filter(has_text='দাওয়াতকে দিলাম').or_(m.get_by_role('button', name='নিশ্চিত')).last.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'অ্যাডমিনের ফোনে খবর গেল', 3)

    who = 'অ্যাডমিন'
    s.as_admin('01300000001', who)
    s.goto('/admin/money')
    s.say(who, '"টাকার হিসাব": মাহফুজ (অপারেশন হেড) বলেছেন দিয়েছেন — গুনে বুঝে নেবেন', 5)
    row_action(s, 'মাহফুজ', 'টাকা বুঝে পেয়েছি')
    m = modal(s)
    m.locator('button').filter(has_text='টাকা বুঝে পেয়েছি').or_(m.get_by_role('button', name='নিশ্চিত')).last.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'বুঝে নিলেন — আজকের নগদ দাওয়াতে জমা হলো', 4)


def chapter_nextday(s):
    s.card('পর্ব ১০ · পরদিন — গৃহিণীর টাকা আর সাপ্তাহিক বিল', ['দাওয়াত গৃহিণীদের পাওনা বিকাশে বা হাতে দেয়', 'গৃহিণী সাথে সাথে খবর পান', 'অফিস খ-এর সাপ্তাহিক বিল তৈরি, গ্রাহক টাকা দিলে বিলে লেখা'])
    who = 'অ্যাডমিন'
    s.as_admin('01300000001', who)
    s.goto('/admin/money')
    s.scroll_to('গৃহিণীদের পাওনা')
    s.say(who, 'গৃহিণীদের পাওনা — কে কত পাবেন (খাবারের দাম থেকে দাওয়াতের অংশ বাদে)', 5)
    row_action(s, 'রহিমা', 'পরিশোধ করেছি')
    m = modal(s)
    m.locator('input').first.fill('বিকাশে পাঠালাম — ট্রানজেকশন 9XK2LM')
    s.say(who, 'রহিমাকে বিকাশে পাঠিয়ে লিখলেন কীভাবে দিলেন', 3.5)
    m.locator('button').filter(has_text='পরিশোধ করেছি').or_(m.get_by_role('button', name='নিশ্চিত')).last.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'পরিশোধ লেখা হলো', 2.5)

    who = 'গৃহিণী রহিমা'
    s.as_app('01700000001', who)
    s.bell(1)
    s.say(who, 'রহিমার ফোনে: "দাওয়াত আপনাকে ৳… দিয়েছে" — কীভাবে দিয়েছে সহ', 4.5)
    s.goto('/cook/money')
    s.say(who, '"টাকার হিসাব": কোন দিনের কোন খাবারের টাকা — দাওয়াত দিয়েছে বলে লেখা আছে। টাকা মিলিয়ে নিশ্চিত করবেন', 5)
    btn = s.page.locator('button').filter(has_text='সব টাকা একসাথে বুঝে পেয়েছি')
    if not btn.count():
        btn = s.page.locator('button').filter(has_text='টাকা বুঝে পেয়েছি')
    s.tap(btn.first, 1.5)
    s.yes('হ্যাঁ, সব পেয়েছি') if s.page.get_by_role('button', name='হ্যাঁ, সব পেয়েছি').count() else s.yes('হ্যাঁ, পেয়েছি')
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'রহিমা "বুঝে পেয়েছি" চাপলেন — দাওয়াতও দেখবে গৃহিণী টাকা পেয়েছেন', 4)
    s.goto('/cook/paid')
    s.say(who, '"পাওয়া টাকা" পাতায় কবে কত পেলেন সব লেখা', 4.5)

    who = 'অ্যাডমিন'
    s.as_admin('01300000001', who)
    cid = customer_id('01800000009')
    s.goto(f'/admin/customers/{cid}')
    s.say(who, 'অফিস খ-এর গ্রাহক সাপ্তাহিক বিলে দেন — সপ্তাহ শেষে বিল নিজে থেকে যায়; এখানে হাতে তৈরি করে দেখাচ্ছেন', 5)
    header_action(s, 'বিল তৈরি করুন')
    m = modal(s)
    m.locator('button[type=submit]').last.click()
    s.page.wait_for_load_state('networkidle')
    s.say(who, 'বিল তৈরি হলো — গ্রাহক অ্যাপে আর লিংকে দেখবেন, বিকাশে টাকা দেবেন', 4.5)
    chapter_billview(s)


def chapter_billview(s):
    s.as_app('01800000009', 'গ্রাহক (অফিস খ)')
    s.goto('/regular/money')
    s.say('গ্রাহক (অফিস খ)', 'গ্রাহকের "টাকার হিসাব": বিল, কোন দিনের কোন খাবার, মোট কত', 5)


def chapter_end(s):
    who = 'অ্যাডমিন'
    s.as_admin('01300000001', who)
    s.goto('/admin')
    s.say(who, 'ড্যাশবোর্ড — আজ কত বক্স গেল, কত টাকা, কার কী বাকি', 5)
    s.scroll_down(700)
    s.wait(3)
    s.card('শেষ — একদিনের পুরো জার্নি', ['আগের সন্ধ্যা: মেনু, "কাল নেব না/দেব না", নতুন গ্রাহক', 'সকাল: বক্স বুক, ট্রিপ ভাগ, রাইডারকে নোটিফিকেশন', 'দুপুর: খাবার তৈরি → বক্স তোলা → অফিস/বাসায় পৌঁছানো', 'বিকেল: নগদ রাইডার → অপারেশন হেড → দাওয়াত', 'পরদিন: গৃহিণীর টাকা বিকাশে/হাতে, সাপ্তাহিক বিল'], 8)
