# The real Pap Seller app

## Make it (once, and again for each update)

1. Double-click `MAKE-REAL-APP.bat`.
2. Press Enter to use `https://bingwapap.co.ke`. The address is built into the app, so it must be the final one.
3. The first time, choose a signing password and type it twice. For an update, type the same password. The app takes about 2 minutes to make.
4. Put it on the website:
   - The site is live already: in cPanel's File Manager, upload `builds\bingwa-pap-app.zip` to the site's folder, where you extracted the website. Right-click it and choose **Extract**. It puts the app in `public/files` by itself.
   - Not yet: run `MAKE-WEBSITE-UPLOAD.bat` and follow [CPANEL.md](CPANEL.md). The app goes along in the zip.
5. Open `https://bingwapap.co.ke/app` on the selling phone and follow the steps there.

## Keep the signing key safe

The key is in `Documents\Bingwa Pap signing key`, outside this project, so it is never in the website upload or the project backup.

- Copy that folder to a USB stick that you keep locked away.
- Write the password down and keep it in a different place.
- Never send either to anyone. Whoever has both can make a false update.
- If you lose either one, agents must remove the app, install the new one and pair again.

## If Google blocks the app

Google Play Protect may block Pap Seller on some phones. In some countries it blocks apps from a website that read SMS or use the menu helper (Accessibility), and Pap Seller needs both.

- **Now:** after the app is on the website, send Google a [Play Protect appeal](https://support.google.com/googleplay/android-developer/contact/protectappeals). Google decides, and gives no fixed time. The rules are in [Google's guidance](https://developers.google.com/android/play-protect/warning-dev-guidance).
- **In 2027:** Google plans to require every Android app, in every country, to be registered by a [verified developer](https://developer.android.com/developer-verification/guides). The full account costs 25 US dollars and needs an ID and proof of address, or company papers. You register the name `ke.bingwapap.seller` and prove that you hold the signing key.

## Before any other agent installs it

The practice app uses an invented menu. The real app dials `*180#` and **spends real airtime**. Test in this order, on a line registered for Bingwa Sokoni:

1. In the control room, **Bundles**, enter the menu steps for one cheap bundle, exactly as they appear on the phone.
2. Pair the phone and pay the exact price from your own second number.
3. Check all of these: the payment appears in **Orders**, the right bundle is chosen, the right number gets it once, the order says **Delivered**, one token is used, and the customer gets the receipt.
4. Repeat with a payment to the Till or Paybill you did not test, and with airtime too low for the bundle.
5. Sell only from your own phone for a few days before other agents join.

If the menu asks for an **Operator Code** on every sale, stop and tell the developer. The app cannot fill that in yet.
