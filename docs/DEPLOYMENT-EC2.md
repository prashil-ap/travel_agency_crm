# Deploying to AWS EC2 (Ubuntu 24.04 LTS)

Step-by-step guide to run the Travel Agency SaaS on an AWS EC2 Ubuntu server, from an empty AWS
account to a live HTTPS site with backups. Commands are copy-paste ready; replace the values in
`<angle brackets>`.

General production notes (environment variables, update procedure, security checklist) are in
[DEPLOYMENT.md](DEPLOYMENT.md). This guide is the AWS/Ubuntu-specific version of it.

Ready-made config files used below are in [`deploy/`](../deploy):
`nginx.conf`, `supervisor-queue.conf`, `deploy.sh`, `backup-to-s3.sh`.

---

## 0. Choose a layout

| | **A. Single server** (start here) | **B. Production** (recommended once live) |
|---|---|---|
| App | 1 × EC2 `t3.medium` | 1 × EC2 `t3.medium` (or larger) |
| Database | MySQL on the same EC2 | **Amazon RDS for MySQL 8.4** (`db.t4g.small`, Multi-AZ optional) |
| Cache / queue | Redis on the same EC2 | Redis on EC2, or ElastiCache |
| Files | EBS disk (`storage/app/private`) | EBS disk + nightly sync to S3 |
| Backups | `backup:database` → S3 | RDS automated backups + `backup:database` → S3 |
| Approx. cost* | ~USD 35–45 / month | ~USD 80–120 / month |

\*Rough on-demand prices for a Middle East / Mumbai region; check the AWS pricing calculator.

The steps below build **layout A** and show where B differs (§4b). Moving from A to B later is a
database dump-and-restore (see §12).

**Region:** pick the closest to your users — `me-central-1` (UAE) or `me-south-1` (Bahrain) for Oman.

---

## 1. AWS setup

### 1.1 Launch the instance

EC2 → **Launch instance**:

| Setting | Value |
|---|---|
| Name | `travel-crm-prod` |
| AMI | **Ubuntu Server 24.04 LTS (HVM), SSD**, 64-bit (x86) |
| Instance type | `t3.medium` (2 vCPU, 4 GB) — `t3.small` only for a trial |
| Key pair | create `travel-crm-key` (ED25519), download the `.pem` and keep it safe |
| Storage | **30 GiB gp3**, *Delete on termination* off for production |
| IAM instance profile | `travel-crm-ec2` (created in 1.3) |

### 1.2 Security group `travel-crm-web`

| Type | Port | Source | Why |
|---|---|---|---|
| SSH | 22 | **My IP only** (`x.x.x.x/32`) | admin access |
| HTTP | 80 | 0.0.0.0/0, ::/0 | Let's Encrypt + redirect to HTTPS |
| HTTPS | 443 | 0.0.0.0/0, ::/0 | the app |

Do **not** open 3306 (MySQL) or 6379 (Redis) to the internet.

### 1.3 IAM role for backups (no access keys on the server)

1. S3 → create a bucket, e.g. `<company>-travel-crm-backups` in the same region: *Block all public
   access* **on**, *Versioning* **on**, *Default encryption* SSE-S3.
2. Bucket → Management → **Lifecycle rule**: move objects to *Standard-IA* after 30 days, expire after
   365 days (adjust to your retention policy).
3. IAM → Roles → **Create role** → *AWS service: EC2* → name `travel-crm-ec2`, inline policy:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    { "Effect": "Allow", "Action": ["s3:PutObject", "s3:GetObject", "s3:ListBucket"],
      "Resource": ["arn:aws:s3:::<company>-travel-crm-backups", "arn:aws:s3:::<company>-travel-crm-backups/*"] }
  ]
}
```

(Add `CloudWatchAgentServerPolicy` too if you will use CloudWatch logs/metrics, §11.)

### 1.4 Static IP and DNS

1. EC2 → **Elastic IPs** → Allocate → *Associate* with the instance.
2. At your DNS provider (or Route 53) create an **A record**: `app.<yourdomain>` → the Elastic IP.

---

## 2. First login and base hardening

```bash
chmod 400 travel-crm-key.pem
ssh -i travel-crm-key.pem ubuntu@<elastic-ip>
```

```bash
sudo apt update && sudo apt -y full-upgrade
sudo timedatectl set-timezone Asia/Muscat          # server time; each organisation has its own timezone in the app
sudo hostnamectl set-hostname travel-crm-prod

# Firewall (in addition to the security group)
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' 2>/dev/null || sudo ufw allow 80,443/tcp
sudo ufw --force enable

# Automatic security updates
sudo apt -y install unattended-upgrades && sudo dpkg-reconfigure -plow unattended-upgrades

