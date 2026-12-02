#!/bin/bash
# Run on a SEPARATE "load generator" EC2 (Amazon Linux 2023):
#   sudo dnf install -y httpd-tools
#   bash loadtest.sh http://<TARGET>  [concurrency] [seconds]
# TARGET = single EC2 public IP (Act 1) or the ALB DNS name (Act 2)
TARGET="${1:?usage: loadtest.sh http://TARGET [concurrency] [seconds]}"
C="${2:-150}"
T="${3:-600}"
echo "Simulating Results Day: $C concurrent students for $T seconds against $TARGET"
ab -l -t "$T" -n 1000000 -c "$C" -s 30 -r "$TARGET/result.php?reg=random"
