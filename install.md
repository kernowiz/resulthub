# install.md: Deploy ResultHub on EC2 (Nginx + PHP) with Amazon RDS (MariaDB)

This guide deploys the **ResultHub** demo website (a "Results Day" exam results portal) on one Ubuntu EC2 instance, with an Amazon RDS for MariaDB database.

```
Browser ──HTTP 80──► EC2 (Ubuntu · Nginx · PHP-FPM) ──TLS 3306──► RDS for MariaDB
```

When you finish, continue with **README.md** to run the load test and add the Load Balancer and Auto Scaling.

---

## 0. Before you start

- An AWS account and the AWS Console.
- An EC2 **key pair** (`.pem` file) in the Region you will use.
- `resulthub-demo.zip` on your laptop. It contains:
  ```
  resulthub-demo/
  ├── app/            # index.php, result.php, health.php, config.php, style.css
  ├── schema.sql      # 20,000 fictional students × 5 subjects
  └── scripts/        # load test helpers (used in README.md)
  ```
- **Pick one Region and use it for everything**, for example `ap-south-1` (Mumbai) or `ap-southeast-2` (Sydney).
  EC2 cannot reach an RDS instance with public access disabled in a different Region.

> In the commands below, replace `<REGION>`, `<RDS-ENDPOINT>`, `<WEB-PUBLIC-IP>` and `<key.pem>` with your values.

---

## 1. Create the security groups

EC2 → **Security Groups** → **Create security group** (default VPC):

| Name | Inbound rules |
|---|---|
| `sg-web` | HTTP **80** from `0.0.0.0/0` · SSH **22** from **My IP** |
| `sg-db` | MySQL/Aurora **3306** from **`sg-web`** (pick the *security group* as the source, **not** an IP) |

> **Why a security group as the source?** Any EC2 that carries `sg-web`, including the instances Auto Scaling launches later, can reach the database automatically.

---

## 2. Create the RDS for MariaDB database (about 10 min)

RDS → **Create database** → **Standard create** → **MariaDB**

| Setting | Value |
|---|---|
| Template | Free tier (or Dev/Test) |
| Deployment | **Single-AZ** |
| DB instance identifier | `resulthub-rds-server` |
| Master username | `admin` |
| Master password | choose one and note it down |
| Instance class | **db.t4g.micro** (or db.t3.micro) |
| Storage | 20 GB gp3, storage autoscaling **off** |
| Public access | **No** |
| VPC security group | **`sg-db`**. Remove `default`. |
| Additional configuration → Initial database name | `resultsdb` |
| Backup retention | **0 days** (demo only) |
| Performance Insights / Enhanced Monitoring | **Off** |

When the status is **Available**, copy the **Endpoint** from *Connectivity & security*.

> **Check:** under *Connectivity & security → VPC security groups*, make sure the group listed is **`sg-db`**. RDS often attaches `default` instead, which causes connection timeouts.

---

## 3. Launch the web server EC2

EC2 → **Launch instance**

| Setting | Value |
|---|---|
| Name | `web-server-1` |
| AMI | **Ubuntu Server 24.04 LTS** (x86_64) |
| Instance type | **t3.micro** (Free Tier eligible) |
| Key pair | your key pair |
| Network | default VPC, auto-assign public IP **enabled** |
| Security group | **`sg-web`** |

Copy the instance's **Public IPv4 address / DNS** once it's running.

---

## 4. Upload the app and connect

From your laptop (WSL / Linux / macOS terminal):

```bash
chmod 400 <key.pem>
scp -i <key.pem> resulthub-demo.zip ubuntu@<WEB-PUBLIC-IP>:~
ssh -i <key.pem> ubuntu@<WEB-PUBLIC-IP>
```

On the server:

```bash
sudo apt update
sudo apt install -y unzip
unzip resulthub-demo.zip
```

---

## 5. Install Nginx, PHP-FPM and the MariaDB client

```bash
sudo apt install -y nginx php-fpm php-mysql mariadb-client
sudo systemctl enable --now nginx php*-fpm
```

---

## 6. Test the network path to RDS

