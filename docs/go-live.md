# Before going live: the checklist in the repository

The go-live plan itself (dates, who does what at Mikocheni) is kept outside the repository. This page lists the things about the code and the server that must be done before a live church works in Ghala, so that none is forgotten. Add a line when a piece of work leaves something for go-live.

## SMS (Eski SMS)

- [ ] **Make a new Eski API key and put it in the live server's `.env`** (`ESKI_API_TOKEN`), then revoke the old one in Eski's dashboard under "API Keys". The key used during the build appeared in a working log on the development PC on 11 December 2026. Lwali asked to be reminded of this at go-live.
- [ ] Set `MESSAGING_SMS_PROVIDER=eski` and `ESKI_SENDER_ID` (a sender name Eski has approved) on the live server.
- [ ] Leave `MESSAGING_SMS_ONLY_TO` **empty** on the live server. On the test copy, list the only phones that may get a real SMS.
- [ ] Keep `php artisan notifications:work` running on the server (a supervised process). It sends receipt messages, sign-up codes and SMS to many people, and reads the delivery reports.
- [ ] Never call Eski's `/me` address from the server or a script: its answer contains the API key.
- [ ] Give each live church its SMS subscription and SMS units (platform admin, Churches and subscriptions), and answer its sender name request.
- [ ] Send one test SMS from the live server: `php artisan sms:test <your phone>`.

## WhatsApp (docs/whatsapp.md)

WhatsApp works on the stand-in until these are done: people can choose it and messages are written, but none reaches a phone.

- [ ] A verified Meta Business account, a sending number that is not on ordinary WhatsApp, a Meta app with the WhatsApp product and a permanent access token (the steps are in docs/whatsapp.md).
- [ ] `MESSAGING_WHATSAPP_PROVIDER=meta`, `WHATSAPP_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_APP_SECRET` and `WHATSAPP_VERIFY_TOKEN` in the live server's `.env`; `MESSAGING_WHATSAPP_ONLY_TO` empty on the live server and filled on the test copy.
- [ ] The webhook in the Meta app: `https://<site>/webhooks/whatsapp`, field "messages".
- [ ] Each wording of the **WhatsApp wordings** screen registered in WhatsApp Manager (category Utility) and marked Approved on the screen once WhatsApp says yes.
- [ ] The price of the WhatsApp service and of a WhatsApp unit, set against Meta's current rate card; each live church that wants WhatsApp given the service and its first WhatsApp units.
- [ ] Send one test message from the live server: `php artisan whatsapp:test <your phone>`.

## The member app (docs/member-app.md)

- [ ] **HTTPS on the live and test sites.** A phone installs the member app and runs its service worker only over HTTPS.
- [ ] PHP on the server: `upload_max_filesize = 12M` and `post_max_size = 64M` or more, so that a PDF or several photos can be sent in the chat. (The development PC has 2M, enough for photos, which the phone makes smaller first.)
- [ ] Include `storage/app/private/chat` (the chat's photos and PDFs) in the backups, or point the `chat` disk at object storage.
- [ ] `php artisan notifications:work` must be running: it also sends any sign-up or password code the app could not send at once.
- [ ] Give each church its address to join: `https://<site>/m/join/<church code>` (shown on the Member app sign-ups screen).

## Server

How to set a server up, step by step, is in [deploy/README.md](../deploy/README.md), with the files it needs beside it. The application checks the list below itself: a platform admin opens **Server check**, or `php artisan go-live:check` is run on the server. Every line should say "Ready" on the live copy.

- [ ] Hosting chosen, and two copies set up: a test copy and the live copy, each with its own database and `.env`.
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` with `https://`, `SESSION_SECURE_COOKIE=true`.
- [ ] HTTPS: `deploy/nginx-ghala.conf` and a certificate from Certbot.
- [ ] The upload limit: `deploy/php-ghala.ini` (12M a file, 64M a request) and `client_max_body_size 64m` in Nginx.
- [ ] The scheduler: `php artisan schedule:run` every minute (`deploy/cron-ghala`). It runs the daily fiscal year job and the renewal invoices.
- [ ] The message sender under Supervisor (`deploy/supervisor-ghala.conf`).
- [ ] A real mail service in the `MAIL_` lines: invitations and password links go by email.
- [ ] The nightly backup (`deploy/backup.sh`), copied off the server (`OFFSITE_CMD`), and one backup brought back on a spare database to prove it works.
- [ ] A strong, different password for each of the four database logins.
- [ ] The first platform admin: `php artisan platform:admin <username> --name="..."`, then `php artisan users:invite <username>`. No demo data on the live copy (`db:seed` and `schema:rebuild` are never run there).

## Billing (platform admin, before the first invoice)

- [ ] **Service packages**: the real packages and prices (platform by the month or year; SMS). The figures used during the build were made up.
- [ ] **Invoices to churches > Billing settings**: who invoices are from (name, address, TIN), how a church pays (bank account, mobile money number), and the package a church is invoiced for when its free first 30 days end.
- [ ] Each live church: its subscription under **Churches and subscriptions**, or its first invoice.
- [ ] A payment gateway is not connected: a church pays by bank or mobile money and a platform admin records the payment on the invoice. A gateway can be added once a merchant account exists.
