# M-Pesa and SMS on the live site

Do this on your **final** website address, not on a test address. Never send keys to anyone; type them only where shown.

## 1. SMS (needed before anyone can sign in)

1. At Onfon Media: open an SMS account for Bingwa Pap, add credit and get a sender ID approved. Onfon gives you a client ID and an API key. Some accounts also get an access key; if yours has none, leave that field empty.
2. On a new site, the installer asks for them. Later, change them in the control room, under **SMS**.
3. The installer sends a real code to your phone and goes on only when you type it. So you know that the first sign-in will work. In the control room, **SMS** shows the credit left and every message.
4. On the same page, choose who sends customer receipts. The start setting is **Sent from this account (we pay)**: every delivered bundle costs one SMS, so include that in the token price. The other choices are the agent's phone, or no receipts.

**The pages never say that texts go through Onfon Media.** Agents and staff read only "SMS account" and "SMS service". An agent who wants their own sender ID asks your team, so you open the Onfon account for them or tell them where to get one.

**An agent can use their own SMS account.** In the agent portal, under **SMS**, they enter their own client ID, API key and sender ID. From then on their customers' receipts show the shop's own sender ID and use the shop's credit, not yours. Sign-in codes and notices to agents always come from your account. If the agent disconnects, your setting counts again.

Their keys are in the database, encrypted with `APP_KEY`, like the M-Pesa keys. If a shop's account runs out of credit, its receipts stop and the agent sees why. Bundles still go out.

## 2. Agents buy tokens by M-Pesa prompt

1. At developer.safaricom.co.ke, take an app live for your company Paybill or Till with **M-Pesa Express**. You get a consumer key, a consumer secret and a passkey.
2. Sign in as admin on the live site and open **M-Pesa**. Enter the number and the three keys, then press **Test and save**. The key and secret are checked with Safaricom first. (`php artisan bingwa:mpesa-setup` does the same from the server.)
3. On the same page, send yourself the **KES 1** prompt. Only this proves the passkey.
4. In **Tokens**, under **Price list**, add 1 token for KES 1, buy it as an agent, and check that the token appears. Then remove that line.

## 3. Customers buy on a shop's page

Each agent connects their **own** Paybill or Till, so the money goes straight to the agent.

1. The agent needs their own live Daraja app with **M-Pesa Express** for that number.
2. In the agent portal, open **M-Pesa**, enter the consumer key, consumer secret and passkey, and press **Test and save**. A Till also needs its store number.
3. Send the **KES 1** prompt.
4. The shop's page now shows **Buy now**. It closes by itself when selling is off, the phone has been silent for ten minutes, or there are not enough tokens.

Know this first:

- With a Paybill, a customer can buy for another number. With a Till, the bundle always goes to the number that pays.
- The same payment can also be reported by the agent's phone and by the Paybill. They carry the same M-Pesa code, so only one order is made. **Check this with the first real purchase of the first shop:** one payment, one order.
- If the agent changes the Paybill or Till number, prompts stop until the keys of the new number are entered.
- Shop keys are in the database, encrypted with `APP_KEY`. If `APP_KEY` is lost, every agent must enter the keys again.

## 4. Customer payments straight from Safaricom

Each shop with a **Paybill** connects its own number, once:

1. The shop's live Daraja app needs **M-Pesa C2B** for that Paybill.
2. Sign in as the agent, open **M-Pesa** and save the consumer key and secret. Then press **Connect my Paybill**.
3. Pay a small amount from another phone, with a number to serve as the account number. It must appear under **Orders** in a few seconds.

Know this first:

- **Safaricom accepts the address only once.** To move to another domain, or if another system already receives this Paybill's payments, delete the old address in the Daraja portal (Self Services, URL Management). That needs two people with manager rights on the Paybill, or an email to apisupport@safaricom.co.ke. The other system then stops getting payments.
- **Never change `APP_KEY` in `.env`.** The address is made from it, so every shop's payments would stop arriving.
- **Tills cannot use this.** Safaricom hides part of the customer's number, and a Till has no account number.
- Safaricom does not tell us about reversals this way. Check your statement for them.
- If orders wait with "We could not prove that Safaricom sent this payment", the message came from an address we do not know. Ask Safaricom for their current addresses and put them in `MPESA_IPS` in `.env`, then run `php artisan optimize`.