# 2 GB swap (protects against out-of-memory during composer/npm)
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab

# Disable SSH password login (keys only)
sudo sed -i 's/^#\?PasswordAuthentication .*/PasswordAuthentication no/' /etc/ssh/sshd_config
sudo systemctl restart ssh
```

---

## 3. Install the software stack

```bash
# PHP 8.3 (Ubuntu 24.04 default) + required extensions
sudo apt -y install nginx php8.3-fpm php8.3-cli php8.3-mysql php8.3-bcmath php8.3-mbstring php8.3-xml \
  php8.3-curl php8.3-zip php8.3-intl php8.3-gd php8.3-redis php8.3-opcache \
  unzip git supervisor redis-server mysql-client gzip acl

# Composer
cd /tmp && curl -sS https://getcomposer.org/installer -o composer-setup.php
sudo php composer-setup.php --install-dir=/usr/local/bin --filename=composer && rm composer-setup.php

# Node.js 22 LTS (only needed to build CSS/JS; Vite 8 needs Node 20.19+)
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt -y install nodejs

# AWS CLI v2 (for S3 backups)
curl -sS "https://awscli.amazonaws.com/awscli-exe-linux-x86_64.zip" -o awscliv2.zip && unzip -q awscliv2.zip && sudo ./aws/install && rm -rf aws awscliv2.zip

php -v && composer -V && node -v && aws --version
```

### PHP settings

```bash
sudo tee /etc/php/8.3/fpm/conf.d/99-travel-crm.ini > /dev/null <<'EOF'
expose_php = Off
memory_limit = 512M
upload_max_filesize = 12M
post_max_size = 14M
max_execution_time = 120
date.timezone = UTC
opcache.enable = 1
opcache.memory_consumption = 192
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 0
EOF
sudo cp /etc/php/8.3/fpm/conf.d/99-travel-crm.ini /etc/php/8.3/cli/conf.d/99-travel-crm.ini
sudo sed -i 's/^opcache.validate_timestamps = 0/opcache.validate_timestamps = 1/' /etc/php/8.3/cli/conf.d/99-travel-crm.ini
sudo systemctl restart php8.3-fpm
```

> `opcache.validate_timestamps = 0` means PHP-FPM must be reloaded after each deploy —
> `deploy/deploy.sh` does that.

### Redis (local only)

```bash
sudo sed -i 's/^supervised .*/supervised systemd/' /etc/redis/redis.conf
sudo sed -i 's/^# *maxmemory .*/maxmemory 256mb/' /etc/redis/redis.conf
sudo systemctl enable --now redis-server && redis-cli ping     # PONG
```

---

## 4. Database

### 4a. Layout A — MySQL on the same server

```bash
sudo apt -y install mysql-server
sudo systemctl enable --now mysql
sudo mysql_secure_installation          # remove anonymous users, disallow remote root, remove test DB

DB_PASS=$(openssl rand -base64 24 | tr -d '/+=' ); echo "Save this DB password: $DB_PASS"
sudo mysql <<SQL
CREATE DATABASE travel_agency_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'travel_app'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES, TRIGGER
  ON travel_agency_crm.* TO 'travel_app'@'localhost';
FLUSH PRIVILEGES;
SQL
```

MySQL listens on `127.0.0.1` only by default on Ubuntu — keep it that way.

### 4b. Layout B — Amazon RDS for MySQL

1. RDS → Create database → **MySQL 8.4**, template *Production* (or *Dev/Test*), `db.t4g.small`,
   storage gp3 20 GiB with autoscaling, **Public access: No**, same VPC as the EC2.
2. New security group `travel-crm-db`: inbound **MySQL 3306 from the security group `travel-crm-web`** only.
3. Automated backups: 7–35 days retention; enable *Deletion protection*.
4. Connect from the EC2 and create the database/user as in 4a, using the RDS endpoint:
   `mysql -h <rds-endpoint> -u admin -p` (replace `'travel_app'@'localhost'` with `'travel_app'@'%'`).
5. In `.env` use `DB_HOST=<rds-endpoint>`. Skip installing `mysql-server` on the EC2.

---

## 5. Deploy user and code

```bash
# A dedicated user owns the code; nginx/php-fpm run as www-data
sudo adduser --disabled-password --gecos "" deploy
sudo usermod -aG www-data deploy
sudo mkdir -p /var/www/travel-agency-crm && sudo chown deploy:www-data /var/www/travel-agency-crm

