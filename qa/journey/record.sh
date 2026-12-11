#!/bin/bash
cd "$(dirname "$0")"
rm -rf clips voice step.txt; mkdir -p clips voice
python3 -u -c "
import subprocess
from lib import php
subprocess.run('cd ../.. && php artisan demo:training journey > /dev/null 2>&1', shell=True)
print(php('App\\\\Models\\\\AppSetting::put(\"cutoffs\", [\"cook_tomorrow_from\"=>\"00:00\",\"cook_tomorrow_until\"=>\"24:00\",\"menu_reminder\"=>\"23:58\",\"menu_until\"=>\"24:00\",\"menu_publish\"=>\"07:00\",\"ready_lunch_from\"=>\"00:00\",\"ready_lunch_to\"=>\"24:00\",\"ready_dinner_from\"=>\"00:00\",\"ready_dinner_to\"=>\"24:00\",\"customer_tomorrow_until\"=>\"24:00\"]); echo \"fresh\";'))
"
i=0
for ch in intro evening cx night morning dispatch noon rider home rider2 accounts cash nextday end; do
  i=$((i+1)); n=$(printf '%02d' $i)
  rm -rf vid
  SLOW=1 VIDEO=$PWD/vid VOICE=$PWD/voice/$n timeout 1500 python3 -u -c "import video; video.main(['$ch'])" > log-$n-$ch.txt 2>&1
  code=$?
  f=$(ls vid/*.webm 2>/dev/null | head -1)
  [ -n "$f" ] && mv "$f" clips/$n-$ch.webm && python3 mix.py clips/$n-$ch.webm voice/$n/cues.json clips/$n-$ch.mp4
  echo "$n $ch exit=$code"
done
cd clips && ls [0-9]*.mp4 | sort | sed "s/^/file '/; s/$/'/" > list.txt
ffmpeg -loglevel error -y -f concat -safe 0 -i list.txt -c copy -movflags +faststart ../dawat-journey.mp4
echo done
