#!/bin/bash
# Record the three how-to videos: tut/<name>.mp4 (raw clip kept in keep/<name>.webm)
cd "$(dirname "$0")"
mkdir -p tut keep
for t in ${@:-cook customer delivery}; do
  rm -rf vid tutvoice/$t; mkdir -p tutvoice/$t
  SLOW=1 VIDEO=$PWD/vid VOICE=$PWD/tutvoice/$t timeout 1500 python3 -u tutorial.py $t > tut/log-$t.txt 2>&1
  echo "$t record exit=$?"
  mv "$(ls vid/*.webm | head -1)" keep/$t.webm
  python3 finish.py keep/$t.webm tutvoice/$t tut/$t.mp4 && echo "$t done"
done
