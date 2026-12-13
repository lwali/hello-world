# Putting Ghala on a server

This folder holds what a server needs besides the code: the web server's site, PHP's settings, the message sender's supervisor, the cron lines, the nightly backup and the update script. The steps below set up one copy. Do them twice for two copies (a **test** copy and the **live** copy), each with its own folder, database, site name and `.env`.

The files assume a Linux server of the usual kind (Ubuntu 24.04, Nginx, PHP-FPM 8.4, PostgreSQL 16, Redis, Supervisor) with the code in `/var/www/ghala`. Shared hosting without command-line access will not do: Ghala needs a process that keeps running (the message sender), cron, and PostgreSQL. Where the server differs (another PHP version, another folder), change the paths in the files; nothing in the application depends on them.

What `docs/go-live.md` lists is checked by the application itself: sign in as a platform admin and open **Server check**, or run `php artisan go-live:check` on the server. Every line should say "Ready" on the live copy.

## 1. Programs

```sh
sudo apt update
sudo apt install nginx postgresql redis-server supervisor certbot python3-certbot-nginx git unzip \
     php8.4-fpm php8.4-cli php8.4-pgsql php8.4-mbstring php8.4-xml php8.4-zip php8.4-curl php8.4-intl php8.4-bcmath php8.4-redis
# Composer and Node.js 22 from their own sites (getcomposer.org, nodejs.org)
```

## 2. The code

```sh
sudo mkdir -p /var/www/ghala && sudo chown $USER:www-data /var/www/ghala
git clone <the repository's address> /var/www/ghala
cd /var/www/ghala
composer install --no-dev --optimize-autoloader
npm ci && npm run build
sudo chown -R www-data: storage bootstrap/cache
chmod +x deploy/*.sh
```

## 3. The database

```sh
# the database and its four logins; choose a strong password
sudo -u postgres psql -v pw='<a strong password>' -v db=ghala -f database/setup/logins.sql
```

Each of the four logins (`ghala_owner`, `ghala_staff`, `ghala_member`, `ghala_worker`) should then get its own password: `sudo -u postgres psql -c "ALTER ROLE ghala_staff PASSWORD '...'"` and so on. PostgreSQL should listen on the server itself only (its default).

## 4. `.env`

```sh
cp .env.example .env
php artisan key:generate
```

Then set the lines of `deploy/env.live.example`: the site's `https` address, `APP_ENV=production`, `APP_DEBUG=false`, the four database passwords, the SMS provider and the mail service. On the **test** copy keep `MESSAGING_SMS_ONLY_TO` filled with the only phones that may get a real SMS.

```sh
sudo -u www-data php artisan migrate --force      # installs the numbered SQL parts
sudo -u www-data php artisan optimize
```

Never run `db:seed` or `schema:rebuild` on the live copy: they are for demo data. On the test copy `php artisan db:seed` gives the demo churches and users.

## 5. HTTPS and the upload limit

```sh
sudo cp deploy/nginx-ghala.conf /etc/nginx/sites-available/ghala      # put the site's real name in it first
sudo ln -s /etc/nginx/sites-available/ghala /etc/nginx/sites-enabled/ghala
sudo certbot --nginx -d ghala.example.org                             # the certificate; it renews by itself
sudo cp deploy/php-ghala.ini /etc/php/8.4/fpm/conf.d/90-ghala.ini     # 12M per file, 64M per request
sudo nginx -t && sudo systemctl reload nginx && sudo systemctl restart php8.4-fpm
```

The site's name must already point at the server (a DNS record) before Certbot can give it a certificate.

## 6. The message sender, the scheduler and the backup

```sh
sudo cp deploy/supervisor-ghala.conf /etc/supervisor/conf.d/ghala.conf
sudo supervisorctl reread && sudo supervisorctl update
sudo cp deploy/cron-ghala /etc/cron.d/ghala && sudo chmod 644 /etc/cron.d/ghala
sudo deploy/backup.sh                                                  # the first backup, to see it work
```

The backup keeps 14 nights in `/var/backups/ghala`. **A backup that stays on the same server is lost with the server**: set `OFFSITE_CMD` in the cron line to copy each night's two files somewhere else (another server, or object storage with `rclone`). Bring a backup back on a spare database once before going live, to know that it works; the commands are at the top of `deploy/backup.sh`.

## 7. The first platform admin

A new server has no users. The first platform admin is made from the command line, and sets their own password through a link:

```sh
sudo -u www-data php artisan platform:admin lwali --name="Full Name" --email=you@example.org
sudo -u www-data php artisan users:invite lwali
```

Sign in, open **Server check**, and put right whatever is not "Ready". Then: **Service packages** (the packages and their prices), **Invoices to churches** > Billing settings (who invoices are from, how a church pays), and **Churches and subscriptions** to add the first church.

## 8. Updating

```sh
cd /var/www/ghala && deploy/update.sh
```

It takes a backup, brings the code up to the main line, installs any new database part behind the maintenance page, restarts PHP and the message sender, and ends with the server check.
