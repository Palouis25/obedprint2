# ObedPrint: online printing and stationery ordering system

Customers register, upload documents for printing, get a server-calculated price estimate, order stationery, and track
orders. Staff manage orders, prices, stock, payments (recorded manually, pay-at-shop) and reports.
No online payments, no delivery management (first release scope).

**Stack:** HTML5, CSS3, vanilla JavaScript + PHP 8.1+ (Vercel's community runtime uses PHP 8.5) + MySQL/MariaDB + private Vercel Blob storage.

```
Browser ──► Frontend (static files)           frontend/  → Vercel in production, Apache/XAMPP locally
              │  fetch /api/...  (cookies + CSRF header)
              ▼
            PHP API    api/index.php             → Vercel PHP Function, XAMPP locally
              │  PDO
              ▼
            Managed MySQL + private Vercel Blob uploads
```

Vercel does not provide an official PHP runtime. This project uses the community `vercel-php@0.9.0` runtime to run the existing
PHP API as a Vercel Function. Sessions and application data live in MySQL; customer documents upload directly to private Vercel
Blob storage, avoiding Vercel Function request-size limits and ephemeral filesystem storage. The database and Blob store must be
provisioned and connected before deployment.

## Project layout

| Path | Purpose |
|---|---|
| `frontend/` | Static site (hash-routed single-page app): `index.html`, `config.js`, `assets/css`, `assets/js` (+ `views/`) |
| `backend/public/` | PHP front controller (`index.php`) and local Apache rules |
| `backend/src/` | `Core/` (router, session, CSRF, auth, validation, DB), `Services/` (pricing, orders, uploads, reports), `Controllers/` |
| `api/` | Vercel PHP Function entry point and private Blob upload-token endpoint |
| `backend/bin/` | CLI tools: `create-admin.php`, `purge-old-files.php` |
| `backend/storage/` | Local-only private uploads and logs (gitignored; Vercel uses Blob and stderr) |
| `backend/tests/` | `unit.php`, `integration.php`, `reset-db.php` |
| `database/` | `schema.sql`, `seed.sql` (SAMPLE data only), and Vercel storage migration |
| `scripts/build.mjs` | Builds `frontend/` into `dist/` for Vercel (API config, Blob client bundle, CSP) |
| `tests/frontend/` | Browser-like end-to-end test (jsdom) |
| `vercel.json`, `package.json` | Vercel configuration and scripts |

---

## 1. Local setup with XAMPP (Windows paths; macOS/Linux are analogous)

Requirements: XAMPP with **Apache and MySQL (MariaDB)**, PHP 8.1+ (XAMPP 8.1+ ships this). The PHP extensions `pdo_mysql`,
`mbstring`, `fileinfo` must be enabled (they are by default); `zip` is recommended (validates .docx files).

1. **Copy or clone the project** to `C:\xampp\htdocs\obedprint` so that `C:\xampp\htdocs\obedprint\backend` exists.
2. **Start Apache and MySQL** in the XAMPP Control Panel.
3. **Create the database and import the schema and sample data** (Command Prompt, from `C:\xampp\htdocs\obedprint`):
   ```bat
   C:\xampp\mysql\bin\mysql -u root -e "CREATE DATABASE obedprint CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   C:\xampp\mysql\bin\mysql -u root obedprint < database\schema.sql
   C:\xampp\mysql\bin\mysql -u root obedprint < database\seed.sql
   ```
   (Or use phpMyAdmin: create `obedprint`, then Import `schema.sql` and `seed.sql`.)
   `schema.sql` **drops and recreates** every table; never run it on a database that holds real data.
4. **Configure the backend:** copy `backend\.env.example` to `backend\.env`. The defaults match a fresh XAMPP
   (`DB_USER=root`, empty password, `DB_NAME=obedprint`). For anything beyond local testing, create a dedicated MySQL user.
5. **Create the administrator** (no default admin exists; password min. 12 characters):
   ```bat
   C:\xampp\php\php.exe backend\bin\create-admin.php --name="Your Name" --email=you@example.com
   ```
6. **Open the site:** <http://localhost/obedprint/frontend/>  
   **Admin login:** <http://localhost/obedprint/frontend/#/admin/login>  
   **API health check:** <http://localhost/obedprint/backend/public/api/health>

`frontend/config.js` already points at `/obedprint/backend/public/api` (same origin as the frontend), so nothing needs editing.
The `.htaccess` files in the project root, `frontend/`, `backend/` and `backend/public/` make sure only the frontend and
`backend/public` can be reached by URL (`.env`, source code, `storage/`, `database/` return 403). This needs
`AllowOverride All` (the XAMPP default for `htdocs`) and `mod_rewrite` (enabled in XAMPP).

**Upload limits:** the app limit is *Admin > Settings > Maximum upload size*. PHP's own limits (`upload_max_filesize`,
`post_max_size` in `C:\xampp\php\php.ini`) must be at least as large. XAMPP defaults to 40M.