```bash
getent hosts <RDS-ENDPOINT>          # should print a private IP, e.g. 172.31.x.x
nc -zv -w 5 <RDS-ENDPOINT> 3306      # must print: succeeded!
```

If `nc` **times out**, the network is blocking the connection. See **Troubleshooting** at the end.

---

## 7. Download the RDS TLS certificate bundle

Newer RDS MariaDB versions set `require_secure_transport = ON`, so **unencrypted connections are refused**. Use TLS:

```bash
sudo curl -o /etc/ssl/certs/rds-global-bundle.pem \
  https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem
```

---

## 8. Load the sample data (20,000 students)

```bash
mysql --ssl --ssl-ca=/etc/ssl/certs/rds-global-bundle.pem \
  -h <RDS-ENDPOINT> -u admin -p < ~/resulthub-demo/schema.sql
```

Expected output at the end:

```
students
20000
mark_rows
100000
```

---

## 9. Deploy the website files

```bash
sudo rm -f /var/www/html/index.nginx-debian.html
sudo cp -r ~/resulthub-demo/app/* /var/www/html/
sudo chown -R www-data:www-data /var/www/html
```

---

## 10. Configure the database connection

### 10.1 Set the endpoint and password

```bash
sudo nano /var/www/html/config.php
```

Edit the **fallback values** (the text after `?:`) in these lines:

```php
define('DB_HOST', getenv('DB_HOST') ?: '<RDS-ENDPOINT>');
define('DB_NAME', getenv('DB_NAME') ?: 'resultsdb');
define('DB_USER', getenv('DB_USER') ?: 'admin');
define('DB_PASS', getenv('DB_PASS') ?: '<YOUR-DB-PASSWORD>');
```

### 10.2 TLS to RDS

Nothing to edit. `config.php` uses TLS automatically when `/etc/ssl/certs/rds-global-bundle.pem` exists (step 7).

> `getenv(...)` lets the same file read settings from environment variables when running in Docker (see `docker-compose.yml`).

---

## 11. Configure Nginx

```bash
sudo tee /etc/nginx/sites-available/resulthub > /dev/null <<'EOF'
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;
    root /var/www/html;
    index index.php;

    location / {
        try_files $uri $uri/ =404;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }

    location ~ /\. { deny all; }
}
EOF

sudo ln -sf /etc/nginx/sites-available/resulthub /etc/nginx/sites-enabled/resulthub
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo systemctl restart php*-fpm
```

> If `/run/php/php-fpm.sock` doesn't exist, run `ls /run/php/` and use the socket shown there (e.g. `php8.3-fpm.sock`).

---

## 12. Verify the deployment

On the server:

```bash
curl -s localhost/health.php            # → OK            (web tier only, used by the ALB)
curl -s localhost/health.php?deep=1     # → OK (web + db) (web + database)
```

In your browser:

- `http://<WEB-PUBLIC-IP>/` shows the ResultHub home page.
- **"Show me a random student's result"** shows a grade sheet.
- The **coloured banner** at the top shows the instance ID, Availability Zone and private IP of the server that answered.
- The footer shows **Render time**.

---

## 13. Tune the workload

Each results page does some CPU work (simulating "signed grade-sheet generation"), controlled by `WORK_FACTOR` in `config.php`.

```bash
sudo nano /var/www/html/config.php      # define('WORK_FACTOR', (int)(getenv('WORK_FACTOR') ?: 60000));
```

Reload a results page and aim for a **Render time of about 100–150 ms** on a t3.micro.
Higher values mean more CPU per request, so the server saturates sooner.

