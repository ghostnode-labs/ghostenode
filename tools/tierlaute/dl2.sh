#!/bin/bash
cd "$(dirname "$0")/.."
UA="AnimalSoundResearch/1.0 (licence-checked audio research; curl)"
sort -n work/urls_pri.txt | while IFS=$'\t' read -r size url title; do
  [ "$title" = "File:Dog.ogg" ] && continue
  fn="dl/$(printf '%s' "$title" | md5sum | cut -c1-10)_$(basename "$url")"
  [ -s "$fn" ] && continue
  for i in $(seq 1 6); do
    R=""; [ "$size" -gt 2500000 ] && R="-r 0-2499999"
    code=$(curl -s $R -o "$fn.part" -w '%{http_code}' -m 180 -A "$UA" "$url")
    if [ "$code" = 200 ] || [ "$code" = 206 ]; then mv "$fn.part" "$fn"; echo "ok $title"; break; fi
    rm -f "$fn.part"; echo "retry $i $code $title"; sleep 620
  done
  sleep 5
done
echo ALLDONE
