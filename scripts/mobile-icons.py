"""Owner (24 Dec): app icons and splash for a store app from the site's own icons.
Run: python3 scripts/mobile-icons.py customer   (writes into mobile/<app>/android and ios)."""
import json, os, sys
from PIL import Image

app = sys.argv[1] if len(sys.argv) > 1 else 'customer'
base = f'mobile/{app}'
icon = Image.open('public/icons/icon-512.png').convert('RGB')
mask = Image.open('public/icons/icon-512-maskable.png').convert('RGB')
mark = Image.open('public/brand/lockup.png').convert('RGBA')
cream = (0xFB, 0xF8, 0xF1)

res = f'{base}/android/app/src/main/res'
for d, px in {'mdpi': 48, 'hdpi': 72, 'xhdpi': 96, 'xxhdpi': 144, 'xxxhdpi': 192}.items():
    out = f'{res}/mipmap-{d}'
    os.makedirs(out, exist_ok=True)
    icon.resize((px, px), Image.LANCZOS).save(f'{out}/ic_launcher.png')
    icon.resize((px, px), Image.LANCZOS).save(f'{out}/ic_launcher_round.png')
    # Android shows only the middle 72 of the 108 units of an adaptive icon, so the whole
    # maskable icon goes inside that part (as Chrome does for the installed website).
    fg = int(px * 108 / 48)
    inner = round(fg * 72 / 108)
    layer = Image.new('RGB', (fg, fg), cream)
    layer.paste(mask.resize((inner, inner), Image.LANCZOS), ((fg - inner) // 2,) * 2)
    layer.save(f'{out}/ic_launcher_foreground.png')

def splash(w, h):
    s = Image.new('RGB', (w, h), cream)
    m = mark.copy()
    m.thumbnail((int(min(w, h) * 0.45),) * 2, Image.LANCZOS)
    s.paste(m, ((w - m.width) // 2, (h - m.height) // 2), m)
    return s

for name in os.listdir(res):
    if name.startswith('drawable') and os.path.isfile(f'{res}/{name}/splash.png'):
        w, h = Image.open(f'{res}/{name}/splash.png').size
        splash(w, h).save(f'{res}/{name}/splash.png')

ios = f'{base}/ios/App/App/Assets.xcassets'
icon.resize((1024, 1024), Image.LANCZOS).save(f'{ios}/AppIcon.appiconset/AppIcon-512@2x.png')
for f in os.listdir(f'{ios}/Splash.imageset'):
    if f.endswith('.png'):
        w, h = Image.open(f'{ios}/Splash.imageset/{f}').size
        splash(w, h).save(f'{ios}/Splash.imageset/{f}')
# The name under the icon on the phone: the short one (the long one is for the store listing).
short = json.load(open('mobile/apps.json'))[app]['short']
strings = f'{res}/values/strings.xml'
x = open(strings, encoding='utf-8').read()
import re
x = re.sub(r'(<string name="(?:app_name|title_activity_main)">)[^<]*(</string>)', lambda m: m.group(1) + short + m.group(2), x)
open(strings, 'w', encoding='utf-8').write(x)
plist = f'{base}/ios/App/App/Info.plist'
if os.path.isfile(plist):
    y = open(plist, encoding='utf-8').read()
    y = re.sub(r'(<key>CFBundleDisplayName</key>\s*<string>)[^<]*(</string>)', lambda m: m.group(1) + short + m.group(2), y)
    open(plist, 'w', encoding='utf-8').write(y)
print('icons, splash and name written for', app)
