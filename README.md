# Market Hub

Market Hub is a metals-market app (Android, iOS-capable Flutter) with a PHP + MySQL back end and an admin panel.
Users see live LME / SHFE / COMEX / FX prices, daily spot prices by city, news (English and Hindi), circulars and
alerts, and receive push notifications when a spot price changes or new content is published.

This document is written for the person taking the project over. It explains every moving part and how to set up
**your own** database, Firebase project, Google Sheets and signing key. **No passwords, keys or tokens are stored in
this repository.** Every place that needs one has a `*.example` template, an environment variable or a settings screen
(see [Configuration files](#configuration-files-you-must-create-yourself)).

> **Read [Security checklist for the hand-over](#security-checklist-for-the-hand-over) first.** Earlier versions of
> this repository contained live credentials. They are gone from the current files but still exist in the git history,
> so they must be replaced by new ones before you rely on this project.

---

## 1. How it fits together

```
                       ┌────────────────────────────┐
  Google Sheets  ────► │  Apps Script (per sheet)   │  on every edit: sends the sheet as CSV + secret
  (spot prices)        └─────────────┬──────────────┘
        ▲                            ▼
        │ app reads the     ┌──────────────────────────────────────────┐
        │ sheets directly   │ PHP back end  (repo folder admin/)       │
        │ as public CSV     │  api/spot_price_monitor.php  diff → push │──► Firebase Cloud Messaging ─► phones
        │                   │  api/*.php                   app API     │
 ┌──────┴───────┐  HTTPS    │  pages/*.php                 admin panel │──► MySQL
 │ Flutter app  │◄─────────►│  api/market_proxy.php        fx678 proxy │
 │  (lib/)      │           └──────────────────────────────────────────┘
 └──────┬───────┘
        │ also reads directly: Moneycontrol + Yahoo Finance (FX), fx678.com (London/China/COMEX),
        │ Metals.Dev, API Ninjas, GNews, RSS feeds
        └──► Cloud Firestore: one document, the app-wide "lockdown" switch
```

| Part | Where | What it does |
|---|---|---|
| Mobile app | `lib/`, `android/`, `ios/` | Flutter + GetX. Prices, news, alerts, watchlist, notifications. |
| Back end + admin panel | `admin/` | Plain PHP (no framework) + MySQL. Admin panel at `/market_hub/`, JSON API under `/market_hub/api/`. |
| Database | `admin/database/` | `schema.sql` and `migrations/`. |
| Spot-price alerts | `admin/api/spot_price_monitor.php`, `admin/google_apps_script_webhook.js` | Google Sheet edit → Apps Script → monitor compares with its cache → push notification. No cron job needed. |
| Docs from earlier work | `Doc/` | Older design notes. Useful background, but parts are out of date; this README wins. |

**Server folder layout:** the contents of the repo folder `admin/` are uploaded as the web folder `market_hub/`
(so `admin/api/news.php` becomes `https://YOUR-DOMAIN/market_hub/api/news.php`).

---

## 2. What you need

| Item | Notes |
|---|---|
| Web hosting with **PHP 8.1+** and **MySQL / MariaDB** | Currently runs on PHP 8.3 under **LiteSpeed**. Needs the `mysqli`, `curl`, `openssl`, `mbstring` and `json` extensions. |
| A domain with **HTTPS** | The app talks to the server over HTTPS only. |
| A **Firebase** project (free plan is enough) | Cloud Messaging (push) and Cloud Firestore (lockdown switch). |
| **Google account** | Owns the price Google Sheets and their Apps Script. |
| **Flutter** (stable, Dart `^3.8.1`) | Built with 3.47.x. `flutter doctor` must be green for Android. |
| **Android Studio** + JDK 17 | For builds and the keystore tool. |
| API keys (free tiers) | [Metals.Dev](https://metals.dev), [API Ninjas](https://api-ninjas.com), [GNews](https://gnews.io). |

---

## 3. Back end setup

### 3.1 Database

1. In your hosting panel (cPanel → **MySQL Databases**) create a database and a **dedicated user**; add the user to the
   database with all privileges. Hosts usually prefix names (e.g. `account_markethub`).
2. Import `admin/database/schema.sql` (phpMyAdmin → Import). It creates `admins`, `plans`, `users`, `home_updates`,
   `news`, `news_hindi`, `circulars`, `feedback`, `settings` and a few default rows.
3. Import everything in `admin/database/migrations/` (`*.sql`), then run `add_ads_table.php` **once** (open it in the
   browser, or `php add_ads_table.php`) and **delete it from the server afterwards**: it is a web-callable script.
4. The `notifications` table is created automatically the first time the monitor runs.

### 3.2 Configuration files you must create yourself

| Copy this | to | Contains |
|---|---|---|
| `admin/config/database.example.php` | `admin/config/database.php` | Database host, name, user, password. |
| `admin/config/secrets.example.php` | `admin/config/secrets.php` | `cron_secret`, a long random string used by the Apps Script webhook and the status page. Alternatively set the environment variable `MARKETHUB_CRON_SECRET`. |

Both target files are git-ignored. If `cron_secret` is missing or empty the monitor and `fcm_status.php` refuse every
request (they fail closed), which is the first thing to check if price alerts stop.

Generate a secret: `php -r "echo bin2hex(random_bytes(24));"`

### 3.3 Upload

Upload the contents of `admin/` to `market_hub/` on the server (File Manager or FTP), plus your two config files from
3.2. Make sure the PHP user can **write** to `uploads/` and to `api/` (the monitor and tracker write `spot_cache.json`,
`spot_price_times.json`, `spot_price_snapshot.json`, `spot_tracker.lock` and `spot_monitor.log` there).

**Important:** those runtime files must not be downloadable. Put this in `market_hub/api/.htaccess` (LiteSpeed and
Apache both honour it):

```apache
<FilesMatch "\.(json|log|bak)$">
    Require all denied
</FilesMatch>
```

### 3.4 First admin login and password

Open `https://YOUR-DOMAIN/market_hub/`. `schema.sql` seeds one admin account (username `admin`, a **well-known default
password** documented in the SQL comment). Log in and **change it immediately**. There is no change-password page, so
set a new hash directly in the database:

```sql
-- 1) in a PHP shell:  php -r "echo password_hash('YOUR-NEW-PASSWORD', PASSWORD_DEFAULT);"
-- 2) then:
UPDATE admins SET password_hash = '<the hash printed above>' WHERE username = 'admin';
```

Also change the seeded `admin@markethub.com` email on that row, and replace the placeholder contact details seeded into
the `settings` table (Admin panel → Settings).

### 3.5 What lives where

| Folder / file | Purpose |
|---|---|
| `admin/index.php`, `pages/` | Admin panel: users and plan approval, news (English / Hindi), circulars, home updates, ads, feedback, settings. |
| `admin/api/config.php` | Shared helpers: DB access, auth, FCM sending (`send_push_to_all`, `send_content_notification`). |
| `admin/api/spot_price_monitor.php` | Receives sheet data, diffs it against `spot_cache.json`, sends push notifications, records change times. |
| `admin/api/spot_change_tracker.php`, `spot_changed_at.php` | Remember **when each price last changed** and serve it to the app. The tracker downloads the same public CSV the app reads and builds its keys with a PHP port of the app's own parsers (the webhook's CSV is shaped differently and cannot be matched). Refreshed on every sheet edit and at most every 20 s when the app asks. Output: `spot_price_times.json`. |
| `admin/api/market_proxy.php` | Fallback: fetches fx678.com pages on the server for phones that cannot reach them. Allow-listed exchanges only, cached for a few seconds. |
| `admin/api/fcm_status.php` | Diagnostic page: `…/fcm_status.php?key=<cron secret>`. `&fix=1&test=1` clears the cached token and sends a test push. Linked from Admin panel → Settings. |
| `admin/api/update-fcm-token.php` | The app tells the server its **current push token** (at start, when Firebase changes it, and once a day). Without it a phone whose token changed silently stopped receiving notifications until the next login. Changes only `users.fcm_token`, never the session. |
| `admin/includes/cron_secret.php` | Reads the cron secret from `secrets.php` or the environment. |
| `admin/includes/functions.php` | `redirect()` also ends the request early so saving news is instant (see 6.3). |

---

## 4. Firebase

Create a project at <https://console.firebase.google.com>. The app uses **Cloud Messaging** and **Cloud Firestore**.

### 4.1 Android app → `google-services.json`

1. Project settings → **Add app → Android**. Package name: **`com.markethub.metals`** (the `applicationId` in
   `android/app/build.gradle.kts`; if you change it there, use the same value here).
2. Download `google-services.json` and put it in **`android/app/`**. It is git-ignored; never commit it.
3. The app calls `Firebase.initializeApp()` without options, so this file is all the client needs.

### 4.2 Server push (FCM HTTP v1) → service account

The PHP back end sends pushes with a **service-account key**, not with the old server key.

1. Firebase console → Project settings → **Service accounts** → **Generate new private key** (downloads a `.json`).
2. In the admin panel go to **Settings → Firebase service account** and paste the **entire JSON**, then Save.
   It is stored in the `settings` table (`firebase_service_account`). *When pushes stop working, pasting a fresh key
   here is the fix; no file upload is needed.*
3. (Optional, local testing only) the code falls back to `admin/api/fcm_service_account.local.json`, which is
   git-ignored. Never upload that file to a public web folder.
4. Verify: `https://YOUR-DOMAIN/market_hub/api/fcm_status.php?key=YOUR_CRON_SECRET&test=1`.

How tokens work: each user's device token is stored in `users.device_token` at login and the monitor sends one FCM
request per approved user.

### 4.3 Cloud Firestore (the lockdown switch)

The app listens to one document and logs everybody out when it says maintenance mode is on:

* Collection **`app_control`**, document **`settings`**, boolean field **`lockdown_enabled`**.

Create a Firestore database (production mode) and add that document with `lockdown_enabled = false`.
**Set Firestore security rules yourself.** The repository contains no rules file, and the app writes this document
from the device, so rules that allow public writes would let anybody switch the whole app off. A safe minimum:

```
rules_version = '2';
service cloud.firestore {
  match /databases/{database}/documents {
    match /app_control/{doc} {
      allow read: if true;
      allow write: if false;   // flip the flag from the Firebase console or a trusted server instead
    }
  }
}
```

(With `write: false` the in-app admin lockdown screen stops working; see
[the lockdown screen](#the-in-app-lockdown-screen) below.)

### 4.4 iOS

`ios/` builds, but **push notifications are not set up on iOS**: there is no `GoogleService-Info.plist` and no APNs
key. To add them: Firebase → Add app → iOS → put `GoogleService-Info.plist` in `ios/Runner/`, and upload an APNs
authentication key in Project settings → Cloud Messaging. An iOS build needs a Mac with Xcode.

---

## 5. Google Sheets and Apps Script

Spot prices come from Google Sheets that people edit by hand. There are two consumers of each sheet:

1. **The app** downloads the sheets directly as CSV (`…/export?format=csv&gid=…`). The sheets therefore must be shared
   **"Anyone with the link: Viewer"**.
2. **The server** gets an instant copy through an Apps Script trigger, which is what makes alerts arrive within seconds.

The sheets in use (IDs are hard-coded in `lib/core/services/google_sheets_service.dart`,
`lib/core/services/external_data_service.dart` and `admin/api/spot_price_monitor.php`):

| Purpose | Used by the app as | Monitor `sheet_type` |
|---|---|---|
| Non-Ferrous, one block per city (tab "FOR APP") | `nonFerrousSheetId` / `nonFerrousSheetGid` | `non_ferrous` |
| Steel / ferrous | `ferrousSheetId` | `key_value` |
| Minor & Ferro, App Update (warehouse, LME settlement, SBI/RBI forex), forex tab | `minorSheetId`, `external_data_service.dart` | `key_value`, `app_unified` |
| Main bulletin (tabs DELHI, OTHER_RATE, …) | `defaultSheetId` | n/a (app only) |

To run on **your own sheets**: copy the existing spreadsheets (or recreate the same tab/column layout, because the
parsers in `google_sheets_service.dart` and `parse_csv_prices()` in the monitor read fixed positions), then replace
the four sheet IDs and GIDs in the three files above.

### Installing the Apps Script (once per spreadsheet)

1. Open the spreadsheet → **Extensions → Apps Script**.
2. Paste `admin/google_apps_script_webhook.js`.
3. Set `CRON_SECRET` to your server's `cron_secret` and `WEBHOOK_URL` to
   `https://YOUR-DOMAIN/market_hub/api/spot_price_monitor.php?key=` + the secret (the file builds the URL from it).
4. **Triggers** (clock icon) → Add trigger → function **`onSheetEdit`**, event source **From spreadsheet**, event type
   **On edit** (an *installable* trigger; a plain `onEdit` cannot call external URLs). Authorise when asked.
5. Test: edit a price cell. The server log should show a webhook line and, for a real change, a push is sent.

The script also keeps a hidden `_timestamps` sheet that older app versions read for "last updated" times.

---

## 6. Mobile app

### 6.1 App configuration

| What | Where |
|---|---|
| Server address | `lib/core/constants/api_constants.dart` → `adminBaseUrl` (`https://YOUR-DOMAIN/market_hub/api/`) |
| Third-party API keys | `lib/core/config/api_keys.dart`: `metalsDevApiKey`, `apiNinjasApiKey`, `gNewsApiKey`. The repository ships **placeholders**, and the features that need them stay switched off until you put in your own (free sign-ups; links are in that file). Do not commit real keys: run `git update-index --skip-worktree lib/core/config/api_keys.dart` after editing it. |
| Firebase | `android/app/google-services.json` (section 4.1) |
| App id / name / icon | `applicationId` in `android/app/build.gradle.kts`, `flutter_launcher_icons.yaml` (`dart run flutter_launcher_icons`) |
| Version | `pubspec.yaml` → `version: 1.0.8+9` (name + build number; the build number must rise with every Play Store upload) |

### 6.2 Build and run

```bash
flutter pub get
flutter run                      # debug, on a device or emulator
flutter build apk --release      # needs the signing key (6.3)
flutter build appbundle --release
flutter test                     # unit tests
```

**Gradle version:** the project pins Gradle **8.12** (`android/gradle/wrapper/gradle-wrapper.properties`) but
Flutter 3.47 asks for **8.14+**. Either raise `distributionUrl` to `gradle-8.14-all.zip` (preferred, then retest), or add
`--android-skip-build-dependency-validation` to the `flutter build` command.

**Signing.** Release builds read `android/key.properties`, which is git-ignored:

1. Create a keystore once and **back it up with its passwords** (losing it means you can never update the app):
   `keytool -genkey -v -keystore markethub-release.jks -keyalg RSA -keysize 2048 -validity 10000 -alias markethub`
2. Copy `android/key.properties.example` to `android/key.properties` and fill it in.
3. A release build **without** that file is refused on purpose (a debug-signed APK cannot update an installed
   release build). For a throw-away test APK add `-PallowDebugSigning=true`:
   `flutter build apk --release -PallowDebugSigning=true`

**Android versions.** `compileSdk` and `targetSdk` are 36; the committed `minSdk` is 21. Newer Flutter versions may
raise the minimum their plugins need; if the build complains, set `minSdk = flutter.minSdkVersion`
(this makes the app need Android 7+).

### 6.3 Where data comes from (useful when something looks empty)

| Screen | Source | Notes |
|---|---|---|
| Spot → Non-Ferrous / Steel / Minor | The Google Sheets above | The "Updated" time comes from `spot_changed_at.php` (server-recorded change time), falling back to a time the app saw itself. |
| Future → London / China / COMEX | fx678.com pages (`fx678_scraper_service.dart`) | If the phone cannot reach fx678.com, the app falls back to `api/market_proxy.php` on your server automatically. |
| Future → FX | Moneycontrol (USD/INR, EUR/USD, GBP/USD, USD/JPY) and Yahoo Finance (Dollar Index, USD/CNY) | `fx_rates_scraper_service.dart`. Moneycontrol publishes its quotes inside the page's `__NEXT_DATA__` JSON. |
| News, circulars, updates | MySQL via `api/*.php` | Published from the admin panel. |

Price cells flash green/red when a value changes (`lib/shared/widgets/common/price_flash.dart`).

### 6.4 Notifications

Push payload `type` values: `news`, `hindi_news`, `circular`, `home_update`, `price_alert`, `forex_update`,
`futures_update`, `settlement_update`, `approval`, `subscription_update`. One function,
`lib/core/services/notification_navigation.dart`, decides where a tap goes, for both a real push tap and a tap in the
in-app list. A tap that arrives while the app is still starting is held and replayed once the main screen exists.

**Publishing news is fast** because the push fan-out (one HTTP call per user) runs *after* the admin's page has been
sent back: `send_content_notification()` defers it and `redirect()` calls the host's "finish request" function
(`litespeed_finish_request()` on LiteSpeed, `fastcgi_finish_request()` on PHP-FPM). On a host that has neither, saving
news is slower but still correct.

### The in-app lockdown screen

`lib/features/auth/login/controller/login_controller.dart` contains a **hard-coded administrator e-mail and PIN**
that opens `AdminLockdownPage`, which writes `lockdown_enabled` to Firestore (section 4.3). Because the values are in
the source (and in every APK), treat them as public. Decide who should hold this power, then either remove that
branch, change the values and ship a new build, or move the check to your server. See the checklist below.

---

## 7. Security checklist for the hand-over

Do these **before** you start using the project. Earlier commits (everything before this one) contained these
secrets, and `git log` still shows them, so changing the files is not enough: **replace each credential.**

| # | What | Why | What to do |
|---|---|---|---|
| 1 | **Firebase service-account keys** (two different keys appear in old commits, in `config.php`, `test_notification.php` and `schema.sql`) | Anyone holding one can send pushes as your app and use its permissions. | Create a **new** key (4.2) and paste it in Settings, check `fcm_status.php`, **then delete every old key** in Google Cloud console → IAM → Service accounts → Keys. |
| 2 | **Database password** (was in `database.php` and `create_ads_table.php`) | Direct access to every user record. | Set a new password in the hosting panel, update `config/database.php`. |
| 3 | **Cron secret** | Lets anyone trigger the monitor and the FCM tools. | Generate a new one (3.2), put it in `config/secrets.php`, and update `CRON_SECRET` in **every** sheet's Apps Script (5). |
| 4 | **Admin panel password** | Default account is publicly documented. | 3.4. |
| 5 | **Third-party API keys** (none are stored here; the file has placeholders) | Keys you add later become visible in every APK you ship. | Create your own free keys, keep them out of git (6.1), and treat them as low-value, rotatable keys. |
| 6 | **Signing keystore and passwords** (the passwords were in `build.gradle.kts`) | Whoever has the keystore can publish updates. | Use your own keystore (6.2). If the old app listing stays yours, the previous owner must hand over the original keystore or enrol in Play App Signing. |
| 7 | **Lockdown admin** (6.4) and **Firestore rules** (4.3) | Control over switching the app off. | Decide, then change the code and the rules. |
| 8 | **Debug scripts left on the server.** They are removed from this repository, but a server that ran an older upload may still have them: `debug-forgot-pin.php` (shows password-reset codes), `debug_db_v2.php`, `debug_test.php`, `check_db.php`, `alter_table.php`, `test_register.php`, `test_notification.php`, `read_log.php`, `register.php.bak`, `create_ads_table.php`, and any `*.zip`, `*.local.json` or `*.log` in the web folder | They can be called by anyone and some print secrets. | Delete them from the server; add the `.htaccess` rule in 3.3. |
| 9 | **Git history** | The old secrets are still readable there. | Once 1–7 are done they are harmless. For a clean start, publish this tree as a **new repository with a single commit** instead of sharing the old history. |

---

## 8. Troubleshooting

| Symptom | Check |
|---|---|
| Price alerts stopped | Open `…/api/fcm_status.php?key=…`. 403 → the cron secret on the server differs from the one in the Apps Script, or `secrets.php` is missing. Then look at `api/spot_monitor.log`. Check the Apps Script trigger still exists (Triggers page). |
| Pushes stopped | Paste a fresh service-account JSON in Settings (4.2). Make sure the key was not deleted in Google Cloud. |
| Admin panel shows a blank page / HTTP 500 | Wrong database credentials in `config/database.php`, or the user lacks privileges. |
| App says "Something went wrong" at login | `adminBaseUrl` wrong, server unreachable, or database error. Open `…/api/login.php` in a browser to see the raw response. |
| London / China show **N/A** | The phone cannot reach fx678.com **and** the fallback is missing: confirm `api/market_proxy.php?exchange=LME` returns a page on your server. |
| Spot rows say "Updated … (Just now)" or the time the app was opened | `api/spot_changed_at.php` / `spot_change_tracker.php` missing on the server, the server cannot download the Google Sheets (open `…/api/spot_changed_at.php` and check that it lists keys), or the key format drifted between app and server (run the three checks in the next section). |
| Adding news takes a long time | Normal on a host without `litespeed_finish_request` / `fastcgi_finish_request`; the push fan-out runs inline. |
| `flutter build` complains about Gradle | Section 6.2, Gradle version. |
| `flutter build apk --release` stops with "key.properties was not found" | Section 6.2, Signing. |

**Change-time tracking needs one line in the monitor.** `spot_price_monitor.php` calls `spot_track_changes()` from
`spot_change_tracker.php` just before it saves its cache; that makes every sheet edit refresh the times at once. It is
already in this repository's copy; the block is labelled "Record when each price last changed". If you ever replace
the monitor with an older copy, put it back (without it, times still refresh whenever the app asks, at most every 20 s).

**Keep the two parsers in step.** The app finds a price's change time by a key such as `DELHI|Copper|Scrap (ARM)`
(Steel: `INGOT|Raipur`). The key is built by the app's Dart parsers and, on the server, by their PHP port in
`spot_change_tracker.php`. If you change how either sheet is parsed, change both, then run:

```bash
php admin/tests/check_spot_keys.php     # PHP side vs test/fixtures
php admin/tests/check_spot_tracker.php  # change-detection behaviour
flutter test test/spot_change_keys_test.dart   # Dart side vs the same fixtures
```

---

## 9. Known gaps

* iOS push notifications are not configured (4.4).
* The hard-coded lockdown administrator (6.4).
* **Only the FOR APP tab may feed the Non-Ferrous alerts.** The Non-Ferrous spreadsheet has other tabs (DELHI, COPY,
  Other Rate, ALL INDIA MSG ...) where rates are typed; FOR APP is filled from them by formulas, and formula changes do
  not fire the Apps Script trigger. The script therefore sends the FOR APP tab whichever tab was edited, and
  `spot_price_monitor.php` ignores any Non-Ferrous post that does not have the FOR APP layout
  (`looks_like_for_app_sheet()`, test: `php admin/tests/check_for_app_guard.php`). Without this, an edit on another tab
  was read with the FOR APP columns and sent as a wrong "Delhi" alert. After pasting a new script version, edit a cell on a
  non-FOR-APP tab and check `api/spot_monitor.log`: it should show a normal FOR APP run, never "Parsed 44/76 entries".
* **London "CASH-3M" comes from the "ASK SPREAD" column (AF) of the FUTURES tab** (the spread table: metal symbol in
  AA, then Bid / Ask / Last / Final / ASK SPREAD), the figure the client types. It is not calculated from the settlement block
  (O-S). The app finds the column by its heading, a metal with an empty cell shows "-", and only a metal that is not in
  that table at all falls back to the settlement block. Parser and test: `GoogleSheetsService.parseCashThreeMonth`,
  `test/cash_three_month_test.dart`. Update `test/fixtures/lme_futures_tab.csv` if the sheet layout changes.
* **Session token format.** `Authorization: Bearer base64("<user id>:<device token>")`. The device token is the phone's FCM
  token, which contains a colon, so `verify_auth()` splits at the FIRST colon only (`explode(':', $decoded, 2)`). A plain
  `explode()` refuses every such login with 401. One account = one active phone: a new login replaces `device_token` and
  `fcm_token`, so only the last phone logged in receives notifications (by design).
* **Google Play photo/video policy.** The `open_filex` plugin adds `READ_MEDIA_IMAGES/VIDEO/AUDIO`; `AndroidManifest.xml`
  removes them (`tools:node="remove"`). The app does not need them: PDFs live in the app's private folder and
  `image_picker` uses the system photo picker. Check the final APK with `aapt dump permissions` before uploading.
* Change times are tracked for Non-Ferrous and Steel. Minor & Ferro rows show the date from their own sheet.
* The very first run only knows when it first saw each price, so every row shows that time until it actually changes.
* `Doc/` and some code comments still mention the old server address; the real address is whatever you set in
  `ApiConstants.adminBaseUrl`.
