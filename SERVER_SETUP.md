# Server Setup Guide

**Audience:** anyone standing up the PhoneBurner Dial Session Companion backend on a fresh Linux server — whether that's a new VPS for a second customer, a move from the current single-tenant VPS to a larger box, or eventually a migration into PhoneBurner's AWS environment alongside the rest of PB's code.

**Goal:** end-to-end runbook to reproduce the current production setup. No tribal knowledge.

If you only need to make a code change, see [CLAUDE.md](CLAUDE.md). This file is specifically about provisioning hosts.

---

## Architecture overview

This repo deploys to **two independent environments** living side-by-side on the same host:

| Env | Webroot | Tokens dir | Logs dir | Deployed by |
|---|---|---|---|---|
| **dev** | `/opt/pb-extension-dev/server/public` | `/var/lib/pb-extension-dev/tokens` | `/opt/pb-extension-dev/var/log` | Push to `main` (auto) |
| **prod** | `/opt/pb-extension/server/public` | `/var/lib/pb-extension/tokens` | `/opt/pb-extension/var/log` | Pushing a `prod-v*` git tag |

Each env serves its own subdomain (`extension-dev.phoneburner.biz`, `extension.phoneburner.biz`) via its own Apache vhost, with its own `config.php` and its own OAuth tokens — they share nothing at runtime. The split was designed so that prod cutover (Phase 4) is purely a customer-side action; no token migration is required server-side.

A single VPS hosting both envs is the current setup. Splitting them onto separate hosts later is a config change, not a code change — every path is environment-scoped and the deploy script accepts `REPO_DIR` / `ENV` overrides.

---

## Prerequisites

Before starting, have these in hand:

1. **A Linux server** — Ubuntu 22.04 LTS or newer. Tested on Ubuntu 24.04. Minimum 1 vCPU, 2 GB RAM, 20 GB disk for a single-customer install. Scale up if onboarding multiple high-volume customers.
2. **Two DNS A records** pointed at the server's public IP:
   - `extension.{your-domain}` → prod
   - `extension-dev.{your-domain}` → dev
