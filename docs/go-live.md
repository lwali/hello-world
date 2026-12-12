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

## The member app (docs/member-app.md)

- [ ] **HTTPS on the live and test sites.** A phone installs the member app and runs its service worker only over HTTPS.
- [ ] PHP on the server: `upload_max_filesize = 12M` and `post_max_size = 64M` or more, so that a PDF or several photos can be sent in the chat. (The development PC has 2M, enough for photos, which the phone makes smaller first.)
- [ ] Include `storage/app/private/chat` (the chat's photos and PDFs) in the backups, or point the `chat` disk at object storage.
- [ ] `php artisan notifications:work` must be running: it also sends any sign-up or password code the app could not send at once.
- [ ] Give each church its address to join: `https://<site>/m/join/<church code>` (shown on the Member app sign-ups screen).

## Server

- [ ] The scheduler: `php artisan schedule:run` every minute (the daily fiscal year job).
- [ ] Hosting, the test and live copies, and backups: waiting for the choice of hosting.
