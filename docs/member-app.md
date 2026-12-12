# The member app

The member app is where a church member looks after their own giving: they see their receipts and their statement, tell the treasury office what they gave by mobile money or through the bank, chat with the office and send a photo of a slip, and make a pledge. It is built in Phase 7.

## What it is today, and how it becomes an installed app later

Today it is a **PWA** (a web app a phone can install), and nothing else. A member opens `https://<the site>/m` in the phone's browser and can put it on the home screen; it then opens like any other app, full screen, with its own icon.

It was built so that an installed app (from the Play Store or App Store) can follow without redoing the work:

| Piece | Where | What a later app does with it |
|---|---|---|
| Everything a member may see or do | The database: the `v_my_*` views and the member functions of parts 9, 10, 11, 13, 14 and 37, reached through the database role `member_app` only | Nothing changes. A native app's API calls the same views and functions |
| The pages | Routes under `/m` (`routes/member.php`), screens in `app/Livewire/Member`, pages in `resources/views/livewire/member`, their own layouts (`layouts/member*.blade.php`) | A wrapped app (Trusted Web Activity on Android, or a Capacitor shell on Android and iPhone) opens `/m` as it is. A fully native app replaces only this layer |
| Installing and "no connection" | `/m/manifest.webmanifest`, `/m/sw.js` (scope `/m/`), `/m/offline`, the icons in `public/member` | A wrapped app keeps them; a native app does not need them |
| Sign-in | The sign-in service shared with the staff app (`App\Auth\SignIn`) and a session | A native app would get a token from the same service |

The member app is kept apart from the staff screens on purpose: its own routes, its own layouts, and its own database connection (`member` in `config/database.php`). A member who is also a treasurer has no treasurer powers in it, because the `member_app` role can read only the member's own records.

## What a member can do

| Screen | Address | The database's part |
|---|---|---|
| Join | `/m/join` or `/m/join/<church code>` | `signup_churches`, `request_member_signup`, `verify_member_signup` (a code by SMS; the platform pays for it) |
| Sign in, forgotten password | `/m/login`, `/m/forgot` | the sign-in service; `request_member_password_reset`, `reset_member_password` |
| Home | `/m/home` | `member_frame`, `my_statement`, `v_my_receipts`, `v_my_pledges` |
| Give | `/m/give` | `v_my_giving_categories`, `submit_my_collection`, `cancel_my_collection`, `v_my_collections` |
| My giving (statement, receipts, PDF) | `/m/giving` | `my_statement` |
| Pledges | `/m/pledges` | `v_my_campaigns`, `make_my_pledge`, `change_my_pledge` |
| Chat | `/m/chat` | `v_my_messages`, `send_my_message`, `mark_my_conversation_read` |
| More (own details, language, password, install) | `/m/me` | `v_my_profile`, `v_my_groups`, `update_my_contact` |

The staff side is three screens in the staff app: **Gifts sent by members** (`/member-gifts`, needs `receipts.create`), **Chat with members** (`/member-chat`, needs `members.chat`) and **Member app sign-ups** (`/member-signups`, needs `members.portal`). Pledges made in the app are confirmed on the Pledges screen, as before. On the teller's desk, "Record a receipt from this" on a chat message issues a receipt that the database announces in the member's chat.

## Choices that can be changed

- **A member's own contact details.** A member may change the name they are called by, their email, their other phone, their address and whether they want a paper receipt. They may not change their mobile number (it is how they sign in and where their codes and receipts go), their names, their date of birth or their membership; the office does. The office sees each change as a line in the member's chat, and the audit log keeps the old and new values. A church turns this off under Church settings (`member_portal.edit_contact`).
- **Signing up alone.** On by default; a church turns it off under Church settings (`member_portal.self_signup`), and then only the office links members.
- **A message to the phone when the office replies.** Not built. The app shows the number of unread messages on the Chat tab and on the home screen, and a gift that is verified still sends the usual receipt SMS. Two ways to add it later: a push message from the PWA (free, but on an iPhone it works only once the app is on the home screen, and a later native app would use the phone maker's push service instead), or an SMS for each reply (paid from the church's SMS units).
- **What is kept on the phone.** Only the app's own files and the "no connection" page. No page with a member's giving is kept, because phones are shared and lent; without a connection the member sees the "no connection" page.

## Photos and PDFs in the chat

A file is kept on the `chat` disk (`config/filesystems.php`), today a private folder on the server (`storage/app/private/chat/<church id>/...`). It is shown only through a route that asks the database first: a member sees the files of their own conversation, and staff need `members.chat` in that church. To move the files to object storage, change the `chat` disk; the keys already start with the church's id.

The phone makes a large photo smaller before sending it (longest side 1600 px), so a slip photo is about 200 KB. A message takes up to 5 files of 10 MB each: JPEG, PNG, WebP, HEIC or PDF.

## What the server needs

See `docs/go-live.md`: HTTPS (a phone installs a PWA and runs its service worker only over HTTPS), PHP's upload limits, the `chat` folder in the backups, and the message sender running so that codes go out.