**Troubleshooting:** an "service temporarily unavailable" banner means the API is unreachable. Check the health URL above, the
`backend\.env` database values, and that MySQL is running. Application errors are logged in `backend/storage/logs/`.

### Alternative without Apache (any OS with PHP)
```bash
php -S 127.0.0.1:8000 -t backend/public           # API at http://127.0.0.1:8000/api/...
# in frontend/config.js use:  apiBase: "http://127.0.0.1:8000/api"   and in backend/.env:  ALLOWED_ORIGINS=http://127.0.0.1:5500
# serve frontend/ with any static server, e.g. VS Code Live Server on port 5500
```

## 2. Configuration reference (`backend/.env` or real environment variables)

| Variable | Default | Meaning |
|---|---|---|
| `DB_HOST` `DB_PORT` `DB_NAME` `DB_USER` `DB_PASS` | `127.0.0.1` `3306` `obedprint` `root` (empty) | MySQL connection |
| `DB_SSL_CA` | empty | CA certificate path if your MySQL provider requires TLS |
| `UPLOAD_DIR` | `backend/storage/uploads` | Local-only private document storage. Vercel uploads use private Blob storage instead |
| `BLOB_READ_WRITE_TOKEN` | — | Vercel Blob store token; required for Vercel uploads and downloads |
| `OBEDPRINT_INTERNAL_TOKEN` | — | Shared secret for private PHP/Node upload registration and download signing |
| `LOG_CHANNEL` / `LOG_DIR` | `file` / `backend/storage/logs` | `stderr` logs to the server error log instead |
| `SESSION_SECURE` | `auto` | `true` in production (HTTPS only cookies) |
| `SESSION_SAMESITE` | `Lax` | `None` only for direct cross-site API calls (see Deployment) |
| `SESSION_LIFETIME_MINUTES` / `ADMIN_IDLE_MINUTES` | `120` / `30` | Idle session timeouts |
| `ALLOWED_ORIGINS` | empty | Comma-separated frontend origins allowed to call the API (production frontend URL) |
| `TRUST_PROXY` | `false` | `true` only behind a trusted reverse proxy (reads `X-Forwarded-*`) |
| `APP_DEBUG` | `false` | Never `true` in production |

Business information (shop name, address, phone, hours, policies, currency symbol, upload size and file types, stock policy, payment
methods, reference prefix, file retention) is configured in the database and edited in **Admin > Settings**; prices, services,
finishing, paper sizes and products in **Admin > Services & pricing** and **Stationery & stock**.

## 3. Production deployment

You need a managed MySQL database and a private Vercel Blob store attached to the Vercel project. The PHP API and frontend are deployed together on Vercel.

### a) Provision storage
Create a MySQL 8/MariaDB database with a dedicated application user and TLS enabled. It must accept connections from Vercel Functions.
For a new database, import `database/schema.sql` then `database/seed.sql`; the seed data is placeholder content to replace in Admin.
For an existing database, run `database/vercel-storage-migration.sql` instead—do not re-import `schema.sql`, which drops tables.
Attach a **private** Vercel Blob store to this project. The database stores orders, accounts, sessions and file metadata; document
contents remain in Blob and are only downloaded after the API checks the signed-in customer or staff permissions. Downloads use
short-lived signed Blob URLs, so large files do not pass through a Vercel Function response.

### b) Deploy on Vercel
1. Import the repository in Vercel with Framework Preset **Other** and the repository root as the project root.
   The included `vercel.json` builds `dist/`, deploys the PHP API through `vercel-php@0.9.0`, and routes `/api/*` to it.
