"""Lay each narration wav at its moment and put it under the clip: mix.py clip.webm cues.json out.mp4"""
import json, subprocess, sys
clip, cues, out = sys.argv[1:4]
cues = json.load(open(cues)) if cues != '-' else []
args = ['ffmpeg', '-loglevel', 'error', '-y', '-i', clip]
for _, w in cues:
    args += ['-i', w]
vf = 'scale=780:1688:flags=lanczos,fps=25,format=yuv420p'
if cues:
    parts = ''.join(f'[{i + 1}:a]adelay={int(t * 1000)}:all=1,aresample=44100[a{i}];' for i, (t, _) in enumerate(cues))
    mixin = ''.join(f'[a{i}]' for i in range(len(cues)))
    fc = f'{parts}{mixin}amix=inputs={len(cues)}:normalize=0:dropout_transition=0,apad[aout]'
    args += ['-filter_complex', fc, '-map', '0:v', '-map', '[aout]', '-shortest']
else:
    args += ['-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=mono', '-map', '0:v', '-map', '1:a', '-shortest']
args += ['-vf', vf, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-c:a', 'aac', '-b:a', '96k', '-ac', '1', '-ar', '44100', out]
subprocess.run(args, check=True)
