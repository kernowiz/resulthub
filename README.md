# ResultHub: From One EC2 to a Scalable System on AWS

**Demo for "System Design Using AWS"**

It's 10 AM on results day. Thousands of students hit refresh at the same moment, and the portal goes down.
This demo recreates that on AWS, then fixes it with better system design.

| | Architecture | What students see |
|---|---|---|
| **Act 1** | One EC2 → RDS | Under peak load the site slows to a crawl, then times out |
| **Act 2** | ALB → Auto Scaling group (2–4 EC2) → RDS | Load is shared, new servers launch automatically, and the site recovers |
| **Finale** | Terminate a server live | Site stays up, and the ASG replaces the server (self-healing) |

```
Act 1:   Users ──► EC2 (web-server-1) ──────────────────────────► RDS MariaDB

Act 2:   Users ──► Application Load Balancer ──► Auto Scaling group ──► RDS MariaDB
                                                  ├─ EC2 (AZ a)
                                                  ├─ EC2 (AZ b)
                                                  └─ + more under load (max 4)
```

> **Prerequisite:** complete **install.md** first. You need `web-server-1` serving ResultHub and connected to RDS.
>
> **Docker:** to run ResultHub locally as containers (Nginx + app + MariaDB), see *install.md → Alternative: Deploy with Docker*.

### Project files

```
resulthub-demo/
├── app/                  # PHP app: index.php, result.php, health.php, config.php, style.css
├── schema.sql            # 20,000 fictional students × 5 subjects
├── scripts/              # loadtest.sh, latency-watch.sh (+ legacy Amazon Linux helpers)
├── docker/               # nginx.conf, php-fpm.conf for the containers
├── Dockerfile            # app image (PHP-FPM)
├── docker-compose.yml    # nginx + app + mariadb
├── .env.example          # Docker settings template → copy to .env
├── install.md            # deployment guide (EC2 + Nginx + RDS, and Docker)
└── README.md             # this demo guide
```

---

## Contents