---

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| `ERROR 2002 ... (115)` / `nc` times out | Security group blocking 3306 | RDS → *Connectivity & security* → open the SG actually attached → inbound **MySQL/Aurora 3306** from the **web server's SG** |
| `nc` times out and EC2/RDS are in different Regions | RDS with public access off isn't reachable across Regions | Create both in the same Region |
| `DB UNREACHABLE` from `health.php?deep=1` | App can't connect | Run the diagnostic below |
| `Connections using insecure transport are prohibited` | RDS requires TLS | Do step 7 (the CA file must exist and be readable) |
| `Access denied for user 'admin'` | Wrong password in `config.php` | Fix `DB_PASS` |
| `Unknown database 'resultsdb'` | Data not loaded | Run step 8 |
| `could not find driver` | PHP MySQL module missing | `sudo apt install -y php-mysql && sudo systemctl restart php*-fpm` |
| `502 Bad Gateway` | Wrong PHP-FPM socket | Check `ls /run/php/` and fix `fastcgi_pass` |
| Browser can't connect at all | Port 80 closed | `sg-web` inbound HTTP 80 from `0.0.0.0/0` |

**Diagnostic: shows the real database error:**

```bash
cd /var/www/html && php -r 'require "config.php"; try { db()->query("SELECT 1"); echo "OK\n"; } catch (Throwable $e) { echo $e->getMessage(), "\n"; }'
```

---

## Alternative: Deploy with Docker

The same app also runs as containers: **Nginx + PHP-FPM app + MariaDB**.

| File | Purpose |
|---|---|
| `Dockerfile` | App image: PHP 8.3-FPM + `pdo_mysql` + RDS CA bundle + app code |
| `docker-compose.yml` | Runs `nginx`, `app` and `db` (MariaDB 11.4) together |
| `docker/nginx.conf` | Nginx site: static files + PHP forwarded to `app:9000` |
| `docker/php-fpm.conf` | Passes env variables to PHP; 5 workers (same as the EC2 demo) |
| `.env.example` | Ports and passwords → copy to `.env` (git-ignored) |
| `.dockerignore` | Keeps secrets, zips and docs out of the image |

### Run locally (Nginx + app + MariaDB)

Requires Docker with the Compose plugin.

```bash
cd resulthub-demo
cp .env.example .env          # change DB_PASS and DB_ROOT_PASS
docker compose up -d --build
docker compose ps             # db should become "healthy"
```

Open `http://localhost:8080`. On first start MariaDB loads `schema.sql` (20,000 students). Allow about a minute.

| Variable (`.env`) | Default | Meaning |
|---|---|---|
| `HTTP_PORT` | 8080 | Host port for Nginx |
| `DB_USER` / `DB_PASS` | resulthub / *(required)* | App database user |
| `DB_ROOT_PASS` | *(required)* | MariaDB root password |
| `WORK_FACTOR` | 60000 | CPU work per results page |

### Scale the app tier (like an Auto Scaling group)

```bash
docker compose up -d --scale app=3
docker compose restart nginx      # Nginx resolves the app containers only at startup
```

Refresh the page: the banner shows a different **container name** for each `app` replica.

### Useful commands

```bash
docker compose logs -f app        # PHP logs
docker compose exec db mariadb -u root -p resultsdb   # SQL shell
docker compose down               # stop (data kept)
docker compose down -v            # stop and DELETE the database volume (re-runs schema.sql next time)
```

### Use Amazon RDS instead of the MariaDB container

1. In `docker-compose.yml`, under `app.environment`:
   - set `DB_HOST` to your RDS endpoint, and `DB_USER`/`DB_PASS` to the RDS credentials
   - **remove** the line `DB_SSL_CA: ""`. The image's RDS CA bundle is then used for TLS.
2. Remove the `db` service, `depends_on: db`, and the `db_data` volume.
3. Load the data once with step 8 above.
4. The host running the containers must be allowed by the RDS security group (port 3306).

### How config.php reads settings

| Setting | Docker | EC2 (no env variables) |
|---|---|---|
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `WORK_FACTOR` | environment variables | fallback values written in `config.php` |
| `DB_SSL_CA` | `""` for local MariaDB (TLS off) | `/etc/ssl/certs/rds-global-bundle.pem`, used if the file exists |
| `SERVER_INFO` | `hostname`: banner shows the container name | `ec2`: banner shows instance ID / AZ from EC2 metadata |

---

## Next step

Continue with **README.md**: load-test this single server, then improve the design with an **Application Load Balancer** and an **Auto Scaling group**.
