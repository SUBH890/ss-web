RENDERX COMPLETE WEBSITE PACKAGE

IMPORTANT: index.html is the customer-facing homepage. This package also includes a PHP + MySQL backend foundation and admin dashboard. HTML alone cannot securely process payment, protect downloads, save products, or track customers.

LOCAL PHP TESTING:
- Do not open index.html directly as file://. That bypasses PHP, so api.php is returned as source text and product/category requests cannot work.
- Install PHP 8.1+ with PDO MySQL and cURL extensions, create config.php from config.example.php, and configure a reachable MySQL database.
- From this project directory, run `php -S 127.0.0.1:8000`; then open http://127.0.0.1:8000/ in a browser. This built-in server is for local development only.
- Import schema.sql (fresh install) or apply the migrations in order to an existing database. The site deliberately does not invent products when the database is empty or unavailable.

INSTALL ON HOSTINGER (PHP hosting):
1) Upload and extract all files into public_html. Keep index.html in the root.
2) Create a MySQL database and user in Hostinger.
3) Import schema.sql using phpMyAdmin.
4) Copy config.example.php to config.php and enter database credentials and the HTTPS site URL. Keep config.php private and never commit real credentials.
5) Make sure PHP 8.1+ and the cURL extension are enabled. Set upload_max_filesize and post_max_size to suit your largest product file (example 512M).
6) Open https://yourdomain.com/setup-admin.php once, create a strong admin password (12+ chars), then DELETE setup-admin.php immediately.
7) Open /admin/login.php and sign in.
8) Upload products and private digital files from Admin.

PHASE 2 PRODUCT + CATEGORY MANAGEMENT:
- For a fresh install: import the updated schema.sql, then run migrations/phase2-sample-products.sql once.
- For an existing install: make a database backup first, run migrations/phase2-products-categories.sql once, then run migrations/phase2-sample-products.sql. Do not rerun the ALTER migration.
- The sample seed uses unique sample keys and INSERT IGNORE, so rerunning it will not duplicate or overwrite edited sample records, even if a sample slug was changed.
- Existing categories and product assignments are preserved. The new exact category names are added only when their unique name/slug is not already present; similar legacy categories remain unchanged.
- Eight clearly marked SAMPLE records are inserted as drafts with no preview images or download files. Replace their sample text/prices/terms and upload real assets before publishing.
- Configure the store currency using the currency setting in config.php. It defaults to USD to match the existing schema and storefront.
- Category image uploads are not implemented because the current category model has no image workflow.

PHASE 3 ORDERS, PAYMENTS + DOWNLOADS:
- The detected provider is PayPal. This code uses PayPal Orders v2, server-side capture verification and PayPal's webhook-signature verification endpoint. No other provider is enabled.
- For a fresh database, import the updated schema.sql; do not run the Phase 3 migration.
- For an existing database, back it up first. Ensure Phase 2 migration is already applied, then run migrations/phase3-orders-downloads.sql once. This migration adds webhook idempotency records, download-attempt analytics, indexes and a checkout rate-limit table, and backfills existing successful download records. It does not create fake payments or orders.
- Configure paypal.client_id, paypal.secret, paypal.webhook_id and paypal.mode in the private config.php. Start with PayPal sandbox credentials and mode=sandbox. Checkout stays disabled unless the credentials, HTTPS site_url, cURL and webhook ID are present.
- In the matching PayPal sandbox app, register the public HTTPS webhook URL https://YOUR-DOMAIN/paypal-webhook.php and subscribe to PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.DENIED, PAYMENT.CAPTURE.REFUNDED and CHECKOUT.ORDER.VOIDED. Copy that webhook's ID into paypal.webhook_id. Use the live app's separate credentials and webhook ID only after sandbox tests pass.
- The customer return page does not trust a redirect as proof of payment: it calls PayPal server-to-server, captures the approved order and checks the internal order reference, amount, currency and capture status. The signed webhook independently verifies with PayPal and is idempotent. Do not manually mark orders paid.
- A secure download form appears on the same checkout browser session only after verified payment. The file remains in storage/private. The token is time-limited, stored hashed in the database, and scoped to the order. Download expiry and request limits use download_expiry_hours and max_downloads_per_order. Verified PayPal refunds revoke download access.
- Downloads now require POST so bearer tokens are not placed in URLs and exposed to browser history or hosting access logs. Legacy download links containing query-string tokens are rejected; customers using an old link must contact support.
- The admin Orders and Download Analytics pages are admin-only. Historical successful downloads are copied into analytics by the migration; new successes and failures are recorded by the server. IP addresses are not displayed; a one-way hash is stored. Update privacy.html and set a data-retention policy for your jurisdiction before launch.
- Authenticated email delivery is NOT implemented. The smtp config entries are placeholders and are not used; no order email is sent. A maintained authenticated SMTP integration and real SMTP credentials are still required before email delivery can be enabled.
- Payments are NOT LIVE until sandbox credentials, webhook registration and the end-to-end sandbox suite are configured and tested. No sandbox credentials or configured database were present during this implementation.

ADMIN SECURITY FOUNDATION:
- Admin sessions use HttpOnly/SameSite cookies, Secure cookies over HTTPS and a 30-minute idle timeout by default. Change admin_session_timeout_seconds in config.php to adjust the timeout.
- Five consecutive incorrect passwords for an existing admin account trigger a 24-hour lockout. Attempt state is stored in storage/private/admin-login-attempts.json; keep this directory writable by PHP and inaccessible from the web.
- Admin login, product upload, product hiding and logout use CSRF tokens. Product hiding now requires POST.
- setup-admin.php becomes unavailable after the first admin is created. Delete it from the server immediately after setup.

CURRENT IMPLEMENTATION STATUS:
- Homepage category/product lists now come from active database records. Admin product management supports search, filters, editing, safe deletion, drafts, publishing, availability, preview/gallery assets and SEO fields.
- Product and download files remain in storage/private with direct web access denied. Existing order-associated product records are hidden rather than hard-deleted so past customer downloads remain available.
- The PayPal integration is implemented but fail-closed and not live until the configuration and sandbox tests above are complete. With credentials missing, checkout creates no order and customer download access remains locked.
- Admin orders and download analytics are implemented. Refunds must be performed in the PayPal dashboard; the verified webhook updates the order state and revokes access.
- Authenticated SMTP sending is not wired up. Do not configure production email expectations until a trusted SMTP library and delivery tests are added.
- Edit support email, WhatsApp/Discord links, legal policies and brand details before launch.
- Test PayPal sandbox order creation, captures, invalid signatures, amount/currency mismatches, duplicate events, failed/cancelled orders, downloads and refunds before switching to live.

SECURITY:
- Keep config.php private. Do not put paid files in public_html directly; this package stores them in storage/private and blocks direct web access.
- Enable HTTPS. Keep regular database and file backups.
- Do not share admin credentials.