2. Set `API_BASE_URL=/api` and add these environment variables to Vercel (Production, Preview and Development as needed):
   `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `BLOB_READ_WRITE_TOKEN`,
   `OBEDPRINT_INTERNAL_TOKEN`, `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE=true`,
   `SESSION_SAMESITE=Lax`, `TRUST_PROXY=true`, and `LOG_CHANNEL=stderr`.
   Set `DB_SSL_CA` if the database provider requires a CA file. Keep all credentials in Vercel, never in source control.
3. Generate `OBEDPRINT_INTERNAL_TOKEN` with `openssl rand -hex 32` and use the exact same value in the PHP and Node Function environments.
   `BLOB_READ_WRITE_TOKEN` is available after attaching the private Blob store.
4. Redeploy after setting environment variables. Verify `https://<your-project>.vercel.app/api/health` returns
   `{"ok":true,"data":{"status":"ok",...}}`, then test registration, login, a document upload, customer download, and staff download.
5. Create the initial admin using `php backend/bin/create-admin.php` from a trusted local machine configured to connect to the production
   database, or from a Vercel-supported one-off command environment. Do not expose admin credentials in deployment logs.

The PHP runtime is community-maintained, not an official Vercel runtime. Local XAMPP still uses its existing PHP/MySQL and filesystem
upload path; Vercel production uses managed MySQL and private Blob storage.

## 4. Tests

```bash
npm install                                  # once (installs the Blob SDK, esbuild and jsdom)
php backend/tests/unit.php                   # 46 unit tests: pricing maths, validation, upload checks, routing
# Backend + frontend integration tests need an EMPTY throw-away database whose name contains "test":
mysql -u root -e "CREATE DATABASE obedprint_test CHARACTER SET utf8mb4"
export TEST_DB_NAME=obedprint_test TEST_DB_USER=root TEST_DB_PASS=
php backend/tests/integration.php            # 155 API checks against a real PHP server and database
npm run test:frontend                        # 62 UI checks: the real frontend code driving the live API
```
(`schema.sql` is re-imported by the tests, which **destroys data** in that database.)

## 5. Security measures

- Passwords hashed with `password_hash` (bcrypt/argon default); login throttling (5 failures/15 min per account+IP) stored in the database.
- PDO prepared statements everywhere (emulation off); server-side validation of every field; all output escaped (frontend uses an auto-escaping template helper).
- CSRF token required on every state-changing request; strict origin checks; sessions in the database, HttpOnly + SameSite cookies, ID regeneration on login, idle timeouts (admin 30 min).
- Role-based authorization on every route; customers only ever query rows with their own `customer_id` (other customers' orders/files return 404).
- Uploads: allow-listed extensions, MIME + magic-byte checks, size limit, randomized private Blob paths on Vercel (private files outside the web root locally), downloaded only after an ownership/role check using short-lived signed URLs. Admin downloads are logged.
- Prices, totals and stock are always computed/checked on the server inside transactions with row locks; browser values are never trusted.
- Security headers on API responses; strict CSP on the built frontend (no inline scripts or styles).

## 6. Before launch: what still needs real information

Everything in `database/seed.sql` is a **placeholder** (sample prices, services, products, upload limit 5 MB, file types, `D` currency symbol).
Shop address, phone, WhatsApp, email, opening hours, collection/payment policy and turnaround text are **blank** until entered in
*Admin > Settings*. Also decide: final services and prices (per page vs per sheet, minimum charges), accepted file types and size,
when stock is deducted (submission vs confirmation), payment methods to record, file retention period, cancellation/refund policy, privacy
notice and terms text, domain names, hosting accounts, who owns the GitHub/Vercel/database accounts, and backup responsibility.

## 7. Known limitations (first release)

- No email/SMS notifications and no password reset (needs an email provider decision). Admin password reset: `create-admin.php --reset-password`.
- No malware scanning of uploads (only type/content validation); staff should open documents in their normal, updated tools.
- Page counts are entered by the customer; staff verify them and may adjust the final price (the customer sees the change and reason).
- Product images are links (`https://` or a site path); there is no image upload. Customers are not editable by admins yet.
- Backups are not automated: configure database backups and a recovery/retention plan for the Vercel Blob store.
