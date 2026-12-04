# Pharmacy — Laravel desktop app

The pharmacy program on Laravel + NativePHP, built the same way as RestoPOS: one small service
class, one API controller, plain RTL Arabic pages, SQLite, integer money in piasters.

This branch (`laravel`) has the Laravel app at the repository root. The Python/FastAPI version it
was ported from (`backend/`, `frontend/`, `start.py`) is not in this branch; it is on `main` and in
the history.

## What it does

| Area | Behaviour |
| --- | --- |
| Catalog | 25,090 drugs from `data/drug_catalog.csv.gz`, Arabic/English/ingredient search, barcode, min stock, strips per box |
| Search | Tolerates how people actually type: `بنادول` finds `بانادول`, `اوجمنتين` finds `أوجمنتين`, Arabic-Indic digits and diacritics are ignored |
| Purchases | One supplier invoice, many batches, each with its own expiry and cost |
| Sales | FEFO: the batch that expires first is sold first, an expired batch is never sold, overselling is refused |
| Returns | Customer return is capped by what was sold and not yet returned, and goes back into the same batch; supplier return is capped by the batch |
| Stock | Batches, movement ledger, stocktake adjustment (needs a reason, records the difference) |
| Alerts | Expired, near expiry (days in settings), low stock (at or below min stock) |
| Reports | Day report: revenue, cost, profit, invoices; recent invoices on the home screen |
| Roles | admin / pharmacist / cashier, one permission map, the last admin cannot be demoted |
| Opening stock | Excel import with a preview and a review report; nothing is imported until `--commit` |
| Printing | 80mm receipt in the browser print dialog |
| Phone scanner | The phone camera reads barcodes on the sell and buy screens over the local network |

## First run

```sh
composer install
cp .env.example .env
php artisan key:generate
touch database/pharmacy.sqlite      # or point DB_DATABASE at your own file
php artisan migrate
php artisan pharmacy:init           # loads the catalog, creates the admin, prints the password once
```

`pharmacy:init` reads `data/drug_catalog.csv.gz` by default (`--catalog=` to change it,
`--skip-catalog` to skip, `--password=` to choose the password).

Run it:

```sh
php artisan pharmacy:serve                  # http://127.0.0.1:8150
php artisan pharmacy:serve --phone          # plus https://<lan-ip>:8443 for a phone on the same Wi-Fi
```

The phone needs https to use its camera, so `--phone` makes a self-signed certificate for the
machine's own network address and puts a small TLS proxy in front of the same app. The phone shows a
certificate warning once: Advanced → Proceed. The settings screen shows the address and a QR code.
Without https the scanner still accepts a typed barcode.

## Opening stock from the pharmacy's Excel sheet

```sh
php artisan pharmacy:import-stock /path/to/sheet.xlsx            # preview only, writes a report
php artisan pharmacy:import-stock /path/to/sheet.xlsx --commit   # imports the confident rows
```

The sheet columns are the ones the pharmacy already uses: B item name, C whole boxes, D loose strips,
E total strips, F box price, G strip price, I expiry, J note. Quantities are strips. Selling prices
are never changed by an import. The preview writes `storage/app/imports/stock_import_report.xlsx`
with two sheets: `matched` (what will be imported) and `review` (rows that need a decision, with
candidate drug ids). Fill the `drug_id` column for a row, then commit with `--fixed=report.xlsx`.
Opening stock can only be imported once (`OPENING-STOCK`); a second attempt is refused.

## Tests and QA

```sh
php artisan test                    # feature tests: sales rules, returns, stock, alerts, day report,
                                    # catalog search, roles, users, settings, Excel import
BASE=http://127.0.0.1:8150 OUT=/tmp/shots node qa/screens.cjs   # real Chrome, screenshots of every screen
```

The Excel tests build their own small sheet; the real pharmacy sheet is never part of this folder.

## Desktop app (NativePHP)

The app is a NativePHP 2 desktop app: `nativephp/desktop` is installed, `config/nativephp.php` carries
the app id, and `app/Providers/NativeAppServiceProvider.php` opens one window titled الصيدلية.

Build an installer for Windows (run this on the Windows machine that will build releases; it needs
PHP 8.3+, Composer, Node 22 and npm):

