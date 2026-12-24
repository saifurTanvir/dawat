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
    fg = int(px * 108 / 48)
    mask.resize((fg, fg), Image.LANCZOS).save(f'{out}/ic_launcher_foreground.png')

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
print('icons and splash written for', app)
