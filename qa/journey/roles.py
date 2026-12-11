"""F187 follow-up: one video per role, cut from the day's recording, with spoken intro/outro cards."""
import os, re, json, subprocess, glob, html
os.environ.setdefault('VOICE', os.path.join(os.path.dirname(os.path.abspath(__file__)), 'voice-roles'))
os.environ.setdefault('SSL_CERT_FILE', '/root/.ccr/ca-bundle.crt')
import soundfile as sf
from video import speak
from playwright.sync_api import sync_playwright

CH = {'02': 'evening', '03': 'cx', '04': 'night', '05': 'morning', '06': 'dispatch', '07': 'noon', '08': 'rider', '09': 'home',
      '10': 'rider2', '11': 'accounts', '12': 'cash', '13': 'nextday', '14': 'end'}


def entries():
    out = []
    for n, ch in CH.items():
        cues = json.load(open(f'voice/{n}/cues.json'))
        lines = [l for l in open(f'log-{n}-{ch}.txt', encoding='utf-8') if l.startswith('== ') or re.match(r'^\[\d+\] ', l)]
        assert len(lines) == len(cues), (n, len(lines), len(cues))
        prev_end = 0.0
        for line, (t, wav) in zip(lines, cues):
            d = sf.info(wav).frames / sf.info(wav).samplerate
            card = line.startswith('== ')
            who, text = ('', line[3:].strip()) if card else line.split('] ', 1)[1].split(': ', 1)
            out.append({'clip': n, 'card': card, 'who': who, 'text': text.strip(), 'start': prev_end, 'end': t + d + 0.6})
            prev_end = t + d + 0.6
    return out


def role_of(e):
    w = e['who']
    for key, pre in (('cook', 'গৃহিণী'), ('customer', 'গ্রাহক'), ('ops', 'অপারেশন হেড'), ('delivery', 'রাইডার'), ('cx', 'Customer Experience')):
        if w.startswith(pre):
            return key
    return 'admin'


def pick(es, role):
    sel = []
    for e in es:
        if e['card']:
            continue
        r = role_of(e)
        if role == 'money':
            ok = e['clip'] in ('11', '12', '13') or (r == 'delivery' and re.search(r'নগদ|টাকা পেয়েছি', e['text'])) \
                or (r == 'cook' and 'পাবেন' in e['text'])
        else:
            ok = r == role
        if ok:
            sel.append(e)
    # merge neighbours from the same clip
    segs = []
    for e in sel:
        if segs and segs[-1]['clip'] == e['clip'] and abs(segs[-1]['end'] - e['start']) < 0.01:
            segs[-1]['end'] = e['end']
        else:
            segs.append(dict(clip=e['clip'], start=e['start'], end=e['end']))
    return segs


CARD = '''<html><body style="margin:0;width:390px;height:844px;background:#1f4d33;color:#fff;font-family:'Noto Sans Bengali',sans-serif;display:flex;align-items:center">
<div style="padding:24px"><div style="font-size:13px;opacity:.75">দাওয়াত · {sub}</div><h1 style="font-size:27px;line-height:1.3;margin:8px 0 14px">{title}</h1>{body}</div></body></html>'''


def card_clip(path, sub, title, sections, voice_text):
    body = ''
    for head, items in sections:
        body += f'<div style="font-weight:700;font-size:17px;margin:12px 0 4px;color:#ffd27a">{html.escape(head)}</div><ul style="font-size:15.5px;line-height:1.5;padding-left:20px;margin:0">'
        body += ''.join(f'<li>{html.escape(i)}</li>' for i in items) + '</ul>'
    with sync_playwright() as p:
        b = p.chromium.launch(executable_path=os.environ.get('CHROME', '/usr/bin/google-chrome'))
        pg = b.new_page(viewport={'width': 390, 'height': 844}, device_scale_factor=2)
        pg.set_content(CARD.format(sub=html.escape(sub), title=html.escape(title), body=body))
        pg.screenshot(path=path + '.png')
        b.close()
    wav, dur = speak(voice_text)
    subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-loop', '1', '-i', path + '.png', '-i', wav, '-af', 'apad=pad_dur=1.2',
                    '-t', str(dur + 1.2), '-vf', 'scale=780:1688,fps=25,format=yuv420p', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23',
                    '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-ac', '1', path], check=True)


def cut(seg, path):
    subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-ss', f"{seg['start']:.2f}", '-to', f"{seg['end']:.2f}", '-i', f"clips/{seg['clip']}-{CH[seg['clip']]}.mp4",
                    '-vf', 'fps=25,format=yuv420p', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-ac', '1', path], check=True)


def build(role, info):
    d = f'roles/{role}'
    os.makedirs(d, exist_ok=True)
    parts = []
    card_clip(f'{d}/00-intro.mp4', info['sub'], info['title'], [('আপনার কাজ — সময় ধরে', info['do'])],
              info['title'] + '। এই ভিডিওতে দেখবেন আপনার কাজ, কখন কী করবেন। ' + '। '.join(info['do']))
    parts.append(f'{d}/00-intro.mp4')
    for i, seg in enumerate(pick(ALL, role)):
        cut(seg, f'{d}/{i + 1:02d}.mp4')
        parts.append(f'{d}/{i + 1:02d}.mp4')
    card_clip(f'{d}/99-outro.mp4', info['sub'], 'মনে রাখবেন', [('যা করবেন', info['do_short']), ('যা করবেন না', info['dont'])],
              'মনে রাখবেন। যা করবেন: ' + '। '.join(info['do_short']) + '। যা করবেন না: ' + '। '.join(info['dont']) + '। কোনো সমস্যা হলে দাওয়াতকে ফোন করুন।')
    parts.append(f'{d}/99-outro.mp4')
    open(f'{d}/list.txt', 'w').write(''.join(f"file '{os.path.abspath(x)}'\n" for x in parts))
    out = f"roles/{info['file']}"
    subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-f', 'concat', '-safe', '0', '-i', f'{d}/list.txt', '-c:v', 'copy',
                    '-af', 'loudnorm=I=-16:TP=-1.5:LRA=11', '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-movflags', '+faststart', out], check=True)
    for x in parts:
        os.remove(x)
    print(role, out, flush=True)


ROLES = json.load(open('roles.json', encoding='utf-8'))
ALL = entries()

if __name__ == '__main__':
    import sys
    for r in (sys.argv[1:] or ROLES.keys()):
        build(r, ROLES[r])
