# Bingwa Pap: Project Plan

Updated 29 December 2026. This version replaces the airtime-API plan: we sell through Safaricom USSD from the agent's own phone.

## 1. What we are building

Bingwa Pap turns an agent's Paybill or Till into an automatic bundle shop.

1. The customer pays the exact price on the agent's poster. With a Paybill, the account number is the phone number to serve.
2. M-Pesa sends the agent's phone its usual SMS.
3. The Pap Seller app passes that SMS to our server, which matches the amount to one bundle.
4. The app dials `*180#` on the agent's Bingwa Sokoni line and follows the menu.
5. The customer gets the bundle and an SMS receipt.

Customers pay the agent directly, so Bingwa Pap never holds sales money.

## 2. Compared with Bingwa Link

| Same flow | Where we do better |
|---|---|
| Reads the M-Pesa SMS | SMS reading rules live on the server, so a change of wording is fixed once for every phone |
| Exact amount picks the bundle | Data, talk minutes and SMS in one price list, where two bundles can never share a price |
| Dials `*180#` through an Android accessibility service | Menu steps live on the server and can be corrected without an app update |
| Retries when the network is busy | An unclear result is never resent automatically, so nobody is served twice by accident |
| Home page with menu, features, downloads, questions and a PDF guide | The same parts in our own words and design. The admin sets the WhatsApp and call numbers under Website |
| Web portal for the agent | Each shop also gets a public poster page, and staff have a control room with an audit log |

We use our own name, logo, wording and code.

## 3. Order states

| State | Meaning |
|---|---|
| Queued | Waiting for the phone |
| Sending | The phone is dialling |
| Delivered | Safaricom confirmed it |
| Failed | Refused, or the network stayed busy after 5 tries |
| Check first | The phone could not tell; the agent must check before resending |
| Choose offer | The amount or number was unclear |
| Refunded, Cancelled | Money returned by the agent, or payment reversed by M-Pesa |

## 4. Technology

| Part | Choice |
|---|---|
| Website, portal and phone API | Laravel 13, PHP 8.4, on cPanel |
| Database | MySQL |
| Pages | Blade with plain CSS and JavaScript, no build step |
| Android apps | Kotlin |

**Colours:** Forest `#0B3B2A`, Brand green `#088045`, Bright green `#12B76A`, Mango `#FFB800`, Coral `#FF5A3C`, Mist `#F4FAF6`. The P-shaped timer logo stays.

## 5. Stages

| Stage | Work | Status |
|---|---|---|
| 1 | Brand and designs | Done. Green brand. The admin and agent portals are dark by default, with a light switch beside the profile menu |
| 2 | Accounts, roles, sign-in codes, audit log | Done on this computer |
| 3 | Offers, payments, orders, phone pairing, agent portal, poster | Done on this computer, tested with practice payments |
| 4 | **Pap Seller Android app**: read SMS, dial `*180#`, send receipt, health check | Built and tested. The practice version pairs and starts on a real phone; no real sale has been dialled yet. See `docs/PHONE-TEST.md` |
| 5 | Supervised test on a real Bingwa line with small real payments | Needs stage 4 |
| 6 | Pap Relay app, for a Paybill phone that is not the selling phone | |
| 7 | Agent billing: a set number of tokens per delivered order, taken from a daily stock we generate, bought by M-Pesa prompt and added automatically, or paid by hand and approved by our team. Shops connect their own M-Pesa too, so customers can buy on the shop page with a prompt | Done on this computer with sample prices; real prices and Safaricom Daraja keys needed |
| 8 | cPanel staging, SMS for sign-in codes, backups, security review | Prepared and rehearsed on this computer: upload file, installer in the browser, SMS connection, nightly backups, `bingwa:check`. Codes go through Onfon Media SMS, and a shop can connect its own Onfon account for receipts. Needs cPanel and an Onfon account. See `docs/CPANEL.md` |
| 9 | Pilot with a few agents, then launch | |

## 6. Needed from the owner

1. The Paybill number, and whether its payment SMS reach the phone with the Bingwa line.
2. One or two real payment SMS from that Paybill, with names and numbers changed.
3. Every `*180#` screen, in order, for one data bundle, one talk minutes bundle and one SMS bundle, including the success and failure messages.
4. The list of data, talk minutes and SMS bundles to sell. Each shop sets its own prices.

## 7. Risks

| Risk | Answer |
|---|---|
| Safaricom may not allow automated `*180#` selling. We found no official published terms | Ask Safaricom before launch. A blocked line would stop all sales on it |
| The SMS wording or menu may differ from what we assumed | Test with the real samples in section 6 before any real sale |
| Google Play restricts SMS access | Offer the app from our own website, as the reference does, and check Google's rules for apps installed that way |
| Android battery saving can stop the app | The app starts itself again after a restart or if Android ends it, a "things to fix" list, one text to the agent when no phone can sell, and an offline warning in the portal |
| Customer names and numbers are personal data | Take advice on Kenyan data protection registration before launch |
| "Bingwa" is tied to Safaricom's Bingwa Sokoni | Trademark search before printing or registering |

Reference: https://bingwalink.com/, its portal sign-in page, PDF guide and the permission lists of its two apps. The apps were not run.
