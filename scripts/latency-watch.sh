#!/bin/bash
# usage: bash latency-watch.sh http://TARGET
URL="${1:?usage: latency-watch.sh http://TARGET}"
while true; do
  out=$(curl -s -o /dev/null -m 10 -w '%{http_code}  %{time_total}s' "$URL/result.php?reg=random")
  printf '%s  %s\n' "$(date +%H:%M:%S)" "$out"
  sleep 1
done