# GitHub deploy key (read-only)
sudo -u deploy ssh-keygen -t ed25519 -N "" -f /home/deploy/.ssh/id_ed25519 -C "travel-crm-prod"
sudo cat /home/deploy/.ssh/id_ed25519.pub
```

Add that public key in GitHub → your repository → *Settings → Deploy keys* (read-only). Then:

```bash
sudo -u deploy -H bash -c 'ssh-keyscan github.com >> ~/.ssh/known_hosts && \
  git clone git@github.com:<github-user>/<repository>.git /var/www/travel-agency-crm'
```

---

## 6. Configure the application

```bash
sudo -iu deploy
cd /var/www/travel-agency-crm
cp .env.example .env
nano .env
```

Set at least:

```dotenv
APP_NAME="Travel Agency Suite"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://app.<yourdomain>
APP_LOCALE=en

DB_CONNECTION=mysql
DB_HOST=127.0.0.1                  # RDS endpoint for layout B
DB_PORT=3306
DB_DATABASE=travel_agency_crm
DB_USERNAME=travel_app
DB_PASSWORD=<the generated password>

SESSION_DRIVER=redis
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_LIFETIME=120

CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379

LOG_CHANNEL=daily
LOG_LEVEL=warning

MAIL_MAILER=log                    # in-app notifications only for now

BACKUP_MYSQLDUMP_PATH=/usr/bin/mysqldump
BACKUP_KEEP_DAYS=14
```

Then install and initialise (still as `deploy`):

```bash
composer install --no-dev --optimize-autoloader --no-interaction
php artisan key:generate                       # writes APP_KEY into .env — back it up (see note)
npm ci && npm run build
php artisan migrate --force
php artisan db:seed --class=PlanSeeder --force
php artisan db:seed --class=ReferenceDataSeeder --force
php artisan storage:link
php artisan optimize && php artisan filament:optimize
exit
```

```bash
# Permissions: deploy owns the code, www-data may write storage/ and bootstrap/cache/
cd /var/www/travel-agency-crm
sudo chown -R deploy:www-data .
sudo find storage bootstrap/cache -type d -exec chmod 2775 {} \;
sudo find storage bootstrap/cache -type f -exec chmod 664 {} \;
sudo setfacl -R -m g:www-data:rwX -m d:g:www-data:rwX storage bootstrap/cache
sudo chmod 640 .env && sudo chown deploy:www-data .env
```

> **Back up `APP_KEY`.** It encrypts passport numbers and supplier bank details. Store the whole
> `.env` in a password manager or AWS Secrets Manager. Without the key, restored data stays encrypted.

> **Never run the full `php artisan db:seed` in production** — it creates demo organisations and users.

### First platform administrator

```bash
sudo -iu deploy php /var/www/travel-agency-crm/artisan platform:create-admin <you@yourdomain> --name="<Your Name>"
```

It asks for the password twice (hidden, minimum 12 characters) and records the action in the platform
audit log. Sign in at `https://app.<yourdomain>/platform`, then create the first organisation and its
owner from **Tenants**. (Filament's `make:filament-user` is not enough: it does not grant the platform
role, so that user could not open `/platform`.)

---

## 7. Nginx and HTTPS

```bash
sudo cp /var/www/travel-agency-crm/deploy/nginx.conf /etc/nginx/sites-available/travel-crm
sudo sed -i 's/app.example.com/app.<yourdomain>/g' /etc/nginx/sites-available/travel-crm
sudo ln -s /etc/nginx/sites-available/travel-crm /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

Free TLS certificate from Let's Encrypt (DNS must already point to the Elastic IP):

```bash
sudo snap install --classic certbot && sudo ln -sf /snap/bin/certbot /usr/bin/certbot
sudo certbot --nginx -d app.<yourdomain> --redirect -m <admin-email> --agree-tos -n
sudo certbot renew --dry-run          # auto-renewal is installed as a systemd timer
```

Open `https://app.<yourdomain>/up` — it should return **200**. Then sign in.

---

## 8. Queue worker and scheduler

