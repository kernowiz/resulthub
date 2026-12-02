#!/bin/bash
# Run on your LAPTOP (WSL/Git Bash) or AWS CloudShell and keep it big on the projector.
# Prints one line per second: HTTP status + response time. 000 = timed out (site is down).
URL="${1:?usage: latency-watch.sh http://TARGET}"
while true; do
  printf '%s  ' "$(date +%H:%M:%S)"
  curl -s -o /dev/null -m 10 -w '%{http_code}  %{time_total}s\n' "$URL/result.php?reg=random" || echo "000  TIMEOUT"
  sleep 1
done