1. [Prepare the load-testing tools](#1-prepare-the-load-testing-tools)
2. [Act 1: Crash a single EC2](#2-act-1-crash-a-single-ec2)
3. [Build the better design: ALB + Auto Scaling](#3-build-the-better-design-alb--auto-scaling)
4. [Act 2: The same load on the new design](#4-act-2-the-same-load-on-the-new-design)
5. [Finale: Self-healing](#5-finale-self-healing)
6. [Understanding the results](#6-understanding-the-results)
7. [Running it in class](#7-running-it-in-class)
8. [Clean up](#8-clean-up)

---

## 1. Prepare the load-testing tools

Two scripts do the work:

| Script | Role | Runs on |
|---|---|---|
| `loadtest.sh` | **The crowd.** Many virtual students requesting results non-stop | A **load-generator** machine inside AWS |
| `latency-watch.sh` | **One student's experience.** One request per second, printing status and response time | Your laptop (shown on the projector) |

### 1.1 Load generator

Run the crowd from **inside AWS** so it doesn't depend on venue Wi-Fi. Choose one:

- **EC2 `master-server`** (t3.micro, Ubuntu, same Region, any security group with outbound access):
  ```bash
  sudo apt install -y apache2-utils
  ```
- **AWS CloudShell** (the `>_` icon in the Console; free):
  ```bash
  sudo dnf install -y httpd-tools
  ```

### 1.2 `loadtest.sh`

Create it on the load generator:

```bash
cat > loadtest.sh <<'EOF'
#!/bin/bash
# usage: bash loadtest.sh http://TARGET [concurrency] [seconds]
TARGET="${1:?usage: loadtest.sh http://TARGET [concurrency] [seconds]}"
C="${2:-150}"
T="${3:-600}"
echo "Simulating Results Day: $C concurrent students for $T seconds against $TARGET"
ab -l -t "$T" -n 1000000 -c "$C" -s 30 -r "$TARGET/result.php?reg=random"
EOF
```

| Flag | Meaning |
|---|---|
| `-c 250` | 250 virtual students at once. Each sends a request, waits, then sends the next, non-stop |
| `-t 600` | Run for 600 seconds |
| `-n 1000000` | Request cap (ab reserves memory per request; keep it at 1 million, **not** 100 million, on small instances) |
| `-s 30` | Give up on a single request after 30 s |
| `-r` | Keep going when errors happen |
| `-l` | Accept pages of different length (each student's page differs) so they aren't counted as "failed" |
| `?reg=random` | Each request fetches a different random student |

### 1.3 `latency-watch.sh`

Create it on your laptop (WSL / Linux / macOS):

```bash
cat > latency-watch.sh <<'EOF'
#!/bin/bash
# usage: bash latency-watch.sh http://TARGET
URL="${1:?usage: latency-watch.sh http://TARGET}"
while true; do
  out=$(curl -s -o /dev/null -m 10 -w '%{http_code}  %{time_total}s' "$URL/result.php?reg=random")
  printf '%s  %s\n' "$(date +%H:%M:%S)" "$out"
  sleep 1
done
EOF
```

How to read it:

| Output | Meaning |
|---|---|
| `200  0.3s` | Healthy |
| `200  6.0s` | Overloaded. The request waited in a queue |
| `502` / `504` | Nginx is up but PHP was too busy to answer |
| `000  10.0s` | No answer within 10 s. **For the user, the site is down** |

Stop either script with **Ctrl+C**.

---

## 2. Act 1: Crash a single EC2

### 2.1 Baseline (no load)

```bash
bash latency-watch.sh http://<WEB-SERVER-1-PUBLIC-DNS>
```

Note the normal response time (for example `200 0.3s`). Open the site in a browser: every refresh shows the **same banner colour**, because there is only one server.

### 2.2 Results are out

Load generator:

```bash
bash loadtest.sh http://<WEB-SERVER-1-PUBLIC-DNS> 250 120
```

Watch:

- **latency-watch** response times climb from 0.3 s to several seconds, then `000` timeouts.
- **Browser:** pages spin and fail.
- **EC2 → web-server-1 → Monitoring:** CPU utilization pinned at about 100%.

### 2.3 Measured result (single t3.micro, 150 users, 120 s)

```
Requests per second:    12.77 [#/sec]
Time per request:       11749 ms (mean)
50%  11858 ms   95%  13540 ms   99%  13688 ms
latency-watch:          000  TIMEOUT on every check
```

**The server didn't crash. It was too slow, and users experience that as "down".**

### 2.4 Ask the class

> "What would you do?"

- Bigger server (**vertical scaling**): limited, expensive, still a single point of failure.
- More servers (**horizontal scaling**): needs something to share the traffic between them, which is the load balancer.

---

## 3. Build the better design: ALB + Auto Scaling

All steps in the **same Region** as your web server and RDS.

### 3.1 Create a golden image (AMI)

EC2 → Instances → `web-server-1` → **Actions → Image and templates → Create image**

- Image name: `resulthub-v1` · keep **Reboot instance** ticked
- Wait until EC2 → **AMIs** shows **Available**.

The image captures Nginx, PHP, the app, `config.php` and the RDS TLS certificate, so every new server is identical.

### 3.2 Security group for the load balancer

EC2 → Security Groups → **Create**: `sg-alb`, inbound **HTTP 80** from `0.0.0.0/0`.

> RDS already trusts `sg-web`, so every Auto Scaling instance with `sg-web` reaches the database with no extra rules.

### 3.3 Launch template

EC2 → **Launch Templates** → **Create launch template**

| Setting | Value |
|---|---|
| Name | `resulthub-lt` |
| AMI | My AMIs → `resulthub-v1` |
| Instance type | **t3.micro** (must be Free Tier eligible on a Free plan account) |
| Key pair | your key |
| Subnet | *don't include* |
| Security group | **`sg-web`** |
| Advanced → Detailed CloudWatch monitoring | **Enable** (1-minute metrics, so faster scaling) |

### 3.4 Target group

EC2 → **Target Groups** → **Create**

| Setting | Value |
|---|---|
| Target type | Instances |
| Name | `resulthub-tg` |
| Protocol / Port | HTTP / 80 |
| Health check path | **`/health.php`** |
| Healthy / Unhealthy threshold | 2 / 2 |
| Timeout / Interval | 5 s / 10 s |
| Register targets | **none** (the ASG registers them) |

Then `resulthub-tg` → **Attributes → Edit → Deregistration delay: 30 s** (faster self-healing demo).

> `health.php` deliberately **doesn't** check the database. If it did, one database blip would mark every server unhealthy and the ASG would replace all of them at once.

### 3.5 Application Load Balancer

EC2 → **Load Balancers** → **Create → Application Load Balancer**

| Setting | Value |
|---|---|
| Name | `resulthub-alb` |
| Scheme | Internet-facing, IPv4 |
| Network | default VPC, **all Availability Zones** |
| Security group | **`sg-alb`** (remove `default`) |
| Listener | HTTP 80 → forward to `resulthub-tg` |

Copy the **DNS name**: `resulthub-alb-xxxx.<REGION>.elb.amazonaws.com`

### 3.6 Auto Scaling group

EC2 → **Auto Scaling Groups** → **Create**

1. Name `resulthub-asg` · Launch template **`resulthub-lt`** (Version: **Latest**)
2. **Instance type requirements:** choose **"Adhere to launch template"**.
   ⚠️ Don't choose "Specify instance attributes". The ASG would then pick the cheapest matching type (for example t3.nano), which a Free plan account rejects with *"The specified instance type is not eligible for Free Tier"*.
3. VPC: default · Subnets: **same AZs as the ALB**
4. Load balancing: **Attach to an existing load balancer** → `resulthub-tg`
   - **Turn on Elastic Load Balancing health checks** · grace period **60 s**
5. Group size: **Desired 2 · Min 2 · Max 4**
6. Scaling policy: **Target tracking** · **Average CPU utilization** · target **50** · instance warmup **60 s**
7. Enable group metrics collection (Monitoring tab graphs) → **Create**

### 3.7 Verify

- ASG → **Activity**: two "Launching a new EC2 instance … **Successful**"
- Target group → **Targets**: **2 healthy**, ideally in **different AZs**
- Browser: `http://<ALB-DNS>/health.php?deep=1` returns `OK (web + db)`
- Browser: refresh `http://<ALB-DNS>/` several times. The **banner colour alternates** between two servers.

### 3.8 Fixing a failed launch (CloudShell)

If **Activity** shows *"instance type is not eligible for Free Tier"*:

```bash
# list allowed types (use an x86_64 one; your AMI is x86)
aws ec2 describe-instance-types --region <REGION> --filters Name=free-tier-eligible,Values=true \
  --query "InstanceTypes[].[InstanceType,ProcessorInfo.SupportedArchitectures[0]]" --output text

# make the ASG use the launch template's instance type (removes attribute-based selection)
aws autoscaling update-auto-scaling-group --region <REGION> \
  --auto-scaling-group-name resulthub-asg \
  --launch-template 'LaunchTemplateName=resulthub-lt,Version=$Latest'

# check the vCPU quota: 4 ASG + web-server-1 + master-server = 6 × t3.micro = 12 vCPUs
aws service-quotas get-service-quota --region <REGION> \
  --service-code ec2 --quota-code L-1216C47A --query "Quota.Value"
```

---

## 4. Act 2: The same load on the new design

### 4.1 Start watching

Laptop:

```bash
bash latency-watch.sh http://<ALB-DNS>
```

Console tabs to keep open:

- ASG → **Activity**
- Target group → **Targets**
- ASG → **Monitoring** (CPU, in-service instances)

### 4.2 Results day again

Load generator:

```bash
bash loadtest.sh http://<ALB-DNS> 250 600
```

### 4.3 What happens

| Time | Event |
|---|---|
| 0–1 min | 2 servers share the load, but 250 users is more than they can handle. CPU at 100%, timeouts appear |
| about 3 min | CloudWatch alarm fires (target tracking needs **3 one-minute readings** above target) |
| about 3–4 min | ASG Activity: *"Launching a new EC2 instance"* |
| about 5–6 min | New instance passes health checks and joins the target group |
| about 7–9 min | Up to 4 instances. latency-watch returns to `200`, and every request is served |

Fill the wait with a class activity (see section 7). After the load stops, the ASG scales back to 2 on its own (about 15 min), or set **Desired 2** manually.

### 4.4 Expected numbers (t3.micro, 250 users)

| Servers | Approx. requests/sec | Approx. wait per request | latency-watch |
|---|---|---|---|
| 1 (Act 1) | ~13 | ~19 s | `000` timeouts |
| 2 (ASG minimum) | ~25 | ~10 s | timeouts / borderline |
| 3 | ~38 | ~6.5 s | `200`, slow |
| 4 (ASG maximum) | ~50 | ~5 s | `200`, all served |

> **Why not back to 0.3 s?** ab's virtual users click with **zero pause**, so they always fill all available capacity. Real users pause between clicks, so real traffic is gentler. The improvement shows in **throughput** (13 → 50 req/s) and in going from **failing** to **serving every request**. For lower latency, raise Max or reduce concurrency.

---

## 5. Finale: Self-healing

1. Keep `latency-watch.sh` running against the ALB.
2. EC2 → Instances → select one ASG instance → **Instance state → Terminate**.
3. Observe:
   - latency-watch keeps showing `200`: the ALB stops sending traffic to the dead server.
   - Target group: the instance drains and is removed.
   - ASG Activity: *"Launching a new EC2 instance"* brings it back to the minimum of 2.

> No engineer was paged at midnight. The system repaired itself.

---

## 6. Understanding the results

### Little's Law

```
wait time  ≈  concurrent users  ÷  throughput
           ≈  150 ÷ 12.77 req/s  ≈  11.7 s     ← exactly what ab measured
```

More servers raise throughput, so the wait goes down. That's the whole case for horizontal scaling.

### Reading the ab summary

| Line | Meaning |
|---|---|
| `Requests per second` | Real capacity of the system |
| `Time per request (mean)` | Average wait a user experienced |
| `50% / 95% / 99%` | Percentiles. **99% is what your unluckiest users felt.** Industry watches these, not the average |
| `Failed requests` | Real errors (with `-l`, page-length differences no longer count) |
| `Non-2xx responses` | 502/504 errors returned by Nginx |

### Analogy for the class

> A canteen with 5 cooks and 250 hungry students. The cooks aren't slow; there just aren't enough of them.
> The **load balancer** is the person at the door sending students to the shortest queue.
> **Auto Scaling** hires more cooks when the queue gets long, and sends them home when it's quiet.

### Design lessons in this demo

| Lesson | Where it shows up |
|---|---|
| **Single point of failure** | Act 1: one server, one bottleneck |
| **Horizontal scaling** | Act 2: more identical servers behind an ALB |
| **Stateless web tier** | Any server can answer any request (no sessions stored on the server) |
| **Multi-AZ** | ASG spreads instances across Availability Zones |
| **Health checks done right** | `/health.php` doesn't depend on the DB, avoiding mass replacement |
| **Encryption in transit** | RDS refuses non-TLS connections (`require_secure_transport`) |
| **Least-privilege networking** | DB accepts 3306 only from `sg-web`, not from the internet |
| **Scaling isn't instant** | about 5 min to react, which is why real teams use **scheduled scaling** before known peaks |
| **The next bottleneck** | All servers share one database. Next steps: caching (ElastiCache), read replicas, RDS Proxy |

---

## 7. Running it in class

| Step | Action | Time |
|---|---|---|
| 1 | Show QR code → `http://<WEB-SERVER-1>/`. Students open it and all see **one** banner colour | 2 min |
| 2 | Start Act 1 load (`250 120`). Project latency-watch and EC2 CPU graph | 3 min |
| 3 | Ask "What would you do?" Discuss vertical vs horizontal scaling | 3 min |
| 4 | Walk through AMI → launch template → target group → ALB → ASG in the Console | 5 min |
| 5 | Show QR code → `http://<ALB-DNS>/`. Students see **two** colours | 1 min |
| 6 | Start Act 2 load (`250 600`). During the wait: **Human Load Balancer** activity | 6–8 min |
| 7 | Show new instances, recovered latency, more banner colours | 2 min |
| 8 | Finale: terminate an instance live | 2 min |

**Human Load Balancer activity:** bring 4 students up as "servers" and 1 as the "load balancer". Hand out paper "requests" quickly. Sit one server down (crash) and watch the load balancer reroute. Flood requests and add a 5th student (scale-out).

**Plan B:** if scaling is slow on stage, set the ASG's **Desired capacity to 4** manually: *"this is exactly what the scaling policy does for you."* Keep screenshots of a successful rehearsal ready.

**Before class:** rehearse once, reset the ASG to Desired 2, stop the load generator overnight, and check the hall's projector and Wi-Fi (keep a phone hotspot as backup).

---

## 8. Clean up

Delete **the same day**, in this order:

1. Auto Scaling group `resulthub-asg`
2. Load balancer `resulthub-alb`
3. Target group `resulthub-tg`
4. Launch template `resulthub-lt`
5. Terminate `web-server-1` and `master-server`
6. **Deregister** AMI `resulthub-v1`, then delete its **EBS snapshot**
7. RDS `resulthub-rds-server` (untick *Create final snapshot*)
8. Security groups `sg-alb`, `sg-web`, `sg-db`

Finally, confirm **EC2 → Elastic IPs**, **Volumes** and **Snapshots** are empty.

---

*All student data in ResultHub is fictional and generated by `schema.sql`.*
