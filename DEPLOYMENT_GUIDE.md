# WASLA deployment on Hostinger KVM 2

Target Ubuntu 24.04 with Nginx, PHP 8.3 FPM and CLI, MySQL 8.0, HTTPS, and a supervised database queue. Use a staging VPS or an isolated staging release to validate this guide before production. Deployment requires separate authorization.

## Provision the host

1. Set DNS records for the API and SPA. Restrict SSH to authorized operators, allow HTTP/HTTPS publicly, and keep MySQL bound to loopback. Verify SSH access before enabling or changing firewall rules.
2. Install Nginx, MySQL Server, Composer, and PHP 8.3 with FPM, MySQL, cURL, XML/DOM, mbstring, intl, bcmath, and ZIP. Confirm `php -v`, `php -m`, and `mysql --version`. Build the optional Laravel Vite assets in a build environment with a supported Node release using `npm ci --ignore-scripts` and `npm run build`.
3. Create an application database using `utf8mb4`, a local runtime account with schema-scoped DML access, and a separate migration account with the DDL permissions required by the release. Store credentials outside Git. Keep the existing `APP_KEY` when upgrading so encrypted data can still be read.
4. Use immutable release directories under `/var/www/wasla/releases` and the `/var/www/wasla/current` symlink. Link each release's `.env` and `storage` to protected files under `/var/www/wasla/shared`. The runtime account needs writes to shared storage, and the release process needs writes to `bootstrap/cache`. Keep the code read-only for FPM and workers after release preparation.

References for host packages and runtime extensions. [Ubuntu PHP setup](https://ubuntu.com/server/docs/how-to/web-services/install-php/) · [Laravel deployment](https://laravel.com/docs/13.x/deployment)

## Configure the application

Set site-specific values in the protected shared environment file. These are illustrative production settings.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.example.com
FRONTEND_URLS=https://app.example.com
SANCTUM_STATEFUL_DOMAINS=app.example.com,api.example.com
SESSION_DRIVER=database
SESSION_LIFETIME=60
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=.example.com
WASLA_SESSION_MAX_MINUTES=720
WASLA_ALLOW_NATIVE_TOKENS=false
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
CACHE_STORE=database
CACHE_LIMITER=database
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=180
MAIL_MAILER=smtp
WASLA_PRIVATE_DISK=local
WASLA_PHASE_2_ENABLED=true
WASLA_PURGE_RETIRED_UPLOADS=false
WASLA_SCHEDULE_UPLOAD_CLEANUP=true
```

Set the database name, user and credential, outbound SMTP settings, and sender address through the host's secret management process. For a same-origin SPA, use a host-only session cookie and point the frontend origin and Sanctum stateful domains at that host. Verify all fourteen features with `php artisan config:show features --no-interaction` after rebuilding the release config cache. Keep Phase 1-only or individual overrides explicit. Auth challenge delivery requires a working asynchronous queue and a real outbound mail transport.

## Prepare and activate the release

1. Back up MySQL, private files, and the shared environment using the host's approved backup process. Perform a restore drill on staging. Record the current release and the migration status.
2. Install the exact dependencies with `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`. Run `composer check-platform-reqs --no-dev`. If this release serves the Laravel Vite assets, copy in the built `public/build` directory.
3. Use HTTP-only ACME validation to obtain the initial certificate. Set up a webroot at `/var/www/letsencrypt`, enable the HTTP server block in [the Nginx template](docker/nginx.hostinger.conf), and obtain a certificate for the selected hostname with Certbot's webroot mode. Enable renewal and reload Nginx after successful renewal. Replace `api.example.com` and the certificate paths in the full template. Run `nginx -t` before reloading. Use the forwarded client IP only from explicitly trusted proxies and keep the Laravel rate limiter keyed on the resulting client address. [Certbot instructions](https://certbot.eff.org/instructions)
4. Install [the PHP upload settings](docker/php.wasla.ini) as an FPM configuration drop-in, validate with `php-fpm8.3 -t`, and reload FPM. The Nginx template gives the portfolio route space for its complete multipart payload. Adjust the instance's FPM worker count to fit measured memory and leave Nginx enough space for buffered uploads.
5. In staging, run `php artisan migrate:status --no-interaction` and review outstanding migrations. Rehearse the reviewed forward migration with `php artisan migrate --force --no-interaction` using the migration identity. After approval, repeat the forward migration during the production release window. Keep the new security columns and tables through a code rollback. Keep the maintenance gate up if rolling back the authentication deployment until the browser and API configuration are compatible.
6. With the runtime environment active, run `php artisan config:cache --no-interaction` and `php artisan route:cache --no-interaction`, then activate the release symlink.
7. Install [the systemd queue unit](docker/wasla-queue.service) as `/etc/systemd/system/wasla-queue.service`. Run `systemctl daemon-reload` and enable the unit. Restart it after release activation, and verify that the process is healthy and can send an OTP to a staging test mailbox. The 120-second worker timeout sits below the 180-second database retry interval. [Laravel queue worker deployment](https://laravel.com/docs/13.x/queues#queue-workers-and-deployment)
8. Set one scheduler entry under the app runtime user. Run `php artisan schedule:list --no-interaction` to confirm the jobs.

```cron
* * * * * cd /var/www/wasla/current && /usr/bin/php artisan schedule:run --no-interaction
```

## Validate and operate

- Run the staging browser checks in [API_SECURITY.md](API_SECURITY.md). The SPA release must switch to credentialed requests, clear legacy browser tokens, and send the registration password at OTP verification.
- Check `GET /up`, `GET /api/health`, HTTPS redirection and renewal, role-based access, queue delivery, and uploads near the configured request and storage limits.
- Run `php artisan wasla:purge-retired-uploads --no-interaction` to report eligible file counts without applying retention. Verify the backup and retention obligations before enabling company file retirement. To enable it, set `WASLA_PURGE_RETIRED_UPLOADS=true`, rebuild config cache, and let the daily schedule apply the policy. Historical company rows without an eligibility date remain held. Profile cleanup retries run independently of company retention.
- Run the cleanup schedule only where the service can access the same private upload storage as the web process. The Render blueprint disables this task on its separate cron service because the web disk is mounted only on the web service. Run any approved retry or retirement from the service that owns the disk, or give the scheduler access to the shared private storage before enabling it.
- Monitor queue lag and failures, authentication `429` rates, storage growth, and the scheduled retention results. Use the rollback plan and the pre-release backups if the release fails. Preserve audit metadata and coordinate any database restoration with the database owner.