```bash
sudo cp /var/www/travel-agency-crm/deploy/supervisor-queue.conf /etc/supervisor/conf.d/travel-crm-queue.conf
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

Scheduler (runs recurring expense drafts, subscription status, daily reminders and the 02:00 backup):

```bash
echo '* * * * * cd /var/www/travel-agency-crm && php artisan schedule:run >> /dev/null 2>&1' | sudo crontab -u www-data -
sudo -u www-data php /var/www/travel-agency-crm/artisan schedule:list
```

---

## 9. Backups to S3

The app writes a nightly database dump to `storage/app/backups` (02:00, `backup:database`).
`deploy/backup-to-s3.sh` copies those dumps **and uploaded documents** to the S3 bucket, using the
instance's IAM role (no keys stored on the server).

```bash
sudo cp /var/www/travel-agency-crm/deploy/backup-to-s3.sh /usr/local/bin/travel-crm-backup-to-s3
sudo chmod 750 /usr/local/bin/travel-crm-backup-to-s3
sudo sed -i 's/<bucket>/<company>-travel-crm-backups/' /usr/local/bin/travel-crm-backup-to-s3
echo '30 2 * * * /usr/local/bin/travel-crm-backup-to-s3 >> /var/log/travel-crm-backup.log 2>&1' | sudo crontab -u root -
sudo /usr/local/bin/travel-crm-backup-to-s3     # run once now and check the bucket
```

Also enable **EBS snapshots** of the volume: EC2 → *Lifecycle Manager* → policy for tag
`Name=travel-crm-prod`, daily, keep 7.

### Restore drill (do it before go-live, then quarterly)

```bash
aws s3 cp s3://<company>-travel-crm-backups/db/db-YYYYmmdd-HHiiss.sql.gz /tmp/
mysql -u root -p -e "CREATE DATABASE restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
gunzip -c /tmp/db-*.sql.gz | mysql -u root -p restore_check
mysql -u root -p -e "SELECT COUNT(*) FROM restore_check.journal_lines; SELECT COUNT(*) FROM restore_check.tenants;"
mysql -u root -p -e "DROP DATABASE restore_check"
```

Full restore procedure: [DEPLOYMENT.md §6](DEPLOYMENT.md#6-backups-and-restore).

---

## 10. Deploying updates

One-time: let the `deploy` user reload PHP-FPM (needed to refresh OPcache) — nothing else:

```bash
echo 'deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm' | sudo tee /etc/sudoers.d/travel-crm-deploy
sudo chmod 440 /etc/sudoers.d/travel-crm-deploy && sudo visudo -c
sudo chmod +x /var/www/travel-agency-crm/deploy/deploy.sh
```

Then for each release, push to the main branch from your machine and run on the server:

```bash
sudo -iu deploy /var/www/travel-agency-crm/deploy/deploy.sh
```

`deploy/deploy.sh` (in the repository) does, in order: maintenance mode → `git pull` → `composer
install` → `npm ci && npm run build` → **database backup** → `migrate --force` → `tenants:provision`
→ cache rebuild → PHP-FPM reload → queue restart → back online. It stops at the first error and
leaves the site in maintenance mode if migrations fail, so you can investigate or restore.

Optional later: run the same script from GitHub Actions over SSH, or switch to zero-downtime releases
(Envoyer / Deployer-style `releases/` folders) once traffic justifies it.

---

## 11. Monitoring and logs

| What | Where |
|---|---|
| App errors | `/var/www/travel-agency-crm/storage/logs/laravel-YYYY-MM-DD.log` |
| Nginx | `/var/log/nginx/travel-crm.access.log`, `travel-crm.error.log` |
| Queue worker | `/var/www/travel-agency-crm/storage/logs/queue.log` |
| Backups to S3 | `/var/log/travel-crm-backup.log` |
| Health check | `https://app.<yourdomain>/up` |

Recommended:

- **Uptime check** on `/up` (Route 53 health check, UptimeRobot, or Better Stack) with e-mail alerts.
- **CloudWatch agent** for disk %, memory and the log files above; alarm when disk > 80 % or when the
  newest backup in S3 is older than 26 hours.
- **CloudWatch alarm** on EC2 *StatusCheckFailed* with the action *Recover instance*.
- An error tracker (Sentry / Flare) via its Laravel package.

---

## 12. Moving from one server to RDS later (A → B)

1. Create the RDS instance (§4b) and the `travel_app` user there.
2. `php artisan down` → `php artisan backup:database` → restore the newest dump into RDS
   (`gunzip -c … | mysql -h <rds-endpoint> -u travel_app -p travel_agency_crm`).
3. Change `DB_HOST` in `.env` → `php artisan optimize` → `php artisan up`.
4. Check a trial balance per organisation, then stop and disable the local `mysql` service.

---

## 13. Go-live checklist

- [ ] `https://` works, HTTP redirects to HTTPS, `/up` returns 200.
- [ ] `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`; `.env` backed up off-server.
- [ ] Security group: SSH only from your IP; MySQL/Redis not public.
- [ ] `sudo supervisorctl status` shows the queue worker **RUNNING**; `schedule:list` shows 4 jobs.
- [ ] A backup file exists in S3 and the restore drill (§9) succeeded.
- [ ] EBS snapshot policy and uptime alert configured.
- [ ] No demo data/users (full `db:seed` was **not** run); platform admin uses a strong unique password.
- [ ] Each organisation's base currency (OMR), timezone, VAT and numbering reviewed in its settings.
- [ ] Accountant has reviewed the chart of accounts and account mappings before real postings.
