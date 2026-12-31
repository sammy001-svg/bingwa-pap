# Putting Bingwa Pap on cPanel

The site installs itself. You upload one zip, open your address, and fill in five short pages. You do not need Terminal.

## Before you start

- Ask your host: "Do I have PHP 8.4, and can cron jobs run every minute?" You need both.
- Sign-in codes go through **Onfon Media**. Open an SMS account there for Bingwa Pap, add credit and get a sender ID approved. Ask them for your **client ID**, **API key** and, if they use one for your account, an **access key**. **Nobody can sign in without it**, not even you, so never let the credit run out.
- Run `MAKE-WEBSITE-UPLOAD.bat`. It makes `builds/bingwa-pap-website.zip`. The file holds no passwords or practice data.

## 1. Put the files on the server

Choose the line that fits you.

**An extra domain or a subdomain, such as `sell.yourdomain.co.ke` (best)**

1. In cPanel open **Domains**, then **Create A New Domain**. Type the address and untick **Share document root**. As document root, type `bingwapap/public`. Save.
2. Open **File Manager** and the folder `bingwapap`. Upload the zip **there**, not in `public`. Right-click it and choose **Extract**.

**The main domain of the cPanel account**

1. Open **File Manager** and the folder `public_html`. It must be empty; only `cgi-bin` and `.well-known` may stay. If another website is in it, use a subdomain instead.
2. Upload the zip there, right-click it and choose **Extract**.

Then delete the zip.

## 2. Prepare the address

1. **MultiPHP Manager:** tick the address, choose **PHP 8.4** and press Apply. Do this after extracting.
2. **SSL/TLS Status:** tick the address and press **Run AutoSSL**. When the padlock works, open **Domains** and turn on **Force HTTPS Redirect**.
3. **MySQL Databases:** make an empty database, make a user with **Password Generator** and copy the password. Under **Add User To Database** join them and tick **ALL PRIVILEGES**.

## 3. Run the installer

Open `https://` and your address. The installer comes up by itself.

| Page | What you do |
|---|---|
| 1. Start | It checks the server. In File Manager, open the site's folder (`bingwapap` or `public_html`), click `SETUP-CODE.php`, press **View**, and copy the code. It proves the server is yours |
| 2. Database | Type the database name, user and password exactly as cPanel shows them. The tables are made for you |
| 3. Your sign-in | Your name, your phone number and a password of 12 characters or more |
| 4. SMS | Client ID, API key, access key (if you got one) and sender ID. It sends a real code to your phone |
| 5. Confirm | Type the code from the SMS. The site goes live |

Then sign in with your phone number and password. Your first sign-in code comes by SMS, through the account you just connected.

The installer closes for good at the end. Until then no page of the site is open to anyone. If you stop halfway, open the address again and go on; after two hours you fill in the pages again.

## 4. After the installer

