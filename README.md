# Bingwa Pap

Sells Safaricom Bingwa Sokoni bundles by itself. A customer pays the agent's Paybill or Till, the exact amount picks the bundle, and the agent's own phone sells it through `*180#`.

| Folder | What is in it |
|---|---|
| `platform` | Website, agent portal, admin portal and phone API. Laravel 13, PHP 8.4, MySQL |
| `seller-app` | Pap Seller, the Android app that sells on the agent's phone. Kotlin |
| `docs` | Hosting, payments and SMS, phone tests, the real app, the project plan |
| `design` | The first design, and the source of the pictures for shared links |

## Put it online

Run `MAKE-WEBSITE-UPLOAD.bat`, then follow [docs/CPANEL.md](docs/CPANEL.md). An installer in the browser sets up the database, the admin account and your SMS account.

## Work on it

You need PHP 8.4, Composer and MySQL or MariaDB.

```
cd platform
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

Fill in the `DB_` lines of `.env` before `migrate`. The seed adds practice accounts and refuses to run on a live site. Tests use a second database named `bingwa_pap_test`: `php artisan test`.

## Never commit

`.env`, database backups, and the signing key of the app. `.gitignore` keeps them out.
