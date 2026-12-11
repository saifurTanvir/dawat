#!/bin/bash
# Pass 1: walk the whole day once with no pauses, only to make every narration wav (cached by text).
cd "$(dirname "$0")"
rm -f step.txt
python3 -u -c "
import subprocess
from lib import php
subprocess.run('cd ../.. && php artisan demo:training journey > /dev/null 2>&1', shell=True)
print(php('App\\\\Models\\\\AppSetting::put(\"cutoffs\", [\"cook_tomorrow_from\"=>\"00:00\",\"cook_tomorrow_until\"=>\"24:00\",\"menu_reminder\"=>\"23:58\",\"menu_until\"=>\"24:00\",\"menu_publish\"=>\"07:00\",\"ready_lunch_from\"=>\"00:00\",\"ready_lunch_to\"=>\"24:00\",\"ready_dinner_from\"=>\"00:00\",\"ready_dinner_to\"=>\"24:00\",\"customer_tomorrow_until\"=>\"24:00\"]); echo \"fresh\";'))
"
for ch in intro evening cx night morning dispatch noon rider home rider2 accounts cash nextday end; do
  SLOW=0 VOICE=$PWD/voice-dry timeout 1500 python3 -u -c "import video; video.main(['$ch'])" > dry-$ch.txt 2>&1
  echo "$ch exit=$?"
done