```bat
composer install
npm install
php artisan native:build win x64        :: -> nativephp\electron\dist\Pharmacy-1.0.0-setup.exe
```

A **portable** build (a folder, no installer) does finish: it is the same app, packaged with
`electron-builder` and zipped. On a build machine where `native:build` keeps getting interrupted,
these are the exact steps that work, run from `vendor/nativephp/desktop/resources/electron`:

```sh
# env the Laravel build command sets for electron-builder (tinker prints the values)
export APP_PATH=$(pwd -P | sed 's#/vendor/nativephp/desktop/resources/electron##')
export NATIVEPHP_BUILDING=true NATIVEPHP_APP_NAME=Pharmacy NATIVEPHP_APP_ID=com.pharmacy.desktop
export NATIVEPHP_APP_VERSION=1.0.0 NATIVEPHP_APP_FILENAME=pharmacy NATIVEPHP_APP_AUTHOR="Keroles Monsef"
export NATIVEPHP_UPDATER_ENABLED=false NATIVEPHP_NSIS_DELETE_APP_DATA=false
export NATIVEPHP_DEEPLINK_SCHEME="" NATIVEPHP_UPDATER_CONFIG='{}'
export NATIVEPHP_BUILD_PATH=<repo>/vendor/nativephp/desktop/resources/build
export NATIVEPHP_PHP_BINARY_PATH=<repo>/nativephp/binaries/main NATIVEPHP_PHP_BINARY_VERSION=8.4
node php.js --win --x64          # copies php.exe into resources/build/php
node ./node_modules/electron-builder/cli.js -p never --win --config electron-builder.mjs --x64 -c.win.target=zip
# -> <repo>/nativephp/electron/dist/Pharmacy-1.0.0-win.zip (~180 MB, about 90 seconds)
```

The NSIS target (`-c.win.target=nsis`, the default) needs roughly 2-3 minutes of uninterrupted
compression for the same payload and did not complete here.

What is verified and what is not (as of this commit):

- Verified on Linux: `php artisan native:build win x64` cross-builds. It downloaded the Windows PHP
  8.4 binary, packaged the app with Electron 45, produced the win-x64 payload and reached the NSIS
  installer step. The packaged app contains `resources/build/app` (the Laravel app) and
  `resources/build/php/php.exe`.
- Not verified: the installer was never run on a real Windows machine, the build is unsigned (Windows
  SmartScreen warns on first run), and the first-launch database bootstrap below is still missing.
- First launch on a new machine is handled: `NativeAppServiceProvider::boot()` calls
  `App\Services\FirstRun`, which creates the schema, loads the catalog, makes an admin and keeps its
  password for the login screen to show once. After the first sign-in the password is deleted from
  the database. Tested as logic (`tests/Feature/FirstRunTest.php`) and checked on the login screen in
  Chrome; it has not yet run inside the Electron window on Windows.

## Windows, by hand (the web version)

Two batch files do the whole setup and start on Windows. They are **not tested on a real Windows
machine** (only the commands inside them were run here, on Linux):

- `windows\setup.bat` - checks PHP, downloads `composer.phar`, `composer install`, makes `.env`,
  generates the key, creates `database\pharmacy.sqlite`, migrates, runs `pharmacy:init` (which
  prints the admin password once).
- `windows\pharmacy.bat` - opens http://127.0.0.1:8150 and runs `php artisan pharmacy:serve`.
- `windows\pharmacy-phone.bat` - the same, plus `--phone`: the https address and QR the phone needs
  for the camera barcode scanner. Windows asks once to allow the app through the firewall; the phone
  shows a certificate warning once (Advanced then Proceed).

PHP 8.3+ must be installed first (https://windows.php.net/download/, unzip to `C:\php`, add it to
PATH) with `openssl`, `pdo_sqlite`, `mbstring`, `fileinfo`, `zip` and `curl` enabled in `php.ini`.

## Not done here

- Receipt printing is the browser's print dialog. The RestoPOS printer bridge (dual printers,
  direct ESC/POS) is not wired into this app yet.
- No multi-branch, no insurance/customer accounts.

## Data safety

`.env`, `*.sqlite`, `storage/logs`, `storage/app/imports`, `storage/app/certs`, `vendor` and
`node_modules` are ignored. The pharmacy's real stock sheet and its generated report must never be
committed.