1. **Cron job:** the last page shows one line. In cPanel open **Cron Jobs**, choose **Once Per Minute**, paste it and press **Add New Cron Job**. Wait two minutes. In the control room, **Settings, Cron job** must say **Running**. Without it, payments whose answer got lost are never finished, nobody is told when a selling phone goes silent, and no backups are made.
2. **Website:** save your WhatsApp and call numbers. Until then the public website shows no way to reach you. On the same page, follow **Tell Google about your pages**; see [Being found on Google](#being-found-on-google).
3. **Bundles** and **Tokens:** enter what you sell and your token prices.
4. **M-Pesa:** read [MPESA-AND-SMS.md](MPESA-AND-SMS.md), then connect prompts, so that agents can buy tokens and get them at once:
   - At developer.safaricom.co.ke, make an app with **M-Pesa Express** (also called Lipa na M-Pesa Online) and take it live for your Paybill or Till. Safaricom gives you a consumer key, a consumer secret and a passkey.
   - Open **M-Pesa** in the control room, paste them there and press **Test and save**. Then send yourself the KES 1 prompt. Never send the keys to anyone.
   - In **Tokens**, open **Price list** and add a line with 1 token for KES 1, sign in as an agent and buy it with your own phone. The token must appear by itself. Then remove that line. Set your real price list there too: plans with unlimited days, and tokens.
   - If the prompt fails, **M-Pesa** in the control room shows what Safaricom said.
5. If you have Terminal, run `php artisan bingwa:check` in the site's folder. Fix every line marked **FIX** before anyone uses the site.

**Keep a private copy of the file `.env`.** It is in the site's folder and holds the key that opens your saved data, and all passwords. In File Manager, turn on **Settings, Show Hidden Files** to see it.

## If something goes wrong

| You see | Do this |
|---|---|
| This address needs PHP 8.4 | MultiPHP Manager, PHP 8.4, Apply. Wait a minute |
| The padlock is missing | Run AutoSSL, then open the address with `https://` |
| Private files: anyone could read the passwords | Set the document root to the folder `public`, or ask your host to allow `.htaccess` files |
| The user name or password is wrong | cPanel puts your account name in front, such as `myname_bingwa`. Copy the whole name |
| The SMS service does not accept this client ID, API key or access key | Copy all of them again. If you left the access key empty, ask Onfon whether your account has one |
| The SMS service has not approved this sender ID | Type it exactly as approved, with the same capitals. If it is right, ask Onfon |
| Codes reach Safaricom numbers but not Airtel or Telkom | A sender ID is approved for each network apart. Ask Onfon to approve yours for all of them |
| The SMS account has no credit left | Top it up, then try again |
| No code arrives | Check the number on page 3 and that the sender ID is approved, then press **Send a new code** |
| A white page or "500" | Look at the newest file in `storage/logs`, or in **Errors** in cPanel |

## Backups

- The site saves the database every night at 02:30 to `storage/app/backups` in the site's folder and keeps the newest 14. To save one now: `php artisan bingwa:backup`.
- These files sit on the same server, so **download one every week** and keep it somewhere private. They hold customer names and numbers.
- To restore: in **phpMyAdmin**, open the database, choose **Import** and pick the `.sql.gz` file. This replaces everything in that database. Practise once on a second, empty database.

## When many phones use the site

Every selling phone asks the site for work all day, so the number of phones that are on matters more than the number of visitors. The site answers most of these questions without starting fully, tells the phones to ask less often when there are many (from app version 1.1 on), and keeps payments safe on the phone while the site is busy or away.

How much your own hosting can carry depends on your plan. Look at it once a week:

1. In cPanel open **Resource Usage** (or **CPU and Concurrent Connection Usage**). Look at **CPU**, **Entry Processes** and **Faults**.
2. If CPU is often above 70%, or there are any faults, move to a bigger plan or a VPS **before** you add more shops. A VPS with 2 to 4 processors and 4 GB of memory is a good next step.

As a careful guess, not a promise: a normal shared plan can carry a few hundred phones, and up to about 1,000 on a good one. Plan the move to a VPS when you pass 500.

Check these too:

- The cron job must run every minute. It also counts the phones that are on, and without it the quick answers stay switched off after an update.
- In **MultiPHP INI Editor** or **Select PHP Version**, the extension **opcache** must be on. Without it every page costs the server several times more.
- Under **SMS** in the control room, set **Most texts in a day** higher than your busiest day. The Overview warns you at 80%.
- One phone sends one bundle at a time. A very busy shop should pair a second phone with a second line.
- Backups grow with your sales. Look at the free space in cPanel once a month.

## Being found on Google

The site already gives every public page a title, a description, a picture for shared links, one fixed address and facts in Google's own format. Private pages tell Google to stay away. You do three things, once:

1. At search.google.com/search-console, add your website as **URL prefix** and choose **HTML tag**. Paste the tag in the control room, under **Website**, save, and press **Verify** at Google.
2. In Search Console open **Sitemaps** and send `https://your-address/sitemap.xml`. New shops are added to it by themselves.
3. To test a shared link, send it to yourself on WhatsApp. WhatsApp remembers links it has seen, so add `?1` at the end to see a fresh one.

Google often needs days or weeks to list a new site, and nobody can promise a place in the results. What helps most: other websites and social pages that link to yours, and shops that share their own page.

The title and description of the home page are changed under **Website**. The pictures are `public/img/share.png` (website), `share-app.png` (app page) and `share-shop.png` (shop pages); each is 1200 by 630 and must stay under 300 KB. If the site moves to another address, change the last line of `public/robots.txt`.

## Updating the site later

You need no Terminal for this.

1. Run `MAKE-WEBSITE-UPLOAD.bat` again and upload the new zip to the site's folder.
2. Extract it over the old files and delete the zip. Your `.env`, your data and cPanel's PHP choice are not in the zip, so they stay.
3. Open the website once.

That first visit finishes the update: the site drops its saved copies of the old version, saves the database to `storage/app/backups` and makes the changes that the new version needs. This takes a few seconds.

If the site then says **We are updating Bingwa Pap** for more than a few minutes, a change to the database did not work. The reason is in the newest file in `storage/logs`. Nothing is lost: the backup made just before is in `storage/app/backups`.

After changing `.env` by hand, run `php artisan optimize` again.

If the site was installed when it still used Shanfix SMS, also connect Onfon with `php artisan bingwa:sms-setup`. Nobody can sign in until Onfon is connected.

## Without the installer

With Terminal you can also do it by hand: copy `.env.production.example` to `.env`, fill in `APP_URL` and the `DB_` lines, then run `php artisan key:generate --force`, `migrate --force`, `optimize`, `bingwa:sms-setup` and `bingwa:staff 07XXXXXXXX "Your Name" admin`. Once `.env` exists, the installer stays closed.
