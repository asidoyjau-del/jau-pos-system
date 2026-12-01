# 🛒 ProCast POS — Online Cloud & Hybrid Local POS Platform

A fast, resilient, hybrid **Offline-First & Cloud-Synchronized Point-of-Sale (POS) and Multi-Unit Warehouse Inventory Management Platform** designed for retail shops, grocery stores, and wholesale businesses (built for store owners in **Lemery** transitioning from manual checkout ledgers and handwritten inventory to automated retail intelligence).

Built with a responsive single-file PHP architecture (`index.php`), a modular **Platform Super Admin Portal** (`platform-admin/`), instant zero-reload SPA navigation, offline Progressive Web App (PWA) caching, **ARIMA Sales & Inventory Demand Forecasting** (`ForecastingService.php`), **Apriori Market Basket Analysis**, **FEFO Expiration Alerts**, hardware barcode scanning, and **0-click ESC/POS thermal receipt printing** (including senior-friendly bold typography and raster strikethrough void audit slips).

> **Author:** Arnolfo Reyes Asidoy Jr.  
> **Compatibility:** PHP 8.0+ (XAMPP PHP 8.2.12 / Docker `php:8.3-apache`) | PostgreSQL (Supabase / Render) | MySQL / MariaDB (Local XAMPP)  
> **Download Local Offline POS Package (Google Drive):** [Download ProCast Local POS System](https://drive.google.com/drive/folders/1lpAmPaF-cdGidbJ8CJvEQOQ_e-3xkfPB?usp=drive_link)  
> **Download XAMPP for Windows:** [Apache Friends — XAMPP Download](https://www.apachefriends.org/)

---

## 📦 Download the Local Offline POS System

Users who want to run **ProCast POS locally on a Windows 10 / Windows 11 PC or laptop** (with offline MySQL storage, 0-click USB thermal receipt printing, cash drawer kick, and automatic cloud synchronization) can download the complete local system folder here:

- **Google Drive Download Link:** [https://drive.google.com/drive/folders/1lpAmPaF-cdGidbJ8CJvEQOQ_e-3xkfPB?usp=drive_link](https://drive.google.com/drive/folders/1lpAmPaF-cdGidbJ8CJvEQOQ_e-3xkfPB?usp=drive_link)
- **XAMPP Prerequisites Download Link:** [https://www.apachefriends.org/](https://www.apachefriends.org/) *(Choose XAMPP for Windows with PHP 8.0+ / 8.2.x)*

---

## 🆕 Latest System Updates

- **Zero-Click Thermal Auto-Print & Senior-Friendly Void Receipts**:
  - Updated `tryNativePrintAgent()` timeout to `5000ms` across both Online and Offline POS so USB thermal printers (`POS-58` / `XP-58` / `XP-80`) complete GDI+ raster transfer reliably without premature aborting.
  - Added `New-EscPosStrikethroughRow` in `pos-print-agent.ps1` rendering voided product names in **large 25px Bold font** with a solid horizontal **4px strikethrough line** (`GS v 0` raster), removing corrupt CP437 currency glyphs (`г,█`) and duplicate divider lines.
- **Platform Super Admin Portal & Account Lifecycle (`platform-admin/` + Migration `008`)**:
  - Merged pending staff/cashier approvals directly into the Super Admin **Stores** management view (`pending_approval`, `active`, `suspended`, `rejected`).
  - **7-Day Free Trial Lifecycle**: Newly approved store owners start in `TRIAL` mode for 7 days (`trial_ends_at`), automatically lock (`LOCKED`) upon expiry, and unlock via a Super Admin-issued **6-digit access code**.
  - **Staff First-Login Verification**: Newly created staff/cashier accounts start in `PENDING` state and receive a 6-digit access code (emailed via Brevo and CC'd to the store owner) upon Super Admin approval.
- **AI Demand Forecasting & Accuracy Verification (`ForecastingService.php`)**:
  - Connects to the Cloud ARIMA & Apriori microservice (`https://pos-ml-api.onrender.com`, 23 store models + 70 Apriori rules) with 12-hour `forecast_cache` persistence and automatic fallback to a **7-day Weighted Moving Average (WMA) + Day-of-Week Seasonality** heuristic (`92.79%` overall accuracy / `7.21%` WAPE / `7.33%` MAPE on an 80/20 100-day seasonal backtest).

---

## 💻 Complete Local System Setup Guide (Google Drive + XAMPP on Windows)

Follow these exact steps to download, extract, and run the **ProCast Local POS System** on a fresh Windows 10/11 PC or laptop:

### Step 1: Download & Install XAMPP
1. Go to [https://www.apachefriends.org/](https://www.apachefriends.org/) and download **XAMPP for Windows** (**PHP 8.0+**, verified on **PHP 8.2.12**).
2. Run the installer and make sure **Apache**, **MySQL**, **PHP**, and **phpMyAdmin** are checked.
3. Keep the default installation folder:
   ```text
   C:\xampp
   ```
   *(All built-in launchers such as `START-POS-LOCAL.bat` and `setup-xampp-windows.bat` expect XAMPP at `C:\xampp`.)*
4. When **Windows Defender Firewall** prompts during setup, click **Allow access** for Apache and MySQL on Private networks.

### Step 2: Start Apache & MySQL in XAMPP
1. Open **XAMPP Control Panel** (`C:\xampp\xampp-control.exe`) as **Administrator**.
2. Click **Start** next to **Apache** (Ports `80` / `443`) and **MySQL** (Port `3306`) until both badges turn green.
3. **Common Port Conflict Fixes**:
   - **Port `80` busy (Windows IIS / `W3SVC`)**: Open Command Prompt as Administrator and run `net stop W3SVC /y` (or run `setup-xampp-windows.bat` which handles this automatically).
   - **Port `3306` busy**: Open `services.msc` and stop any separate `MySQL80` / MariaDB service before starting XAMPP MySQL.

### Step 3: Download & Correctly Place the ProCast Files
1. Open the Google Drive folder: **[https://drive.google.com/drive/folders/1lpAmPaF-cdGidbJ8CJvEQOQ_e-3xkfPB?usp=drive_link](https://drive.google.com/drive/folders/1lpAmPaF-cdGidbJ8CJvEQOQ_e-3xkfPB?usp=drive_link)**.
2. Click **Download all** (Google Drive zips the folder) and wait for the `.zip` download to finish.
3. Right-click the downloaded `.zip` file → **Extract All...** into `C:\xampp\htdocs\`.
4. **Verify the exact folder structure inside `C:\xampp\htdocs\`** (avoid double-nested folders such as `C:\xampp\htdocs\offline_POS-System\offline_POS-System\`):
   ```text
   C:\xampp\htdocs\offline_POS-System\pos_system-main\Offline_Pos_System\
   ```
   Inside `Offline_Pos_System\`, you should immediately see `index.php`, `ForecastingService.php`, `pos-print-agent.ps1`, `setup-xampp-windows.bat`, `START-POS-LOCAL.bat`, and `.env.example`.
   > **Tip:** If you prefer a shorter path like `C:\xampp\htdocs\ProCast\`, you may move the contents of `Offline_Pos_System\` there — just update `TARGET_URL` inside `START-POS-LOCAL.bat` to `http://localhost/ProCast/?page=dashboard`.
5. **Enable Required PHP Extensions** *(or run `setup-xampp-windows.bat` once to do Steps 3–5 automatically)*:
   - Open `C:\xampp\php\php.ini` and remove the leading `;` from:
     `extension=gd`, `extension=bcmath`, `extension=curl`, `extension=mbstring`, `extension=openssl`, `extension=pdo_mysql`.
   - Restart Apache in XAMPP Control Panel if you edited `php.ini`.
   - *No `composer install` or `npm install` is needed to run the POS.*

### Step 4: Create the Local Database in phpMyAdmin
1. Open your browser and go to: **[http://localhost/phpmyadmin](http://localhost/phpmyadmin)**
2. Click **New** in the left sidebar.
3. Enter database name **`POS_System`** (or `pos_system`), select collation **`utf8mb4_unicode_ci`**, and click **Create**.
4. **No manual `.sql` file import is needed** — on first launch, `index.php` automatically runs `installDbMysql()` (`SCHEMA_VERSION = 14`), creating all tables (`stores`, `users`, `categories`, `products`, `batches`, `deliveries`, `warehouse`, `transactions`, `transaction_items`, `void_logs`, `shifts`, `cash_movements`, `forecast_cache`, `ml_cache`, `settings`, `auth_tokens`, `product_sync_outbox`, etc.) and seeding the default owner account.

### Step 5: Configure Environment (`.env.local`)
Inside `C:\xampp\htdocs\offline_POS-System\pos_system-main\Offline_Pos_System\`, copy `.env.example` to **`.env.local`** (or edit the existing `.env.local`):

```ini
# Leave DATABASE_URL blank on local XAMPP so the app uses local MySQL
DATABASE_URL=

# Default XAMPP MySQL / MariaDB Connection
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=POS_System
DB_USER=root
DB_PASS=

# Optional: Connect Local Till to Online Cloud System (must match Render SYNC_TOKEN)
CLOUD_DATABASE_URL=https://jau-pos-system.onrender.com
SYNC_TOKEN=[TO FILL IN: 64-hex token matching your Render deployment]

# Optional: Uncomment below to bypass 6-digit online pairing on purely offline lab setups
# POS_PAIRING_ENFORCE=0

# Optional: Brevo Transactional Email (Password resets & 6-digit access codes)
BREVO_API_KEY=[TO FILL IN]
BREVO_SENDER_EMAIL=[TO FILL IN]
BREVO_SENDER_NAME=ProCast POS
```

### Step 6: Launch, Create Shortcuts & Verify Hardware
1. *(Recommended)* Double-click **`CREATE-DESKTOP-SHORTCUTS.bat`** to place **"ProCast POS (Local - Silent Auto-Print)"** and **"ProCast POS (Online Cloud - Silent Auto-Print)"** shortcuts on your Windows Desktop.
2. Double-click **`START-POS-LOCAL.bat`** (or the Desktop shortcut). This automatically:
   - Ensures Apache (`80`) and MySQL (`3306`) are running,
   - Starts the background thermal print daemon (`pos-print-agent.ps1`) on **`http://127.0.0.1:9100`**,
   - Launches Chrome/Edge in standalone `--kiosk-printing` mode at:
     ```text
     http://localhost/offline_POS-System/pos_system-main/Offline_Pos_System/?page=dashboard
     ```
   *(Alternative: Run `START-POS.bat` / `start-local.ps1` to use PHP's built-in server at `http://localhost:8000/index.php`.)*
3. **Default Admin Login**:
   - **Username:** `admin`
   - **Password:** `admin123`
   *(Cashier/Staff accounts have no hardcoded default — create them in **Settings → Users**.)*
4. **Verify Thermal Printer & Cash Drawer**:
   - Visit `http://127.0.0.1:9100/status` to confirm the print agent is online (`POS-58` / `XP-58`, or automatic text-preview test mode saved under `receipt-previews/` if no physical printer is attached).
   - Open **Hardware Devices & Diagnostics** inside ProCast to run **Test Print**, **Kick Drawer**, **Test Camera**, **Test Label**, and **USB Scanner** verification.

---

## 🚀 Key System Features

### 1. 💳 Cashier POS Terminal & Checkout
- **Instant Product Search & Filter**: Real-time barcode/keyword search, category filter pills, and stock indicators.
- **No-Mouse Keyboard Shortcuts** *(press `?` anytime to view)*:
  - Global: `Space` / `F2` (Open Cart), `V` (Void Order), `N` (New Product), `D` (New Delivery), `?` (Help), `Esc` (Close modal).
  - Cart Modal: `↑` / `↓` (Navigate lines), `←` / `→` (Adjust qty), `0–9` (Direct qty), `Enter` (Pay / Confirm cash), `H` (Hold order), `E` (Recall held carts), `C` (Clear cart), `X` (Exit cart).
- **Post-Sale Void & Audit Slip**: Owner-password-authorized partial or full order voids, inventory restoration, drawer kick, and enlarged bold strikethrough void receipts.
- **Shift Lifecycle ("No Count, No Transaction")**: Mandatory opening cash denomination float count, mid-shift Cash In/Out logs, and Z-Read closing reconciliation with variance reporting.

### 2. 📷 Barcode Scanning & Hardware Integration
- **USB / Bluetooth HID Handheld Scanner**: Auto-detects rapid scanner bursts (`avgGap < 50ms`) without needing cursor focus, including `ORD-XXXXXX` receipt scan-to-void.
- **Draggable Camera Scanner**: Multi-engine `BarcodeDetector` + `ZXing-js` + `jsQR` scanner with front/back switch and torch toggle.
- **Code128 Label Generator**: Multi-preset barcode sticker sheets via `JsBarcode`.
- **Thermal Printing & Cash Drawer**: Silent ESC/POS via `pos-print-agent.ps1` (`127.0.0.1:9100` → `winspool.drv`), `--kiosk-printing`, and QZ Tray fallback. *(Note: Browser `navigator.serial` / `navigator.usb` APIs are `[TO FILL IN / Not Implemented in Current Codebase]`.)*

### 3. 📦 Multi-Unit Warehouse & FEFO Expiration Alerts
- **Packaging Hierarchy**: Piece, Bundle/Pack, and Case conversions across Store Shelf (`store_quantity`) and Warehouse (`warehouse_quantity`).
- **FEFO Lot Depletion**: Batches consume oldest/soonest-expiring stock first (`expiry_date ASC, fefo_seq ASC, batch_uid ASC`).
- **Expiration & Low-Stock Alerts**: `get_alert_products` powers **Daily** (expired), **Weekly** (within 7 days), and **Monthly** (within 30 days) Warehouse warning banners with `+ Quick Restock` and SheetJS `.xlsx` export.

### 4. 🧠 Analytics, Forecasting & Market Basket Analysis
- **Sales & Inventory Demand Forecasting (`ForecastingService.php`)**: Hybrid Cloud ARIMA (`https://pos-ml-api.onrender.com`) + trailing 7d/30d SKU velocity + offline 7-day WMA + Day-of-Week seasonality fallback (`92.79%` accuracy / `7.33%` MAPE / `7.21%` WAPE / `₱112.94` MAE / `₱130.80` RMSE on an 80/20 100-day retail backtest via `forecast_accuracy_test.php`).
- **Market Basket Analysis**: Local Apriori (`get_basket_analysis` — Support, Confidence, Lift) plus ML `/recommend` combos (`get_ml_basket_analysis` / `get_combo_recommendations`).

---

## 🔑 Admin, Super Admin & User Credentials Summary

| Role | Username / Email | Password | Account Status / Notes |
| :--- | :--- | :--- | :--- |
| **Platform Super Admin** | `[Verify / Set in Database or Seeder]` (`SUPERADMIN_EMAIL`) | `[Verify / Set in Database or Seeder]` (min 12 chars) | Created via CLI only: `php platform-admin/seed_super_admin.php` (requires `APP_ENV=production` & `ENABLE_SUPER_ADMIN=true`). Optional TOTP 2FA. |
| **Default Store Owner / Admin** | `admin` (email defaults to `BREVO_SENDER_EMAIL` if set) | `admin123` | Auto-seeded (`role = 'owner'`, `store_id = 1`, `ACTIVE`). Change in production. |
| **Self-Registered Store Owner** | `[Verify / Set in Database or Seeder]` (`?page=signup`) | `[Verify / Set in Database or Seeder]` | Starts `PENDING` (`pending_approval`) → 7-day `TRIAL` on Super Admin approval → `LOCKED` until 6-digit unlock code is verified. |
| **Cashier / Staff Account** | `[Verify / Set in Database or Seeder]` (No default seeded) | `[Verify / Set in Database or Seeder]` | Created in **Settings → Users**. Starts `PENDING` → `ACTIVE` with a 6-digit first-login activation code (7-day TTL) emailed via Brevo. |

---

## 📧 Email & SMS Configuration

- **Email (Brevo Transactional API v3 — Implemented)**: Configure `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, and `BREVO_SENDER_NAME` in `.env.local` or Render Environment Variables. Powers password resets (`?page=forgot`), store approval/rejection notices, staff 6-digit activation codes (CC'd to owner), owner trial-unlock codes, 24h pending reminders, and offline pairing requests (`cloud_pair_request`). Remember to authorize your outbound server IP in Brevo (`https://app.brevo.com/security/authorised_ips`).
- **SMS Gateway (`[TO FILL IN]` — Not Implemented in Current Codebase)**: No SMS provider (Semaphore/Twilio/Vonage) exists in the codebase yet; access codes use Brevo Email + Super Admin encrypted reveal (`code_cipher`). Planned variables: `SMS_PROVIDER`, `SMS_API_KEY`, `SMS_SENDER_ID`, `SMS_WEBHOOK_URL` (`[TO FILL IN]`).

---

## ☁️ Cloud Deployment (Render + Supabase)

1. **Supabase PostgreSQL**: Copy your Session Pooler URI (`postgresql://postgres:[PASSWORD]@db.[PROJECT-REF].supabase.co:5432/postgres?sslmode=require`) into `DATABASE_URL`.
2. **PostgreSQL Super Admin Migrations & Seeder** *(run once against production DB)*:
   ```bash
   php platform-admin/migrate.php
   SUPERADMIN_EMAIL="you@domain.com" SUPERADMIN_NAME="Platform Admin" php platform-admin/seed_super_admin.php
   ```
3. **Render Docker Web Service (`render.yaml` + `Dockerfile`)**:
   - Mount Persistent Disk at **`/var/www/html/uploads`** (`1 GB`) for product images and verification documents.
   - Set Environment Variables: `DATABASE_URL`, `SYNC_TOKEN` (64-hex random string matching your local `.env.local`), `APP_ENV=production`, `ENABLE_SUPER_ADMIN=true`, `PLATFORM_ENC_KEY` (base64 32-byte key), `PLATFORM_SESSION_PATH=/tmp/procast_super_sess`, `PLATFORM_TIMEZONE=Asia/Manila`, `BREVO_API_KEY`, `BREVO_SENDER_EMAIL`, `BREVO_SENDER_NAME`.

---

## 📄 License & Attribution

Developed by **Arnolfo Reyes Asidoy Jr.**  
Licensed for production use and distribution within commercial POS environments.
