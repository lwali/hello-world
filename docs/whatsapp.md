# WhatsApp messages

Receipt messages can go out on WhatsApp beside SMS and email. This page says how it works, what the platform must set up with Meta before a real message reaches a phone, and what is not built.

## How it works

- **A person chooses.** On a person's page (Receipt messages) the office ticks SMS, WhatsApp or email, and a member does the same for themselves in the member app (More, My receipt messages). The choice covers the receipt and the notice that a receipt was cancelled. Ticking WhatsApp is the person's agreement to be written to there, which WhatsApp requires. Someone told about another person's giving (a parent, a guardian) is told by SMS or WhatsApp, chosen when they are linked.
- **The church needs the WhatsApp service.** It is a service a church subscribes to, like SMS (Churches and subscriptions, or an invoice line). Without it WhatsApp cannot be ticked, and a message for someone who chose it earlier is cancelled with the reason shown on the receipt.
- **The wording is the platform's.** WhatsApp lets a business start a message only with a wording it approved beforehand, registered in the account of the sending number. All churches send from the platform's one number, so the wordings are kept by the platform admin under **WhatsApp wordings**, in English and Swahili. The church's name is in every wording. A church's own SMS wording does not apply to WhatsApp.
- **WhatsApp units, apart from SMS.** WhatsApp and SMS are priced differently, so each has its own units and its own balance; one is never used for the other. Each WhatsApp message that goes out uses one WhatsApp unit. The platform admin adds a church's WhatsApp units on the church's page (Churches and subscriptions) or sells them on an invoice (a WhatsApp units line, added when the invoice is paid in full). The church sees the balance under Subscription and invoices, and a banner when it runs low: at the platform's figure (100 units), or at the church's own figure, which its Administrator sets under Church settings ("Warn when WhatsApp units fall to"). As with SMS, running out does not stop messages; the balance goes below zero until the church tops up.
- **Delivery.** Meta tells the platform when a message reached the phone or could not be delivered, and the receipt's page shows it, with Meta's reason when it failed.
- **Until the platform is connected to Meta**, WhatsApp runs on the stand-in: churches can be subscribed, people can choose WhatsApp, and each message is written and shown on its receipt and in `storage/logs/messages.log`, but none reaches a phone.

## Setting up the real sender (once, by the platform)

1. **A Meta Business account**, verified by Meta as a business (Meta asks for registration documents).
2. **A phone number for sending.** It must not be in use on the ordinary WhatsApp or WhatsApp Business apps. Its display name (for example "Ghala") is approved by Meta.
3. **A Meta app with the WhatsApp product** (developers.facebook.com), linked to the business account. Add the number to it. Note the **phone number id** (an id, not the number) and the app's **app secret**.
4. **A permanent access token**: in Business settings make a system user, give it the app and the WhatsApp account with `whatsapp_business_messaging` and `whatsapp_business_management`, and generate a token that does not expire.
5. **Put these in the server's `.env`** and restart the message sender:

   ```
   MESSAGING_WHATSAPP_PROVIDER=meta
   WHATSAPP_TOKEN=          # the permanent access token
   WHATSAPP_PHONE_NUMBER_ID=
   WHATSAPP_APP_SECRET=
   WHATSAPP_VERIFY_TOKEN=   # any long word of our own
   ```

   On a test copy also set `MESSAGING_WHATSAPP_ONLY_TO` to the only phones that may get a real WhatsApp message (when the line is absent, the SMS list `MESSAGING_SMS_ONLY_TO` holds for WhatsApp too). Leave it empty on the live server.
6. **Check the connection**: `php artisan whatsapp:test 2557XXXXXXXX` sends Meta's own `hello_world` wording, which every new account has.
7. **Delivery reports (the webhook).** In the Meta app, WhatsApp > Configuration, set the callback URL to `https://<site>/webhooks/whatsapp` and the verify token to the `WHATSAPP_VERIFY_TOKEN` word, then subscribe to the field **messages**. The address is also shown on the WhatsApp wordings screen. The site must be reachable from the internet over HTTPS, so this step is for the hosted copies, not the development PC.
8. **Register the wordings.** In WhatsApp Manager > Message templates, create each wording of the WhatsApp wordings screen: category **Utility**, the registered name and language shown there, and the body exactly as shown under "As registered with WhatsApp" (with `{{1}}`, `{{2}}` ...). Give the example values the screen lists. One name holds both languages. When WhatsApp has approved a wording, mark it **Approved** on the screen; only then is it used. If WhatsApp refuses one, record why, change the text and send it again.
9. **Price it.** Meta charges the platform for each delivered message, by the recipient's country and the kind of message; receipt messages are "utility". In late 2026 the figure for Tanzania ("Rest of Africa") was about 0.004 US dollars a utility message. Read the current figure from Meta's rate card before setting the price of a WhatsApp unit.

## What is not built (to consider for a future version)

Lwali's decision on 13 December 2026: fine for now, to be considered for a future version of the platform.

- **A WhatsApp message to many people.** WhatsApp allows no free text from a business, so every such message would need its own approved wording. SMS to many people stays the way to tell everyone something.
- **Reading what people write back** to the number. Replies are not shown anywhere; put the church office's contact in the number's WhatsApp profile.
- **A number per church.** Every church sends from the platform's number.
- **Falling back to SMS** when a WhatsApp message cannot be delivered. The receipt's page shows the failure and the office can resend to another number.

## For developers

| What | Where |
|---|---|
| The database's side | `database/sql/041_whatsapp_messages.sql` (wordings, the choice, units, delivery) |
| The sender | `app/Messaging/Providers/WhatsAppCloudProvider.php` (`meta` in `config/messaging.php`; keys in `config/services.php`) |
| Meta's reports | `app/Http/Controllers/WhatsAppWebhook.php`, `GET` and `POST /webhooks/whatsapp` |
| Screens | `app/Livewire/Platform/WhatsApp.php`, the Receipt messages card of `People/Show`, My receipt messages in `Member/Me` |
| Tests | `tests/Feature/Phase8WhatsAppTest.php` (Meta is never reached) |
