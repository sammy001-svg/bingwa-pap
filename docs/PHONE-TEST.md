# Testing Pap Seller on a phone

The **practice** app uses an invented menu. It never dials Safaricom, never spends airtime and never texts anyone; receipts only show in the app.

1. On the phone, turn on **Developer options**, then **USB debugging**. Connect it to this computer and tap **Allow**.
2. Start the Bingwa Pap site, then double-click `INSTALL-PRACTICE-APP.bat`.
3. The menu steps for "1GB, 1 hour" are already set on this computer. (Control room, **Bundles**: `Sell data`, `1GB 1 hour`, `{phone}`, `Confirm`.)
4. In the agent portal (0700 555 107), open **Phones** and get a pairing code.
5. In the app, enter `http://127.0.0.1:8000` and the code. Tap the button beside each of the "things to fix", then tap **Start selling**. The ring turns green while the app waits for payments.
6. In the agent portal, check that the switch at the top says **Selling**.
7. Three practice orders are already waiting. The first one (ending 678) acts out a line with no airtime: selling pauses and the phone makes an alert. Switch selling on again, twice, and the others follow. Open **Orders** in the portal to see the answers.

The last digit of the customer's number decides what the invented menu says:

| Number ends in | Expected result in the portal |
|---|---|
| 1 | Delivered |
| 8 | No airtime. Selling pauses. Switch it on: the order is tried once more, then goes to **Failed** and selling pauses again |
| 9 | Check first |

For more orders: **Shop settings**, **Practice sale**, KES 20, any of those numbers, and "Use my real phone".

## Does it keep selling on its own?

With **Start selling** on in the app and **Selling** on in the portal:

1. Remove the PIN, pattern or password from the phone. A swipe screen is fine. Android hides the menu behind a locked screen, so no app can sell through it.
2. Close the app by swiping it away, and let the screen go dark. Make a practice sale in the portal. It must be delivered within a minute.
3. Restart the phone and do not open the app. Make another sale. It must be delivered.
4. Switch the Wi-Fi off for two minutes, make a sale, and switch it on again. It must be delivered.
5. Put a PIN on the phone and lock it. Within two minutes the portal must say **Locked**. Then remove the PIN.

## What to send us from real payments

Pay KES 10 to your own Paybill or Till and look at the M-Pesa SMS on the phone with the Bingwa line.

- If no SMS arrives on that phone, automatic selling cannot start from it yet.
- **Till:** the bundle goes to the number that pays, so the SMS must show the full number. If it shows something like 0712***678, each order waits for the agent to type the number. A Paybill avoids this, because the customer types the number to serve as the account number.
- Copy the wording to us with the name and number changed.

## Before the real app dials *180#

- The real menu steps must be entered from screenshots, and the success and failure wording checked against the app.
- The real app must be signed with a private key that you keep. Losing it means the app can never be updated.
- The website must be online with https.