3. **SSH access** as a sudo-capable non-root user (referred to below as `$DEPLOY_USER` — currently `jeff` on the VPS, would be something like `pb-deploy` on AWS).
4. **GitHub access** to `jeffosness/pb-extension-dev` — either a deploy key, the GitHub App, or a Personal Access Token. The auto-deploy GitHub Actions workflows SSH in and `git pull`, so the server's git remote needs read access.
5. **OAuth apps registered** at HubSpot, Close, and Apollo (see [Section 11](#11-oauth-app-registration)).
6. **PhoneBurner admin access** to register webhook URLs (see [Section 10](#10-phoneburner-webhook-registration)).

---

## 0. Lock down SSH first (key-only, no root)

Do this before anything else. A fresh VPS usually allows password and root login, and bots start guessing within minutes (our VPS had ~18k failed attempts in one auth.log). Keep your current session open throughout, and make sure the provider's web console (IONOS Cloud Panel → server → Actions → KVM/Remote Console) works as a fallback.

1. From your own PC, create a key and install it (Windows PowerShell shown; `ssh-copy-id` does the same on macOS/Linux):
   ```powershell
   ssh-keygen -t ed25519 -C "<you>-pc"
   ssh-keygen -y -f $env:USERPROFILE\.ssh\id_ed25519        # confirms the passphrase BEFORE you rely on it
   type $env:USERPROFILE\.ssh\id_ed25519.pub | ssh $DEPLOY_USER@<server> "mkdir -p ~/.ssh && chmod 700 ~/.ssh && cat >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys"
   ssh -o PasswordAuthentication=no $DEPLOY_USER@<server> "echo key login works"
   ```
   On first connect, compare the host fingerprint with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the server before typing `yes`. Keys piped from Windows carry CRLF; clean them with `sed -i 's/\r$//' ~/.ssh/authorized_keys`.
2. Only after `key login works`, on the server:
   ```bash
   sudo tee /etc/ssh/sshd_config.d/00-hardening.conf >/dev/null <<'EOF'
   # Named 00- so it wins: sshd uses the FIRST value it sees, and 50-cloud-init.conf may set PasswordAuthentication yes.
   PasswordAuthentication no
   KbdInteractiveAuthentication no
   PermitRootLogin no
   EOF
   sudo sshd -t && sudo systemctl reload ssh
   ```
3. From a **new** terminal: `ssh $DEPLOY_USER@<server>` must still work. `ssh -o PubkeyAuthentication=no $DEPLOY_USER@<server>` must fail with `Permission denied (publickey)`. If the first fails, undo it from the still-open session: `sudo rm /etc/ssh/sshd_config.d/00-hardening.conf && sudo systemctl reload ssh`.

The GitHub Actions deploy key (§8a) is a key, so deploys are unaffected.

## 1. System packages

```bash
sudo apt update
sudo apt install -y \
  apache2 \
  php php-cli php-curl php-json php-mbstring php-xml \
  libapache2-mod-php \
  certbot python3-certbot-apache \
  git unzip ufw
```

**PHP extensions are tied to the PHP version.** `php-mbstring` installs the extension for the *current default* PHP; after a PHP version upgrade (e.g. 8.1 → 8.3) you must install the matching `php8.3-mbstring` / `php8.3-curl` / `php8.3-xml` again, or the code fails at runtime with "Call to undefined function". That happened here: mbstring was missing until 2026-12-05 and long Forth transcripts were lost (LESSONS.md). After any PHP change, check `curl -s https://extension.phoneburner.biz/health.php | jq` and confirm every `PHP extension:` check is ok.

Enable required Apache modules:

```bash
sudo a2enmod ssl rewrite headers
sudo systemctl reload apache2
```

Disable the default Apache vhost so it doesn't intercept requests:

```bash
sudo a2dissite 000-default.conf
sudo systemctl reload apache2
```

Configure the firewall:

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Apache Full'   # opens 80 + 443
sudo ufw --force enable
```

---

## 2. Directory layout

Create the per-environment trees. **Tokens live OUTSIDE the webroot** (`/var/lib/...`) — never in `/opt/.../public/...`.

```bash
# Webroots — repo clones land here in Step 3
sudo mkdir -p /opt/pb-extension-dev /opt/pb-extension

# Per-env log dirs
sudo mkdir -p /opt/pb-extension-dev/var/log /opt/pb-extension/var/log

# Pre-create the PHP error log files so php_admin_value error_log (Section 5)
# has a writable target the moment Apache reloads. Without these, PHP fails to
# open the file and errors go into the void — the exact "silent 500" class we
# hit in the LESSONS.md 2026-09-16 arc.
sudo touch /opt/pb-extension-dev/var/log/php_errors.log
sudo touch /opt/pb-extension/var/log/php_errors.log
sudo chmod 640 /opt/pb-extension-dev/var/log/php_errors.log
sudo chmod 640 /opt/pb-extension/var/log/php_errors.log

# Token storage — keep outside the webroot, mode 0700
sudo mkdir -p /var/lib/pb-extension-dev/tokens/{pb,hubspot,close,apollo}
sudo mkdir -p /var/lib/pb-extension/tokens/{pb,hubspot,close,apollo}

# Ownership: www-data needs read/write everywhere PHP writes
sudo chown -R www-data:www-data /var/lib/pb-extension-dev /var/lib/pb-extension
sudo chown -R www-data:www-data /opt/pb-extension-dev/var /opt/pb-extension/var

# Tight permissions on token dirs (owner-only)
sudo chmod 0700 /var/lib/pb-extension-dev/tokens
sudo chmod 0700 /var/lib/pb-extension/tokens
sudo find /var/lib/pb-extension-dev/tokens -type d -exec chmod 0700 {} \;
sudo find /var/lib/pb-extension/tokens -type d -exec chmod 0700 {} \;
```

---

## 3. Clone the repo into both webroots

```bash
sudo git clone https://github.com/jeffosness/pb-extension-dev.git /opt/pb-extension-dev
sudo git clone https://github.com/jeffosness/pb-extension-dev.git /opt/pb-extension

# Apache needs to be able to read everything; PHP runs as www-data
sudo chown -R www-data:www-data /opt/pb-extension-dev /opt/pb-extension

# Git checkouts on Windows-touched repos sometimes flip executable bits;
# this normalizes them.
sudo -u www-data git -C /opt/pb-extension-dev config core.filemode false
sudo -u www-data git -C /opt/pb-extension config core.filemode false
```

Check out the right ref in each:

```bash
# Dev tracks main directly
sudo -u www-data git -C /opt/pb-extension-dev checkout main
sudo -u www-data git -C /opt/pb-extension-dev pull --ff-only origin main

# Prod tracks the latest prod-v* tag
sudo -u www-data git -C /opt/pb-extension git fetch --tags
sudo -u www-data git -C /opt/pb-extension checkout prod-v0.6.4   # adjust to current tag
```

---

## 4. `config.php` for each environment

`config.php` is **not** in git — each env gets a hand-edited copy with environment-specific values. Source of truth for shape: [`server/public/config.sample.php`](server/public/config.sample.php).

### Dev

```bash
sudo cp /opt/pb-extension-dev/server/public/config.sample.php \
        /opt/pb-extension-dev/server/public/config.php
sudo nano /opt/pb-extension-dev/server/public/config.php
```

Set:
- `BASE_URL` → `https://extension-dev.phoneburner.biz`
- `TOKENS_DIR` → `/var/lib/pb-extension-dev/tokens`
- `PB_WEBHOOK_SECRET` → the secret shared with PB's webhook config
- OAuth credentials (`HS_CLIENT_ID`, `HS_CLIENT_SECRET`, `CLOSE_*`, `APOLLO_*`)
- `DEBUG_MODE => false`

There is no log setting: everything logs to `<repo>/var/log/api.log` (see SUPPORT_RUNBOOK.md).

### Prod

```bash
sudo cp /opt/pb-extension/server/public/config.sample.php \
        /opt/pb-extension/server/public/config.php
sudo nano /opt/pb-extension/server/public/config.php
```

Set the same things, but with prod values:
- `BASE_URL` → `https://extension.phoneburner.biz`
- `TOKENS_DIR` → `/var/lib/pb-extension/tokens`
- Same OAuth credentials (HubSpot/Close/Apollo apps support multiple redirect URIs, so dev and prod can share one app)

### Lock both files against accidental edits

```bash
sudo chmod 0600 /opt/pb-extension-dev/server/public/config.php
sudo chmod 0600 /opt/pb-extension/server/public/config.php
sudo chown www-data:www-data /opt/pb-extension-dev/server/public/config.php
sudo chown www-data:www-data /opt/pb-extension/server/public/config.php

# Make immutable — even root has to unlock with `chattr -i` to edit. Prevents
# accidental deletion via `git checkout config.php` or rm; also lets git pull
# safely run without trying to touch the file.
sudo chattr +i /opt/pb-extension-dev/server/public/config.php
sudo chattr +i /opt/pb-extension/server/public/config.php
```

### Changing config.php on the running server (the runbook)

Use this every time a value is added or changed (new OAuth app credentials, a webhook URL, DEBUG_MODE). Same steps every time; only `CFG` changes. A syntax error in `config.php` takes that whole environment down, so never skip step 4.

```bash
# 1. Connect from your own machine (Windows terminal or WSL). The keep-alive
#    stops the session dropping mid-edit (it did, 2026-12-22).
ssh -o ServerAliveInterval=30 jeff@74.208.44.87

# 2. Pick the environment (everything below uses $CFG)
CFG=/opt/pb-extension-dev/server/public/config.php   # dev
# CFG=/opt/pb-extension/server/public/config.php     # prod

# 3. Back up, unlock, edit
sudo cp "$CFG" ~/config.php.bak && sudo chmod 600 ~/config.php.bak
sudo chattr -i "$CFG"
sudo nano "$CFG"
```

In nano: click into the terminal once, then use the keyboard only (it ignores the mouse). **Ctrl+End** jumps to the bottom; add new keys on a new line just above the final `];`. **Ctrl+K** cuts the current line, **Ctrl+V** pastes from the clipboard. Prepare the real lines in a text editor first and paste them, rather than editing placeholders in nano. Save with **Ctrl+O, Enter**, exit with **Ctrl+X**.

Every key line must look exactly like `    'SOME_CLIENT_ID' => 'value',`: the key name the code reads (check `config.sample.php`), `=>` not `=`, quotes, and a trailing comma, all on one line. A provider's email ("Client ID: ...") is NOT in this shape. When the same value already exists in the other environment, copy that line instead: `sudo grep -E "SOME_CLIENT_(ID|SECRET)" /opt/pb-extension-dev/server/public/config.php`.

**Run step 4 on its own** and paste nothing after it until it says "No syntax errors detected". Steps 5-8 are chained behind it so they can't run on a broken file (2026-12-28: they did, prod returned 500 and the backup was deleted; see LESSONS.md).

```bash
# 4. Check before relocking: must say "No syntax errors detected". If it
#    doesn't: STOP. Fix it (sudo nano +<line> "$CFG"), or restore with
#    sudo cp ~/config.php.bak "$CFG", then run step 4 again.
sudo php -l "$CFG"
```

```bash
# 5-8 run only if the file is valid (the && chain stops at the first failure).
# 5. Confirm the new key loads: value in [brackets], a secret only as its length.
# 6. Relock (look for the 'i' flag). 7. Site still up (200). 8. Delete the backup.
sudo php -l "$CFG" \
  && sudo php -r '$c = require "'"$CFG"'"; echo "id: [", $c["SOME_CLIENT_ID"] ?? "MISSING", "]\nsecret length: ", strlen($c["SOME_CLIENT_SECRET"] ?? ""), "\n";' \
  && sudo chattr +i "$CFG" && lsattr "$CFG" \
  && curl -s -o /dev/null -w "health: %{http_code}\n" https://extension-dev.phoneburner.biz/health.php \
  && sudo rm ~/config.php.bak
# For prod, use https://extension.phoneburner.biz/health.php in the curl line.
```

Never paste a secret into a chat, ticket or PR, and never screenshot `config.php` outside a private conversation: it shows every secret on screen. Add the key name (with a placeholder value) to `config.sample.php` in the PR that first reads it.

---

## 5. Apache vhost configs

Each env has two vhost files: a port-80 `*.conf` that redirects to HTTPS, and a port-443 `*-le-ssl.conf` generated by certbot in Step 6. Both files need the same access rules so the redirect target works correctly.

### Dev vhost

`/etc/apache2/sites-available/extension-dev.phoneburner.biz.conf`:

```apache
<VirtualHost *:80>
    ServerName extension-dev.phoneburner.biz
    DocumentRoot /opt/pb-extension-dev/server/public

    <Directory /opt/pb-extension-dev/server/public>
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/extension-dev-error.log
    CustomLog ${APACHE_LOG_DIR}/extension-dev-access.log combined
</VirtualHost>

# Protect everything under /metrics with Basic Auth
<Location "/metrics/">
  AuthType Basic
  AuthName "PhoneBurner Metrics"
  AuthUserFile /etc/apache2/.pb-metrics.htpasswd
  Require valid-user
</Location>

# Still block direct access to log files (even if someone is logged in)
<LocationMatch "^/metrics/.*\.log$">
  Require all denied
</LocationMatch>

# Defense-in-depth: block raw token/session/state storage at the vhost level
<LocationMatch "^/(tokens|sessions|daily_stats|user_settings)/">
  Require all denied
</LocationMatch>
```

### Prod vhost

`/etc/apache2/sites-available/extension.phoneburner.biz.conf` — identical to dev except for the docroot and ServerName:

```apache
<VirtualHost *:80>
    ServerName extension.phoneburner.biz
    DocumentRoot /opt/pb-extension/server/public

    <Directory /opt/pb-extension/server/public>
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/extension-error.log
    CustomLog ${APACHE_LOG_DIR}/extension-access.log combined
</VirtualHost>

<Location "/metrics/">
  AuthType Basic
  AuthName "PhoneBurner Metrics"
  AuthUserFile /etc/apache2/.pb-metrics.htpasswd
  Require valid-user
</Location>

<LocationMatch "^/metrics/.*\.log$">
  Require all denied
</LocationMatch>

<LocationMatch "^/(tokens|sessions|daily_stats|user_settings)/">
  Require all denied
</LocationMatch>
```

Enable both:

```bash
sudo a2ensite extension-dev.phoneburner.biz.conf
sudo a2ensite extension.phoneburner.biz.conf
sudo apache2ctl configtest && sudo systemctl reload apache2
```

The `-le-ssl.conf` companions get generated automatically by certbot in Step 6 and inherit the same `<Location>` and `<LocationMatch>` blocks. **If you ever edit one vhost file, edit both** — certbot can't merge upstream changes back into the HTTPS variant.

### Per-env PHP error log (post-certbot)

After Step 6 generates the `*-le-ssl.conf` files, add one line to each SSL vhost so PHP writes its errors into that env's own `var/log/` directory instead of Apache's global error log. Without this line, PHP errors from BOTH envs land in `/var/log/apache2/error.log` mixed together — which is what caused the LESSONS.md 2026-09-16 debug arc.

Add inside each `<VirtualHost *:443>` block (below the `CustomLog` line):

**`/etc/apache2/sites-available/extension-dev.phoneburner.biz-le-ssl.conf`:**
```apache
    php_admin_value error_log "/opt/pb-extension-dev/var/log/php_errors.log"
```

**`/etc/apache2/sites-available/extension.phoneburner.biz-le-ssl.conf`:**
```apache
    php_admin_value error_log "/opt/pb-extension/var/log/php_errors.log"
```

Then:

```bash
sudo apache2ctl configtest && sudo systemctl reload apache2
```

The `php_errors.log` files themselves were created in Section 2 with `www-data` ownership. Verify PHP is writing to them by creating a temp file in the docroot that calls `error_log("test")`, hitting it via HTTPS, and checking the file — see the LESSONS.md 2026-09-16 entry for the exact commands.

---

## 6. SSL certificates (Let's Encrypt via certbot)

Once both vhosts are enabled and DNS is propagated:

```bash
sudo certbot --apache \
  -d extension.phoneburner.biz \
  -d extension-dev.phoneburner.biz \
  --redirect \
  --agree-tos \
  -m {your-email@example.com}
```

`--redirect` adds an HTTP→HTTPS rewrite to the port-80 vhost. certbot also creates the `-le-ssl.conf` variants serving port 443.

Auto-renewal is set up by the certbot package via systemd timer. Verify:

```bash
sudo systemctl list-timers | grep certbot
sudo certbot renew --dry-run
```

---

## 7. Metrics dashboard Basic Auth

The metrics dashboard (`/metrics/crm_usage_dashboard.php`) is gated by Basic Auth — same credentials file used by both envs:

```bash
# First user — creates the file
sudo htpasswd -c /etc/apache2/.pb-metrics.htpasswd jeff

# Add more users without overwriting (-c would clobber)
sudo htpasswd /etc/apache2/.pb-metrics.htpasswd someoneelse

# Lock down ownership
sudo chown root:www-data /etc/apache2/.pb-metrics.htpasswd
sudo chmod 0640 /etc/apache2/.pb-metrics.htpasswd
```

Reload Apache after creating the file:

```bash
sudo systemctl reload apache2
```

Verify by hitting `https://extension.phoneburner.biz/metrics/crm_usage_dashboard.php` and `https://extension-dev.phoneburner.biz/metrics/crm_usage_dashboard.php` — both should prompt for credentials and render the dashboard after auth.

The dashboard's JSON feeds live in `/metrics/api/` so the same `<Location "/metrics/">` rule covers them. Each metrics page also calls `metrics_require_auth()` (`metrics/metrics_auth.php`), which returns 404 if Apache didn't authenticate the request, so a vhost that loses the `<Location>` block fails closed instead of going public. Confirm with no credentials:

```bash
for p in metrics/crm_usage_dashboard.php metrics/api/crm_usage_stats.php metrics/api/sse_usage_stats.php          metrics/api/daily_agent_stats.php metrics/api/token_summary_stats.php; do
  printf '%s ' "$p"; curl -s -o /dev/null -w '%{http_code}
' "https://extension.phoneburner.biz/$p"
done
# Every line must be 401 (or 404). A 200 means the data is public.
```

**Rule:** admin-only endpoints go under `metrics/`, never `api/`. See LESSONS.md 2026-10-06.

---

## 8. GitHub Actions deploy automation

The repo includes two workflows in `.github/workflows/`:

| Workflow | Triggered by | What it does |
|---|---|---|
| `deploy-dev.yml` | Push to `main` | SSH to host, run [`scripts/deploy-on-server.sh`](scripts/deploy-on-server.sh) with `REPO_DIR=/opt/pb-extension-dev BRANCH=main` |
| `deploy-prod.yml` | Push of a `prod-v*` tag | SSH to host, run the same script with `REPO_DIR=/opt/pb-extension BRANCH=<tag>` |

Both rely on the same SSH key + sudoers entry. Setup:

### 8a. SSH key for GitHub Actions

```bash
sudo -u $DEPLOY_USER ssh-keygen -t ed25519 -N "" -f ~/.ssh/gh-actions-deploy
sudo -u $DEPLOY_USER bash -c 'cat ~/.ssh/gh-actions-deploy.pub >> ~/.ssh/authorized_keys'
sudo -u $DEPLOY_USER chmod 0600 ~/.ssh/authorized_keys
```

Copy the **private key** (`~/.ssh/gh-actions-deploy`) into the repo's GitHub Actions secrets as `DEPLOY_SSH_KEY`.

Add these GitHub Actions repo secrets (Repo → Settings → Secrets and variables → Actions):

| Secret | Value |
|---|---|
| `DEPLOY_SSH_HOST` | The server's hostname or IP |
| `DEPLOY_SSH_USER` | `$DEPLOY_USER` (the sudo-capable user) |
| `DEPLOY_SSH_KEY` | Contents of `~/.ssh/gh-actions-deploy` (the private key) |

### 8b. Sudoers entry

The deploy script runs as `www-data` (so it owns the resulting files) but is launched by `$DEPLOY_USER` through `sudo -n` (no password prompt). Set up the sudoers exception:

```bash
sudo visudo -f /etc/sudoers.d/pb-deploy
```

Add:

```
# Allow the deploy user to run the deploy script as root, passing
# REPO_DIR/BRANCH/ENV environment variables through. The SETENV: tag is
# required because sudo strips environment by default.
$DEPLOY_USER ALL=(root) NOPASSWD: SETENV: /bin/bash /opt/pb-extension-dev/scripts/deploy-on-server.sh
```

(Replace `$DEPLOY_USER` with the actual username.)

The path points at the dev clone of the script because that one's always-current; both env's deploys invoke it. The script then internally `cd`s to whatever `REPO_DIR` you pass.

### 8c. Test the dev workflow

Push any commit to `main` (or use the workflow's "Run workflow" button) and watch:

```bash
sudo journalctl -u apache2 -f &
tail -f /opt/pb-extension-dev/var/log/api.log &
```

Should see `[deploy]` log lines indicating success, then the next `state.php` request returning the new commit hash via `version.php`.

---

## 9. Cron jobs (managed by the repo)

Cron is **not** configured by hand. The schedule lives in [`scripts/cron/pb-extension.cron.tmpl`](scripts/cron/pb-extension.cron.tmpl), and `scripts/deploy-on-server.sh` installs it on every deploy:

- dev deploy → `/etc/cron.d/pb-extension-dev` (paths point at `/opt/pb-extension-dev`)
- prod deploy → `/etc/cron.d/pb-extension` (paths point at `/opt/pb-extension`; only changes when a `prod-*` tag deploys)

All jobs run as `www-data` (the Apache/PHP user), never root. To change a schedule, edit the template in a PR. Edits made on the server are overwritten by the next deploy. If the install step fails it prints a `[deploy] cron: WARNING` line but doesn't fail the deploy. The dashboard's "collector stale" banner catches a cron that stopped running.

What runs:

| Schedule | Job |
|---|---|
| every minute | `scripts/cron/collect_server_health.php`: server health sample + Slack alerts (see below) |
| daily 03:00 | delete `metrics/sse_presence/*.json` older than ~2 days |
| hourly | delete dial-session files (`sessions/<token>.json`) untouched for 6d23h, so always gone within 7 days: privacy-policy retention |
| hourly | delete rate-limit counters (`cache/rl_*.txt`) older than 60 min |
| every 15 min | delete expired temp codes (`cache/temp_code_*.json`) older than 10 min |

Check what's installed:

```bash
cat /etc/cron.d/pb-extension /etc/cron.d/pb-extension-dev
grep CRON /var/log/syslog | tail          # recent cron executions
```

> History: before 2026-10 this section told you to paste these jobs into a user crontab. That was never done on the current VPS (`crontab -l` → "no crontab for jeff"), which is why `sse_presence/` had grown to ~4,000 files. If you find hand-installed copies in a user crontab, delete them. The repo-managed file replaces them, and running both is harmless but confusing.

### 9a. Server health monitoring + Slack alerts

The collector writes one sample per minute to `/opt/pb-extension*/var/log/health/` (outside the webroot): `health-YYYY-MM-DD.jsonl` with 30-day self-pruning retention (no logrotate entry needed) and `state.json` (latest sample + alert state). The dashboard's **Server Health** section reads them through `metrics/api/server_health_stats.php`.

Metrics: CPU (5-min load vs. cores), memory (from `MemAvailable`), swap, disk + inode use per volume, Apache busy workers vs. `MaxRequestWorkers` (via `mod_status` on `http://127.0.0.1/server-status?auto`, which Ubuntu allows from localhost by default), live dial sessions, session-file count, and log-dir size.

**Why workers matter most:** Apache runs `mpm_prefork` + `mod_php` with `MaxRequestWorkers 150`. Every live dial session holds one SSE connection, which means one whole Apache process, for the whole session. When busy workers reach 150, new requests queue and hang while CPU looks idle.

Alert thresholds live in `sh_alert_rules()` in `server/public/metrics/server_health_lib.php`. A breach must be sustained across several 1-minute samples before it alerts. An alert posts once when it starts, again if it escalates warning→critical, every 6 hours while it keeps firing, and once when it resolves. **Only prod sends Slack messages.** Dev collects the same host's numbers for its own dashboard, so letting it alert would duplicate every message.

**Slack setup (one time):**

1. In Slack, create an app with an **Incoming Webhook** for your alerts channel (api.slack.com/apps → Create App → Incoming Webhooks → Add New Webhook). Copy the URL. Treat it as a secret.
2. Add it to **prod** `config.php` (dev doesn't need it):
   ```bash
   sudo chattr -i /opt/pb-extension/server/public/config.php
   sudo nano /opt/pb-extension/server/public/config.php   # 'SLACK_ALERT_WEBHOOK_URL' => 'https://hooks.slack.com/services/...',
   sudo chattr +i /opt/pb-extension/server/public/config.php
   ```
3. Send a test message:
   ```bash
   sudo -u www-data php /opt/pb-extension/scripts/cron/collect_server_health.php --test-alert
   ```
4. Optional: add the same URL as the GitHub repo secret `SLACK_ALERT_WEBHOOK_URL` so the outside-in uptime check (`.github/workflows/uptime-check.yml`, every 15 min) also posts there when prod is unreachable. Without it, GitHub emails you on failure instead.

See a raw sample at any time: `sudo -u www-data php /opt/pb-extension/scripts/cron/collect_server_health.php --dry-run`

### 9b. Log rotation

Add log rotation (`/etc/logrotate.d/pb-extension`). Two blocks — token audit logs get 365 days for security investigations, everything else gets 90:

```
# Token audit logs — longer retention for security investigations.
# Listed explicitly (not part of the general glob below) so they get 365 days
# of retention instead of the standard 90.
/opt/pb-extension/var/log/token-audit.log
/opt/pb-extension-dev/var/log/token-audit.log
{
    daily
    rotate 365
    missingok
    notifempty
    compress
    delaycompress
    copytruncate
    su www-data www-data
    create 640 www-data www-data
}

# General application logs — 90-day retention.
# Explicitly listed (not a glob) to avoid overlap with the token-audit block
# above. If you add a new *.log file under either env's var/log directory,
# add it here too.
/opt/pb-extension/var/log/api.log
/opt/pb-extension/var/log/php_errors.log
/opt/pb-extension-dev/var/log/api.log
/opt/pb-extension-dev/var/log/php_errors.log
{
    daily
    rotate 90
    missingok
    notifempty
    compress
    delaycompress
    copytruncate
    su www-data www-data
    create 640 www-data www-data
}
```

**Why the two blocks + explicit file lists:** logrotate treats duplicate file entries as a hard error, so you can't use `*.log` in the general block and ALSO list token-audit.log separately in a longer-retention block. The workaround is to list every file explicitly in the general block. Downside: if you add a new `.log` file (e.g., in a future feature), you have to remember to add it here too. Verified via `sudo logrotate -d /etc/logrotate.d/pb-extension` before enabling.

**`copytruncate` is important:** PHP + Apache hold the log file handles open. Without `copytruncate`, after a rotation PHP would keep writing to the (renamed) old file while the new empty file just sits there. `copytruncate` sidesteps that by copying the file first, then truncating the original in place — same inode, PHP keeps writing to what is now the fresh empty file.

Test without touching the actual logs:

```bash
sudo logrotate -d /etc/logrotate.d/pb-extension
```

Should show no `error:` lines. If everything looks clean, cron picks it up automatically on the next daily run via `/etc/cron.daily/logrotate`. To force a first rotation immediately (useful when installing on an existing system with large accumulated log files):

```bash
sudo logrotate -vf /etc/logrotate.d/pb-extension
```

---

## 10. PhoneBurner webhook registration

Configure PhoneBurner to call our webhooks after each dialer event. **Do this once per environment** in the PB admin UI under Settings → Integrations → Webhooks (or via PB support if the UI isn't exposed):

| Event | Dev URL | Prod URL |
|---|---|---|
| `api_contact_displayed` | `https://extension-dev.phoneburner.biz/webhooks/contact_displayed.php` | `https://extension.phoneburner.biz/webhooks/contact_displayed.php` |
| `api_calldone` | `https://extension-dev.phoneburner.biz/webhooks/call_done.php` | `https://extension.phoneburner.biz/webhooks/call_done.php` |

The webhook URLs are **also embedded per-session at dialsession creation time** by the server code, so PB will receive them via the session payload regardless of admin-level registration. Admin-level config is the failsafe and the default for sessions that don't override.

Call transcripts (`api_transcript`) need **no** admin registration: Close and Forth launches embed `webhooks/transcript_done.php?s=…` per session.

**Click-to-call softphone registrations** (PB developer settings → Softphones, one registration per environment, matching the slugs in `softphone_config.js`; both live in the internal **"PhoneBurner Team"** PB account — ask Jeff for access) carry two webhook URLs, both signed with that registration's secret (`SOFTPHONE_HMAC_SECRET` in that env's `config.php`):

| Field | Dev URL | Prod URL |
|---|---|---|
| Call done webhook | `https://extension-dev.phoneburner.biz/webhooks/softphone_call_done.php` | `https://extension.phoneburner.biz/webhooks/softphone_call_done.php` |
| Transcript webhook URL | `https://extension-dev.phoneburner.biz/webhooks/softphone_transcript.php` | `https://extension.phoneburner.biz/webhooks/softphone_transcript.php` |

If the Transcript webhook URL is blank, PB sends nothing and Forth click-to-call calls never get transcripts. There is no error on our side, so check it after any registration change.

---

## 11. OAuth app registration

For each integrated CRM provider, register an OAuth app and add **both** dev and prod redirect URIs (where the provider supports multiple URIs).

### HubSpot

- Create an app at https://developers.hubspot.com → Apps → Create app.
- Required scopes (paste into the scope picker):
  ```
  crm.lists.read
  crm.objects.companies.read
  crm.objects.contacts.read
  crm.objects.contacts.write
  crm.objects.deals.read
  crm.objects.owners.read
  crm.schemas.companies.read
  crm.schemas.contacts.read
  ```
- Redirect URIs (Authentication tab):
  - `https://extension.phoneburner.biz/api/crm/hubspot/oauth_hs_finish.php`
  - `https://extension-dev.phoneburner.biz/api/crm/hubspot/oauth_hs_finish.php`
- Copy the Client ID + Secret into both `config.php` files.

### Close

- Create an app at https://app.close.com/settings/developer/oauth-apps
- Required scopes: `read`, `write` (Close uses coarse scopes)
- Redirect URIs:
  - `https://extension.phoneburner.biz/api/crm/close/oauth_close_finish.php`
  - `https://extension-dev.phoneburner.biz/api/crm/close/oauth_close_finish.php`
- Copy Client ID + Secret into both `config.php` files.

### Apollo

- Create an app at https://developer.apollo.io → OAuth Registration
- Required scopes: as listed in the Apollo OAuth setup screen (contacts.read, sequences.read, etc.)
- Redirect URIs:
  - `https://extension.phoneburner.biz/api/crm/apollo/oauth_apollo_finish.php`
  - `https://extension-dev.phoneburner.biz/api/crm/apollo/oauth_apollo_finish.php`
- Copy Client ID + Secret into both `config.php` files.

**Apollo caveat:** Apollo's OAuth has had auth issues in the past requiring customers to fall back to manual API key generation. See [`reference_apollo_integration`](CLAUDE.md) and [`apollo_call_logger.php`](server/public/api/crm/apollo/apollo_call_logger.php) for context.

---

## 12. Verification checklist

After all of the above, walk through this list. Each step should succeed cleanly. If anything fails, the most useful diagnostic is `sudo tail -f /var/log/apache2/{extension-,extension-dev-}error.log` and `tail -f /opt/pb-extension-dev/var/log/api.log`.

- [ ] `curl https://extension.phoneburner.biz/health.php` returns `{"ok": true, ...}`
- [ ] `curl https://extension-dev.phoneburner.biz/health.php` returns `{"ok": true, ...}`
- [ ] `curl https://extension.phoneburner.biz/version.php` returns prod's deployed version + commit
- [ ] `curl https://extension-dev.phoneburner.biz/version.php` returns dev's version + commit (different from prod)
- [ ] `curl https://extension.phoneburner.biz/kb.php?format=md | head` returns the troubleshooting markdown (PB's AI agent endpoint)
- [ ] `curl -X POST https://extension.phoneburner.biz/api/core/state.php -H "Content-Type: application/json" -d '{"client_id":"verify-test"}'` returns `{"ok": true, "pb_ready": false, ...}`
- [ ] Hitting `https://extension.phoneburner.biz/metrics/crm_usage_dashboard.php` in a browser prompts for Basic Auth, accepts your htpasswd credentials, and renders the dashboard
- [ ] The no-credentials loop in §7 prints 401/404 for every `metrics/` URL (no 200s)
- [ ] `ls /etc/cron.d/pb-extension*` shows both env files after one deploy of each, and the dashboard's **Server Health** section shows fresh numbers (no "collector stale" banner) within 2 minutes
- [ ] `sudo -u www-data php /opt/pb-extension/scripts/cron/collect_server_health.php --test-alert` posts to Slack (§9a)
- [ ] Hitting `https://extension.phoneburner.biz/tokens/anything` returns 403 (token dir blocked at vhost level)
- [ ] Hitting `https://extension.phoneburner.biz/sessions/anything` returns 403
- [ ] Loading the extension in Chrome (Developer Options toggle → prod), pasting a PAT, and clicking Connect HubSpot completes the OAuth flow and lands back on the extension popup with "Connected"
- [ ] Launching a dial session against a real HubSpot record produces a session in PB, the Follow widget appears in the CRM tab, and `call_done` webhooks land in `/opt/pb-extension/var/log/api.log`

---

## Migration: dev → prod cutover (Phase 4)

When the project rolls customers from the dev backend to the prod backend (the Phase 4 cutover triggered by the v0.7.0 extension release), tokens can be **pre-positioned** on prod ahead of the auto-update so most customers experience a seamless cutover.

See [`scripts/migrate-dev-to-prod-tokens.sh`](scripts/migrate-dev-to-prod-tokens.sh). What it does:

| Migrated | Why it works |
|---|---|
| PhoneBurner PATs | Opaque tokens, env-agnostic |
| HubSpot OAuth tokens | PB-portal HubSpot app supports both dev + prod redirect URIs — same `client_id`, tokens interchangeable |
| Apollo OAuth tokens | Single Apollo app with both dev + prod redirect URIs registered |
| `user_settings/` | Per-user prefs (phone preference, etc.) — preserves customer's existing setup |
| `daily_stats/` | Per-user operational metrics — preserves dashboard continuity |
| NOT Close tokens | Dev and prod use **separate** Close OAuth apps. Close doesn't support multi-URI per app. Customers using Close re-OAuth once on prod (~30 seconds) |
| NOT `sessions/` | Active dial sessions; webhooks point at dev; let them drain naturally |

**When to run:** AFTER PR #110 (v0.7.0 prod-default flip) merges and the `prod-v*` tag deploys, BEFORE submitting the v0.7.0 zip to the Chrome Web Store. Sequence:

```bash
# 1. Dry run to see counts — no changes made
sudo bash /opt/pb-extension-dev/scripts/migrate-dev-to-prod-tokens.sh --dry-run

# 2. If counts look right, do the migration for real
sudo bash /opt/pb-extension-dev/scripts/migrate-dev-to-prod-tokens.sh
```

Safe to re-run: `rsync --ignore-existing` skips anything already on prod (e.g., your own env-toggle testing tokens), and net-new dev files get migrated. Designed to be idempotent.

---

## Migration: moving to a new server

When the time comes to move off the current VPS — whether to a larger box, into AWS, or anywhere else — the migration is:

1. **Stand up the new server** by following Sections 1–12 above. Both envs come up empty (no tokens, no sessions).
2. **Stop writes on the old server.** Pause cron, stop accepting deploys.
3. **Sync token storage:**
   ```bash
   # On the old server
   sudo tar czf /tmp/pb-tokens.tar.gz -C /var/lib pb-extension pb-extension-dev
   # Transfer to new server, then on new server:
   sudo tar xzf /tmp/pb-tokens.tar.gz -C /var/lib
   sudo chown -R www-data:www-data /var/lib/pb-extension /var/lib/pb-extension-dev
   ```
4. **Sync active sessions** (only matters if there are in-flight dial sessions you can't drain):
   ```bash
   # Per env:
   sudo rsync -av /opt/pb-extension/server/public/sessions/ \
     newserver:/opt/pb-extension/server/public/sessions/
   sudo rsync -av /opt/pb-extension-dev/server/public/sessions/ \
     newserver:/opt/pb-extension-dev/server/public/sessions/
   ```
   Or wait for active sessions to end (typical dial session is < 2 hours).
5. **Flip DNS** — point `extension.phoneburner.biz` and `extension-dev.phoneburner.biz` A records at the new server's IP. SSL certs auto-renew via certbot on the new host.
6. **Sanity-test** with the verification checklist above before announcing the cutover.

**No customer action required.** OAuth tokens are server-side; the extension's `client_id` is browser-side; webhooks are embedded per-session at creation time. A clean DNS cutover with token-dir sync produces zero customer-visible disruption.

### Migrating to a non-default domain

If the new server uses a domain other than `extension.phoneburner.biz` / `extension-dev.phoneburner.biz`, three additional changes are needed:

1. **Override the CORS whitelist.** Add to each `config.php` (above the `return [...];` array):
   ```php
   define('PB_CORS_ORIGINS', [
     'https://your-new-prod-domain',
     'https://your-new-dev-domain',
   ]);
   ```
   This replaces the hardcoded defaults in [`server/public/api/core/bootstrap.php`](server/public/api/core/bootstrap.php). Skip if you're keeping the canonical domains.
2. **Update the extension's `host_permissions`** in [`chrome-extension/manifest.json`](chrome-extension/manifest.json) to include the new domain, then ship a new extension version through the Web Store. Without this, the extension can't make API calls to the new backend.
3. **Re-register all OAuth redirect URIs** at HubSpot, Close, and Apollo. Existing OAuth tokens minted against old redirect URIs will fail to refresh under the new domain — customers will need to reconnect each provider.

If migrating into AWS specifically, the only path that needs thought is the deploy automation — the GitHub Actions SSH model works against any host with a reachable port 22 and a sudo-capable user, but PB's AWS ops conventions may prefer CodeDeploy or a similar in-VPC mechanism. The deploy logic itself ([`scripts/deploy-on-server.sh`](scripts/deploy-on-server.sh)) is pure bash and runs anywhere.

---

## Appendix: useful commands on a running server

```bash
# What version is each env on?
curl -s https://extension.phoneburner.biz/version.php | jq
curl -s https://extension-dev.phoneburner.biz/version.php | jq

# Watch the live log for an env (api.log is the ONE log; see SUPPORT_RUNBOOK.md)
tail -f /opt/pb-extension/var/log/api.log
tail -f /opt/pb-extension-dev/var/log/api.log

# Inspect a customer's connection state (replace client_id)
sudo ls -la /var/lib/pb-extension/tokens/pb/
sudo cat /var/lib/pb-extension/tokens/pb/{client_id}.json | jq

# Disk usage by env
sudo du -sh /opt/pb-extension /opt/pb-extension-dev /var/lib/pb-extension /var/lib/pb-extension-dev

# Force a manual deploy (skips GitHub Actions — useful during incident response)
sudo -u www-data bash /opt/pb-extension-dev/scripts/deploy-on-server.sh \
  REPO_DIR=/opt/pb-extension-dev BRANCH=main ENV=dev

# Roll back prod to a previous tag
sudo -u www-data git -C /opt/pb-extension fetch --tags
sudo -u www-data git -C /opt/pb-extension checkout prod-v0.6.3   # previous tag

# Check config.php immutability
lsattr /opt/pb-extension/server/public/config.php
lsattr /opt/pb-extension-dev/server/public/config.php
```

---

**Last updated:** 2026-06-08
**Reflects setup deployed on:** Jeff's VPS, both dev and prod environments under `extension-dev.phoneburner.biz` and `extension.phoneburner.biz`.
**Maintained by:** keep this in sync with [`scripts/deploy-on-server.sh`](scripts/deploy-on-server.sh), [`server/public/config.sample.php`](server/public/config.sample.php), and `.github/workflows/deploy-*.yml`.
