# Run Tarmac on a server

These steps set up Tarmac on a new Ubuntu 24.04 server with nginx, MySQL 8 and PHP 8.4. On a server managed by RunCloud, read [RunCloud](#runcloud) first.

You need:

- a server with at least 2 GB of memory and 15 GB of disk
- a domain name that points to it. The examples use `tarmac.example.com`
- an email service with SMTP, if Tarmac should email invites and password resets

## 1. Install the software

As a user who can use `sudo`:

```bash
sudo add-apt-repository -y ppa:ondrej/php
curl -fsSL https://deb.nodesource.com/setup_24.x | sudo -E bash -
sudo apt-get install -y nginx mysql-server git unzip nodejs \
  php8.4-cli php8.4-fpm php8.4-mysql php8.4-curl php8.4-intl php8.4-mbstring php8.4-xml php8.4-zip
sudo update-alternatives --set php /usr/bin/php8.4
sudo curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o /usr/local/bin/composer
sudo chmod 755 /usr/local/bin/composer
```

`php -v` must say 8.4, and `node -v` 22.12 or newer.

To use SQLite, leave out `mysql-server` and `php8.4-mysql`, and install `php8.4-sqlite3` and `sqlite3`. In step 2, only make the user. In step 3, keep `DB_CONNECTION=sqlite`, leave the other `DB_` lines as they are, and run `touch database/database.sqlite` before `composer install`.

## 2. Make a user and a database

Tarmac runs as its own user, so other sites on the server can't read its files. That only works when no other PHP site runs as `www-data`, because nginx does too. Give every other site a PHP pool with its own user, or keep this server for Tarmac.

```bash
sudo adduser --system --group --home /srv/tarmac --shell /bin/bash tarmac
sudo chmod 750 /srv/tarmac
sudo usermod -aG tarmac www-data
```

Choose a long password for the database:

```bash
sudo mysql
```

```sql
CREATE DATABASE tarmac CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'tarmac'@'127.0.0.1' IDENTIFIED BY 'the-password';
GRANT ALL ON tarmac.* TO 'tarmac'@'127.0.0.1';
```

## 3. Get Tarmac

```bash
sudo -iu tarmac
git clone https://github.com/RyanPeacan/tarmac.git app
cd app
cp .env.example .env
chmod 600 .env
chmod 700 storage bootstrap/cache database
nano .env
```

Every setting is explained in the file. Change at least these, and remove the `#` in front of the `DB_` lines:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://tarmac.example.com

LOG_STACK=daily
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=tarmac
DB_USERNAME=tarmac
DB_PASSWORD="the-password"

MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME="..."
MAIL_PASSWORD="..."
MAIL_FROM_ADDRESS="tarmac@your-domain"
```

- `TARMAC_CARD_PREFIX` is the start of every card's key, as in `TAR-42`. Choose it now, because changing it later changes every key.
- Leave `TARMAC_TRUSTED_PROXIES` empty, unless a proxy or load balancer handles HTTPS in front of this server.
- Without an email service, keep `MAIL_MAILER=log`. Admins then copy invite links by hand.

Still as `tarmac`, in `~/app`:

```bash
composer install --no-dev
php artisan key:generate --force
bin/deploy.sh
php artisan tarmac:install
```

`tarmac:install` asks for your name, email address and a password, and makes the first admin.

**Keep a copy of `APP_KEY` from `.env` in your password manager.** It encrypts two-factor logins and webhook secrets. Without it, a backup of the database is not much use. Don't run `key:generate` again.

Type `exit` to go back to your own user.

## 4. Set up PHP and nginx

Create `/etc/php/8.4/fpm/pool.d/tarmac.conf`:

```ini
[tarmac]
user = tarmac
group = tarmac
listen = /run/php/tarmac.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 30M
php_admin_value[post_max_size] = 30M
```

If no other site uses PHP's own pool, which runs as `www-data`, switch it off:

```bash
sudo mv /etc/php/8.4/fpm/pool.d/www.conf /etc/php/8.4/fpm/pool.d/www.conf.off
```

Create `/etc/nginx/sites-available/tarmac`, with your own domain:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name tarmac.example.com;
    root /srv/tarmac/app/public;
    index index.php;

    # At least TARMAC_ATTACHMENT_MAX_MB, which is 25.
    client_max_body_size 30m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /index.php {
        fastcgi_pass unix:/run/php/tarmac.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    # Chat apps find out how to sign in at /.well-known/.
    location ~ /\.(?!well-known/) {
        deny all;
    }
}
```

Switch it on, and get a certificate:

```bash
sudo ln -s /etc/nginx/sites-available/tarmac /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl restart php8.4-fpm nginx

sudo apt-get install -y certbot python3-certbot-nginx
sudo certbot --nginx --redirect -d tarmac.example.com
```

Certbot changes the file to use HTTPS and renews the certificate by itself. Tarmac sends its own security headers, HSTS included, so don't add them in nginx.

If the server has a firewall, open ports 80 and 443.

## 5. Keep the background work running

Tarmac sends webhooks from a queue. Create `/etc/systemd/system/tarmac-worker@.service`:

```ini
[Unit]
Description=Tarmac queue worker %i
After=network.target mysql.service

[Service]
User=tarmac
WorkingDirectory=/srv/tarmac/app
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --timeout=60 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl enable --now tarmac-worker@1 tarmac-worker@2
```

A receiver that answers slowly holds up one worker for up to 10 seconds per webhook. Two workers keep the others moving. Start more on a busy board.

The scheduler removes old data, sends cards again and makes backups. Add its cron job:

```bash
echo '* * * * * tarmac cd /srv/tarmac/app && php artisan schedule:run >/dev/null 2>&1' | sudo tee /etc/cron.d/tarmac
```

## 6. Check it

Wait a minute for the scheduler, then:

```bash
sudo -iu tarmac
cd app
php artisan tarmac:doctor
```

It checks HTTPS, debug mode, the database, the queue, the scheduler, email, storage and backups, and says how to fix what is wrong. It can't see PHP's and nginx's upload limits, so attach a large image to a card to check those.

Also attach a small text file and download it again. `tarmac:doctor` doesn't check whether PHP blocks functions that attachments need. It runs from the command line, where PHP can have different settings from the website, so a clean result doesn't prove that attachments work. On RunCloud, [step 3](#runcloud) says which functions to allow.

Then open the site, sign in and set up two-factor login. [Connect your agents](../README.md#connect-your-agents) when it works.

After any change to `.env`, run this as `tarmac`, or nothing changes:

```bash
php artisan optimize && php artisan queue:restart
```

## Update Tarmac

As `tarmac`, in `~/app`:

```bash
git pull --ff-only && bin/deploy.sh
```

The site answers "503 Service Unavailable" for about a minute. If a step fails, the script says which one, and the site stays in maintenance mode. Fix the problem and run `bin/deploy.sh` again.

With backups on, run `php artisan tarmac:backup` before an update. To go back to an older version whose database was different, you need that backup.

## Back up

Backups are off until you say where they go:

| Setting | |
|---|---|
| `TARMAC_BACKUP_DISK` | `s3` for `backups/` in the bucket set with `AWS_*`, or `local` for `storage/app/private/backups` |
| `TARMAC_BACKUP_PASSWORD` | Encrypts each backup. `openssl rand -hex 32` makes a good one |
| `TARMAC_BACKUP_DAYS` | How long to keep each one. 14 by default |
| `TARMAC_BACKUP_EMAIL` | Who gets an email when a backup fails |

Tarmac then makes one every night at 02:00 UTC. Make the first one yourself, to see that it works:

```bash
php artisan optimize && php artisan queue:restart
php artisan tarmac:backup
```

- **What is in it:** the whole database, and the attachments when they are kept on this server. With `TARMAC_ATTACHMENT_DISK=s3` the attachments aren't in it. Turn on versioning for the bucket to protect those.
- **What isn't:** `.env`. Keep `APP_KEY` and `TARMAC_BACKUP_PASSWORD` in your password manager. You need both to use a backup, and nobody can recover them.
- **Where to put them:** `local` doesn't help when the server is lost, so copy those files somewhere else. Whoever can change the server can also delete backups in the bucket, unless you turn on versioning or object lock there.
- **How much space:** each backup is complete. Attachments of 5 GB, kept for 14 days, take up to 70 GB. The server needs free space for one more while it makes a backup.

A backup is an ordinary ZIP file with AES-256 encryption, so programs such as 7-Zip open it too. `tarmac:restore` also checks that nobody changed it. While Tarmac makes or restores a backup, the database is unencrypted in `storage/app/backup-temp` or `storage/app/restore-temp`. If that is interrupted, delete the folder.

## Restore a backup

A backup only goes into an empty database, so a mistake can't overwrite a board.

1. On a new server, follow steps 1 to 3, but stop before `key:generate`. In `.env`, put the **old** `APP_KEY` and `TARMAC_BACKUP_PASSWORD`, and the same `TARMAC_BACKUP_DISK`.

   On the same server, first stop everything that uses the database:

   ```bash
   sudo -u tarmac php /srv/tarmac/app/artisan down
   sudo systemctl stop 'tarmac-worker@*'
   ```

   Then make a second, empty database as in step 2, give the user `tarmac` access to it, and set `DB_DATABASE` to it. That keeps the old one until you know that the restore worked. With SQLite, rename `database/database.sqlite` and `touch` a new one instead.

2. As `tarmac`, in `~/app`:

   ```bash
   php artisan config:clear
   php artisan tarmac:restore
   ```

   This takes the newest backup from the disk. Check that the date it prints is the one you expect. To use another one, name the file: `php artisan tarmac:restore ~/2027-01-15-02-00-00.zip`.

3. Finish as after an update. On a new server, make the keys that sign chat apps in too:

   ```bash
   php artisan passport:keys   # only on a new server
   bin/deploy.sh
   ```

   Then start the workers again with `sudo systemctl start tarmac-worker@1 tarmac-worker@2`, or on a new server go on with step 4 of the installation.

4. Run `php artisan tarmac:doctor`, and sign in with the password and authenticator app you had when the backup was made.

On RunCloud, stop and start the Supervisor job instead of the workers, and use `/RunCloud/Packages/php84rc/bin/php` in place of `php`.

A restore brings back the board as it was, and also what you ended or replaced since then: tokens, chat apps, people, roles, passwords, two-factor logins and webhook secrets. End or replace those again, above all after a break-in. [When something leaks](security.md#when-something-leaks) says how. Webhooks that were waiting when the backup was made are sent again, with the same id.

Try a restore once before you need it.

## RunCloud

RunCloud sets up nginx, PHP and certificates, so its steps replace some of the above.

1. **Server:** choose MySQL 8, not MariaDB. Install Node as in step 1 if `node -v` says nothing. Create a system user, and a database with collation `utf8mb4_unicode_ci` with its own user.
2. **Web app:** make a custom web app with public path `/public` and PHP 8.4, on native nginx. Turn on Let's Encrypt and the redirect to HTTPS. Set `memory_limit` to 256M, and `upload_max_filesize`, `post_max_size` and `client_max_body_size` to 30M.
3. **`disable_functions`:** remove `ignore_user_abort`, `set_time_limit`, `tmpfile` and `fpassthru` from RunCloud's list. Pages fail without the first two. Attaching files fails without `tmpfile`, and opening or downloading them fails without `fpassthru`. Everything else on the list can stay.
4. **Git:** connect this repo, and use this deployment script. RunCloud only fetches new code, may not run the script with bash, and doesn't show its output, so this handles all three:

   ```bash
   bash -s <<'DEPLOY' >> storage/logs/deploy.log 2>&1
   git merge --ff-only origin/main && PHP=/RunCloud/Packages/php84rc/bin/php exec bin/deploy.sh </dev/null
   DEPLOY
   ```

5. **First deploy:** it gets the code and then stops, because there is no `APP_KEY` yet. Over SSH, as the system user, do step 3 from `cp .env.example .env` on. Use `/RunCloud/Packages/php84rc/bin/php` in place of `php`, also for Composer: `/RunCloud/Packages/php84rc/bin/php $(command -v composer) install --no-dev`, and `PHP=/RunCloud/Packages/php84rc/bin/php bin/deploy.sh`.
6. **Supervisor job:** 2 processes, as the system user, with autorestart: `/RunCloud/Packages/php84rc/bin/php /home/<user>/webapps/<app>/artisan queue:work --sleep=3 --tries=3 --timeout=60 --max-time=3600`.
7. **Cron job:** every minute, as the system user: `/RunCloud/Packages/php84rc/bin/php /home/<user>/webapps/<app>/artisan schedule:run`.
8. Go on with [step 6](#6-check-it).

## If something goes wrong

Start with `php artisan tarmac:doctor` and the newest file in `storage/logs/`.

| What you see | What to do |
|---|---|
| 503 on every page | A deployment didn't finish. Run `bin/deploy.sh` again and read what it says |
| Pages keep redirecting | A proxy handles HTTPS. Set `TARMAC_TRUSTED_PROXIES` to its IP addresses |
| 400 on every page | `APP_URL` isn't the address you opened |
| 413 when attaching a file | `client_max_body_size` or `post_max_size` is too low |
| Someone lost their password or phone | `php artisan tarmac:recover <email>` |
