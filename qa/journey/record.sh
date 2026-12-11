#!/bin/bash
# Records every chapter into its own clip, then joins them into one mp4.
cd "$(dirname "$0")"
rm -rf clips step.txt; mkdir -p clips
python3 -u -c "
import subprocess
from lib import php
subprocess.run('cd ../.. && php artisan demo:training journey > /dev/null 2>&1', shell=True)
print(php('App\\\\Models\\\\AppSetting::put(\"cutoffs\", [\"cook_tomorrow_from\"=>\"00:00\",\"cook_tomorrow_until\"=>\"24:00\",\"menu_reminder\"=>\"23:58\",\"menu_until\"=>\"24:00\",\"menu_publish\"=>\"07:00\",\"ready_lunch_from\"=>\"00:00\",\"ready_lunch_to\"=>\"24:00\",\"ready_dinner_from\"=>\"00:00\",\"ready_dinner_to\"=>\"24:00\",\"customer_tomorrow_until\"=>\"24:00\"]); echo \"fresh\";'))
"
i=0
for ch in intro evening cx night morning dispatch noon rider home rider2 accounts cash nextday end; do
  i=$((i+1)); n=$(printf '%02d' $i)
  rm -rf vid; 
  SLOW=1 VIDEO=$PWD/vid timeout 1200 python3 -u -c "import video; video.main(['$ch'])" > log-$n-$ch.txt 2>&1
  code=$?
  f=$(ls vid/*.webm 2>/dev/null | head -1)
  [ -n "$f" ] && mv "$f" clips/$n-$ch.webm
  echo "$n $ch exit=$code"
done

# One phone-sized mp4 (2× for a sharp phone screen).
cd clips
for f in *.webm; do ffmpeg -loglevel error -y -i "$f" -vf "scale=780:1688:flags=lanczos,fps=25,format=yuv420p" -c:v libx264 -preset veryfast -crf 23 -an "${f%.webm}.mp4"; done
ls *.mp4 | sed "s/^/file '/; s/$/'/" > list.txt
ffmpeg -loglevel error -y -f concat -safe 0 -i list.txt -c copy -movflags +faststart ../dawat-journey.mp4
echo "→ qa/journey/dawat-journey.mp4"
