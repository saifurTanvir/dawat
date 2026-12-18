"""Clip + narration + Bangla subtitles (burned in a band under the phone screen):
finish.py clip.webm voicedir out.mp4"""
import json, os, subprocess, sys
clip, vdir, out = sys.argv[1:4]
W, H, BAND = 780, 1688, 260
cues = json.load(open(os.path.join(vdir, 'cues.json')))
subs = json.load(open(os.path.join(vdir, 'subs.json')))
gp = os.path.join(vdir, 'gaps.json')
gaps = json.load(open(gp)) if os.path.exists(gp) else []


def shift(t):
    """Time in the cut video: minus every cut-out gap before t."""
    return t - sum(min(b, t) - a for a, b in gaps if a < t)


cues = [[shift(t), w] for t, w in cues]
subs = [[shift(t), d, x] for t, d, x in subs]


def ts(t):
    h, m = int(t // 3600), int(t % 3600 // 60)
    return f'{h}:{m:02d}:{t % 60:05.2f}'


ass = os.path.join(vdir, 'subs.ass')
with open(ass, 'w') as f:
    f.write(f'''[Script Info]
ScriptType: v4.00+
PlayResX: {W}
PlayResY: {H + BAND}
WrapStyle: 0

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Bn,Noto Sans Bengali,40,&H00FFFFFF,&H00FFFFFF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,1,0,0,8,36,36,{H + 34},1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
''')
    for i, (start, dur, text) in enumerate(subs):
        end = start + dur + 0.4
        if i + 1 < len(subs):
            end = min(end, subs[i + 1][0] - 0.02)
        f.write(f'Dialogue: 0,{ts(start)},{ts(max(end, start + 0.8))},Bn,,0,0,0,,{text}\n')

keep = ''
if gaps:
    cond = '+'.join(f'between(t,{a},{b})' for a, b in gaps)
    keep = f"select='not({cond})',setpts=N/25/TB,"

# 1) picture: cut gaps, scale, band, subtitles
tmpv = out + '.v.mp4'
subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-i', clip, '-an', '-vf',
                f'fps=25,{keep}scale={W}:{H}:flags=lanczos,pad={W}:{H + BAND}:0:0:color=0x1f4d33,'
                f'ass={ass}:fontsdir=/root/.fonts:shaping=complex,format=yuv420p',
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', tmpv], check=True)
dur = float(subprocess.run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', tmpv],
                           capture_output=True, text=True).stdout.strip())
# 2) sound: every sentence at its moment, as long as the picture
tmpa = out + '.a.wav'
args = ['ffmpeg', '-loglevel', 'error', '-y']
for _, w in cues:
    args += ['-i', w]
parts = ''.join(f'[{i}:a]adelay={int(max(0, t) * 1000)}:all=1,aresample=44100[a{i}];' for i, (t, _) in enumerate(cues))
mixin = ''.join(f'[a{i}]' for i in range(len(cues)))
args += ['-filter_complex', f'{parts}{mixin}amix=inputs={len(cues)}:normalize=0:dropout_transition=0,apad=whole_dur={dur},atrim=0:{dur},loudnorm=I=-16:TP=-1.5[aout]',
         '-map', '[aout]', '-ac', '1', '-ar', '44100', tmpa]
subprocess.run(args, check=True)
# 3) together
subprocess.run(['ffmpeg', '-loglevel', 'error', '-y', '-i', tmpv, '-i', tmpa, '-c:v', 'copy', '-c:a', 'aac', '-b:a', '96k',
                '-shortest', '-movflags', '+faststart', out], check=True)
os.remove(tmpv)
os.remove(tmpa)
