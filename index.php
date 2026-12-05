<?php
// ══════════════════════════════════════════════════
//  Upload ONLY this one file. Visit it in browser.
//  Made by Arnolfo Reyes Asidoy Jr.
// ═══════════════════════════════════════════════════

// ── DEFENSE-IN-DEPTH: SERVER & SENSITIVE PATH SHIELD ──
ini_set('display_errors', '0');
ini_set('log_errors', '1');
@header_remove('X-Powered-By');
date_default_timezone_set('Asia/Manila');

$__reqUri = $_SERVER['REQUEST_URI'] ?? '';
$__rawPath = parse_url($__reqUri, PHP_URL_PATH) ?? '';
if (preg_match('#(?:^|/)\.(?:env|git|agents|htaccess)#i', $__rawPath) || preg_match('#\.(?:bak|backup|sql|log|ini|conf|sh|bat|ps1|vbs)$#i', $__rawPath)) {
    http_response_code(403);
    echo '403 Forbidden';
    exit;
}

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-XSS-Protection: 1; mode=block');
header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
$__isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if ($__isHttps) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// ── OUTPUT COMPRESSION ──
// REMOVED: a prior version manually gzip-compressed every response here via
// ob_start('ob_gzhandler') for speed. On Render specifically, the platform's
// own proxy layer ALSO gzip-compresses responses whenever the browser sends
// "Accept-Encoding: gzip" — which is every browser, always. With both layers
// compressing, the response left this app compressed once, then got
// compressed a SECOND time on the way out, and the browser (which only
// decompresses once) received corrupted, unparseable bytes. Every apiGet()/
// apiPost() call in the app does `await r.json()` on the response, so that
// corruption made EVERY API call fail — the exact "everything stuck at —,
// with a 'could not reach the server' toast" symptom. Render's edge
// compression already covers what this was trying to do, so it's simply not
// needed on this host — do not re-add it here unless you've confirmed the
// host does NOT already compress responses itself.

// ── LOCAL ENVIRONMENT LOADER (.env.local / .env) ──
(function () {
    foreach ([__DIR__ . '/.env.local', __DIR__ . '/.env'] as $f) {
        if (is_file($f) && is_readable($f)) {
            $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v);
                if ((str_starts_with($v, '"') && str_ends_with($v, '"')) || (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
                    $v = substr($v, 1, -1);
                }
                if ($k !== '' && (getenv($k) === false || getenv($k) === '')) {
                    putenv("{$k}={$v}");
                    $_ENV[$k] = $v;
                    $_SERVER[$k] = $v;
                }
            }
            break;
        }
    }
})();

// ── DATABASE CONFIG (edit these 4 lines) ──
define('DATABASE_URL', getenv('DATABASE_URL') ?: '');
// Fails closed on purpose. This used to fall back to the literal string
// 'procast_sync_key', which is published in .env.example and in the schema
// seed -- so "the operator forgot to configure it" and "anyone on the internet
// can sync as this store" were the SAME configuration, with no warning either
// way. An unset SYNC_TOKEN now genuinely means no token: syncTokenIsSecure()
// returns false and every sync endpoint refuses the request instead of
// guessing.
define('SYNC_TOKEN', trim((string)getenv('SYNC_TOKEN')));

// Minimum length for a real sync secret. 32 hex chars = 128 bits of entropy,
// which is what `php -r "echo bin2hex(random_bytes(32));"` produces.
define('MIN_SYNC_TOKEN_LENGTH', 32);

/**
 * Is the configured SYNC_TOKEN strong enough to authenticate a sync with?
 *
 * Rejects the three configurations that used to look valid:
 *   - unset / empty        -> the old code silently substituted 'procast_sync_key'
 *   - literally that value -> published in .env.example, the schema seed and
 *                             this repository, so it is public knowledge
 *   - shorter than the minimum -> too weak to be a real secret
 *
 * Callers must REFUSE the request when this returns false. There is
 * deliberately no "fall back to a default" path left anywhere.
 */
function syncTokenIsSecure(?string $token = null): bool
{
    $t = $token ?? (defined('SYNC_TOKEN') ? (string)SYNC_TOKEN : '');
    $t = trim($t);
    if ($t === '' || $t === 'procast_sync_key') {
        return false;
    }
    // Reject unfilled placeholders explicitly. Several of them are longer than
    // MIN_SYNC_TOKEN_LENGTH, so a length check alone would happily authenticate
    // against a literal that ships in .env.example.
    foreach (['REPLACE_WITH', 'PASTE_YOUR', 'YOUR_', 'CHANGE_ME', 'CHANGEME', 'EXAMPLE', 'TODO', 'XXXX'] as $marker) {
        if (str_contains(strtoupper($t), $marker)) {
            return false;
        }
    }
    return strlen($t) >= MIN_SYNC_TOKEN_LENGTH;
}

/**
 * Confirm the three sync-critical UNIQUE constraints really exist in the database.
 *
 * The DDL that creates them is best-effort: on a legacy database with duplicate
 * cloud_uids the ALTER fails, and until now that failure was swallowed, leaving
 * the ledger with no uniqueness guarantee and nothing to indicate it. This asks
 * the engine's own catalogue instead of trusting that the ALTER worked.
 *
 * MySQL and PostgreSQL expose index metadata completely differently, so each is
 * queried the way that engine expects. A missing constraint is reported as a
 * human-readable problem string; an empty array means all three are present.
 *
 * @return string[] One entry per missing constraint.
 */
function verifyUidConstraints(PDO $db, string $driver = ''): array
{
    if ($driver === '') {
        try {
            $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable $e) {
            $driver = '';
        }
    }

    $expected = [
        'deliveries' => 'uniq_deliveries_cloud_uid',
        'batches'   => 'uniq_batches_batch_uid_product',
        'warehouse' => 'uniq_warehouse_cloud_uid',
    ];

    $missing = [];
    foreach ($expected as $table => $constraint) {
        $found = false;
        try {
            if ($driver === 'mysql') {
                // information_schema is reliable across MySQL/MariaDB versions and
                // unlike SHOW INDEX cannot emit a warning-as-error on some hosts.
                $st = $db->prepare(
                    "SELECT COUNT(*) FROM information_schema.STATISTICS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?"
                );
                $st->execute([$table, $constraint]);
                $found = ((int)$st->fetchColumn()) > 0;
            } elseif ($driver === 'pgsql') {
                $st = $db->prepare(
                    "SELECT COUNT(*) FROM pg_constraint
                      WHERE conrelid = to_regclass(?) AND conname = ? AND contype = 'u'"
                );
                $st->execute([$table, $constraint]);
                $found = ((int)$st->fetchColumn()) > 0;
            } else {
                // Unknown dialect (e.g. SQLite): fall back to attempting a probe
                // query that would fail if the constraint were absent.
                try {
                    $db->query("SELECT 1 FROM {$table} LIMIT 1");
                    $found = true;   // cannot introspect; do not raise a false alarm
                } catch (\Throwable $e) {
                    $found = false;
                }
            }
        } catch (\Throwable $e) {
            // Introspection itself failed (missing privilege, locked catalogue).
            // Report it rather than implying the constraint is fine.
            $missing[] = $table . '.' . $constraint . ' (could not verify: ' . $e->getMessage() . ')';
            continue;
        }

        if (!$found) {
            $missing[] = $table . '.' . $constraint;
        }
    }
    return $missing;
}

/**
 * Operator-facing schema health summary: which sync constraints are missing.
 * Used by the Diagnostics surface so a missing constraint is visible in the UI
 * rather than only in a log file nobody reads.
 *
 * @return array{ok:bool, missing:string[], message:?string}
 */
function schemaConstraintHealth(PDO $db, string $driver = ''): array
{
    $missing = verifyUidConstraints($db, $driver);
    return [
        'ok'      => empty($missing),
        'missing' => $missing,
        'message' => empty($missing)
            ? null
            : 'Missing sync uniqueness constraint(s): ' . implode(', ', $missing)
            . '. Sync replay protection is NOT active. This usually means a legacy '
            . 'database contains duplicate cloud_uid values that block the index — '
            . 'de-duplicate them, then reload this page.',
    ];
}

/**
 * Operator-facing explanation for a disabled sync. Actionable on purpose --
 * this is the difference between "sync is broken" and "here is the one line to
 * change, here is how to generate a value".
 */
function syncTokenConfigMessage(): string
{
    return 'Sync is disabled: SYNC_TOKEN is not securely configured on this server. '
        . 'Set SYNC_TOKEN in the environment (Render Dashboard -> Environment) to a random '
        . 'string of at least ' . MIN_SYNC_TOKEN_LENGTH . ' characters, then redeploy. '
        . 'Generate one with: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"';
}
define('DB_HOST', getenv('DB_HOST') ?: '');
define('DB_PORT', getenv('DB_PORT') ?: '5432');
define('DB_NAME', getenv('DB_NAME') ?: '');
define('DB_USER', getenv('DB_USER') ?: '');
define('DB_PASS', getenv('DB_PASS') ?: '');

// Bump this whenever installDB() gets new CREATE/ALTER statements added for
// a future feature (new table, new column, etc.) — that's the ONLY time
// installDB()'s ~100 statements need to actually run again. Forgetting to
// bump this after adding new schema changes means those changes won't take
// effect on an already-deployed database until this number goes up.
//
// 10 -> 11: this online file had added a long run of products columns
// (cloud_uid, store_id, brand, supplier, unit_type, unit_size, image_path,
// low_stock_threshold, promo_*, pack_*, case_*) without ever bumping the
// version. A database that reached version 10 therefore skipped installDB()
// from then on, so those columns were never added -- which is precisely what
// made the sync push of a product fail with "column ... does not exist".
// 11 -> 12: partial indexes for batches, warehouse qty_in, and transaction_items cost_price
define('SCHEMA_VERSION', 12);

// ── BREVO CONFIG (for Forgot Password emails) ──
// Reads from server environment variables (Render Dashboard -> Environment) or local .env
define('BREVO_API_KEY', trim((string)getenv('BREVO_API_KEY')));
define('BREVO_SENDER_EMAIL', trim((string)(getenv('BREVO_SENDER_EMAIL') ?: 'arnolfoasidoy93@gmail.com')));
define('BREVO_SENDER_NAME', trim((string)(getenv('BREVO_SENDER_NAME') ?: 'ProCast')));

// ── SESSION HARDENING ──
// HttpOnly stops any injected/third-party JS from ever reading the session
// cookie via document.cookie (mitigates session theft even if an XSS bug
// exists elsewhere). SameSite=Lax stops the cookie being sent on cross-site
// requests (the core CSRF defense at the transport level) while still
// allowing normal top-level navigation (e.g. clicking a link to this site
// still works, unlike SameSite=Strict which can break password-reset email
// links). Secure is only set when the request actually arrived over HTTPS —
// forcing it unconditionally would break login entirely on a plain-HTTP
// deployment, which matters since free hosts don't always terminate TLS.
// lifetime is 30 days (was 0 = "die with the browser"): a phone lock-screen,
// browser close, or device power-off used to throw the login away. The
// session itself can still be lost server-side (Render wipes disk on
// restart) — the DB-backed remember token below rebuilds it automatically.
// ── PWA MANIFEST, SERVICE WORKER & ICON ROUTING ──
$reqPath = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
$reqPathLower = strtolower($reqPath);

$servePwaIcon = function ($type) {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=604800');
    header('Accept-Ranges: bytes');

    $isMaskable = str_contains($type, 'maskable');
    $is192 = str_contains($type, '192') || str_contains($type, 'apple');
    $targetSize = $is192 ? 192 : 512;
    $targetFile = $targetSize . ($isMaskable ? '-maskable' : '');

    // 1. Direct file match
    $checkPaths = [
        __DIR__ . '/assets/icon-' . $targetFile . '.png',
        __DIR__ . '/icon-' . $targetFile . '.png',
        __DIR__ . '/icons/icon-' . $targetFile . '.png',
        __DIR__ . '/assets/icons/icon-' . $targetFile . '.png',
        __DIR__ . '/assets/icon-' . $targetSize . '.png',
        __DIR__ . '/icon-' . $targetSize . '.png',
        __DIR__ . '/icons/icon-' . $targetSize . '.png',
    ];
    if (str_contains($type, 'apple')) {
        array_unshift($checkPaths, __DIR__ . '/assets/apple-touch-icon.png', __DIR__ . '/apple-touch-icon.png', __DIR__ . '/icons/apple-touch-icon.png');
    }

    foreach ($checkPaths as $p) {
        if (file_exists($p) && filesize($p) > 0) {
            header('Content-Length: ' . filesize($p));
            readfile($p);
            exit;
        }
    }

    // 2. Fallback to assets/default-logo.png
    $srcLogo = __DIR__ . '/assets/default-logo.png';
    if (!file_exists($srcLogo)) {
        $srcLogo = __DIR__ . '/assets/pos_system-main/pos_system-main/assets/default-logo.png';
    }

    if (file_exists($srcLogo) && filesize($srcLogo) > 0) {
        if ($targetSize === 512 && !$isMaskable) {
            header('Content-Length: ' . filesize($srcLogo));
            readfile($srcLogo);
            exit;
        }

        // Resize / pad dynamically with GD if available
        if (function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor')) {
            $raw = @file_get_contents($srcLogo);
            if ($raw) {
                $im = @imagecreatefromstring($raw);
                if ($im) {
                    $sw = imagesx($im);
                    $sh = imagesy($im);
                    $dst = imagecreatetruecolor($targetSize, $targetSize);

                    if ($isMaskable) {
                        $bg = imagecolorallocate($dst, 10, 22, 40); // #0a1628
                        imagefilledrectangle($dst, 0, 0, $targetSize, $targetSize, $bg);
                        $scale = 0.78;
                        $dw = (int)($targetSize * $scale);
                        $dh = (int)($targetSize * $scale);
                        $dx = (int)(($targetSize - $dw) / 2);
                        $dy = (int)(($targetSize - $dh) / 2);
                        imagealphablending($dst, true);
                        imagecopyresampled($dst, $im, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);
                    } else {
                        imagealphablending($dst, false);
                        imagesavealpha($dst, true);
                        $trans = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                        imagefilledrectangle($dst, 0, 0, $targetSize, $targetSize, $trans);
                        imagealphablending($dst, true);
                        imagecopyresampled($dst, $im, 0, 0, 0, 0, $targetSize, $targetSize, $sw, $sh);
                    }

                    imagedestroy($im);
                    imagepng($dst);
                    imagedestroy($dst);
                    exit;
                }
            }
        }

        header('Content-Length: ' . filesize($srcLogo));
        readfile($srcLogo);
        exit;
    }

    // 3. Fallback transparent pixel
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    exit;
};

if ((isset($_GET['pwa']) && $_GET['pwa'] === 'manifest') || str_ends_with($reqPathLower, '/manifest.json') || str_ends_with($reqPathLower, '/manifest.webmanifest')) {
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: public, max-age=86400');
    if (file_exists(__DIR__ . '/manifest.json')) {
        readfile(__DIR__ . '/manifest.json');
    } else {
        echo json_encode([
            "id" => "/?source=pwa",
            "name" => "ProCast - POS & Inventory System",
            "short_name" => "ProCast",
            "start_url" => "./?source=pwa",
            "scope" => "./",
            "display" => "standalone",
            "display_override" => ["standalone", "minimal-ui"],
            "orientation" => "any",
            "background_color" => "#0a1628",
            "theme_color" => "#0a1628",
            "icons" => [
                ["src" => "icon-192.png", "sizes" => "192x192", "type" => "image/png", "purpose" => "any"],
                ["src" => "icon-192-maskable.png", "sizes" => "192x192", "type" => "image/png", "purpose" => "maskable"],
                ["src" => "icon-512.png", "sizes" => "512x512", "type" => "image/png", "purpose" => "any"],
                ["src" => "icon-512-maskable.png", "sizes" => "512x512", "type" => "image/png", "purpose" => "maskable"],
                ["src" => "assets/default-logo.png", "sizes" => "512x512", "type" => "image/png", "purpose" => "any"]
            ]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

if ((isset($_GET['pwa']) && $_GET['pwa'] === 'sw') || str_ends_with($reqPathLower, '/sw.js')) {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Service-Worker-Allowed: /');
    header('Cache-Control: no-cache');
    if (file_exists(__DIR__ . '/sw.js')) {
        readfile(__DIR__ . '/sw.js');
    } elseif (file_exists(__DIR__ . '/assets/sw.js')) {
        readfile(__DIR__ . '/assets/sw.js');
    } elseif (file_exists(__DIR__ . '/sw.php')) {
        require __DIR__ . '/sw.php';
    }
    exit;
}

if (isset($_GET['pwa_icon'])) {
    $servePwaIcon((string)$_GET['pwa_icon']);
}
if (isset($_GET['pwa_icon_file'])) {
    $servePwaIcon((string)$_GET['pwa_icon_file']);
}
if (str_ends_with($reqPathLower, 'icon-192-maskable.png')) {
    $servePwaIcon('192-maskable');
}
if (str_ends_with($reqPathLower, 'icon-192.png')) {
    $servePwaIcon('192');
}
if (str_ends_with($reqPathLower, 'icon-512-maskable.png')) {
    $servePwaIcon('512-maskable');
}
if (str_ends_with($reqPathLower, 'icon-512.png')) {
    $servePwaIcon('512');
}
if (str_ends_with($reqPathLower, 'apple-touch-icon.png') || str_ends_with($reqPathLower, 'apple-touch-icon-precomposed.png')) {
    $servePwaIcon('apple');
}
if (str_ends_with($reqPathLower, 'favicon.ico')) {
    $servePwaIcon('192');
}

$__isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
// Manage Cache-Control explicitly below so public landing pages can use bfcache
// while authenticated workspaces and API responses stay strictly uncached.
session_cache_limiter('');
session_set_cookie_params([
    'lifetime' => 30 * 24 * 3600,
    'path'     => '/',
    'secure'   => $__isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

// CSRF token: one per session, generated once and reused for every form/API
// call until the session ends. Verified on every state-changing request (the
// main JSON API dispatcher, plus the login/forgot/reset POST forms below).
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
define('CSRF_TOKEN', $_SESSION['csrf_token']);

// Constant-time check — never use === here, timing differences on a naive
// string comparison can (in theory) leak the token one byte at a time.
function csrfValid(?string $submitted): bool
{
    return is_string($submitted) && $submitted !== '' && hash_equals(CSRF_TOKEN, $submitted);
}

// ── FINANCIAL PRECISION HELPERS (BCMath with high-precision arithmetic) ──
function finAdd(string|float|int $a, string|float|int $b, int $scale = 2): float
{
    if (function_exists('bcadd')) {
        return (float)bcadd(number_format((float)$a, 4, '.', ''), number_format((float)$b, 4, '.', ''), $scale);
    }
    return round((float)$a + (float)$b, $scale);
}

function finSub(string|float|int $a, string|float|int $b, int $scale = 2): float
{
    if (function_exists('bcsub')) {
        return (float)bcsub(number_format((float)$a, 4, '.', ''), number_format((float)$b, 4, '.', ''), $scale);
    }
    return round((float)$a - (float)$b, $scale);
}

function finMul(string|float|int $a, string|float|int $b, int $scale = 2): float
{
    if (function_exists('bcmul')) {
        return (float)bcmul(number_format((float)$a, 4, '.', ''), number_format((float)$b, 4, '.', ''), $scale);
    }
    return round((float)$a * (float)$b, $scale);
}

function finDiv(string|float|int $a, string|float|int $b, int $scale = 2): float
{
    $bf = (float)$b;
    if ($bf == 0.0) return 0.0;
    if (function_exists('bcdiv')) {
        return (float)bcdiv(number_format((float)$a, 4, '.', ''), number_format($bf, 4, '.', ''), $scale);
    }
    return round((float)$a / $bf, $scale);
}

function finRound(string|float|int $val, int $scale = 2): float
{
    return round((float)$val, $scale);
}

// ── PRODUCT PHOTO FILE STORAGE ──
// New uploads are written as real files under /uploads/products/ instead of
// base64 text in the DB — this is what makes get_product_image fast (see that
// endpoint below): the web server just streams bytes off disk, no DB query or
// base64 decode needed. Existing products that still only have image_data
// (the old DB-blob path) are left completely alone and keep working via the
// fallback in get_product_image.
define('UPLOAD_DIR', __DIR__ . '/uploads/products');
define('UPLOAD_URL_BASE', 'uploads/products');
define('UPLOAD_DIR_SHOP', __DIR__ . '/uploads/shop');
define('UPLOAD_URL_BASE_SHOP', 'uploads/shop');

// Validates a data-URI is really a well-formed, allowed-type, reasonably-
// sized image (see saveProductImageFile() below for why this matters) and
// returns the decoded bytes + extension, or null if it fails any check.
// Kept separate from the disk-write step so BOTH call sites (new product,
// and photo replaced on an existing product) can validate first and only
// fall back to DB-blob storage for a genuine disk I/O problem — never for
// an image that failed validation, which must be rejected outright instead.
function decodeValidatedImage(string $dataUri): ?array
{
    if (!preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/', $dataUri, $m)) return null;
    $bytes = base64_decode($m[2], true); // strict mode: reject malformed base64 instead of silently mangling it
    if ($bytes === false || strlen($bytes) < 10) return null;
    // Cap raw upload size (5MB) BEFORE the more expensive getimagesize() call,
    // so a deliberately huge payload can't burn CPU/memory just to get
    // rejected anyway — cheap length check first, expensive parse second.
    if (strlen($bytes) > 5 * 1024 * 1024) return null;
    // The client's declared MIME (from the data: URI prefix) is just a label
    // it typed itself — never trust it alone. getimagesizefromstring()
    // actually parses the file's real header/signature bytes, so this is
    // what stops someone uploading an arbitrary file (or a corrupted/
    // malicious "image" crafted to exploit an image parser downstream) with
    // a spoofed image/png prefix. If it doesn't parse as a real image, or
    // isn't one of the types we actually serve, it's rejected here.
    $info = @getimagesizefromstring($bytes);
    if ($info === false) return null;
    $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $realMime = $info['mime'] ?? '';
    if (!isset($allowedMimes[$realMime])) return null;
    // Cap pixel dimensions too — a tiny file can still decompress into an
    // enormous bitmap (a "decompression bomb") and hang whatever tries to
    // resize/render it later (browser, thumbnail generator, etc.). No
    // legitimate product photo needs to exceed this.
    if (($info[0] ?? 0) > 6000 || ($info[1] ?? 0) > 6000) return null;
    return ['bytes' => $bytes, 'ext' => $allowedMimes[$realMime]];
}

// Writes already-validated image bytes to disk for the given product id.
// Returns the relative path to store in products.image_path, or null only
// for a genuine disk I/O failure (permissions, disk full, etc.) — the
// caller falls back to DB-blob storage in that case, since the bytes
// themselves were already confirmed safe by decodeValidatedImage() above.
function saveProductImageFile(array $validated, int $productId): ?string
{
    if (!is_dir(UPLOAD_DIR)) @mkdir(UPLOAD_DIR, 0755, true);
    if (!is_dir(UPLOAD_DIR)) return null; // couldn't create — caller falls back to DB storage
    // Hardening for a folder that holds user-uploaded content: block PHP execution
    // and directory listing. Checked (and self-healed) on EVERY call, not just when
    // the folder is first created — so an install where this folder already existed
    // from before this hardening was added still gets protected, instead of silently
    // staying unprotected forever.
    if (!is_file(UPLOAD_DIR . '/.htaccess')) {
        @file_put_contents(UPLOAD_DIR . '/.htaccess', "php_flag engine off\nAddHandler cgi-script .php .phtml .php3 .php4 .php5 .pl .py .cgi\nOptions -Indexes -ExecCGI\n");
    }
    if (!is_file(UPLOAD_DIR . '/index.html')) {
        @file_put_contents(UPLOAD_DIR . '/index.html', '');
    }
    // Filename includes a timestamp so replacing a photo automatically busts
    // any long-lived browser/CDN cache (the old file is deleted separately).
    $filename = 'p' . $productId . '_' . time() . '.' . $validated['ext'];
    $path = UPLOAD_DIR . '/' . $filename;
    if (@file_put_contents($path, $validated['bytes']) === false) return null;
    return UPLOAD_URL_BASE . '/' . $filename;
}

// Removes a previously-saved product photo file (called when a photo is
// replaced or the product is deleted), so orphaned files don't pile up.
function deleteProductImageFile(?string $relativePath): void
{
    if (!$relativePath) return;
    // Cloud-hosted photo (a full URL) — delete it from Supabase Storage.
    if (preg_match('#^https?://#', $relativePath)) {
        cloudDestroyImageByUrl($relativePath);
        return;
    }
    $full = __DIR__ . '/' . $relativePath;
    if (is_file($full)) @unlink($full);
}

// Same pattern as saveProductImageFile()/deleteProductImageFile() above, but
// for the single store-wide shop logo (shown on the Login page, the nav bar,
// and as the browser tab favicon). Kept as its own small pair of functions
// rather than overloading the product-image ones, since there's no product
// id involved and only ever one logo file at a time.
function saveShopLogoFile(array $validated): ?string
{
    if (!is_dir(UPLOAD_DIR_SHOP)) @mkdir(UPLOAD_DIR_SHOP, 0755, true);
    if (!is_dir(UPLOAD_DIR_SHOP)) return null;
    if (!is_file(UPLOAD_DIR_SHOP . '/.htaccess')) {
        @file_put_contents(UPLOAD_DIR_SHOP . '/.htaccess', "php_flag engine off\nAddHandler cgi-script .php .phtml .php3 .php4 .php5 .pl .py .cgi\nOptions -Indexes -ExecCGI\n");
    }
    if (!is_file(UPLOAD_DIR_SHOP . '/index.html')) {
        @file_put_contents(UPLOAD_DIR_SHOP . '/index.html', '');
    }
    // Timestamped filename busts any browser/CDN cache the moment the logo
    // is replaced, the same way product photos do.
    $filename = 'logo_' . time() . '.' . $validated['ext'];
    $path = UPLOAD_DIR_SHOP . '/' . $filename;
    if (@file_put_contents($path, $validated['bytes']) === false) return null;
    return UPLOAD_URL_BASE_SHOP . '/' . $filename;
}

function deleteShopLogoFile(?string $relativePath): void
{
    if (!$relativePath) return;
    if (preg_match('#^https?://#', $relativePath)) {
        cloudDestroyImageByUrl($relativePath);
        return;
    }
    $full = __DIR__ . '/' . $relativePath;
    if (is_file($full)) @unlink($full);
}

// ── SUPABASE STORAGE (preferred image home) ──
// Uses the SAME Supabase project the app's database already lives in — no new
// account, no new service. Configure with TWO env vars on Render:
//   SUPABASE_URL          e.g. https://abcdefghijklmnop.supabase.co
//   SUPABASE_SERVICE_KEY  the service_role key (Supabase dashboard → Project
//                         Settings → API Keys)
// Photos go into a PUBLIC bucket ("pos-images", auto-created on first upload)
// and are served from Supabase's CDN by a permanent URL that survives every
// deploy, restart, and new device.
function supabaseStorageConfig(): ?array
{
    static $cfg = false;
    if ($cfg !== false) return $cfg ?: null;
    $rawUrl = trim(getenv('SUPABASE_URL') ?: '');
    $key = trim(getenv('SUPABASE_SERVICE_KEY') ?: '');
    // Accept any common form of the project URL and normalize to the https
    // project root (the plain db.* / pooler hostnames also embed the ref).
    if ($rawUrl === '' || $key === '' || !preg_match('#([a-z0-9]{10,})\.supabase\.(co|in)#i', $rawUrl, $m)) {
        return $cfg = [];
    }
    return $cfg = ['base' => 'https://' . $m[1] . '.supabase.co', 'key' => $key, 'bucket' => 'pos-images'];
}

function supabaseStorageRequest(string $method, string $url, ?string $body, array $headers): ?array
{
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $resp === false ? null : ['code' => $code, 'body' => $resp];
}

function supabaseStorageUpload(array $validated, string $path): ?string
{
    $cfg = supabaseStorageConfig();
    if (!$cfg) return null;
    $headers = [
        'Authorization: Bearer ' . $cfg['key'],
        'apikey: ' . $cfg['key'],
        'Content-Type: image/' . $validated['ext'],
        'x-upsert: true',
    ];
    $url = $cfg['base'] . '/storage/v1/object/' . rawurlencode($cfg['bucket']) . '/' . $path;
    $resp = supabaseStorageRequest('POST', $url, $validated['bytes'], $headers);
    // First-ever upload: the bucket doesn't exist yet — create it as a PUBLIC
    // bucket and retry once, so there's no manual dashboard step required.
    if (!$resp || $resp['code'] === 404) {
        supabaseStorageRequest('POST', $cfg['base'] . '/storage/v1/bucket', json_encode(['name' => $cfg['bucket'], 'public' => true]), [
            'Authorization: Bearer ' . $cfg['key'],
            'apikey: ' . $cfg['key'],
            'Content-Type: application/json',
        ]);
        $resp = supabaseStorageRequest('POST', $url, $validated['bytes'], $headers);
    }
    if (!$resp || $resp['code'] >= 400) return null;
    return $cfg['base'] . '/storage/v1/object/public/' . $cfg['bucket'] . '/' . $path;
}

// Best-effort delete of a Supabase-hosted image (bucket/path parsed from its
// public URL). Silent on failure — an orphaned image is harmless.
function supabaseStorageDestroy(string $url): void
{
    $cfg = supabaseStorageConfig();
    if (!$cfg) return;
    if (!preg_match('#/storage/v1/object/public/([^/]+)/(.+)$#', $url, $m)) return;
    supabaseStorageRequest('DELETE', $cfg['base'] . '/storage/v1/object/' . rawurlencode($m[1]) . '/' . $m[2], null, [
        'Authorization: Bearer ' . $cfg['key'],
        'apikey: ' . $cfg['key'],
    ]);
}

// Uploads via Supabase Storage (the only remaining cloud image host — see
// the header comment above) and returns the permanent CDN URL, or null so
// the caller falls back to the local disk copy.
function cloudUploadImage(array $validated, string $publicId): ?string
{
    $safePath = preg_replace('/[^a-z0-9_\-\/]/', '', strtolower($publicId));
    return supabaseStorageUpload($validated, $safePath . '.' . $validated['ext']);
}

// Deletes a Supabase-hosted image previously returned by cloudUploadImage().
function cloudDestroyImageByUrl(string $url): void
{
    supabaseStorageDestroy($url);
}

// ── DEFAULT SHOP LOGO ──
// Fallback logo used anywhere the store has NOT uploaded its own logo yet:
// the Login/Signup pages and the browser tab favicon. Served as a real file
// (assets/default-logo.png, 512×512 PNG) so the browser can cache it across
// pages instead of re-parsing an inline data: URI each time, and it scales
// cleanly from the 16px tab icon up to the desktop login logo. It is
// replaced automatically everywhere the moment a real logo is uploaded in
// Settings → Shop Information (upload_shop_logo), and comes back if the
// logo is removed (remove_shop_logo).
function defaultShopLogoUrl(): string
{
    // Serve the real file when it exists (cacheable across pages). If the
    // asset is missing on a deployment (e.g. pushed before assets/ was
    // committed), fall back to an inline data: URI so the tab icon and the
    // Login/Signup pages never render a broken image. Either way, this is
    // only a fallback — activeShopLogo() replaces it the moment a real logo
    // is uploaded in Settings → Shop Information.
    static $url = null;
    if ($url !== null) return $url;
    if (is_file(__DIR__ . '/assets/default-logo.png')) {
        return $url = 'assets/default-logo.png';
    }
    return $url = 'data:image/svg+xml;base64,' . base64_encode(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            . '<rect width="64" height="64" rx="14" fill="#2f7ff5"/>'
            . '<path d="M18 26h28l-3 18a4 4 0 0 1-4 3.4H25a4 4 0 0 1-4-3.4L18 26z" fill="none" stroke="#fff" stroke-width="3.5" stroke-linejoin="round"/>'
            . '<path d="M25 26v-4a7 7 0 0 1 14 0v4" fill="none" stroke="#fff" stroke-width="3.5" stroke-linecap="round"/>'
            . '</svg>'
    );
}

// Returns the stored shop logo — a Supabase Storage URL, a disk path that still
// exists, or (when the disk copy was wiped by a Render deploy/restart) the
// durable data-URI backup stored in the DB (shop_logo_data). A stale settings
// row pointing at a deleted/missing file would otherwise render a broken
// image on the Login page and a dead tab icon instead of cleanly falling back.
function activeShopLogo(array $storeSettings): string
{
    $logo = trim((string)($storeSettings['shop_logo'] ?? ''));
    if ($logo === '') return '';
    if (str_contains($logo, '://')) return $logo;
    if (is_file(__DIR__ . '/' . $logo)) return $logo;
    return trim((string)($storeSettings['shop_logo_data'] ?? ''));
}

// Appends a ?v=<file modification time> cache-buster to a logo URL. Browsers
// cache favicons and logo images extremely aggressively — often NOT even
// refetching them on a hard refresh — so if a logo file ever renders once as
// missing (e.g. deployed before the asset was pushed), the browser can keep
// showing the cached "no icon" state even after the file exists on the
// server. Changing the URL forces every browser to fetch it fresh. External
// URLs, data: URIs, already-versioned URLs, and missing files are returned
// unchanged.
function logoCacheBuster(string $url): string
{
    if ($url === '' || str_contains($url, '://') || str_contains($url, 'data:') || str_contains($url, '?')) return $url;
    $full = __DIR__ . '/' . $url;
    return is_file($full) ? $url . '?v=' . filemtime($full) : $url;
}

// Default product photo — shown wherever a product has no photo of its own
// (POS grid, Products page, cart lines, top-sellers lists) and used as the
// onerror fallback when a stored photo's file has gone missing from disk.
// Replaces the old emoji placeholders with a real branded image. Same
// belt-and-suspenders pattern as defaultShopLogoUrl(): serve the real file
// when it exists (with a ?v=<mtime> cache-buster, same rationale as logos),
// otherwise fall back to an inline data: URI so a missing asset on some
// deployment can never render as a broken image.
function defaultProductImageUrl(): string
{
    static $url = null;
    if ($url !== null) return $url;
    if (is_file(__DIR__ . '/assets/default-product.png')) {
        return $url = logoCacheBuster('assets/default-product.png');
    }
    return $url = 'data:image/svg+xml;base64,' . base64_encode(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            . '<circle cx="32" cy="32" r="29" fill="#fff" stroke="#d5d5d5" stroke-width="3"/>'
            . '<path d="M17 20h5l4.5 17h16l3.5-12H25" fill="none" stroke="#5b5b5b" stroke-width="3.2" stroke-linejoin="round" stroke-linecap="round"/>'
            . '<circle cx="28" cy="45" r="3.2" fill="#5b5b5b"/>'
            . '<circle cx="40" cy="45" r="3.2" fill="#5b5b5b"/>'
            . '</svg>'
    );
}

// ── DB CONNECTION ──
function db(bool $forceReconnect = false): PDO
{
    static $pdo = null;
    if ($pdo !== null && !$forceReconnect) {
        // Reuse the already-verified handle within the same HTTP request without extra SELECT 1 round-trips.
        return $pdo;
    }

    $pdo = null;
    $usePersistent = strtolower((string)(getenv('DB_PERSISTENT') ?: 'true')) !== 'false';
    if (DATABASE_URL !== '') {
        $connectionUrl = trim(DATABASE_URL);
        $parts = parse_url($connectionUrl);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (in_array($scheme, ['mysql', 'mariadb'], true)) {
            $dsn = 'mysql:host=' . ($parts['host'] ?? '127.0.0.1') . ';port=' . ($parts['port'] ?? 3306)
                . ';dbname=' . ltrim($parts['path'] ?? 'pangga_store', '/') . ';charset=utf8mb4';
            $user = rawurldecode($parts['user'] ?? 'root');
            $pass = rawurldecode($parts['pass'] ?? '');
        } else {
            if (
                $parts === false
                || !in_array($scheme, ['postgres', 'postgresql'], true)
                || empty($parts['host'])
                || empty($parts['user'])
                || empty($parts['path'])
                || str_contains($connectionUrl, '[YOUR-')
                || str_contains($connectionUrl, '[blocked]')
            ) {
                throw new RuntimeException('DATABASE_URL is invalid.');
            }
            $query = [];
            if (!empty($parts['query'])) parse_str($parts['query'], $query);
            $sslMode = strtolower((string)($query['sslmode'] ?? 'require'));
            if (!in_array($sslMode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
                throw new RuntimeException('DATABASE_URL has an invalid sslmode.');
            }
            $pgPort = (int)($parts['port'] ?? 5432);
            // PgBouncer transaction pooler (port 6543) should not share persistent prepared handles.
            if ($pgPort === 6543) {
                $usePersistent = false;
            }
            $dsn = 'pgsql:host=' . $parts['host'] . ';port=' . $pgPort
                . ';dbname=' . ltrim($parts['path'], '/') . ';sslmode=' . $sslMode;
            $user = rawurldecode($parts['user']);
            $pass = rawurldecode($parts['pass'] ?? '');
            if ($pass === '' || $pass === '[blocked]' || str_contains($pass, '[YOUR-')) {
                throw new RuntimeException('DATABASE_URL must contain the real Supabase password, without square brackets.');
            }
        }
    } else {
        // Local fallback to MySQL POS_System / pangga_store if credentials are empty or localhost
        if (DB_HOST === '' && DB_NAME === '') {
            $user = 'root';
            $pass = '';
            $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=POS_System;charset=utf8mb4';
            try {
                $testPdo = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_PERSISTENT => false,
                    PDO::ATTR_TIMEOUT => 2,
                ]);
                $pdo = $testPdo;
                return $pdo;
            } catch (\Throwable $e) {
                $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=pangga_store;charset=utf8mb4';
            }
        } elseif (DB_PORT == 3306 || str_contains(DB_HOST, '127.0.0.1') || str_contains(DB_HOST, 'localhost')) {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $user = DB_USER ?: 'root';
            $pass = DB_PASS ?: '';
        } else {
            if (DB_HOST === '' || DB_NAME === '' || DB_USER === '') {
                throw new RuntimeException('Set DATABASE_URL or DB_HOST, DB_NAME, DB_USER, and DB_PASS.');
            }
            $dsn = 'pgsql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME;
            $user = DB_USER;
            $pass = DB_PASS;
        }
    }

    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => $usePersistent && !$forceReconnect,
        PDO::ATTR_TIMEOUT => 7,
    ];

    $pdo = new PDO($dsn, $user, $pass, $opts);
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $tzSql = ($driver === 'mysql') ? "SET time_zone = '+08:00'" : "SET TIME ZONE 'Asia/Manila'";
    try {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Doubles as a single-RTT liveness + timezone check when reusing a persistent connection.
        $pdo->exec($tzSql);
    } catch (\Throwable $tzE) {
        if ($usePersistent && !$forceReconnect) {
            // Persistent socket went stale between requests; open a fresh non-persistent connection.
            $opts[PDO::ATTR_PERSISTENT] = false;
            $pdo = new PDO($dsn, $user, $pass, $opts);
            try {
                $pdo->exec($tzSql);
            } catch (\Throwable $ignored) {
            }
        }
    }
    return $pdo;
}

function lastInsertedId(PDO $pdo): int
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        return (int)$pdo->lastInsertId();
    }
    return (int)$pdo->query('SELECT LASTVAL()')->fetchColumn();
}

/**
 * Is this PDOException a unique-constraint violation?
 *
 * Byte-identical to the till's copy. The push handler uses it to tell "a
 * concurrent push already stored this exact event" (benign, acknowledge) apart
 * from a genuine failure (retry), which is only possible if both engines'
 * duplicate signals are recognised: PostgreSQL SQLSTATE 23505, and MySQL's
 * errno 1062/1586 behind a generic HY000 state.
 */
function isUniqueViolation(\PDOException $e): bool
{
    $info = $e->errorInfo ?? [];
    $sqlState = (string)($info[0] ?? $e->getCode());
    $driverCode = (int)($info[1] ?? 0);

    if ($sqlState === '23000' || $sqlState === '23505') {
        return true;
    }
    if ($driverCode === 1062 || $driverCode === 1586) {
        return true;
    }

    return (bool)preg_match('/duplicate entry|unique constraint|violates unique/i', $e->getMessage());
}

/**
 * Mints the stable per-product identity stored in products.cloud_uid.
 * Mirrors the identical helper in the offline deployment so a uid minted at a
 * till and a uid minted online are indistinguishable in format.
 */
function newCloudUid(): string
{
    try {
        return bin2hex(random_bytes(16));
    } catch (\Throwable $e) {
        return substr(md5(uniqid('', true) . microtime(true)), 0, 32);
    }
}

/**
 * Returns the next fefo_seq for a product -- this lot's position in the shared
 * consumption order. Mirrors the offline deployment exactly; see the copy there
 * for why this must stay in step between the two files.
 */
function nextFefoSeq(PDO $db, int $productId): int
{
    $st = $db->prepare("SELECT COALESCE(MAX(fefo_seq), 0) AS m, COALESCE(MAX(id), 0) AS i FROM batches WHERE product_id = ?");
    $st->execute([$productId]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: ['m' => 0, 'i' => 0];
    return max((int)($row['m'] ?? 0), (int)($row['i'] ?? 0)) + 1;
}

// Portable warehouse-stock upsert. Declared here as well as on the local system
// because the sync push writes this table too, and the deployment may be running
// on either MySQL or PostgreSQL.
function ensureWarehouseStock(PDO $db, int $pid): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $db->prepare("INSERT IGNORE INTO warehouse_stock (product_id,quantity) VALUES (?,0)")->execute([$pid]);
    } else {
        $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,0) ON CONFLICT (product_id) DO NOTHING")->execute([$pid]);
    }
}

function setWarehouseStock(PDO $db, int $pid, int $qty): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,?) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity)")->execute([$pid, $qty]);
    } else {
        $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,?) ON CONFLICT (product_id) DO UPDATE SET quantity=EXCLUDED.quantity")->execute([$pid, $qty]);
    }
}

/**
 * Appends ONE stock-movement event to the `warehouse` ledger.
 *
 * Every stock change in the application funnels through here rather than
 * writing `INSERT INTO warehouse` at the call site. That is deliberate: a
 * movement is an immutable EVENT, and the only thing that makes it replayable
 * is the cloud_uid minted in this one place. A raw INSERT written at a call
 * site would produce a row with a NULL uid, which no amount of retrying could
 * ever de-duplicate on the far side -- so one stray raw INSERT would silently
 * re-appear as a duplicate movement on every subsequent sync.
 *
 * Returns the new ledger row id, or 0 if the insert could not be made.
 *
 * NOTE: this records the movement ONLY. It never touches products.quantity,
 * warehouse_stock, or batches -- those are aggregate balances derived from the
 * ledger, and are updated by the caller that knows the reason. Keeping the
 * event write separate from the balance write is what lets a re-delivered
 * movement be recognised and skipped instead of decrementing stock twice.
 */
function recordStockMovement(PDO $db, int $productId, int $qtyIn, int $qtyOut, ?string $note = null, ?int $createdBy = null, ?string $eventDate = null, ?int $batchId = null, ?string $supplierRef = null): int
{
    try {
        $ins = $db->prepare(
            "INSERT INTO warehouse (product_id, qty_in, qty_out, note, created_by, event_date, batch_id, supplier_ref, cloud_uid)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            $productId,
            $qtyIn,
            $qtyOut,
            $note,
            $createdBy,
            $eventDate,
            $batchId,
            $supplierRef,
            newCloudUid(),
        ]);
        return lastInsertedId($db);
    } catch (\Throwable $e) {
        error_log('recordStockMovement failed: ' . $e->getMessage());
        return 0;
    }
}

// ── BREVO TRANSACTIONAL EMAIL ──
// Generic Brevo sender shared by the password-reset and activation-code mails.
// Kept separate from sendResetEmail() because that one is specialised for a
// reset link; the code mail needs a different subject and body but identical
// transport, and duplicating the curl block would mean two places to fix when
// the provider changes.
function sendBrevoMail(string $toEmail, string $toName, string $subject, string $html, ?array $cc = null): array
{
    if (BREVO_API_KEY === 'YOUR_BREVO_API_KEY' || !BREVO_API_KEY) {
        return [false, 'Brevo API key not configured on the server.'];
    }
    if (!BREVO_SENDER_EMAIL) {
        return [false, 'Brevo sender email not configured on the server (BREVO_SENDER_EMAIL).'];
    }
    $data = [
        'sender'      => ['name' => BREVO_SENDER_NAME, 'email' => BREVO_SENDER_EMAIL],
        'to'          => [['email' => $toEmail, 'name' => $toName ?: $toEmail]],
        'subject'     => $subject,
        'htmlContent' => $html,
    ];
    if (!empty($cc)) {
        $data['cc'] = $cc;
    }
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'accept: application/json',
        'api-key: ' . BREVO_API_KEY,
        'content-type: application/json',
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);
    if ($httpCode >= 200 && $httpCode < 300) return [true, ''];
    $msg = $curlErr !== '' ? $curlErr : ('HTTP ' . $httpCode);
    if ($response) {
        $decoded = @json_decode($response, true);
        if (!empty($decoded['message'])) $msg .= ': ' . $decoded['message'];
    }
    return [false, substr($msg, 0, 300)];
}

/**
 * Appends to the platform audit trail from the public sync surface.
 *
 * platform-admin's Audit::log() is unavailable here — this single-file
 * deployment deliberately does NOT load the PSR-4 autoloader, and pulling it
 * in just for an INSERT would couple the POS to the admin app. Best-effort on
 * purpose: losing an audit row must never fail the user's login.
 */
function logPairingEvent(PDO $db, string $action, ?int $storeId, string $ip, string $userAgent, array $details = []): void
{
    try {
        $st = $db->prepare(
            'INSERT INTO platform_audit_logs (super_admin_id, action, target_store_id, ip_address, user_agent, details_json)
             VALUES (?,?,?,?,?,?)'
        );
        $st->execute([
            null,
            $action,
            $storeId,
            substr($ip, 0, 64),
            substr($userAgent, 0, 255),
            json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
        ]);
    } catch (\Throwable $e) {
        error_log('pairing audit failed: ' . $e->getMessage());
    }
}

/**
 * Seals a 6-digit code for the admin's re-copy button, or returns null.
 *
 * WHY THIS IS DUPLICATED INSTEAD OF CALLING ProCast\Support\Crypto.
 * This file is a self-contained single-file deployment that deliberately does
 * NOT load the PSR-4 autoloader (see logPairingEvent() above). Requiring
 * Bootstrap.php here to reach one class would couple the POS to the admin app
 * on every request, which is exactly the coupling the single-file layout
 * exists to avoid. The .env loader at the top of this file already puts the key
 * in the environment, so nothing else is missing.
 *
 * The output format is byte-for-byte what Crypto::encrypt() produces —
 * 'v1:' . base64(iv . tag . ciphertext), AES-256-GCM, 12-byte IV, 16-byte tag —
 * so the super admin's Crypto::decrypt() reads these back without knowing they
 * came from here. That interop is the whole point: if the two ever diverge, the
 * admin silently loses the ability to reveal auto-issued codes, which is the
 * only fallback when an email is filtered.
 *
 * Best-effort. Returning null leaves the code hash-only and still perfectly
 * redeemable; only the convenience of re-copying is lost.
 */
function sealPairingCode(string $plain): ?string
{
    $key = null;
    foreach (['PLATFORM_ENC_KEY', 'PLATFORM_CRYPTO_KEY'] as $var) {
        $rawEnv = getenv($var);
        $encoded = trim((string)($rawEnv !== false && $rawEnv !== '' ? $rawEnv : ''));
        if ($encoded === '' && class_exists(\ProCast\Support\Env::class)) {
            $encoded = trim((string)\ProCast\Support\Env::get($var, ''));
        }
        if ($encoded === '') {
            $encoded = trim((string)($_ENV[$var] ?? ($_SERVER[$var] ?? '')));
        }
        if ($encoded === '') {
            continue;
        }
        $raw = base64_decode($encoded, true);
        if ($raw !== false && strlen($raw) === 32) {
            $key = $raw;
            break;
        }
        if (strlen($encoded) === 32) {
            $key = $encoded;
            break;
        }
        error_log("cloud_pair_request: {$var} is set but is neither base64 of 32 bytes nor a raw 32-char string; ignoring it.");
    }
    if ($key === null) {
        error_log('cloud_pair_request: no usable encryption key, code stored hash-only.');
        return null;
    }

    try {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            return null;
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    } catch (\Throwable $e) {
        error_log('cloud_pair_request: could not seal code: ' . $e->getMessage());
        return null;
    }
}

function sendResetEmail(string $toEmail, string $toName, string $resetLink): array
{
    if (BREVO_API_KEY === 'YOUR_BREVO_API_KEY' || !BREVO_API_KEY) {
        return [false, 'Brevo API key not configured on the server.'];
    }
    if (!BREVO_SENDER_EMAIL) {
        return [false, 'Brevo sender email not configured on the server (BREVO_SENDER_EMAIL).'];
    }
    $data = [
        "sender"  => ["name" => BREVO_SENDER_NAME, "email" => BREVO_SENDER_EMAIL],
        "to"      => [["email" => $toEmail, "name" => $toName ?: $toEmail]],
        "subject" => "Reset Your ProCast Password",
        "htmlContent" => "<html><body style='font-family:sans-serif;'>" .
            "<h2>Password Reset Request</h2>" .
            "<p>Hi " . htmlspecialchars($toName ?: 'there') . ",</p>" .
            "<p>Click the button below to reset your ProCast password. This link expires in 1 hour.</p>" .
            "<p><a href='" . htmlspecialchars($resetLink) . "' style='background:#2f7ff5;color:#fff;padding:10px 20px;border-radius:8px;text-decoration:none;display:inline-block;'>Reset Password</a></p>" .
            "<p>If the button doesn't work, copy and paste this link into your browser:<br>" . htmlspecialchars($resetLink) . "</p>" .
            "<p>If you didn't request this, you can safely ignore this email.</p>" .
            "</body></html>"
    ];
    // NOTE: the correct Brevo transactional email endpoint is api.brevo.com/v3/smtp/email
    // (not https://brevo.com — that was the placeholder URL, it will not work).
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'accept: application/json',
        'api-key: ' . BREVO_API_KEY,
        'content-type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);
    if ($httpCode === 201) return [true, ''];
    $brevoMsg = '';
    if ($response) {
        $json = @json_decode($response, true);
        if (!empty($json['message'])) {
            $brevoMsg = $json['message'];
        }
    }
    return [false, $brevoMsg ?: ($curlErr ?: ('Brevo error (HTTP ' . $httpCode . '): ' . $response))];
}

// ── INSTALL TABLES ON FIRST RUN ──
function installDB(): void
{
    $db = db();
    // Tiny single-row table used only to record "which version of installDB()
    // last ran successfully" — see the version check right before this
    // function is called. Created first, unconditionally, so it's always
    // available even on a completely fresh database.
    $db->exec("CREATE TABLE IF NOT EXISTS schema_meta (id SMALLINT PRIMARY KEY DEFAULT 1, version INT NOT NULL DEFAULT 0)");
    $db->exec("INSERT INTO schema_meta (id, version) VALUES (1, 0) ON CONFLICT (id) DO NOTHING");
    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, username VARCHAR(50) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL, full_name VARCHAR(100) NOT NULL,
        role VARCHAR(30) NOT NULL DEFAULT 'staff',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_login TIMESTAMP NULL
    )");
    // Persistent-login remember tokens (see createAuthToken()/restoreLoginFromCookie()):
    // lets a login survive server restarts, deploys, and closed browsers. Only the
    // SHA-256 hash of each token is stored, never the cookie value itself.
    $db->exec("CREATE TABLE IF NOT EXISTS auth_tokens (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        user_id INT NOT NULL,
        token_hash VARCHAR(64) NOT NULL UNIQUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        expires_at TIMESTAMP NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS categories (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, name VARCHAR(100) NOT NULL,
        sort_order INT DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS products (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, name VARCHAR(200) NOT NULL,
        description TEXT NULL, price DECIMAL(10,2) NOT NULL DEFAULT 0,
        quantity INT NOT NULL DEFAULT 0, category_id INT NULL,
        image_data TEXT NULL, total_sold INT DEFAULT 0,
        total_revenue DECIMAL(12,2) DEFAULT 0,
        expiry_date DATE NULL,
        barcode VARCHAR(100) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
    )");
    // Warehouse stocks table
    $db->exec("CREATE TABLE IF NOT EXISTS warehouse (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        product_id INT NOT NULL,
        qty_in INT NOT NULL DEFAULT 0,
        qty_out INT NOT NULL DEFAULT 0,
        note VARCHAR(255) NULL,
        created_by INT NULL,
        cloud_uid VARCHAR(64) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    // Add columns to existing products table if upgrading
    try {
        $db->exec("ALTER TABLE products ADD COLUMN expiry_date DATE NULL");
    } catch (Exception $e) {
    }
    // Delivery Date — the date this product's batch/delivery arrived. Lets staff
    // manage stock by batch (e.g. "which items came in the July 10 delivery?")
    // separately from Expiry Date, which tracks when the batch goes bad.
    try {
        $db->exec("ALTER TABLE products ADD COLUMN delivery_date DATE NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN barcode VARCHAR(100) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN store_quantity INT NOT NULL DEFAULT 0");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN cost_price DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    // Multi-unit packaging (Bundle/Case) columns — lets one product be sold
    // as loose pieces, a fixed-size bundle, and/or a fixed-size case, each
    // with its own barcode and price. Used by the smart bundle/case-aware
    // sale pricing at checkout (see computeUnitBreakdown() on the frontend).
    try {
        $db->exec("ALTER TABLE products ADD COLUMN pack_qty INT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN pack_barcode VARCHAR(100) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN pack_price DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN case_qty INT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN case_barcode VARCHAR(100) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN case_price DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN auto_convert INT NOT NULL DEFAULT 0");
    } catch (Exception $e) {
    }
    // Per-product low-stock threshold (dashboard/warehouse alerts used to hard-code
    // "<=5" everywhere; this lets each product set its own reorder point, e.g. a
    // fast-moving item can warn at 50 units while a slow one still warns at 5).
    try {
        $db->exec("ALTER TABLE products ADD COLUMN low_stock_threshold INT NOT NULL DEFAULT 5");
    } catch (Exception $e) {
    }
    // Promo/Discount price — optional. When set (and lower than the regular
    // piece price), the storefront grid/cart/receipt sell at this price
    // instead of `price`, while still showing the original price struck
    // through so cashiers and customers can see the discount being applied.
    try {
        $db->exec("ALTER TABLE products ADD COLUMN promo_price DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    // Same idea, but for the Bundle and Case packaging tiers — a product can
    // have a piece promo, a bundle promo, and a case promo all independently.
    try {
        $db->exec("ALTER TABLE products ADD COLUMN promo_pack_price DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN promo_case_price DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    // Separate warehouse stock table
    $db->exec("CREATE TABLE IF NOT EXISTS warehouse_stock (
        product_id INT PRIMARY KEY,
        quantity INT NOT NULL DEFAULT 0,
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
    )");
    // Backfill warehouse_stock for existing products
    $db->exec("INSERT INTO warehouse_stock (product_id, quantity) SELECT id, 0 FROM products ON CONFLICT (product_id) DO NOTHING");
    // ── DELIVERIES + BATCHES (FEFO lot tracking) ──
    // A "delivery" is one supplier drop-off/event that can cover several
    // different products at once. Each product line within that delivery
    // becomes its own `batches` row — a trackable lot with its own
    // qty_received (immutable, for reporting) plus qty_warehouse/qty_store
    // (how much of THIS specific lot is still sitting in each location,
    // depleted oldest/soonest-expiring-first as stock moves or sells — see
    // depleteBatchesFEFO()). Splitting remaining qty by location (rather
    // than one combined number) is what lets Transfer to Store move a lot
    // from warehouse to shelf without losing its cost/expiry identity.
    $db->exec("CREATE TABLE IF NOT EXISTS deliveries (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        supplier_ref VARCHAR(150) NULL,
        event_date DATE NULL,
        note VARCHAR(255) NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS batches (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        delivery_id INT NOT NULL,
        product_id INT NOT NULL,
        qty_received INT NOT NULL DEFAULT 0,
        qty_warehouse INT NOT NULL DEFAULT 0,
        qty_store INT NOT NULL DEFAULT 0,
        cost_price DECIMAL(10,2) NULL,
        expiry_date DATE NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (delivery_id) REFERENCES deliveries(id) ON DELETE CASCADE,
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
    )");
    try {
        $db->exec("CREATE INDEX idx_batches_product_fefo ON batches (product_id, expiry_date)");
    } catch (Exception $e) {
    }
    // Backfill: every product that already has stock gets one synthetic
    // "Batch #1" so nothing that existed before this feature shipped is
    // left untracked — it reuses whatever the product's own single
    // delivery_date/expiry_date/cost_price fields already held.
    $needsBackfill = (int)$db->query("SELECT COUNT(*) FROM batches")->fetchColumn() === 0;
    if ($needsBackfill) {
        $toBackfill = (int)$db->query("SELECT COUNT(*) FROM products p LEFT JOIN warehouse_stock ws ON ws.product_id=p.id WHERE (p.store_quantity + COALESCE(ws.quantity,0)) > 0")->fetchColumn();
        if ($toBackfill > 0) {
            $db->exec("INSERT INTO deliveries (supplier_ref,event_date,note,created_by)
                SELECT NULL, COALESCE(MIN(delivery_date), CURRENT_DATE), 'Backfilled from pre-batch stock', NULL FROM products");
            $backfillDeliveryId = (int)lastInsertedId($db);
            $db->prepare("INSERT INTO batches (delivery_id,product_id,qty_received,qty_warehouse,qty_store,cost_price,expiry_date)
                SELECT ?, p.id, (p.store_quantity + COALESCE(ws.quantity,0)), COALESCE(ws.quantity,0), p.store_quantity, p.cost_price, p.expiry_date
                FROM products p LEFT JOIN warehouse_stock ws ON ws.product_id=p.id
                WHERE (p.store_quantity + COALESCE(ws.quantity,0)) > 0")
                ->execute([$backfillDeliveryId]);
        }
    }
    // batch_id back-link so a movement row can trace to the exact lot it
    // came from (nullable — legacy rows and any stock-out that outruns what
    // batches cover keep working fine with no batch attributed).
    try {
        $db->exec("ALTER TABLE warehouse ADD COLUMN batch_id INT NULL");
    } catch (Exception $e) {
    }
    // Stable identity for a STOCK MOVEMENT event, so a movement can be matched
    // by identity instead of by (product_id, created_at) -- which is not unique
    // and made every replay either duplicate the row or lose it. Minted once at
    // insert time and carried in both directions, so re-applying a movement the
    // cloud already holds is a no-op rather than a second stock movement.
    try {
        $db->exec("ALTER TABLE warehouse ADD COLUMN cloud_uid VARCHAR(64) NULL");
    } catch (Exception $e) {
    }
    $db->exec("CREATE TABLE IF NOT EXISTS transactions (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, order_ref VARCHAR(20) NOT NULL UNIQUE,
        subtotal DECIMAL(10,2) NOT NULL DEFAULT 0,
        vat_rate DECIMAL(7,4) NOT NULL DEFAULT 0, vat_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        tax_rate DECIMAL(7,4) NOT NULL DEFAULT 0, tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
        total DECIMAL(10,2) NOT NULL, cash DECIMAL(10,2) NOT NULL,
        change DECIMAL(10,2) NOT NULL, user_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    )");
    foreach (
        [
            "ALTER TABLE transactions ADD COLUMN subtotal DECIMAL(10,2) NOT NULL DEFAULT 0",
            "ALTER TABLE transactions ADD COLUMN vat_rate DECIMAL(7,4) NOT NULL DEFAULT 0",
            "ALTER TABLE transactions ADD COLUMN vat_amount DECIMAL(10,2) NOT NULL DEFAULT 0",
            "ALTER TABLE transactions ADD COLUMN tax_rate DECIMAL(7,4) NOT NULL DEFAULT 0",
            "ALTER TABLE transactions ADD COLUMN tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0"
        ] as $migration
    ) {
        try {
            $db->exec($migration);
        } catch (Exception $e) {
        }
    }
    $db->exec("CREATE TABLE IF NOT EXISTS transaction_items (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, transaction_id INT NOT NULL,
        product_id INT NULL, product_name VARCHAR(200) NOT NULL,
        category_name VARCHAR(100) NULL, price DECIMAL(10,2) NOT NULL,
        quantity INT NOT NULL, subtotal DECIMAL(10,2) NOT NULL,
        hour_of_day INT NULL, day_of_week INT NULL,
        FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
    )");
    // Products created AT THE TILL arrive here with a cloud_uid they minted
    // themselves. It is the one identity that survives a product that has no
    // barcode and has never synced before, so the push can find the same row
    // again on a retry instead of inserting a duplicate.
    try {
        $db->exec("ALTER TABLE products ADD COLUMN cloud_uid VARCHAR(64) NULL");
    } catch (\Throwable $e) {
    }
    $db->exec("CREATE TABLE IF NOT EXISTS settings (
        key VARCHAR(100) PRIMARY KEY, value TEXT NOT NULL
    )");
    // Per-user, per-shift starting cash drawer float (extended into full shift lifecycle below)
    $db->exec("CREATE TABLE IF NOT EXISTS cash_floats (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        user_id INT NOT NULL,
        shift_date DATE NOT NULL,
        starting_float DECIMAL(10,2) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    // ── SHIFT LIFECYCLE UPGRADE ──
    // Older installs had a UNIQUE(user_id, shift_date) key limiting one shift/day.
    // Drop it so a cashier can clock in/out multiple times in the same day.
    try {
        $db->exec("DROP INDEX IF EXISTS user_shift");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN opening_denoms TEXT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN login_time TIMESTAMP NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN email VARCHAR(150) NULL");
    } catch (Exception $e) {
    }
    // Belt-and-suspenders alongside the app-level duplicate check in the
    // Sign Up handler — MySQL allows multiple NULLs through a UNIQUE index,
    // so existing staff accounts with no email on file are unaffected.
    try {
        $db->exec("ALTER TABLE users ADD CONSTRAINT uniq_users_email UNIQUE (email)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN reset_token VARCHAR(64) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN reset_expires TIMESTAMP NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN closing_cash DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN closing_denoms TEXT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN logout_time TIMESTAMP NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN cash_sales DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN expected_cash DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN variance DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN status VARCHAR(30) NOT NULL DEFAULT 'open'");
    } catch (Exception $e) {
    }
    // New product photos are saved as real files on disk instead of base64 in
    // the DB (much faster to serve — see get_product_image). Existing photos
    // already in image_data keep working as-is; this column is only populated
    // going forward, on the next time each product's photo is added/replaced.
    try {
        $db->exec("ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL");
    } catch (Exception $e) {
    }
    // Speeds up start_shift/close_shift/check_cash_float (WHERE user_id=?
    // AND status='open') and the cash-sales-since-login sum on transactions
    // (WHERE user_id=? AND created_at>=?) — both were doing full scans on
    // free/shared hosting as the tables grew, which was part of why the
    // shift Save button felt slow.
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_user_status ON cash_floats (user_id, status)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_user_created ON transactions (user_id, created_at)");
    } catch (Exception $e) {
    }
    // Backfill any pre-existing rows (from the old simple version) so they behave as closed history
    try {
        $db->exec("UPDATE cash_floats SET login_time = created_at WHERE login_time IS NULL");
    } catch (Exception $e) {
    }

    // ── POST-SALE PARTIAL VOID FEATURE ──
    // Lets a cashier remove/reduce a line item on an already-closed sale
    // (customer changed their mind after paying) without touching the
    // original transaction/transaction_items rows' core columns — we just
    // track how much of each line has been voided and net it out everywhere
    // totals are shown or summed, so the original receipt data stays intact
    // for audit purposes.
    try {
        $db->exec("ALTER TABLE transaction_items ADD COLUMN voided_qty INT NOT NULL DEFAULT 0");
    } catch (Exception $e) {
    }
    // Profit tracking: records what each line item's product actually cost the
    // store AT THE MOMENT it was sold (copied from products.cost_price during
    // checkout). Needed because cost_price on the product can change later
    // (restocked at a new price) — without freezing it per-sale, profit on an
    // old transaction would silently shift whenever cost price was updated.
    // NULL on any row means "no cost price was set for that product at sale
    // time" — those rows are excluded from profit totals rather than treated
    // as zero cost, so profit never gets inflated for products nobody priced.
    try {
        $db->exec("ALTER TABLE transaction_items ADD COLUMN cost_price DECIMAL(10,2) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE transactions ADD COLUMN voided_total DECIMAL(10,2) NOT NULL DEFAULT 0");
    } catch (Exception $e) {
    }
    // Whole-order void ("Void Order" button on Sales History, looked up by
    // order code). Distinct from the per-line-item voided_qty/voided_total
    // above: this marks the ENTIRE order VOIDED in one step. Default
    // 'completed' means every existing historical row is unaffected.
    try {
        $db->exec("ALTER TABLE transactions ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'completed'");
    } catch (Exception $e) {
    }
    // Snapshot columns on cash_floats — same pattern as cash_sales/expected_cash/variance:
    // frozen at close_shift time so historical shift records never drift even if
    // void_logs rows are later pruned.
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN total_void_count INT NOT NULL DEFAULT 0");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE cash_floats ADD COLUMN total_void_value DECIMAL(10,2) NOT NULL DEFAULT 0");
    } catch (Exception $e) {
    }
    // Permanent audit trail: one row per voided line-item action.
    $db->exec("CREATE TABLE IF NOT EXISTS void_logs (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        transaction_id INT NOT NULL,
        transaction_item_id INT NOT NULL,
        product_id INT NULL,
        product_name VARCHAR(200) NOT NULL,
        unit_price DECIMAL(10,2) NOT NULL,
        qty_voided INT NOT NULL,
        amount_voided DECIMAL(10,2) NOT NULL,
        reason VARCHAR(255) NULL,
        voided_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
        FOREIGN KEY (transaction_item_id) REFERENCES transaction_items(id) ON DELETE CASCADE,
        FOREIGN KEY (voided_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    // Speeds up the "voids since this shift's login_time, by this cashier"
    // aggregation used on check_cash_float/get_shift_expected/close_shift/get_shift_monitor.
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_voidedby_created ON void_logs (voided_by, created_at)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx ON void_logs (transaction_id)");
    } catch (Exception $e) {
    }

    // ── QUICK RESTOCK / PULL-OUT & RETURNS ──
    // Optional supplier/reference tag on a warehouse movement row, set when a
    // restock comes in through the alert banner's "Quick Restock" pop-up.
    try {
        $db->exec("ALTER TABLE warehouse ADD COLUMN supplier_ref VARCHAR(150) NULL");
    } catch (Exception $e) {
    }
    // Event Date — the actual date staff say a movement happened (restock
    // delivery arrived, or stock was pulled out), as opposed to created_at
    // which is just when it got typed into the system. On a qty_in row this
    // is shown as "Restocking Date"; on a qty_out row, "Pull-out Date".
    try {
        $db->exec("ALTER TABLE warehouse ADD COLUMN event_date DATE NULL");
    } catch (Exception $e) {
    }
    // Permanent audit trail for damaged/expired/returned stock — separate from
    // the generic `warehouse` in/out log so these have their own reason code
    // and direction (a return can go BACK into stock or be written off).
    $db->exec("CREATE TABLE IF NOT EXISTS inventory_adjustments (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        product_id INT NOT NULL,
        qty INT NOT NULL,
        reason_code VARCHAR(30) NOT NULL,
        direction VARCHAR(30) NOT NULL DEFAULT 'deduction',
        note VARCHAR(255) NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_product_created ON inventory_adjustments (product_id, created_at)");
    } catch (Exception $e) {
    }
    // Pull-out Date — the actual date the damage/expiry/return was pulled
    // and reported, separate from created_at (when it was logged).
    try {
        $db->exec("ALTER TABLE inventory_adjustments ADD COLUMN event_date DATE NULL");
    } catch (Exception $e) {
    }
    // Which batch/lot this pull-out was taken from (FEFO-selected) — nullable,
    // same reasoning as warehouse.batch_id above.
    try {
        $db->exec("ALTER TABLE inventory_adjustments ADD COLUMN batch_id INT NULL");
    } catch (Exception $e) {
    }
    // RETURN_TO_SUPPLIER (warehouse-side pull-outs) didn't exist in the
    // original ENUM definition — MODIFY widens it without touching any
    // existing rows. Safe to re-run every request.
    try {
        $db->exec("SELECT 1");
    } catch (Exception $e) {
    }

    // ── ADVANCED SEARCH / UNITS OF MEASUREMENT ──
    // Brand and Supplier as dedicated columns (rather than free text buried in
    // the product name) so "C2" matches every C2 variant regardless of the
    // volume/size in its name, and so the Warehouse search bar + History
    // report can filter/join on them directly.
    try {
        $db->exec("ALTER TABLE products ADD COLUMN brand VARCHAR(100) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN supplier VARCHAR(150) NULL");
    } catch (Exception $e) {
    }
    // Structured unit of measure — separate from the free-text name/description
    // so a product's size is a real, filterable/reportable attribute.
    try {
        $db->exec("ALTER TABLE products ADD COLUMN unit_type VARCHAR(30) NOT NULL DEFAULT 'pcs'");
    } catch (Exception $e) {
    }
    try {
        // Expand existing unit_type column to VARCHAR(30) for full retail UOM codes
        $db->exec("ALTER TABLE products ALTER COLUMN unit_type TYPE VARCHAR(30)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products MODIFY COLUMN unit_type VARCHAR(30) NOT NULL DEFAULT 'pcs'");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN unit_size DECIMAL(10,3) NULL");
    } catch (Exception $e) {
    }
    // Widen unit_size to hold text (e.g. "Medium (M) – 6-11kg", "3-6 Months")
    // for the new apparel/diaper Size unit type — not just plain numbers like
    // 230 or 1.5 anymore. Existing numeric values survive the cast untouched.
    try {
        $db->exec("ALTER TABLE products ALTER COLUMN unit_size TYPE VARCHAR(50) USING unit_size::VARCHAR(50)");
    } catch (Exception $e) {
    }
    // Indexes so the Warehouse search bar and Product History filters (by
    // name, brand, or supplier) stay fast as the product/movement tables grow
    // on shared/free hosting.
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_name ON products (name)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_brand ON products (brand)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_supplier ON products (supplier)");
    } catch (Exception $e) {
    }
    // ── PERFORMANCE INDEXES (schema v5) ──
    // Composite + FK indexes that make the get_products CTE query fast even
    // with 1 000+ products. Without these the planner does full-table scans
    // on every warehouse/inventory_adjustments/batches aggregation.
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_products_store_name ON products (store_id, name)");
    } catch (Exception $e) {
    }
    // The two columns the sync push resolves EVERY changed product by. Without
    // these, each of those lookups was a full scan of products, so one push
    // carrying 50 changes meant 50 sequential scans of the whole catalog.
    // cloud_uid is the primary identity and is hit first; barcode is the
    // fallback for legacy rows that predate it. Partial (WHERE col IS NOT
    // NULL) because most rows have no barcode, and indexing the NULL majority
    // would only bloat the index.
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_products_store_uid ON products (store_id, cloud_uid) WHERE cloud_uid IS NOT NULL");
    } catch (Exception $e) {
        // Engines without partial indexes still get the plain composite one.
        try {
            $db->exec("CREATE INDEX IF NOT EXISTS idx_products_store_uid ON products (store_id, cloud_uid)");
        } catch (Exception $e2) {
        }
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_products_store_barcode ON products (store_id, barcode) WHERE barcode IS NOT NULL");
    } catch (Exception $e) {
        try {
            $db->exec("CREATE INDEX IF NOT EXISTS idx_products_store_barcode ON products (store_id, barcode)");
        } catch (Exception $e2) {
        }
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_warehouse_product ON warehouse (product_id)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_inv_adj_product ON inventory_adjustments (product_id, reason_code)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_batches_product ON batches (product_id)");
    } catch (Exception $e) {
    }
    // Performance indexes for transactions, transaction_items, and reporting
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx_store_created ON transactions (store_id, created_at DESC)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx_created ON transactions (created_at DESC)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx_items_tx ON transaction_items (transaction_id)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx_items_prod ON transaction_items (product_id)");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_batches_open_prod ON batches (product_id) WHERE (qty_warehouse + qty_store) > 0");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_warehouse_qty_in ON warehouse (product_id, created_at DESC, id DESC) WHERE qty_in > 0");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tx_items_tx_cost ON transaction_items (transaction_id) WHERE cost_price IS NOT NULL");
    } catch (Exception $e) {
    }

    // ── LOGIN RATE LIMITING ──
    // Tracks every login attempt (success or failure) per username so a
    // brute-force script can be locked out — this app is exposed on a public
    // shared host with no other network-level protection in front of it.
    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        identifier VARCHAR(191) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        success INT NOT NULL DEFAULT 0,
        attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // ── ML API RESPONSE CACHE ──
    // Used by mlApiCall()/mlApiGet() to avoid hitting the slow external
    // pos-ml-api-johv.onrender.com on every request. Deliberately its OWN table
    // (not piggybacked on `settings`) since settings now has a composite
    // (store_id, key) primary key for per-store branding — this cache holds
    // generic external API responses keyed by request parameters, not
    // per-store business data, so it doesn't need store scoping at all.
    $db->exec("CREATE TABLE IF NOT EXISTS ml_cache (
        key VARCHAR(191) PRIMARY KEY,
        value TEXT NOT NULL
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS forecast_cache (
        id SERIAL PRIMARY KEY,
        cache_key VARCHAR(128) NOT NULL UNIQUE,
        store_id INT NOT NULL DEFAULT 1,
        product_id INT NULL,
        horizon_days INT NOT NULL DEFAULT 7,
        source VARCHAR(32) NOT NULL,
        payload_json TEXT NOT NULL,
        created_at TIMESTAMP WITHOUT TIME ZONE NOT NULL,
        expires_at TIMESTAMP WITHOUT TIME ZONE NOT NULL
    );
    CREATE INDEX IF NOT EXISTS idx_fc_lookup ON forecast_cache (store_id, product_id, horizon_days);
    CREATE INDEX IF NOT EXISTS idx_fc_expires ON forecast_cache (expires_at);");


    // ── PASSWORD-RECOVERY RATE LIMITING ──
    // Same reasoning as login_attempts above, applied to "Forgot password"
    // requests: without a limit, someone could spam that form to flood a
    // real user's inbox with reset links, or hammer the Brevo API on this
    // app's account. Tracked separately from login_attempts since these are
    // a different action with their own (much lower) reasonable-use limit.
    $db->exec("CREATE TABLE IF NOT EXISTS recovery_attempts (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        identifier VARCHAR(191) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // ══════════════════════════════════════════════════════════════
    //  MULTI-TENANCY: STORES
    // ══════════════════════════════════════════════════════════════
    // Every sign-up now gets their OWN store — own products, warehouse,
    // sales, settings/branding — instead of everyone sharing one global
    // dataset. `stores` is the root; users/categories/products/transactions/
    // deliveries each carry a store_id directly. Everything ELSE
    // (warehouse_stock, batches, transaction_items, the warehouse movement
    // log, inventory_adjustments, cash_floats, void_logs) is scoped
    // indirectly by joining up to whichever of those five owns it
    // (product_id → products.store_id, transaction_id →
    // transactions.store_id, delivery_id → deliveries.store_id, user_id →
    // users.store_id) rather than duplicating store_id onto every table.
    $db->exec("CREATE TABLE IF NOT EXISTS stores (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        name VARCHAR(150) NOT NULL DEFAULT 'ProCast',
        logo TEXT NULL,
        currency VARCHAR(10) NOT NULL DEFAULT '₱',
        tax_rate VARCHAR(20) NOT NULL DEFAULT '0',
        address VARCHAR(255) NULL,
        tin VARCHAR(50) NULL,
        terminal_id VARCHAR(50) NOT NULL DEFAULT 'POS-01',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    try {
        $db->exec("ALTER TABLE users ADD COLUMN store_id INT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN account_status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE'");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN trial_ends_at TIMESTAMP NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN activation_code VARCHAR(64) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN activation_code_cipher TEXT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN code_expires_at TIMESTAMP NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN last_pending_email_at TIMESTAMP NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE users ADD COLUMN rejection_reason TEXT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE categories ADD COLUMN store_id INT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD COLUMN store_id INT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE transactions ADD COLUMN store_id INT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE deliveries ADD COLUMN store_id INT NULL");
    } catch (Exception $e) {
    }

    // ── CROSS-INSTALL LOT IDENTITY + DETERMINISTIC FEFO ORDER (sync redesign) ──
    // Mirrors the offline deployment exactly. batch_uid identifies a physical lot
    // across installs; fefo_seq gives every install the same tie-break order so
    // FEFO consumption picks the SAME lot on both sides (local created_at/id
    // values differ per install and produced divergent cost/expiry attribution).
    try {
        $db->exec("ALTER TABLE deliveries ADD COLUMN cloud_uid VARCHAR(64) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE batches ADD COLUMN batch_uid VARCHAR(64) NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE batches ADD COLUMN fefo_seq INT NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_batches_fefo_seq ON batches (product_id, fefo_seq)");
    } catch (Exception $e) {
    }

    // ── One-time migration: everything that exists today becomes "Store #1",
    // owned by whichever user is the oldest 'owner' account (your existing
    // admin). Only rows with store_id still NULL are touched, so this is
    // safe to run on every request — brand-new stores created by Sign Up
    // after this point always get their store_id set at creation time and
    // are never matched by these NULL-only backfills.
    if ((int)$db->query("SELECT COUNT(*) FROM stores")->fetchColumn() === 0) {
        $legacyName = 'ProCast';
        $legacyLogo = null;
        $legacyCurrency = '₱';
        $legacyTax = '0';
        $legacyAddress = null;
        $legacyTin = null;
        $legacyTerminal = 'POS-01';
        try {
            $isMy = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql');
            $kCol = $isMy ? '`key`' : 'key';
            foreach ($db->query("SELECT {$kCol},value FROM settings") as $row) {
                switch ($row['key']) {
                    case 'shop_name':
                        if (trim($row['value']) !== '') $legacyName = $row['value'];
                        break;
                    case 'shop_logo':
                        $legacyLogo = $row['value'];
                        break;
                    case 'currency':
                        $legacyCurrency = $row['value'];
                        break;
                    case 'tax_rate':
                        $legacyTax = $row['value'];
                        break;
                    case 'shop_address':
                        $legacyAddress = $row['value'];
                        break;
                    case 'shop_tin':
                        $legacyTin = $row['value'];
                        break;
                    case 'terminal_id':
                        $legacyTerminal = $row['value'];
                        break;
                }
            }
        } catch (Exception $e) { /* settings table not created yet on a brand-new install — defaults above are fine */
        }
        $db->prepare("INSERT INTO stores (id,name,logo,currency,tax_rate,address,tin,terminal_id) VALUES (1,?,?,?,?,?,?,?)")
            ->execute([$legacyName, $legacyLogo, $legacyCurrency, $legacyTax, $legacyAddress, $legacyTin, $legacyTerminal]);
        // Keep auto_increment starting after 1 regardless of engine quirks
        try {
            $db->exec("SELECT setval(pg_get_serial_sequence('stores', 'id'), 1, true)");
        } catch (Exception $e) {
        }
    }
    $db->exec("UPDATE users SET store_id=1 WHERE store_id IS NULL");
    $db->exec("UPDATE categories SET store_id=1 WHERE store_id IS NULL");
    $db->exec("UPDATE products SET store_id=1 WHERE store_id IS NULL");
    $db->exec("UPDATE transactions SET store_id=1 WHERE store_id IS NULL");
    $db->exec("UPDATE deliveries SET store_id=1 WHERE store_id IS NULL");
    // The `categories` table has always been created with `name ... UNIQUE` in
    // this file, but CREATE TABLE IF NOT EXISTS never retroactively adds that
    // constraint to a table that already existed from an older version of this
    // app (before the constraint was added here). On those installs, two rows
    // can end up with the same name (e.g. two separate "Drinks" rows) — so
    // deleting ONE of them looks like nothing happened after a refresh, because
    // the other one is still sitting there under the same name. This merges
    // any such duplicates (oldest row wins, its products are kept pointed at
    // it) every load — a no-op once there are no duplicates left — and then
    // enforces uniqueness going forward so it can't happen again.
    try {
        $dupGroups = $db->query("SELECT store_id, name, MIN(id) AS keep_id FROM categories GROUP BY store_id, name HAVING COUNT(*) > 1")->fetchAll();
        foreach ($dupGroups as $g) {
            $dupStmt = $db->prepare("SELECT id FROM categories WHERE store_id=? AND name=? AND id<>?");
            $dupStmt->execute([$g['store_id'], $g['name'], $g['keep_id']]);
            $dupIds = $dupStmt->fetchAll(PDO::FETCH_COLUMN);
            if ($dupIds) {
                $placeholders = implode(',', array_fill(0, count($dupIds), '?'));
                $db->prepare("UPDATE products SET category_id=? WHERE category_id IN ($placeholders)")
                    ->execute(array_merge([$g['keep_id']], $dupIds));
                $db->prepare("DELETE FROM categories WHERE id IN ($placeholders)")->execute($dupIds);
            }
        }
    } catch (Exception $e) { /* categories table not present yet on a brand-new install */
    }
    try {
        $db->exec("DROP INDEX IF EXISTS uniq_category_name");
    } catch (Exception $e) { /* wasn't there — fine */
    }
    try {
        $db->exec("ALTER TABLE categories DROP CONSTRAINT IF EXISTS categories_name_key");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE categories ADD CONSTRAINT uniq_category_store_name UNIQUE (store_id, name)");
    } catch (Exception $e) { /* already unique, or old dupes remain from a race — safe to ignore either way */
    }

    // Same reasoning for products.barcode — two different stores can each
    // legitimately have a product that happens to share a barcode (or both
    // have none), so the constraint moves from "unique everywhere" to
    // "unique within a store". NULL barcodes are still allowed to repeat
    // any number of times (MySQL's UNIQUE index treatment of NULL).
    try {
        $db->exec("DROP INDEX IF EXISTS barcode");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products DROP CONSTRAINT IF EXISTS products_barcode_key");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE products ADD CONSTRAINT uniq_product_store_barcode UNIQUE (store_id, barcode)");
    } catch (Exception $e) {
    }

    // Unique indexes on the synchronised identities of the APPEND-ONLY ledger.
    // Mirrors the till's constraints exactly. The push handler's SELECT-before-
    // INSERT duplicate check is advisory and loses to two overlapping pushes;
    // this index is the part that actually guarantees one row per cloud_uid.
    // Safe with NULLs, so any number of never-synced rows coexist.
    $uidDriverCloud = '';
    try {
        $uidDriverCloud = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Exception $e) {
    }
    $uidDdlErrorsCloud = [];
    foreach (
        [
            'deliveries' => 'uniq_deliveries_cloud_uid',
            'batches'   => 'uniq_batches_batch_uid_product',
            'warehouse' => 'uniq_warehouse_cloud_uid',
        ] as $uidTableCloud => $uidConstraintCloud
    ) {
        $uidColsCloud = $uidTableCloud === 'batches' ? 'batch_uid, product_id' : 'cloud_uid';
        try {
            if ($uidDriverCloud === 'mysql') {
                $db->exec("DROP INDEX {$uidConstraintCloud} ON {$uidTableCloud}");
            } else {
                $db->exec("ALTER TABLE {$uidTableCloud} DROP CONSTRAINT IF EXISTS {$uidConstraintCloud}");
            }
        } catch (Exception $e) { /* wasn't there — fine */
        }
        try {
            if ($uidDriverCloud === 'mysql') {
                $db->exec("ALTER TABLE {$uidTableCloud} ADD UNIQUE KEY {$uidConstraintCloud} ({$uidColsCloud})");
            } else {
                $db->exec("ALTER TABLE {$uidTableCloud} ADD CONSTRAINT {$uidConstraintCloud} UNIQUE ({$uidColsCloud})");
            }
        } catch (Exception $e) {
            // Previously swallowed. A legacy database holding duplicate cloud_uids makes
            // this ALTER fail, leaving NO uniqueness guarantee with nothing to show it.
            $uidDdlErrorsCloud[] = $uidTableCloud . '.' . $uidConstraintCloud . ': ' . $e->getMessage();
        }
    }

    // Verify rather than assume: the parity tests only assert the constraint NAME is
    // present in the source, never that the index exists in the database.
    foreach (verifyUidConstraints($db, $uidDriverCloud) as $uidIssueCloud) {
        error_log('[schema] MISSING sync constraint: ' . $uidIssueCloud);
    }
    if (!empty($uidDdlErrorsCloud)) {
        error_log('[schema] Constraint DDL reported errors (legacy duplicates are the usual cause): ' . implode(' | ', $uidDdlErrorsCloud));
    }

    // Settings move from one global row per key to one row per (store_id,key)
    // — each store's shop name/logo/currency/tax rate/etc. now genuinely
    // belongs to just that store.
    try {
        $db->exec("ALTER TABLE settings ADD COLUMN store_id INT NOT NULL DEFAULT 1");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE settings DROP CONSTRAINT IF EXISTS settings_pkey; ALTER TABLE settings ADD PRIMARY KEY (store_id, key)");
    } catch (Exception $e) {
    }

    // ══════════════════════════════════════════════════════════════
    //  MONTHLY SALES SUMMARY (Automated Sales Retention & Archiving)
    // ══════════════════════════════════════════════════════════════
    $db->exec("CREATE TABLE IF NOT EXISTS monthly_sales_summary (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        store_id INT DEFAULT 1,
        year_month VARCHAR(7) NOT NULL,
        total_revenue NUMERIC(12,2) DEFAULT 0.00,
        total_profit NUMERIC(12,2) DEFAULT 0.00,
        total_transactions INT DEFAULT 0,
        total_items_sold INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_monthly_sales_summary ON monthly_sales_summary (store_id, year_month)");

    // Default data — only for the legacy Store #1 migration path (a brand
    // new store created via Sign Up gets its own defaults inserted directly
    // in the signup handler instead of here).
    $db->exec("INSERT INTO settings (store_id,key,value) VALUES (1,'shop_name','ProCast'),(1,'currency','₱'),(1,'vat_rate','0'),(1,'tax_rate','0'),(1,'sales_retention_days','30'),(1,'auto_cleanup_enabled','1') ON CONFLICT (store_id,key) DO NOTHING");
    $db->exec("UPDATE settings SET value='ProCast' WHERE key='shop_name' AND (value='POS SYSTEM' OR value='PANGGA STORE' OR value='PANGGA POS' OR value='' OR value IS NULL)");
    try {
        $db->exec("UPDATE stores SET name='ProCast' WHERE name='POS SYSTEM' OR name='PANGGA STORE' OR name='PANGGA POS' OR name='' OR name IS NULL");
    } catch (Exception $e) {
    }
    $db->exec("INSERT INTO categories (store_id,name,sort_order) VALUES (1,'Food',0),(1,'Drinks',1),(1,'Snacks',2),(1,'Desserts',3),(1,'Others',4) ON CONFLICT (store_id,name) DO NOTHING");
    // Admin user — hash generated HERE on this server
    $count = $db->query("SELECT COUNT(*) FROM users WHERE username='admin'")->fetchColumn();
    if (!$count) {
        $hash = password_hash('admin123', PASSWORD_DEFAULT);
        $db->prepare("INSERT INTO users (username,password,full_name,role,email,store_id) VALUES ('admin',?,'Admin','owner',?,1)")->execute([$hash, BREVO_SENDER_EMAIL ?: null]);
    } elseif (BREVO_SENDER_EMAIL !== '') {
        try {
            $db->prepare("UPDATE users SET email=? WHERE username='admin' AND (email IS NULL OR email='')")->execute([BREVO_SENDER_EMAIL]);
        } catch (Exception $e) {
        }
    }
    // Only stamp the version when the columns the sync write path actually
    // needs are REALLY there.
    //
    // Stamping it unconditionally is what turned a single failed ALTER into a
    // permanent one: schema_meta then read "current", the gate skipped
    // installDB() forever after, and the database stayed broken until someone
    // hand-edited the version number. Leaving it unstamped costs one extra
    // migration run and is the only thing that lets a transient failure (a
    // rolled-back transaction, a revoked grant, a dropped connection) heal
    // itself on the next request instead of needing a human.
    $productColumnGaps = [];
    try {
        $haveCols = [];
        foreach (
            $db->query(
                "SELECT column_name FROM information_schema.columns "
                    . "WHERE table_schema = current_schema() AND table_name = 'products'"
            )->fetchAll(PDO::FETCH_COLUMN) as $c
        ) {
            $haveCols[strtolower((string)$c)] = true;
        }
        foreach (
            [
                'name',
                'store_id',
                'cloud_uid',
                'barcode',
                'price',
                'cost_price',
                'quantity',
                'store_quantity',
                'category_id',
                'image_path',
                'image_data',
                'unit_type',
                'unit_size',
                'low_stock_threshold',
                'brand',
                'supplier',
                'promo_price',
                'pack_qty',
                'pack_barcode',
                'pack_price',
                'case_qty',
                'case_barcode',
                'case_price',
            ] as $needed
        ) {
            if (!isset($haveCols[$needed])) $productColumnGaps[] = 'products.' . $needed;
        }
    } catch (\Throwable $e) {
        // Can't introspect (locked/permission) -- don't block the stamp on that.
        $productColumnGaps = [];
    }

    if ($productColumnGaps) {
        error_log('[schema] NOT recording version ' . SCHEMA_VERSION
            . ' because the migration is incomplete: ' . implode(', ', $productColumnGaps)
            . '. It will be retried on the next request.');
    } else {
        $db->exec("UPDATE schema_meta SET version = " . SCHEMA_VERSION . " WHERE id = 1");
    }
}

// ── JSON RESPONSE ──
// $status is optional and defaults to 200 so every existing call site keeps
// working unchanged. It exists because the sync auth gate needs to distinguish
// 401 (bad token) from 503 (token not configured server-side), and a monitor or
// proxy cannot tell those apart from the body alone.
function json(bool $ok, $data = null, string $err = '', int $status = 200): void
{
    if ($status !== 200) {
        http_response_code($status);
    }
    header('Content-Type: application/json');
    // Every API response is dynamic/session-specific data (categories,
    // products, stats, etc.) — it must never be served from a stale cache
    // (browser HTTP cache, or InfinityFree's Cloudflare edge) on refresh.
    // Without this, a just-deleted category (or any other change) can
    // reappear after a hard reload even though the DB is already correct.
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $r = ['success' => $ok];
    if ($data !== null) $r['data'] = $data;
    if ($err) $r['error'] = $err;
    echo json_encode($r);
    exit;
}

// ── AUTH HELPERS ──
function loggedIn(): bool
{
    return !empty($_SESSION['uid']);
}
function requireLogin(): void
{
    if (!loggedIn()) {
        header('Location: ?page=login');
        exit;
    }
    // A Super Admin can suspend a store while its cashiers are already signed
    // in. PHP sessions live in server-side files that nothing here can reach
    // from the platform-admin app, so the session itself has to be re-checked
    // against the store status on every guarded request. This is the single
    // choke point the whole online site and the ProCast App funnel through.
    enforceStoreStanding((int)($_SESSION['store_id'] ?? 1));
}

/**
 * Signs the current session out when its store is no longer 'active', and shows
 * the merchant a professional blocked screen instead of a bare redirect.
 *
 * Deliberately fails OPEN when the platform lifecycle columns are absent (a POS
 * schema from before the platform migrations) so an un-migrated install is never
 * bricked; it fails CLOSED the moment the status column exists, which is what
 * makes a suspension actually take effect.
 */
function enforceStoreStanding(int $storeId): void
{
    if (empty($_SESSION['uid'])) {
        return;
    }
    static $checked = [];
    if (isset($checked[$storeId])) {
        return;
    }
    $checked[$storeId] = true;
    try {
        $st = db()->prepare("SELECT status, rejection_reason FROM stores WHERE id=? LIMIT 1");
        $st->execute([$storeId]);
        $row = $st->fetch();
    } catch (\Throwable $e) {
        return; // pre-migration schema: nothing to enforce
    }
    if (!$row) {
        return;
    }
    $status = (string)($row['status'] ?? 'active');
    if ($status !== 'active' && $status !== '') {
        renderAccessRevoked($status, (string)($row['rejection_reason'] ?? ''));
    }

    try {
        $uSt = db()->prepare("SELECT account_status, trial_ends_at, role FROM users WHERE id=? LIMIT 1");
        $uSt->execute([(int)$_SESSION['uid']]);
        $uRow = $uSt->fetch();
        if ($uRow) {
            $uStatus = (string)($uRow['account_status'] ?? 'ACTIVE');
            if ($uRow['role'] === 'owner' && $uStatus === 'TRIAL') {
                if (!empty($uRow['trial_ends_at']) && strtotime((string)$uRow['trial_ends_at']) <= time()) {
                    db()->prepare("UPDATE users SET account_status = 'LOCKED' WHERE id = ?")->execute([(int)$_SESSION['uid']]);
                    db()->prepare("UPDATE stores SET status = 'suspended', rejection_reason = ? WHERE id = ?")
                        ->execute(['Your 7-day trial has ended. Please enter the 6-digit access code provided by the Super Admin to activate your account.', $storeId]);
                    $uStatus = 'LOCKED';
                }
            }
            if ($uStatus === 'LOCKED' || $uStatus === 'REJECTED' || $uStatus === 'PENDING') {
                renderAccessRevoked(
                    $uStatus === 'LOCKED' ? 'suspended' : 'rejected',
                    $uStatus === 'LOCKED' ? 'Your 7-day trial has ended. Please enter the 6-digit access code provided by the Super Admin to activate your account.' : 'Your account access has been restricted.'
                );
            }
        }
    } catch (\Throwable $e) {
    }
}

/** Clears the session + remember cookie, then renders the blocked screen and stops. */
function renderAccessRevoked(string $status, string $reason): void
{
    $isSuspended = ($status === 'suspended');
    $_SESSION = [];
    session_regenerate_id(true);
    clearAuthToken();

    http_response_code(403);
    $heading = $isSuspended ? 'Your ProCast account has been suspended' : 'Your ProCast account is no longer active';
    $detail  = $isSuspended
        ? 'Access to the online system, the local POS and the ProCast App has been paused by the store administrator.'
        : 'This store is not currently active on ProCast, so access has been paused by the store administrator.';
    $help    = $isSuspended
        ? 'To restore access, contact your store administrator or ProCast support.'
        : 'Please contact your store administrator or ProCast support for the current status of this store.';
    $reasonHtml = '';
    if (trim($reason) !== '' && trim($reason) !== 'Not given') {
        $reasonHtml = '<p style="margin:0 0 4px;font-size:.72rem;letter-spacing:.09em;text-transform:uppercase;color:#94a3b8;">Reason on record</p>'
            . '<p style="margin:0;color:#e2e8f0;font-size:.95rem;line-height:1.55;">' . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '</p>';
    }
    echo '<!DOCTYPE html><html lang="en"><head>\n    <meta name="text-scale" content="scale" />\n    <meta name="color-scheme" content="light dark" /><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . ' — ProCast</title>'
        . '<link rel="stylesheet" href="assets/style.css"></head>'
        . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'padding:24px;background:#0b1120;color:#f8fafc;font-family:system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif;">'
        . '<main style="width:100%;max-width:520px;background:#111827;border:1px solid #1f2937;border-radius:16px;'
        . 'padding:36px 32px;box-shadow:0 24px 60px rgba(0,0,0,.45);text-align:center;">'
        . '<div style="width:64px;height:64px;margin:0 auto 20px;border-radius:999px;display:flex;align-items:center;'
        . 'justify-content:center;background:' . ($isSuspended ? 'rgba(245,158,11,.14)' : 'rgba(239,68,68,.14)') . ';'
        . 'border:1px solid ' . ($isSuspended ? 'rgba(245,158,11,.35)' : 'rgba(239,68,68,.35)') . ';'
        . 'color:' . ($isSuspended ? '#fbbf24' : '#f87171') . ';font-size:30px;font-weight:700;">'
        . ($isSuspended ? '&#10073;' : '&#10005;') . '</div>'
        . '<h1 style="margin:0 0 12px;font-size:1.35rem;line-height:1.35;font-weight:700;">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h1>'
        . '<p style="margin:0 0 18px;color:#cbd5e1;font-size:.98rem;line-height:1.6;">' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<div style="margin:0 0 20px;padding:14px 16px;background:#0b1120;border:1px solid #1f2937;border-radius:10px;text-align:left;">'
        . $reasonHtml . '</div>'
        . '<p style="margin:0 0 22px;color:#94a3b8;font-size:.9rem;line-height:1.6;">' . htmlspecialchars($help, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<a href="?page=login" style="display:inline-block;padding:11px 22px;border-radius:9px;background:#2563eb;color:#fff;'
        . 'text-decoration:none;font-weight:600;font-size:.92rem;">Return to sign in</a>'
        . '</main></body></html>';
    exit;
}

// ── PERSISTENT LOGIN ("stay signed in" remember token) ──
// PHP sessions live in files on the server's LOCAL disk — which on Render is
// wiped on every deploy/restart — and a browser-close used to kill the cookie
// too. Users were being logged out by things that should never log them out:
// a redeploy, the free-tier idle shutdown, locking their phone. The fix is a
// random token in the DATABASE (which survives everything) mirrored by a
// long-lived cookie in the browser: whenever the PHP session is gone, the
// token silently rebuilds the login. Only tapping Logout ends a session for
// real — it deletes the token row and the cookie.
define('AUTH_COOKIE', 'pos_remember');
define('AUTH_TOKEN_TTL', 30 * 24 * 3600); // 30 days, matching the cookie

function createAuthToken(int $userId): void
{
    try {
        $token = bin2hex(random_bytes(32));
        // Store ONLY the SHA-256 hash — a database leak must never yield
        // usable login cookies. Housekeeping: drop this user's expired rows.
        db()->prepare("DELETE FROM auth_tokens WHERE user_id=? AND expires_at < NOW()")->execute([$userId]);
        db()->prepare("INSERT INTO auth_tokens (user_id, token_hash, expires_at) VALUES (?,?,NOW() + INTERVAL '30 days')")
            ->execute([$userId, hash('sha256', $token)]);
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie(AUTH_COOKIE, $token, [
            'expires'  => time() + AUTH_TOKEN_TTL,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } catch (Exception $e) {
        /* remember-me is a convenience — never block the actual login on it */
    }
}

// Rebuilds $_SESSION from the remember cookie when the server-side session is
// gone (deploy, restart, idle shutdown). Called once before the API handler
// and page routing — the static guard keeps it to a single attempt per request.
function restoreLoginFromCookie(): void
{
    static $tried = false;
    if ($tried || loggedIn()) return;
    $tried = true;
    $token = $_COOKIE[AUTH_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) return;
    try {
        $st = db()->prepare("SELECT u.id,u.username,u.full_name,u.role,u.email,u.store_id FROM auth_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.expires_at > NOW() LIMIT 1");
        $st->execute([hash('sha256', $token)]);
        $row = $st->fetch();
        if (!$row) return;
        // Suspend deletes this store's auth_tokens, so the lookup above already
        // fails. This guards the race where a token row is minted again (or a
        // reactivate/suspend lands between the two statements) and makes the
        // remembered-login path obey the same store status as a fresh sign-in.
        $sSt = db()->prepare("SELECT status, rejection_reason FROM stores WHERE id=? LIMIT 1");
        $sSt->execute([(int)($row['store_id'] ?: 1)]);
        $sRow = $sSt->fetch();
        if ($sRow && (string)($sRow['status'] ?? 'active') !== 'active') {
            renderAccessRevoked((string)$sRow['status'], (string)($sRow['rejection_reason'] ?? ''));
        }
        $_SESSION['uid'] = (int)$row['id'];
        $_SESSION['username'] = $row['username'];
        $_SESSION['full_name'] = $row['full_name'];
        $_SESSION['role'] = $row['role'];
        $_SESSION['email'] = $row['email'];
        $_SESSION['store_id'] = (int)($row['store_id'] ?: 1);
    } catch (Exception $e) {
        /* table not created yet (very first deploy) or DB hiccup — stay logged out */
    }
}

function clearAuthToken(): void
{
    $token = $_COOKIE[AUTH_COOKIE] ?? '';
    if (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) {
        try {
            db()->prepare("DELETE FROM auth_tokens WHERE token_hash=?")->execute([hash('sha256', $token)]);
        } catch (Exception $e) { /* ignore — logout must always succeed */
        }
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie(AUTH_COOKIE, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    unset($_COOKIE[AUTH_COOKIE]);
}
// Every data query in the app is scoped by this — the logged-in user's
// own store. Falls back to 1 (legacy Store #1) only as a last-resort guard;
// in normal operation it's always set at login time from users.store_id.
function currentStoreId(): int
{
    return (int)($_SESSION['store_id'] ?? 1);
}

// ── SALES RETENTION & CLEANUP HELPERS ──
/**
 * Per-request memo for getStoreSettingVal().
 *
 * This was previously a bare SELECT run on EVERY call, and settings are read
 * far more often than they are written: checkAutoSalesCleanup() alone reads
 * three separate keys (auto_cleanup_enabled, sales_retention_days,
 * last_sales_cleanup) at the top of both get_stats and get_transactions --
 * the two hottest read endpoints -- and the dashboard/page render reads
 * currency, shop_name, logo and tax rates on top of that. Each of those was
 * an extra round trip to a REMOTE PostgreSQL instance on every single request,
 * for data that cannot change mid-request.
 *
 * The cache lives only for the duration of one request (a static local in the
 * function), so nothing is shared between users and there is no cross-request
 * staleness window at all. Anything that writes a setting must call
 * clearStoreSettingCache() so later reads in the SAME request see the new
 * value -- see pruneOldSales() and the save_settings / upload_shop_logo /
 * remove_shop_logo cases, which are the online writers of these keys.
 */
function clearStoreSettingCache(?int $storeId = null): void
{
    // Clear everything. The memo is small (a handful of keys per store) and a
    // save request touches one store, so a selective wipe would add branching
    // for no measurable benefit.
    $GLOBALS['__store_setting_memo'] = [];
}

/**
 * Read one store setting, memoized for the remainder of this request.
 *
 * The currency fixup is applied AFTER the cache so an empty/corrupt stored
 * value still resolves to '₱' exactly as before -- caching must not change the
 * returned value for any input.
 */
function getStoreSettingVal(string $key, string $default = '', ?int $storeId = null): string
{
    $sid = ($storeId && $storeId > 0) ? $storeId : (loggedIn() ? currentStoreId() : 1);
    if (!isset($GLOBALS['__store_setting_memo']) || !is_array($GLOBALS['__store_setting_memo'])) {
        $GLOBALS['__store_setting_memo'] = [];
    }
    $memoKey = $sid . "\0" . $key;
    if (array_key_exists($memoKey, $GLOBALS['__store_setting_memo'])) {
        $raw = $GLOBALS['__store_setting_memo'][$memoKey];
        if ($raw === null) {
            return ($key === 'currency') ? '₱' : $default;
        }
        $strVal = (string)$raw;
        if ($key === 'currency' && ($strVal === '' || str_contains($strVal, '?') || $strVal === 'PHP')) {
            return '₱';
        }
        return $strVal;
    }
    $raw = null;
    try {
        $stmt = db()->prepare("SELECT value FROM settings WHERE (store_id = ? OR (store_id IS NULL AND ? = 1)) AND key = ? ORDER BY store_id ASC NULLS LAST LIMIT 1");
        $stmt->execute([$sid, $sid, $key]);
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null) {
            $raw = (string)$val;
        }
    } catch (\Throwable $e) {
    }
    $GLOBALS['__store_setting_memo'][$memoKey] = $raw;
    if ($raw === null) {
        return ($key === 'currency') ? '₱' : $default;
    }
    if ($key === 'currency' && ($raw === '' || str_contains($raw, '?') || $raw === 'PHP')) {
        return '₱';
    }
    return $raw;
}

function pruneOldSales(?int $storeId = null, ?int $forceDays = null): array
{
    $sid = ($storeId && $storeId > 0) ? $storeId : (loggedIn() ? currentStoreId() : 1);
    $days = $forceDays !== null ? $forceDays : (int)getStoreSettingVal('sales_retention_days', '30', $sid);
    if ($days <= 0) {
        return [
            'success' => true,
            'deleted_count' => 0,
            'archived_months' => 0,
            'message' => 'Retention is disabled (Keep All).'
        ];
    }

    $db = db();
    $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));

    // 1. Aggregate transactions by month for historical summary
    $txAggStmt = $db->prepare("SELECT 
        COALESCE(t.store_id, ?) AS store_id,
        TO_CHAR(t.created_at, 'YYYY-MM') AS year_month,
        COUNT(*) AS tx_count,
        COALESCE(SUM(t.total - t.voided_total), 0) AS total_revenue
    FROM transactions t
    WHERE (t.store_id = ? OR (t.store_id IS NULL AND ? = 1))
      AND t.created_at < ?
    GROUP BY COALESCE(t.store_id, ?), TO_CHAR(t.created_at, 'YYYY-MM')");
    $txAggStmt->execute([$sid, $sid, $sid, $cutoff, $sid]);

    $monthlyData = [];
    while ($row = $txAggStmt->fetch()) {
        $ym = (string)$row['year_month'];
        $monthlyData[$ym] = [
            'store_id' => (int)$row['store_id'],
            'year_month' => $ym,
            'total_revenue' => (float)$row['total_revenue'],
            'total_transactions' => (int)$row['tx_count'],
            'total_profit' => 0.0,
            'total_items_sold' => 0
        ];
    }

    // 2. Aggregate item profit and quantities sold by month
    $itemsAggStmt = $db->prepare("SELECT 
        COALESCE(t.store_id, ?) AS store_id,
        TO_CHAR(t.created_at, 'YYYY-MM') AS year_month,
        COALESCE(SUM(ti.quantity - COALESCE(ti.voided_qty, 0)), 0) AS items_sold,
        COALESCE(SUM(
            CASE WHEN ti.cost_price IS NOT NULL 
                 THEN (ti.price - ti.cost_price) * (ti.quantity - COALESCE(ti.voided_qty, 0))
                 ELSE 0 
            END
        ), 0) AS total_profit
    FROM transaction_items ti
    JOIN transactions t ON t.id = ti.transaction_id
    WHERE (t.store_id = ? OR (t.store_id IS NULL AND ? = 1))
      AND t.created_at < ?
    GROUP BY COALESCE(t.store_id, ?), TO_CHAR(t.created_at, 'YYYY-MM')");
    $itemsAggStmt->execute([$sid, $sid, $sid, $cutoff, $sid]);

    while ($row = $itemsAggStmt->fetch()) {
        $ym = (string)$row['year_month'];
        if (!isset($monthlyData[$ym])) {
            $monthlyData[$ym] = [
                'store_id' => (int)$row['store_id'],
                'year_month' => $ym,
                'total_revenue' => 0.0,
                'total_transactions' => 0,
                'total_profit' => (float)$row['total_profit'],
                'total_items_sold' => (int)$row['items_sold']
            ];
        } else {
            $monthlyData[$ym]['total_profit'] = (float)$row['total_profit'];
            $monthlyData[$ym]['total_items_sold'] = (int)$row['items_sold'];
        }
    }

    // 3. Upsert into monthly_sales_summary
    if (!empty($monthlyData)) {
        $upsertStmt = $db->prepare("INSERT INTO monthly_sales_summary 
            (store_id, year_month, total_revenue, total_profit, total_transactions, total_items_sold, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
            ON CONFLICT (store_id, year_month) DO UPDATE SET
                total_revenue = monthly_sales_summary.total_revenue + EXCLUDED.total_revenue,
                total_profit = monthly_sales_summary.total_profit + EXCLUDED.total_profit,
                total_transactions = monthly_sales_summary.total_transactions + EXCLUDED.total_transactions,
                total_items_sold = monthly_sales_summary.total_items_sold + EXCLUDED.total_items_sold,
                updated_at = CURRENT_TIMESTAMP");
        foreach ($monthlyData as $m) {
            $upsertStmt->execute([
                $m['store_id'] ?: 1,
                $m['year_month'],
                $m['total_revenue'],
                $m['total_profit'],
                $m['total_transactions'],
                $m['total_items_sold']
            ]);
        }
    }

    // 4. Delete the old transactions (foreign key CASCADE removes items & voids automatically)
    $delStmt = $db->prepare("DELETE FROM transactions WHERE (store_id = ? OR (store_id IS NULL AND ? = 1)) AND created_at < ?");
    $delStmt->execute([$sid, $sid, $cutoff]);
    $deletedCount = $delStmt->rowCount();

    // 5. Update last_sales_cleanup timestamp
    $nowStr = date('Y-m-d H:i:s');
    $updStmt = $db->prepare("INSERT INTO settings (store_id, key, value) VALUES (?, 'last_sales_cleanup', ?) ON CONFLICT (store_id, key) DO UPDATE SET value = EXCLUDED.value");
    $updStmt->execute([$sid, $nowStr]);
    unset($_SESSION['store_settings_' . $sid]);
    // last_sales_cleanup just changed; drop the per-request memo so a second
    // checkAutoSalesCleanup() in the SAME request sees the new timestamp
    // instead of the pre-prune one and immediately pruning again.
    clearStoreSettingCache();

    return [
        'success' => true,
        'deleted_count' => $deletedCount,
        'archived_months' => count($monthlyData),
        'cutoff' => $cutoff,
        'last_cleanup' => $nowStr
    ];
}

/**
 * Atomically claim the daily cleanup slot for a store.
 *
 * Returns true for EXACTLY ONE caller per 24h window. The claim is done with a
 * conditional UPDATE (not a SELECT-then-UPDATE) so concurrent requests racing
 * through checkAutoSalesCleanup() cannot all decide they are the winner.
 *
 * The stored timestamp is advanced at CLAIM time rather than at the end of the
 * prune. A prune that then dies is logged and retried on the next window
 * instead of hammering the database on every subsequent request.
 */
function claimSalesCleanupSlot(int $sid, int $windowSeconds = 86400): bool
{
    try {
        $db = db();
        $isMysql = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql');
        $now = date('Y-m-d H:i:s');
        $cutoff = date('Y-m-d H:i:s', time() - $windowSeconds);
        $keyCol = $isMysql ? '`key`' : '"key"';

        // Only claim while the stored value is still older than the cutoff.
        // An empty/NULL value means "never cleaned" and is eligible.
        $sql = "UPDATE settings SET value = ? WHERE store_id = ? AND {$keyCol} = 'last_sales_cleanup'"
            . " AND (value IS NULL OR value = '' OR value < ?)";
        $upd = $db->prepare($sql);
        $upd->execute([$now, $sid, $cutoff]);
        if ($upd->rowCount() > 0) return true;

        // No claimable row. Either another request just claimed it, or the row
        // has never been created -- try to create it, and win only if we are the
        // process that actually inserted the row.
        if ($isMysql) {
            $ins = $db->prepare("INSERT IGNORE INTO settings (store_id, {$keyCol}, value) VALUES (?, 'last_sales_cleanup', ?)");
        } else {
            $ins = $db->prepare("INSERT INTO settings (store_id, {$keyCol}, value) VALUES (?, 'last_sales_cleanup', ?) ON CONFLICT (store_id, {$keyCol}) DO NOTHING");
        }
        $ins->execute([$sid, $now]);
        return $ins->rowCount() === 1;
    } catch (\Throwable $e) {
        // If we cannot claim we must NOT prune -- that would reintroduce the
        // concurrent-prune storm this function exists to prevent.
        error_log('[claimSalesCleanupSlot] ' . $e->getMessage());
        return false;
    }
}

/**
 * Run a claimed prune AFTER the response has been flushed to the client.
 *
 * pruneOldSales() archives monthly totals and then DELETEs every transaction
 * older than the retention window. That is inherently multi-minute on a remote
 * PostgreSQL instance, and it used to run inline at the top of get_stats /
 * get_transactions -- so whichever unlucky request happened to be the first
 * after the 24h mark sat there for minutes holding the user's UI hostage.
 *
 * fastcgi_finish_request() hands the response back immediately; the prune then
 * runs during shutdown while the user is already looking at their dashboard.
 */
function scheduleDeferredSalesPrune(int $sid, int $days): void
{
    static $scheduled = false;
    if ($scheduled) return; // one deferral per request is plenty
    $scheduled = true;

    $runPrune = function () use ($sid, $days) {
        try {
            pruneOldSales($sid, $days);
        } catch (\Throwable $e) {
            error_log('[deferredSalesPrune] ' . $e->getMessage());
        }
    };

    if (function_exists('fastcgi_finish_request')) {
        register_shutdown_function(function () use ($runPrune) {
            ignore_user_abort(true);
            // fastcgi_finish_request() flushes the response and closes the
            // connection to the client, then returns. Do NOT clear the output
            // buffers first -- these hooks also fire on full HTML page renders,
            // and discarding a buffer there would blank the page.
            if (!@fastcgi_finish_request()) return;
            $runPrune();
        });
    } else {
        // No FastCGI (Apache/mod_php, PHP CLI): we cannot cut the response
        // short, but deferring to shutdown at least keeps it off the query path.
        register_shutdown_function($runPrune);
    }
}

/**
 * Cheap eligibility check for the daily sales prune.
 *
 * Every step here is O(1): the three setting reads are served by the
 * per-request memo, and the claim is a single conditional UPDATE. The expensive
 * work is deferred, so no read endpoint ever blocks on it.
 */
function checkAutoSalesCleanup(?int $storeId = null): void
{
    $sid = ($storeId && $storeId > 0) ? $storeId : (loggedIn() ? currentStoreId() : 1);
    $enabled = getStoreSettingVal('auto_cleanup_enabled', '1', $sid);
    if ($enabled === '0' || $enabled === 'false') return;
    $days = (int)getStoreSettingVal('sales_retention_days', '30', $sid);
    if ($days <= 0) return;
    $last = getStoreSettingVal('last_sales_cleanup', '', $sid);
    if ($last !== '' && (time() - strtotime($last)) < 86400) return;

    // Only let a small share of eligible requests even attempt the claim, so a
    // burst of concurrent requests cannot serialise behind one winner.
    if (mt_rand(1, 100) > 5) return;

    if (!claimSalesCleanupSlot($sid)) return; // someone else already won today
    scheduleDeferredSalesPrune($sid, $days);
}

// ── LOGIN RATE LIMITING ──
// 5 failed attempts for the same username within 15 minutes locks that
// username out for the rest of that window (not the IP alone, since shared
// store wifi/NAT can put many legitimate staff behind one IP; not the
// account alone with no time window, since that would let an attacker
// permanently lock a cashier out just by guessing their username).
const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_LOCKOUT_MINUTES = 15;

function clientIp(): string
{
    $raw = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    if (str_contains($raw, ',')) {
        $parts = explode(',', $raw);
        $raw = trim($parts[0]);
    }
    $raw = trim($raw);
    if (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6)) {
        return $raw;
    }
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '127.0.0.1';
}

// Returns minutes remaining locked out, or 0 if not currently locked.
function loginLockoutMinutesLeft(PDO $db, string $identifier): int
{
    $stmt = $db->prepare(
        "SELECT COUNT(*) c, MAX(attempted_at) last_attempt FROM login_attempts
         WHERE identifier=? AND success=0 AND attempted_at > CURRENT_TIMESTAMP - (? * INTERVAL '1 minute')"
    );
    $stmt->execute([$identifier, LOGIN_LOCKOUT_MINUTES]);
    $row = $stmt->fetch();
    if ((int)($row['c'] ?? 0) < LOGIN_MAX_ATTEMPTS) return 0;
    $elapsedMin = (time() - strtotime($row['last_attempt'])) / 60;
    $left = LOGIN_LOCKOUT_MINUTES - $elapsedMin;
    return $left > 0 ? (int)ceil($left) : 0;
}

function recordLoginAttempt(PDO $db, string $identifier, bool $success): void
{
    $db->prepare("INSERT INTO login_attempts (identifier, ip, success) VALUES (?, ?, ?)")
        ->execute([$identifier, clientIp(), $success ? 1 : 0]);
    // A successful login clears that username's recent failures, so a
    // legitimate owner who mistypes their password a few times then gets it
    // right isn't left one bad attempt away from a lockout later.
    if ($success) {
        $db->prepare("DELETE FROM login_attempts WHERE identifier=? AND success=0")->execute([$identifier]);
    }
    // Cheap self-maintaining cleanup — no cron needed on shared hosting.
    if (mt_rand(1, 50) === 1) {
        $db->exec("DELETE FROM login_attempts WHERE attempted_at < CURRENT_TIMESTAMP - INTERVAL '60 minutes'");
    }
}

// ── PASSWORD-RECOVERY RATE LIMITING ──
// 3 recovery requests for the same identifier (username or email) within
// 60 minutes locks out further requests for the rest of that window. Looser
// than the login limiter's 5-per-15-min on purpose — a forgotten password
// is a rarer event than a mistyped one, and each allowed request sends a
// real email, so the ceiling is deliberately low.
const RECOVERY_MAX_ATTEMPTS = 3;
const RECOVERY_LOCKOUT_MINUTES = 60;

function recoveryLockoutMinutesLeft(PDO $db, string $identifier): int
{
    $stmt = $db->prepare(
        "SELECT COUNT(*) c, MAX(requested_at) last_attempt FROM recovery_attempts
         WHERE identifier=? AND requested_at > CURRENT_TIMESTAMP - (? * INTERVAL '1 minute')"
    );
    $stmt->execute([$identifier, RECOVERY_LOCKOUT_MINUTES]);
    $row = $stmt->fetch();
    if ((int)($row['c'] ?? 0) < RECOVERY_MAX_ATTEMPTS) return 0;
    $elapsedMin = (time() - strtotime($row['last_attempt'])) / 60;
    $left = RECOVERY_LOCKOUT_MINUTES - $elapsedMin;
    return $left > 0 ? (int)ceil($left) : 0;
}

function recordRecoveryAttempt(PDO $db, string $identifier): void
{
    $db->prepare("INSERT INTO recovery_attempts (identifier, ip) VALUES (?, ?)")
        ->execute([$identifier, clientIp()]);
    if (mt_rand(1, 50) === 1) {
        $db->exec("DELETE FROM recovery_attempts WHERE requested_at < CURRENT_TIMESTAMP - INTERVAL '60 minutes'");
    }
}

// Voiding requires an ADMIN password specifically — NOT the currently
// logged-in user's own password. A cashier's own (correct) password must be
// explicitly rejected here; only a password belonging to a role='owner'
// account authorizes a void. If the person voiding IS already logged in as
// an admin, this still succeeds seamlessly since their own password matches
// one of the owner accounts checked below — no special-case bypass needed.
function verifyAdminPassword(PDO $db, string $password): bool
{
    if ($password === '') {
        if (loggedIn() && in_array($_SESSION['role'] ?? '', ['owner', 'admin'], true)) {
            return true;
        }
        return false;
    }
    if (loggedIn() && in_array($_SESSION['role'] ?? '', ['owner', 'admin'], true)) {
        $uStmt = $db->prepare("SELECT password FROM users WHERE id=?");
        $uStmt->execute([$_SESSION['uid']]);
        $curHash = $uStmt->fetchColumn();
        if ($curHash && password_verify($password, $curHash)) return true;
    }
    $stmt = $db->prepare("SELECT password FROM users WHERE role IN ('owner', 'admin')");
    $stmt->execute();
    $admins = $stmt->fetchAll();
    foreach ($admins as $admin) {
        if (password_verify($password, $admin['password'])) return true;
    }
    return false;
}

// ── FAST, CACHED ML API CALL ──
// The single biggest cause of "slow forecasting" is that every page visit
// (dashboard highlights, forecast page, combo section) was independently
// hitting the external Render API — which is slow/cold-starts — with long
// timeouts (up to 10-35s), and NEVER reused a result even seconds apart.
// This helper fixes both problems:
//   1. Short-lived cache (settings table) — repeat calls within $ttl seconds
//      return instantly with zero network round-trip.
//   2. Aggressively short timeouts (2s connect / 4s total) — if the API is
//      cold or slow, we bail fast and let the caller fall back to a local
//      calculation instead of making the page hang.
function mlApiCall(PDO $db, string $url, array $payload, string $cacheKey, int $ttl = 300): ?array
{
    $ckey = 'ml_cache_' . $cacheKey;
    $cached = $db->prepare("SELECT value FROM ml_cache WHERE key=?");
    $cached->execute([$ckey]);
    $raw = $cached->fetchColumn();
    if ($raw) {
        $decoded = json_decode($raw, true);
        if ($decoded && isset($decoded['ts'], $decoded['data']) && (time() - $decoded['ts']) < $ttl) {
            $decoded['data']['_cached'] = true;
            return $decoded['data'];
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_TIMEOUT        => 4,   // total request budget — was 10-35s
        CURLOPT_CONNECTTIMEOUT => 2,   // give up fast if the service is cold/unreachable
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err || $code !== 200) return null;
    $decoded = json_decode($resp, true);
    if (!$decoded) return null;

    // Cache the good result so the NEXT request (dashboard reload, page
    // revisit, another cashier's device) is instant instead of hitting the
    // slow external API again.
    $store = $db->prepare("INSERT INTO ml_cache (key,value) VALUES (?,?) ON CONFLICT (key) DO UPDATE SET value=EXCLUDED.value");
    $store->execute([$ckey, json_encode(['ts' => time(), 'data' => $decoded])]);

    $decoded['_cached'] = false;
    return $decoded;
}

// ── SAME AS ABOVE, BUT FOR GET ENDPOINTS (e.g. /stores) ──
// The ML API's /stores endpoint takes no body, so it needs a plain GET
// instead of mlApiCall()'s POST. Cached for an hour since the list of
// trained models rarely changes between retrains.
//
// Uses a MUCH longer timeout than mlApiCall() on purpose: Render's free
// tier can take 20-30s to wake from a cold start. mlApiCall() keeps its
// timeout short because forecasts are requested constantly and a slow
// page beats a hung one — but /stores is called rarely and cached for an
// hour, so it's worth waiting out a cold start once instead of silently
// falling back to a 1-store list and caching that wrong result for an hour.
function mlApiGet(PDO $db, string $url, string $cacheKey, int $ttl = 3600, bool $forceRefresh = false): ?array
{
    $ckey = 'ml_cache_' . $cacheKey;
    if ($forceRefresh) {
        $db->prepare("DELETE FROM ml_cache WHERE key=?")->execute([$ckey]);
    } else {
        $cached = $db->prepare("SELECT value FROM ml_cache WHERE key=?");
        $cached->execute([$ckey]);
        $raw = $cached->fetchColumn();
        if ($raw) {
            $decoded = json_decode($raw, true);
            if ($decoded && isset($decoded['ts'], $decoded['data']) && (time() - $decoded['ts']) < $ttl) {
                $decoded['data']['_cached'] = true;
                return $decoded['data'];
            }
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_TIMEOUT        => 25,  // long enough to survive a Render cold start
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err || $code !== 200) return null;
    $decoded = json_decode($resp, true);
    if (!$decoded) return null;

    $store = $db->prepare("INSERT INTO ml_cache (key,value) VALUES (?,?) ON CONFLICT (key) DO UPDATE SET value=EXCLUDED.value");
    $store->execute([$ckey, json_encode(['ts' => time(), 'data' => $decoded])]);

    $decoded['_cached'] = false;
    return $decoded;
}

// ── EXTERNAL BARCODE LOOKUP (Open Food Facts) ──
// When a scanned barcode isn't already one of THIS store's own products, we
// don't have a name/brand/description/unit for it yet. Open Food Facts is a
// free, keyless, crowdsourced product database — good coverage for grocery
// and FMCG items (very common in a sari-sari/grocery inventory), spotty for
// niche local goods. It has NO expiry date field (that's batch-specific, not
// product-specific — no barcode format used at retail encodes it), so expiry
// stays a manual field regardless of this lookup.
// Cached for 30 days per barcode — a product's name/brand doesn't change day
// to day, so repeat scans (or a teammate scanning the same item later) are
// instant instead of re-hitting the external API.
function lookupProductByBarcodeExternal(PDO $db, string $barcode): ?array
{
    $ckey = 'offlookup_' . $barcode;
    $ttl = 2592000; // 30 days
    $cached = $db->prepare("SELECT value FROM ml_cache WHERE key=?");
    $cached->execute([$ckey]);
    $raw = $cached->fetchColumn();
    if ($raw) {
        $decoded = json_decode($raw, true);
        if ($decoded && isset($decoded['ts'], $decoded['data']) && (time() - $decoded['ts']) < $ttl) {
            return $decoded['data']; // may itself be null — a cached "not found" still saves a round trip
        }
    }

    $result = null;
    if (function_exists('curl_init')) {
        $ch = curl_init('https://world.openfoodfacts.org/api/v2/product/' . urlencode($barcode) . '.json?fields=product_name,brands,generic_name,quantity');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: PosSystem/1.0'],
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp && $code === 200) {
            $json = json_decode($resp, true);
            if (($json['status'] ?? 0) === 1 && !empty($json['product'])) {
                $p = $json['product'];
                // "quantity" comes back as free text like "230ml", "1.5 L", "500 g" —
                // split the leading number from the trailing unit and only keep it
                // when the unit matches one of the form's actual dropdown options.
                $unitSize = null;
                $unitType = null;
                if (!empty($p['quantity']) && preg_match('/([\d.,]+)\s*(ml|l|cl|g|kg|mg|lb|oz|fl\s*oz|gal|qt|pt|pcs|pc|pair|pr|dz|dozen|pk|pack|box|case|roll|pallet|bundle|btl|bottle|tube|sachet|blister)/i', $p['quantity'], $m)) {
                    $unitSize = (float) str_replace(',', '.', $m[1]);
                    $rawU = strtolower(preg_replace('/\s+/', '', $m[2]));
                    $map = [
                        'ml' => 'ml',
                        'l' => 'L',
                        'cl' => 'ml',
                        'g' => 'g',
                        'kg' => 'kg',
                        'mg' => 'mg',
                        'lb' => 'lb',
                        'oz' => 'oz',
                        'floz' => 'fl_oz',
                        'gal' => 'gal',
                        'qt' => 'qt',
                        'pt' => 'pt',
                        'pc' => 'pcs',
                        'pcs' => 'pcs',
                        'pr' => 'pair',
                        'pair' => 'pair',
                        'dz' => 'dozen',
                        'dozen' => 'dozen',
                        'pk' => 'pack',
                        'pack' => 'pack',
                        'box' => 'box',
                        'case' => 'case',
                        'roll' => 'roll',
                        'pallet' => 'pallet',
                        'bundle' => 'bundle',
                        'btl' => 'bottle',
                        'bottle' => 'bottle',
                        'tube' => 'tube',
                        'sachet' => 'sachet',
                        'blister' => 'blister'
                    ];
                    if ($rawU === 'cl') {
                        $unitSize = $unitSize * 10;
                        $unitType = 'ml';
                    } else {
                        $unitType = $map[$rawU] ?? 'pcs';
                    }
                }
                $result = [
                    'name'        => trim($p['product_name'] ?? '') ?: null,
                    'brand'       => trim(explode(',', $p['brands'] ?? '')[0] ?? '') ?: null,
                    'description' => trim($p['generic_name'] ?? '') ?: null,
                    'unit_size'   => $unitSize,
                    'unit_type'   => $unitType,
                ];
                // Nothing usable came back — treat same as not found.
                if (!array_filter($result)) $result = null;
            }
        }
    }

    // Cache the outcome either way (including "not found") so a bad/unknown
    // barcode doesn't get re-fetched from the external API on every scan.
    $store = $db->prepare("INSERT INTO ml_cache (key,value) VALUES (?,?) ON CONFLICT (key) DO UPDATE SET value=EXCLUDED.value");
    $store->execute([$ckey, json_encode(['ts' => time(), 'data' => $result])]);

    return $result;
}

// ═══════════════════════════════════════════════════
//  BATCH / DELIVERY HELPERS (FEFO lot tracking)
// ═══════════════════════════════════════════════════

// Deducts $qty units of $productId from its open batches, oldest/soonest-
// expiring first (a batch with no expiry date is treated as expiring last,
// so perishables always get consumed before shelf-stable goods). $location
// is 'warehouse' or 'store' — whichever pool is actually being depleted.
// This is pure bookkeeping on top of whatever the caller already did to
// products/warehouse_stock; it's expected (and safe) to under-deplete when a
// product has more sold/removed than any batch on record covers (legacy
// pre-batch stock) — the aggregate columns stay the real source of truth.
// Returns the batches actually touched, oldest-first, as
// [['batch_id'=>int,'qty'=>int], ...] so callers that need one audit row per
// batch (transfers, pull-outs, manual stock-out) can build them.
function depleteBatchesFEFO(PDO $db, int $productId, int $qty, string $location): array
{
    $consumed = [];
    if ($qty <= 0 || !$productId) return $consumed;
    $col = $location === 'store' ? 'qty_store' : 'qty_warehouse';
    // MUST stay byte-identical to the offline deployment's depleteBatchesFEFO().
    // Ordering is part of the sync contract: fefo_seq and batch_uid are shared
    // across installs, whereas the previous `created_at, id` tie-break used local
    // values, so tied expiry dates made each install consume a different lot and
    // silently diverge on cost_price/expiry attribution.
    $stmt = $db->prepare("SELECT id, $col AS avail FROM batches
        WHERE product_id=? AND $col > 0
        ORDER BY (expiry_date IS NULL) ASC, expiry_date ASC,
                 (fefo_seq IS NULL) ASC, fefo_seq ASC,
                 (batch_uid IS NULL) ASC, batch_uid ASC, id ASC");
    $stmt->execute([$productId]);
    $remaining = $qty;
    foreach ($stmt->fetchAll() as $b) {
        if ($remaining <= 0) break;
        $take = min($remaining, (int)$b['avail']);
        if ($take <= 0) continue;
        $db->prepare("UPDATE batches SET $col = $col - ? WHERE id=?")->execute([$take, $b['id']]);
        $consumed[] = ['batch_id' => (int)$b['id'], 'qty' => $take];
        $remaining -= $take;
    }
    return $consumed;
}

// Turns a depleteBatchesFEFO() result into one `warehouse` qty_out row per
// batch actually touched (so Recent Stock Movements/Product History can show
// exactly which lot a stock-out came from), plus one final row with no
// batch_id for any leftover quantity batches didn't cover — a stock-out is
// never silently dropped just because it outran what's on record as batches.
function logBatchOutMovements(PDO $db, int $productId, int $totalQty, array $consumed, string $note, int $uid, ?string $eventDate = null): void
{
    $covered = 0;
    foreach ($consumed as $c) {
        recordStockMovement($db, $productId, 0, (int)$c['qty'], $note, $uid, $eventDate, (int)$c['batch_id'], null);
        $covered += (int)$c['qty'];
    }
    $leftover = $totalQty - $covered;
    if ($leftover > 0) recordStockMovement($db, $productId, 0, $leftover, $note, $uid, $eventDate, null, null);
}

// Recomputes a product's single expiry_date field from its still-open
// batches (soonest expiry among batches that still have stock in either
// location) so the existing Low Stock/Expiring/Expired alert banner and
// Warehouse table — which both key off this one column — stay accurate
// without needing to be rewritten to understand batches directly. Only
// Parses various date input formats (YYYY-MM-DD, MM/DD/YYYY, etc.) into ISO Y-m-d for DB storage
function cleanDateForDb($str): ?string
{
    if (!$str) return null;
    $str = trim((string)$str);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) return $str;
    $parts = preg_split('/[\/\-\.]/', $str);
    if (count($parts) === 3) {
        [$p1, $p2, $p3] = $parts;
        if (strlen($p3) === 2) $p3 = '20' . $p3;
        if (strlen($p1) === 4) {
            return sprintf('%04d-%02d-%02d', (int)$p1, (int)$p2, (int)$p3);
        }
        if (strlen($p3) === 4) {
            $n1 = (int)$p1;
            $n2 = (int)$p2;
            if ($n1 > 12 && $n2 <= 12) {
                return sprintf('%04d-%02d-%02d', (int)$p3, $n2, $n1);
            }
            return sprintf('%04d-%02d-%02d', (int)$p3, $n1, $n2);
        }
    }
    $ts = strtotime($str);
    if ($ts !== false && $ts > 0) {
        return date('Y-m-d', $ts);
    }
    return null;
}

// Recomputes a product's single expiry_date field from its still-open
// batches (soonest expiry among batches that still have stock in either
// location) so the existing Low Stock/Expiring/Expired alert banner and
// Warehouse table — which both key off this one column — stay accurate.
// Only updates if there is an active batch with a non-null expiry date.
function refreshProductExpiryFromBatches(PDO $db, int $productId): void
{
    $db->prepare("UPDATE products SET expiry_date = (
            SELECT MIN(b.expiry_date) FROM batches b
            WHERE b.product_id = ? AND (b.qty_warehouse + b.qty_store) > 0 AND b.expiry_date IS NOT NULL
        ) WHERE id = ? AND EXISTS (
            SELECT 1 FROM batches b
            WHERE b.product_id = ? AND (b.qty_warehouse + b.qty_store) > 0 AND b.expiry_date IS NOT NULL
        )")
        ->execute([$productId, $productId, $productId]);
}

/**
 * Bulk FEFO batch depletion for checkout ($requests: [['product_id'=>int, 'qty'=>int, 'location'=>'store'|'warehouse'], ...]).
 * Preserves the exact FEFO sort order of depleteBatchesFEFO() while running in 1-3 queries instead of N*3 queries.
 */
function depleteBatchesFEFOBulk(PDO $db, array $requests): void
{
    $need = ['store' => [], 'warehouse' => []];
    $allPids = [];
    foreach ($requests as $req) {
        $pid = (int)($req['product_id'] ?? 0);
        $qty = (int)($req['qty'] ?? 0);
        $loc = (($req['location'] ?? 'store') === 'warehouse') ? 'warehouse' : 'store';
        if ($pid > 0 && $qty > 0) {
            $need[$loc][$pid] = ($need[$loc][$pid] ?? 0) + $qty;
            $allPids[$pid] = true;
        }
    }
    if (!$allPids) return;

    $pidList = array_keys($allPids);
    $ph = implode(',', array_fill(0, count($pidList), '?'));
    $stmt = $db->prepare("SELECT id, product_id, qty_store, qty_warehouse, expiry_date
        FROM batches
        WHERE product_id IN ($ph) AND (qty_store > 0 OR qty_warehouse > 0)
        ORDER BY product_id ASC,
                 (expiry_date IS NULL) ASC, expiry_date ASC,
                 (fefo_seq IS NULL) ASC, fefo_seq ASC,
                 (batch_uid IS NULL) ASC, batch_uid ASC, id ASC");
    $stmt->execute($pidList);
    $rows = $stmt->fetchAll();
    if (!$rows) return;

    $byPid = [];
    foreach ($rows as $r) {
        $byPid[(int)$r['product_id']][] = [
            'id' => (int)$r['id'],
            'qty_store' => (int)$r['qty_store'],
            'qty_warehouse' => (int)$r['qty_warehouse'],
            'expiry_date' => $r['expiry_date'],
        ];
    }

    $storeDeduct = [];
    $whDeduct = [];
    $refreshPids = [];

    foreach (['store', 'warehouse'] as $loc) {
        $col = $loc === 'store' ? 'qty_store' : 'qty_warehouse';
        foreach ($need[$loc] as $pid => $remaining) {
            if (empty($byPid[$pid])) continue;
            foreach ($byPid[$pid] as &$b) {
                if ($remaining <= 0) break;
                $avail = $b[$col];
                if ($avail <= 0) continue;
                $take = min($remaining, $avail);
                $b[$col] -= $take;
                $remaining -= $take;
                if ($loc === 'store') {
                    $storeDeduct[$b['id']] = ($storeDeduct[$b['id']] ?? 0) + $take;
                } else {
                    $whDeduct[$b['id']] = ($whDeduct[$b['id']] ?? 0) + $take;
                }
                if (($b['qty_store'] + $b['qty_warehouse']) === 0 && $b['expiry_date'] !== null) {
                    $refreshPids[$pid] = true;
                }
            }
            unset($b);
        }
    }

    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'pgsql') {
        if ($storeDeduct) {
            $vals = [];
            $params = [];
            foreach ($storeDeduct as $bid => $take) {
                $vals[] = '(?::int, ?::int)';
                $params[] = $bid;
                $params[] = $take;
            }
            $db->prepare("UPDATE batches AS b SET qty_store = b.qty_store - v.take FROM (VALUES " . implode(',', $vals) . ") AS v(id, take) WHERE b.id = v.id")
                ->execute($params);
        }
        if ($whDeduct) {
            $vals = [];
            $params = [];
            foreach ($whDeduct as $bid => $take) {
                $vals[] = '(?::int, ?::int)';
                $params[] = $bid;
                $params[] = $take;
            }
            $db->prepare("UPDATE batches AS b SET qty_warehouse = b.qty_warehouse - v.take FROM (VALUES " . implode(',', $vals) . ") AS v(id, take) WHERE b.id = v.id")
                ->execute($params);
        }
    } else {
        if ($storeDeduct) {
            $st = $db->prepare("UPDATE batches SET qty_store = qty_store - ? WHERE id=?");
            foreach ($storeDeduct as $bid => $take) $st->execute([$take, $bid]);
        }
        if ($whDeduct) {
            $st = $db->prepare("UPDATE batches SET qty_warehouse = qty_warehouse - ? WHERE id=?");
            foreach ($whDeduct as $bid => $take) $st->execute([$take, $bid]);
        }
    }

    foreach (array_keys($refreshPids) as $pid) {
        refreshProductExpiryFromBatches($db, (int)$pid);
    }
}

// Creates one delivery (supplier/date/note) together with N per-product
// batch line items, mirroring each item's quantity into warehouse_stock and
// products (the existing aggregate totals) exactly the way every other
// stock-in action already does, plus a `warehouse` qty_in row per item so it
// shows up in Recent Stock Movements/Product History too.
// $items: [['product_id','qty_warehouse','qty_store','cost_price','expiry_date'], ...]
// Returns the new delivery_id, or 0 if nothing valid was in $items.
function createDeliveryWithBatches(PDO $db, ?string $supplierRef, ?string $eventDate, ?string $note, array $items, int $uid): int
{
    $eventDate = $eventDate ?: date('Y-m-d');
    $deliveryId = 0;
    $storeId = currentStoreId();
    foreach ($items as $it) {
        $pid = (int)($it['product_id'] ?? 0);
        $qWh = max(0, (int)($it['qty_warehouse'] ?? 0));
        $qSt = max(0, (int)($it['qty_store'] ?? 0));
        if (!$pid || ($qWh + $qSt) <= 0) continue;
        // Skip any product that doesn't belong to this store — a stray/
        // cross-store product_id (bad client state, or a guessed ID) should
        // never let one store's delivery touch another store's stock.
        $ownedCheck = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
        $ownedCheck->execute([$pid, $storeId]);
        if (!$ownedCheck->fetch()) continue;
        if (!$deliveryId) {
            $db->prepare("INSERT INTO deliveries (store_id,cloud_uid,supplier_ref,event_date,note,created_by) VALUES (?,?,?,?,?,?)")
                ->execute([$storeId, newCloudUid(), $supplierRef ?: null, $eventDate, $note ?: null, $uid]);
            $deliveryId = (int)lastInsertedId($db);
        }
        $cost = ($it['cost_price'] ?? '') !== '' ? (float)$it['cost_price'] : null;
        $exp  = $it['expiry_date'] ?? null ?: null;
        $db->prepare("INSERT INTO batches (delivery_id,product_id,qty_received,qty_warehouse,qty_store,cost_price,expiry_date,batch_uid,fefo_seq) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$deliveryId, $pid, $qWh + $qSt, $qWh, $qSt, $cost, $exp, newCloudUid(), nextFefoSeq($db, $pid)]);
        $batchId = (int)lastInsertedId($db);
        ensureWarehouseStock($db, $pid);
        // Only tag [Warehouse]/[Store] when a single delivery line actually
        // splits across both locations at once (a multi-product delivery
        // where this one item is partly shelved, partly held back) — when
        // only one location is used, the caller's own note is left as-is so
        // callers that already label their note (add_warehouse_movement)
        // don't end up double-prefixed.
        $dual = $qWh > 0 && $qSt > 0;
        if ($qWh > 0) {
            $db->prepare("UPDATE warehouse_stock SET quantity=quantity+? WHERE product_id=?")->execute([$qWh, $pid]);
            recordStockMovement($db, $pid, $qWh, 0, ($dual ? '[Warehouse] ' : '') . ($note ?: 'Delivery received'), $uid, $eventDate, $batchId, $supplierRef ?: null);
        }
        if ($qSt > 0) {
            $db->prepare("UPDATE products SET quantity=quantity+?,store_quantity=store_quantity+? WHERE id=?")->execute([$qSt, $qSt, $pid]);
            recordStockMovement($db, $pid, $qSt, 0, ($dual ? '[Store] ' : '') . ($note ?: 'Delivery received'), $uid, $eventDate, $batchId, $supplierRef ?: null);
        }
        // Cost only fills a gap (never clobbers a manually-curated value);
        // Delivery Date always advances to the most recent delivery; Expiry
        // is fully re-derived from open batches right after, below.
        $db->prepare("UPDATE products SET cost_price=COALESCE(cost_price,?), delivery_date=? WHERE id=?")
            ->execute([$cost, $eventDate, $pid]);
        refreshProductExpiryFromBatches($db, $pid);
    }
    return $deliveryId;
}

/**
 * Makes sure a cloud_sync_* request never runs against a stale schema.
 *
 * The sync endpoints are dispatched from the API router, which json()s and
 * exits long before the page-render schema gate near the bottom of this file
 * ever runs. installDB() was therefore unreachable from a sync request, so a
 * database sitting one version behind simply stayed behind: every product push
 * threw "column ... of relation products does not exist", the per-change catch
 * swallowed that into error_log(), the change was never acknowledged, and a
 * product created or edited on a till never appeared online -- silently, on
 * every sync, indefinitely, with the till reporting zero failures.
 *
 * Deliberately NOT reusing $_SESSION['schema_ok_version']: these endpoints are
 * authenticated by the X-Sync-Token header and never carry a session, so that
 * cache could never help them. The whole cost is one cheap read per request,
 * paid only until the recorded version matches.
 */
function ensureSyncEndpointSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    // This installer is the PostgreSQL branch only -- the online app is
    // PostgreSQL by definition (Render/Supabase). Running it against any other
    // engine would execute pgsql-only DDL, so mirror the page-render gate and
    // skip. Doing nothing here is correct, not a gap.
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') return;

    $installed = null;
    try {
        $installed = $db->query("SELECT version FROM schema_meta WHERE id = 1")->fetchColumn();
    } catch (\Throwable $e) {
        $installed = null;          // no schema_meta row yet -> treat as fresh
    }
    // "<" rather than "!=": a database recorded AHEAD of this code already has
    // every column this code knows about, so re-running the whole migration
    // would buy nothing and would only add latency to every sync.
    if ($installed !== null && (int)$installed >= SCHEMA_VERSION) return;

    try {
        installDB();
        error_log('[cloud_sync] ran installDB(): schema_meta was '
            . ($installed === null ? 'absent' : (int)$installed)
            . ', expected ' . SCHEMA_VERSION);
    } catch (\Throwable $e) {
        error_log('[cloud_sync] installDB() failed: ' . $e->getMessage());
    }
}

// ═══════════════════════════════════════════════════
//  API HANDLER
// ═══════════════════════════════════════════════════
if (isset($_GET['api'])) {
    $action = $_GET['api'];

    // ── CLOUD SYNC ENDPOINTS (AUTHENTICATED VIA SYNC_TOKEN) ──
    // Allows local POS systems to sync data bidirectionally with this online deployment
    // over HTTPS without needing user session cookies or CSRF tokens.
    if (in_array($action, ['cloud_sync_ping', 'cloud_sync_pull', 'cloud_sync_push', 'cloud_auth_login', 'cloud_pair_redeem', 'cloud_pair_request'], true)) {
        // ── Fail closed BEFORE comparing anything ──
        // If SYNC_TOKEN is unset or still the published default there is no
        // secret to check against. Previously the expected value fell back to
        // 'procast_sync_key', which meant an unconfigured server accepted that
        // exact string from anyone who had read this repository. Refuse the
        // whole endpoint set instead.
        if (!syncTokenIsSecure()) {
            error_log('[sync-auth] Sync token not securely configured; refusing sync endpoint: ' . $action);
            json(false, null, syncTokenConfigMessage(), 503);
        }

        // ── Header-only authentication (T-03) ──
        // The token used to be accepted from ?sync_token= / POST, which put a
        // live shared secret into web server access logs, proxy logs, browser
        // history and Referer headers. Only the header is honoured now. A
        // query-string token is rejected explicitly rather than silently
        // ignored, so an old till sees a clear message instead of a bare 401.
        $headerToken = trim((string)($_SERVER['HTTP_X_SYNC_TOKEN'] ?? ''));
        $legacyToken = trim((string)($_GET['sync_token'] ?? ($_POST['sync_token'] ?? '')));

        // Rejected whenever it is present, NOT only when the header is missing.
        // A caller that also sent a correct X-Sync-Token has already leaked the
        // secret into web-server access logs, proxy logs and Referer headers.
        // Honouring the header in that case would silently bless the leak, so
        // the whole request fails and the till build gets fixed.
        if ($legacyToken !== '') {
            error_log('[sync-auth] Rejected sync_token supplied via query string or POST body; use the X-Sync-Token header.');
            json(false, null, 'Unauthorized sync request: send the sync token in the X-Sync-Token header, not the URL.', 401);
        }

        if ($headerToken === '' || !hash_equals((string)SYNC_TOKEN, $headerToken)) {
            json(false, null, 'Unauthorized sync request: Invalid or missing sync token.', 401);
        }

        try {
            $db = db();
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $syncStoreId = 1;

            // Run before any query below. This is the whole fix for products
            // created/edited on a till never showing up online: the handler can
            // only write columns that exist, and nothing else on this request
            // path was ever going to add them.
            ensureSyncEndpointSchema($db);

            if ($action === 'cloud_sync_ping') {
                $storeName = 'Online Store';
                $prodCount = 0;
                try {
                    $sn = $db->query("SELECT name FROM stores ORDER BY id ASC LIMIT 1")->fetchColumn();
                    if ($sn) $storeName = (string)$sn;
                } catch (\Throwable $e) {
                }
                try {
                    $prodCount = (int)$db->query("SELECT COUNT(*) FROM products")->fetchColumn();
                } catch (\Throwable $e) {
                }

                json(true, [
                    'ok' => true,
                    'status' => 'online',
                    'store_name' => $storeName,
                    'products_count' => $prodCount,
                    'server_time' => date('Y-m-d H:i:s')
                ]);
            }

            if ($action === 'cloud_pair_request') {
                // Issues and emails a 6-digit activation code for ONE account.
                //
                // Called by the local POS when a person reaches the login screen
                // and finds the till not yet activated. Doing it here rather than
                // by hand from the admin screen is what makes a new hire usable
                // on their own: owner and every cashier each get their own code,
                // tied to their own role, without an admin noticing first.
                //
                // ANTI-ENUMERATION. This takes a username and must never reveal
                // whether it exists. Every response below is byte-identical for
                // "no such user", "suspended store", "no email on file" and
                // success — otherwise this is a free account-enumeration oracle:
                // post names until the answers stop looking alike and you know
                // who is a customer. Only a rate-limit refusal differs, because
                // that is keyed on the CALLER, not the target, and leaks nothing
                // about anyone else's account.
                $username = mb_strtolower(trim((string)($body['username'] ?? ($_POST['username'] ?? ''))), 'UTF-8');
                $username = substr($username, 0, 100);
                $clientIp = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
                $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
                $nowUtc    = gmdate('Y-m-d H:i:s');

                // The single response every caller sees, whatever really happened.
                $generic = static function (): void {
                    json(true, [
                        'requested' => true,
                        'message'   => 'If that account exists and is active, an activation code has been sent to its email address.',
                    ]);
                };

                if ($username === '') {
                    $generic();
                }

                // Rate limit BEFORE any lookup, so an attacker cannot learn
                // anything by tripping it. Counted per source IP rather than per
                // account, so rotating usernames does not dodge it.
                try {
                    $db->exec("CREATE TABLE IF NOT EXISTS platform_pairing_attempts (
                        id         BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                        ip_hash    VARCHAR(64) NOT NULL,
                        tried_at   TIMESTAMPTZ NOT NULL DEFAULT now()
                    )");
                    $db->exec("CREATE INDEX IF NOT EXISTS platform_pairing_attempts_ip_idx
                                 ON platform_pairing_attempts (ip_hash, tried_at)");

                    $ipHash = hash('sha256', $clientIp);
                    $cnt    = $db->prepare('SELECT COUNT(*) FROM platform_pairing_attempts WHERE ip_hash = ? AND tried_at > ?');
                    $cnt->execute([$ipHash, gmdate('Y-m-d H:i:s', time() - 900)]);
                    if ((int)$cnt->fetchColumn() >= 8) {
                        json(false, null, 'Too many requests. Wait a few minutes before trying again.');
                    }
                    $db->prepare('INSERT INTO platform_pairing_attempts (ip_hash, tried_at) VALUES (?, ?)')
                        ->execute([$ipHash, $nowUtc]);
                    $db->prepare('DELETE FROM platform_pairing_attempts WHERE tried_at < ?')
                        ->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
                } catch (\Throwable $e) {
                    // As in redemption, a broken limiter must never be why a new
                    // hire cannot activate. It only makes this cheaper to abuse.
                }

                // ISSUANCE FLOOR. A code is a credential, so issuance must be
                // most expensive for the person the code is FOR. Without this,
                // anyone could trigger a mail to a chosen victim every few
                // seconds — a working mailbomb against a customer's inbox, and a
                // way to keep expiring the code the owner is trying to read.
                try {
                    $reqStmt = $db->prepare(
                        'SELECT COUNT(*) FROM platform_audit_logs
                          WHERE action = ? AND details_json::text LIKE ? AND ip_address = ?
                            AND created_at > ?'
                    );
                    $reqStmt->execute([
                        'PAIRING_CODE_ISSUED',
                        '%"scope":"user_request"%',
                        $clientIp,
                        gmdate('Y-m-d H:i:s', time() - 3600),
                    ]);
                    if ((int)$reqStmt->fetchColumn() >= 5) {
                        $generic();
                    }
                } catch (\Throwable $e) {
                }

                $uStmt = $db->prepare(
                    'SELECT id, username, full_name, email, role, store_id FROM users WHERE LOWER(username) = ? LIMIT 1'
                );
                $uStmt->execute([$username]);
                $u = $uStmt->fetch(PDO::FETCH_ASSOC);

                // Unknown account: answer exactly as if it had worked.
                if (!$u) {
                    $generic();
                }

                $sid = (int)($u['store_id'] ?: 0);
                if ($sid > 0) {
                    $sStmt = $db->prepare('SELECT name, status FROM stores WHERE id = ?');
                    $sStmt->execute([$sid]);
                    $store = $sStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$store || $store['status'] !== 'active') {
                        logPairingEvent($db, 'PAIRING_CODE_REQUESTED', $sid, $clientIp, $userAgent, [
                            'user_id' => (int)$u['id'],
                            'outcome' => 'store_not_active',
                        ]);
                        $generic();
                    }
                }

                // No address means no delivery. Minting a code nobody can ever
                // receive would only expire into a support ticket, so leave these
                // to the admin screen and say the same generic thing rather than
                // leaking that they are missing an email.
                $target = trim((string)($u['email'] ?? ''));
                if ($target === '' && $sid > 0) {
                    $ownerSt = $db->prepare("SELECT email FROM users WHERE store_id = ? AND role = 'owner' AND email IS NOT NULL AND email != '' LIMIT 1");
                    $ownerSt->execute([$sid]);
                    $ownerEmail = trim((string)$ownerSt->fetchColumn());
                    if ($ownerEmail !== '') {
                        $target = $ownerEmail;
                    }
                }
                if ($target === '') {
                    logPairingEvent($db, 'PAIRING_CODE_REQUESTED', $sid, $clientIp, $userAgent, [
                        'user_id' => (int)$u['id'],
                        'outcome' => 'no_email_on_file',
                    ]);
                    $generic();
                }

                // A code is a login credential, so it must never be minted for an
                // account that has no business signing in at a till at all.
                $role = (string)($u['role'] ?? '');
                if (!in_array($role, ['owner', 'admin', 'cashier', 'staff'], true)) {
                    logPairingEvent($db, 'PAIRING_CODE_REQUESTED', $sid, $clientIp, $userAgent, [
                        'user_id' => (int)$u['id'],
                        'outcome' => 'role_not_permitted',
                        'role' => $role,
                    ]);
                    $generic();
                }

                // Mint, retrying on collision. Two live codes sharing six digits
                // is a lockout waiting to happen: redemption is ONE atomic UPDATE,
                // so redeeming one would burn the other and strand a user who typed
                // a perfectly valid code.
                $code = null;
                $codeHash = null;
                for ($attempt = 0; $attempt < 12; $attempt++) {
                    $candidate = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    $candidateHash = hash('sha256', $candidate);
                    $taken = $db->prepare('SELECT 1 FROM platform_user_pairings WHERE code_hash = ? AND used_at IS NULL LIMIT 1');
                    $taken->execute([$candidateHash]);
                    if ($taken->fetchColumn() === false) {
                        $code = $candidate;
                        $codeHash = $candidateHash;
                        break;
                    }
                }
                if ($code === null) {
                    json(false, null, 'Could not generate an activation code right now. Please try again.');
                }

                $ttl = max(300, (int)(getenv('PAIRING_CODE_TTL') ?: 86400));
                $expiresUtc = gmdate('Y-m-d H:i:s', time() + $ttl);

                // Retire the previous live code and insert the new one in ONE
                // transaction. Split across two statements, a crash in between
                // leaves two live codes and "the one I emailed you" becomes
                // ambiguous — exactly the ambiguity that makes an owner give up
                // and phone for a reset instead of reading the code we sent.
                $issued = false;
                try {
                    // Sealed BEFORE the transaction so a key problem cannot
                    // abort an otherwise good issue.
                    $codeCipher = sealPairingCode((string)$code);

                    $db->beginTransaction();
                    $db->prepare(
                        'UPDATE platform_user_pairings SET used_at = ?, code_cipher = NULL
                          WHERE user_id = ? AND used_at IS NULL'
                    )->execute([$nowUtc, (int)$u['id']]);
                    $db->prepare(
                        'INSERT INTO platform_user_pairings (user_id, store_id, code_hash, code_cipher, role, created_by, expires_at, created_at)
                         VALUES (?,?,?,?,?,?,?,?)'
                    )->execute([
                        (int)$u['id'],
                        $sid > 0 ? $sid : null,
                        $codeHash,
                        $codeCipher,
                        $role,
                        null,
                        $expiresUtc,
                        $nowUtc,
                    ]);
                    $db->commit();
                    $issued = true;
                } catch (\Throwable $e) {
                    try {
                        if ($db->inTransaction()) $db->rollBack();
                    } catch (\Throwable $ignored) {
                    }
                    error_log('cloud_pair_request issue failed: ' . $e->getMessage());
                }

                if (!$issued) {
                    json(false, null, 'Could not create an activation code right now. Please try again.');
                }

                logPairingEvent($db, 'PAIRING_CODE_ISSUED', $sid, $clientIp, $userAgent, [
                    'user_id'     => (int)$u['id'],
                    'scope'       => 'user_request',
                    'role'        => $role,
                    'ttl_seconds' => $ttl,
                ]);

                [$mailOk, $mailErr] = sendBrevoMail(
                    $target,
                    (string)($u['full_name'] ?? ''),
                    'Your ProCast activation code',
                    "<html><body style='font-family:sans-serif;'>"
                        . "<h2>Your ProCast activation code</h2>"
                        . "<p>Hi " . htmlspecialchars((string)($u['full_name'] ?: $u['username'])) . ",</p>"
                        . "<p>Your activation code for <strong>" . htmlspecialchars((string)$u['username']) . "</strong> is:</p>"
                        . "<p style='font-size:28px;font-weight:800;letter-spacing:.3em;margin:20px 0;'>" . htmlspecialchars((string)$code) . "</p>"
                        . "<p>Open ProCast on the computer you use at the till, enter this code when asked, "
                        . "then sign in with your username and password.</p>"
                        . "<p>It works <strong>once</strong>, and expires on <strong>" . gmdate('Y-m-d H:i', time() + $ttl) . " UTC</strong>.</p>"
                        . "<p>If you did not try to activate ProCast, you can ignore this email.</p>"
                        . "</body></html>"
                );
                logPairingEvent($db, $mailOk ? 'NOTIFICATION_EMAIL_SENT' : 'NOTIFICATION_EMAIL_FAILED', $sid, $clientIp, $userAgent, [
                    'subject' => 'activation code',
                    'user_id' => (int)$u['id'],
                    'result' => $mailOk ? 'sent' : $mailErr,
                ]);

                // IDENTICAL to every other branch, including mail-failed. Saying
                // "email failed" here would tell the caller — and anyone probing
                // this endpoint — that the account exists and has an address. The
                // admin's Local POS Access screen stays the fallback, and the
                // failed send is already in the audit log staff can read.
                $generic();
            }

            if ($action === 'cloud_pair_redeem') {
                // Redeems a 6-digit activation code typed on a local/offline POS.
                // Verified here, online, so a code cannot be faked by editing the
                // offline database. Two scopes are supported:
                //
                //   scope=user  -> bound to ONE account. This is the one that
                //                   matters: every person (owner AND every
                //                   cashier account) needs their own code, so a
                //                   newly created account cannot log in until one
                //                   is issued for it.
                //   scope=store -> unlocks a whole store/install (legacy, from 003).
                //
                // Single-use by construction: the UPDATE only matches while
                // used_at IS NULL. Stored as a SHA-256 hash, never plaintext.
                $code      = preg_replace('/\D/', '', (string)($body['code'] ?? ($_POST['code'] ?? '')));
                $clientIp  = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
                $nowUtc    = gmdate('Y-m-d H:i:s');
                $codeHash  = hash('sha256', (string)$code);
                $deviceKey = substr(trim((string)($body['device'] ?? ($_POST['device'] ?? ''))), 0, 64);

                if (strlen($code) !== 6) {
                    json(false, null, 'Activation code must be exactly 6 digits.');
                }

                // Records which machine consumed a code, so a super admin can
                // tell "one till" from "this code walked the whole building".
                // Best-effort: an install from before this column simply has no
                // device trail, which must never block a legitimate redemption.
                try {
                    $db->exec('ALTER TABLE platform_user_pairings ADD COLUMN IF NOT EXISTS used_device VARCHAR(64) NULL');
                } catch (\Throwable $e) {
                }

                // Brute-force guard. Six digits is only 1,000,000 combinations and
                // this endpoint is public, so an unthrottled caller could grind
                // through the space and then use any hit. Failures are counted
                // per source IP in a small rolling table; the window expires on
                // its own, so no cleanup job is needed for correctness.
                //
                // Counts EVERY attempt, not just failures: a correct code is
                // consumed immediately anyway, so allowing a burst of hits
                // costs an attacker nothing and only helps them probe.
                try {
                    $db->exec("CREATE TABLE IF NOT EXISTS platform_pairing_attempts (
                        id         BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                        ip_hash    VARCHAR(64) NOT NULL,
                        tried_at   TIMESTAMPTZ NOT NULL DEFAULT now()
                    )");
                    $db->exec("CREATE INDEX IF NOT EXISTS platform_pairing_attempts_ip_idx
                                 ON platform_pairing_attempts (ip_hash, tried_at)");

                    $ipHash  = hash('sha256', $clientIp);
                    $since   = gmdate('Y-m-d H:i:s', time() - 900);
                    $cnt     = $db->prepare('SELECT COUNT(*) FROM platform_pairing_attempts WHERE ip_hash = ? AND tried_at > ?');
                    $cnt->execute([$ipHash, $since]);
                    if ((int)$cnt->fetchColumn() >= 12) {
                        json(false, null, 'Too many attempts. Wait 15 minutes before trying again.');
                    }
                    $db->prepare('INSERT INTO platform_pairing_attempts (ip_hash, tried_at) VALUES (?, ?)')
                        ->execute([$ipHash, $nowUtc]);

                    // Opportunistic prune so the table cannot grow without bound.
                    $db->prepare('DELETE FROM platform_pairing_attempts WHERE tried_at < ?')
                        ->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
                } catch (\Throwable $e) {
                    // Rate limiting must never be the reason a legitimate user is
                    // locked out of their till. Codes are single-use, so the
                    // worst case of losing this guard is the 6-digit space being
                    // slower to grind, not an unauthorised grant.
                }

                // ── Per-account code (preferred) ──
                // The claimed username is enforced INSIDE the same atomic UPDATE.
                // Checking it afterwards would be too late: the UPDATE would have
                // already set used_at, so someone standing at Ana's till who typed
                // Ben's code would burn Ben's code and only afterwards be told it
                // was the wrong account. Matching inside the WHERE clause means a
                // mismatch matches no rows, so the code stays live for its owner.
                $claimedUser = mb_strtolower(trim((string)($body['username'] ?? ($_POST['username'] ?? ''))), 'UTF-8');
                $claimedUser = substr($claimedUser, 0, 100);

                $st = $db->prepare(
                    'UPDATE platform_user_pairings
                        SET used_at = ?, used_ip = ? /* code_cipher = NULL */
                      WHERE code_hash = ? AND used_at IS NULL AND expires_at > ?
                        AND (? = \'\' OR user_id = (SELECT id FROM users WHERE LOWER(username) = ?))
                        AND (role IS NULL OR role = (SELECT role FROM users WHERE id = platform_user_pairings.user_id)
                             OR (role IN (\'cashier\', \'staff\') AND (SELECT role FROM users WHERE id = platform_user_pairings.user_id) IN (\'cashier\', \'staff\')))
                   RETURNING user_id'
                );
                $st->execute([$nowUtc, $clientIp, $codeHash, $nowUtc, $claimedUser, $claimedUser]);
                $userId = $st->fetchColumn();

                if (($userId === false || $userId === null) && $claimedUser !== '') {
                    // Distinguish "someone else's code" from "no such code" so the
                    // till can say something useful. This is a lookup, not a
                    // redemption: no row is touched.
                    $chk = $db->prepare(
                        'SELECT 1 FROM platform_user_pairings
                          WHERE code_hash = ? AND used_at IS NULL AND expires_at > ?
                            AND user_id NOT IN (SELECT id FROM users WHERE LOWER(username) = ?)'
                    );
                    $chk->execute([$codeHash, $nowUtc, $claimedUser]);
                    if ($chk->fetchColumn() !== false) {
                        json(false, null, 'That code belongs to a different account. Ask your administrator for the code issued to ' . $claimedUser . '.');
                    }
                }

                if ($userId !== false && $userId !== null) {
                    $userId = (int)$userId;
                    // Stamp the redeeming device onto the row we just consumed. Deliberately a
                    // second statement: the single-use race must stay one atomic
                    // UPDATE, and this is pure audit data that may fail silently
                    // without affecting whether the code was accepted. Runs only
                    // now that $userId is known good.
                    if ($deviceKey !== '') {
                        try {
                            $db->prepare('UPDATE platform_user_pairings SET used_device = ? WHERE user_id = ? AND used_at = ?')
                                ->execute([$deviceKey, $userId, $nowUtc]);
                        } catch (\Throwable $e) {
                        }
                    }

                    $st = $db->prepare('SELECT id, username, full_name, role, store_id FROM users WHERE id = ?');
                    $st->execute([$userId]);
                    $u = $st->fetch(PDO::FETCH_ASSOC);

                    if (!$u) {
                        json(false, null, 'That account no longer exists. Ask your administrator for a new code.');
                    }

                    $sid = (int)($u['store_id'] ?: 0);
                    $storeName = '';
                    $storeOk  = true;
                    if ($sid > 0) {
                        $ss = $db->prepare('SELECT name, status FROM stores WHERE id = ?');
                        $ss->execute([$sid]);
                        $store = $ss->fetch(PDO::FETCH_ASSOC);
                        if (!$store || $store['status'] !== 'active') {
                            // The code is spent; don't leave it "live" for a retry
                            // against a store that is suspended or deleted.
                            $storeOk = false;
                            $storeName = (string)($store['name'] ?? '');
                        } else {
                            $storeName = (string)$store['name'];
                        }
                    }
                    if (!$storeOk) {
                        json(false, null, 'That store is not active. Contact the platform admin.');
                    }

                    // The account is being used from an offline install.
                    if ($sid > 0) {
                        $db->prepare("UPDATE stores SET client_type = 'local' WHERE id = ?")->execute([$sid]);
                    }

                    json(true, [
                        'scope'       => 'user',
                        'user_id'     => (int)$u['id'],
                        'username'    => (string)$u['username'],
                        'full_name'   => (string)$u['full_name'],
                        'role'        => (string)$u['role'],
                        'store_id'    => $sid,
                        'store_name'  => $storeName,
                        'activated_at' => $nowUtc,
                    ]);
                }

                // ── Legacy per-store code (migration 003) ──
                $st = $db->prepare(
                    'UPDATE platform_store_pairings
                        SET used_at = ?, used_ip = ?, code_cipher = NULL
                      WHERE code_hash = ? AND used_at IS NULL AND expires_at > ?
                   RETURNING store_id'
                );
                $st->execute([$nowUtc, $clientIp, $codeHash, $nowUtc]);
                $storeId = $st->fetchColumn();

                if ($storeId === false || $storeId === null) {
                    json(false, null, 'That activation code is invalid, expired, or already used.');
                }

                $storeId = (int)$storeId;
                $st = $db->prepare('SELECT id, name, status, subscription_tier, client_type FROM stores WHERE id = ?');
                $st->execute([$storeId]);
                $store = $st->fetch(PDO::FETCH_ASSOC);

                if (!$store || $store['status'] !== 'active') {
                    json(false, null, 'That store is not active. Contact the platform admin.');
                }

                // The store now runs on its own hardware — record that.
                $db->prepare("UPDATE stores SET client_type = 'local' WHERE id = ?")->execute([$storeId]);

                json(true, [
                    'scope'        => 'store',
                    'store_id'     => $storeId,
                    'store_name'   => (string)$store['name'],
                    'tier'         => (string)$store['subscription_tier'],
                    'activated_at' => $nowUtc,
                ]);
            }

            if ($action === 'verify_account_code') {
                $username = trim((string)($body['username'] ?? ($_POST['username'] ?? '')));
                $code     = preg_replace('/\D/', '', (string)($body['access_code'] ?? ($body['code'] ?? ($_POST['access_code'] ?? ($_POST['code'] ?? '')))));

                if ($username === '' || strlen($code) !== 6) {
                    json(false, null, 'Please enter your username and a valid 6-digit access code.');
                }

                $codeHash = hash('sha256', $code);
                $st = $db->prepare('SELECT * FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
                $st->execute([$username]);
                $user = $st->fetch();

                if (!$user) {
                    json(false, null, 'Invalid username or access code.');
                }

                $storedHash = (string)($user['activation_code'] ?? '');
                $expiresAt = !empty($user['code_expires_at']) ? strtotime((string)$user['code_expires_at']) : 0;

                if ($storedHash === '' || !hash_equals($storedHash, $codeHash)) {
                    json(false, null, 'Invalid 6-digit access code. Please check and try again.');
                }

                if ($expiresAt > 0 && $expiresAt < time()) {
                    json(false, null, 'This 6-digit access code has expired. Please contact the Super Admin for a new code.');
                }

                $uid = (int)$user['id'];
                $sid = (int)($user['store_id'] ?: 1);

                $db->prepare(
                    "UPDATE users
                        SET account_status = 'ACTIVE',
                            activation_code = NULL,
                            activation_code_cipher = NULL,
                            code_expires_at = NULL
                      WHERE id = ?"
                )->execute([$uid]);

                if ($user['role'] === 'owner') {
                    $db->prepare("UPDATE stores SET status = 'active', rejection_reason = NULL WHERE id = ?")->execute([$sid]);
                }

                if (session_status() !== PHP_SESSION_ACTIVE) {
                    @session_start();
                }
                $_SESSION = [];
                session_regenerate_id(true);
                $_SESSION['uid'] = $uid;
                $_SESSION['username'] = $user['username'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['store_id'] = $sid;
                createAuthToken($uid);
                $db->prepare("UPDATE users SET last_login=CURRENT_TIMESTAMP WHERE id=?")->execute([$uid]);

                json(true, [
                    'message'  => 'Account successfully activated! Welcome to ProCast.',
                    'redirect' => '?page=dashboard'
                ]);
            }

            if ($action === 'cloud_auth_login') {
                $username = trim($body['username'] ?? ($_POST['username'] ?? ''));
                $password = (string)($body['password'] ?? ($_POST['password'] ?? ''));
                if ($username === '' || $password === '') {
                    json(false, null, 'Username and password are required.');
                }

                $uStmt = $db->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
                $uStmt->execute([$username]);
                $u = $uStmt->fetch();

                if ($u && password_verify($password, $u['password'])) {
                    $sid = (int)($u['store_id'] ?: 1);
                    $accStatus = (string)($u['account_status'] ?? 'ACTIVE');
                    $trialEndsAt = !empty($u['trial_ends_at']) ? strtotime((string)$u['trial_ends_at']) : null;

                    // Owner 7-day trial check
                    if ($u['role'] === 'owner' && $accStatus === 'TRIAL') {
                        if ($trialEndsAt !== null && $trialEndsAt <= time()) {
                            $db->prepare("UPDATE users SET account_status = 'LOCKED' WHERE id = ?")->execute([(int)$u['id']]);
                            $db->prepare("UPDATE stores SET status = 'suspended', rejection_reason = ? WHERE id = ?")
                                ->execute(['Your 7-day trial has ended. Please enter the 6-digit access code provided by the Super Admin to activate your account.', $sid]);
                            $accStatus = 'LOCKED';
                        }
                    }

                    if ($accStatus === 'LOCKED') {
                        json(false, ['locked' => true, 'lock_type' => 'trial_expired'], 'Your 7-day trial has ended. Please enter the 6-digit access code provided by the Super Admin to activate your account.');
                    }

                    if ($accStatus === 'PENDING') {
                        // Rate limited email notification (once per 24 hours)
                        $lastNotice = !empty($u['last_pending_email_at']) ? strtotime((string)$u['last_pending_email_at']) : 0;
                        if ($lastNotice < (time() - 86400)) {
                            $targetEmail = trim((string)($u['email'] ?? ''));
                            if ($targetEmail !== '' && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                                sendBrevoMail(
                                    $targetEmail,
                                    (string)($u['full_name'] ?: $u['username']),
                                    'ProCast Staff Account Review',
                                    '<p>Hello ' . htmlspecialchars((string)($u['full_name'] ?: $u['username'])) . ',</p>'
                                        . '<p>Your staff account is currently undergoing Super Admin review. Approval typically takes up to 24 hours.</p>'
                                );
                                $db->prepare("UPDATE users SET last_pending_email_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([(int)$u['id']]);
                            }
                        }
                        json(false, ['pending' => true], 'Account pending approval.');
                    }

                    if ($accStatus === 'REJECTED') {
                        json(false, ['rejected' => true], 'Your staff account application was not approved. ' . (string)($u['rejection_reason'] ?? ''));
                    }

                    if (!empty($u['activation_code'])) {
                        // Staff member requires first-time login passcode verification
                        json(false, ['require_passcode' => true], 'Please enter your assigned 6-digit access code to activate your account.');
                    }

                    $storeName = 'Store #' . $sid;
                    $storeCurrency = '₱';
                    $storeStatus = 'active';
                    $storeReason = '';
                    try {
                        $sStmt = $db->prepare("SELECT name, currency, status, rejection_reason FROM stores WHERE id = ?");
                        $sStmt->execute([$sid]);
                        $st = $sStmt->fetch();
                        if ($st) {
                            if (!empty($st['name'])) $storeName = $st['name'];
                            if (!empty($st['currency']) && !str_contains($st['currency'], '?')) $storeCurrency = $st['currency'];
                            $storeStatus = (string)($st['status'] ?? 'active');
                            $storeReason = (string)($st['rejection_reason'] ?? '');
                        }
                    } catch (\Throwable $e) {
                    }

                    // A local terminal that signs in against the cloud must be
                    // refused here, not handed a valid session it will only be
                    // able to discover is suspended later. The status and the
                    // reason travel with the response so the terminal can show a
                    // precise, professional blocked screen.
                    if ($storeStatus !== '' && $storeStatus !== 'active') {
                        // json() has no status-code parameter, so the HTTP code
                        // stays 200 and the client keys off success:false plus the
                        // message. The terminal maps this onto its blocked screen.
                        json(false, null, $storeStatus === 'suspended'
                            ? 'Your ProCast account has been suspended. Contact your store administrator or ProCast support to restore access.'
                            : 'This store is not currently active on ProCast. Please contact your store administrator or ProCast support.');
                    }

                    json(true, [
                        'user' => [
                            'id' => (int)$u['id'],
                            'username' => $u['username'],
                            'password' => $u['password'],
                            'full_name' => $u['full_name'],
                            'role' => $u['role'],
                            'email' => $u['email'],
                            'store_id' => $sid
                        ],
                        'store' => [
                            'id' => $sid,
                            'name' => $storeName,
                            'currency' => $storeCurrency,
                            'status' => $storeStatus,
                            'rejection_reason' => $storeReason
                        ]
                    ]);
                } else {
                    json(false, null, 'Invalid username or password.');
                }
            }

            if ($action === 'cloud_sync_pull') {
                $filterStoreId = isset($_GET['store_id']) ? (int)$_GET['store_id'] : (isset($body['store_id']) ? (int)$body['store_id'] : 0);

                // Categories
                $categories = [];
                try {
                    if ($filterStoreId > 0) {
                        $catStmt = $db->prepare("SELECT id, name, sort_order, store_id FROM categories WHERE store_id = ? ORDER BY sort_order ASC, name ASC");
                        $catStmt->execute([$filterStoreId]);
                    } else {
                        $catStmt = $db->query("SELECT id, name, sort_order, store_id FROM categories ORDER BY sort_order ASC, name ASC");
                    }
                    if ($catStmt) $categories = $catStmt->fetchAll();
                } catch (\Throwable $e) {
                }

                // Products
                $products = [];
                try {
                    $prodSql = "
                        SELECT 
                            p.id, p.name, p.barcode, p.description, p.price, p.cost_price,
                            p.promo_price, p.store_quantity, p.quantity,
                            COALESCE(ws.quantity, 0) AS warehouse_quantity,
                            p.image_path,
                            -- Only materialise the base64 blob when there is no
                            -- path to use. Selecting p.image_data unconditionally
                            -- pulled every product's photo (50-150KB apiece) out
                            -- of Postgres on EVERY sync and then dropped it for
                            -- each row that already had a path -- tens of MB of
                            -- pure waste per pull, which is most of why a sync
                            -- against a real catalog felt so slow.
                            CASE WHEN p.image_path IS NULL OR p.image_path = ''
                                 THEN p.image_data ELSE NULL END AS image_data,
                            p.unit_type, p.unit_size,
                            p.pack_qty, p.pack_barcode, p.pack_price,
                            p.case_qty, p.case_barcode, p.case_price,
                            p.low_stock_threshold, p.expiry_date, p.delivery_date,
                            p.brand, p.supplier, p.category_id, p.store_id, p.updated_at,
                            -- The uid is the stable identity both sides resolve a
                            -- product by. It was missing from this list, so the till
                            -- received '' for every row, its uid lookup could never
                            -- match, and a product with no barcode could only ever
                            -- be matched by name -- which collapses the several
                            -- same-named variants a shop legitimately stocks.
                            p.cloud_uid,
                            c.name AS category_name
                        FROM products p
                        LEFT JOIN categories c ON c.id = p.category_id
                        LEFT JOIN warehouse_stock ws ON ws.product_id = p.id
                    ";
                    if ($filterStoreId > 0) {
                        $prodSql .= " WHERE p.store_id = ? ";
                    }
                    $prodSql .= " ORDER BY p.name ASC";

                    if ($filterStoreId > 0) {
                        $prodStmt = $db->prepare($prodSql);
                        $prodStmt->execute([$filterStoreId]);
                    } else {
                        $prodStmt = $db->query($prodSql);
                    }

                    if ($prodStmt) {
                        $isHttps = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ||
                            (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
                            (!empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443) ||
                            (str_contains($_SERVER['HTTP_HOST'] ?? '', 'onrender.com'));
                        $hostUrl = ($isHttps ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
                        $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '');
                        if ($scriptDir === '/' || $scriptDir === '\\') $scriptDir = '';
                        $baseUrl = rtrim($hostUrl . $scriptDir, '/');

                        $rawProds = $prodStmt->fetchAll();
                        foreach ($rawProds as $p) {
                            $img = null;
                            if (!empty($p['image_path'])) {
                                if (preg_match('#^https?://#', $p['image_path'])) {
                                    $img = $p['image_path'];
                                } else {
                                    $img = $baseUrl . '/' . ltrim($p['image_path'], '/');
                                }
                            } elseif (!empty($p['image_data'])) {
                                $img = $p['image_data'];
                            }
                            $p['image_url'] = $img;
                            unset($p['image_data']);
                            $products[] = $p;
                        }
                    }
                } catch (\Throwable $e) {
                    try {
                        $simpleSql = "SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id";
                        if ($filterStoreId > 0) {
                            $simpleSql .= " WHERE p.store_id = ?";
                            $simpleStmt = $db->prepare($simpleSql);
                            $simpleStmt->execute([$filterStoreId]);
                        } else {
                            $simpleStmt = $db->query($simpleSql);
                        }
                        if ($simpleStmt) {
                            $products = $simpleStmt->fetchAll();
                        }
                    } catch (\Throwable $e2) {
                    }
                }

                // Batches
                $batches = [];
                try {
                    if ($filterStoreId > 0) {
                        $bStmt = $db->prepare("
                            SELECT b.*, d.cloud_uid AS delivery_uid, d.supplier_ref,
                                   d.event_date AS delivery_date, d.note AS delivery_note
                            FROM batches b
                            JOIN products p ON p.id = b.product_id
                            LEFT JOIN deliveries d ON d.id = b.delivery_id
                            WHERE p.store_id = ?
                            ORDER BY b.id ASC
                        ");
                        $bStmt->execute([$filterStoreId]);
                    } else {
                        $bStmt = $db->query("SELECT * FROM batches ORDER BY id ASC");
                    }
                    if ($bStmt) $batches = $bStmt->fetchAll();
                } catch (\Throwable $e) {
                }

                // Stock movements (append-only ledger). Sent so the till's Recent Stock
                // Movements reflects what happened on the cloud too -- e.g. a
                // stock-out rung up by another cashier on another till. Bounded
                // for the same reason the sale list is: the ledger grows without
                // bound, and the newest rows are the ones anyone reads.
                $movements = [];
                try {
                    if ($filterStoreId > 0) {
                        $mvStmt = $db->prepare("
                            SELECT w.id, w.cloud_uid, w.qty_in, w.qty_out, w.note,
                                   w.event_date, w.supplier_ref,
                                   b.batch_uid, p.cloud_uid AS product_cloud_uid,
                                   p.cloud_id AS product_cloud_id, p.barcode
                            FROM warehouse w
                            JOIN products p ON p.id = w.product_id
                            LEFT JOIN batches b ON b.id = w.batch_id
                            WHERE p.store_id = ? AND w.cloud_uid IS NOT NULL
                            ORDER BY w.id DESC LIMIT 300
                        ");
                        $mvStmt->execute([$filterStoreId]);
                    } else {
                        $mvStmt = $db->query("
                            SELECT w.id, w.cloud_uid, w.qty_in, w.qty_out, w.note,
                                   w.event_date, w.supplier_ref,
                                   b.batch_uid, p.cloud_uid AS product_cloud_uid,
                                   p.cloud_id AS product_cloud_id, p.barcode
                            FROM warehouse w
                            JOIN products p ON p.id = w.product_id
                            LEFT JOIN batches b ON b.id = w.batch_id
                            WHERE w.cloud_uid IS NOT NULL
                            ORDER BY w.id DESC LIMIT 300
                        ");
                    }
                    if ($mvStmt) $movements = $mvStmt->fetchAll(PDO::FETCH_ASSOC);
                } catch (\Throwable $e) {
                }

                // Users (allows offline login for this store)
                $users = [];
                try {
                    if ($filterStoreId > 0) {
                        $uStmt = $db->prepare("SELECT id, username, password, full_name, role, email, store_id FROM users WHERE store_id = ? ORDER BY id ASC");
                        $uStmt->execute([$filterStoreId]);
                    } else {
                        $uStmt = $db->query("SELECT id, username, password, full_name, role, email, store_id FROM users ORDER BY id ASC");
                    }
                    if ($uStmt) $users = $uStmt->fetchAll();
                } catch (\Throwable $e) {
                }

                // Recent sales transactions (allows local POS to mirror online Sales History)
                $recentTransactions = [];
                try {
                    $isPg = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql');
                    $intervalExpr = $isPg ? "NOW() - INTERVAL '30 days'" : "DATE_SUB(NOW(), INTERVAL 30 DAY)";
                    $txSql = "SELECT * FROM transactions WHERE created_at >= {$intervalExpr}";
                    if ($filterStoreId > 0) {
                        $txSql .= " AND store_id = ? ORDER BY id DESC LIMIT 200";
                        $txStmt = $db->prepare($txSql);
                        $txStmt->execute([$filterStoreId]);
                    } else {
                        $txSql .= " ORDER BY id DESC LIMIT 200";
                        $txStmt = $db->query($txSql);
                    }
                    if ($txStmt) {
                        $rawTxs = $txStmt->fetchAll(PDO::FETCH_ASSOC);
                        if (!empty($rawTxs)) {
                            // One query for every transaction's lines, not one
                            // query per transaction. The old loop issued up to
                            // 200 sequential round trips to the cloud on every
                            // single pull, which dominated the sync's runtime.
                            $txIds = [];
                            foreach ($rawTxs as $rtx) {
                                $txIds[] = (int)$rtx['id'];
                            }
                            $itemsByTx = [];
                            if (!empty($txIds)) {
                                $inPh = implode(',', array_fill(0, count($txIds), '?'));
                                $allItems = $db->prepare(
                                    "SELECT * FROM transaction_items WHERE transaction_id IN ({$inPh})"
                                );
                                $allItems->execute($txIds);
                                foreach ($allItems->fetchAll(PDO::FETCH_ASSOC) as $it) {
                                    $itemsByTx[(int)$it['transaction_id']][] = $it;
                                }
                            }
                            foreach ($rawTxs as $rtx) {
                                $rtx['items'] = $itemsByTx[(int)$rtx['id']] ?? [];
                                $recentTransactions[] = $rtx;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                }

                // Store identity + LIFECYCLE STATUS for the terminal.
                //
                // This was referenced below as $storeInfo but never assigned, so
                // the pull always shipped 'store' => null and every local terminal
                // silently kept its own placeholder store row. That is also why a
                // suspension could never reach an offline till: there was no
                // channel carrying the status down. Sending it here is what lets
                // the terminal learn it has been suspended on its next sync.
                $storeInfo = null;
                try {
                    $infoSid = $filterStoreId > 0 ? $filterStoreId : 1;
                    $iStmt = $db->prepare("SELECT id, name, currency, status, rejection_reason FROM stores WHERE id = ? LIMIT 1");
                    $iStmt->execute([$infoSid]);
                    $iRow = $iStmt->fetch();
                    if ($iRow) {
                        $storeInfo = [
                            'id'                => (int)$iRow['id'],
                            'name'              => (string)($iRow['name'] ?: ('Store #' . $infoSid)),
                            'currency'          => (string)($iRow['currency'] ?: '₱'),
                            'status'            => (string)($iRow['status'] ?? 'active'),
                            'rejection_reason'  => (string)($iRow['rejection_reason'] ?? ''),
                        ];
                    }
                } catch (\Throwable $e) {
                    // Pre-migration schema without the status columns: still ship
                    // identity so the terminal names the store correctly.
                    try {
                        $infoSid = $filterStoreId > 0 ? $filterStoreId : 1;
                        $iStmt = $db->prepare("SELECT id, name, currency FROM stores WHERE id = ? LIMIT 1");
                        $iStmt->execute([$infoSid]);
                        $iRow = $iStmt->fetch();
                        if ($iRow) {
                            $storeInfo = [
                                'id'               => (int)$iRow['id'],
                                'name'             => (string)($iRow['name'] ?: ('Store #' . $infoSid)),
                                'currency'         => (string)($iRow['currency'] ?: '₱'),
                                'status'           => 'active',
                                'rejection_reason' => '',
                            ];
                        }
                    } catch (\Throwable $e2) {
                    }
                }

                json(true, [
                    'store_id'     => $filterStoreId,
                    'store'        => $storeInfo,
                    'categories'   => $categories,
                    'products'     => $products,
                    'batches'      => $batches,
                    'movements'    => $movements,
                    'users'        => $users,
                    'transactions' => $recentTransactions
                ]);
            }

            if ($action === 'cloud_sync_push') {
                $payloadStoreId = (int)($body['store_id'] ?? 0);

                // ── PRODUCT CHANGES FROM THE TILL ────────────────────────────
                // Applied before transactions, because a pushed sale adjusts
                // stock and must layer on top of the corrected quantities.
                // Uses explicit MySQL/PostgreSQL handling like the rest of this
                // file: this endpoint runs on PostgreSQL in production and MySQL
                // on a local install, and dialect-specific SQL here would abort
                // the entire push.
                $appliedIds = [];
                $idMap = [];
                // Products the server could NOT apply. Reported back so the
                // till can show a real failure instead of a clean summary.
                $productErrors = [];
                $changeList = is_array($body['product_changes'] ?? null) ? $body['product_changes'] : [];
                foreach ($changeList as $chg) {
                    try {
                        $op      = (string)($chg['op'] ?? 'upsert');
                        $cloudId = isset($chg['cloud_id']) && $chg['cloud_id'] !== '' ? (int)$chg['cloud_id'] : 0;
                        $prod    = is_array($chg['product'] ?? null) ? $chg['product'] : [];
                        $chgSid  = $payloadStoreId > 0 ? $payloadStoreId : (int)($prod['store_id'] ?? 1);
                        $pushUid = trim((string)($chg['cloud_uid'] ?? ($prod['cloud_uid'] ?? '')));

                        // Resolve the online row: cloud_uid first (minted once at
                        // creation and never changed, so it identifies a product
                        // even with no barcode and no cloud id yet), then cloud id,
                        // then barcode (a product created on the till before its
                        // first pull has no cloud id).
                        $targetId = 0;
                        if ($pushUid !== '') {
                            $t = $db->prepare("SELECT id FROM products WHERE cloud_uid=? AND store_id=?");
                            $t->execute([$pushUid, $chgSid]);
                            $targetId = (int)$t->fetchColumn();
                        }
                        if ($targetId === 0 && $cloudId > 0) {
                            $t = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
                            $t->execute([$cloudId, $chgSid]);
                            $targetId = (int)$t->fetchColumn();
                        }
                        if ($targetId === 0 && !empty($prod['barcode'])) {
                            $t = $db->prepare("SELECT id FROM products WHERE barcode=? AND store_id=?");
                            $t->execute([trim((string)$prod['barcode']), $chgSid]);
                            $targetId = (int)$t->fetchColumn();
                        }

                        if ($op === 'delete') {
                            if ($targetId > 0) {
                                $db->prepare("DELETE FROM warehouse_stock WHERE product_id=?")->execute([$targetId]);
                                $db->prepare("DELETE FROM products WHERE id=? AND store_id=?")->execute([$targetId, $chgSid]);
                                // Only confirm the delete when a row really was
                                // removed. Echoing the outbox_id unconditionally
                                // made the till clear its outbox row for a delete
                                // that never matched anything, so the product was
                                // never actually removed and then reappeared on the
                                // next catalog pull -- a deletion lost for good,
                                // reported as a success.
                                $appliedIds[] = (int)($chg['outbox_id'] ?? 0);
                            } else {
                                error_log('[cloud_sync_push] delete matched no product for outbox '
                                    . (int)($chg['outbox_id'] ?? 0)
                                    . ' store ' . $chgSid
                                    . ' barcode=' . (string)($prod['barcode'] ?? '')
                                    . ' cloud_id=' . $cloudId
                                    . ' cloud_uid=' . $pushUid
                                    . ' -- left unacknowledged so the till retries');
                            }
                            continue;
                        }
                        if (trim((string)($prod['name'] ?? '')) === '') continue;   // nothing usable yet
                        $num = function ($v) {
                            return (isset($v) && $v !== '' && $v !== null) ? (float)$v : null;
                        };
                        $cols = [
                            'name' => trim((string)$prod['name']),
                            'description' => $prod['description'] ?? null,
                            'price' => (float)($prod['price'] ?? 0),
                            'cost_price' => $num($prod['cost_price'] ?? null),
                            'quantity' => (int)($prod['quantity'] ?? 0),
                            'store_quantity' => (int)($prod['store_quantity'] ?? ($prod['quantity'] ?? 0)),
                            'expiry_date' => $prod['expiry_date'] ?? null,
                            'delivery_date' => $prod['delivery_date'] ?? null,
                            'barcode' => !empty($prod['barcode']) ? trim((string)$prod['barcode']) : null,
                            'unit_type' => $prod['unit_type'] ?? 'pcs',
                            'unit_size' => $prod['unit_size'] ?? null,
                            'low_stock_threshold' => (int)($prod['low_stock_threshold'] ?? 5),
                            'brand' => $prod['brand'] ?? null,
                            'supplier' => $prod['supplier'] ?? null,
                            'promo_price' => $num($prod['promo_price'] ?? null),
                            'pack_qty' => isset($prod['pack_qty']) && $prod['pack_qty'] !== '' ? (int)$prod['pack_qty'] : null,
                            'pack_barcode' => $prod['pack_barcode'] ?? null,
                            'pack_price' => $num($prod['pack_price'] ?? null),
                            'case_qty' => isset($prod['case_qty']) && $prod['case_qty'] !== '' ? (int)$prod['case_qty'] : null,
                            'case_barcode' => $prod['case_barcode'] ?? null,
                            'case_price' => $num($prod['case_price'] ?? null),
                        ];
                        if (isset($prod['image_path']) && $prod['image_path'] !== '') $cols['image_path'] = $prod['image_path'];
                        if (isset($prod['image_data']) && $prod['image_data'] !== '') $cols['image_data'] = $prod['image_data'];

                        // Map the till's category onto an online category row.
                        //
                        // The two systems do NOT share a category id space: "Baby
                        // Essentials" is category 6 on the till and category 7881
                        // here. Resolving the pushed `category_id` against this
                        // table therefore never matched anything, so $catId came
                        // back null and -- because the old code assigned
                        // $cols['category_id'] unconditionally -- every pushed
                        // product had its real online category overwritten with
                        // NULL, dropping it out of its category entirely.
                        //
                        // (store_id, name) is the only key that means the same thing
                        // on both sides, so it is the primary lookup. The numeric id
                        // is kept only as a last resort AND is scoped to the store,
                        // because an unscoped `WHERE id = ?` could match a category
                        // belonging to a different store and file the product there.
                        $catId = null;
                        $catName = trim((string)($prod['category_name'] ?? ''));
                        if ($catName !== '') {
                            // COLLATE-free, case-insensitive on both engines.
                            $ct = $db->prepare("SELECT id FROM categories WHERE store_id=? AND LOWER(TRIM(name))=LOWER(TRIM(?)) LIMIT 1");
                            $ct->execute([$chgSid, $catName]);
                            $foundCat = $ct->fetchColumn();
                            $catId = ($foundCat !== false && $foundCat !== null) ? (int)$foundCat : null;
                        }
                        if ($catId === null && !empty($prod['category_id'])) {
                            $ct = $db->prepare("SELECT id FROM categories WHERE id=? AND store_id=?");
                            $ct->execute([(int)$prod['category_id'], $chgSid]);
                            $foundCat = $ct->fetchColumn();
                            $catId = ($foundCat !== false && $foundCat !== null) ? (int)$foundCat : null;
                        }
                        // Only assign when something was actually resolved. Leaving
                        // the column out of $cols keeps the category the online row
                        // already has, instead of nulling a correct one out.
                        if ($catId !== null) {
                            $cols['category_id'] = $catId;
                        }

                        if ($targetId > 0) {
                            // Adopt the till's uid if this legacy online row never
                            // got one, so later pushes can match on it directly.
                            if ($pushUid !== '') {
                                $cols['cloud_uid'] = $pushUid;
                            }
                            $set = implode(',', array_map(fn($k) => "$k=?", array_keys($cols)));
                            $vals = array_values($cols);
                            $vals[] = $targetId;
                            $vals[] = $chgSid;
                            $db->prepare("UPDATE products SET $set, updated_at=CURRENT_TIMESTAMP WHERE id=? AND store_id=?")
                                ->execute($vals);
                        } else {
                            $cols['store_id'] = $chgSid;
                            // Always carry a uid. A retry of this same push then
                            // finds the row it just created instead of inserting
                            // a second copy, which is what produced duplicate
                            // products whenever a push response was lost.
                            if ($pushUid !== '') {
                                $cols['cloud_uid'] = $pushUid;
                            }
                            $colList = implode(',', array_keys($cols));
                            $phList  = implode(',', array_fill(0, count($cols), '?'));
                            $db->prepare("INSERT INTO products ($colList, created_at, updated_at) VALUES ($phList, NOW(), NOW())")
                                ->execute(array_values($cols));
                            $targetId = lastInsertedId($db);
                        }

                        // Warehouse stock travels with the product so the two
                        // warehouse tables cannot drift apart.
                        if ($targetId > 0 && isset($prod['warehouse_quantity']) && $prod['warehouse_quantity'] !== '') {
                            try {
                                setWarehouseStock($db, $targetId, (int)$prod['warehouse_quantity']);
                            } catch (\Throwable $wsErr) {
                                error_log('push warehouse_stock: ' . $wsErr->getMessage());
                            }
                        }

                        $appliedIds[] = (int)($chg['outbox_id'] ?? 0);
                        $idMap[] = [
                            'outbox_id' => (int)($chg['outbox_id'] ?? 0),
                            'local_product_id' => (int)($chg['local_product_id'] ?? 0),
                            'cloud_id' => (int)$targetId,
                        ];
                    } catch (\Throwable $oneErr) {
                        // Was swallowed into error_log() and nothing more. The
                        // response still said success, so the till cleared its
                        // counters, reported zero failures, and the operator saw
                        // a product that had silently never arrived. Recording it
                        // here is what makes that state diagnosable from the UI.
                        error_log('cloud_sync_push product apply error: ' . $oneErr->getMessage());
                        $productErrors[] = [
                            'outbox_id'         => (int)($chg['outbox_id'] ?? 0),
                            'local_product_id'  => (int)($chg['local_product_id'] ?? 0),
                            'product_name'      => (string)($prod['name'] ?? ''),
                            'message'           => $oneErr->getMessage(),
                        ];
                    }
                }

                // NO early return here.
                //
                // This block used to short-circuit as soon as the request carried no
                // `transactions`, which is the case for EVERY delivery-only and movement-only
                // push. Those bodies were then answered immediately and the delivery and
                // stock-movement sections further down -- the code that actually writes them --
                // never ran at all. On the till, pushLocalStockLedgerToCloud() sends deliveries
                // in one request and movements in another, neither carrying `transactions`, so
                // the response always came back with no applied_delivery_ids /
                // applied_movement_ids. The till therefore never marked anything synced and
                // re-sent the same rows forever: deliveries and stock movements never reached
                // the online system on ANY installation, silently, while the sync summary
                // reported zero pushed and no error anywhere.
                //
                // The single response at the end of this handler already carries every field
                // these callers read (applied_ids, id_map, applied_delivery_ids,
                // applied_movement_ids), so falling through is both correct and cheaper.
                $txList = $body['transactions'] ?? [];

                $syncedLocalIds = [];
                $hasCostCol = false;
                try {
                    $chk = $db->query("SELECT column_name FROM information_schema.columns WHERE table_name='transaction_items' AND column_name='cost_price'");
                    $hasCostCol = (bool)$chk->fetchColumn();
                } catch (\Throwable $e) {
                }

                foreach ($txList as $tx) {
                    $localId = $tx['local_id'] ?? null;
                    $txStoreId = !empty($tx['store_id']) ? (int)$tx['store_id'] : ($payloadStoreId > 0 ? $payloadStoreId : 1);
                    $ref = trim((string)($tx['receipt_no'] ?? ($tx['order_ref'] ?? '')));
                    if ($ref === '') {
                        $ref = 'TX-' . ($localId ? 'L' . $localId . '-' : '') . strtoupper(substr(uniqid(), -6));
                    }

                    // Avoid duplicate inserts
                    $checkStmt = $db->prepare("SELECT id FROM transactions WHERE order_ref = ? LIMIT 1");
                    $checkStmt->execute([$ref]);
                    $existingTxId = $checkStmt->fetchColumn();

                    if ($existingTxId) {
                        if ($localId !== null) $syncedLocalIds[] = $localId;
                        continue;
                    }

                    $subtotal = (float)($tx['subtotal'] ?? ($tx['total'] ?? 0));
                    $vatRate = (float)($tx['vat_rate'] ?? 0);
                    $vatAmount = (float)($tx['vat_amount'] ?? ($tx['vat'] ?? 0));
                    $taxRate = (float)($tx['tax_rate'] ?? 0);
                    $taxAmount = (float)($tx['tax_amount'] ?? ($tx['tax'] ?? 0));
                    $total = (float)($tx['total'] ?? 0);
                    $cash = (float)($tx['cash'] ?? ($tx['cash_tendered'] ?? $total));
                    $change = (float)($tx['change'] ?? ($tx['change_amount'] ?? 0));
                    $createdAt = !empty($tx['created_at']) ? $tx['created_at'] : date('Y-m-d H:i:s');
                    $txTs = strtotime($createdAt) ?: time();
                    $h = (int)date('G', $txTs);
                    $dow = (int)date('N', $txTs) - 1;

                    $dbDriver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $q = ($dbDriver === 'pgsql') ? '"' : '`';

                    // Resolve WHO rang this sale up to a real users row online, so
                    // the sale is attributed on the online Sales History instead of
                    // showing as anonymous revenue. Username is the stable join key
                    // (it is what the per-account activation code is bound to too);
                    // the local user_id is only a fallback hint and can collide
                    // across installs, so it is deliberately NOT trusted first.
                    $cloudUserId = null;
                    $cashierKey = trim((string)($tx['cashier_username'] ?? ''));
                    if ($cashierKey !== '') {
                        try {
                            $uStmt = $db->prepare("SELECT id FROM users WHERE username = ? AND store_id = ? LIMIT 1");
                            $uStmt->execute([$cashierKey, $txStoreId]);
                            $found = $uStmt->fetchColumn();
                            if ($found !== false && $found !== null) {
                                $cloudUserId = (int)$found;
                            }
                        } catch (\Throwable $e) {
                        }
                    }
                    if ($cloudUserId === null && !empty($tx['local_user_id'])) {
                        try {
                            $uStmt = $db->prepare("SELECT id FROM users WHERE id = ? AND store_id = ? LIMIT 1");
                            $uStmt->execute([(int)$tx['local_user_id'], $txStoreId]);
                            $found = $uStmt->fetchColumn();
                            if ($found !== false && $found !== null) {
                                $cloudUserId = (int)$found;
                            }
                        } catch (\Throwable $e) {
                        }
                    }

                    $db->beginTransaction();
                    try {
                        $insTx = $db->prepare("
                            INSERT INTO transactions ({$q}store_id{$q}, {$q}order_ref{$q}, {$q}subtotal{$q}, {$q}vat_rate{$q}, {$q}vat_amount{$q}, {$q}tax_rate{$q}, {$q}tax_amount{$q}, {$q}total{$q}, {$q}cash{$q}, {$q}change{$q}, {$q}user_id{$q}, {$q}created_at{$q})
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $insTx->execute([$txStoreId, $ref, $subtotal, $vatRate, $vatAmount, $taxRate, $taxAmount, $total, $cash, $change, $cloudUserId, $createdAt]);
                        $cloudTxId = lastInsertedId($db);

                        $items = $tx['items'] ?? [];
                        if (!empty($items)) {
                            $insItem = $hasCostCol
                                ? $db->prepare("INSERT INTO transaction_items ({$q}transaction_id{$q}, {$q}product_id{$q}, {$q}product_name{$q}, {$q}category_name{$q}, {$q}price{$q}, {$q}quantity{$q}, {$q}subtotal{$q}, {$q}hour_of_day{$q}, {$q}day_of_week{$q}, {$q}cost_price{$q}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                                : $db->prepare("INSERT INTO transaction_items ({$q}transaction_id{$q}, {$q}product_id{$q}, {$q}product_name{$q}, {$q}category_name{$q}, {$q}price{$q}, {$q}quantity{$q}, {$q}subtotal{$q}, {$q}hour_of_day{$q}, {$q}day_of_week{$q}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

                            $updStock = $db->prepare("UPDATE products SET quantity = GREATEST(0, quantity - ?), store_quantity = GREATEST(0, store_quantity - ?), total_sold = total_sold + ?, total_revenue = total_revenue + ? WHERE id = ?");

                            foreach ($items as $it) {
                                $rawPid = !empty($it['product_id']) ? (int)$it['product_id'] : null;
                                $cloudPid = !empty($it['cloud_id']) ? (int)$it['cloud_id'] : null;
                                $itBarcode = !empty($it['barcode']) ? trim((string)$it['barcode']) : null;
                                $pName = trim((string)($it['product_name'] ?? 'Item'));
                                $pCat = trim((string)($it['category_name'] ?? ''));
                                $pPrice = (float)($it['price'] ?? ($it['unit_price'] ?? 0));
                                $pQty = (int)($it['quantity'] ?? ($it['qty'] ?? 1));
                                $pSub = (float)($it['subtotal'] ?? ($pPrice * $pQty));
                                $pCost = isset($it['cost_price']) ? (float)$it['cost_price'] : null;

                                $validPId = null;
                                // 1. Try candidate IDs scoped to this store
                                foreach (array_filter([$cloudPid, $rawPid]) as $candId) {
                                    $pChk = $db->prepare("SELECT id FROM products WHERE id = ? AND store_id = ?");
                                    $pChk->execute([$candId, $txStoreId]);
                                    $foundId = $pChk->fetchColumn();
                                    if ($foundId) {
                                        $validPId = (int)$foundId;
                                        break;
                                    }
                                }
                                // 2. Try barcode scoped to this store
                                if (!$validPId && $itBarcode !== null && $itBarcode !== '') {
                                    $pChk = $db->prepare("SELECT id FROM products WHERE barcode = ? AND store_id = ? LIMIT 1");
                                    $pChk->execute([$itBarcode, $txStoreId]);
                                    $foundId = $pChk->fetchColumn();
                                    if ($foundId) $validPId = (int)$foundId;
                                }
                                // 3. Try exact product name scoped to this store
                                if (!$validPId && $pName !== '' && $pName !== 'Item') {
                                    $pChk = $db->prepare("SELECT id FROM products WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) AND store_id = ? LIMIT 1");
                                    $pChk->execute([$pName, $txStoreId]);
                                    $foundId = $pChk->fetchColumn();
                                    if ($foundId) $validPId = (int)$foundId;
                                }
                                // 4. Fallback: try rawPid
                                if (!$validPId && $rawPid) {
                                    $pChk = $db->prepare("SELECT id FROM products WHERE id = ?");
                                    $pChk->execute([$rawPid]);
                                    $foundId = $pChk->fetchColumn();
                                    if ($foundId) $validPId = (int)$foundId;
                                }

                                if ($hasCostCol) {
                                    $insItem->execute([$cloudTxId, $validPId, $pName, $pCat, $pPrice, $pQty, $pSub, $h, $dow, $pCost]);
                                } else {
                                    $insItem->execute([$cloudTxId, $validPId, $pName, $pCat, $pPrice, $pQty, $pSub, $h, $dow]);
                                }

                                if ($validPId) {
                                    try {
                                        $updStock->execute([$pQty, $pQty, $pQty, $pSub, $validPId]);
                                    } catch (\Throwable $e) {
                                    }
                                    // Consume the FEFO lots for this sale.
                                    //
                                    // This was MISSING, and it is why the two systems
                                    // disagreed about lot-level stock. The till has
                                    // always run depleteBatchesFEFO() at checkout, so
                                    // its batches shrank with every sale while the
                                    // cloud's stayed at full -- meaning the cloud's
                                    // batches no longer described the stock that
                                    // existed. Any later lot sync then wrote those
                                    // stale balances back over correct ones.
                                    //
                                    // Safe to run here precisely BECAUSE ordering is
                                    // now deterministic (fefo_seq, then batch_uid --
                                    // both shared) rather than keyed on local
                                    // created_at/id, so this picks the same lot the
                                    // till picked and the two converge instead of
                                    // drifting. The sale is already recorded in
                                    // transaction_items, so no extra audit row is
                                    // written here; logBatchOutMovements() is
                                    // deliberately not called (it exists to record a
                                    // manual stock-out, which this is not).
                                    try {
                                        depleteBatchesFEFO($db, (int)$validPId, $pQty, 'store');
                                    } catch (\Throwable $e) {
                                        error_log('push FEFO deplete failed: ' . $e->getMessage());
                                    }
                                }
                            }
                        }

                        $db->commit();
                        if ($localId !== null) $syncedLocalIds[] = $localId;
                    } catch (\Throwable $e) {
                        if ($db->inTransaction()) $db->rollBack();
                        error_log('cloud_sync_push error: ' . $e->getMessage());
                    }
                }

                // ── DELIVERIES + STOCK MOVEMENTS FROM THE TILL ─────────────────────
                // Both are append-only events carrying a stable cloud_uid, so the
                // whole of idempotency rests on: "have I already got this exact
                // identity?" Answering yes means SKIP, never update and never
                // append again. That is what makes a retried push safe after a
                // lost response -- the delivery cannot be credited twice.
                $appliedDeliveryIds = [];
                $appliedMovementIds = [];

                // Resolves the cloud row for a pushed product. Mirrors the
                // product-push resolution order (uid, then id, then barcode) so
                // a stock event lands on the same product the catalog push chose.
                $resolveCloudProduct = static function (array $ref, int $chgSid) use ($db): int {
                    $uid = trim((string)($ref['cloud_uid'] ?? ''));
                    $cid = isset($ref['cloud_id']) && $ref['cloud_id'] !== '' ? (int)$ref['cloud_id'] : 0;
                    if ($uid !== '') {
                        $t = $db->prepare("SELECT id FROM products WHERE cloud_uid=? AND store_id=?");
                        $t->execute([$uid, $chgSid]);
                        $found = (int)$t->fetchColumn();
                        if ($found > 0) return $found;
                    }
                    if ($cid > 0) {
                        $t = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
                        $t->execute([$cid, $chgSid]);
                        $found = (int)$t->fetchColumn();
                        if ($found > 0) return $found;
                    }
                    if (!empty($ref['barcode'])) {
                        $t = $db->prepare("SELECT id FROM products WHERE barcode=? AND store_id=?");
                        $t->execute([trim((string)$ref['barcode']), $chgSid]);
                        $found = (int)$t->fetchColumn();
                        if ($found > 0) return $found;
                    }
                    return 0;
                };

                $deliveryList = is_array($body['deliveries'] ?? null) ? $body['deliveries'] : [];
                foreach ($deliveryList as $dlv) {
                    $dUid    = trim((string)($dlv['cloud_uid'] ?? ''));
                    $dSid    = $payloadStoreId > 0 ? $payloadStoreId : 1;
                    $localDId = isset($dlv['local_id']) ? (int)$dlv['local_id'] : 0;
                    if ($dUid === '' || $localDId <= 0) continue;

                    // Already applied? Confirm and move on. The stock credit below
                    // must NOT run a second time, or a retry after a lost
                    // response would double every delivery's quantity.
                    try {
                        $seen = $db->prepare("SELECT id FROM deliveries WHERE cloud_uid=? LIMIT 1");
                        $seen->execute([$dUid]);
                        if ($seen->fetchColumn()) {
                            $appliedDeliveryIds[] = $localDId;
                            continue;
                        }
                    } catch (\Throwable $e) {
                        error_log('push delivery dup check failed: ' . $e->getMessage());
                    }

                    // Transactional: the header and all of its lots land together
                    // or not at all. A header without its lots would describe
                    // stock that does not exist, and FEFO would have nothing to
                    // consume from later.
                    // Rolled back here if the unique index on deliveries(cloud_uid)
                    // rejected the header, because a concurrent push inserted
                    // this same delivery first. That is benign — the delivery is
                    // present exactly once — so acknowledge it. Leaving it
                    // unacknowledged would also be safe (the till retries and
                    // hits the dup check above), but it would cost a whole extra
                    // sync cycle to learn something we already know.
                    $db->beginTransaction();
                    try {
                        $db->prepare("INSERT INTO deliveries (store_id, cloud_uid, supplier_ref, event_date, note, created_by)
                                      VALUES (?, ?, ?, ?, ?, NULL)")
                            ->execute([
                                $dSid,
                                $dUid,
                                $dlv['supplier_ref'] ?? null,
                                $dlv['event_date']   ?? null,
                                $dlv['note']         ?? null,
                            ]);
                        $cloudDeliveryId = lastInsertedId($db);

                        // A lot that cannot be attributed makes the WHOLE delivery
                        // unsound: the header would claim stock that was never
                        // booked in. Previously such a lot was skipped and the
                        // delivery acknowledged anyway, which silently and
                        // permanently lost that line's quantity while telling the
                        // till "done". Collected first, then acted on below.
                        $unresolvedLots = 0;
                        foreach ((array)($dlv['lots'] ?? []) as $lot) {
                            $bUid = trim((string)($lot['batch_uid'] ?? ''));
                            if ($bUid === '') {
                                $unresolvedLots++;
                                continue;
                            }
                            $cloudPid = $resolveCloudProduct((array)($lot['product'] ?? []), $dSid);
                            // A lot with no identifiable product must not be
                            // attached to an arbitrary one -- that would invent
                            // stock for the wrong item.
                            if ($cloudPid <= 0) {
                                $unresolvedLots++;
                                continue;
                            }

                            // Skip a lot already known here (same identity, e.g. a
                            // retry that raced) rather than inserting a twin.
                            $lotSeen = $db->prepare("SELECT id FROM batches WHERE batch_uid=? AND product_id=? LIMIT 1");
                            $lotSeen->execute([$bUid, $cloudPid]);
                            if ($lotSeen->fetchColumn()) continue;

                            $db->prepare("INSERT INTO batches (delivery_id, product_id, qty_received, qty_warehouse, qty_store, cost_price, expiry_date, batch_uid, fefo_seq)
                                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                                ->execute([
                                    $cloudDeliveryId,
                                    $cloudPid,
                                    (int)($lot['qty_received']  ?? 0),
                                    (int)($lot['qty_warehouse'] ?? 0),
                                    (int)($lot['qty_store']     ?? 0),
                                    isset($lot['cost_price']) && $lot['cost_price'] !== '' ? (float)$lot['cost_price'] : null,
                                    $lot['expiry_date'] ?? null,
                                    $bUid,
                                    isset($lot['fefo_seq']) && $lot['fefo_seq'] !== '' ? (int)$lot['fefo_seq'] : null,
                                ]);
                        }

                        // All-or-nothing. Reject rather than acknowledge a
                        // partially valid delivery: the till keeps the whole
                        // thing queued and retries, which is safe because the
                        // cloud_uid is stable and the retry is idempotent.
                        if ($unresolvedLots > 0) {
                            throw new \RuntimeException(
                                "delivery {$dUid}: {$unresolvedLots} line(s) could not be matched to a product"
                            );
                        }

                        $db->commit();
                        $appliedDeliveryIds[] = $localDId;
                    } catch (\Throwable $e) {
                        if ($db->inTransaction()) $db->rollBack();
                        // A unique violation means a concurrent push already
                        // applied this exact delivery: it is present once, which
                        // is precisely the outcome we wanted. Acknowledge it.
                        if ($e instanceof \PDOException && isUniqueViolation($e)) {
                            $appliedDeliveryIds[] = $localDId;
                            continue;
                        }
                        // Anything else: not acknowledged, so the till keeps this
                        // delivery queued and retries. Because the uid is stable,
                        // the retry lands on the same row instead of forking a
                        // second delivery.
                        error_log('push delivery apply failed: ' . $e->getMessage());
                    }
                }
                $movementList = is_array($body['movements'] ?? null) ? $body['movements'] : [];
                foreach ($movementList as $mv) {
                    $mUid    = trim((string)($mv['cloud_uid'] ?? ''));
                    $mSid    = $payloadStoreId > 0 ? $payloadStoreId : 1;
                    $localMId = isset($mv['local_id']) ? (int)$mv['local_id'] : 0;
                    if ($mUid === '' || $localMId <= 0) continue;

                    // The idempotency check for an event: one uid, one row.
                    // Re-applying would double the ledger AND make the movement
                    // history disagree with the balances it explains.
                    try {
                        $seen = $db->prepare("SELECT id FROM warehouse WHERE cloud_uid=? LIMIT 1");
                        $seen->execute([$mUid]);
                        if ($seen->fetchColumn()) {
                            $appliedMovementIds[] = $localMId;
                            continue;
                        }
                    } catch (\Throwable $e) {
                        error_log('push movement dup check failed: ' . $e->getMessage());
                    }

                    $cloudPid = $resolveCloudProduct((array)($mv['product'] ?? []), $mSid);
                    if ($cloudPid <= 0) continue;      // cannot attribute the movement; do not guess

                    // batch_uid (not batch_id): the cloud's lot ids are its own and
                    // collide with the till's constantly.
                    $lotId = null;
                    $lotUid = trim((string)($mv['batch_uid'] ?? ''));
                    if ($lotUid !== '') {
                        $lb = $db->prepare("SELECT id FROM batches WHERE batch_uid=? AND product_id=? LIMIT 1");
                        $lb->execute([$lotUid, $cloudPid]);
                        $found = $lb->fetchColumn();
                        if ($found !== false && $found !== null) {
                            $lotId = (int)$found;
                        }
                    }

                    try {
                        // Write the event with the TILL's uid rather than a fresh
                        // one, so when this movement is pulled back down the
                        // till recognises it as its own and does not re-insert.
                        $db->prepare("INSERT INTO warehouse (product_id, qty_in, qty_out, note, created_by, event_date, batch_id, supplier_ref, cloud_uid)
                                      VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?)")
                            ->execute([
                                $cloudPid,
                                (int)($mv['qty_in']  ?? 0),
                                (int)($mv['qty_out'] ?? 0),
                                $mv['note']         ?? null,
                                $mv['event_date']   ?? null,
                                $lotId,
                                $mv['supplier_ref'] ?? null,
                                $mUid,
                            ]);
                        $appliedMovementIds[] = $localMId;
                    } catch (\Throwable $e) {
                        // Unique violation = a concurrent push applied this same
                        // movement first. It is stored exactly once, which is what
                        // we wanted, so acknowledge rather than forcing the till
                        // to burn another sync rediscovering it.
                        if ($e instanceof \PDOException && isUniqueViolation($e)) {
                            $appliedMovementIds[] = $localMId;
                            continue;
                        }
                        error_log('push movement apply failed: ' . $e->getMessage());
                    }
                }

                json(true, [
                    'synced_count' => count($syncedLocalIds),
                    'synced_local_ids' => $syncedLocalIds,
                    // Confirms which queued outbox rows were applied, so the till
                    // clears exactly those and retries anything unconfirmed.
                    'applied_ids'  => array_values(array_filter($appliedIds)),
                    'id_map'       => $idMap,
                    'applied_products' => count(array_filter($appliedIds)),
                    // Non-empty means some products did NOT reach the cloud and
                    // stay queued on the till. Surfaced so this is diagnosable
                    // without server log access.
                    'product_errors' => $productErrors,
                    'applied_delivery_ids' => $appliedDeliveryIds,
                    'applied_movement_ids' => $appliedMovementIds,
                ]);
            }
        } catch (\Throwable $e) {
            json(false, null, 'Cloud sync error: ' . $e->getMessage());
        }
        exit;
    }

    // The server-side PHP session can vanish (Render restart/deploy wipes the
    // session files) while the browser still holds a valid remember cookie —
    // rebuild the login from it before declaring the user unauthenticated.
    restoreLoginFromCookie();
    if (!loggedIn()) json(false, null, 'Not authenticated');
    $action = $_GET['api'];
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $db = db();
    $uid = $_SESSION['uid'];
    $role = $_SESSION['role'];

    // ── CSRF CHECK ──
    // Only POST actions change state (GET actions like get_products,
    // get_daily_sales, etc. are read-only and don't need this), so only POST
    // is required to carry a valid token. The token travels as a request
    // header (see apiPost() in the frontend) rather than in the JSON body,
    // so every mutating call is covered from one place instead of adding it
    // to dozens of individual $body[...] payloads.
    if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'DELETE', 'PATCH'], true) && !csrfValid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        json(false, null, 'Your session expired — please refresh the page and try again.');
    }

    // ── GLOBAL SAFETY NET ──
    // Previously, any uncaught exception/fatal error inside an API action
    // (bad SQL, unexpected null, etc.) crashed PHP outright, and InfinityFree
    // returned a bare HTTP 500 with no JSON body — the frontend then just
    // shows "Server error (500) — please try again" with zero detail on
    // WHAT broke. Wrapping the whole dispatcher in try/catch means:
    //   1. The action always returns real JSON (HTTP 200) even on failure,
    //      so the toast shows the ACTUAL error instead of a blank 500.
    //   2. The real exception is also written to the PHP error log (visible
    //      in your InfinityFree file manager / control panel logs) so it
    //      can be root-caused even if the frontend message is generic.
    // CONCURRENCY OPTIMIZATION: Release PHP session file lock immediately for
    // read-heavy, checkout, sync, and reporting actions. This prevents long-running
    // requests (sync_cloud, get_stats, export_dataset) from freezing concurrent
    // checkout or barcode scan requests from the same cashier register!
    if (!in_array($action, ['update_email'], true)) {
        session_write_close();
    }

    try {
        switch ($action) {

            case 'get_products':
                // image_data (base64, often 50-150KB EACH) used to be embedded for
                // every single product in this list response — on a store with many
                // products that made the JSON payload multiple megabytes, which is
                // exactly why the Sales grid / Products page felt slow to open,
                // especially on mobile data. It's excluded here now; each card loads
                // its own image lazily/in parallel via ?api=get_product_image&id=..
                // (see below), which the browser can also cache.
                // ── OPTIMISED get_products (schema v5) ──────────────────────────────
                // The original query had 13 correlated subqueries — one round-trip per
                // product per subquery, so 800 products × 13 = 10 400 DB ops per load.
                // This CTE version scans each related table exactly ONCE, then JOINs the
                // aggregated results, reducing the whole fetch to ~6 sequential scans
                // regardless of how many products exist.
                $storeId = currentStoreId();
                $rows = $db->prepare("
                    WITH
                    batch_agg AS (
                        SELECT
                            b.product_id,
                            COUNT(*) FILTER (WHERE (b.qty_warehouse + b.qty_store) > 0)                       AS batch_count,
                            MIN(b.expiry_date) FILTER (WHERE (b.qty_warehouse + b.qty_store) > 0
                                                          AND b.expiry_date IS NOT NULL)                       AS next_batch_expiry
                        FROM batches b
                        JOIN products px ON px.id = b.product_id AND px.store_id = ?
                        GROUP BY b.product_id
                    ),
                    wh_agg AS (
                        SELECT
                            w.product_id,
                            COALESCE(SUM(w.qty_in),  0)                                AS warehouse_in,
                            COALESCE(SUM(w.qty_out), 0)                                AS warehouse_out,
                            MAX(w.created_at)  FILTER (WHERE w.qty_in > 0)             AS last_delivery_at,
                            MAX(w.event_date)  FILTER (WHERE w.qty_in > 0)             AS last_restock_date
                        FROM warehouse w
                        JOIN products px ON px.id = w.product_id AND px.store_id = ?
                        GROUP BY w.product_id
                    ),
                    wh_last AS (
                        SELECT DISTINCT ON (w.product_id)
                            w.product_id,
                            w.note   AS last_delivery_note,
                            w.qty_in AS last_delivery_qty
                        FROM warehouse w
                        JOIN products px ON px.id = w.product_id AND px.store_id = ?
                        WHERE w.qty_in > 0
                        ORDER BY w.product_id, w.created_at DESC, w.id DESC
                    ),
                    inv_agg AS (
                        SELECT
                            ia.product_id,
                            COALESCE(SUM(ia.qty) FILTER (WHERE ia.reason_code = 'DAMAGE_ON_DELIVERY'),                             0) AS qty_damaged,
                            COALESCE(SUM(ia.qty) FILTER (WHERE ia.reason_code = 'EXPIRED'),                                        0) AS qty_expired,
                            COALESCE(SUM(ia.qty) FILTER (WHERE ia.reason_code = 'CUSTOMER_RETURN' AND ia.direction = 'deduction'),  0) AS qty_returned_writeoff,
                            COALESCE(SUM(ia.qty) FILTER (WHERE ia.reason_code = 'CUSTOMER_RETURN' AND ia.direction = 'addition'),   0) AS qty_returned_restocked,
                            MAX(ia.event_date)                                                                                         AS last_pullout_date
                        FROM inventory_adjustments ia
                        JOIN products px ON px.id = ia.product_id AND px.store_id = ?
                        GROUP BY ia.product_id
                    )
                    SELECT
                        p.id, p.name, p.description, p.price, p.cost_price, p.quantity, p.category_id,
                        ((p.image_data IS NOT NULL AND p.image_data <> '') OR
                         (p.image_path IS NOT NULL AND p.image_path <> ''))             AS has_image,
                        p.total_sold, p.total_revenue, p.expiry_date, p.delivery_date,
                        p.barcode, p.store_quantity,
                        p.pack_qty, p.pack_barcode, p.pack_price,
                        p.case_qty, p.case_barcode, p.case_price, p.auto_convert,
                        p.low_stock_threshold, p.brand, p.supplier,
                        p.unit_type, p.unit_size,
                        p.promo_price, p.promo_pack_price, p.promo_case_price,
                        p.created_at, p.updated_at,
                        c.name                                  AS category_name,
                        COALESCE(ws.quantity, 0)                AS warehouse_quantity,
                        COALESCE(ba.batch_count, 0)             AS batch_count,
                        ba.next_batch_expiry,
                        COALESCE(wa.warehouse_in,  0)           AS warehouse_in,
                        COALESCE(wa.warehouse_out, 0)           AS warehouse_out,
                        COALESCE(ia.qty_damaged, 0)             AS qty_damaged,
                        COALESCE(ia.qty_expired, 0)             AS qty_expired,
                        COALESCE(ia.qty_returned_writeoff, 0)   AS qty_returned_writeoff,
                        COALESCE(ia.qty_returned_restocked, 0)  AS qty_returned_restocked,
                        wa.last_delivery_at,
                        wl.last_delivery_note,
                        wl.last_delivery_qty,
                        wa.last_restock_date,
                        ia.last_pullout_date
                    FROM products p
                    LEFT JOIN categories           c  ON c.id  = p.category_id
                    LEFT JOIN warehouse_stock      ws ON ws.product_id = p.id
                    LEFT JOIN batch_agg            ba ON ba.product_id = p.id
                    LEFT JOIN wh_agg               wa ON wa.product_id = p.id
                    LEFT JOIN wh_last              wl ON wl.product_id = p.id
                    LEFT JOIN inv_agg              ia ON ia.product_id = p.id
                    WHERE p.store_id = ?
                    ORDER BY p.name
                ");
                // 5 bind positions: 4 CTEs each need store_id + 1 final WHERE clause
                $rows->execute([$storeId, $storeId, $storeId, $storeId, $storeId]);
                $rows = $rows->fetchAll();
                json(true, $rows);
                break;

            case 'get_product_image':
                // Serves one product's photo as a real image (not JSON) so <img>
                // tags can load it directly — lazily, in parallel, and cacheable —
                // instead of it being crammed into the get_products payload above.
                $pid = (int)($_GET['id'] ?? 0);
                $ist = $db->prepare("SELECT image_data, image_path, updated_at FROM products WHERE id=? AND store_id=?");
                $ist->execute([$pid, currentStoreId()]);
                $prow = $ist->fetch();
                if (!$prow || (!$prow['image_data'] && !$prow['image_path'])) {
                    http_response_code(404);
                    exit;
                }

                // ── CLOUD PATH: photo lives in Supabase Storage (deploy-surviving storage) ──
                // The DB only holds its URL — bounce the browser straight to the
                // Supabase CDN. Short cache on the redirect itself so a replaced
                // photo is picked up quickly while still skipping most DB hits.
                if ($prow['image_path'] && preg_match('#^https?://#', $prow['image_path'])) {
                    header('Location: ' . $prow['image_path']);
                    header('Cache-Control: public, max-age=300');
                    exit;
                }

                // ── FAST PATH: a real file on disk (new-style uploads) ──
                // No DB blob to decode — just stream the file straight off disk.
                if ($prow['image_path']) {
                    $fullPath = __DIR__ . '/' . $prow['image_path'];
                    if (is_file($fullPath)) {
                        $mtime = filemtime($fullPath);
                        $etag = '"' . md5($prow['image_path'] . '|' . $mtime) . '"';
                        header('Cache-Control: public, max-age=2592000, immutable'); // 30 days
                        header('ETag: ' . $etag);
                        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
                            http_response_code(304);
                            exit;
                        }
                        $mimeMap = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
                        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
                        header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
                        header('Content-Length: ' . filesize($fullPath));
                        readfile($fullPath);
                        exit;
                    }
                    // image_path was set but the file is missing (e.g. moved/deleted outside
                    // the app) — fall through to the legacy DB-blob path below if there is one.
                }

                // ── LEGACY PATH: base64 blob still stored in the DB ──
                $imgData = $prow['image_data'];
                if (!$imgData) {
                    http_response_code(404);
                    exit;
                }

                // Validator-based caching so repeat loads skip the DB round trip + base64
                // decode via a lightweight 304, even for these older DB-stored photos.
                $etag = '"' . md5($pid . '|' . ($prow['updated_at'] ?? '')) . '"';
                header('Cache-Control: public, max-age=2592000, immutable'); // 30 days
                header('ETag: ' . $etag);
                if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
                    http_response_code(304);
                    exit;
                }

                if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/', $imgData, $m)) {
                    header('Content-Type: ' . $m[1]);
                    $bytes = base64_decode($m[2]);
                } else {
                    // Legacy rows saved without the data-URI prefix
                    header('Content-Type: image/jpeg');
                    $bytes = base64_decode($imgData);
                }
                // SELF-HEAL: this DB backup just saved the photo after a disk wipe —
                // quietly rewrite the disk file too, so future loads stream from disk
                // again instead of hitting the DB every time.
                if ($bytes !== false && $bytes !== '' && $prow['image_path'] && !preg_match('#^https?://#', $prow['image_path']) && !is_file(__DIR__ . '/' . $prow['image_path'])) {
                    $healDir = dirname(__DIR__ . '/' . $prow['image_path']);
                    if (is_dir($healDir) || @mkdir($healDir, 0755, true)) {
                        @file_put_contents(__DIR__ . '/' . $prow['image_path'], $bytes);
                    }
                }
                header('Content-Length: ' . strlen($bytes));
                echo $bytes;
                exit;

            case 'get_product_by_barcode':
                $bc = trim($_GET['barcode'] ?? '');
                // Strip invisible characters a scanner might prepend/append
                $bc = preg_replace('/[\x00-\x1F\x7F\s]/', '', $bc);
                if (!$bc) json(false, null, 'No barcode');
                $sid = currentStoreId();
                $matchedUnit = 'piece';

                // FAST PATH — index-backed exact match.
                //
                // Every fallback below wraps the column in TRIM()/LOWER(), which makes
                // the predicate non-sargable: PostgreSQL cannot use
                // idx_products_store_barcode for them and falls back to a sequential
                // scan of the store's products on EVERY scan. Since a scanner emits
                // exactly the stored digits (and the input was already stripped of
                // control chars above), the overwhelmingly common case is a
                // byte-exact hit, which the plain equality below resolves with an
                // index lookup plus LIMIT 1.
                //
                // This is a fast path, not a replacement: on a miss the original
                // trim / case-insensitive / reverse chain still runs, so barcodes
                // saved with stray whitespace or mixed case keep resolving exactly
                // as before.
                $stmtFast = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND p.barcode=? LIMIT 1");
                $stmtFast->execute([$sid, $bc]);
                $prod = $stmtFast->fetch();

                // Exact match against a whitespace-padded stored barcode.
                if (!$prod) {
                    $stmt = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND TRIM(p.barcode)=? LIMIT 1");
                    $stmt->execute([$sid, $bc]);
                    $prod = $stmt->fetch();
                }
                // Case-insensitive fallback
                if (!$prod) {
                    $stmt2 = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND LOWER(TRIM(p.barcode))=LOWER(?) LIMIT 1");
                    $stmt2->execute([$sid, $bc]);
                    $prod = $stmt2->fetch();
                }
                // Bundle/Case barcode match — a product can also be scanned via its
                // own Bundle or Case barcode (set in the Multi-Unit Configuration
                // ledger). When one of those matches instead of the base piece
                // barcode, flag which unit it was so the caller (addToCart) can add
                // the whole pack_qty/case_qty at once instead of a single piece.
                if (!$prod) {
                    $stmtPack = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND p.pack_barcode IS NOT NULL AND LOWER(TRIM(p.pack_barcode))=LOWER(?) LIMIT 1");
                    $stmtPack->execute([$sid, $bc]);
                    $prod = $stmtPack->fetch();
                    if ($prod) $matchedUnit = 'pack';
                }
                if (!$prod) {
                    $stmtCase = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND p.case_barcode IS NOT NULL AND LOWER(TRIM(p.case_barcode))=LOWER(?) LIMIT 1");
                    $stmtCase->execute([$sid, $bc]);
                    $prod = $stmtCase->fetch();
                    if ($prod) $matchedUnit = 'case';
                }
                // Partial/suffix match (some scanners add a check digit or prefix)
                if (!$prod && strlen($bc) >= 6) {
                    $stmt3 = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND (TRIM(p.barcode) LIKE ? OR TRIM(p.barcode) LIKE ?) LIMIT 1");
                    $stmt3->execute([$sid, '%' . $bc, $bc . '%']);
                    $prod = $stmt3->fetch();
                }
                // Reverse match: the SCANNED code contains a SHORTER stored barcode
                // as a prefix/suffix. This covers a barcode that was saved missing
                // its leading (or trailing) character — e.g. from the old HID
                // scanner buffer bug — so products added before the fix still work
                // once a full, correct scan comes in.
                if (!$prod && strlen($bc) >= 6) {
                    $stmt4 = $db->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND p.barcode IS NOT NULL AND LENGTH(TRIM(p.barcode)) >= 4 AND (? LIKE CONCAT('%', TRIM(p.barcode)) OR ? LIKE CONCAT(TRIM(p.barcode), '%')) LIMIT 1");
                    $stmt4->execute([$sid, $bc, $bc]);
                    $prod = $stmt4->fetch();
                }
                if (!$prod) json(false, null, 'Product not found for barcode: ' . $bc);
                $prod['matched_unit'] = $matchedUnit;
                json(true, $prod);
                break;

            // Looks up a barcode against the public Open Food Facts database —
            // used by the Add Product scanner to auto-fill Name/Brand/Description/
            // Unit for a barcode this store hasn't scanned before. Requires the
            // server to have internet access (it doesn't touch this store's data
            // at all, so it's safe to call before the product even has an id).
            // No expiry date here on purpose — see lookupProductByBarcodeExternal().
            case 'lookup_barcode_external':
                $bc = trim($_GET['barcode'] ?? '');
                $bc = preg_replace('/[\x00-\x1F\x7F\s]/', '', $bc);
                if (!$bc) json(false, null, 'No barcode');
                $info = lookupProductByBarcodeExternal($db, $bc);
                if (!$info) json(false, null, 'No product info found for this barcode');
                json(true, $info);
                break;

            case 'add_product':
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $name = trim($body['name'] ?? '');
                if (!$name) json(false, null, 'Name required');
                $expiry = cleanDateForDb($body['expiry_date'] ?? null);
                $deliveryDate = cleanDateForDb($body['delivery_date'] ?? null);
                $barcode = trim($body['barcode'] ?? '');
                $barcodeWasProvided = $barcode !== '';
                if (!$barcodeWasProvided) $barcode = 'BC-' . strtoupper(substr(md5(uniqid('', true)), 0, 10));
                $storeQty = (int)($body['store_quantity'] ?? $body['quantity'] ?? 0);
                $whQty    = (int)($body['warehouse_quantity'] ?? 0);
                // Multi-unit packaging (Bundle/Case) — each is optional; null means
                // "not configured" so the piece is the only sellable unit.
                $packQty     = ($body['pack_qty'] ?? '') !== '' ? (int)$body['pack_qty'] : null;
                $packBarcode = trim($body['pack_barcode'] ?? '') ?: null;
                $packPrice   = ($body['pack_price'] ?? '') !== '' ? (float)$body['pack_price'] : null;
                $caseQty     = ($body['case_qty'] ?? '') !== '' ? (int)$body['case_qty'] : null;
                $caseBarcode = trim($body['case_barcode'] ?? '') ?: null;
                $casePrice   = ($body['case_price'] ?? '') !== '' ? (float)$body['case_price'] : null;
                $autoConvert = !empty($body['auto_convert']) ? 1 : 0;
                $lowStockThreshold = isset($body['low_stock_threshold']) && $body['low_stock_threshold'] !== '' ? max(0, (int)$body['low_stock_threshold']) : 5;
                $brand = trim($body['brand'] ?? '') ?: null;
                $supplier = trim($body['supplier'] ?? '') ?: null;
                $unitType = trim($body['unit_type'] ?? '') ?: 'pcs';
                // "Size" (diaper/sleeper) values are text labels like "Medium (M) - 6-11kg" -
                // never cast those through (float), which would zero them out. Every
                // other unit type still stores a plain numeric magnitude.
                $unitSizeRaw = $body['unit_size'] ?? '';
                $unitSize = $unitSizeRaw !== '' ? ($unitType === 'size' ? trim((string)$unitSizeRaw) : (float)$unitSizeRaw) : null;
                $price = max(0, (float)($body['price'] ?? 0));
                $costPrice = ($body['cost_price'] ?? '') !== '' ? max(0, (float)$body['cost_price']) : null;
                // Promo/Discount price — only kept if it's a positive number strictly
                // lower than the regular price; otherwise there's nothing to discount
                // so it's stored as NULL (no promo active).
                $promoPriceRaw = ($body['promo_price'] ?? '') !== '' ? (float)$body['promo_price'] : null;
                $promoPrice = ($promoPriceRaw !== null && $promoPriceRaw > 0 && $promoPriceRaw < $price) ? $promoPriceRaw : null;
                // Same rule applied independently to the Bundle and Case tiers.
                $promoPackPriceRaw = ($body['promo_pack_price'] ?? '') !== '' ? (float)$body['promo_pack_price'] : null;
                $promoPackPrice = ($promoPackPriceRaw !== null && $promoPackPriceRaw > 0 && $packPrice !== null && $promoPackPriceRaw < $packPrice) ? $promoPackPriceRaw : null;
                $promoCasePriceRaw = ($body['promo_case_price'] ?? '') !== '' ? (float)$body['promo_case_price'] : null;
                $promoCasePrice = ($promoCasePriceRaw !== null && $promoCasePriceRaw > 0 && $casePrice !== null && $promoCasePriceRaw < $casePrice) ? $promoCasePriceRaw : null;
                // Validate the photo BEFORE touching the database at all — rejecting
                // an invalid "image" (wrong type, corrupted, spoofed extension, etc.)
                // should mean the product simply isn't created with a clear error,
                // never a silent fallback to storing unvalidated bytes.
                $validatedImg = null;
                if (!empty($body['image'])) {
                    $validatedImg = decodeValidatedImage($body['image']);
                    if (!$validatedImg) json(false, null, 'That photo could not be used — please choose a valid JPG, PNG, WEBP, or GIF image under 5MB.');
                }
                try {
                    // New uploads go to disk (image_path) rather than the DB (image_data) —
                    // see saveProductImageFile(). image_data is intentionally left NULL here.
                    //
                    // SELF-HEALING BARCODE: if the client didn't supply a barcode (blank/
                    // auto-generate flow), a random collision with an existing code is
                    // possible though rare. Rather than surfacing that as an error, just
                    // mint a fresh code and retry the insert a few times. A barcode the
                    // user explicitly typed or scanned is left alone — colliding with a
                    // REAL duplicate should still be reported, not silently changed.
                    $insertSql = "INSERT INTO products (store_id,cloud_uid,name,description,price,cost_price,quantity,store_quantity,category_id,expiry_date,delivery_date,barcode,pack_qty,pack_barcode,pack_price,case_qty,case_barcode,case_price,auto_convert,low_stock_threshold,brand,supplier,unit_type,unit_size,promo_price,promo_pack_price,promo_case_price) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
                    $maxBarcodeAttempts = $barcodeWasProvided ? 1 : 5;
                    $newId = null;
                    for ($attempt = 1; $attempt <= $maxBarcodeAttempts; $attempt++) {
                        try {
                            // quantity/store_quantity are inserted as 0 here on purpose — the
                            // real values are applied once, below, by createDeliveryWithBatches()
                            // (mirrors how warehouse_quantity already starts at 0 and is only
                            // set by the batch step). Passing $storeQty here too used to double
                            // it, since createDeliveryWithBatches() unconditionally adds it again.
                            $db->prepare($insertSql)->execute([currentStoreId(), newCloudUid(), $name, $body['description'] ?? null, $price, $costPrice, 0, 0, $body['category_id'] ?: null, $expiry, $deliveryDate, $barcode, $packQty, $packBarcode, $packPrice, $caseQty, $caseBarcode, $casePrice, $autoConvert, $lowStockThreshold, $brand, $supplier, $unitType, $unitSize, $promoPrice, $promoPackPrice, $promoCasePrice]);
                            $newId = lastInsertedId($db);
                            break;
                        } catch (PDOException $e) {
                            // isUniqueViolation() recognises BOTH engines (PostgreSQL
                            // SQLSTATE 23505, MySQL 23000 / errno 1062), so this
                            // self-healing retry is not silently PostgreSQL-only.
                            $isDupeBarcode = isUniqueViolation($e) && str_contains($e->getMessage(), 'uniq_product_store_barcode');
                            if (!$isDupeBarcode) throw $e; // some other DB error — don't mask it, let the outer catch report it
                            if ($barcodeWasProvided || $attempt >= $maxBarcodeAttempts) {
                                json(false, null, 'Barcode already exists — try a different one');
                            }
                            $barcode = 'BC-' . strtoupper(substr(md5(uniqid('', true)), 0, 10));
                            // loop again with the fresh code
                        }
                    }
                    if ($validatedImg) {
                        // TWO copies of every photo, on purpose:
                        //   image_path → fast-serving copy (Supabase Storage URL, or disk file)
                        //   image_data → durable DB backup that SURVIVES Render's disk
                        //                wipes (deploy / restart / wake-from-idle)
                        // get_product_image serves image_path first and falls back to
                        // image_data automatically, so the photo always survives.
                        $cloudUrl = cloudUploadImage($validatedImg, 'pos_products/p' . $newId . '_' . time());
                        $imgPath = $cloudUrl ?: saveProductImageFile($validatedImg, (int)$newId);
                        if ($imgPath) {
                            $db->prepare("UPDATE products SET image_path=?, image_data=? WHERE id=?")
                                ->execute([$imgPath, $body['image'], $newId]);
                        } else {
                            // Both cloud storage and disk failed — the DB blob alone still works.
                            $db->prepare("UPDATE products SET image_data=? WHERE id=?")->execute([$body['image'], $newId]);
                        }
                    }
                    // Ensure a warehouse_stock row always exists (even for a
                    // zero-stock product) — the real qty_warehouse then arrives via
                    // the batch below, so it's never double-counted.
                    $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,0) ON CONFLICT (product_id) DO NOTHING")->execute([$newId]);
                    // Log initial stock as a real FEFO batch (this product's Batch #1)
                    // instead of a bare aggregate bump, reusing the Cost Price/Expiry/
                    // Delivery Date/Supplier already collected on this same form.
                    if ($storeQty > 0 || $whQty > 0) {
                        createDeliveryWithBatches($db, $supplier, $deliveryDate, 'Initial stock', [
                            ['product_id' => $newId, 'qty_warehouse' => $whQty, 'qty_store' => $storeQty, 'cost_price' => $costPrice, 'expiry_date' => $expiry]
                        ], $uid);
                    }
                    json(true, ['id' => $newId, 'barcode' => $barcode]);
                } catch (PDOException $e) {
                    // The barcode-collision case already exits earlier (with retry) via
                    // json(false, ...) above — anything landing here is a genuine, different
                    // DB error. TEMPORARY: surfacing the actual SQLSTATE + driver message
                    // (not just a generic string) so we can pin down exactly what's
                    // failing — safe to show here since only the store owner sees it.
                    json(false, null, 'Could not save product — [' . $e->getCode() . '] ' . $e->getMessage());
                }
                break;

            case 'update_product':
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $id = (int)($body['id'] ?? 0);
                if (!$id) json(false, null, 'Invalid');
                // Verify this product actually belongs to the current store before
                // touching anything — otherwise a guessed/leaked ID from another
                // store could be edited by someone who isn't its owner.
                $ownCheck = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
                $ownCheck->execute([$id, currentStoreId()]);
                if (!$ownCheck->fetch()) json(false, null, 'Product not found');
                $expiry = cleanDateForDb($body['expiry_date'] ?? null);
                $deliveryDate = cleanDateForDb($body['delivery_date'] ?? null);
                $barcode = trim($body['barcode'] ?? '') ?: null;
                $newStoreQty = (int)($body['store_quantity'] ?? $body['quantity'] ?? 0);
                $newWhQty    = (int)($body['warehouse_quantity'] ?? -1);
                // Multi-unit packaging (Bundle/Case) — see add_product above.
                $packQty     = ($body['pack_qty'] ?? '') !== '' ? (int)$body['pack_qty'] : null;
                $packBarcode = trim($body['pack_barcode'] ?? '') ?: null;
                $packPrice   = ($body['pack_price'] ?? '') !== '' ? (float)$body['pack_price'] : null;
                $caseQty     = ($body['case_qty'] ?? '') !== '' ? (int)$body['case_qty'] : null;
                $caseBarcode = trim($body['case_barcode'] ?? '') ?: null;
                $casePrice   = ($body['case_price'] ?? '') !== '' ? (float)$body['case_price'] : null;
                $autoConvert = !empty($body['auto_convert']) ? 1 : 0;
                $lowStockThreshold = isset($body['low_stock_threshold']) && $body['low_stock_threshold'] !== '' ? max(0, (int)$body['low_stock_threshold']) : 5;
                $brand = trim($body['brand'] ?? '') ?: null;
                $supplier = trim($body['supplier'] ?? '') ?: null;
                $unitType = trim($body['unit_type'] ?? '') ?: 'pcs';
                // "Size" (diaper/sleeper) values are text labels like "Medium (M) - 6-11kg" -
                // never cast those through (float), which would zero them out. Every
                // other unit type still stores a plain numeric magnitude.
                $unitSizeRaw = $body['unit_size'] ?? '';
                $unitSize = $unitSizeRaw !== '' ? ($unitType === 'size' ? trim((string)$unitSizeRaw) : (float)$unitSizeRaw) : null;
                $price = max(0, (float)($body['price'] ?? 0));
                $costPrice = ($body['cost_price'] ?? '') !== '' ? max(0, (float)$body['cost_price']) : null;
                // Promo/Discount price — only kept if it's a positive number strictly
                // lower than the regular price; otherwise there's nothing to discount
                // so it's stored as NULL (no promo active).
                $promoPriceRaw = ($body['promo_price'] ?? '') !== '' ? (float)$body['promo_price'] : null;
                $promoPrice = ($promoPriceRaw !== null && $promoPriceRaw > 0 && $promoPriceRaw < $price) ? $promoPriceRaw : null;
                // Same rule applied independently to the Bundle and Case tiers.
                $promoPackPriceRaw = ($body['promo_pack_price'] ?? '') !== '' ? (float)$body['promo_pack_price'] : null;
                $promoPackPrice = ($promoPackPriceRaw !== null && $promoPackPriceRaw > 0 && $packPrice !== null && $promoPackPriceRaw < $packPrice) ? $promoPackPriceRaw : null;
                $promoCasePriceRaw = ($body['promo_case_price'] ?? '') !== '' ? (float)$body['promo_case_price'] : null;
                $promoCasePrice = ($promoCasePriceRaw !== null && $promoCasePriceRaw > 0 && $casePrice !== null && $promoCasePriceRaw < $casePrice) ? $promoCasePriceRaw : null;
                // Track store qty change for log
                $oldStoreQty = (int)$db->query("SELECT store_quantity FROM products WHERE id=$id")->fetchColumn();
                $diff = $newStoreQty - $oldStoreQty;
                // Same rule as add_product: validate BEFORE touching the DB, and
                // never fall back to storing an unvalidated image.
                $validatedImg = null;
                if ($body['image'] ?? null) {
                    $validatedImg = decodeValidatedImage($body['image']);
                    if (!$validatedImg) json(false, null, 'That photo could not be used — please choose a valid JPG, PNG, WEBP, or GIF image under 5MB.');
                }
                try {
                    if ($validatedImg) {
                        // A new photo was uploaded — store the fast-serving copy
                        // (image_path: Supabase Storage URL or disk file) AND the durable
                        // DB backup (image_data), then delete the old photo so there's
                        // only ever one photo per product.
                        $oldRow = $db->prepare("SELECT image_path FROM products WHERE id=?");
                        $oldRow->execute([$id]);
                        $oldPath = $oldRow->fetchColumn();

                        $imgPath = cloudUploadImage($validatedImg, 'pos_products/p' . $id . '_' . time());
                        if (!$imgPath) $imgPath = saveProductImageFile($validatedImg, $id);
                        if ($imgPath) {
                            $db->prepare("UPDATE products SET updated_at=CURRENT_TIMESTAMP, name=?,description=?,price=?,cost_price=?,quantity=?,store_quantity=?,category_id=?,image_path=?,image_data=?,expiry_date=?,delivery_date=?,barcode=?,pack_qty=?,pack_barcode=?,pack_price=?,case_qty=?,case_barcode=?,case_price=?,auto_convert=?,low_stock_threshold=?,brand=?,supplier=?,unit_type=?,unit_size=?,promo_price=?,promo_pack_price=?,promo_case_price=? WHERE id=?")
                                ->execute([$body['name'], $body['description'] ?? null, $price, $costPrice, $newStoreQty, $newStoreQty, $body['category_id'] ?: null, $imgPath, $body['image'], $expiry, $deliveryDate, $barcode, $packQty, $packBarcode, $packPrice, $caseQty, $caseBarcode, $casePrice, $autoConvert, $lowStockThreshold, $brand, $supplier, $unitType, $unitSize, $promoPrice, $promoPackPrice, $promoCasePrice, $id]);
                            if ($oldPath) deleteProductImageFile($oldPath);
                        } else {
                            // Disk write failed (e.g. permissions) — fall back to DB-blob storage.
                            // Safe to do here since $validatedImg was already confirmed to be a
                            // real, allowed-type image above; store the original data URI as before.
                            $db->prepare("UPDATE products SET updated_at=CURRENT_TIMESTAMP, name=?,description=?,price=?,cost_price=?,quantity=?,store_quantity=?,category_id=?,image_data=?,image_path=NULL,expiry_date=?,delivery_date=?,barcode=?,pack_qty=?,pack_barcode=?,pack_price=?,case_qty=?,case_barcode=?,case_price=?,auto_convert=?,low_stock_threshold=?,brand=?,supplier=?,unit_type=?,unit_size=?,promo_price=?,promo_pack_price=?,promo_case_price=? WHERE id=?")
                                ->execute([$body['name'], $body['description'] ?? null, $price, $costPrice, $newStoreQty, $newStoreQty, $body['category_id'] ?: null, $body['image'], $expiry, $deliveryDate, $barcode, $packQty, $packBarcode, $packPrice, $caseQty, $caseBarcode, $casePrice, $autoConvert, $lowStockThreshold, $brand, $supplier, $unitType, $unitSize, $promoPrice, $promoPackPrice, $promoCasePrice, $id]);
                            if ($oldPath) deleteProductImageFile($oldPath);
                        }
                    } else {
                        $db->prepare("UPDATE products SET updated_at=CURRENT_TIMESTAMP, name=?,description=?,price=?,cost_price=?,quantity=?,store_quantity=?,category_id=?,expiry_date=?,delivery_date=?,barcode=?,pack_qty=?,pack_barcode=?,pack_price=?,case_qty=?,case_barcode=?,case_price=?,auto_convert=?,low_stock_threshold=?,brand=?,supplier=?,unit_type=?,unit_size=?,promo_price=?,promo_pack_price=?,promo_case_price=? WHERE id=?")
                            ->execute([$body['name'], $body['description'] ?? null, $price, $costPrice, $newStoreQty, $newStoreQty, $body['category_id'] ?: null, $expiry, $deliveryDate, $barcode, $packQty, $packBarcode, $packPrice, $caseQty, $caseBarcode, $casePrice, $autoConvert, $lowStockThreshold, $brand, $supplier, $unitType, $unitSize, $promoPrice, $promoPackPrice, $promoCasePrice, $id]);
                    }
                    // Update warehouse_stock if provided
                    if ($newWhQty >= 0) {
                        $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,?) ON CONFLICT (product_id) DO UPDATE SET quantity=EXCLUDED.quantity")
                            ->execute([$id, $newWhQty]);
                    }
                    // Ensure warehouse_stock row exists
                    $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,0) ON CONFLICT (product_id) DO NOTHING")->execute([$id]);
                    // Log store quantity change
                    if ($diff > 0) {
                        recordStockMovement($db, $id, $diff, 0, 'Store restock', $uid);
                    } elseif ($diff < 0) {
                        recordStockMovement($db, $id, 0, abs($diff), 'Store adjustment', $uid);
                    }
                    if ($expiry) {
                        $db->prepare("UPDATE batches SET expiry_date = ? WHERE product_id = ?")
                            ->execute([$expiry, $id]);
                    }
                    json(true, ['ok' => true]);
                } catch (PDOException $e) {
                    $isDupeBarcode = isUniqueViolation($e) && str_contains($e->getMessage(), 'uniq_product_store_barcode');
                    if ($isDupeBarcode) {
                        // Say WHICH product already holds that code instead of a dead-end
                        // error — this also surfaces a genuine pre-existing duplicate in
                        // the data (e.g. from before barcode collisions were made
                        // self-healing) so it's something to actually go fix, not a
                        // mystery that blocks saving forever.
                        $conflictStmt = $db->prepare("SELECT name FROM products WHERE store_id=? AND barcode=? AND id != ?");
                        $conflictStmt->execute([currentStoreId(), $barcode, $id]);
                        $conflictName = $conflictStmt->fetchColumn();
                        json(false, null, $conflictName
                            ? "Barcode \"$barcode\" is already used by \"$conflictName\" — give one of the two a different code."
                            : 'Barcode already exists — try a different one');
                    } else {
                        // TEMPORARY: same diagnostic upgrade as add_product above — show
                        // the real SQLSTATE + driver message instead of a generic string,
                        // so the actual cause is visible instead of guessed at.
                        json(false, null, 'Could not save product — [' . $e->getCode() . '] ' . $e->getMessage());
                    }
                }
                break;

            case 'get_warehouse_log':
                $pid = (int)($_GET['product_id'] ?? 0);
                $limit = (int)($_GET['limit'] ?? 50);
                $sid = currentStoreId();
                $where = $pid ? "WHERE w.product_id=$pid AND p.store_id=$sid" : "WHERE p.store_id=$sid";
                $rows = $db->query("SELECT w.*,p.name product_name,p.case_qty,p.pack_qty,p.delivery_date,u.full_name added_by,
            b.expiry_date batch_expiry,b.cost_price batch_cost,d.supplier_ref batch_supplier,d.event_date batch_delivery_date
            FROM warehouse w
            LEFT JOIN products p ON w.product_id=p.id
            LEFT JOIN users u ON w.created_by=u.id
            LEFT JOIN batches b ON w.batch_id=b.id
            LEFT JOIN deliveries d ON b.delivery_id=d.id
            $where ORDER BY w.created_at DESC LIMIT $limit")->fetchAll();
                json(true, $rows);
                break;

            // ── BATCH LIST FOR A PRODUCT, FEFO order (soonest-expiring first) ──
            // Powers the "N batches" chip on the Warehouse table and the Batches
            // section of the Product Details modal.
            case 'get_batches':
                $pid = (int)($_GET['product_id'] ?? 0);
                if (!$pid) json(false, null, 'product_id required');
                $rows = $db->prepare("SELECT b.*, d.supplier_ref, d.event_date delivery_event_date, d.note delivery_note
            FROM batches b
            LEFT JOIN deliveries d ON b.delivery_id=d.id
            INNER JOIN products p ON b.product_id=p.id AND p.store_id=?
            WHERE b.product_id=?
            ORDER BY (b.expiry_date IS NULL) ASC, b.expiry_date ASC, b.created_at ASC, b.id ASC");
                $rows->execute([currentStoreId(), $pid]);
                json(true, $rows->fetchAll());
                break;

            case 'add_warehouse_movement':
                $pid = (int)($body['product_id'] ?? 0);
                $type = $body['type'] ?? 'in';   // 'in' or 'out'
                $target = $body['target'] ?? 'warehouse'; // 'warehouse' or 'store'
                $qty = abs((int)($body['qty'] ?? 0));
                $note = trim($body['note'] ?? '');
                // Only meaningful when $type==='in' — turns this stock-in into a
                // proper FEFO batch instead of an untracked aggregate-only bump.
                $costPrice = ($body['cost_price'] ?? '') !== '' ? (float)$body['cost_price'] : null;
                $expiryDate = cleanDateForDb($body['expiry_date'] ?? null);
                if (!$pid || !$qty) json(false, null, 'Invalid data');
                $ownCheck = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
                $ownCheck->execute([$pid, currentStoreId()]);
                if (!$ownCheck->fetch()) json(false, null, 'Product not found');
                // Ensure warehouse_stock row exists
                $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,0) ON CONFLICT (product_id) DO NOTHING")->execute([$pid]);
                if ($target === 'store') {
                    // Movement affects store shelf stock
                    if ($type === 'in') {
                        createDeliveryWithBatches($db, null, date('Y-m-d'), '[Store] ' . ($note ?: 'Stock movement'), [
                            ['product_id' => $pid, 'qty_warehouse' => 0, 'qty_store' => $qty, 'cost_price' => $costPrice, 'expiry_date' => $expiryDate]
                        ], $uid);
                    } else {
                        $db->prepare("UPDATE products SET quantity=GREATEST(0,quantity-?),store_quantity=GREATEST(0,store_quantity-?) WHERE id=?")->execute([$qty, $qty, $pid]);
                        $consumed = depleteBatchesFEFO($db, $pid, $qty, 'store');
                        logBatchOutMovements($db, $pid, $qty, $consumed, '[Store] ' . ($note ?: 'Stock movement'), $uid, date('Y-m-d'));
                        refreshProductExpiryFromBatches($db, $pid);
                    }
                } else {
                    // Movement affects warehouse stock
                    if ($type === 'in') {
                        createDeliveryWithBatches($db, null, date('Y-m-d'), '[Warehouse] ' . ($note ?: 'Stock movement'), [
                            ['product_id' => $pid, 'qty_warehouse' => $qty, 'qty_store' => 0, 'cost_price' => $costPrice, 'expiry_date' => $expiryDate]
                        ], $uid);
                    } else {
                        $db->prepare("UPDATE warehouse_stock SET quantity=GREATEST(0,quantity-?) WHERE product_id=?")->execute([$qty, $pid]);
                        $consumed = depleteBatchesFEFO($db, $pid, $qty, 'warehouse');
                        logBatchOutMovements($db, $pid, $qty, $consumed, '[Warehouse] ' . ($note ?: 'Stock movement'), $uid, date('Y-m-d'));
                        refreshProductExpiryFromBatches($db, $pid);
                    }
                }
                json(true, ['ok' => true]);
                break;

            // ── NEW DELIVERY (multi-product, one supplier drop-off) ──
            // The primary way to record a real delivery: one supplier/date/note
            // header plus N product line items, each becoming its own FEFO batch.
            // Every line item independently chooses how much goes straight to the
            // shelf vs. into the warehouse.
            case 'add_delivery':
                $supplierRef = trim($body['supplier_ref'] ?? '') ?: null;
                $eventDate   = trim($body['event_date'] ?? '') ?: date('Y-m-d');
                $note        = trim($body['note'] ?? '') ?: null;
                $items       = (array)($body['items'] ?? []);
                if (!$items) json(false, null, 'Add at least one product to this delivery');
                $clean = [];
                foreach ($items as $it) {
                    $pid = (int)($it['product_id'] ?? 0);
                    $qWh = max(0, (int)($it['qty_warehouse'] ?? 0));
                    $qSt = max(0, (int)($it['qty_store'] ?? 0));
                    if ($pid && ($qWh + $qSt) > 0) {
                        $clean[] = [
                            'product_id' => $pid,
                            'qty_warehouse' => $qWh,
                            'qty_store' => $qSt,
                            'cost_price' => $it['cost_price'] ?? '',
                            'expiry_date' => cleanDateForDb($it['expiry_date'] ?? null),
                        ];
                    }
                }
                if (!$clean) json(false, null, 'None of the items had a valid product and quantity');
                $deliveryId = createDeliveryWithBatches($db, $supplierRef, $eventDate, $note, $clean, $uid);
                if (!$deliveryId) json(false, null, 'Could not create delivery');
                json(true, ['delivery_id' => $deliveryId, 'items_saved' => count($clean)]);
                break;

            case 'transfer_to_store':
                // Move qty from warehouse stock to store shelf
                $pid = (int)($body['product_id'] ?? 0);
                $qty = abs((int)($body['qty'] ?? 0));
                $note = trim($body['note'] ?? 'Transfer to store');
                if (!$pid || !$qty) json(false, null, 'Invalid data');
                $ownCheck = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
                $ownCheck->execute([$pid, currentStoreId()]);
                if (!$ownCheck->fetch()) json(false, null, 'Product not found');
                $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,0) ON CONFLICT (product_id) DO NOTHING")->execute([$pid]);
                $whQty = (int)$db->query("SELECT quantity FROM warehouse_stock WHERE product_id=$pid")->fetchColumn();
                if ($qty > $whQty) json(false, null, "Only $whQty units available in warehouse");
                $db->prepare("UPDATE warehouse_stock SET quantity=GREATEST(0,quantity-?) WHERE product_id=?")->execute([$qty, $pid]);
                $db->prepare("UPDATE products SET quantity=quantity+?,store_quantity=store_quantity+? WHERE id=?")->execute([$qty, $qty, $pid]);
                // Same physical goods relocating, so move each FEFO-selected batch's
                // own qty_warehouse into its qty_store (rather than depleting one
                // location and spinning up a new batch) — the lot keeps its cost and
                // expiry identity as it comes out to the shelf.
                $consumed = depleteBatchesFEFO($db, $pid, $qty, 'warehouse');
                foreach ($consumed as $c) {
                    $db->prepare("UPDATE batches SET qty_store=qty_store+? WHERE id=?")->execute([$c['qty'], $c['batch_id']]);
                }
                logBatchOutMovements($db, $pid, $qty, $consumed, 'Transfer → Store: ' . $note, $uid, date('Y-m-d'));
                refreshProductExpiryFromBatches($db, $pid);
                json(true, ['ok' => true]);
                break;

            case 'get_expiring_products':
                $days = (int)($_GET['days'] ?? 7);
                $stmt = $db->prepare("SELECT p.*,c.name category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND p.expiry_date IS NOT NULL AND p.expiry_date<=CURRENT_DATE + ($days * INTERVAL '1 day') AND p.expiry_date>=CURRENT_DATE ORDER BY p.expiry_date ASC");
                $stmt->execute([currentStoreId()]);
                json(true, $stmt->fetchAll());
                break;

            // ── UNIFIED ALERT BANNER: low stock + expiring/expired, by timeframe ──
            // "Low stock" itself is a current-state condition (not time-scoped) and
            // always shows; the timeframe only widens/narrows which expiry-based
            // items ride along with it, per the Daily/Weekly/Monthly toggle.
            case 'get_alert_products':
                $timeframe = $_GET['timeframe'] ?? 'daily';
                $expiryDays = $timeframe === 'daily' ? 0 : ($timeframe === 'monthly' ? 30 : 7);
                $alertSid = currentStoreId();
                $lowStmt = $db->prepare("SELECT p.id,p.name,p.quantity,p.store_quantity,p.low_stock_threshold,p.expiry_date,p.barcode,p.case_qty,p.pack_qty,p.cost_price,c.name category_name
            FROM products p LEFT JOIN categories c ON p.category_id=c.id
            WHERE p.store_id=? AND p.store_quantity<=p.low_stock_threshold ORDER BY p.store_quantity ASC");
                $lowStmt->execute([$alertSid]);
                $lowStock = $lowStmt->fetchAll();
                // Expired already, or expiring within the selected window — separate
                // from low-stock so the frontend can badge/label each differently,
                // even though both feed the same banner + auto-clear logic.
                $expStmt = $db->prepare("SELECT p.id,p.name,p.quantity,p.store_quantity,p.low_stock_threshold,p.expiry_date,p.barcode,p.case_qty,p.pack_qty,p.cost_price,c.name category_name
            FROM products p LEFT JOIN categories c ON p.category_id=c.id
            WHERE p.store_id=? AND p.expiry_date IS NOT NULL AND p.expiry_date<=CURRENT_DATE + ($expiryDays * INTERVAL '1 day')
            ORDER BY p.expiry_date ASC");
                $expStmt->execute([$alertSid]);
                $expiring = $expStmt->fetchAll();
                json(true, ['timeframe' => $timeframe, 'low_stock' => $lowStock, 'expiring' => $expiring]);
                break;

            // ── QUICK RESTOCK (from the alert banner's "+ Quick Restock" pop-up) ──
            // Adds straight to store/shelf stock (this is meant for the item that's
            // currently running low on the floor, not a warehouse-only delivery),
            // optionally updates the expiry date, and tags the movement log with a
            // supplier/reference note if one was given.
            case 'quick_restock':
                $pid = (int)($body['product_id'] ?? 0);
                $qty = abs((int)($body['qty'] ?? 0));
                $supplierRef = trim($body['supplier_ref'] ?? '');
                $restockDate = trim($body['restock_date'] ?? '') ?: date('Y-m-d');
                $newExpiry = cleanDateForDb($body['expiry_date'] ?? null);
                $costPrice = ($body['cost_price'] ?? '') !== '' ? (float)$body['cost_price'] : null;
                // Where this restock lands — Store shelf or Warehouse. Defaults to
                // 'store' to match the original behavior for any older client that
                // doesn't send this field yet.
                $destination = ($body['destination'] ?? 'store') === 'warehouse' ? 'warehouse' : 'store';
                if (!$pid || !$qty) json(false, null, 'Invalid data');
                $qrOwnCheck = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
                $qrOwnCheck->execute([$pid, currentStoreId()]);
                if (!$qrOwnCheck->fetch()) json(false, null, 'Product not found');
                $note = 'Quick restock' . ($supplierRef !== '' ? (' — Supplier/Ref: ' . $supplierRef) : '');
                // Lands on the shelf (qty_store) or in the warehouse (qty_warehouse)
                // depending on $destination — same as before when destination is
                // 'store' — now also opens a real batch so it's FEFO-tracked. Note:
                // the product's Expiry field is then re-derived as the soonest
                // expiry across ALL open batches, not just overwritten with
                // $newExpiry — so an already-expiring older batch never gets
                // silently hidden by a fresh delivery's later date.
                createDeliveryWithBatches($db, $supplierRef ?: null, $restockDate, $note, [
                    [
                        'product_id' => $pid,
                        'qty_warehouse' => $destination === 'warehouse' ? $qty : 0,
                        'qty_store' => $destination === 'store' ? $qty : 0,
                        'cost_price' => $costPrice,
                        'expiry_date' => $newExpiry
                    ]
                ], $uid);
                $prow = $db->prepare("SELECT quantity,store_quantity,low_stock_threshold FROM products WHERE id=?");
                $prow->execute([$pid]);
                json(true, ['ok' => true, 'product' => $prow->fetch()]);
                break;

            // ── PULL-OUT / RETURNS (damaged, expired, or customer-returned stock) ──
            case 'adjust_stock_pullout':
                $pid = (int)($body['product_id'] ?? 0);
                $qty = abs((int)($body['qty'] ?? 0));
                $reasonCode = $body['reason_code'] ?? '';
                // Only meaningful for CUSTOMER_RETURN: 'restock' puts it back into
                // sellable inventory, 'discard' logs it without touching stock (the
                // item was already sold/out of the system and is now write-off waste).
                $returnAction = $body['return_action'] ?? 'restock';
                // Where the stock physically came from/goes back to — Store shelf or
                // Warehouse. Defaults to 'store' to match the original behavior for
                // any older client that doesn't send this field yet.
                $location = ($body['location'] ?? 'store') === 'warehouse' ? 'warehouse' : 'store';
                $pulloutDate = trim($body['pullout_date'] ?? '') ?: date('Y-m-d');
                $note = trim($body['note'] ?? '');
                if (!$pid || !$qty) json(false, null, 'Invalid data');
                $poOwnCheck = $db->prepare("SELECT id FROM products WHERE id=? AND store_id=?");
                $poOwnCheck->execute([$pid, currentStoreId()]);
                if (!$poOwnCheck->fetch()) json(false, null, 'Product not found');
                if (!in_array($reasonCode, ['DAMAGE_ON_DELIVERY', 'EXPIRED', 'CUSTOMER_RETURN', 'RETURN_TO_SUPPLIER'], true)) {
                    json(false, null, 'Invalid reason code');
                }
                // CUSTOMER_RETURN only makes sense at the Store (a customer never
                // returns something straight to the warehouse); RETURN_TO_SUPPLIER
                // is its warehouse-side counterpart and only makes sense there.
                if ($reasonCode === 'CUSTOMER_RETURN' && $location !== 'store') {
                    json(false, null, 'Customer Return only applies to Store pull-outs');
                }
                if ($reasonCode === 'RETURN_TO_SUPPLIER' && $location !== 'warehouse') {
                    json(false, null, 'Return to Supplier only applies to Warehouse pull-outs');
                }
                $locTag = $location === 'warehouse' ? '[Warehouse] ' : '[Store] ';
                $taggedNote = trim($locTag . $note);
                $direction = 'deduction';
                $reasonLabel = ['DAMAGE_ON_DELIVERY' => 'Damaged on Delivery', 'EXPIRED' => 'Expired', 'CUSTOMER_RETURN' => 'Customer Return', 'RETURN_TO_SUPPLIER' => 'Returned to Supplier'][$reasonCode];
                // Wrapped in a transaction: this handler always does 2-3 separate
                // writes (stock update, batch depletion, audit row) — without this,
                // a request killed mid-way (timeout, hosting hiccup) could leave the
                // aggregate quantity and the batch-level breakdown out of sync.
                $db->beginTransaction();
                try {
                    if ($reasonCode === 'CUSTOMER_RETURN' && $returnAction === 'restock') {
                        if ($location === 'warehouse') {
                            $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,0) ON CONFLICT (product_id) DO NOTHING")->execute([$pid]);
                            $db->prepare("UPDATE warehouse_stock SET quantity=quantity+? WHERE product_id=?")->execute([$qty, $pid]);
                        } else {
                            $db->prepare("UPDATE products SET quantity=quantity+?,store_quantity=store_quantity+? WHERE id=?")->execute([$qty, $qty, $pid]);
                        }
                        recordStockMovement($db, $pid, $qty, 0, $locTag . 'Customer return (restocked)' . ($note ? ' — ' . $note : ''), $uid, $pulloutDate);
                        $direction = 'addition';
                        // Returns don't carry known cost/expiry, so — unlike damage/
                        // expired pull-outs — these aren't attributed to a specific batch.
                        $db->prepare("INSERT INTO inventory_adjustments (product_id,qty,reason_code,direction,note,created_by,event_date) VALUES (?,?,?,?,?,?,?)")
                            ->execute([$pid, $qty, $reasonCode, $direction, $taggedNote ?: null, $uid, $pulloutDate]);
                    } elseif ($reasonCode === 'CUSTOMER_RETURN') {
                        // Flagged as defective/damaged — no stock change, audit-only.
                        $direction = 'none';
                        $db->prepare("INSERT INTO inventory_adjustments (product_id,qty,reason_code,direction,note,created_by,event_date) VALUES (?,?,?,?,?,?,?)")
                            ->execute([$pid, $qty, $reasonCode, $direction, $taggedNote ?: null, $uid, $pulloutDate]);
                    } else {
                        // DAMAGE_ON_DELIVERY, EXPIRED, or RETURN_TO_SUPPLIER — deduct
                        // from whichever location ($location) the stock actually sits
                        // in, FEFO within that location: the soonest-expiring/oldest
                        // open batch there is the one most likely to actually be the
                        // damaged/expired/returned unit, and each batch touched gets
                        // its own audit row. RETURN_TO_SUPPLIER isn't marked as a
                        // permanent loss the same way damage/expired is — if a
                        // replacement arrives, it comes in through a normal Quick
                        // Restock/New Delivery, not as a reversal of this record; this
                        // row just documents that the stock left the warehouse and why.
                        if ($location === 'warehouse') {
                            $db->prepare("INSERT INTO warehouse_stock (product_id,quantity) VALUES (?,0) ON CONFLICT (product_id) DO NOTHING")->execute([$pid]);
                            $db->prepare("UPDATE warehouse_stock SET quantity=GREATEST(0,quantity-?) WHERE product_id=?")->execute([$qty, $pid]);
                        } else {
                            $db->prepare("UPDATE products SET quantity=GREATEST(0,quantity-?),store_quantity=GREATEST(0,store_quantity-?) WHERE id=?")->execute([$qty, $qty, $pid]);
                        }
                        $consumed = depleteBatchesFEFO($db, $pid, $qty, $location);
                        logBatchOutMovements($db, $pid, $qty, $consumed, $locTag . $reasonLabel . ($note ? ' — ' . $note : ''), $uid, $pulloutDate);
                        $covered = 0;
                        $insAdj = $db->prepare("INSERT INTO inventory_adjustments (product_id,qty,reason_code,direction,note,created_by,event_date,batch_id) VALUES (?,?,?,?,?,?,?,?)");
                        foreach ($consumed as $c) {
                            $insAdj->execute([$pid, $c['qty'], $reasonCode, $direction, $taggedNote ?: null, $uid, $pulloutDate, $c['batch_id']]);
                            $covered += $c['qty'];
                        }
                        $leftover = $qty - $covered;
                        if ($leftover > 0) $insAdj->execute([$pid, $leftover, $reasonCode, $direction, $taggedNote ?: null, $uid, $pulloutDate, null]);
                        refreshProductExpiryFromBatches($db, $pid);
                    }
                    $db->commit();
                } catch (Exception $e) {
                    $db->rollBack();
                    json(false, null, 'Error saving pull-out: ' . $e->getMessage());
                }
                $prow = $db->prepare("SELECT quantity,store_quantity,low_stock_threshold FROM products WHERE id=?");
                $prow->execute([$pid]);
                json(true, ['ok' => true, 'product' => $prow->fetch()]);
                break;

            case 'get_inventory_adjustments':
                $pid = (int)($_GET['product_id'] ?? 0);
                $limit = (int)($_GET['limit'] ?? 50);
                $where = $pid ? "WHERE ia.product_id=$pid" : "WHERE 1";
                $rows = $db->query("SELECT ia.*,p.name product_name,u.full_name added_by
            FROM inventory_adjustments ia
            LEFT JOIN products p ON ia.product_id=p.id
            LEFT JOIN users u ON ia.created_by=u.id
            $where ORDER BY ia.created_at DESC LIMIT $limit")->fetchAll();
                json(true, $rows);
                break;

            // ── PRODUCT MOVEMENT / HISTORY REPORT ──
            // Unions the generic warehouse in/out log with the reason-coded
            // inventory_adjustments log into one normalized, filterable feed for the
            // "Product History" modal (search + Brand/Supplier/Date Range filters,
            // Excel export, Print Report).
            case 'get_product_history':
                $q         = trim($_GET['q'] ?? '');
                $productId = (int)($_GET['product_id'] ?? 0);
                $brand     = trim($_GET['brand'] ?? '');
                $supplier  = trim($_GET['supplier'] ?? '');
                $dateFrom  = trim($_GET['date_from'] ?? '');
                $dateTo    = trim($_GET['date_to'] ?? '');
                $limit     = (int)($_GET['limit'] ?? 500);

                $sql = "SELECT * FROM (
            SELECT w.id, 'movement' AS source, w.product_id, p.name AS product_name, p.barcode, p.brand, p.supplier,
                p.case_qty, p.pack_qty, p.delivery_date, p.store_id AS store_id,
                CASE WHEN w.qty_in>0 THEN w.event_date ELSE NULL END AS restocking_date,
                CASE WHEN w.qty_out>0 THEN w.event_date ELSE NULL END AS pullout_date,
                CASE WHEN w.qty_in>0 THEN 'Stock In' ELSE 'Stock Out' END AS type,
                COALESCE(w.qty_in,0) AS qty_in, COALESCE(w.qty_out,0) AS qty_out,
                w.note, u.full_name AS added_by, w.created_at,
                w.batch_id, b.expiry_date AS batch_expiry, b.cost_price AS batch_cost,
                d.supplier_ref AS batch_supplier, d.event_date AS batch_delivery_date
            FROM warehouse w
            LEFT JOIN products p ON w.product_id=p.id
            LEFT JOIN users u ON w.created_by=u.id
            LEFT JOIN batches b ON w.batch_id=b.id
            LEFT JOIN deliveries d ON b.delivery_id=d.id
            UNION ALL
            SELECT ia.id, 'adjustment' AS source, ia.product_id, p.name AS product_name, p.barcode, p.brand, p.supplier,
                p.case_qty, p.pack_qty, p.delivery_date, p.store_id AS store_id,
                NULL AS restocking_date,
                ia.event_date AS pullout_date,
                CASE ia.reason_code
                    WHEN 'DAMAGE_ON_DELIVERY' THEN 'Damaged on Delivery'
                    WHEN 'EXPIRED' THEN 'Expired'
                    ELSE 'Customer Return'
                END AS type,
                CASE WHEN ia.direction='addition' THEN ia.qty ELSE 0 END AS qty_in,
                CASE WHEN ia.direction='deduction' THEN ia.qty ELSE 0 END AS qty_out,
                ia.note, u2.full_name AS added_by, ia.created_at,
                ia.batch_id, b2.expiry_date AS batch_expiry, b2.cost_price AS batch_cost,
                d2.supplier_ref AS batch_supplier, d2.event_date AS batch_delivery_date
            FROM inventory_adjustments ia
            LEFT JOIN products p ON ia.product_id=p.id
            LEFT JOIN users u2 ON ia.created_by=u2.id
            LEFT JOIN batches b2 ON ia.batch_id=b2.id
            LEFT JOIN deliveries d2 ON b2.delivery_id=d2.id
        ) combined WHERE store_id=?";
                $params = [currentStoreId()];
                if ($productId) {
                    $sql .= " AND product_id=?";
                    $params[] = $productId;
                }
                if ($q !== '') {
                    $sql .= " AND (product_name LIKE ? OR barcode LIKE ?)";
                    $params[] = "%$q%";
                    $params[] = "%$q%";
                }
                if ($brand !== '') {
                    $sql .= " AND brand=?";
                    $params[] = $brand;
                }
                if ($supplier !== '') {
                    $sql .= " AND supplier=?";
                    $params[] = $supplier;
                }
                if ($dateFrom !== '') {
                    $sql .= " AND DATE(created_at)>=?";
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $sql .= " AND DATE(created_at)<=?";
                    $params[] = $dateTo;
                }
                $sql .= " ORDER BY created_at DESC LIMIT $limit";
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                json(true, $stmt->fetchAll());
                break;

            // Distinct Brand/Supplier lists for the History modal's filter dropdowns.
            case 'get_brands_suppliers':
                $bsSid = currentStoreId();
                $bStmt = $db->prepare("SELECT DISTINCT brand FROM products WHERE store_id=? AND brand IS NOT NULL AND brand<>'' ORDER BY brand");
                $bStmt->execute([$bsSid]);
                $sStmt = $db->prepare("SELECT DISTINCT supplier FROM products WHERE store_id=? AND supplier IS NOT NULL AND supplier<>'' ORDER BY supplier");
                $sStmt->execute([$bsSid]);
                json(true, ['brands' => $bStmt->fetchAll(PDO::FETCH_COLUMN), 'suppliers' => $sStmt->fetchAll(PDO::FETCH_COLUMN)]);
                break;

            case 'delete_product':
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
                $delRow = $db->prepare("SELECT image_path FROM products WHERE id=? AND store_id=?");
                $delRow->execute([$id, currentStoreId()]);
                $delImgPath = $delRow->fetchColumn();
                if ($delImgPath === false) json(false, null, 'Product not found');
                deleteProductImageFile($delImgPath);
                $db->prepare("DELETE FROM products WHERE id=? AND store_id=?")->execute([$id, currentStoreId()]);
                json(true, ['ok' => true]);
                break;

            case 'get_categories':
                $stmt = $db->prepare("SELECT * FROM categories WHERE store_id=? ORDER BY sort_order,name");
                $stmt->execute([currentStoreId()]);
                json(true, $stmt->fetchAll());
                break;

            case 'add_category':
                $name = trim($body['name'] ?? '');
                if (!$name) json(false, null, 'Name required');
                $db->prepare("INSERT INTO categories (store_id,name) VALUES (?,?)")->execute([currentStoreId(), $name]);
                json(true, ['id' => lastInsertedId($db), 'name' => $name]);
                break;

            case 'delete_category':
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $id = (int)($body['id'] ?? 0);
                // Verify this category actually belongs to the current store before
                // touching anything — otherwise a guessed ID from another store
                // could be used to blank out that other store's products or delete
                // their category row.
                $own = $db->prepare("SELECT id FROM categories WHERE id=? AND store_id=?");
                $own->execute([$id, currentStoreId()]);
                if (!$own->fetch()) json(false, null, 'Category not found');
                $db->prepare("UPDATE products SET category_id=NULL WHERE category_id=? AND store_id=?")->execute([$id, currentStoreId()]);
                $db->prepare("DELETE FROM categories WHERE id=?")->execute([$id]);
                json(true, ['ok' => true]);
                break;

            case 'add_transaction':
                $items = (array)($body['items'] ?? []);
                $cash = (float)($body['cash'] ?? 0);
                if (!$items) json(false, null, 'No items in cart');

                $storeId = currentStoreId();
                $txnSettingsCacheKey = 'store_settings_' . $storeId;
                if (isset($_SESSION[$txnSettingsCacheKey])) {
                    $txnSettings = $_SESSION[$txnSettingsCacheKey];
                } else {
                    $txnSettings = [];
                    $isMy = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql');
                    $kCol = $isMy ? '`key`' : 'key';
                    $settingsStmt = $db->prepare("SELECT {$kCol},value FROM settings WHERE store_id=?");
                    $settingsStmt->execute([$storeId]);
                    foreach ($settingsStmt->fetchAll() as $setting) {
                        $txnSettings[$setting['key']] = $setting['value'];
                    }
                    $_SESSION[$txnSettingsCacheKey] = $txnSettings;
                }
                $saleRates = [
                    'vat_rate' => max(0, (float)($txnSettings['vat_rate'] ?? 0)),
                    'tax_rate' => max(0, (float)($txnSettings['tax_rate'] ?? 0)),
                ];

                // Exact financial calculations via BCMath / precision helpers
                $subtotal = 0.0;
                foreach ($items as $item) {
                    $itemPrice = max(0, (float)($item['price'] ?? 0));
                    $itemQty = max(1, (int)($item['qty'] ?? 1));
                    $lineTotal = finMul($itemPrice, $itemQty);
                    $subtotal = finAdd($subtotal, $lineTotal);
                }
                $vatRate = max(0, (float)($saleRates['vat_rate'] ?? 0));
                $taxRate = max(0, (float)($saleRates['tax_rate'] ?? 0));
                $vatAmount = finRound(finDiv(finMul($subtotal, $vatRate), 100));
                $taxAmount = finRound(finDiv(finMul($subtotal, $taxRate), 100));
                $total = finAdd(finAdd($subtotal, $vatAmount), $taxAmount);
                $chg = finSub($cash, $total);
                if ($cash < $total) json(false, null, 'Insufficient cash tendered');

                $ref = 'ORD-' . strtoupper(substr(uniqid(), -6));
                $isPrivilegedUser = in_array($role, ['owner', 'admin'], true);

                // DEADLOCK PREVENTION: Sort cart items by product_id ASC and aggregate
                // requested quantities per product + stock source for single-roundtrip locking.
                usort($items, function ($a, $b) {
                    return ((int)($a['product_id'] ?? 0)) <=> ((int)($b['product_id'] ?? 0));
                });

                $storeQtyByPid = [];
                $storeSubByPid = [];
                $whQtyByPid = [];
                $whSubByPid = [];
                $allPidsMap = [];
                $itemMeta = [];

                foreach ($items as $item) {
                    $pid = (int)($item['product_id'] ?? 0);
                    $qty = max(1, (int)($item['qty'] ?? 1));
                    $price = max(0, (float)($item['price'] ?? 0));
                    $sub = finMul($price, $qty);
                    $itemSource = (($item['stock_source'] ?? 'store') === 'warehouse' && $isPrivilegedUser) ? 'warehouse' : 'store';
                    $itemMeta[] = [
                        'pid' => $pid,
                        'qty' => $qty,
                        'price' => $price,
                        'sub' => $sub,
                        'name' => $item['name'] ?? '',
                        'category_name' => $item['category_name'] ?? '',
                        'source' => $itemSource,
                    ];
                    if ($pid > 0) {
                        $allPidsMap[$pid] = true;
                        if ($itemSource === 'warehouse') {
                            $whQtyByPid[$pid] = ($whQtyByPid[$pid] ?? 0) + $qty;
                            $whSubByPid[$pid] = finAdd($whSubByPid[$pid] ?? 0.0, $sub);
                        } else {
                            $storeQtyByPid[$pid] = ($storeQtyByPid[$pid] ?? 0) + $qty;
                            $storeSubByPid[$pid] = finAdd($storeSubByPid[$pid] ?? 0.0, $sub);
                        }
                    }
                }
                $allPids = array_keys($allPidsMap);
                sort($allPids, SORT_NUMERIC);
                $whPids = array_keys($whQtyByPid);
                sort($whPids, SORT_NUMERIC);

                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                $isMy = ($driver === 'mysql');
                $changeCol = $isMy ? '`change`' : '"change"';

                $maxTxRetries = 3;
                $txId = null;
                for ($attempt = 1; $attempt <= $maxTxRetries; $attempt++) {
                    $db->beginTransaction();
                    try {
                        // 1. SINGLE-ROUNDTRIP PESSIMISTIC ROW LOCKING + COST FETCH
                        $lockedProds = [];
                        if ($allPids) {
                            $ph = implode(',', array_fill(0, count($allPids), '?'));
                            $lockStmt = $db->prepare("SELECT id, name, quantity, store_quantity, cost_price FROM products WHERE id IN ($ph) AND store_id=? ORDER BY id ASC FOR UPDATE");
                            $lockStmt->execute([...$allPids, $storeId]);
                            foreach ($lockStmt->fetchAll() as $pRow) {
                                $lockedProds[(int)$pRow['id']] = $pRow;
                            }
                            foreach ($allPids as $pid) {
                                if (!isset($lockedProds[$pid])) {
                                    throw new Exception("Product #{$pid} not found in inventory");
                                }
                            }
                            foreach ($storeQtyByPid as $pid => $reqQty) {
                                $pRow = $lockedProds[$pid];
                                $avail = (int)($pRow['store_quantity'] ?? 0);
                                if ($avail < $reqQty) {
                                    throw new Exception("Item '{$pRow['name']}' is out of stock (Available: {$avail}, Requested: {$reqQty})");
                                }
                            }
                        }

                        if ($whPids) {
                            $whPh = implode(',', array_fill(0, count($whPids), '?'));
                            $whLock = $db->prepare("SELECT product_id, quantity FROM warehouse_stock WHERE product_id IN ($whPh) ORDER BY product_id ASC FOR UPDATE");
                            $whLock->execute($whPids);
                            $whAvailMap = [];
                            foreach ($whLock->fetchAll() as $wRow) {
                                $whAvailMap[(int)$wRow['product_id']] = (int)$wRow['quantity'];
                            }
                            foreach ($whQtyByPid as $pid => $reqQty) {
                                $whAvail = $whAvailMap[$pid] ?? 0;
                                if ($whAvail < $reqQty) {
                                    $pName = $lockedProds[$pid]['name'] ?? ('Product #' . $pid);
                                    throw new Exception("Item '{$pName}' has insufficient warehouse reserve (Available: {$whAvail}, Requested: {$reqQty})");
                                }
                            }
                        }

                        // 2. INSERT TRANSACTION RECORD (RETURNING id on Postgres saves a round-trip)
                        if ($driver === 'pgsql') {
                            $txStmt = $db->prepare("INSERT INTO transactions (store_id,order_ref,subtotal,vat_rate,vat_amount,tax_rate,tax_amount,total,cash,$changeCol,user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?) RETURNING id");
                            $txStmt->execute([$storeId, $ref, $subtotal, $saleRates['vat_rate'], $vatAmount, $saleRates['tax_rate'], $taxAmount, $total, $cash, $chg, $uid]);
                            $txId = (int)$txStmt->fetchColumn();
                        } else {
                            $db->prepare("INSERT INTO transactions (store_id,order_ref,subtotal,vat_rate,vat_amount,tax_rate,tax_amount,total,cash,$changeCol,user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                                ->execute([$storeId, $ref, $subtotal, $saleRates['vat_rate'], $vatAmount, $saleRates['tax_rate'], $taxAmount, $total, $cash, $chg, $uid]);
                            $txId = lastInsertedId($db);
                        }

                        $h = (int)date('G');
                        $dow = (int)date('N') - 1;

                        // 3. BULK MULTI-ROW INSERT INTO transaction_items
                        $rowPlaceholders = [];
                        $itemParams = [];
                        foreach ($itemMeta as $im) {
                            $cp = $im['pid'] ? ($lockedProds[$im['pid']]['cost_price'] ?? null) : null;
                            $lineCost = ($cp !== false && $cp !== null && $cp !== '') ? (float)$cp : null;
                            $rowPlaceholders[] = '(?,?,?,?,?,?,?,?,?,?)';
                            array_push($itemParams, $txId, $im['pid'] ?: null, $im['name'], $im['category_name'], $im['price'], $im['qty'], $im['sub'], $h, $dow, $lineCost);
                        }
                        $db->prepare("INSERT INTO transaction_items (transaction_id,product_id,product_name,category_name,price,quantity,subtotal,hour_of_day,day_of_week,cost_price) VALUES " . implode(',', $rowPlaceholders))
                            ->execute($itemParams);

                        // 4. BULK ATOMIC STOCK DECREMENT WITH BOUND CHECK
                        if ($storeQtyByPid) {
                            if ($driver === 'pgsql' && count($storeQtyByPid) > 1) {
                                $vals = [];
                                $uParams = [];
                                foreach ($storeQtyByPid as $pid => $reqQty) {
                                    $vals[] = '(?::int, ?::int, ?::numeric)';
                                    $uParams[] = $pid;
                                    $uParams[] = $reqQty;
                                    $uParams[] = $storeSubByPid[$pid];
                                }
                                $suBulk = $db->prepare("UPDATE products AS p
                                    SET quantity = p.quantity - v.qty,
                                        store_quantity = p.store_quantity - v.qty,
                                        total_sold = p.total_sold + v.qty,
                                        total_revenue = p.total_revenue + v.sub
                                    FROM (VALUES " . implode(',', $vals) . ") AS v(id, qty, sub)
                                    WHERE p.id = v.id AND p.store_quantity >= v.qty");
                                $suBulk->execute($uParams);
                                if ($suBulk->rowCount() !== count($storeQtyByPid)) {
                                    throw new Exception("Stock conflict: One or more items are out of stock or were purchased by another cashier.");
                                }
                            } else {
                                $suStore = $db->prepare("UPDATE products SET quantity=quantity-?, store_quantity=store_quantity-?, total_sold=total_sold+?, total_revenue=total_revenue+? WHERE id=? AND store_quantity>=?");
                                foreach ($storeQtyByPid as $pid => $reqQty) {
                                    $suStore->execute([$reqQty, $reqQty, $reqQty, $storeSubByPid[$pid], $pid, $reqQty]);
                                    if ($suStore->rowCount() === 0) {
                                        $pName = $lockedProds[$pid]['name'] ?? ('Product #' . $pid);
                                        throw new Exception("Stock conflict: Item '{$pName}' is out of stock or was purchased by another cashier.");
                                    }
                                }
                            }
                        }

                        if ($whQtyByPid) {
                            $suWh = $db->prepare("UPDATE warehouse_stock SET quantity=quantity-? WHERE product_id=? AND quantity>=?");
                            $suWhProd = $db->prepare("UPDATE products SET total_sold=total_sold+?, total_revenue=total_revenue+? WHERE id=?");
                            foreach ($itemMeta as $im) {
                                if ($im['pid'] && $im['source'] === 'warehouse') {
                                    $suWh->execute([$im['qty'], $im['pid'], $im['qty']]);
                                    if ($suWh->rowCount() === 0) {
                                        throw new Exception("Stock conflict: Item '{$im['name']}' warehouse reserve changed concurrently.");
                                    }
                                    $suWhProd->execute([$im['qty'], $im['sub'], $im['pid']]);
                                    recordStockMovement($db, $im['pid'], 0, $im['qty'], "POS Sale - Ref $ref", $uid, date('Y-m-d'));
                                }
                            }
                        }

                        $db->commit();
                        break; // Success - break retry loop
                    } catch (\Throwable $e) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        $msg = $e->getMessage();
                        $isDeadlock = str_contains($msg, '1213') || str_contains($msg, 'Deadlock') || str_contains($msg, '1205') || str_contains($msg, '40P01');
                        if ($isDeadlock && $attempt < $maxTxRetries) {
                            usleep(25000 * $attempt);
                            continue;
                        }
                        json(false, null, $msg);
                    }
                }

                // Batched FEFO Batch bookkeeping after successful commit
                try {
                    $fefoReqs = [];
                    foreach ($itemMeta as $im) {
                        if ($im['pid'] > 0 && $im['qty'] > 0) {
                            $fefoReqs[] = ['product_id' => $im['pid'], 'qty' => $im['qty'], 'location' => $im['source']];
                        }
                    }
                    if ($fefoReqs) {
                        depleteBatchesFEFOBulk($db, $fefoReqs);
                    }
                } catch (\Throwable $e) {
                }

                json(true, ['id' => $txId, 'order_ref' => $ref]);
                break;

            case 'get_transactions':
                checkAutoSalesCleanup(currentStoreId());
                // Was: $where="WHERE DATE(t.created_at)='$date'" — raw string
                // interpolation of a GET param straight into SQL (SQL injection).
                // Now a prepared statement, and also supports a date RANGE
                // (date_from/date_to) for the new toolbar date-range dropdown,
                // while staying backward-compatible with the old single `date` param.
                $date     = $_GET['date'] ?? '';
                $dateFrom = $_GET['date_from'] ?? '';
                $dateTo   = $_GET['date_to'] ?? '';
                $where = 'WHERE t.store_id=?';
                $params = [currentStoreId()];
                if ($date) {
                    $where .= ' AND t.created_at >= ? AND t.created_at < ?';
                    $params[] = $date . ' 00:00:00';
                    $params[] = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
                }
                if ($dateFrom) {
                    $where .= ' AND t.created_at >= ?';
                    $params[] = $dateFrom . ' 00:00:00';
                }
                if ($dateTo) {
                    $where .= ' AND t.created_at < ?';
                    $params[] = date('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00';
                }
                $txStmt = $db->prepare("SELECT t.*,u.full_name AS cashier FROM transactions t LEFT JOIN users u ON t.user_id=u.id $where ORDER BY t.created_at DESC LIMIT 200");
                $txStmt->execute($params);
                $txs = $txStmt->fetchAll();
                if (!empty($txs)) {
                    $txIds = array_column($txs, 'id');
                    $placeholders = implode(',', array_fill(0, count($txIds), '?'));

                    $itemStmt = $db->prepare("SELECT * FROM transaction_items WHERE transaction_id IN ($placeholders) ORDER BY id ASC");
                    $itemStmt->execute($txIds);
                    $itemsByTx = [];
                    foreach ($itemStmt->fetchAll() as $it) {
                        $itemsByTx[$it['transaction_id']][] = $it;
                    }

                    $voidStmt = $db->prepare("SELECT vl.*, u2.full_name AS voided_by_name FROM void_logs vl LEFT JOIN users u2 ON u2.id=vl.voided_by WHERE vl.transaction_id IN ($placeholders) ORDER BY vl.created_at ASC");
                    $voidStmt->execute($txIds);
                    $voidsByTx = [];
                    foreach ($voidStmt->fetchAll() as $v) {
                        $voidsByTx[$v['transaction_id']][] = $v;
                    }

                    foreach ($txs as &$tx) {
                        $tid = $tx['id'];
                        $tx['items'] = $itemsByTx[$tid] ?? [];
                        $tx['net_total'] = round((float)($tx['total'] ?? 0) - (float)($tx['voided_total'] ?? 0), 2);
                        $tx['voids'] = $voidsByTx[$tid] ?? [];
                    }
                }
                json(true, $txs);
                break;

            case 'delete_transaction':
                if ($role !== 'owner') json(false, null, 'Unauthorized — only owner can delete transactions');
                $id = (int)($body['id'] ?? 0);
                if (!$id) json(false, null, 'Invalid transaction ID');
                $db->prepare("DELETE FROM transactions WHERE id=? AND store_id=?")->execute([$id, currentStoreId()]);
                // transaction_items deleted via CASCADE
                json(true, ['ok' => true, 'deleted_id' => $id]);
                break;

            case 'delete_all_transactions':
                if ($role !== 'owner') json(false, null, 'Unauthorized — only owner can delete transactions');
                $datSid = currentStoreId();
                $db->prepare("DELETE FROM transactions WHERE store_id=?")->execute([$datSid]);
                $db->prepare("DELETE FROM monthly_sales_summary WHERE store_id=?")->execute([$datSid]);
                // transaction_items deleted via CASCADE
                // Reset sold counts & revenue to match — only for THIS store's products
                $db->prepare("UPDATE products SET total_sold=0, total_revenue=0.00 WHERE store_id=?")->execute([$datSid]);
                json(true, ['ok' => true]);
                break;

            case 'get_stats':
                $statsSid = currentStoreId();
                checkAutoSalesCleanup($statsSid);
                $todayStart = date('Y-m-d 00:00:00');
                $weekStart  = date('Y-m-d 00:00:00', strtotime('-7 days'));
                $monthStart = date('Y-m-d 00:00:00', strtotime('-30 days'));

                // Single-pass index-friendly aggregate over transactions (replaces 4 separate DATE() scans)
                $txAggStmt = $db->prepare("SELECT
                        COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS today_sales,
                        COALESCE(SUM(CASE WHEN created_at >= ? THEN (total - voided_total) ELSE 0 END), 0) AS today_revenue,
                        COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS week_sales,
                        COALESCE(SUM(CASE WHEN created_at >= ? THEN (total - voided_total) ELSE 0 END), 0) AS week_revenue,
                        COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS month_sales,
                        COALESCE(SUM(CASE WHEN created_at >= ? THEN (total - voided_total) ELSE 0 END), 0) AS month_revenue,
                        COUNT(*) AS total_tx,
                        COALESCE(SUM(total - voided_total), 0) AS total_revenue
                    FROM transactions WHERE store_id=?");
                $txAggStmt->execute([$todayStart, $todayStart, $weekStart, $weekStart, $monthStart, $monthStart, $statsSid]);
                $txAgg = $txAggStmt->fetch() ?: [];

                // Single-pass aggregate for net profit (replaces 4 separate JOIN queries)
                $todayProfit = $weekProfit = $monthProfit = $totalProfit = 0.0;
                try {
                    $profitAggStmt = $db->prepare("SELECT
                            COALESCE(SUM(CASE WHEN t.created_at >= ? THEN (ti.price - ti.cost_price) * (ti.quantity - ti.voided_qty) ELSE 0 END), 0) AS today_profit,
                            COALESCE(SUM(CASE WHEN t.created_at >= ? THEN (ti.price - ti.cost_price) * (ti.quantity - ti.voided_qty) ELSE 0 END), 0) AS week_profit,
                            COALESCE(SUM(CASE WHEN t.created_at >= ? THEN (ti.price - ti.cost_price) * (ti.quantity - ti.voided_qty) ELSE 0 END), 0) AS month_profit,
                            COALESCE(SUM((ti.price - ti.cost_price) * (ti.quantity - ti.voided_qty)), 0) AS total_profit
                        FROM transaction_items ti
                        JOIN transactions t ON t.id = ti.transaction_id
                        WHERE t.store_id=? AND ti.cost_price IS NOT NULL");
                    $profitAggStmt->execute([$todayStart, $weekStart, $monthStart, $statsSid]);
                    $pAgg = $profitAggStmt->fetch() ?: [];
                    $todayProfit = (float)($pAgg['today_profit'] ?? 0);
                    $weekProfit  = (float)($pAgg['week_profit'] ?? 0);
                    $monthProfit = (float)($pAgg['month_profit'] ?? 0);
                    $totalProfit = (float)($pAgg['total_profit'] ?? 0);
                } catch (\Throwable $e) {
                    error_log('[get_stats profit] ' . $e->getMessage());
                }

                $summaryTx = 0;
                $summaryRev = 0.0;
                $summaryProfit = 0.0;
                try {
                    $sumStmt = $db->prepare("SELECT COALESCE(SUM(total_transactions),0) sum_tx, COALESCE(SUM(total_revenue),0) sum_rev, COALESCE(SUM(total_profit),0) sum_profit FROM monthly_sales_summary WHERE (store_id=? OR (store_id IS NULL AND ?=1))");
                    $sumStmt->execute([$statsSid, $statsSid]);
                    $sumRow = $sumStmt->fetch();
                    if ($sumRow) {
                        $summaryTx = (int)($sumRow['sum_tx'] ?? 0);
                        $summaryRev = (float)($sumRow['sum_rev'] ?? 0);
                        $summaryProfit = (float)($sumRow['sum_profit'] ?? 0);
                    }
                } catch (\Throwable $e) {
                    error_log('[get_stats summary] ' . $e->getMessage());
                }

                // Single-pass product stock counts (replaces 3 separate scans)
                $prodAggStmt = $db->prepare("SELECT
                        COUNT(*) AS product_count,
                        COALESCE(SUM(CASE WHEN store_quantity <= low_stock_threshold THEN 1 ELSE 0 END), 0) AS low_stock,
                        COALESCE(SUM(CASE WHEN store_quantity = 0 THEN 1 ELSE 0 END), 0) AS out_of_stock
                    FROM products WHERE store_id=?");
                $prodAggStmt->execute([$statsSid]);
                $prodAgg = $prodAggStmt->fetch() ?: [];

                json(true, [
                    'today_sales'   => (int)($txAgg['today_sales'] ?? 0),
                    'today_revenue' => (float)($txAgg['today_revenue'] ?? 0),
                    'week_sales'    => (int)($txAgg['week_sales'] ?? 0),
                    'week_revenue'  => (float)($txAgg['week_revenue'] ?? 0),
                    'month_sales'   => (int)($txAgg['month_sales'] ?? 0),
                    'month_revenue' => (float)($txAgg['month_revenue'] ?? 0),
                    'total_tx'      => (int)($txAgg['total_tx'] ?? 0) + $summaryTx,
                    'total_revenue' => (float)($txAgg['total_revenue'] ?? 0) + $summaryRev,
                    'today_profit'  => $todayProfit,
                    'week_profit'   => $weekProfit,
                    'month_profit'  => $monthProfit,
                    'total_profit'  => $totalProfit + $summaryProfit,
                    'product_count' => (int)($prodAgg['product_count'] ?? 0),
                    'low_stock'     => (int)($prodAgg['low_stock'] ?? 0),
                    'out_of_stock'  => (int)($prodAgg['out_of_stock'] ?? 0)
                ]);
                break;

            case 'get_top_products':
                $lim = (int)($_GET['limit'] ?? 10);
                $topSid = currentStoreId();
                // Shared with the Sales-page Daily/Weekly/Monthly toggle: daily=today,
                // weekly=last 7 days, monthly=last 30 days. When no period is given
                // (or an unrecognized one), falls back to the original all-time
                // lifetime totals stored on the product row itself.
                $period = $_GET['period'] ?? '';
                if (in_array($period, ['daily', 'weekly', 'monthly'], true)) {
                    $rangeDays = $period === 'daily' ? 1 : ($period === 'weekly' ? 7 : 30);
                    $dateStart = ($period === 'daily' ? date('Y-m-d') : date('Y-m-d', strtotime("-" . ($rangeDays - 1) . " days"))) . ' 00:00:00';
                    // Net of any voided qty/amount, same convention as get_category_stats.
                    $rows = $db->prepare("SELECT p.id, p.name, p.updated_at,
                ((p.image_data IS NOT NULL AND p.image_data<>'') OR (p.image_path IS NOT NULL AND p.image_path<>'')) AS has_image,
                c.name AS category_name,
                SUM(ti.quantity-ti.voided_qty) AS total_sold,
                SUM(ti.subtotal-(ti.voided_qty*ti.price)) AS total_revenue
                FROM transaction_items ti
                JOIN transactions t ON t.id=ti.transaction_id
                JOIN products p ON p.id=ti.product_id
                LEFT JOIN categories c ON p.category_id=c.id
                WHERE t.store_id=? AND t.created_at >= ?
                GROUP BY p.id, c.name
                HAVING SUM(ti.quantity-ti.voided_qty) > 0
                ORDER BY total_sold DESC LIMIT $lim");
                    $rows->execute([$topSid, $dateStart]);
                    json(true, $rows->fetchAll());
                    break;
                }
                // Was selecting p.image_data directly and embedding it as base64 in the JSON
                // payload for every top-seller row — same "many KB per photo" problem as the
                // main product grid used to have. Now returns a has_image flag and the
                // frontend loads each photo lazily via ?api=get_product_image&id=.. instead.
                $rows = $db->prepare("SELECT p.id,p.name,p.updated_at,
            ((p.image_data IS NOT NULL AND p.image_data<>'') OR (p.image_path IS NOT NULL AND p.image_path<>'')) AS has_image,
            c.name AS category_name,p.total_sold,p.total_revenue FROM products p LEFT JOIN categories c ON p.category_id=c.id WHERE p.store_id=? AND p.total_sold>0 ORDER BY p.total_sold DESC LIMIT $lim");
                $rows->execute([$topSid]);
                json(true, $rows->fetchAll());
                break;

            case 'get_category_stats':
                // Net of any voided quantity/amount on each line, so a voided item stops
                // counting toward its category's sales the moment it's refunded. Same
                // optional period filter as get_top_products/get_daily_sales — when
                // absent, keeps the original all-time lifetime behavior.
                $period = $_GET['period'] ?? '';
                $catSid = currentStoreId();
                if (in_array($period, ['daily', 'weekly', 'monthly'], true)) {
                    $rangeDays = $period === 'daily' ? 1 : ($period === 'weekly' ? 7 : 30);
                    $dateStart = ($period === 'daily' ? date('Y-m-d') : date('Y-m-d', strtotime("-" . ($rangeDays - 1) . " days"))) . ' 00:00:00';
                    $rows = $db->prepare("SELECT ti.category_name category,SUM(ti.quantity-ti.voided_qty) total_qty,SUM(ti.subtotal-(ti.voided_qty*ti.price)) total_revenue
                FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id
                WHERE t.store_id=? AND ti.category_name!='' AND t.created_at >= ?
                GROUP BY ti.category_name ORDER BY total_revenue DESC");
                    $rows->execute([$catSid, $dateStart]);
                    json(true, $rows->fetchAll());
                    break;
                }
                $rows = $db->prepare("SELECT ti.category_name category,SUM(ti.quantity-ti.voided_qty) total_qty,SUM(ti.subtotal-(ti.voided_qty*ti.price)) total_revenue FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE t.store_id=? AND ti.category_name!='' GROUP BY ti.category_name ORDER BY total_revenue DESC");
                $rows->execute([$catSid]);
                json(true, $rows->fetchAll());
                break;

            case 'get_daily_sales':
                // period=daily (default, unchanged): last N days, one row per day.
                // period=weekly: last N calendar weeks (Mon–Sun), one row per week.
                // period=monthly: last N calendar months, one row per month.
                $period = $_GET['period'] ?? 'daily';
                $dsSid = currentStoreId();
                if ($period === 'weekly') {
                    $weeks = min((int)($_GET['periods'] ?? 8), 26);
                    $earliestStart = date('Y-m-d', strtotime("monday this week -" . ($weeks - 1) . " weeks"));
                    $dsStmt = $db->prepare("
                        SELECT DATE(created_at) AS d, COALESCE(SUM(total - voided_total), 0) AS r, COUNT(*) AS c
                        FROM transactions
                        WHERE store_id = ? AND created_at >= ?
                        GROUP BY DATE(created_at)
                    ");
                    $dsStmt->execute([$dsSid, $earliestStart . ' 00:00:00']);
                    $dayMap = [];
                    foreach ($dsStmt->fetchAll() as $row) {
                        $dayMap[$row['d']] = $row;
                    }
                    $rows = [];
                    for ($i = $weeks - 1; $i >= 0; $i--) {
                        $wkStart = date('Y-m-d', strtotime("monday this week -$i weeks"));
                        $wkEnd   = date('Y-m-d', strtotime("$wkStart +6 days"));
                        $rev = 0.0;
                        $cnt = 0;
                        for ($cur = strtotime($wkStart); $cur <= strtotime($wkEnd); $cur += 86400) {
                            $cd = date('Y-m-d', $cur);
                            if (isset($dayMap[$cd])) {
                                $rev += (float)$dayMap[$cd]['r'];
                                $cnt += (int)$dayMap[$cd]['c'];
                            }
                        }
                        $rows[] = ['date' => $wkStart, 'label' => 'Wk of ' . date('M j', strtotime($wkStart)), 'short' => date('M j', strtotime($wkStart)), 'revenue' => $rev, 'count' => $cnt];
                    }
                    json(true, $rows);
                    break;
                } elseif ($period === 'monthly') {
                    $months = min((int)($_GET['periods'] ?? 6), 24);
                    $earliestMonth = date('Y-m-01', strtotime("-" . ($months - 1) . " months"));
                    $dsStmt = $db->prepare("
                        SELECT TO_CHAR(created_at, 'YYYY-MM') AS ym, COALESCE(SUM(total - voided_total), 0) AS r, COUNT(*) AS c
                        FROM transactions
                        WHERE store_id = ? AND created_at >= ?
                        GROUP BY TO_CHAR(created_at, 'YYYY-MM')
                    ");
                    $dsStmt->execute([$dsSid, $earliestMonth . ' 00:00:00']);
                    $monthMap = [];
                    foreach ($dsStmt->fetchAll() as $row) {
                        $monthMap[$row['ym']] = $row;
                    }

                    $summaryYmStmt = $db->prepare("SELECT year_month, total_revenue, total_transactions FROM monthly_sales_summary WHERE (store_id=? OR (store_id IS NULL AND ?=1)) AND year_month >= ?");
                    $archivedMap = [];
                    try {
                        $summaryYmStmt->execute([$dsSid, $dsSid, $earliestMonth]);
                        foreach ($summaryYmStmt->fetchAll() as $sRow) {
                            $archivedMap[$sRow['year_month']] = $sRow;
                        }
                    } catch (\Throwable $e) {
                    }

                    $rows = [];
                    for ($i = $months - 1; $i >= 0; $i--) {
                        $mStart = date('Y-m-01', strtotime("-$i months"));
                        $ym     = date('Y-m', strtotime($mStart));
                        $rev = (float)($monthMap[$ym]['r'] ?? 0);
                        $cnt = (int)($monthMap[$ym]['c'] ?? 0);
                        if (isset($archivedMap[$ym])) {
                            $rev += (float)$archivedMap[$ym]['total_revenue'];
                            $cnt += (int)$archivedMap[$ym]['total_transactions'];
                        }
                        $rows[] = ['date' => $mStart, 'label' => date('M Y', strtotime($mStart)), 'short' => date('M', strtotime($mStart)), 'revenue' => $rev, 'count' => $cnt];
                    }
                    json(true, $rows);
                    break;
                } else {
                    $days = min((int)($_GET['days'] ?? 7), 30);
                    $startDate = date('Y-m-d', strtotime("-" . ($days - 1) . " days"));
                    $dsStmt = $db->prepare("
                        SELECT DATE(created_at) AS d, COALESCE(SUM(total - voided_total), 0) AS r, COUNT(*) AS c
                        FROM transactions
                        WHERE store_id = ? AND created_at >= ?
                        GROUP BY DATE(created_at)
                    ");
                    $dsStmt->execute([$dsSid, $startDate . ' 00:00:00']);
                    $map = [];
                    foreach ($dsStmt->fetchAll() as $r) {
                        $map[$r['d']] = $r;
                    }
                    $rows = [];
                    for ($i = $days - 1; $i >= 0; $i--) {
                        $d = date('Y-m-d', strtotime("-$i days"));
                        $r = (float)($map[$d]['r'] ?? 0);
                        $c = (int)($map[$d]['c'] ?? 0);
                        $rows[] = ['date' => $d, 'label' => date('D M j', strtotime($d)), 'short' => date('D', strtotime($d)), 'revenue' => $r, 'count' => $c];
                    }
                    json(true, $rows);
                    break;
                }

            case 'get_settings':
                $stmt = $db->prepare("SELECT key,value FROM settings WHERE store_id=?");
                $stmt->execute([currentStoreId()]);
                $rows = $stmt->fetchAll();
                $s = [];
                foreach ($rows as $r) $s[$r['key']] = $r['value'];
                $cur = $s['currency'] ?? '';
                if ($cur === '' || str_contains($cur, '?') || $cur === 'PHP') {
                    $cur = '₱';
                }
                $s['currency'] = $cur;
                // Serve the EFFECTIVE logo to the Settings preview: if the disk copy
                // was wiped by a deploy/restart, substitute the durable DB backup,
                // then drop the raw blob key from the payload (it can be hundreds of KB).
                if (!empty($s['shop_logo']) && !str_contains($s['shop_logo'], '://') && !is_file(__DIR__ . '/' . $s['shop_logo'])) {
                    $s['shop_logo'] = $s['shop_logo_data'] ?? '';
                }
                unset($s['shop_logo_data']);
                unset($s['shop_logo_data']);
                json(true, $s);
                break;

            case 'save_settings':
                if ($role !== 'owner') json(false, null, 'Unauthorized — only store owner can update settings');
                if (isset($body['currency'])) {
                    $cVal = trim((string)$body['currency']);
                    if ($cVal === '' || str_contains($cVal, '?')) {
                        $body['currency'] = '₱';
                    }
                }
                $st = $db->prepare("INSERT INTO settings(store_id,key,value) VALUES(?,?,?) ON CONFLICT (store_id,key) DO UPDATE SET value=EXCLUDED.value");
                // shop_address/shop_tin/terminal_id are new, purely additive keys for
                // the redesigned printed receipt header (BIR-style store details) —
                // same generic settings table, no schema change, no existing key touched.
                $ssSid = currentStoreId();
                foreach (['shop_name', 'currency', 'vat_rate', 'tax_rate', 'shop_address', 'shop_tin', 'terminal_id', 'qz_drawer_enabled', 'qz_drawer_printer', 'sales_retention_days', 'auto_cleanup_enabled'] as $k) if (isset($body[$k])) $st->execute([$ssSid, $k, (string)$body[$k]]);
                unset($_SESSION['store_settings_' . $ssSid]); // bust the per-session settings cache so the change shows up immediately
                clearStoreSettingCache(); // ...and the per-request memo
                json(true, ['ok' => true]);
                break;

            case 'get_sales_cleanup_status':
                $csSid = currentStoreId();
                $days = (int)getStoreSettingVal('sales_retention_days', '30', $csSid);
                $autoEnabled = getStoreSettingVal('auto_cleanup_enabled', '1', $csSid) !== '0';
                $lastCleanup = getStoreSettingVal('last_sales_cleanup', '', $csSid);

                $totTxStmt = $db->prepare("SELECT COUNT(*) FROM transactions WHERE (store_id=? OR (store_id IS NULL AND ?=1))");
                $totTxStmt->execute([$csSid, $csSid]);
                $totTxCount = (int)$totTxStmt->fetchColumn();

                $oldTxCount = 0;
                if ($days > 0) {
                    $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
                    $oldTxStmt = $db->prepare("SELECT COUNT(*) FROM transactions WHERE (store_id=? OR (store_id IS NULL AND ?=1)) AND created_at < ?");
                    $oldTxStmt->execute([$csSid, $csSid, $cutoff]);
                    $oldTxCount = (int)$oldTxStmt->fetchColumn();
                }

                $archivedStmt = $db->prepare("SELECT COALESCE(SUM(total_transactions),0) AS sum_tx, COALESCE(SUM(total_revenue),0) AS sum_rev, COUNT(*) AS count_months FROM monthly_sales_summary WHERE (store_id=? OR (store_id IS NULL AND ?=1))");
                $archivedStmt->execute([$csSid, $csSid]);
                $archivedRow = $archivedStmt->fetch();

                json(true, [
                    'retention_days' => $days,
                    'auto_cleanup_enabled' => $autoEnabled,
                    'last_cleanup' => $lastCleanup ?: null,
                    'total_active_transactions' => $totTxCount,
                    'old_transactions_count' => $oldTxCount,
                    'archived_transactions' => (int)($archivedRow['sum_tx'] ?? 0),
                    'archived_revenue' => round((float)($archivedRow['sum_rev'] ?? 0), 2),
                    'archived_months_count' => (int)($archivedRow['count_months'] ?? 0)
                ]);
                break;

            case 'cleanup_old_sales':
                if ($role !== 'owner' && $role !== 'admin' && $role !== 'manager') {
                    json(false, null, 'Unauthorized — only admin, manager, or owner can run database cleanup');
                }
                $csSid = currentStoreId();
                $forceDays = isset($body['retention_days']) ? (int)$body['retention_days'] : null;
                try {
                    $result = pruneOldSales($csSid, $forceDays);
                    json(true, $result);
                } catch (\Throwable $e) {
                    json(false, null, 'Cleanup failed: ' . $e->getMessage());
                }
                break;

            case 'upload_shop_logo':
                if ($role !== 'owner') json(false, null, 'Unauthorized — only store owner can update shop logo');
                if (empty($body['image'])) json(false, null, 'No image provided');
                $validated = decodeValidatedImage($body['image']);
                if (!$validated) json(false, null, 'That photo could not be used — please choose a valid JPG, PNG, WEBP, or GIF image under 5MB.');
                // Preferred: Supabase Storage (survives redeploys); disk file as fallback.
                $newRef = cloudUploadImage($validated, 'pos_shop/logo_' . time());
                if (!$newRef) {
                    $newRef = saveShopLogoFile($validated);
                    if (!$newRef) json(false, null, 'Could not save the logo file — check folder permissions.');
                }
                $logoSid = currentStoreId();
                $oldLogoStmt = $db->prepare("SELECT value FROM settings WHERE store_id=? AND key='shop_logo'");
                $oldLogoStmt->execute([$logoSid]);
                $oldRow = $oldLogoStmt->fetchColumn();
                $db->prepare("INSERT INTO settings(store_id,key,value) VALUES(?,'shop_logo',?) ON CONFLICT (store_id,key) DO UPDATE SET value=EXCLUDED.value")->execute([$logoSid, $newRef]);
                // Durable DB backup of the logo bytes — if the disk copy is wiped by a
                // Render deploy/restart, activeShopLogo() serves this data-URI instead.
                $db->prepare("INSERT INTO settings(store_id,key,value) VALUES(?,'shop_logo_data',?) ON CONFLICT (store_id,key) DO UPDATE SET value=EXCLUDED.value")->execute([$logoSid, $body['image']]);
                if ($oldRow) deleteShopLogoFile($oldRow);
                unset($_SESSION['store_settings_' . $logoSid]); // bust the per-session settings cache
                clearStoreSettingCache(); // ...and the per-request memo
                json(true, ['logo_url' => $newRef]);
                break;

            case 'remove_shop_logo':
                if ($role !== 'owner') json(false, null, 'Unauthorized — only store owner can remove shop logo');
                $rmSid = currentStoreId();
                $oldLogoStmt2 = $db->prepare("SELECT value FROM settings WHERE store_id=? AND key='shop_logo'");
                $oldLogoStmt2->execute([$rmSid]);
                $oldRow = $oldLogoStmt2->fetchColumn();
                $db->prepare("INSERT INTO settings(store_id,key,value) VALUES(?,'shop_logo','') ON CONFLICT (store_id,key) DO UPDATE SET value=EXCLUDED.value")->execute([$rmSid]);
                $db->prepare("INSERT INTO settings(store_id,key,value) VALUES(?,'shop_logo_data','') ON CONFLICT (store_id,key) DO UPDATE SET value=EXCLUDED.value")->execute([$rmSid]);
                if ($oldRow) deleteShopLogoFile($oldRow);
                unset($_SESSION['store_settings_' . $rmSid]); // bust the per-session settings cache
                clearStoreSettingCache(); // ...and the per-request memo
                json(true, ['ok' => true]);
                break;

            case 'check_cash_float':
                // Does the CURRENT logged-in cashier have an OPEN (clocked-in) shift right now?
                // This is the gate the "No Count, No Transaction" lock screen checks on every page load.
                // NOTE: $uid/$role are already set above from $_SESSION for every API call — don't use
                // $currentUser here, it isn't populated until the HTML-rendering code runs later in the script.
                $st = $db->prepare("SELECT * FROM cash_floats WHERE user_id=? AND status='open' ORDER BY id DESC LIMIT 1");
                $st->execute([$uid]);
                $row = $st->fetch();
                $shiftData = null;
                if ($row) {
                    // Live-compute cash sales rung up since this shift's login_time
                    $cst = $db->prepare("SELECT COALESCE(SUM(total),0) FROM transactions WHERE user_id=? AND created_at>=?");
                    $cst->execute([$uid, $row['login_time']]);
                    $cashSales = (float)$cst->fetchColumn();
                    // Post-sale voids hand cash back out of the drawer, so they reduce
                    // what should be left in it (see PART 1/2 post-sale void feature).
                    $vst = $db->prepare("SELECT COALESCE(SUM(amount_voided),0) val, COUNT(*) cnt FROM void_logs WHERE voided_by=? AND created_at>=?");
                    $vst->execute([$uid, $row['login_time']]);
                    $vrow = $vst->fetch();
                    $voidValue = (float)$vrow['val'];
                    $voidCount = (int)$vrow['cnt'];
                    $shiftData = [
                        'id'             => (int)$row['id'],
                        'opening_float'  => (float)$row['starting_float'],
                        'login_time'     => $row['login_time'],
                        'cash_sales'     => $cashSales,
                        'void_count'     => $voidCount,
                        'void_value'     => $voidValue,
                        'expected_cash'  => (float)$row['starting_float'] + $cashSales - $voidValue,
                    ];
                }
                json(true, [
                    'initialized'    => (bool)$row,
                    'shift'          => $shiftData,
                    'shift_date'     => date('Y-m-d'),
                    'username'       => $_SESSION['username'] ?? '',
                    'full_name'      => $_SESSION['full_name'] ?? '',
                ]);
                break;

            case 'start_shift':
                // STAGE 2 — Mandatory Opening Float Count. Locks POS until saved.
                // Guard: don't allow starting a second shift while one is already open
                $chk = $db->prepare("SELECT id FROM cash_floats WHERE user_id=? AND status='open' LIMIT 1");
                $chk->execute([$uid]);
                if ($chk->fetch()) json(false, null, 'A shift is already open for this cashier');
                $amount = (float)($body['total'] ?? -1);
                $denoms = $body['denoms'] ?? [];
                if ($amount <= 0) json(false, null, 'Enter a valid, non-zero starting cash count');
                $st = $db->prepare("INSERT INTO cash_floats (user_id, shift_date, starting_float, opening_denoms, login_time, status)
            VALUES (?, CURRENT_DATE, ?, ?, CURRENT_TIMESTAMP, 'open')");
                $st->execute([$uid, $amount, json_encode($denoms)]);
                json(true, [
                    'id'            => (int)lastInsertedId($db),
                    'opening_float' => $amount,
                    'login_time'    => date('Y-m-d H:i:s'),
                ]);
                break;

            case 'get_shift_expected':
                // Live figures shown on the mandatory closing-count screen before the cashier counts the drawer.
                $st = $db->prepare("SELECT * FROM cash_floats WHERE user_id=? AND status='open' ORDER BY id DESC LIMIT 1");
                $st->execute([$uid]);
                $row = $st->fetch();
                if (!$row) json(false, null, 'No active shift found — nothing to close');
                $cst = $db->prepare("SELECT COALESCE(SUM(total),0) FROM transactions WHERE user_id=? AND created_at>=?");
                $cst->execute([$uid, $row['login_time']]);
                $cashSales = (float)$cst->fetchColumn();
                $vst = $db->prepare("SELECT COALESCE(SUM(amount_voided),0) val, COUNT(*) cnt FROM void_logs WHERE voided_by=? AND created_at>=?");
                $vst->execute([$uid, $row['login_time']]);
                $vrow = $vst->fetch();
                $voidValue = (float)$vrow['val'];
                $voidCount = (int)$vrow['cnt'];
                json(true, [
                    'opening_float' => (float)$row['starting_float'],
                    'login_time'    => $row['login_time'],
                    'cash_sales'    => $cashSales,
                    'void_count'    => $voidCount,
                    'void_value'    => $voidValue,
                    'expected_cash' => (float)$row['starting_float'] + $cashSales - $voidValue,
                ]);
                break;

            case 'get_shift_monitor':
                // OWNER-ONLY — live view of every cashier's drawer right now, plus a
                // shortage/overage history so the owner can spot patterns (e.g. a
                // cashier who is consistently short) without walking the floor.
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $smSid = currentStoreId();

                // Who is currently clocked in, and what SHOULD be in their drawer right now
                $activeStmt = $db->prepare("SELECT cf.id, cf.user_id, u.full_name, u.username, cf.starting_float, cf.login_time
            FROM cash_floats cf JOIN users u ON u.id = cf.user_id
            WHERE cf.status='open' AND u.store_id=? ORDER BY cf.login_time ASC");
                $activeStmt->execute([$smSid]);
                $activeRows = $activeStmt->fetchAll();
                $active = [];
                foreach ($activeRows as $r) {
                    $cst = $db->prepare("SELECT COALESCE(SUM(total),0) FROM transactions WHERE user_id=? AND created_at>=?");
                    $cst->execute([$r['user_id'], $r['login_time']]);
                    $cashSales = (float)$cst->fetchColumn();
                    $vst = $db->prepare("SELECT COALESCE(SUM(amount_voided),0) val, COUNT(*) cnt FROM void_logs WHERE voided_by=? AND created_at>=?");
                    $vst->execute([$r['user_id'], $r['login_time']]);
                    $vrow = $vst->fetch();
                    $voidValue = (float)$vrow['val'];
                    $voidCount = (int)$vrow['cnt'];
                    $active[] = [
                        'user_id'       => (int)$r['user_id'],
                        'full_name'     => $r['full_name'],
                        'username'      => $r['username'],
                        'login_time'    => $r['login_time'],
                        'opening_float' => (float)$r['starting_float'],
                        'cash_sales'    => $cashSales,
                        'void_count'    => $voidCount,
                        'void_value'    => $voidValue,
                        'expected_cash' => (float)$r['starting_float'] + $cashSales - $voidValue,
                    ];
                }

                // Everyone who is NOT currently clocked in (so the owner can see who's off-shift too)
                $offStmt = $db->prepare("SELECT id, full_name, username, role FROM users
            WHERE role='staff' AND store_id=? AND id NOT IN (SELECT user_id FROM cash_floats WHERE status='open')
            ORDER BY full_name");
                $offStmt->execute([$smSid]);
                $offRows = $offStmt->fetchAll();

                // Recent closed shifts (most recent 20) with their variance, so the owner can
                // see the last few Z-reads per cashier at a glance
                $closedStmt = $db->prepare("SELECT cf.user_id, u.full_name, u.username, cf.login_time, cf.logout_time,
                cf.starting_float, cf.cash_sales, cf.expected_cash, cf.closing_cash, cf.variance,
                cf.total_void_count, cf.total_void_value
            FROM cash_floats cf JOIN users u ON u.id = cf.user_id
            WHERE cf.status='closed' AND u.store_id=? ORDER BY cf.logout_time DESC LIMIT 20");
                $closedStmt->execute([$smSid]);
                $closed = $closedStmt->fetchAll();

                // Per-cashier lifetime accountability summary — total variance, how many times
                // short vs over, and their single worst shortage. This is the "is this cashier
                // reliable" rollup an owner actually wants at a glance.
                $summaryStmt = $db->prepare("SELECT cf.user_id, u.full_name, u.username,
                COUNT(*) shifts_closed,
                COALESCE(SUM(cf.variance),0) total_variance,
                COALESCE(SUM(CASE WHEN cf.variance < -0.005 THEN 1 ELSE 0 END),0) short_count,
                COALESCE(SUM(CASE WHEN cf.variance > 0.005 THEN 1 ELSE 0 END),0) over_count,
                COALESCE(MIN(cf.variance),0) worst_short,
                COALESCE(SUM(cf.total_void_count),0) total_voids,
                COALESCE(SUM(cf.total_void_value),0) total_void_value,
                MAX(cf.logout_time) last_shift
            FROM cash_floats cf JOIN users u ON u.id = cf.user_id
            WHERE cf.status='closed' AND u.store_id=? GROUP BY cf.user_id, u.full_name, u.username
            ORDER BY total_variance ASC");
                $summaryStmt->execute([$smSid]);
                $summary = $summaryStmt->fetchAll();

                json(true, ['active' => $active, 'off_shift' => $offRows, 'closed' => $closed, 'summary' => $summary]);
                break;

            case 'close_shift':
                // STAGE 3→4 — Mandatory Closing Count. Computes variance and produces the Z-Read summary.
                $st = $db->prepare("SELECT * FROM cash_floats WHERE user_id=? AND status='open' ORDER BY id DESC LIMIT 1");
                $st->execute([$uid]);
                $row = $st->fetch();
                if (!$row) {
                    // If this cashier's shift was closed moments ago, this request is
                    // most likely a RETRY after a slow/dropped connection swallowed
                    // the original success response — not a real failure. Say so
                    // instead of showing a scary, misleading error for something
                    // that actually already succeeded.
                    $recent = $db->prepare("SELECT * FROM cash_floats WHERE user_id=? AND status='closed' AND logout_time >= (CURRENT_TIMESTAMP - INTERVAL '5 minutes') ORDER BY id DESC LIMIT 1");
                    $recent->execute([$uid]);
                    $recentShift = $recent->fetch();
                    if ($recentShift) {
                        $voidLogStmt = $db->prepare("SELECT id, product_name, qty_voided, amount_voided, reason, created_at FROM void_logs WHERE voided_by=? AND created_at>=? AND created_at<=? ORDER BY created_at ASC");
                        $voidLogStmt->execute([$uid, $recentShift['login_time'], $recentShift['logout_time']]);
                        $shiftVoids = $voidLogStmt->fetchAll();

                        $dbDrv = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                        $chgCol = ($dbDrv === 'mysql') ? '`change`' : '"change"';
                        $txStmt = $db->prepare("SELECT order_ref, total, cash, {$chgCol}, created_at FROM transactions WHERE user_id=? AND created_at>=? AND created_at<=? ORDER BY created_at ASC");
                        $txStmt->execute([$uid, $recentShift['login_time'], $recentShift['logout_time']]);
                        $shiftTx = $txStmt->fetchAll();

                        $itemsStmt = $db->prepare("SELECT ti.product_name, SUM(ti.quantity) AS qty, SUM(ti.subtotal) AS revenue FROM transaction_items ti JOIN transactions t ON t.id = ti.transaction_id WHERE t.user_id=? AND t.created_at>=? AND t.created_at<=? GROUP BY ti.product_name ORDER BY qty DESC LIMIT 8");
                        $itemsStmt->execute([$uid, $recentShift['login_time'], $recentShift['logout_time']]);
                        $topItems = $itemsStmt->fetchAll();

                        $itemCountStmt = $db->prepare("SELECT COALESCE(SUM(ti.quantity),0) FROM transaction_items ti JOIN transactions t ON t.id = ti.transaction_id WHERE t.user_id=? AND t.created_at>=? AND t.created_at<=?");
                        $itemCountStmt->execute([$uid, $recentShift['login_time'], $recentShift['logout_time']]);
                        $totalItemsSold = (int)$itemCountStmt->fetchColumn();

                        json(true, [
                            'already_closed'    => true,
                            'cashier_name'      => $_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Cashier'),
                            'login_time'        => $recentShift['login_time'],
                            'logout_time'       => $recentShift['logout_time'],
                            'opening_float'     => (float)$recentShift['starting_float'],
                            'cash_sales'        => (float)$recentShift['cash_sales'],
                            'void_count'        => (int)$recentShift['total_void_count'],
                            'void_value'        => (float)$recentShift['total_void_value'],
                            'void_logs'         => $shiftVoids,
                            'expected_cash'     => (float)$recentShift['expected_cash'],
                            'closing_cash'      => (float)$recentShift['closing_cash'],
                            'variance'          => (float)$recentShift['variance'],
                            'transaction_count' => count($shiftTx),
                            'items_sold'        => $totalItemsSold,
                            'transactions'      => $shiftTx,
                            'top_items'         => $topItems,
                        ]);
                    }
                    json(false, null, 'No active shift found — nothing to close');
                }
                $closingCash = (float)($body['total'] ?? -1);
                $denoms = $body['denoms'] ?? [];
                if ($closingCash < 0) json(false, null, 'Enter a valid closing cash count');
                $cst = $db->prepare("SELECT COALESCE(SUM(total),0) FROM transactions WHERE user_id=? AND created_at>=?");
                $cst->execute([$uid, $row['login_time']]);
                $cashSales = (float)$cst->fetchColumn();
                // Post-sale voids handed cash back to buyers during this shift — that cash left
                // the drawer, so it comes OUT of the expected-cash figure (PART 2 formula).
                $vst = $db->prepare("SELECT COALESCE(SUM(amount_voided),0) val, COUNT(*) cnt FROM void_logs WHERE voided_by=? AND created_at>=?");
                $vst->execute([$uid, $row['login_time']]);
                $vrow = $vst->fetch();
                $voidValue = (float)$vrow['val'];
                $voidCount = (int)$vrow['cnt'];
                $expected = (float)$row['starting_float'] + $cashSales - $voidValue;
                $variance = round($closingCash - $expected, 2);
                $upd = $db->prepare("UPDATE cash_floats SET closing_cash=?, closing_denoms=?, logout_time=CURRENT_TIMESTAMP,
            cash_sales=?, expected_cash=?, variance=?, total_void_count=?, total_void_value=?, status='closed' WHERE id=?");
                $upd->execute([$closingCash, json_encode($denoms), $cashSales, $expected, $variance, $voidCount, $voidValue, $row['id']]);

                // ── Void audit trail for the printed end-of-shift receipt ──
                $voidLogStmt = $db->prepare("SELECT id, product_name, qty_voided, amount_voided, reason, created_at
            FROM void_logs WHERE voided_by=? AND created_at>=? ORDER BY created_at ASC");
                $voidLogStmt->execute([$uid, $row['login_time']]);
                $shiftVoids = $voidLogStmt->fetchAll();

                // ── Transaction detail for the printed end-of-shift receipt ──
                // (added so the closing receipt shows what was actually SOLD this
                // shift, not just the cash count — like a 7-Eleven Z-read tape)
                $dbDrv2 = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                $chgCol2 = ($dbDrv2 === 'mysql') ? '`change`' : '"change"';
                $txStmt = $db->prepare("SELECT order_ref, total, cash, {$chgCol2}, created_at
            FROM transactions WHERE user_id=? AND created_at>=? ORDER BY created_at ASC");
                $txStmt->execute([$uid, $row['login_time']]);
                $shiftTx = $txStmt->fetchAll();

                $itemsStmt = $db->prepare("SELECT ti.product_name, SUM(ti.quantity) AS qty, SUM(ti.subtotal) AS revenue
            FROM transaction_items ti JOIN transactions t ON t.id = ti.transaction_id
            WHERE t.user_id=? AND t.created_at>=?
            GROUP BY ti.product_name ORDER BY qty DESC LIMIT 8");
                $itemsStmt->execute([$uid, $row['login_time']]);
                $topItems = $itemsStmt->fetchAll();

                $itemCountStmt = $db->prepare("SELECT COALESCE(SUM(ti.quantity),0) FROM transaction_items ti
            JOIN transactions t ON t.id = ti.transaction_id WHERE t.user_id=? AND t.created_at>=?");
                $itemCountStmt->execute([$uid, $row['login_time']]);
                $totalItemsSold = (int)$itemCountStmt->fetchColumn();

                json(true, [
                    'cashier_name'    => $_SESSION['full_name'] ?? '',
                    'login_time'      => $row['login_time'],
                    'logout_time'     => date('Y-m-d H:i:s'),
                    'opening_float'   => (float)$row['starting_float'],
                    'cash_sales'      => $cashSales,
                    'void_count'      => $voidCount,
                    'void_value'      => $voidValue,
                    'void_logs'       => $shiftVoids,
                    'expected_cash'   => $expected,
                    'closing_cash'    => $closingCash,
                    'variance'        => $variance,
                    'transaction_count' => count($shiftTx),
                    'items_sold'      => $totalItemsSold,
                    'transactions'    => $shiftTx,
                    'top_items'       => $topItems,
                ]);
                break;

            case 'get_users':
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $guStmt = $db->prepare("SELECT id,username,full_name,role,email,created_at,last_login FROM users WHERE store_id=? ORDER BY created_at");
                $guStmt->execute([currentStoreId()]);
                json(true, $guStmt->fetchAll());
                break;

            case 'add_user':
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $u = trim($body['username'] ?? '');
                $p = $body['password'] ?? '';
                $n = trim($body['full_name'] ?? '');
                $em = trim($body['email'] ?? '') ?: null;
                $r2 = in_array($body['role'] ?? '', ['owner', 'staff']) ? $body['role'] : 'staff';
                if (!$u || !$p) json(false, null, 'Username and password required');
                try {
                    // New staff/co-owner accounts join the CREATING owner's store —
                    // Staff accounts start with account_status = 'PENDING' awaiting Super Admin review.
                    // Co-owners join with 'ACTIVE'.
                    $initialStatus = ($r2 === 'staff') ? 'PENDING' : 'ACTIVE';
                    $db->prepare("INSERT INTO users (username,password,full_name,role,email,store_id,account_status) VALUES (?,?,?,?,?,?,?)")
                        ->execute([$u, password_hash($p, PASSWORD_DEFAULT), $n, $r2, $em, currentStoreId(), $initialStatus]);
                    json(true, ['id' => lastInsertedId($db)]);
                } catch (PDOException $e) {
                    json(false, null, 'Username taken');
                }
                break;

            case 'delete_user':
                if ($role !== 'owner') json(false, null, 'Unauthorized');
                $id = (int)($body['id'] ?? 0);
                if ($id == $uid) json(false, null, 'Cannot delete yourself');
                // Verify this account actually belongs to the current store before
                // deleting — otherwise a guessed/leaked ID from another store could
                // let one owner delete another store's teammate.
                $duOwnCheck = $db->prepare("SELECT id FROM users WHERE id=? AND store_id=?");
                $duOwnCheck->execute([$id, currentStoreId()]);
                if (!$duOwnCheck->fetch()) json(false, null, 'User not found');
                $db->prepare("DELETE FROM users WHERE id=? AND store_id=?")->execute([$id, currentStoreId()]);
                json(true, ['ok' => true]);
                break;

            case 'change_password':
                $old = $body['old_password'] ?? '';
                $new = $body['new_password'] ?? '';
                if (strlen($new) < 6) json(false, null, 'Min 6 characters');
                $cur = $db->prepare("SELECT password FROM users WHERE id=?");
                $cur->execute([$uid]);
                $hash = $cur->fetchColumn();
                if (!password_verify($old, $hash)) json(false, null, 'Current password incorrect');
                $db->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
                json(true, ['ok' => true]);
                break;

            case 'update_email':
                $em = trim($body['email'] ?? '');
                if ($em && !filter_var($em, FILTER_VALIDATE_EMAIL)) json(false, null, 'Invalid email address');
                try {
                    $db->prepare("UPDATE users SET email=? WHERE id=?")->execute([$em ?: null, $uid]);
                    $_SESSION['email'] = $em;
                    json(true, ['ok' => true]);
                } catch (PDOException $e) {
                    json(false, null, 'That email is already in use');
                }
                break;

            case 'export_dataset':
                $edSid = currentStoreId();
                $edStmt = $db->prepare("SELECT t.*,u.username FROM transactions t LEFT JOIN users u ON t.user_id=u.id WHERE t.store_id=? ORDER BY t.created_at");
                $edStmt->execute([$edSid]);
                $txs = $edStmt->fetchAll();
                foreach ($txs as &$tx) {
                    $s = $db->prepare("SELECT * FROM transaction_items WHERE transaction_id=?");
                    $s->execute([$tx['id']]);
                    $tx['items'] = $s->fetchAll();
                }
                $prods = $db->query("SELECT p.id,p.name,p.description,p.price,p.quantity,p.total_sold,p.total_revenue,c.name category_name FROM products p LEFT JOIN categories c ON p.category_id=c.id")->fetchAll();
                json(true, ['exported_at' => date('c'), 'transactions' => $txs, 'products' => $prods]);
                break;

            case 'get_basket_analysis':
                // Apriori-style market basket analysis using transaction_items
                $minSupport = (float)($_GET['min_support'] ?? 0.05); // default 5%
                $minConf    = (float)($_GET['min_conf'] ?? 0.3);     // default 30%
                $limit      = (int)($_GET['limit'] ?? 20);

                // Get all transactions with their product lists
                $txStmt = $db->prepare("
            SELECT ti.transaction_id, ti.product_id, ti.product_name
            FROM transaction_items ti
            JOIN transactions t ON t.id=ti.transaction_id
            WHERE ti.product_id IS NOT NULL AND t.store_id=?
            ORDER BY ti.transaction_id
        ");
                $txStmt->execute([currentStoreId()]);
                $txRows = $txStmt->fetchAll();

                // Group into baskets: [tx_id => [product_id => product_name]]
                $baskets = [];
                foreach ($txRows as $row) {
                    $baskets[$row['transaction_id']][$row['product_id']] = $row['product_name'];
                }
                $totalTx = count($baskets);
                if ($totalTx < 2) {
                    json(true, ['rules' => [], 'total_transactions' => $totalTx, 'message' => 'Need at least 2 transactions for basket analysis']);
                    break;
                }

                // Count single item support
                $itemCount = [];
                $itemNames = [];
                foreach ($baskets as $items) {
                    foreach ($items as $pid => $pname) {
                        $itemCount[$pid] = ($itemCount[$pid] ?? 0) + 1;
                        $itemNames[$pid] = $pname;
                    }
                }

                // Frequent itemsets (pairs only — performant for small canteens)
                $pairCount = [];
                foreach ($baskets as $items) {
                    $ids = array_keys($items);
                    $n = count($ids);
                    for ($i = 0; $i < $n; $i++) {
                        for ($j = $i + 1; $j < $n; $j++) {
                            $a = $ids[$i];
                            $b = $ids[$j];
                            if ($a > $b) {
                                $tmp = $a;
                                $a = $b;
                                $b = $tmp;
                            } // canonical order
                            $key = $a . ',' . $b;
                            $pairCount[$key] = ($pairCount[$key] ?? 0) + 1;
                        }
                    }
                }

                // Generate association rules
                $rules = [];
                foreach ($pairCount as $key => $count) {
                    $sup = $count / $totalTx;
                    if ($sup < $minSupport) continue;
                    [$a, $b] = explode(',', $key);
                    $supA = $itemCount[$a] / $totalTx;
                    $supB = $itemCount[$b] / $totalTx;
                    // A→B
                    $confAB = $count / $itemCount[$a];
                    if ($confAB >= $minConf) {
                        $lift = $confAB / $supB;
                        $rules[] = [
                            'antecedent_id' => (int)$a,
                            'antecedent' => $itemNames[$a],
                            'consequent_id' => (int)$b,
                            'consequent' => $itemNames[$b],
                            'support' => round($sup, 4),
                            'confidence' => round($confAB, 4),
                            'lift' => round($lift, 4),
                            'co_occurrences' => $count
                        ];
                    }
                    // B→A
                    $confBA = $count / $itemCount[$b];
                    if ($confBA >= $minConf) {
                        $lift = $confBA / $supA;
                        $rules[] = [
                            'antecedent_id' => (int)$b,
                            'antecedent' => $itemNames[$b],
                            'consequent_id' => (int)$a,
                            'consequent' => $itemNames[$a],
                            'support' => round($sup, 4),
                            'confidence' => round($confBA, 4),
                            'lift' => round($lift, 4),
                            'co_occurrences' => $count
                        ];
                    }
                }

                // Sort by lift desc, then confidence
                usort($rules, function ($a, $b) {
                    if ($b['lift'] !== $a['lift']) return $b['lift'] <=> $a['lift'];
                    return $b['confidence'] <=> $a['confidence'];
                });

                json(true, ['rules' => array_slice($rules, 0, $limit), 'total_transactions' => $totalTx, 'total_rules' => count($rules)]);
                break;

            case 'get_ml_stores':
                // Powers the Forecast page's "Select Store" dropdown. Previously the
                // page had 4 hardcoded pills (BAR-01..BAR-04) plus a free-text
                // "Custom" field — that didn't match the real store IDs that were
                // actually trained in the ML API (21 stores across 7 categories), so
                // picking the wrong one silently forecasted for a model that may not
                // exist. This pulls the real list straight from the API.
                //
                // ?refresh=1 bypasses the 1-hour cache — used by the "Refresh"
                // button so a stale/incomplete list (e.g. cached during a Render
                // cold-start timeout) doesn't stick around for the full hour.
                $forceRefresh = !empty($_GET['refresh']);
                $mlStores = mlApiGet(
                    $db,
                    'https://pos-ml-api-johv.onrender.com/stores',
                    'ml_stores_list',
                    3600, // 1 hour cache — this list only changes when you retrain
                    $forceRefresh
                );

                if ($mlStores && isset($mlStores['stores']) && count($mlStores['stores'])) {
                    json(true, [
                        'stores' => $mlStores['stores'],
                        'source' => !empty($mlStores['_cached']) ? 'api-cached' : 'api',
                    ]);
                }

                // Fallback if the ML API is unreachable — keeps the dropdown usable.
                json(true, [
                    'stores' => [['store_id' => 'BAR-01', 'mae' => null, 'rmse' => null, 'mape' => null]],
                    'source' => 'local',
                    'message' => 'ML API unreachable — could not load the full store list.',
                ]);
                break;

            case 'get_forecast':
                // Single product quick forecast via pos-ml-api-johv.onrender.com
                // New API accepts: store_id + forecast_days
                $storeId     = trim($body['store_id']     ?? 'BAR-01');
                $period      = trim($body['period']        ?? 'daily');
                $forecastDays = $period === 'monthly' ? 30 : ($period === 'weekly' ? 7 : 1);
                $productName  = trim($body['product']      ?? '');
                $price        = (float)($body['price']     ?? 0);

                // Get current store stock + sales history for this product (used by API path too, and as offline fallback)
                $storeQ = 0;
                $prodId = null;
                $avg7d = 0;
                $avg30d = 0;
                $totalSold = 0;
                $txCount = 0;
                $fcSid = currentStoreId();
                if ($productName) {
                    $row = $db->prepare("SELECT id, store_quantity FROM products WHERE store_id=? AND name LIKE ? LIMIT 1");
                    $row->execute([$fcSid, '%' . $productName . '%']);
                    $pr = $row->fetch();
                    if ($pr) {
                        $prodId = $pr['id'];
                        $storeQ = (int)$pr['store_quantity'];
                        $s = $db->prepare("SELECT COALESCE(SUM(quantity),0) t, COUNT(DISTINCT transaction_id) c FROM transaction_items WHERE product_id=?");
                        $s->execute([$prodId]);
                        $sr = $s->fetch();
                        $totalSold = (int)$sr['t'];
                        $txCount = (int)$sr['c'];
                        // transaction_items has no created_at column of its own (only
                        // hour_of_day/day_of_week) — the timestamp lives on the parent
                        // transactions row, so we must JOIN to it. Querying ti.created_at
                        // directly throws "Unknown column" (SQLSTATE 42S22).
                        $a7 = $db->prepare("SELECT COALESCE(AVG(ti.quantity),0) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.product_id=? AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'");
                        $a7->execute([$prodId]);
                        $avg7d = (float)$a7->fetchColumn();
                        $a30 = $db->prepare("SELECT COALESCE(AVG(ti.quantity),0) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.product_id=? AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days'");
                        $a30->execute([$prodId]);
                        $avg30d = (float)$a30->fetchColumn();
                    }
                }

                // Try the ML API — cached + fast-failing (see mlApiCall). Cache key
                // includes store_id + forecast_days since that's what changes the result.
                $mlResult = mlApiCall(
                    $db,
                    'https://pos-ml-api-johv.onrender.com/forecast',
                    ['store_id' => $storeId, 'forecast_days' => $forecastDays],
                    'forecast_' . $storeId . '_' . $forecastDays,
                    300 // 5 min cache
                );

                if ($mlResult && isset($mlResult['forecast'])) {
                    // ── API path ──
                    $forecastArr  = $mlResult['forecast'] ?? [];
                    $totalSales   = array_sum(array_column($forecastArr, 'predicted_sales'));
                    // $totalSales is the STORE'S total predicted revenue across
                    // every product, not just this one — dividing it by only this
                    // product's price used to hugely overstate demand for any
                    // low-priced item (e.g. a ₱7 item against a ₱772 store-wide
                    // forecast implied ~110 units, no matter how that item actually
                    // sells). Ground this in the product's OWN historical daily
                    // rate instead (same trusted math as the offline fallback right
                    // below), and use the store forecast only as a bounded trend
                    // multiplier vs. the recent actual trailing daily revenue.
                    $recentRevStmt = $db->prepare(
                        "SELECT COALESCE(SUM(ti.subtotal),0) FROM transaction_items ti
                 JOIN transactions t ON t.id=ti.transaction_id
                 WHERE t.store_id=? AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'"
                    );
                    $recentRevStmt->execute([$fcSid]);
                    $recentRevenue = (float)$recentRevStmt->fetchColumn();
                    $recentDailyRevenue = $recentRevenue / 7;
                    $mlDailyRevenue = $forecastDays > 0 ? ($totalSales / $forecastDays) : $totalSales;
                    $trendFactor = $recentDailyRevenue > 0 ? max(0.5, min(2.0, $mlDailyRevenue / $recentDailyRevenue)) : 1.0;
                    $dailyRate = $avg7d > 0 ? $avg7d : ($avg30d > 0 ? $avg30d : ($txCount > 0 ? $totalSold / $txCount : 1));
                    $predictedQty = max(1, (int)round($dailyRate * $forecastDays * $trendFactor));
                    $restock      = max(0, $predictedQty - $storeQ);
                    json(true, [
                        'predicted_qty'   => $predictedQty,
                        'restock_suggest' => $restock,
                        'store_quantity'  => $storeQ,
                        'total_sales'     => $totalSales,
                        'forecast_days'   => $forecastDays,
                        'store_id'        => $storeId,
                        'period'          => $period,
                        'forecast'        => array_slice($forecastArr, 0, 7),
                        'source'          => !empty($mlResult['_cached']) ? 'api-cached' : 'api',
                    ]);
                }

                // ── OFFLINE / API-UNREACHABLE FALLBACK ──
                // Uses this product's own sales history so the Forecast page keeps
                // working even with no internet connection (e.g. running on a local
                // server / LAN with the ML API unreachable).
                $dailyRate = $avg7d > 0 ? $avg7d : ($avg30d > 0 ? $avg30d : ($txCount > 0 ? $totalSold / $txCount : 1));
                $mult = $forecastDays; // 1 / 7 / 30
                $predictedQty = max(1, (int)round($dailyRate * $mult));
                $restock = max(0, $predictedQty - $storeQ);
                json(true, [
                    'predicted_qty'   => $predictedQty,
                    'restock_suggest' => $restock,
                    'store_quantity'  => $storeQ,
                    'total_sales'     => $predictedQty * max($price, 0),
                    'forecast_days'   => $forecastDays,
                    'store_id'        => $storeId,
                    'period'          => $period,
                    'forecast'        => [],
                    'source'          => 'local',
                    'message'         => 'ML API unreachable — showing an estimate based on this product\'s own sales history.',
                ]);
                break;

            case 'get_forecast_all_periods':
                // Powers "Quick Single Forecast" on the Forecast page. Previously this
                // fired 3 SEPARATE external API calls (daily/weekly/monthly in
                // parallel) — each one slow/cold-starting on Render. This collapses
                // it into ONE call for the 30-day forecast, then derives daily (day 1),
                // weekly (days 1-7), and monthly (days 1-30) totals from that same
                // array — 3x fewer external round-trips, and it's covered by the
                // 5-minute cache too.
                $storeId     = trim($body['store_id']  ?? 'BAR-01');
                $productName = trim($body['product']   ?? '');
                $price       = (float)($body['price']  ?? 0);

                $storeQ = 0;
                $prodId = null;
                $avg7d = 0;
                $avg30d = 0;
                $totalSold = 0;
                $txCount = 0;
                $fapSid = currentStoreId();
                if ($productName) {
                    $row = $db->prepare("SELECT id, store_quantity FROM products WHERE store_id=? AND name LIKE ? LIMIT 1");
                    $row->execute([$fapSid, '%' . $productName . '%']);
                    $pr = $row->fetch();
                    if ($pr) {
                        $prodId = $pr['id'];
                        $storeQ = (int)$pr['store_quantity'];
                        $s = $db->prepare("SELECT COALESCE(SUM(quantity),0) t, COUNT(DISTINCT transaction_id) c FROM transaction_items WHERE product_id=?");
                        $s->execute([$prodId]);
                        $sr = $s->fetch();
                        $totalSold = (int)$sr['t'];
                        $txCount = (int)$sr['c'];
                        $a7 = $db->prepare("SELECT COALESCE(AVG(ti.quantity),0) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.product_id=? AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'");
                        $a7->execute([$prodId]);
                        $avg7d = (float)$a7->fetchColumn();
                        $a30 = $db->prepare("SELECT COALESCE(AVG(ti.quantity),0) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.product_id=? AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days'");
                        $a30->execute([$prodId]);
                        $avg30d = (float)$a30->fetchColumn();
                    }
                }

                $mlResult = mlApiCall(
                    $db,
                    'https://pos-ml-api-johv.onrender.com/forecast',
                    ['store_id' => $storeId, 'forecast_days' => 30],
                    'forecast_' . $storeId . '_30',
                    300
                );

                $buildPeriod = function (int $days) use ($price, $storeQ, $mlResult, $avg7d, $avg30d, $totalSold, $txCount, $db, $fapSid): array {
                    $dailyRate = $avg7d > 0 ? $avg7d : ($avg30d > 0 ? $avg30d : ($txCount > 0 ? $totalSold / $txCount : 1));
                    if ($mlResult && isset($mlResult['forecast'])) {
                        $slice = array_slice($mlResult['forecast'], 0, $days);
                        $sales = array_sum(array_column($slice, 'predicted_sales'));
                        // Same fix as get_forecast above: $sales is the whole
                        // store's predicted revenue, not just this product's — so
                        // it's used only as a bounded trend multiplier on this
                        // product's OWN historical daily rate, never divided
                        // straight by this one product's price.
                        static $recentDailyRevenue = null;
                        if ($recentDailyRevenue === null) {
                            $rdrStmt = $db->prepare(
                                "SELECT COALESCE(SUM(ti.subtotal),0) FROM transaction_items ti
                         JOIN transactions t ON t.id=ti.transaction_id
                         WHERE t.store_id=? AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'"
                            );
                            $rdrStmt->execute([$fapSid]);
                            $recentDailyRevenue = ((float)$rdrStmt->fetchColumn()) / 7;
                        }
                        $mlDailyRevenue = $days > 0 ? ($sales / $days) : $sales;
                        $trendFactor = $recentDailyRevenue > 0 ? max(0.5, min(2.0, $mlDailyRevenue / $recentDailyRevenue)) : 1.0;
                        $predictedQty = max(1, (int)round($dailyRate * $days * $trendFactor));
                        return [
                            'predicted_qty'   => $predictedQty,
                            'restock_suggest' => max(0, $predictedQty - $storeQ),
                            'source'          => !empty($mlResult['_cached']) ? 'api-cached' : 'api',
                        ];
                    }
                    $predictedQty = max(1, (int)round($dailyRate * $days));
                    return [
                        'predicted_qty'   => $predictedQty,
                        'restock_suggest' => max(0, $predictedQty - $storeQ),
                        'source'          => 'local',
                    ];
                };

                json(true, [
                    'daily'          => $buildPeriod(1),
                    'weekly'         => $buildPeriod(7),
                    'monthly'        => $buildPeriod(30),
                    'store_quantity' => $storeQ,
                    'message'        => (!$mlResult) ? 'ML API unreachable — showing estimates based on this product\'s own sales history.' : null,
                ]);
                break;

            case 'get_all_forecasts':
                // Fetch forecasts via pos-ml-api-johv.onrender.com — uses store_id + forecast_days
                $period      = trim($_GET['period'] ?? 'daily');
                $storeId     = trim($_GET['store_id'] ?? 'BAR-01');
                $forecastDays = $period === 'monthly' ? 30 : ($period === 'weekly' ? 7 : 1);

                // Also get per-product data for display (combine with ML store forecast,
                // and reused as-is for the offline fallback below)
                // NOTE: transaction_items has no created_at of its own (only
                // hour_of_day/day_of_week) — must JOIN to transactions for the
                // timestamp, or MySQL throws "Unknown column 'ti.created_at'"
                // (SQLSTATE 42S22), which is what was crashing this endpoint.
                $gafSid = currentStoreId();
                $prodsStmt = $db->prepare("SELECT p.id, p.name, p.price, p.store_quantity,
            c.name AS category_name,
            (SELECT COUNT(*) FROM transaction_items ti WHERE ti.product_id=p.id) AS tx_count,
            (SELECT COALESCE(SUM(ti.quantity),0) FROM transaction_items ti WHERE ti.product_id=p.id) AS total_sold,
            (SELECT COALESCE(AVG(ti.quantity),0) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.product_id=p.id AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days') AS avg_qty_7d,
            (SELECT COALESCE(AVG(ti.quantity),0) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.product_id=p.id AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days') AS avg_qty_30d
            FROM products p LEFT JOIN categories c ON p.category_id=c.id
            WHERE p.store_id=? AND (p.store_quantity > 0 OR (SELECT COUNT(*) FROM transaction_items ti WHERE ti.product_id=p.id) > 0)
            ORDER BY tx_count DESC LIMIT 20");
                $prodsStmt->execute([$gafSid]);
                $prods = $prodsStmt->fetchAll();

                // Call the new ML API — cached + fast-failing (see mlApiCall above).
                $mlResult = mlApiCall(
                    $db,
                    'https://pos-ml-api-johv.onrender.com/forecast',
                    ['store_id' => $storeId, 'forecast_days' => $forecastDays],
                    'forecast_' . $storeId . '_' . $forecastDays,
                    300 // 5 min cache — forecasts don't need to be more real-time than this
                );

                if ($mlResult && isset($mlResult['forecast'])) {
                    // ── API path ──
                    // Previously this split the ML API's STORE-LEVEL predicted
                    // revenue across products by "share of transaction count", then
                    // divided by each product's own price to back out a unit count.
                    // That's extremely unstable for low-priced items: a ₱7 product
                    // getting even a modest revenue share, divided by ₱7, produces a
                    // huge "predicted units" number that has nothing to do with how
                    // many units of THAT product actually tend to sell — which is
                    // exactly what made Total Predicted/Restock look wildly off.
                    //
                    // Fixed approach: predict each product's own units directly from
                    // ITS OWN recent daily sales rate — the same trusted math the
                    // offline fallback below already uses — then apply the ML API's
                    // store-wide forecast only as a bounded trend multiplier (up to
                    // 2x either direction) reflecting whether overall demand is
                    // predicted to run above or below the recent actual trailing
                    // average. This keeps every product's number grounded in its
                    // own real sell-through instead of a per-item price artifact.
                    $forecasts = [];
                    $mlForecast = $mlResult['forecast'] ?? [];
                    $totalPredictedSales = array_sum(array_column($mlForecast, 'predicted_sales'));

                    $recentRevStmt2 = $db->prepare(
                        "SELECT COALESCE(SUM(ti.subtotal),0) FROM transaction_items ti
                 JOIN transactions t ON t.id=ti.transaction_id
                 WHERE t.store_id=? AND t.created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'"
                    );
                    $recentRevStmt2->execute([$gafSid]);
                    $recentRevenue = (float)$recentRevStmt2->fetchColumn();
                    $recentDailyRevenue = $recentRevenue / 7;
                    $mlDailyRevenue = $forecastDays > 0 ? ($totalPredictedSales / $forecastDays) : $totalPredictedSales;
                    // Clamped so one noisy/cold-start ML prediction can't swing every
                    // product's restock number by more than 2x in either direction.
                    $trendFactor = $recentDailyRevenue > 0 ? max(0.5, min(2.0, $mlDailyRevenue / $recentDailyRevenue)) : 1.0;

                    foreach ($prods as $p) {
                        $avg7d  = (float)$p['avg_qty_7d'];
                        $avg30d = (float)$p['avg_qty_30d'];
                        $txCount = max(1, (int)$p['tx_count']);
                        $dailyRate = $avg7d > 0 ? $avg7d : ($avg30d > 0 ? $avg30d : ((float)$p['total_sold'] / $txCount));
                        $predictedQty = max(1, (int)round($dailyRate * $forecastDays * $trendFactor));
                        $storeQ       = (int)($p['store_quantity'] ?? 0);
                        $restock      = max(0, $predictedQty - $storeQ);
                        $forecasts[]  = [
                            'id'              => $p['id'],
                            'name'            => $p['name'],
                            'category'        => $p['category_name'] ?? '',
                            'price'           => $p['price'],
                            'store_quantity'  => $storeQ,
                            'predicted_qty'   => $predictedQty,
                            'restock_suggest' => $restock,
                            'period'          => $period,
                            'source'          => !empty($mlResult['_cached']) ? 'api-cached' : 'api',
                        ];
                    }
                    usort($forecasts, fn($a, $b) => $b['restock_suggest'] <=> $a['restock_suggest']);

                    // ── Ground the REVENUE CHART in actual historical revenue ──
                    // $totalPredictedSales above is still the raw external number —
                    // useful for computing $trendFactor (how demand is trending),
                    // but showing it directly as "Total Predicted" is what produced
                    // ₱772 predicted off of a single real ₱7 transaction: the
                    // external model has no idea what this store actually sold.
                    // Same fix as predicted_qty per-product: the chart's TOTAL is
                    // now $recentDailyRevenue × $forecastDays × $trendFactor — i.e.
                    // this store's own real trailing daily revenue, nudged up/down
                    // by the same bounded (0.5x–2x) trend factor. The external
                    // model's day-to-day SHAPE (its relative ups/downs) is kept and
                    // rescaled to that grounded total, so the line still reflects
                    // whatever weekday pattern the model saw — it just can't be the
                    // one setting the actual pesos anymore.
                    $groundedTotalPredictedSales = round($recentDailyRevenue * $forecastDays * $trendFactor, 2);
                    $mlRawForChart = array_slice($mlForecast, 0, 7);
                    $rawChartSum = array_sum(array_column($mlRawForChart, 'predicted_sales'));
                    if ($rawChartSum > 0) {
                        $scaleRatio = $groundedTotalPredictedSales / $rawChartSum;
                        $mlRawForChart = array_map(function ($d) use ($scaleRatio) {
                            $d['predicted_sales'] = round(((float)$d['predicted_sales']) * $scaleRatio, 2);
                            return $d;
                        }, $mlRawForChart);
                    } else {
                        // No shape to rescale (external model returned nothing usable)
                        // — fall back to an even split of the grounded total.
                        $evenShare = count($mlRawForChart) > 0 ? round($groundedTotalPredictedSales / count($mlRawForChart), 2) : 0;
                        $mlRawForChart = array_map(function ($d) use ($evenShare) {
                            $d['predicted_sales'] = $evenShare;
                            return $d;
                        }, $mlRawForChart);
                    }
                    $totalPredictedSales = $groundedTotalPredictedSales;

                    // ── Zero the REVENUE CHART (only) when this period has no
                    // actual transactions yet ──
                    // If the period being viewed (Daily = today, Weekly = trailing
                    // 7 days, Monthly = trailing 30 days — same rolling-window
                    // convention used elsewhere in Sales/Analytics) has zero
                    // transactions, show a flat zero line rather than any
                    // extrapolated number — there's nothing yet to extrapolate
                    // from. This does NOT touch predicted_qty/restock_suggest
                    // above — those stay grounded in each product's own historical
                    // sales rate regardless of what happened in the currently-
                    // viewed period.
                    $ptcStmt = $db->prepare(
                        "SELECT COUNT(*) FROM transactions WHERE store_id=? AND created_at >= CURRENT_TIMESTAMP - INTERVAL '$forecastDays days'"
                    );
                    $ptcStmt->execute([$gafSid]);
                    $periodTxCount = (int)$ptcStmt->fetchColumn();
                    if ($periodTxCount === 0) {
                        $totalPredictedSales = 0;
                        $mlRawForChart = array_map(function ($d) {
                            $d['predicted_sales'] = 0;
                            return $d;
                        }, $mlRawForChart);
                    }

                    json(true, [
                        'forecasts'       => $forecasts,
                        'period'          => $period,
                        'count'           => count($forecasts),
                        'store_id'        => $storeId,
                        'ml_forecast_raw' => $mlRawForChart,
                        'total_predicted_sales' => $totalPredictedSales,
                        'source'          => !empty($mlResult['_cached']) ? 'api-cached' : 'api',
                        'no_period_transactions' => $periodTxCount === 0,
                    ]);
                }

                // ── OFFLINE / API-UNREACHABLE FALLBACK ──
                // Predicts each product independently from its own sales history
                // (7-day average preferred, then 30-day, then lifetime average),
                // so Forecast keeps working with no internet connection at all.
                $forecasts = [];
                foreach ($prods as $p) {
                    $avg7d  = (float)$p['avg_qty_7d'];
                    $avg30d = (float)$p['avg_qty_30d'];
                    $txCount = max(1, (int)$p['tx_count']);
                    $dailyRate = $avg7d > 0 ? $avg7d : ($avg30d > 0 ? $avg30d : ((float)$p['total_sold'] / $txCount));
                    $predictedQty = max(1, (int)round($dailyRate * $forecastDays));
                    $storeQ  = (int)($p['store_quantity'] ?? 0);
                    $restock = max(0, $predictedQty - $storeQ);
                    $forecasts[] = [
                        'id'              => $p['id'],
                        'name'            => $p['name'],
                        'category'        => $p['category_name'] ?? '',
                        'price'           => $p['price'],
                        'store_quantity'  => $storeQ,
                        'total_sold'      => (int)$p['total_sold'],
                        'predicted_qty'   => $predictedQty,
                        'restock_suggest' => $restock,
                        'period'          => $period,
                        'source'          => 'local',
                    ];
                }
                usort($forecasts, fn($a, $b) => $b['restock_suggest'] <=> $a['restock_suggest']);
                json(true, [
                    'forecasts'   => $forecasts,
                    'period'      => $period,
                    'count'       => count($forecasts),
                    'store_id'    => $storeId,
                    'source'      => 'local',
                    'message'     => 'ML API unreachable — showing estimates based on each product\'s own sales history.',
                ]);
                break;

            case 'get_ml_basket_analysis':
                // Market Basket Analysis via pos-ml-api-johv.onrender.com /recommend endpoint
                // We send current top-selling products as "cart" to get cross-sell associations
                $topStmt = $db->prepare("
            SELECT ti.product_name, COUNT(*) as freq
            FROM transaction_items ti
            JOIN transactions t ON t.id=ti.transaction_id
            WHERE ti.product_id IS NOT NULL AND t.store_id=?
            GROUP BY ti.product_name
            ORDER BY freq DESC LIMIT 5
        ");
                $topStmt->execute([currentStoreId()]);
                $topItems = $topStmt->fetchAll();

                if (empty($topItems)) {
                    json(true, ['rules' => [], 'message' => 'No transaction data available for ML basket analysis']);
                    break;
                }

                $cartItems = array_column($topItems, 'product_name');
                $topN      = (int)($_GET['top_n'] ?? 5);

                $result = mlApiCall(
                    $db,
                    'https://pos-ml-api-johv.onrender.com/recommend',
                    ['cart_items' => $cartItems, 'top_n' => $topN],
                    'basket_' . md5(implode(',', $cartItems)) . '_' . $topN,
                    300
                );

                if ($result) {
                    json(true, array_merge($result, ['cart_used' => $cartItems, 'source' => !empty($result['_cached']) ? 'api-cached' : 'api']));
                }
                // Fast fail — no slow hang, just report unreachable (this endpoint is
                // not on the main UI critical path; get_combo_recommendations below
                // has the full local fallback used by the Analytics page).
                json(false, null, 'ML API unreachable or slow right now — please try again shortly.');
                break;

            case 'get_combo_recommendations':
                // Product combo recommendations based on transactional patterns
                // Gets cart items from request, or falls back to top sellers
                $cartItems = [];
                if (!empty($body['cart_items'])) {
                    $cartItems = (array)$body['cart_items'];
                } elseif (!empty($_GET['cart_items'])) {
                    $cartItems = array_filter(array_map('trim', explode(',', $_GET['cart_items'])));
                }

                if (empty($cartItems)) {
                    // Fallback: use top 3 sellers
                    $topStmt2 = $db->prepare("
                SELECT ti.product_name FROM transaction_items ti
                JOIN transactions t ON t.id=ti.transaction_id
                WHERE ti.product_id IS NOT NULL AND t.store_id=?
                GROUP BY ti.product_name ORDER BY COUNT(*) DESC LIMIT 3
            ");
                    $topStmt2->execute([currentStoreId()]);
                    $topRows = $topStmt2->fetchAll();
                    $cartItems = array_column($topRows, 'product_name');
                }

                if (empty($cartItems)) {
                    json(true, ['recommendations' => [], 'combos' => [], 'message' => 'No products available for combo analysis']);
                    break;
                }

                $topN = (int)($body['top_n'] ?? $_GET['top_n'] ?? 3);

                // Try the ML API — cached + fast-failing (see mlApiCall above).
                $result = mlApiCall(
                    $db,
                    'https://pos-ml-api-johv.onrender.com/recommend',
                    ['cart_items' => $cartItems, 'top_n' => $topN],
                    'combo_' . md5(implode(',', $cartItems)) . '_' . $topN,
                    300
                );

                if ($result) {
                    json(true, array_merge($result, ['based_on' => $cartItems, 'source' => !empty($result['_cached']) ? 'api-cached' : 'api']));
                }

                // ── OFFLINE / API-UNREACHABLE FALLBACK ──
                // Computes real co-purchase pairs from local transaction history
                // (same idea as the local Apriori used in Market Basket Analysis),
                // so Combo Recommendations still work with no internet connection.
                $txStmt3 = $db->prepare("SELECT ti.transaction_id, ti.product_id, ti.product_name
            FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id
            WHERE ti.product_id IS NOT NULL AND t.store_id=?
            ORDER BY ti.transaction_id");
                $txStmt3->execute([currentStoreId()]);
                $txRows = $txStmt3->fetchAll();
                $baskets = [];
                foreach ($txRows as $row) {
                    $baskets[$row['transaction_id']][$row['product_id']] = $row['product_name'];
                }
                $totalTx = count($baskets);
                if ($totalTx < 2) {
                    json(true, [
                        'combos' => [],
                        'recommendations' => [],
                        'source' => 'local',
                        'message' => 'Need more transaction history to compute combos offline.'
                    ]);
                    break;
                }

                $pairCount = [];
                foreach ($baskets as $items) {
                    $ids = array_keys($items);
                    $n = count($ids);
                    for ($i = 0; $i < $n; $i++) {
                        for ($j = $i + 1; $j < $n; $j++) {
                            $a = $ids[$i];
                            $b = $ids[$j];
                            if ($a > $b) {
                                $tmp = $a;
                                $a = $b;
                                $b = $tmp;
                            }
                            $key = $a . ',' . $b;
                            $pairCount[$key] = ($pairCount[$key] ?? 0) + 1;
                        }
                    }
                }
                arsort($pairCount);

                // Prefer pairs that involve one of the requested cart items, if any match
                $cartLower = array_map('strtolower', $cartItems);
                $allNames = [];
                foreach ($baskets as $items) {
                    foreach ($items as $pid => $pname) {
                        $allNames[$pid] = $pname;
                    }
                }

                $combos = [];
                foreach (array_slice($pairCount, 0, max($topN, 6), true) as $key => $count) {
                    [$a, $b] = explode(',', $key);
                    $nameA = $allNames[$a] ?? 'Unknown';
                    $nameB = $allNames[$b] ?? 'Unknown';
                    $combos[] = [
                        'item_a'          => $nameA,
                        'item_b'          => $nameB,
                        'label'           => $nameA . ' + ' . $nameB,
                        'co_occurrences'  => $count,
                        'frequency'       => round($count / $totalTx * 100, 1),
                    ];
                }

                json(true, [
                    'combos'         => $combos,
                    'recommendations' => $combos,
                    'based_on'       => $cartItems,
                    'source'         => 'local',
                    'total_transactions' => $totalTx,
                    'message'        => 'ML API unreachable — showing combos computed from your own sales history.',
                ]);
                break;

            // ── POST-SALE PARTIAL VOID FEATURE ──
            // PART 1 STEP 2: quick password check used by the frontend to gate the
            // "Modify/Void Item" screen before it even shows the item picker. This is
            // a UX convenience only — void_item below re-verifies the password itself
            // on the actual write, so this endpoint can never be relied on alone.
            case 'verify_pin':
                $password = (string)($body['password'] ?? '');
                // Admin-only gate: a cashier's own correct password must be rejected
                // here — only a password belonging to a role='owner' account passes.
                if (!verifyAdminPassword($db, $password)) json(false, null, 'Incorrect password — void not authorized');
                json(true, ['ok' => true]);
                break;

            // PART 1 STEPS 3-7: void/reduce a specific line item on an already-closed
            // sale. Recalculates the order, refunds inventory, writes a permanent
            // audit log row, and returns everything the frontend needs to show the
            // "Cash Due to Customer" summary and print an updated receipt.
            case 'void_item':
                $txId    = (int)($body['transaction_id'] ?? 0);
                $itemId  = (int)($body['item_id'] ?? 0);
                $voidQty = (int)($body['qty'] ?? 0);
                $password = (string)($body['password'] ?? '');
                $reason  = trim((string)($body['reason'] ?? '')) ?: 'Customer request';
                if (!$txId || !$itemId || $voidQty < 1) json(false, null, 'Invalid void request');

                // SECURITY VERIFICATION (PART 1 STEP 2) — re-check server-side before
                // any write happens, regardless of what verify_pin already said
                // client-side. Admin-only: the acting cashier's own password is
                // explicitly rejected — only a role='owner' account's password
                // authorizes the void. An already-logged-in admin passes seamlessly
                // since their own password matches one of the owner accounts checked.
                if (!verifyAdminPassword($db, $password)) json(false, null, 'Incorrect password — void not authorized');

                $itemStmt = $db->prepare("SELECT ti.* FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.id=? AND ti.transaction_id=? AND t.store_id=?");
                $itemStmt->execute([$itemId, $txId, currentStoreId()]);
                $item = $itemStmt->fetch();
                if (!$item) json(false, null, 'Line item not found on this order');

                // NOTE: the shift-lock restriction that used to sit here (blocking
                // voids against an already-closed/Z-Read shift) has been removed.
                // Every void action now requires verifyAdminPassword() above to
                // succeed first — since only an admin account can authorize a void
                // at all, that admin authorization is itself the override for
                // acting on a closed shift. Admins must be able to complete a void
                // seamlessly without being blocked by this secondary restriction.

                $remaining = (int)$item['quantity'] - (int)$item['voided_qty'];
                if ($voidQty > $remaining) json(false, null, 'Cannot void more than the remaining quantity (' . $remaining . ' left on this line)');

                $amount = round((float)$item['price'] * $voidQty, 2);

                $db->beginTransaction();
                try {
                    // ITEM REMOVAL + AUTOMATIC RECALCULATION (PART 1 STEPS 3-4)
                    $db->prepare("UPDATE transaction_items SET voided_qty = voided_qty + ? WHERE id=?")->execute([$voidQty, $itemId]);
                    $db->prepare("UPDATE transactions SET voided_total = voided_total + ? WHERE id=?")->execute([$amount, $txId]);
                    // INVENTORY (PART 1 STEP 7) — put the removed item back into active stock
                    // and unwind its contribution to the product's sold/revenue counters.
                    if ($item['product_id']) {
                        // store_quantity restored alongside quantity — keeps Warehouse's
                        // Low/Out/Expiring/Expired filters (keyed off store_quantity) accurate.
                        $db->prepare("UPDATE products SET quantity = quantity + ?, store_quantity = store_quantity + ?, total_sold = GREATEST(0, total_sold - ?), total_revenue = GREATEST(0, total_revenue - ?) WHERE id=?")
                            ->execute([$voidQty, $voidQty, $voidQty, $amount, $item['product_id']]);
                    }
                    // PERMANENT AUDIT LOG (PART 1 STEP 7)
                    $db->prepare("INSERT INTO void_logs (transaction_id,transaction_item_id,product_id,product_name,unit_price,qty_voided,amount_voided,reason,voided_by) VALUES (?,?,?,?,?,?,?,?,?)")
                        ->execute([$txId, $itemId, $item['product_id'] ?: null, $item['product_name'], $item['price'], $voidQty, $amount, $reason, $uid]);
                    $voidId = lastInsertedId($db);
                    $db->commit();
                } catch (Exception $e) {
                    $db->rollBack();
                    json(false, null, 'Void failed: ' . $e->getMessage());
                }

                // Updated order snapshot for the reprinted receipt (PART 1 STEP 6)
                $txStmt = $db->prepare("SELECT t.*, u.full_name AS cashier FROM transactions t LEFT JOIN users u ON t.user_id=u.id WHERE t.id=?");
                $txStmt->execute([$txId]);
                $tx = $txStmt->fetch();
                $itemsStmt = $db->prepare("SELECT * FROM transaction_items WHERE transaction_id=?");
                $itemsStmt->execute([$txId]);
                $tx['items'] = $itemsStmt->fetchAll();
                $tx['net_total'] = round((float)$tx['total'] - (float)$tx['voided_total'], 2);

                json(true, [
                    'void_id'              => (int)$voidId,
                    'voided_qty'           => $voidQty,
                    'voided_amount'        => $amount,
                    'cash_due_to_customer' => $amount, // FINANCIAL PAYBACK SUMMARY (PART 1 STEP 5) — this POS is cash-only
                    'transaction'          => $tx,
                ]);
                break;

            // ── WHOLE-ORDER VOID FEATURE (Sales History "Void Order" button) ──
            // Step 2 of the modal: cashier types an order code and hits Verify. This
            // looks the order up directly by its code instead of making them scroll
            // through the history list, and returns just enough to render the
            // confirmation summary (item count, total, cashier) in the Payment
            // Receipt style before anything is changed.
            case 'find_order_by_ref':
                $ref = strtoupper(trim((string)($body['order_ref'] ?? $_GET['order_ref'] ?? '')));
                if (!$ref) json(false, null, 'Enter an order code');
                $stmt = $db->prepare("SELECT t.*, u.full_name AS cashier FROM transactions t LEFT JOIN users u ON t.user_id=u.id WHERE t.order_ref=? AND t.store_id=?");
                $stmt->execute([$ref, currentStoreId()]);
                $tx = $stmt->fetch();
                if (!$tx) json(false, null, 'No order found with code "' . $ref . '"');
                if (($tx['status'] ?? 'completed') === 'VOIDED') json(false, null, 'Order ' . $ref . ' has already been voided');
                $itemsStmt = $db->prepare("SELECT * FROM transaction_items WHERE transaction_id=?");
                $itemsStmt->execute([$tx['id']]);
                $items = $itemsStmt->fetchAll();
                $itemCount = (int)array_sum(array_column($items, 'quantity'));
                json(true, [
                    'id'         => (int)$tx['id'],
                    'order_ref'  => $tx['order_ref'],
                    'cashier'    => $tx['cashier'] ?: 'Unknown',
                    'total'      => (float)$tx['total'],
                    'net_total'  => round((float)$tx['total'] - (float)$tx['voided_total'], 2),
                    'item_count' => $itemCount,
                    'created_at' => $tx['created_at'],
                    'items'      => $items,
                ]);
                break;

            // Step 4: password-gated, voids the ENTIRE order in one action (as
            // opposed to void_item above, which only removes one line). Reuses the
            // exact same server-side password re-check and shift-lock rule as
            // void_item so a retroactive void can never slip through a different
            // door once a shift's Z-Read has already been printed.
            case 'void_order':
                $txId     = (int)($body['transaction_id'] ?? 0);
                $password = (string)($body['password'] ?? '');
                $reason   = trim((string)($body['reason'] ?? '')) ?: 'Whole order voided by cashier';
                if (!$txId) json(false, null, 'Invalid order');

                // Admin-only gate: a cashier's own correct password must be
                // rejected — only a role='owner' account's password authorizes this.
                if (!verifyAdminPassword($db, $password)) json(false, null, 'Incorrect password — void not authorized');

                $txStmt = $db->prepare("SELECT * FROM transactions WHERE id=? AND store_id=?");
                $txStmt->execute([$txId, currentStoreId()]);
                $tx = $txStmt->fetch();
                if (!$tx) json(false, null, 'Order not found');
                if (($tx['status'] ?? 'completed') === 'VOIDED') json(false, null, 'This order has already been voided');

                // NOTE: the shift-lock restriction (blocking voids against an
                // already-closed/Z-Read shift) has been removed here too — admin
                // authorization above is now the override, so a verified admin can
                // void an order seamlessly regardless of the shift's status.

                $itemsStmt = $db->prepare("SELECT * FROM transaction_items WHERE transaction_id=?");
                $itemsStmt->execute([$txId]);
                $items = $itemsStmt->fetchAll();
                $refundAmount = round((float)$tx['total'] - (float)$tx['voided_total'], 2); // net amount actually being handed back

                $db->beginTransaction();
                try {
                    foreach ($items as $item) {
                        $remainingQty = (int)$item['quantity'] - (int)$item['voided_qty'];
                        if ($remainingQty <= 0) continue;
                        $amount = round((float)$item['price'] * $remainingQty, 2);
                        $db->prepare("UPDATE transaction_items SET voided_qty = quantity WHERE id=?")->execute([$item['id']]);
                        if ($item['product_id']) {
                            $db->prepare("UPDATE products SET quantity = quantity + ?, store_quantity = store_quantity + ?, total_sold = GREATEST(0, total_sold - ?), total_revenue = GREATEST(0, total_revenue - ?) WHERE id=?")
                                ->execute([$remainingQty, $remainingQty, $remainingQty, $amount, $item['product_id']]);
                        }
                        $db->prepare("INSERT INTO void_logs (transaction_id,transaction_item_id,product_id,product_name,unit_price,qty_voided,amount_voided,reason,voided_by) VALUES (?,?,?,?,?,?,?,?,?)")
                            ->execute([$txId, $item['id'], $item['product_id'] ?: null, $item['product_name'], $item['price'], $remainingQty, $amount, $reason, $uid]);
                    }
                    $db->prepare("UPDATE transactions SET voided_total = total, status='VOIDED' WHERE id=?")->execute([$txId]);
                    $db->commit();
                } catch (Exception $e) {
                    $db->rollBack();
                    json(false, null, 'Void failed: ' . $e->getMessage());
                }

                json(true, [
                    'order_ref'            => $tx['order_ref'],
                    'voided_amount'        => $refundAmount,
                    'cash_due_to_customer' => $refundAmount,
                ]);
                break;

            // ── GRANULAR MULTI-ITEM VOID (Void Order modal, line-item selector) ──
            // Replaces the all-or-nothing void_order above as the modal's primary
            // action: the cashier checks specific line items (and, per line, how
            // many units of that line) instead of only being able to cancel the
            // whole order. Admin password required — same verifyAdminPassword()
            // gate as everywhere else, so a cashier's own password is always
            // rejected. If every line ends up fully voided as a result, the order
            // is automatically marked status='VOIDED' too, so the two flows stay
            // in sync with each other (a fully-voided-by-line order looks exactly
            // like a whole-order void everywhere else in the app).
            case 'void_order_items':
                $txId     = (int)($body['transaction_id'] ?? 0);
                $password = (string)($body['password'] ?? '');
                $reason   = trim((string)($body['reason'] ?? '')) ?: 'Partial order void by cashier';
                $selected = is_array($body['items'] ?? null) ? $body['items'] : [];
                if (!$txId) json(false, null, 'Invalid order');
                if (!$selected) json(false, null, 'Select at least one item to void');

                if (!verifyAdminPassword($db, $password)) json(false, null, 'Incorrect password — void not authorized');

                $txStmt = $db->prepare("SELECT * FROM transactions WHERE id=? AND store_id=?");
                $txStmt->execute([$txId, currentStoreId()]);
                $tx = $txStmt->fetch();
                if (!$tx) json(false, null, 'Order not found');
                if (($tx['status'] ?? 'completed') === 'VOIDED') json(false, null, 'This order has already been voided');

                // NOTE: shift-lock removed (see void_item/void_order) — an admin's
                // successful password check above is now the override that lets a
                // void proceed regardless of whether the shift has been closed.

                // Load every line on this order once, keyed by item id — used both
                // to validate the requested quantities and, after the loop, to
                // decide whether the whole order just became fully voided.
                $allItemsStmt = $db->prepare("SELECT * FROM transaction_items WHERE transaction_id=?");
                $allItemsStmt->execute([$txId]);
                $allItemsById = [];
                foreach ($allItemsStmt->fetchAll() as $row) {
                    $allItemsById[(int)$row['id']] = $row;
                }

                // Validate every requested line BEFORE writing anything, so a bad
                // request (wrong item id, qty too high) can't partially apply.
                $toVoid = [];
                foreach ($selected as $sel) {
                    $itemId = (int)($sel['item_id'] ?? 0);
                    $qty    = (int)($sel['qty'] ?? 0);
                    if (!$itemId || !isset($allItemsById[$itemId])) json(false, null, 'One of the selected items does not belong to this order');
                    $item = $allItemsById[$itemId];
                    $remaining = (int)$item['quantity'] - (int)$item['voided_qty'];
                    if ($qty < 1) json(false, null, 'Void quantity must be at least 1 for "' . $item['product_name'] . '"');
                    if ($qty > $remaining) json(false, null, 'Cannot void ' . $qty . ' of "' . $item['product_name'] . '" — only ' . $remaining . ' remaining');
                    $toVoid[$itemId] = $qty;
                }

                $totalVoided = 0.0;
                $db->beginTransaction();
                try {
                    foreach ($toVoid as $itemId => $qty) {
                        $item = $allItemsById[$itemId];
                        $amount = round((float)$item['price'] * $qty, 2);
                        $db->prepare("UPDATE transaction_items SET voided_qty = voided_qty + ? WHERE id=?")->execute([$qty, $itemId]);
                        if ($item['product_id']) {
                            $db->prepare("UPDATE products SET quantity = quantity + ?, store_quantity = store_quantity + ?, total_sold = GREATEST(0, total_sold - ?), total_revenue = GREATEST(0, total_revenue - ?) WHERE id=?")
                                ->execute([$qty, $qty, $qty, $amount, $item['product_id']]);
                        }
                        $db->prepare("INSERT INTO void_logs (transaction_id,transaction_item_id,product_id,product_name,unit_price,qty_voided,amount_voided,reason,voided_by) VALUES (?,?,?,?,?,?,?,?,?)")
                            ->execute([$txId, $itemId, $item['product_id'] ?: null, $item['product_name'], $item['price'], $qty, $amount, $reason, $uid]);
                        $totalVoided += $amount;
                        // keep the in-memory copy in sync so the "fully voided?" check below is accurate
                        $allItemsById[$itemId]['voided_qty'] = (int)$item['voided_qty'] + $qty;
                    }
                    $db->prepare("UPDATE transactions SET voided_total = voided_total + ? WHERE id=?")->execute([$totalVoided, $txId]);

                    // If every single line is now fully voided, the order as a whole
                    // is effectively voided too — mark it so, keeping this flow and
                    // the whole-order void flow visually identical everywhere else.
                    $allFullyVoided = true;
                    foreach ($allItemsById as $row) {
                        if ((int)$row['voided_qty'] < (int)$row['quantity']) {
                            $allFullyVoided = false;
                            break;
                        }
                    }
                    if ($allFullyVoided) {
                        $db->prepare("UPDATE transactions SET status='VOIDED' WHERE id=?")->execute([$txId]);
                    }
                    $db->commit();
                } catch (Exception $e) {
                    $db->rollBack();
                    json(false, null, 'Void failed: ' . $e->getMessage());
                }

                // Return the FULL, up-to-date item list (not just the ones just
                // voided) so the frontend can print a complete receipt showing
                // remaining active items alongside voided ones in one pass.
                $freshItemsStmt = $db->prepare("SELECT * FROM transaction_items WHERE transaction_id=?");
                $freshItemsStmt->execute([$txId]);
                $freshItems = $freshItemsStmt->fetchAll();
                $freshTxStmt = $db->prepare("SELECT * FROM transactions WHERE id=?");
                $freshTxStmt->execute([$txId]);
                $freshTx = $freshTxStmt->fetch();

                json(true, [
                    'order_ref'            => $freshTx['order_ref'],
                    'status'               => $freshTx['status'],
                    'voided_amount'        => round($totalVoided, 2),
                    'cash_due_to_customer' => round($totalVoided, 2),
                    'net_total'            => round((float)$freshTx['total'] - (float)$freshTx['voided_total'], 2),
                    'items'                => $freshItems,
                ]);
                break;

            default:
                json(false, null, 'Unknown action');
        }
    } catch (\Throwable $e) {
        // Log the full detail server-side (check InfinityFree's error_log
        // file in your file manager if you need the file/line too).
        error_log('[API ERROR] action=' . $action . ' : ' . $e->getMessage()
            . ' @ ' . $e->getFile() . ':' . $e->getLine());
        // Sanitize internal database/PDO errors to prevent disclosing schema details or credentials
        $msg = $e->getMessage();
        if (stripos($msg, 'SQLSTATE') !== false || stripos($msg, 'PDO') !== false || stripos($msg, 'postgres') !== false || stripos($msg, 'connection') !== false) {
            json(false, null, 'A database error occurred. Please try again.');
        }
        json(false, null, 'Server error: ' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'));
    }
}

// ═══════════════════════════════════════════════════
//  AUTH ACTIONS
// ═══════════════════════════════════════════════════
// Guests with no explicit ?page= land on the public Landing page (image 1
// of the site) instead of being bounced straight to the Login form —
// that's the "front door" for anyone who isn't signed in yet. A logged-in
// user hitting the bare URL still goes straight to their Dashboard, since
// they don't need the marketing/how-it-works page anymore.
$page = $_GET['page'] ?? (loggedIn() ? 'dashboard' : 'landing');
$loginError = '';

// PERFORMANCE FIX: installDB() runs ~100 CREATE/ALTER TABLE statements —
// each one a network round-trip to Supabase. Running that on literally
// every page view and every API call (as this used to do) is why the site
// was slow: a page that only needs one query was paying for a hundred
// extra ones first. The schema only actually changes when this code is
// deployed with new tables/columns, not on every visitor — so we compare
// the version already recorded in the database against SCHEMA_VERSION
// (defined above) and only pay the full installDB() cost when they differ:
// once ever on a fresh database, and once again right after any future
// deploy that bumps SCHEMA_VERSION. Every other request just does one
// cheap read instead of a hundred writes.
// PERFORMANCE FIX: this schema check was a full DB round-trip on every
// single page click (nav, dashboard, products, everything). The schema
// only ever changes right after a deploy, so once we've confirmed it's
// current for THIS session, remember that in $_SESSION and skip the
// query entirely until the version number changes or the session ends.
if (($_SESSION['schema_ok_version'] ?? null) !== SCHEMA_VERSION) {
    try {
        $db = db();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $installedVersion = null;
            try {
                $installedVersion = $db->query("SELECT version FROM schema_meta WHERE id = 1")->fetchColumn();
            } catch (Exception $e) {
                // schema_meta doesn't exist yet — this is a brand-new database.
                $installedVersion = null;
            }
            if ($installedVersion === null || (int)$installedVersion !== SCHEMA_VERSION) {
                installDB();
            }
        }
        $_SESSION['schema_ok_version'] = SCHEMA_VERSION;
    } catch (Exception $e) { /* silent — will show on login page if DB is broken */
    }
}

// Fetch shop settings ONCE per page load, server-side, so the shop name is
// consistent EVERYWHERE it's rendered — browser tab title, nav logo, and
// printed receipts. Pre-login pages (Login/Signup/Forgot/Reset) show a
// neutral, generic "ProCast" identity — there's no "current store" yet
// before someone's logged in, and different accounts belong to entirely
// different stores now, so showing any one store's branding there wouldn't
// make sense. Once logged in, this loads THAT user's own store's settings.
$storeSettings = [
    'shop_name' => 'ProCast',
    'currency' => '₱',
    'tax_rate' => '0',
    'shop_address' => '',
    'shop_tin' => '',
    'terminal_id' => 'POS-01',
    'shop_logo' => ''
];
if (loggedIn()) {
    // PERFORMANCE FIX: settings barely ever change, but were being
    // re-fetched from Supabase on every single nav click. Cache them in
    // the session per store, and only hit the DB again once per session
    // (or right after save_settings/upload_shop_logo/remove_shop_logo,
    // which explicitly clear this cache below).
    $settingsCacheKey = 'store_settings_' . currentStoreId();
    if (isset($_SESSION[$settingsCacheKey])) {
        $storeSettings = $_SESSION[$settingsCacheKey];
    } else {
        try {
            $isMy = (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql');
            $kCol = $isMy ? '`key`' : 'key';
            $stmt = db()->prepare("SELECT {$kCol},value FROM settings WHERE store_id=?");
            $stmt->execute([currentStoreId()]);
            foreach ($stmt as $row) {
                $storeSettings[$row['key']] = $row['value'];
            }
            if (in_array(trim($storeSettings['shop_name'] ?? ''), ['PANGGA STORE', 'PANGGA POS', 'POS SYSTEM', ''], true)) {
                $storeSettings['shop_name'] = 'ProCast';
            }
            $_SESSION[$settingsCacheKey] = $storeSettings;
        } catch (Exception $e) { /* DB not ready yet on a very first load — defaults above are fine */
        }
    }
}
if (in_array(trim($storeSettings['shop_name'] ?? ''), ['PANGGA STORE', 'PANGGA POS', 'POS SYSTEM', ''], true)) {
    $storeSettings['shop_name'] = 'ProCast';
}

// Renders a shop name as "First Words<TAG> Last Word</TAG>" — the same two-tone
// split already used for the literal "PANGGA<span> STORE</span>" markup, but
// working for whatever name the owner actually sets (single-word names get the
// whole thing wrapped in the tag instead of an empty split).
function renderShopNameHtml(string $name, string $tag = 'span'): string
{
    $name = trim($name) !== '' ? trim($name) : 'ProCast';
    if (strcasecmp($name, 'ProCast') === 0) {
        return 'Pro<' . $tag . '>Cast</' . $tag . '>';
    }
    $parts = preg_split('/\s+/', $name);
    if (count($parts) === 1) {
        return '<' . $tag . '>' . htmlspecialchars($name) . '</' . $tag . '>';
    }
    $last = htmlspecialchars(array_pop($parts));
    $first = htmlspecialchars(implode(' ', $parts));
    return $first . '<' . $tag . '> ' . $last . '</' . $tag . '>';
}

// LOGIN POST
$lockScreen = false;
$lockedUsername = '';
$requirePasscode = false;
$passcodeUsername = '';

if ($page === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'verify_account_code') {
        $username = trim($_POST['username'] ?? '');
        $code     = preg_replace('/\D/', '', (string)($_POST['access_code'] ?? ''));
        if (!csrfValid($_POST['csrf_token'] ?? null)) {
            $loginError = 'Your session expired — please try again.';
        } elseif ($username === '' || strlen($code) !== 6) {
            $loginError = 'Please enter a valid 6-digit access code.';
            $lockScreen = true;
            $lockedUsername = $username;
        } else {
            $db = db();
            $st = $db->prepare('SELECT * FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
            $st->execute([$username]);
            $u = $st->fetch();
            $codeHash = hash('sha256', $code);
            $storedHash = (string)($u['activation_code'] ?? '');
            $expiresAt = !empty($u['code_expires_at']) ? strtotime((string)$u['code_expires_at']) : 0;

            if (!$u || $storedHash === '' || !hash_equals($storedHash, $codeHash)) {
                $loginError = 'Invalid 6-digit access code. Please check and try again.';
                $lockScreen = true;
                $lockedUsername = $username;
            } elseif ($expiresAt > 0 && $expiresAt < time()) {
                $loginError = 'This 6-digit access code has expired. Please contact the Super Admin for a new code.';
                $lockScreen = true;
                $lockedUsername = $username;
            } else {
                $uid = (int)$u['id'];
                $sid = (int)($u['store_id'] ?: 1);

                $db->prepare(
                    "UPDATE users
                        SET account_status = 'ACTIVE',
                            activation_code = NULL,
                            activation_code_cipher = NULL,
                            code_expires_at = NULL
                      WHERE id = ?"
                )->execute([$uid]);

                if ($u['role'] === 'owner') {
                    $db->prepare("UPDATE stores SET status = 'active', rejection_reason = NULL WHERE id = ?")->execute([$sid]);
                }

                $_SESSION = [];
                session_regenerate_id(true);
                $_SESSION['uid'] = $uid;
                $_SESSION['username'] = $u['username'];
                $_SESSION['full_name'] = $u['full_name'];
                $_SESSION['role'] = $u['role'];
                $_SESSION['email'] = $u['email'];
                $_SESSION['store_id'] = $sid;
                createAuthToken($uid);
                $db->prepare("UPDATE users SET last_login=CURRENT_TIMESTAMP WHERE id=?")->execute([$uid]);
                header('Location: ?page=dashboard');
                exit;
            }
        }
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        if (!csrfValid($_POST['csrf_token'] ?? null)) {
            $loginError = 'Your session expired — please try again.';
        } elseif ($username && $password) {
            $loginAttempts = 0;
            $loginSuccess = false;
            while ($loginAttempts < 2 && !$loginSuccess) {
                $loginAttempts++;
                try {
                    $db = db($loginAttempts > 1);
                    $lockedMin = loginLockoutMinutesLeft($db, $username);
                    if ($lockedMin > 0) {
                        $loginError = "Too many failed attempts. Try again in $lockedMin minute" . ($lockedMin === 1 ? '' : 's') . '.';
                        break;
                    } else {
                        $stmt = $db->prepare("SELECT * FROM users WHERE username=? LIMIT 1");
                        $stmt->execute([$username]);
                        $user = $stmt->fetch();
                        if ($user && password_verify($password, $user['password'])) {
                            $sid = (int)($user['store_id'] ?: 1);
                            $accStatus = (string)($user['account_status'] ?? 'ACTIVE');
                            $trialEndsAt = !empty($user['trial_ends_at']) ? strtotime((string)$user['trial_ends_at']) : null;

                            // Owner 7-day trial check
                            if ($user['role'] === 'owner' && $accStatus === 'TRIAL') {
                                if ($trialEndsAt !== null && $trialEndsAt <= time()) {
                                    $db->prepare("UPDATE users SET account_status = 'LOCKED' WHERE id = ?")->execute([(int)$user['id']]);
                                    $db->prepare("UPDATE stores SET status = 'suspended', rejection_reason = ? WHERE id = ?")
                                        ->execute(['Your 7-day trial has ended. Please enter the 6-digit access code provided by the Super Admin to activate your account.', $sid]);
                                    $accStatus = 'LOCKED';
                                }
                            }

                            if ($accStatus === 'LOCKED') {
                                recordLoginAttempt($db, $username, false);
                                $lockScreen = true;
                                $lockedUsername = $user['username'];
                                $loginError = 'Your 7-day trial has ended. Please enter the 6-digit access code provided by the Super Admin to activate your account.';
                                break;
                            }

                            if ($accStatus === 'PENDING') {
                                recordLoginAttempt($db, $username, false);
                                // 24-hour rate limit on email notifications
                                $lastNotice = !empty($user['last_pending_email_at']) ? strtotime((string)$user['last_pending_email_at']) : 0;
                                if ($lastNotice < (time() - 86400)) {
                                    $targetEmail = trim((string)($user['email'] ?? ''));
                                    if ($targetEmail !== '' && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                                        sendBrevoMail(
                                            $targetEmail,
                                            (string)($user['full_name'] ?: $user['username']),
                                            'ProCast Staff Account Review',
                                            '<p>Hello ' . htmlspecialchars((string)($user['full_name'] ?: $user['username'])) . ',</p>'
                                                . '<p>Your staff account is currently undergoing Super Admin review. Approval typically takes up to 24 hours.</p>'
                                        );
                                        $db->prepare("UPDATE users SET last_pending_email_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([(int)$user['id']]);
                                    }
                                }
                                $loginError = 'Account pending approval.';
                                break;
                            }

                            if ($accStatus === 'REJECTED') {
                                recordLoginAttempt($db, $username, false);
                                $loginError = 'Your staff account application was not approved. ' . (string)($user['rejection_reason'] ?? '');
                                break;
                            }

                            if (!empty($user['activation_code'])) {
                                recordLoginAttempt($db, $username, false);
                                $requirePasscode = true;
                                $passcodeUsername = $user['username'];
                                $loginError = 'Please enter your assigned 6-digit access code to activate your account.';
                                break;
                            }

                            // A suspended store must never be able to open a NEW session
                            $storeSt = $db->prepare("SELECT status, rejection_reason FROM stores WHERE id=? LIMIT 1");
                            $storeSt->execute([$sid]);
                            $storeRow = $storeSt->fetch();
                            if ($storeRow && (string)($storeRow['status'] ?? 'active') !== 'active') {
                                recordLoginAttempt($db, $username, false);
                                renderAccessRevoked(
                                    (string)$storeRow['status'],
                                    (string)($storeRow['rejection_reason'] ?? '')
                                );
                            }
                            recordLoginAttempt($db, $username, true);
                            // Clear previous session memory and regenerate ID on login
                            $_SESSION = [];
                            session_regenerate_id(true);
                            $_SESSION['uid'] = $user['id'];
                            $_SESSION['username'] = $user['username'];
                            $_SESSION['full_name'] = $user['full_name'];
                            $_SESSION['role'] = $user['role'];
                            $_SESSION['email'] = $user['email'];
                            $_SESSION['store_id'] = $sid;
                            createAuthToken((int)$user['id']);
                            $db->prepare("UPDATE users SET last_login=CURRENT_TIMESTAMP WHERE id=?")->execute([$user['id']]);
                            $loginSuccess = true;
                            header('Location: ?page=dashboard');
                            exit;
                        } else {
                            recordLoginAttempt($db, $username, false);
                            $loginError = 'Invalid username or password.';
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                    error_log('Login error (attempt ' . $loginAttempts . '): ' . $e->getMessage());
                    if ($loginAttempts < 2) {
                        usleep(300000);
                        continue;
                    }
                    $msg = $e->getMessage();
                    if (stripos($msg, 'connection') !== false || stripos($msg, 'server closed') !== false || stripos($msg, 'timeout') !== false || stripos($msg, 'remaining connection slots') !== false) {
                        $loginError = 'Database is reconnecting or waking up. Please wait 10 seconds and try again.';
                    } else {
                        $loginError = 'Something went wrong. Please try again.';
                    }
                    break;
                }
            }
        } else {
            $loginError = 'Please enter username and password.';
        }
    }
}

// FORGOT PASSWORD — request reset link
$forgotMsg = '';
$forgotError = '';
$localResetLink = '';
if ($page === 'forgot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    if (!csrfValid($_POST['csrf_token'] ?? null)) {
        $forgotError = 'Your session expired — please reload and try again.';
    } elseif ($identifier) {
        $recoveryLockMin = recoveryLockoutMinutesLeft(db(), $identifier);
        if ($recoveryLockMin > 0) {
            $forgotError = "Too many reset requests for this account. Please try again in $recoveryLockMin minute" . ($recoveryLockMin === 1 ? '' : 's') . '.';
        } else {
            try {
                recordRecoveryAttempt(db(), $identifier);
                $stmt = db()->prepare("SELECT id,username,full_name,email FROM users WHERE username=? OR email=? LIMIT 1");
                $stmt->execute([$identifier, $identifier]);
                $user = $stmt->fetch();
                if ($user) {
                    $token = bin2hex(random_bytes(32));
                    $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
                    db()->prepare("UPDATE users SET reset_token=?, reset_expires=? WHERE id=?")->execute([hash('sha256', $token), $expires, $user['id']]);
                    // Render/other proxies terminate TLS for us, so HTTPS is only
                    // visible in the X-Forwarded-Proto header — checking
                    // $_SERVER['HTTPS'] alone would produce http:// reset links
                    // in production (same detection the session cookie uses).
                    $__fwdProto = strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $__fwdProto === 'https' ? 'https://' : 'http://';
                    $resetLink = $scheme . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'] . '?page=reset&token=' . $token;

                    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
                    $isLocal = str_contains($host, 'localhost') || str_contains($host, '127.0.0.1');

                    if (empty($user['email'])) {
                        $forgotError = "The account '" . htmlspecialchars($user['username']) . "' has no email address configured in the system. Please sign in as owner/admin to set an email in Settings > Users.";
                        if ($isLocal) {
                            $localResetLink = $resetLink;
                        }
                    } else {
                        [$sent, $mailErr] = sendResetEmail($user['email'], $user['full_name'], $resetLink);
                        if ($sent) {
                            $forgotMsg = 'A password reset link has been sent to ' . htmlspecialchars($user['email']) . '. Please check your inbox and spam folder.';
                        } else {
                            error_log('Password-reset email FAILED for ' . $user['username'] . ': ' . $mailErr);
                            $forgotError = 'The reset email could not be sent: ' . $mailErr;
                            if (str_contains($mailErr, 'unrecognised IP') || str_contains($mailErr, 'authorised_ips')) {
                                $forgotError .= ' (Brevo blocked this request because your IP address is not authorized. Visit https://app.brevo.com/security/authorised_ips to authorize it or disable IP restriction.)';
                            }
                            if ($isLocal) {
                                $localResetLink = $resetLink;
                            }
                        }
                    }
                } else {
                    // Account not found - generic message for security
                    $forgotMsg = 'If that account has an email on file, a password reset link has been sent to it.';
                }
            } catch (Exception $e) {
                $forgotError = 'Something went wrong. Please try again later.';
            }
        }
    } else {
        $forgotError = 'Please enter your username or email.';
    }
}

// RESET PASSWORD — consume token, set new password
$resetError = '';
$resetSuccess = false;
$resetTokenValid = false;
$resetToken = $_GET['token'] ?? ($_POST['token'] ?? '');
if ($page === 'reset') {
    if ($resetToken) {
        $stmt = db()->prepare("SELECT id FROM users WHERE (reset_token=? OR reset_token=?) AND reset_expires > CURRENT_TIMESTAMP LIMIT 1");
        $stmt->execute([$resetToken, hash('sha256', $resetToken)]);
        $resetTokenValid = (bool)$stmt->fetch();
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resetTokenValid) {
        $newPw = $_POST['new_password'] ?? '';
        $confirmPw = $_POST['confirm_password'] ?? '';
        if (!csrfValid($_POST['csrf_token'] ?? null)) {
            $resetError = 'Your session expired — please reload this page and try again.';
        } elseif (strlen($newPw) < 6) {
            $resetError = 'Password must be at least 6 characters.';
        } elseif ($newPw !== $confirmPw) {
            $resetError = 'Passwords do not match.';
        } else {
            db()->prepare("UPDATE users SET password=?, reset_token=NULL, reset_expires=NULL WHERE (reset_token=? OR reset_token=?)")
                ->execute([password_hash($newPw, PASSWORD_DEFAULT), $resetToken, hash('sha256', $resetToken)]);
            $resetSuccess = true;
            $resetTokenValid = false;
        }
    }
}

// SIGN UP — public self-registration. Every account created here is an
// 'owner' account (this app's admin role) — signing up is how someone sets
// themselves up as the admin of their own store, the same way the seeded
// default admin/admin123 account works, just self-serve instead of using
// the shared default credentials. Email is REQUIRED (not optional like it
// is for admin-created staff accounts in Settings) since it's the only way
// "Forgot password" can ever recover this account later.
$signupErrors = [];
$signupSuccess = false;
$signupFlash = !empty($_SESSION['signup_success']);
unset($_SESSION['signup_success']);
if ($page === 'signup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $pw       = $_POST['password'] ?? '';
    $pwConfirm = $_POST['confirm_password'] ?? '';

    if (!csrfValid($_POST['csrf_token'] ?? null)) {
        $signupErrors[] = 'Your session expired — please reload and try again.';
    } else {
        if ($fullName === '' || mb_strlen($fullName) > 100) $signupErrors[] = 'Please enter your full name (up to 100 characters).';
        if ($username === '' || mb_strlen($username) < 3 || mb_strlen($username) > 50) {
            $signupErrors[] = 'Username must be 3–50 characters.';
        } elseif (!preg_match('/^[A-Za-z0-9_.]+$/', $username)) {
            $signupErrors[] = 'Username can only contain letters, numbers, underscores, and periods.';
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
            $signupErrors[] = 'A valid email address is required — it\'s how you\'ll recover this account later.';
        }
        if (strlen($pw) < 6) $signupErrors[] = 'Password must be at least 6 characters.';
        elseif ($pw !== $pwConfirm) $signupErrors[] = 'Passwords do not match.';

        if (!$signupErrors) {
            $dupe = db()->prepare("SELECT id FROM users WHERE username=? OR email=? LIMIT 1");
            $dupe->execute([$username, $email]);
            if ($dupe->fetch()) {
                $signupErrors[] = 'That username or email is already registered. Try signing in, or use "Forgot password" if it\'s yours.';
            }
        }

        if (!$signupErrors) {
            try {
                $db = db();
                $db->beginTransaction();
                // A brand-new store for this owner in pending_approval state awaiting Super Admin review.
                // Upon Super Admin approval, the 7-day free trial will activate automatically.
                $registeredAt = date('Y-m-d H:i:s');
                $db->prepare("INSERT INTO stores (name, status, owner_name, owner_email, registered_at) VALUES ('ProCast', 'pending_approval', ?, ?, ?)")
                    ->execute([$fullName, $email, $registeredAt]);
                $newStoreId = (int)lastInsertedId($db);
                $db->prepare("INSERT INTO users (username,password,full_name,email,role,store_id,account_status,trial_ends_at) VALUES (?,?,?,?,'owner',?,'PENDING',NULL)")
                    ->execute([$username, password_hash($pw, PASSWORD_DEFAULT), $fullName, $email, $newStoreId]);
                // Seed this store with its own starter settings + default
                // categories, same as what a fresh install gets — a new
                // store shouldn't start with literally nothing to pick from.
                $db->prepare("INSERT INTO settings (store_id,key,value) VALUES (?,'shop_name','ProCast'),(?,'currency','₱'),(?,'vat_rate','0'),(?,'tax_rate','0') ON CONFLICT (store_id,key) DO NOTHING")
                    ->execute([$newStoreId, $newStoreId, $newStoreId, $newStoreId]);
                $db->prepare("INSERT INTO categories (store_id,name,sort_order) VALUES (?,'Food',0),(?,'Drinks',1),(?,'Snacks',2),(?,'Desserts',3),(?,'Others',4) ON CONFLICT (store_id,name) DO NOTHING")
                    ->execute([$newStoreId, $newStoreId, $newStoreId, $newStoreId, $newStoreId]);
                $db->commit();
                $_SESSION['signup_success'] = true;
                header('Location: ?page=login&signup=pending');
                exit;
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $signupErrors[] = 'Something went wrong creating your account. Please try again.';
            }
        }
    }
}

// LOGOUT
if ($page === 'logout') {
    clearAuthToken(); // kill the remember token + cookie — Logout is the ONE
    // thing that should end a session for real
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"] ?? '/',
            $params["domain"] ?? '',
            $params["secure"] ?? false,
            $params["httponly"] ?? true
        );
    }
    session_destroy();
    header('Location: ?page=login');
    exit;
}

// PROTECTED PAGES
// Rebuild the login from the remember cookie if the server-side session was
// lost (Render restart/deploy) — page loads take this path (API calls restore
// earlier, in the API handler; the static guard makes both calls safe).
restoreLoginFromCookie();
if ($page !== 'login' && $page !== 'forgot' && $page !== 'reset' && $page !== 'signup' && $page !== 'landing') requireLogin();

$currentUser = loggedIn() ? ['id' => $_SESSION['uid'], 'username' => $_SESSION['username'], 'full_name' => $_SESSION['full_name'], 'role' => $_SESSION['role'], 'email' => $_SESSION['email'] ?? ''] : [];
$trialDaysLeft = null;
$isTrialAccount = false;
if (loggedIn()) {
    $statusCache = $_SESSION['user_status_cache'] ?? null;
    if (is_array($statusCache) && (int)($statusCache['uid'] ?? 0) === (int)$_SESSION['uid'] && (time() - (int)($statusCache['ts'] ?? 0)) < 300) {
        $uData = $statusCache['data'];
    } else {
        $uData = null;
        try {
            $uSt = db()->prepare("SELECT account_status, trial_ends_at FROM users WHERE id=? LIMIT 1");
            $uSt->execute([(int)$_SESSION['uid']]);
            $uData = $uSt->fetch() ?: null;
            $_SESSION['user_status_cache'] = ['uid' => (int)$_SESSION['uid'], 'ts' => time(), 'data' => $uData];
        } catch (\Throwable) {
        }
    }
    if ($uData) {
        $currentUser['account_status'] = (string)($uData['account_status'] ?? 'ACTIVE');
        $currentUser['trial_ends_at'] = $uData['trial_ends_at'] ?? null;
        if ($currentUser['account_status'] === 'TRIAL' && !empty($currentUser['trial_ends_at'])) {
            $isTrialAccount = true;
            $trialSecs = strtotime((string)$currentUser['trial_ends_at']) - time();
            $trialDaysLeft = max(0, (int)ceil($trialSecs / 86400));
        }
    }
}

// ═══════════════════════════════════════════════════
//  SESSION ROUTING — role-based bypass + shift-lock gate
//  ADMIN/OWNER: bypass all cash-count constraints entirely.
//  STAFF/CASHIER: "Settings" is off-limits, and if they don't have an
//  open shift for today they must be intercepted before any sales UI paints.
// ═══════════════════════════════════════════════════
$isCashierRole = in_array($currentUser['role'] ?? '', ['staff', 'cashier'], true);
$isAuthPage = in_array($page, ['login', 'forgot', 'reset', 'signup', 'landing'], true);

if ($page === 'landing' && !loggedIn()) {
    header('Cache-Control: public, max-age=120');
} else {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

// Hard server-side guard — even a direct URL hit can't reach these pages as staff
if (in_array($page, ['settings', 'products', 'warehouse', 'analytics', 'forecast', 'sales'], true) && $isCashierRole) {
    header('Location: ?page=dashboard');
    exit;
}

// Pre-compute whether the mandatory opening-count screen must render locked
// on first paint (avoids a flash of the unlocked product grid before JS runs).
$showShiftLockOnLoad = false;
if ($isCashierRole && $page !== 'login') {
    $chk = db()->prepare("SELECT id FROM cash_floats WHERE user_id=? AND status='open' LIMIT 1");
    $chk->execute([$currentUser['id']]);
    $showShiftLockOnLoad = !$chk->fetch();
}

// ═══════════════════════════════════════════════════
//  SEO & SOCIAL GRAPH METADATA
// ═══════════════════════════════════════════════════
$rawShopName = trim($storeSettings['shop_name'] ?? '');
$siteShopName = ($rawShopName !== '' && $rawShopName !== 'PANGGA STORE' && $rawShopName !== 'PANGGA POS' && $rawShopName !== 'POS SYSTEM') ? $rawShopName : 'ProCast';
$seoTitles = [
    'landing'   => $siteShopName . ' — Modern Cloud Point of Sale & Inventory Management System',
    'login'     => 'Sign In — ' . $siteShopName,
    'signup'    => 'Create Your Store Account — ' . $siteShopName,
    'forgot'    => 'Reset Password — ' . $siteShopName,
    'reset'     => 'New Password — ' . $siteShopName,
    'dashboard' => 'Dashboard & Checkout — ' . $siteShopName,
    'products'  => 'Product Catalog & Pricing — ' . $siteShopName,
    'warehouse' => 'Warehouse & Inventory Ledger — ' . $siteShopName,
    'sales'     => 'Sales History & Receipts — ' . $siteShopName,
    'analytics' => 'Analytics & Financial Reports — ' . $siteShopName,
    'forecast'  => 'AI Demand Forecasting — ' . $siteShopName,
    'settings'  => 'Store Settings & Configuration — ' . $siteShopName,
];
$seoTitle = $seoTitles[$page] ?? ($siteShopName . ' — Point of Sale');

$seoDescriptions = [
    'landing'   => 'Streamline retail sales with ' . $siteShopName . '. Features real-time stock ledger, FEFO batch expiry tracking, barcode scanning, multi-unit UOM, and instant receipt generation.',
    'login'     => 'Sign in to access your ' . $siteShopName . ' terminal, manage transactions, stock levels, and daily sales.',
    'signup'    => 'Register your store on ' . $siteShopName . ' today. Fast setup for inventory control, automated billing, and cashier management.',
    'forgot'    => 'Request a secure password reset link for your ' . $siteShopName . ' account.',
    'reset'     => 'Set a new secure password for your ' . $siteShopName . ' account.',
    'dashboard' => 'Active POS terminal and quick sales checkout for ' . $siteShopName . '.',
    'products'  => 'Manage product pricing, variants, barcodes, and units of measurement.',
    'warehouse' => 'Real-time warehouse stock ledger, delivery receiving, and stock movement tracking.',
    'sales'     => 'Complete transaction history, sales receipts, and void logs.',
    'analytics' => 'Financial reporting, daily revenue breakdowns, and performance analytics.',
    'forecast'  => 'Predictive stock forecasting and inventory demand intelligence.',
    'settings'  => 'Store branding, tax configuration, receipt customization, and system theme settings.',
];
$seoDesc = $seoDescriptions[$page] ?? ('Cloud-based Point of Sale and Inventory Management System by ' . $siteShopName);

$canonicalProto = $__isHttps ? 'https' : 'http';
$canonicalHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
$canonicalPath = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
$canonicalUrl = $canonicalProto . '://' . $canonicalHost . $canonicalPath . ($page !== 'landing' ? ('?page=' . urlencode($page)) : '');

// Search Engine Indexing: public landing and sign-in pages are indexed; protected store workspaces are noindex
$isPublicIndexPage = in_array($page, ['landing', 'login', 'signup'], true);
$seoRobots = $isPublicIndexPage ? 'index, follow, max-image-preview:large' : 'noindex, nofollow';

// OpenGraph & Social Card Image
$seoImage = (!empty($storeSettings['shop_logo']) && strpos($storeSettings['shop_logo'], 'http') === 0)
    ? $storeSettings['shop_logo']
    : ($canonicalProto . '://' . $canonicalHost . $canonicalPath . 'uploads/shop/logo.png');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <!-- Tells the browser this page manages its own light/dark colors, so
         Android Chrome's "Force dark mode for web contents" (and similar
         browser/OS-level auto-dark features) stops trying to auto-invert
         our already-explicit colors — that auto-inversion was exactly why
         the white payment receipt looked washed-out/low-contrast on some
         phones even though its CSS colors were correct all along. -->
    <meta name="color-scheme" content="dark light" />
    <title><?= htmlspecialchars($seoTitle) ?></title>
    <meta name="description" content="<?= htmlspecialchars($seoDesc) ?>" />
    <meta name="robots" content="<?= htmlspecialchars($seoRobots) ?>" />
    <link rel="canonical" href="<?= htmlspecialchars($canonicalUrl) ?>" />

    <!-- Open Graph / Facebook / WhatsApp -->
    <meta property="og:type" content="website" />
    <meta property="og:url" content="<?= htmlspecialchars($canonicalUrl) ?>" />
    <meta property="og:title" content="<?= htmlspecialchars($seoTitle) ?>" />
    <meta property="og:description" content="<?= htmlspecialchars($seoDesc) ?>" />
    <meta property="og:site_name" content="<?= htmlspecialchars($siteShopName) ?>" />
    <meta property="og:image" content="<?= htmlspecialchars($seoImage) ?>" />

    <!-- Twitter Card -->
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:url" content="<?= htmlspecialchars($canonicalUrl) ?>" />
    <meta name="twitter:title" content="<?= htmlspecialchars($seoTitle) ?>" />
    <meta name="twitter:description" content="<?= htmlspecialchars($seoDesc) ?>" />
    <meta name="twitter:image" content="<?= htmlspecialchars($seoImage) ?>" />

    <!-- Mobile App / PWA Meta -->
    <meta name="application-name" content="<?= htmlspecialchars($siteShopName) ?>" />
    <meta name="apple-mobile-web-app-title" content="<?= htmlspecialchars($siteShopName) ?>" />
    <meta name="apple-mobile-web-app-capable" content="yes" />
    <meta name="mobile-web-app-capable" content="yes" />
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
    <meta name="theme-color" content="#0a1628" />
    <meta name="msapplication-TileColor" content="#0a1628" />
    <meta name="msapplication-navbutton-color" content="#0a1628" />
    <link rel="manifest" href="manifest.json?v=<?= filemtime(__DIR__ . '/manifest.json') ?: '10' ?>" />
    <link rel="apple-touch-icon" href="<?= logoCacheBuster('assets/apple-touch-icon.png') ?>" />
    <link rel="apple-touch-icon" sizes="180x180" href="<?= logoCacheBuster('assets/apple-touch-icon.png') ?>" />
    <link rel="apple-touch-icon" sizes="192x192" href="<?= logoCacheBuster('assets/icon-192.png') ?>" />
    <link rel="apple-touch-icon" sizes="512x512" href="<?= logoCacheBuster('assets/icon-512.png') ?>" />
    <link rel="icon" type="image/png" sizes="192x192" href="<?= logoCacheBuster('assets/icon-192.png') ?>" />
    <link rel="icon" type="image/png" sizes="512x512" href="<?= logoCacheBuster('assets/icon-512.png') ?>" />
    <link rel="shortcut icon" href="<?= logoCacheBuster('assets/icon-192.png') ?>" />
    <!-- Applies the saved Light/Dark app theme (see toggleTheme() further
     down) before first paint, so the page never flashes dark-then-light
     or vice versa on load. Runs only for the logged-in app pages — the
     public Landing/Login/Signup pages always render dark regardless of
     this saved preference. -->
    <script>
        (function() {
            var isAppPage = <?= json_encode(!$isAuthPage) ?>;
            window.isAppPage = isAppPage;

            function hexToRgb(hex) {
                hex = String(hex || '').replace('#', '');
                if (hex.length === 3) hex = hex.split('').map(function(c) {
                    return c + c;
                }).join('');
                var n = parseInt(hex, 16) || 0;
                return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
            }

            function rgbToHex(r, g, b) {
                return '#' + [r, g, b].map(function(v) {
                    return Math.max(0, Math.min(255, Math.round(v))).toString(16).padStart(2, '0');
                }).join('');
            }

            function hexMix(hexA, hexB, t) {
                var a = hexToRgb(hexA),
                    b = hexToRgb(hexB);
                return rgbToHex(a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t, a[2] + (b[2] - a[2]) * t);
            }

            function relLuma(hex) {
                var c = hexToRgb(hex);
                return (0.299 * c[0] + 0.587 * c[1] + 0.114 * c[2]) / 255;
            }

            function getEffectiveMode(mode) {
                if (mode === 'light') return 'light';
                if (mode === 'dark') return 'dark';
                return (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) ? 'light' : 'dark';
            }

            function applyThemeConfig(cfg) {
                if (!isAppPage) return;
                cfg = cfg || {};
                var mode = cfg.mode || 'light';
                var effective = getEffectiveMode(mode);
                var isLight = effective === 'light';

                var rootStyle = document.documentElement.style;
                var customProps = ['--bg', '--surface', '--surface2', '--border', '--text', '--text2', '--text3', '--accent', '--accent2', '--scrollbar-thumb', '--scrollbar-thumb-hover', '--scrollbar-track', '--user-font-family', '--user-font-scale'];
                for (var i = 0; i < customProps.length; i++) {
                    rootStyle.removeProperty(customProps[i]);
                }

                var c = cfg.custom;
                // Auto-adapt mode: When custom colors are set, their background luminance immediately dictates theme-light vs dark styling
                if (c && c.bg && c.surface && c.text && c.accent) {
                    var customIsLight = relLuma(c.bg) >= 0.5;
                    document.documentElement.classList.toggle('theme-light', customIsLight);
                    document.documentElement.style.colorScheme = customIsLight ? 'light' : 'dark';

                    rootStyle.setProperty('--bg', c.bg);
                    rootStyle.setProperty('--surface', c.surface);
                    rootStyle.setProperty('--surface2', hexMix(c.surface, c.text, 0.06));
                    rootStyle.setProperty('--border', hexMix(c.surface, c.text, 0.16));
                    rootStyle.setProperty('--text', c.text);
                    rootStyle.setProperty('--text2', hexMix(c.text, c.bg, 0.25));
                    rootStyle.setProperty('--text3', hexMix(c.text, c.bg, 0.45));
                    rootStyle.setProperty('--accent', c.accent);
                    rootStyle.setProperty('--accent2', hexMix(c.accent, '#ffffff', 0.25));
                    if (customIsLight) {
                        rootStyle.setProperty('--scrollbar-thumb', hexMix(c.text, c.bg, 0.35));
                        rootStyle.setProperty('--scrollbar-thumb-hover', hexMix(c.text, c.bg, 0.55));
                        rootStyle.setProperty('--scrollbar-track', 'rgba(0, 0, 0, 0.04)');
                    } else {
                        rootStyle.setProperty('--scrollbar-thumb', hexMix(c.surface, c.text, 0.35));
                        rootStyle.setProperty('--scrollbar-thumb-hover', hexMix(c.surface, c.text, 0.55));
                        rootStyle.setProperty('--scrollbar-track', 'rgba(0, 0, 0, 0.3)');
                    }
                } else {
                    document.documentElement.classList.toggle('theme-light', isLight);
                    document.documentElement.style.colorScheme = isLight ? 'light' : 'dark';
                }

                // Typography & Text Scaling: Always apply independently
                if (c && c.font) {
                    rootStyle.setProperty('--user-font-family', c.font);
                }
                var fontSizePercent = (c && c.fontSize) ? parseFloat(c.fontSize) : 100;
                if (!fontSizePercent || isNaN(fontSizePercent)) fontSizePercent = 100;
                var fontScale = (fontSizePercent / 100).toFixed(4);
                rootStyle.fontSize = fontSizePercent + '%';
                rootStyle.setProperty('--user-font-scale', fontScale);
            }

            window._themeUtil = {
                hexToRgb: hexToRgb,
                rgbToHex: rgbToHex,
                hexMix: hexMix,
                relLuma: relLuma,
                getEffectiveMode: getEffectiveMode,
                applyThemeConfig: applyThemeConfig
            };

            if (isAppPage) {
                var storedCfg = null;
                try {
                    storedCfg = JSON.parse(localStorage.getItem('pos_theme_config') || 'null');
                } catch (e) {}
                if (!storedCfg) {
                    var legacyTheme = localStorage.getItem('pos_theme');
                    var legacyCustom = null;
                    try {
                        legacyCustom = JSON.parse(localStorage.getItem('pos_custom_theme') || 'null');
                    } catch (e) {}
                    storedCfg = {
                        mode: legacyTheme === 'dark' ? 'dark' : (legacyTheme === 'system' ? 'system' : 'light'),
                        custom: legacyCustom
                    };
                }
                window._themeConfig = storedCfg;
                applyThemeConfig(storedCfg);

                if (window.matchMedia) {
                    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function() {
                        if (window._themeConfig && window._themeConfig.mode === 'system' && !window._themeConfig.custom) {
                            applyThemeConfig(window._themeConfig);
                            if (typeof syncThemeControls === 'function') syncThemeControls();
                        }
                    });
                }
            }
        })();
    </script>
    <?php $activeShopLogo = activeShopLogo($storeSettings); ?>
    <?php if ($activeShopLogo !== ''): ?>
        <link rel="icon" type="image/*" href="<?= htmlspecialchars(logoCacheBuster($activeShopLogo)) ?>" />
    <?php else: ?>
        <!-- No logo uploaded yet — use the clean default storefront icon as the
             browser tab icon instead of the browser's plain page icon. -->
        <link rel="icon" type="image/png" href="<?= htmlspecialchars(logoCacheBuster(defaultShopLogoUrl())) ?>" />
    <?php endif; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&family=Poppins:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400&display=swap" rel="stylesheet" media="print" onload="this.media='all'" />
    <noscript>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&family=Poppins:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400&display=swap" rel="stylesheet" />
    </noscript>
    <style>
        :root {
            color-scheme: dark;
            --bg: #0a1628;
            --surface: #101f38;
            --text: #e8eef7;
        }

        html,
        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
        }
    </style>
    <link rel="stylesheet" href="assets/app.css?v=<?= @filemtime(__DIR__ . '/assets/app.css') ?: '1' ?>" />
    <?php if ($page === 'landing'): ?>
        <link rel="stylesheet" href="assets/landing.css?v=<?= @filemtime(__DIR__ . '/assets/landing.css') ?: '1' ?>" /><?php endif; ?>
    <script>
        // ── SHOW/HIDE PASSWORD (👁️ eye button) — one global helper for every
        // password field in the app (login, signup, reset, settings, void-order).
        // The button either sits inside the same .input-wrap/.pw-eye-wrap as its
        // input, or names its input via data-pw="input-id".
        function togglePass(btn) {
            const scope = btn.closest('.input-wrap, .pw-eye-wrap');
            const inp = (scope ? scope.querySelector('input') : null) || (btn.dataset.pw ? document.getElementById(btn.dataset.pw) : null);
            if (!inp) return;
            const show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            btn.textContent = show ? '🙈' : '👁️';
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        }
    </script>
</head>
<body<?= $showShiftLockOnLoad ? ' class="shift-locked"' : '' ?>>
    <?php if (!$isAuthPage): ?>
        <!-- ── NAV ── -->
        <nav class="nav">
            <a href="?page=dashboard" class="nav-logo" style="display:flex;align-items:center;gap:8px;">
                <?= renderShopNameHtml($storeSettings['shop_name'], 'b') ?>
            </a>
            <div class="nav-links">
                <a href="?page=dashboard" class="nav-link <?= $page === 'dashboard' ? 'active' : '' ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:3px;">
                        <rect x="3" y="3" width="7" height="7" />
                        <rect x="14" y="3" width="7" height="7" />
                        <rect x="3" y="14" width="7" height="7" />
                        <rect x="14" y="14" width="7" height="7" />
                    </svg>Dashboard</a>
                <?php if (!$isCashierRole): ?>
                    <a href="?page=products" class="nav-link <?= $page === 'products' ? 'active' : '' ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:3px;">
                            <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
                        </svg>Products</a>
                    <a href="?page=warehouse" class="nav-link <?= $page === 'warehouse' ? 'active' : '' ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:3px;">
                            <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
                            <polyline points="9 22 9 12 15 12 15 22" />
                        </svg>Warehouse</a>
                <?php endif; ?>
                <?php if (!$isCashierRole): ?>
                    <a href="?page=sales" class="nav-link <?= $page === 'sales' ? 'active' : '' ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:3px;">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                            <polyline points="14 2 14 8 20 8" />
                        </svg>Sales</a>
                <?php endif; ?>
                <?php if (!$isCashierRole): ?>
                    <a href="?page=analytics" class="nav-link <?= $page === 'analytics' ? 'active' : '' ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:3px;">
                            <line x1="18" y1="20" x2="18" y2="10" />
                            <line x1="12" y1="20" x2="12" y2="4" />
                            <line x1="6" y1="20" x2="6" y2="14" />
                        </svg>Analytics</a>
                    <a href="?page=forecast" class="nav-link <?= $page === 'forecast' ? 'active' : '' ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:3px;">
                            <path d="M23 6l-9.5 9.5-5-5L1 18" />
                            <polyline points="17 6 23 6 23 12" />
                        </svg>Forecast</a>
                    <a href="?page=settings" class="nav-link <?= $page === 'settings' ? 'active' : '' ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:3px;">
                            <circle cx="12" cy="12" r="3" />
                            <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z" />
                        </svg>Settings</a>
                <?php endif; ?>
            </div>
            <!-- Light/Dark app-theme toggle — see toggleTheme() in the main
     script block. Icon flips between 🌙 (currently dark, click for
     light) and ☀️ (currently light, click for dark); state also
     controllable from Settings → Appearance. -->
            <div class="nav-right">
                <span class="nav-user-name" title="<?= htmlspecialchars($currentUser['full_name']) ?>"><?= htmlspecialchars($currentUser['full_name']) ?></span>
                <?php if ($isCashierRole): ?>
                    <!-- Cashiers have no direct Logout link — the only way out is completing
           the mandatory closing cash count via End Shift, which then redirects
           to ?page=logout itself once the drawer count is submitted
           (see submitShiftModal()'s close-shift branch). This keeps "No Count,
           No Transaction" from being bypassed by simply logging out mid-shift. -->
                    <button class="btn btn-secondary btn-sm nav-logout-btn" onclick="requestEndShift()">End Shift</button>
                <?php else: ?>
                    <a href="?page=logout" class="btn btn-secondary btn-sm nav-logout-btn" onclick="return attemptLogout(event)">Logout</a>
                <?php endif; ?>
            </div>
        </nav>
        <!-- ── MOBILE NAV ── -->
        <nav class="mob-nav">
            <div class="mob-nav-inner">
                <a href="?page=dashboard" class="mob-btn <?= $page === 'dashboard' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="3" width="7" height="7" />
                        <rect x="14" y="3" width="7" height="7" />
                        <rect x="3" y="14" width="7" height="7" />
                        <rect x="14" y="14" width="7" height="7" />
                    </svg>Dash
                </a>
                <?php if (!$isCashierRole): ?>
                    <a href="?page=products" class="mob-btn <?= $page === 'products' ? 'active' : '' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z" />
                        </svg>Items
                    </a>
                    <a href="?page=warehouse" class="mob-btn <?= $page === 'warehouse' ? 'active' : '' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z" />
                            <polyline points="9 22 9 12 15 12 15 22" />
                        </svg>Store
                    </a>
                <?php endif; ?>
                <?php if (!$isCashierRole): ?>
                    <a href="?page=sales" class="mob-btn <?= $page === 'sales' ? 'active' : '' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" />
                            <polyline points="14 2 14 8 20 8" />
                        </svg>Sales
                    </a>
                <?php else: ?>
                    <a href="javascript:void(0)" class="mob-btn" onclick="openVoidOrderModal()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10" />
                            <line x1="4.9" y1="4.9" x2="19.1" y2="19.1" />
                        </svg>Void
                    </a>
                <?php endif; ?>
                <?php if (!$isCashierRole): ?>
                    <a href="?page=analytics" class="mob-btn <?= $page === 'analytics' ? 'active' : '' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <line x1="18" y1="20" x2="18" y2="10" />
                            <line x1="12" y1="20" x2="12" y2="4" />
                            <line x1="6" y1="20" x2="6" y2="14" />
                        </svg>Stats
                    </a>
                    <a href="?page=forecast" class="mob-btn <?= $page === 'forecast' ? 'active' : '' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M3 3l7.5 7.5L13 8l8 8" />
                            <path d="M21 16v5h-5" />
                        </svg>Forecast
                    </a>
                    <a href="?page=settings" class="mob-btn <?= $page === 'settings' ? 'active' : '' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="3" />
                            <path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 010 2.83 2 2 0 01-2.83 0l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-2 2 2 2 0 01-2-2v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 01-2-2 2 2 0 012-2h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 010-2.83 2 2 0 012.83 0l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 012-2 2 2 0 012 2v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 012 2 2 2 0 01-2 2h-.09a1.65 1.65 0 00-1.51 1z" />
                        </svg>Config
                    </a>
                <?php endif; ?>
                <a href="javascript:void(0)" id="mob-pwa-install-btn" class="mob-btn" style="display:none;color:var(--accent);" onclick="promptInstallPwa()" title="Install App">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
                        <polyline points="7 10 12 15 17 10" />
                        <line x1="12" y1="15" x2="12" y2="3" />
                    </svg>Install
                </a>
                <?php if ($isCashierRole): ?>
                    <a href="javascript:void(0)" class="mob-btn" onclick="requestEndShift()" title="End Shift" style="color:var(--danger,#ef4444);">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                            <polyline points="16 17 21 12 16 7" />
                            <line x1="21" y1="12" x2="9" y2="12" />
                        </svg>End
                    </a>
                <?php endif; ?>
            </div>
        </nav>
    <?php endif; ?>

    <!-- ── PWA FLOATING INSTALL PROMPT (shown on mobile when installable) ── -->
    <div id="pwa-install-banner" style="display:none;position:fixed;bottom:70px;left:14px;right:14px;max-width:420px;margin:0 auto;background:var(--surface2,#1e293b);border:1.5px solid var(--accent,#2563eb);border-radius:12px;padding:12px 14px;box-shadow:0 10px 25px rgba(0,0,0,0.5);z-index:99999;align-items:center;justify-content:space-between;gap:10px;">
        <div style="display:flex;align-items:center;gap:10px;">
            <img src="<?= logoCacheBuster('assets/icon-192.png') ?>" style="width:34px;height:34px;border-radius:50%;object-fit:cover;" alt="ProCast" onerror="this.src='assets/default-logo.png'" />
            <div>
                <div style="font-weight:700;font-size:.85rem;color:var(--text,#f8fafc);">Install ProCast</div>
                <div style="font-size:.72rem;color:var(--text3,#94a3b8);">Add to home screen for fullscreen checkout</div>
            </div>
        </div>
        <div style="display:flex;gap:6px;align-items:center;">
            <button type="button" class="btn btn-primary btn-sm" style="padding:5px 12px;font-size:.8rem;" onclick="promptInstallPwa()">Install</button>
            <button type="button" style="background:none;border:none;color:var(--text3,#94a3b8);font-size:1.1rem;cursor:pointer;padding:0 4px;" onclick="dismissInstallBanner()">✕</button>
        </div>
    </div>

    <!-- ══════════════════════════════════════════
     SHIFT LOCK MODAL — mandatory denomination count.
     Used for BOTH the opening float count (clock-in) and the closing
     drawer count (clock-out). Non-dismissable: no close button, no
     backdrop-click-to-close — enforces "No Count, No Transaction".
══════════════════════════════════════════ -->
    <?php if (!$isAuthPage): ?>
        <div class="modal-overlay" id="shift-modal">
            <div class="modal" style="max-width:540px;">
                <div class="modal-header">
                    <span class="modal-title" id="shift-modal-title" style="font-size:1.35rem;">Cash Count</span>
                </div>
                <p style="font-size:.92rem;color:var(--text2);margin-bottom:14px;" id="shift-modal-sub"></p>

                <div id="shift-drawer-banner" style="display:flex;align-items:center;justify-content:space-between;background:rgba(37,99,235,0.08);border:1px solid rgba(37,99,235,0.25);border-radius:8px;padding:10px 14px;margin-bottom:14px;">
                    <div style="display:flex;align-items:center;gap:8px;">

                        <div>
                            <div style="font-size:.82rem;font-weight:700;color:var(--text1);" id="shift-drawer-status">Cash drawer released for cash count</div>
                            <div style="font-size:.72rem;color:var(--text3);">Hardware pulse sent to cash drawer</div>
                        </div>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="openCashDrawer(false)" style="font-size:.78rem;padding:5px 12px;display:flex;align-items:center;gap:5px;">Pop Drawer</button>
                </div>

                <div style="display:grid;grid-template-columns:1fr 92px 112px;gap:8px 12px;align-items:center;font-size:.82rem;font-weight:800;color:var(--text3);text-transform:uppercase;letter-spacing:.04em;margin-bottom:8px;">
                    <span>Denomination</span><span style="text-align:center;">Qty</span><span style="text-align:right;">Total</span>
                </div>
                <div id="shift-denom-grid" style="display:flex;flex-direction:column;gap:8px;max-height:42vh;overflow-y:auto;margin-bottom:16px;"></div>

                <div style="display:flex;justify-content:space-between;align-items:center;background:var(--surface2);border-radius:10px;padding:14px 16px;margin-bottom:16px;">
                    <span style="font-weight:800;font-size:1.02rem;">Current Count</span>
                    <span id="shift-current-total" style="font-weight:900;font-size:1.4rem;color:var(--accent);">₱0.00</span>
                </div>

                <button class="btn btn-primary btn-full btn-lg" id="shift-save-btn" onclick="submitShiftModal()" disabled>Save <span class="kbd-hint-inline">Enter</span></button>
                <div id="shift-cancel-wrap" style="text-align:center;margin-top:12px;display:none;">
                    <a href="#" onclick="cancelShiftModal(event)" style="font-size:.88rem;color:var(--text3);">Cancel</a>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     LOGIN PAGE
══════════════════════════════════════════ -->
    <!-- ══════════════════════════════════════════
     LANDING PAGE — public, no login required
══════════════════════════════════════════ -->
    <?php if ($page === 'landing'): ?>
        <div class="lp">
            <nav class="lp-nav">
                <div class="lp-logo">Pro<span>Cast</span></div>
                <div class="lp-nav-actions"></div>
            </nav>

            <section class="lp-hero">
                <div class="lp-hero-bg-shape"></div>
                <div class="lp-hero-inner">
                    <div>
                        <span class="lp-eyebrow">POINT OF SALE, SIMPLIFIED</span>
                        <h1>Run your store with <em>total confidence</em></h1>
                        <p>Products, warehouse stock, sales, and demand forecasting — all in one place. Set up your own store in minutes and start selling today.</p>
                        <div class="lp-hero-actions">
                            <a href="?page=signup" class="lp-btn lp-btn-primary lp-btn-lg">Create Your Store →</a>
                            <a href="?page=login" class="lp-btn lp-btn-ghost lp-btn-lg">I Already Have an Account</a>
                        </div>
                    </div>
                    <div class="lp-hero-img-wrap">
                        <img src="assets/hero-pos.jpg?v=<?= @filemtime(__DIR__ . '/assets/hero-pos.jpg') ?: '1' ?>" alt="POS System terminal on a store counter" width="1400" height="787" fetchpriority="high" decoding="async" />
                    </div>
                </div>
            </section>

            <section class="lp-section">
                <div class="lp-section-title">
                    <h2>Get up and running in 4 steps</h2>
                    <p>No setup calls, no waiting — create your account and your store is ready to use immediately.</p>
                </div>
                <div class="lp-steps">
                    <button type="button" class="lp-step" onclick="openStepGuide(0)" aria-haspopup="dialog">
                        <div class="lp-step-num">1</div>
                        <div class="lp-step-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7" />
                                <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z" />
                            </svg></div>
                        <h3>Create Your Account</h3>
                        <p>Sign up with your name, email, and a password. This becomes your own admin account — separate from every other store.</p>
                        <div class="lp-step-learn">Learn more →</div>
                        <span class="lp-step-arrow">→</span>
                    </button>
                    <button type="button" class="lp-step" onclick="openStepGuide(1)" aria-haspopup="dialog">
                        <div class="lp-step-num">2</div>
                        <div class="lp-step-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
                            </svg></div>
                        <h3>Add Your Products</h3>
                        <p>Enter your items with prices, barcodes, and categories — or import stock straight into your Warehouse.</p>
                        <div class="lp-step-learn">Learn more →</div>
                        <span class="lp-step-arrow">→</span>
                    </button>
                    <button type="button" class="lp-step" onclick="openStepGuide(2)" aria-haspopup="dialog">
                        <div class="lp-step-num">3</div>
                        <div class="lp-step-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
                                <polyline points="9 22 9 12 15 12 15 22" />
                            </svg></div>
                        <h3>Stock Your Warehouse</h3>
                        <p>Log deliveries, track batches and expiry dates, and move stock between your warehouse and the store shelf.</p>
                        <div class="lp-step-learn">Learn more →</div>
                        <span class="lp-step-arrow">→</span>
                    </button>
                    <button type="button" class="lp-step" onclick="openStepGuide(3)" aria-haspopup="dialog">
                        <div class="lp-step-num">4</div>
                        <div class="lp-step-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                                <polyline points="14 2 14 8 20 8" />
                            </svg></div>
                        <h3>Start Selling</h3>
                        <p>Ring up sales from the Dashboard, scan barcodes, take payments, and watch your reports update in real time.</p>
                        <div class="lp-step-learn">Learn more →</div>
                    </button>
                </div>
            </section>

            <!-- ── STEP GUIDE MODAL — populated by openStepGuide() below ── -->
            <div class="modal-overlay modal-top" id="step-guide-modal">
                <div class="modal" style="max-width:560px;" role="dialog" aria-modal="true" aria-labelledby="step-guide-title">
                    <div class="modal-header">
                        <span class="modal-title" id="step-guide-title" style="font-style:normal;display:flex;align-items:center;gap:10px;">
                            <span id="step-guide-num" style="width:32px;height:32px;border-radius:9px;background:linear-gradient(135deg,#2f7ff5,#1a56c4);color:#fff;font-weight:800;display:inline-flex;align-items:center;justify-content:center;font-size:.9rem;flex-shrink:0;"></span>
                            <span id="step-guide-heading"></span>
                        </span>
                        <button class="modal-close" onclick="closeModal('step-guide-modal')">✕</button>
                    </div>
                    <div id="step-guide-body" style="font-size:.9rem;line-height:1.65;color:var(--text2);"></div>
                    <div style="display:flex;gap:10px;margin-top:24px;">
                        <button type="button" class="lp-btn lp-btn-ghost" id="step-guide-prev" style="flex:1;text-align:center;" onclick="stepGuideNav(-1)">← Previous</button>
                        <button type="button" class="lp-btn lp-btn-primary" id="step-guide-next" style="flex:1;text-align:center;" onclick="stepGuideNav(1)">Next →</button>
                    </div>
                </div>
            </div>

            <section class="lp-section">
                <div class="lp-section-title">
                    <h2>Everything your store needs</h2>
                    <p>One system for the counter, the stockroom, and the numbers behind them.</p>
                </div>
                <div class="lp-features">
                    <button type="button" class="lp-feature" onclick="openFeatureGuide(0)" aria-haspopup="dialog">
                        <div class="lp-feature-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="3" width="7" height="7" />
                                <rect x="14" y="3" width="7" height="7" />
                                <rect x="3" y="14" width="7" height="7" />
                                <rect x="14" y="14" width="7" height="7" />
                            </svg></div>
                        <h4>Dashboard</h4>
                        <p>A daily snapshot of sales, low stock, and top sellers the moment you log in.</p>
                        <div class="lp-feature-learn">See how it works →</div>
                    </button>
                    <button type="button" class="lp-feature" onclick="openFeatureGuide(1)" aria-haspopup="dialog">
                        <div class="lp-feature-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
                            </svg></div>
                        <h4>Products</h4>
                        <p>Full catalog management — pricing, categories, barcodes, and photos.</p>
                        <div class="lp-feature-learn">See how it works →</div>
                    </button>
                    <button type="button" class="lp-feature" onclick="openFeatureGuide(2)" aria-haspopup="dialog">
                        <div class="lp-feature-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
                                <polyline points="9 22 9 12 15 12 15 22" />
                            </svg></div>
                        <h4>Warehouse</h4>
                        <p>Batch-level stock tracking with expiry dates and restock/pull-out logs.</p>
                        <div class="lp-feature-learn">See how it works →</div>
                    </button>
                    <button type="button" class="lp-feature" onclick="openFeatureGuide(3)" aria-haspopup="dialog">
                        <div class="lp-feature-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                                <polyline points="14 2 14 8 20 8" />
                            </svg></div>
                        <h4>Sales</h4>
                        <p>Fast checkout, order history, and per-item voids when something goes wrong.</p>
                        <div class="lp-feature-learn">See how it works →</div>
                    </button>
                    <button type="button" class="lp-feature" onclick="openFeatureGuide(4)" aria-haspopup="dialog">
                        <div class="lp-feature-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <line x1="18" y1="20" x2="18" y2="10" />
                                <line x1="12" y1="20" x2="12" y2="4" />
                                <line x1="6" y1="20" x2="6" y2="14" />
                            </svg></div>
                        <h4>Analytics</h4>
                        <p>See which products sell together and where your revenue is really coming from.</p>
                        <div class="lp-feature-learn">See how it works →</div>
                    </button>
                    <button type="button" class="lp-feature" onclick="openFeatureGuide(5)" aria-haspopup="dialog">
                        <div class="lp-feature-icon"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M23 6l-9.5 9.5-5-5L1 18" />
                                <polyline points="17 6 23 6 23 12" />
                            </svg></div>
                        <h4>Forecast</h4>
                        <p>AI-powered demand predictions so you know what to restock before you run out.</p>
                        <div class="lp-feature-learn">See how it works →</div>
                    </button>
                </div>
            </section>

            <!-- ── FEATURE GUIDE MODAL — populated by openFeatureGuide() below ── -->
            <div class="modal-overlay modal-top" id="feature-guide-modal">
                <div class="modal" style="max-width:580px;" role="dialog" aria-modal="true" aria-labelledby="feature-guide-title">
                    <div class="modal-header">
                        <span class="modal-title" id="feature-guide-title" style="font-style:normal;display:flex;align-items:center;gap:10px;">
                            <span id="feature-guide-icon" style="font-size:1.4rem;"></span>
                            <span id="feature-guide-heading"></span>
                        </span>
                        <button class="modal-close" onclick="closeModal('feature-guide-modal')">✕</button>
                    </div>
                    <div id="feature-guide-body" style="font-size:.9rem;line-height:1.65;color:var(--text2);"></div>
                    <div style="display:flex;gap:10px;margin-top:24px;">
                        <button type="button" class="lp-btn lp-btn-ghost" id="feature-guide-prev" style="flex:1;text-align:center;" onclick="featureGuideNav(-1)">← Previous</button>
                        <button type="button" class="lp-btn lp-btn-primary" id="feature-guide-next" style="flex:1;text-align:center;" onclick="featureGuideNav(1)">Next →</button>
                    </div>
                </div>
            </div>

            <section class="lp-cta">
                <h2>Ready to run your own store?</h2>
                <p>It only takes a minute to set up — and it's completely free.</p>
                <a href="?page=signup" class="lp-btn lp-btn-primary lp-btn-lg">Create Your Store →</a>
            </section>

            <footer class="lp-footer">© <?= date('Y') ?> ProCast. Built for small stores that want to grow.</footer>
        </div>

        <script>
            if (typeof openModal !== 'function') {
                function openModal(id) {
                    document.getElementById(id)?.classList.add('open');
                }

                function closeModal(id) {
                    document.getElementById(id)?.classList.remove('open');
                }
            }
            // Detailed walkthroughs behind each of the 4 "Get up and running"
            // steps on the Landing page. Kept as a plain array of {icon,
            // title, body} so openStepGuide()/stepGuideNav() can render
            // whichever step is active and step forward/back without a
            // page reload.
            const STEP_GUIDES = [{
                    icon: '',
                    title: 'Create Your Account',
                    body: `
                    <p style="margin-bottom:14px;">Setting up your own store takes under a minute — no approval wait, no setup call.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Click <b style="color:#fff;">Sign Up</b> from the top of this page.</li>
                        <li style="margin-bottom:10px;">Enter your name, a working email address, and choose a password. Your email is used for login and for password-reset if you ever forget it.</li>
                        <li style="margin-bottom:10px;">Submit the form — you're instantly signed in as the <b style="color:#fff;">admin</b> of your own brand-new store.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">Every store's data — products, sales, warehouse — is completely separate. Nothing you enter is ever visible to other stores using this same system.</p>
                `
                },
                {
                    icon: '',
                    title: 'Add Your Products',
                    body: `
                    <p style="margin-bottom:14px;">Once you're in, head to the <b style="color:#fff;">Products</b> tab to build your catalog.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Click <b style="color:#fff;">Add Product</b> and fill in the name, selling price, and category.</li>
                        <li style="margin-bottom:10px;">Attach a barcode — type it in, or scan it directly with a USB scanner or your phone/webcam camera.</li>
                        <li style="margin-bottom:10px;">Add a photo so items are easy to recognize at checkout.</li>
                        <li style="margin-bottom:10px;">Repeat for each item, or bring stock in through the Warehouse tab (next step) if you're starting with a delivery.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">You can set multi-tier wholesale pricing per product too — different prices for different quantity breaks.</p>
                `
                },
                {
                    icon: '',
                    title: 'Stock Your Warehouse',
                    body: `
                    <p style="margin-bottom:14px;">The <b style="color:#fff;">Warehouse</b> tab is where incoming stock is tracked before it reaches the store shelf.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Log a <b style="color:#fff;">delivery</b> — quantity received, cost, supplier, and (if applicable) an expiry date.</li>
                        <li style="margin-bottom:10px;">Each delivery is tracked as its own <b style="color:#fff;">batch</b>, so you always know which stock is oldest and what's expiring soonest.</li>
                        <li style="margin-bottom:10px;">When you're ready to sell it, use <b style="color:#fff;">Transfer to Store</b> to move quantity from the warehouse onto the sales floor.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">Low-stock and expiring-soon alerts show up automatically on your Dashboard — no manual checking needed.</p>
                `
                },
                {
                    icon: '',
                    title: 'Start Selling',
                    body: `
                    <p style="margin-bottom:14px;">You're ready to ring up your first sale from the <b style="color:#fff;">Dashboard</b>.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Scan a barcode or search for the item to add it to the cart.</li>
                        <li style="margin-bottom:10px;">Adjust quantities, apply any wholesale pricing automatically, and review the total.</li>
                        <li style="margin-bottom:10px;">Take payment and confirm — the sale is recorded instantly and stock is deducted.</li>
                        <li style="margin-bottom:10px;">Check <b style="color:#fff;">Analytics</b> and <b style="color:#fff;">Forecast</b> any time to see your best sellers and what to restock next.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">If the power or internet drops mid-sale, your cart is saved automatically and syncs the moment you're back online.</p>
                `
                }
            ];

            let currentStepGuide = 0;

            function renderStepGuide(i) {
                currentStepGuide = Math.max(0, Math.min(STEP_GUIDES.length - 1, i));
                const step = STEP_GUIDES[currentStepGuide];
                document.getElementById('step-guide-num').textContent = (currentStepGuide + 1);
                document.getElementById('step-guide-heading').textContent = step.icon + '  ' + step.title;
                document.getElementById('step-guide-body').innerHTML = step.body;
                const prevBtn = document.getElementById('step-guide-prev');
                const nextBtn = document.getElementById('step-guide-next');
                prevBtn.style.visibility = currentStepGuide === 0 ? 'hidden' : 'visible';
                if (currentStepGuide === STEP_GUIDES.length - 1) {
                    nextBtn.textContent = 'Create Your Store →';
                    nextBtn.onclick = () => window.location.href = '?page=signup';
                } else {
                    nextBtn.textContent = 'Next →';
                    nextBtn.onclick = () => stepGuideNav(1);
                }
            }

            function openStepGuide(i) {
                renderStepGuide(i);
                openModal('step-guide-modal');
            }

            function stepGuideNav(dir) {
                renderStepGuide(currentStepGuide + dir);
            }

            // Full "how to use" walkthroughs behind each of the 6 feature
            // cards under "Everything your store needs". Same modal
            // pattern as the 4-step guide above (Prev/Next through all of
            // them), but a separate array/modal since these describe
            // existing pages rather than a linear onboarding sequence.
            const FEATURE_GUIDES = [{
                    icon: '',
                    title: 'Dashboard',
                    body: `
                    <p style="margin-bottom:14px;">Your Dashboard is the first thing you see after logging in — a live snapshot of how the store is doing right now.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;"><b style="color:#fff;">Sales cards</b> at the top show today's sales, this week's revenue, product count with low-stock warnings, and all-time revenue at a glance.</li>
                        <li style="margin-bottom:10px;">The <b style="color:#fff;">Cart</b> button (top right) is where you ring up a sale — scan or search a product, adjust quantity, and check out.</li>
                        <li style="margin-bottom:10px;">The <b style="color:#fff;">AI-Powered Demand Forecasting</b> and <b style="color:#fff;">Combo Recommendations</b> panels link straight into Forecast and Analytics for deeper detail.</li>
                        <li style="margin-bottom:10px;">Use <b style="color:#fff;">Void</b> if you need to reverse a recent sale — every void is logged for your records.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">This is also where cashiers spend most of their shift — it doubles as the checkout screen.</p>
                `
                },
                {
                    icon: '',
                    title: 'Products',
                    body: `
                    <p style="margin-bottom:14px;">Products is your full catalog — everything you sell, with pricing and details in one place.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Click <b style="color:#fff;">Add Product</b> to create a new item — name, price, category, barcode, and photo.</li>
                        <li style="margin-bottom:10px;">Set up <b style="color:#fff;">multi-tier wholesale pricing</b> on any product — e.g. a lower price per unit once someone buys 12 or more.</li>
                        <li style="margin-bottom:10px;">Search, filter by category, or scan a barcode to jump straight to a product and edit it.</li>
                        <li style="margin-bottom:10px;">Low-stock items are flagged right in the list, so you know what needs restocking before it runs out.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">A product's stock count updates automatically as sales happen and warehouse stock is transferred in.</p>
                `
                },
                {
                    icon: '',
                    title: 'Warehouse',
                    body: `
                    <p style="margin-bottom:14px;">Warehouse tracks stock before it ever reaches the sales floor — deliveries, batches, and expiry dates.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Log a new <b style="color:#fff;">delivery</b> with quantity, cost, supplier, and expiry date if the item is perishable.</li>
                        <li style="margin-bottom:10px;">Every delivery becomes its own <b style="color:#fff;">batch</b> — so older stock and soon-to-expire stock are always easy to identify.</li>
                        <li style="margin-bottom:10px;">Use <b style="color:#fff;">Transfer to Store</b> to move a quantity from the warehouse onto the shelf, ready to sell.</li>
                        <li style="margin-bottom:10px;">Record <b style="color:#fff;">pull-outs</b> for damaged, expired, or returned stock, with a reason logged for your records.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">Restock and pull-out dates are tracked per batch, giving you a full paper trail for every item that came through your stockroom.</p>
                `
                },
                {
                    icon: '',
                    title: 'Sales',
                    body: `
                    <p style="margin-bottom:14px;">Sales is your order history — every transaction the store has ever recorded, searchable and reviewable.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Browse or search past orders by date, cashier, or receipt number.</li>
                        <li style="margin-bottom:10px;">Open any order to see its full item breakdown, payment method, and totals.</li>
                        <li style="margin-bottom:10px;">Use <b style="color:#fff;">partial void</b> to reverse individual items from a completed sale rather than the whole order — every void is logged with a reason, and unusual patterns are flagged for review.</li>
                        <li style="margin-bottom:10px;">At the end of a shift, the <b style="color:#fff;">Z-read shift report</b> gives a full cash-drawer summary for reconciliation.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">Nothing here can be silently edited — every change leaves an audit trail.</p>
                `
                },
                {
                    icon: '',
                    title: 'Analytics',
                    body: `
                    <p style="margin-bottom:14px;">Analytics turns your sales history into insight — what's actually driving revenue, and what sells together.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">See <b style="color:#fff;">top-selling products</b> and revenue trends over any date range.</li>
                        <li style="margin-bottom:10px;">The <b style="color:#fff;">Combo Recommendations</b> panel finds products that are frequently bought together, so you can bundle or place them side-by-side.</li>
                        <li style="margin-bottom:10px;">Break down revenue by category, time of day, or cashier to spot patterns.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">Use Analytics before restocking or running a promo — it shows you what's actually worth pushing.</p>
                `
                },
                {
                    icon: '',
                    title: 'Forecast',
                    body: `
                    <p style="margin-bottom:14px;">Forecast uses your sales history to predict what you'll need to restock — before you actually run out.</p>
                    <ol style="margin:0 0 14px 20px;padding:0;">
                        <li style="margin-bottom:10px;">Pick a product to see its predicted demand for tomorrow, this week, or this month.</li>
                        <li style="margin-bottom:10px;">Items likely to run low are flagged with a suggested restock quantity.</li>
                        <li style="margin-bottom:10px;">Forecasts improve automatically the longer you use the system — more sales history means more accurate predictions.</li>
                    </ol>
                    <p style="margin:0;padding:12px 14px;background:rgba(77,163,255,.1);border:1px solid rgba(77,163,255,.25);border-radius:10px;font-size:.83rem;">Check Forecast before placing a supplier order — it's the fastest way to avoid both stockouts and overstocking.</p>
                `
                }
            ];

            let currentFeatureGuide = 0;

            function renderFeatureGuide(i) {
                currentFeatureGuide = Math.max(0, Math.min(FEATURE_GUIDES.length - 1, i));
                const f = FEATURE_GUIDES[currentFeatureGuide];
                document.getElementById('feature-guide-icon').textContent = f.icon;
                document.getElementById('feature-guide-heading').textContent = f.title;
                document.getElementById('feature-guide-body').innerHTML = f.body;
                const prevBtn = document.getElementById('feature-guide-prev');
                const nextBtn = document.getElementById('feature-guide-next');
                prevBtn.style.visibility = currentFeatureGuide === 0 ? 'hidden' : 'visible';
                if (currentFeatureGuide === FEATURE_GUIDES.length - 1) {
                    nextBtn.textContent = 'Got it →';
                    nextBtn.onclick = () => closeModal('feature-guide-modal');
                } else {
                    nextBtn.textContent = 'Next →';
                    nextBtn.onclick = () => featureGuideNav(1);
                }
            }

            function openFeatureGuide(i) {
                renderFeatureGuide(i);
                openModal('feature-guide-modal');
            }

            function featureGuideNav(dir) {
                renderFeatureGuide(currentFeatureGuide + dir);
            }
        </script>
    <?php endif; ?>

    <?php if ($page === 'login'): ?>
        <main class="public-auth-bg" style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:var(--bg);position:relative;overflow:hidden;">
            <div style="position:absolute;top:-10%;left:-15%;width:60%;height:120%;background:radial-gradient(circle, rgba(47,127,245,.25) 0%, transparent 70%);pointer-events:none;"></div>
            <div class="login-wrap">
                <div class="login-logo">
                    <?php if (activeShopLogo($storeSettings) !== ''): ?>
                        <img src="<?= htmlspecialchars(logoCacheBuster(activeShopLogo($storeSettings))) ?>" alt="Shop logo" class="login-logo-img" onerror="this.style.display='none'" />
                    <?php else: ?>
                        <!-- Clean default logo — replaced automatically once a real
                             logo is uploaded in Settings → Shop Information. -->
                        <img src="<?= htmlspecialchars(logoCacheBuster(defaultShopLogoUrl())) ?>" alt="Default shop logo" class="login-logo-img" />
                    <?php endif; ?>
                    <h1><?= renderShopNameHtml($storeSettings['shop_name']) ?></h1>
                    <p>Sign in to manage your store</p>
                    <a href="?page=landing" style="display:inline-block;margin-top:8px;font-size:.8rem;color:var(--text3);text-decoration:none;border-bottom:1px dashed var(--text3);">New here? See how it works →</a>
                </div>
                <div class="login-card">
                    <?php if ($lockScreen || $requirePasscode || isset($_GET['enter_code'])): ?>
                        <div style="background:rgba(225,29,72,.07);border:1px solid rgba(225,29,72,.22);border-radius:10px;padding:16px;margin-bottom:18px;">
                            <div style="display:flex;align-items:center;gap:8px;color:var(--rose,#e11d48);font-weight:700;margin-bottom:6px;font-size:1.05rem;">
                                <svg style="width:20px;height:20px;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="3" y="11" width="18" height="11" rx="2" />
                                    <path d="M7 11V7a5 5 0 0110 0v4" />
                                </svg>
                                <?= $lockScreen ? 'Account Locked' : 'Passcode Verification' ?>
                            </div>
                            <p style="font-size:0.875rem;line-height:1.5;color:var(--text, #333);margin:0 0 14px;">
                                <?= $lockScreen
                                    ? 'Your 7-day trial has ended. Please enter the 6-digit access code provided by the Super Admin to activate your account.'
                                    : 'Please enter the 6-digit access code provided by the Super Admin to activate your account.' ?>
                            </p>
                            <?php if ($loginError && !$lockScreen): ?>
                                <div class="error-box" style="margin-bottom:12px;"><?= htmlspecialchars($loginError) ?></div>
                            <?php endif; ?>
                            <form method="POST" action="?page=login" id="passcode-verification-form">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CSRF_TOKEN) ?>" />
                                <input type="hidden" name="action" value="verify_account_code" />
                                <div class="form-group">
                                    <label class="form-label" style="font-weight:600;">Username</label>
                                    <input type="text" name="username" class="form-input" placeholder="Enter username"
                                        value="<?= htmlspecialchars($lockedUsername ?: ($passcodeUsername ?: ($_POST['username'] ?? ''))) ?>" required />
                                </div>
                                <div class="form-group" style="margin-top:10px;">
                                    <label class="form-label" style="font-weight:600;">6-Digit Access Code</label>
                                    <input type="text" name="access_code" maxlength="6" pattern="[0-9]{6}" class="form-input font-mono"
                                        placeholder="••••••" autofocus required autocomplete="one-time-code"
                                        style="font-size:1.5rem;letter-spacing:0.35em;text-align:center;font-weight:700;padding:10px;" />
                                </div>
                                <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:12px;box-shadow:0 6px 18px rgba(47,127,245,.45);">
                                    Activate Account →
                                </button>
                                <div style="text-align:center;margin-top:14px;">
                                    <a href="?page=login" style="font-size:0.82rem;color:var(--text3);text-decoration:none;">← Return to regular sign in</a>
                                </div>
                            </form>
                        </div>
                    <?php else: ?>
                        <h2 style="font-size:1.05rem;font-weight:600;margin-bottom:18px;">Welcome back</h2>
                        <?php if ($signupFlash): ?>
                            <div class="error-box" style="background:rgba(45,122,58,.08);border-color:rgba(45,122,58,.25);color:var(--green);">Congratulations! Your account was created successfully. You can now log in.</div>
                        <?php endif; ?>
                        <?php if ($loginError): ?>
                            <div class="error-box"><?= htmlspecialchars($loginError) ?></div>
                        <?php endif; ?>
                        <form method="POST" action="?page=login">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CSRF_TOKEN) ?>" />
                            <div class="form-group">
                                <label class="form-label">Username</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2" />
                                        <circle cx="12" cy="7" r="4" />
                                    </svg>
                                    <input type="text" name="username" class="form-input" placeholder="Enter username" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" autocomplete="username" autofocus required />
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Password</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" />
                                        <path d="M7 11V7a5 5 0 0110 0v4" />
                                    </svg>
                                    <input type="password" name="password" id="pw-input" class="form-input pw-has-eye" placeholder="Enter password" autocomplete="current-password" required />
                                    <button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button>
                                </div>
                            </div>
                            <div style="display:flex;gap:10px;margin-top:6px;">
                                <a href="?page=signup" class="btn btn-secondary btn-full" style="text-decoration:none;text-align:center;display:flex;align-items:center;justify-content:center;">Sign up</a>
                                <button type="submit" class="btn btn-primary btn-full btn-lg" style="box-shadow:0 6px 18px rgba(47,127,245,.45);">Login →</button>
                            </div>
                        </form>
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:18px;font-size:.85rem;">
                            <a href="?page=forgot" style="color:#0d6efd;text-decoration:none;font-weight:700;">Forgot password?</a>
                            <a href="?page=login&enter_code=1" style="color:var(--text3);text-decoration:none;">Have an activation code? →</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
        <script>
            <?php if ($signupFlash): ?>
                alert('Congratulations! Your account was created successfully. Please log in.');
            <?php endif; ?>
        </script>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     SIGN UP PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'signup'): ?>
        <main class="public-auth-bg" style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:var(--bg);position:relative;overflow:hidden;">
            <div style="position:absolute;top:-10%;left:-15%;width:60%;height:120%;background:radial-gradient(circle, rgba(47,127,245,.25) 0%, transparent 70%);pointer-events:none;"></div>
            <div class="login-wrap">
                <div class="login-logo">
                    <?php if (activeShopLogo($storeSettings) !== ''): ?>
                        <img src="<?= htmlspecialchars(logoCacheBuster(activeShopLogo($storeSettings))) ?>" alt="Shop logo" class="login-logo-img" onerror="this.style.display='none'" />
                    <?php else: ?>
                        <img src="<?= htmlspecialchars(logoCacheBuster(defaultShopLogoUrl())) ?>" alt="Default shop logo" class="login-logo-img" />
                    <?php endif; ?>
                    <h1><?= renderShopNameHtml($storeSettings['shop_name']) ?></h1>
                    <p>Create your admin account</p>
                </div>
                <div class="login-card">
                    <?php if ($signupSuccess): ?>
                        <h2 style="font-size:1.05rem;font-weight:600;margin-bottom:18px;">Account created</h2>
                        <div class="error-box" style="background:rgba(45,122,58,.08);border-color:rgba(45,122,58,.25);color:var(--green);">Your account is ready. Sign in with your new username and password.</div>
                        <a href="?page=login" class="btn btn-primary btn-full btn-lg" style="margin-top:6px;text-align:center;text-decoration:none;display:block;">Go to Sign In →</a>
                    <?php else: ?>
                        <h2 style="font-size:1.05rem;font-weight:600;margin-bottom:18px;">Sign up</h2>
                        <p style="font-size:.82rem;color:var(--text2);margin-bottom:16px;">This creates a full admin account for managing your own store. An email is required so you can recover your account later if you forget your password.</p>
                        <?php if ($signupErrors): ?>
                            <div class="error-box"><?= implode('<br>', array_map('htmlspecialchars', $signupErrors)) ?></div>
                        <?php endif; ?>
                        <form method="POST" action="?page=signup">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CSRF_TOKEN) ?>" />
                            <div class="form-group">
                                <label class="form-label">Full Name</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2" />
                                        <circle cx="12" cy="7" r="4" />
                                    </svg>
                                    <input type="text" name="full_name" class="form-input" placeholder="e.g. Juan Dela Cruz" value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>" autocomplete="name" autofocus required />
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Username</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2" />
                                        <circle cx="12" cy="7" r="4" />
                                    </svg>
                                    <input type="text" name="username" class="form-input" placeholder="3-50 characters, no spaces" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" autocomplete="username" required />
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Email <span style="font-weight:400;color:var(--text3);">(required — for account recovery)</span></label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M2 6h20v12H2z" />
                                        <path d="M22 6l-10 7L2 6" />
                                    </svg>
                                    <input type="email" name="email" class="form-input" placeholder="you@example.com" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" autocomplete="email" required />
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Password</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" />
                                        <path d="M7 11V7a5 5 0 0110 0v4" />
                                    </svg>
                                    <input type="password" name="password" class="form-input pw-has-eye" placeholder="Min 6 characters" autocomplete="new-password" required />
                                    <button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Confirm Password</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" />
                                        <path d="M7 11V7a5 5 0 0110 0v4" />
                                    </svg>
                                    <input type="password" name="confirm_password" class="form-input pw-has-eye" placeholder="Re-enter password" autocomplete="new-password" required />
                                    <button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button>
                                </div>
                            </div>
                            <div style="display:flex;gap:10px;margin-top:6px;">
                                <a href="?page=login" class="btn btn-secondary btn-full" style="text-decoration:none;text-align:center;display:flex;align-items:center;justify-content:center;">Cancel</a>
                                <button type="submit" class="btn btn-primary btn-full btn-lg">Create Account →</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     FORGOT PASSWORD PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'forgot'): ?>
        <main class="public-auth-bg" style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:var(--bg);position:relative;overflow:hidden;">
            <div style="position:absolute;top:-10%;left:-15%;width:60%;height:120%;background:radial-gradient(circle, rgba(47,127,245,.25) 0%, transparent 70%);pointer-events:none;"></div>
            <div class="login-wrap">
                <div class="login-logo">
                    <span class="icon"><svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="7.5" cy="15.5" r="5.5" />
                            <path d="M12 11l8-8m-3 3l2 2m-4 0l2 2" />
                        </svg></span>
                    <h1><?= renderShopNameHtml($storeSettings['shop_name']) ?></h1>
                    <p>Reset your password</p>
                </div>
                <div class="login-card">
                    <h2 style="font-size:1.05rem;font-weight:600;margin-bottom:18px;">Forgot your password?</h2>
                    <?php if ($forgotError): ?>
                        <div class="error-box" style="margin-bottom:12px;"><?= htmlspecialchars($forgotError) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($localResetLink)): ?>
                        <div class="error-box" style="background:rgba(47,127,245,.08);border-color:rgba(47,127,245,.25);color:var(--accent);margin-bottom:12px;">
                            <strong>Local Development Reset Link:</strong><br>
                            <span style="font-size:.82rem;">Since email was not delivered or you are testing locally, you can reset directly:</span><br>
                            <a href="<?= htmlspecialchars($localResetLink) ?>" class="btn btn-primary btn-sm" style="display:inline-block;margin-top:8px;padding:6px 14px;text-decoration:none;">Click Here to Reset Password →</a>
                        </div>
                    <?php endif; ?>
                    <?php if ($forgotMsg): ?>
                        <div class="error-box" style="background:rgba(45,122,58,.08);border-color:rgba(45,122,58,.25);color:var(--green);"><?= htmlspecialchars($forgotMsg) ?></div>
                    <?php else: ?>
                        <p style="font-size:.83rem;color:var(--text2);margin-bottom:16px;">Enter your username or the email on your account. We'll send a reset link if it matches an account.</p>
                        <form method="POST" action="?page=forgot">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CSRF_TOKEN) ?>" />
                            <div class="form-group">
                                <label class="form-label">Username or Email</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2" />
                                        <circle cx="12" cy="7" r="4" />
                                    </svg>
                                    <input type="text" name="identifier" class="form-input" placeholder="Username or email" autofocus required />
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:6px;">Send Reset Link →</button>
                        </form>
                    <?php endif; ?>
                    <div class="login-footer"><a href="?page=login" style="color:var(--accent);text-decoration:none;font-weight:600;">← Back to Sign In</a></div>
                    <div style="margin-top:22px;padding-top:18px;border-top:1px solid var(--border);">
                        <p style="font-size:.8rem;color:var(--text3);line-height:1.6;">We'll email a secure reset link to the address on file for that account — it expires in 1 hour, and only works once. For security, you can request up to 3 reset emails per account per hour; further requests are blocked until the hour resets. If you signed up without an email on file, ask your store admin to reset your password for you from Settings instead.</p>
                    </div>
                </div>
            </div>
        </main>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     RESET PASSWORD PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'reset'): ?>
        <main class="public-auth-bg" style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:var(--bg);position:relative;overflow:hidden;">
            <div style="position:absolute;top:-10%;left:-15%;width:60%;height:120%;background:radial-gradient(circle, rgba(47,127,245,.25) 0%, transparent 70%);pointer-events:none;"></div>
            <div class="login-wrap">
                <div class="login-logo">
                    <span class="icon"><svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="11" width="18" height="11" rx="2" />
                            <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                        </svg></span>
                    <h1><?= renderShopNameHtml($storeSettings['shop_name']) ?></h1>
                    <p>Choose a new password</p>
                </div>
                <div class="login-card">
                    <h2 style="font-size:1.05rem;font-weight:600;margin-bottom:18px;">Reset password</h2>
                    <?php if ($resetSuccess): ?>
                        <div class="error-box" style="background:rgba(45,122,58,.08);border-color:rgba(45,122,58,.25);color:var(--green);">Password updated! You can now sign in.</div>
                        <a href="?page=login" class="btn btn-primary btn-full btn-lg" style="margin-top:6px;text-align:center;text-decoration:none;display:block;">Go to Sign In →</a>
                    <?php elseif (!$resetTokenValid): ?>
                        <div class="error-box">This reset link is invalid or has expired.</div>
                        <a href="?page=forgot" style="color:var(--accent);text-decoration:none;font-weight:600;font-size:.85rem;">Request a new link →</a>
                    <?php else: ?>
                        <?php if ($resetError): ?>
                            <div class="error-box"><?= htmlspecialchars($resetError) ?></div>
                        <?php endif; ?>
                        <form method="POST" action="?page=reset&token=<?= htmlspecialchars($resetToken) ?>">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CSRF_TOKEN) ?>" />
                            <input type="hidden" name="token" value="<?= htmlspecialchars($resetToken) ?>" />
                            <div class="form-group">
                                <label class="form-label">New Password</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" />
                                        <path d="M7 11V7a5 5 0 0110 0v4" />
                                    </svg>
                                    <input type="password" name="new_password" class="form-input pw-has-eye" placeholder="Min 6 characters" autofocus required />
                                    <button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Confirm New Password</label>
                                <div class="input-wrap">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="3" y="11" width="18" height="11" rx="2" />
                                        <path d="M7 11V7a5 5 0 0110 0v4" />
                                    </svg>
                                    <input type="password" name="confirm_password" class="form-input pw-has-eye" placeholder="Re-enter password" required />
                                    <button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:6px;">Update Password →</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    <?php endif; ?>

    <?php if (!$isAuthPage): ?>
        <!-- TRANSFER TO STORE MODAL — moves stock from Warehouse to the Store shelf.
     Used from the Warehouse page's transfer row button and the Forecast page's
     "recommended restock" list. Made page-agnostic (not nested inside any
     single ?page= block) for the same reason as Void Order above — it used
     to live only inside the Analytics page's markup, so document.getElementById
     ('transfer-modal') returned null anywhere else, and clicking transfer on
     Warehouse silently did nothing (openModal() no-ops on a missing element,
     no error shown). -->
        <div class="modal-overlay" id="transfer-modal">
            <div class="modal" style="max-width:380px;">
                <div class="modal-header"><span class="modal-title">Transfer to Store</span><button class="modal-close" onclick="closeModal('transfer-modal')">✕</button></div>
                <p style="font-size:.83rem;color:var(--text2);margin-bottom:14px;">Move stock from Warehouse into the Store shelf.</p>
                <div class="form-group">
                    <label class="form-label">Product</label>
                    <select class="form-select" id="transfer-product"></select>
                </div>
                <!-- Warehouse breakdown — same Cases/Bundle/Pcs split shown in the
         Warehouse table's own columns (splitQtyIntoUnits), so the admin
         can see it here too instead of just one combined number, before
         deciding how much to actually move. -->
                <div class="form-group">
                    <label class="form-label">Warehouse Stock Available</label>
                    <div style="display:flex;gap:6px;text-align:center;">
                        <div style="flex:1;background:var(--surface2);border-radius:8px;padding:8px 4px;">
                            <div style="font-size:.68rem;color:var(--text3);">Cases</div>
                            <div style="font-weight:700;font-size:.92rem;" id="transfer-wh-cases">—</div>
                        </div>
                        <div style="flex:1;background:var(--surface2);border-radius:8px;padding:8px 4px;">
                            <div style="font-size:.68rem;color:var(--text3);">Bundle</div>
                            <div style="font-weight:700;font-size:.92rem;" id="transfer-wh-bundles">—</div>
                        </div>
                        <div style="flex:1;background:var(--surface2);border-radius:8px;padding:8px 4px;">
                            <div style="font-size:.68rem;color:var(--text3);">Pcs</div>
                            <div style="font-weight:700;font-size:.92rem;" id="transfer-wh-pcs">—</div>
                        </div>
                        <div style="flex:1;background:var(--surface2);border-radius:8px;padding:8px 4px;border:1px solid var(--border);">
                            <div style="font-size:.68rem;color:var(--text3);">Total</div>
                            <div style="font-weight:700;font-size:.92rem;" id="transfer-wh-avail">—</div>
                        </div>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Restock Qty (pcs)</label>
                    <input type="number" class="form-input" id="transfer-qty" min="1" placeholder="0" />
                </div>
                <div class="form-group"><label class="form-label">Note</label><input type="text" class="form-input" id="transfer-note" placeholder="e.g. Morning restock" /></div>
                <div style="display:flex;gap:8px;margin-top:6px;">
                    <button type="button" class="btn btn-primary btn-full" onclick="doTransfer()" id="transfer-save-btn">Transfer</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('transfer-modal')">Cancel</button>
                </div>
            </div>
        </div>

        <!-- VOID ORDER MODAL — whole-order (or partial line-item) void via order code
     lookup. Made page-agnostic (not nested inside any single ?page= block)
     so it's reachable both from the admin's Sales page toolbar AND from the
     cashier's Dashboard-only view. -->
        <div class="modal-overlay" id="void-order-modal">
            <div class="modal" style="max-width:460px;">
                <div class="modal-header"><span class="modal-title">Void Order</span><button class="modal-close" onclick="closeVoidOrderModal()">✕</button></div>

                <!-- STEP 1: order code entry, so the cashier doesn't have to scroll history -->
                <div class="form-group">
                    <label class="form-label">Enter Order Code</label>
                    <div style="display:flex;gap:8px;">
                        <input type="text" class="form-input" id="vo-order-code" placeholder="e.g. ORD-195406" style="flex:1;text-transform:uppercase;"
                            onkeydown="if(event.key==='Enter'){event.preventDefault();verifyVoidOrderCode();}" />
                        <button type="button" class="btn btn-secondary" id="vo-verify-btn" onclick="verifyVoidOrderCode()">Verify</button>
                    </div>
                    <div id="vo-lookup-error" style="color:var(--danger);font-size:.8rem;margin-top:6px;display:none;"></div>
                </div>

                <!-- STEP 2: order summary in the Payment Receipt style, revealed once verified -->
                <div id="vo-summary-wrap" style="display:none;margin-top:6px;">
                    <div style="border-top:1px dashed var(--border);margin:12px 0;"></div>
                    <div style="font-family:'SF Mono','Menlo','Consolas','Courier New',monospace;background:#fafafa;color:#1a1a1a;color-scheme:light;border:1px solid var(--border);border-radius:10px;padding:12px;font-size:.82rem;">
                        <div style="font-weight:800;text-align:center;margin-bottom:8px;letter-spacing:.04em;">ORDER SUMMARY</div>
                        <div style="display:flex;justify-content:space-between;margin:3px 0;"><span>Order #</span><strong id="vo-sum-ref">—</strong></div>
                        <div style="display:flex;justify-content:space-between;margin:3px 0;"><span>Cashier</span><strong id="vo-sum-cashier">—</strong></div>
                        <div style="display:flex;justify-content:space-between;margin:3px 0;"><span>Items</span><strong id="vo-sum-items">—</strong></div>
                        <div style="border-top:1px dashed var(--border);margin:8px 0 4px;"></div>
                        <div style="display:flex;justify-content:space-between;font-weight:800;font-size:.95rem;"><span>Original Total</span><strong id="vo-sum-total">—</strong></div>
                    </div>

                    <!-- LINE-ITEM SELECTOR: pick specific products (and how many units of
           each) to void instead of only being able to cancel the whole
           order. Checking every row and leaving qty at max is equivalent to
           a whole-order void — the backend detects that and marks the order
           status VOIDED automatically. -->
                    <div style="display:flex;justify-content:space-between;align-items:center;margin:14px 0 6px;">
                        <label class="form-label" style="margin:0;">Select Items To Void</label>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="voSelectAll()">Select All</button>
                    </div>
                    <div id="vo-items-list" style="max-height:220px;overflow-y:auto;border:1px solid var(--border);border-radius:10px;"></div>

                    <!-- LIVE REFUND BANNER: Shows exact cash amount to return to customer -->
                    <div id="vo-refund-banner" style="background:rgba(192,57,43,0.08);border:1px solid rgba(192,57,43,0.25);border-radius:8px;padding:10px 14px;margin-top:12px;display:flex;justify-content:space-between;align-items:center;">
                        <div style="font-size:.84rem;font-weight:700;color:var(--danger,#C0392B);">Cash Due to Customer:</div>
                        <strong id="vo-refund-total" style="font-size:1.15rem;color:var(--danger,#C0392B);">₱0.00</strong>
                    </div>

                    <!-- REASON FOR VOID / RETURN -->
                    <div class="form-group" style="margin-top:12px;">
                        <label class="form-label">Reason for Void / Return</label>
                        <select class="form-select" id="vo-reason">
                            <option value="Customer Return / Exchange">Customer Return / Exchange</option>
                            <option value="Wrong Item Scanned">Wrong Item Scanned</option>
                            <option value="Damaged / Defective Item">Damaged / Defective Item</option>
                            <option value="Customer Changed Mind">Customer Changed Mind</option>
                            <option value="Cashier / System Error">Cashier / System Error</option>
                            <option value="Other">Other (Audit Log)</option>
                        </select>
                    </div>

                    <!-- STEP 3: password gate, only shown after a valid order is loaded -->
                    <div class="form-group" style="margin-top:12px;">
                        <label class="form-label" id="vo-auth-label">Admin / Owner Password <span style="color:var(--text3);font-weight:400;">(cashier passwords are not accepted)</span></label>
                        <div class="pw-eye-wrap">
                            <input type="password" class="form-input" id="vo-password" placeholder="Enter admin password to authorize" oninput="updateVoidOrderConfirmState()"
                                onkeydown="if(event.key==='Enter'){event.preventDefault();confirmVoidOrder();}" />
                            <button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button>
                        </div>
                    </div>

                    <!-- STEP 4: locked until at least one item is selected AND a password is typed -->
                    <button type="button" class="btn btn-danger btn-full" id="vo-confirm-btn" onclick="confirmVoidOrder()" disabled>Authorize Void &amp; Release Cash Refund</button>
                </div>
            </div>
        </div>
        <!-- ==========================================
         SHARED PRODUCT & WAREHOUSE MODALS (Permanent)
    ========================================== -->
        <!-- ADD/EDIT PRODUCT MODAL -->
        <div class="modal-overlay" id="prod-modal">
            <div class="modal">
                <div class="modal-header">
                    <span class="modal-title" id="prod-modal-title">Add Product</span>
                    <button class="modal-close" onclick="closeModal('prod-modal')">✕</button>
                </div>
                <input type="hidden" id="edit-id" />

                <!-- IMAGE: two separate inputs — camera + gallery, no conflicting wrapper onclick -->
                <div class="form-group">
                    <label class="form-label">Product Image</label>
                    <input type="file" id="img-input-gallery" accept="image/*" style="display:none" onchange="previewImg(event)" />
                    <input type="file" id="img-input-camera" accept="image/*" capture="environment" style="display:none" onchange="previewImg(event)" />
                    <div style="border:2px dashed var(--border);border-radius:var(--r-sm);padding:16px;background:var(--bg);text-align:center;">
                        <img id="img-preview" style="max-height:140px;object-fit:contain;border-radius:8px;display:none;margin:0 auto 10px;width:100%;" />
                        <div id="img-placeholder" style="margin-bottom:10px;">
                            <div style="display:flex;justify-content:center;margin-bottom:4px;"><svg viewBox="0 0 24 24" width="40" height="40" fill="none" stroke="var(--text3)" stroke-width="1.8">
                                    <rect x="3" y="3" width="18" height="18" rx="2" />
                                    <circle cx="8.5" cy="8.5" r="1.5" />
                                    <polyline points="21 15 16 10 5 21" />
                                </svg></div>
                            <div style="font-size:.8rem;color:var(--text3);">No image selected</div>
                        </div>
                        <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('img-input-camera').click()">Camera</button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('img-input-gallery').click()">Gallery</button>
                            <button type="button" class="btn btn-secondary btn-sm" id="img-remove-btn" onclick="removeImg()" style="display:none;color:var(--danger);">✕ Remove</button>
                        </div>
                    </div>
                </div>

                <div class="form-group"><label class="form-label">Product Name *</label><input type="text" class="form-input" id="p-name" placeholder="e.g. Chicken Adobo" /></div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group" style="position:relative;">
                        <label class="form-label">Category</label>
                        <input type="text" class="form-input" id="p-cat-input" placeholder="Type or select…" autocomplete="off" oninput="onCatInputType()" onfocus="openCatDropdown()" onkeydown="dropdownKeyNav(event,'p-cat-dropdown')" />
                        <div id="p-cat-dropdown" class="cat-dropdown"></div>
                        <input type="hidden" id="p-cat" />
                    </div>
                    <div class="form-group">
                        <label class="form-label">Expiry Date</label>
                        <div style="display:flex;gap:6px;">
                            <input type="text" class="form-input" id="p-expiry-display" placeholder="MM/DD/YYYY" inputmode="numeric" maxlength="10" oninput="formatExpiryInput(this)" />
                            <button type="button" class="btn btn-secondary btn-sm" onclick="try{document.getElementById('p-expiry-native').showPicker();}catch(e){document.getElementById('p-expiry-native').click();}" title="Pick a date"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                                    <line x1="16" y1="2" x2="16" y2="6" />
                                    <line x1="8" y1="2" x2="8" y2="6" />
                                    <line x1="3" y1="10" x2="21" y2="10" />
                                </svg></button>
                            <input type="date" id="p-expiry-native" style="position:absolute;opacity:0;width:1px;height:1px;overflow:hidden;" onchange="syncExpiryFromNative()" />
                        </div>
                        <input type="hidden" id="p-expiry" />
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Delivery Date <span style="font-weight:400;color:var(--text3);">(batch received)</span></label>
                    <div style="display:flex;gap:6px;">
                        <input type="text" class="form-input" id="p-delivery-display" placeholder="MM/DD/YYYY" inputmode="numeric" maxlength="10" oninput="formatDeliveryInput(this)" />
                        <button type="button" class="btn btn-secondary btn-sm" onclick="try{document.getElementById('p-delivery-native').showPicker();}catch(e){document.getElementById('p-delivery-native').click();}" title="Pick a date"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
                                <line x1="16" y1="2" x2="16" y2="6" />
                                <line x1="8" y1="2" x2="8" y2="6" />
                                <line x1="3" y1="10" x2="21" y2="10" />
                            </svg></button>
                        <input type="date" id="p-delivery-native" style="position:absolute;opacity:0;width:1px;height:1px;overflow:hidden;" onchange="syncDeliveryFromNative()" />
                    </div>
                    <input type="hidden" id="p-delivery" />
                    <div style="font-size:.72rem;color:var(--text3);margin-top:3px;">Tag this batch so it's easy to find later in Warehouse, Product History, and Stock Movements.</div>
                </div>
                <div class="form-group"><label class="form-label">Description</label><textarea class="form-textarea" id="p-desc" placeholder="Optional description…" style="min-height:55px;"></textarea></div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group">
                        <label class="form-label">Brand</label>
                        <input type="text" class="form-input" id="p-brand" list="p-brand-datalist" placeholder="e.g. C2, Alaska…" autocomplete="off" />
                        <datalist id="p-brand-datalist"></datalist>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Supplier</label>
                        <input type="text" class="form-input" id="p-supplier" list="p-supplier-datalist" placeholder="e.g. ABC Distributors" autocomplete="off" />
                        <datalist id="p-supplier-datalist"></datalist>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Unit of Measurement</label>
                    <div style="display:flex;gap:8px;">
                        <input type="number" class="form-input" id="p-unit-size" min="0" step="0.01" placeholder="e.g. 230" style="flex:1;" data-role="unit-size-number" />
                        <!-- Actual-size holder — shown instead of the number input whenever a
                                 Universal Apparel / Product Size is picked below. Starts pre-filled with the
                                 picked size (e.g. "XL", "M") but stays fully editable so any specific
                                 actual size/weight/fit (e.g. "42", "32x30", "Free Size") can be recorded. -->
                        <input type="text" class="form-input" data-role="unit-size-size" placeholder="Size, e.g. M, 42, 32x30, Free Size" style="flex:1;display:none;" />
                        <select class="form-select" id="p-unit-type" style="flex:1;" onchange="onUnitTypeChange()">
                            <optgroup label="Count &amp; Quantity">
                                <option value="pcs">Pieces / Each (pcs)</option>
                                <option value="pair">Pair (pr)</option>
                                <option value="dozen">Dozen (dz)</option>
                                <option value="pack">Pack / Multi-pack (pk)</option>
                                <option value="booklet">Booklet (bk)</option>
                            </optgroup>
                            <optgroup label="Weight &amp; Mass">
                                <option value="kg">Kilograms (kg)</option>
                                <option value="g">Grams (g)</option>
                                <option value="mg">Milligrams (mg)</option>
                                <option value="lb">Pounds (lb)</option>
                                <option value="oz">Ounces (oz)</option>
                                <option value="ton">Metric Tons (t)</option>
                            </optgroup>
                            <optgroup label="Volume &amp; Capacity">
                                <option value="ml">Milliliters (ml)</option>
                                <option value="L">Liters (L)</option>
                                <option value="gal">Gallons (gal)</option>
                                <option value="qt">Quarts (qt)</option>
                                <option value="pt">Pints (pt)</option>
                                <option value="fl_oz">Fluid Ounces (fl oz)</option>
                            </optgroup>
                            <optgroup label="Dimensions &amp; Area">
                                <option value="mm">Millimeters (mm)</option>
                                <option value="cm">Centimeters (cm)</option>
                                <option value="m">Meters (m)</option>
                                <option value="yd">Yards (yd)</option>
                                <option value="in">Inches (in)</option>
                                <option value="sq_m">Square Meters (sq m)</option>
                                <option value="sq_ft">Square Feet (sq ft)</option>
                                <option value="cu_m">Cubic Meters (cu m)</option>
                                <option value="cu_ft">Cubic Feet (cu ft)</option>
                            </optgroup>
                            <optgroup label="Packaging &amp; Logistics">
                                <option value="case">Case (cs)</option>
                                <option value="box">Box (bx)</option>
                                <option value="roll">Roll (rl)</option>
                                <option value="pallet">Pallet (pl)</option>
                                <option value="bundle">Bundle (bdl)</option>
                            </optgroup>
                            <optgroup label="Dispensing Units">
                                <option value="bottle">Bottle (btl)</option>
                                <option value="tube">Tube (tb)</option>
                                <option value="sachet">Sachet / Pouch (sch)</option>
                                <option value="blister">Blister Pack (bl)</option>
                            </optgroup>
                            <optgroup label="Universal Apparel &amp; Product Sizes">
                                <option value="size|XS">XS (Extra Small)</option>
                                <option value="size|S">Small (S)</option>
                                <option value="size|M">Medium (M)</option>
                                <option value="size|L">Large (L)</option>
                                <option value="size|XL">XL (Extra Large)</option>
                                <option value="size|2XL">2XL / XXL</option>
                                <option value="size|3XL">3XL</option>
                                <option value="size|4XL">4XL</option>
                                <option value="size|5XL">5XL</option>
                                <option value="size|Free Size">Free Size (FS)</option>
                                <option value="size|Custom">Custom Size…</option>
                            </optgroup>
                        </select>
                    </div>
                    <div style="font-size:.74rem;color:var(--text3);margin-top:4px;">e.g. 230 + ml for a 230ml bottle, 1 + kg for a 1kg bag, or 30 + cm for a 30cm item. For clothing, footwear, and sized goods, pick a size from Universal Sizes or enter any custom size (e.g. "XL", "42", "32x30", "Free Size").</div>
                </div>



                <!-- MULTI-UNIT CONFIGURATION & INVENTORY LEDGER -->
                <div style="border-top:1.5px solid var(--border);margin:18px 0 14px;"></div>
                <div style="font-family:'Poppins',sans-serif;font-size:1rem;font-style:italic;color:var(--text);margin-bottom:10px;">Multi-Unit Configuration &amp; Inventory Ledger</div>

                <!-- Piece (base unit — always active) -->
                <div class="form-group" style="background:var(--surface2);border:1.5px solid var(--border);border-radius:var(--r-sm);padding:12px 14px;">
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:9px;flex-wrap:wrap;gap:6px;">
                        <span class="badge badge-orange">PIECE</span>
                        <span style="font-size:.78rem;color:var(--text3);">Base (1 Pc)</span>
                    </div>
                    <div style="display:flex;gap:5px;margin-bottom:4px;">
                        <input type="text" class="form-input" id="p-barcode" placeholder="Auto-generated" style="flex:1;min-width:0;" oninput="_barcodeAutoGenerated=false;const b=document.getElementById('show-qr-btn');if(b)b.style.display=this.value.trim()?'':'none';onBarcodeFieldChange();" />
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openProductBarcodeScan('p-barcode')" title="Scan a real-world barcode with the camera"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" />
                                <circle cx="12" cy="13" r="4" />
                            </svg></button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="genBarcode('p-barcode')" title="Generate new barcode">↺</button>
                    </div>
                    <div id="p-barcode-check" style="font-size:.74rem;margin-bottom:8px;min-height:16px;"></div>
                    <label class="form-label" style="font-size:.72rem;margin-bottom:3px;">Selling Price (₱)</label>
                    <input type="number" class="form-input" id="p-price" placeholder="0.00" min="0" step="any" style="width:100%;" oninput="updatePromoHint()" />

                    <label class="form-label" style="font-size:.72rem;margin-bottom:3px;margin-top:8px;">Cost Price (₱) <span style="font-weight:400;color:var(--text3);">— what you paid, per piece</span></label>
                    <input type="number" class="form-input" id="p-cost" placeholder="0.00" min="0" step="any" style="width:100%;" />
                    <div style="font-size:.72rem;color:var(--text3);margin-top:3px;">Used for Total Stock Value on the Warehouse page — leave blank if unknown.</div>

                    <!-- Promo / Discount Price — optional. When enabled, this price is what
           the Sales grid, Cart, and printed receipt actually charge; the
           regular Selling Price above is kept and shown struck-through so
           the discount is visible everywhere the product appears. -->
                    <div style="margin-top:10px;padding-top:10px;border-top:1px dashed var(--border);">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:.82rem;font-weight:600;">
                            <input type="checkbox" id="p-promo-enabled" onchange="onPromoToggle()" /> Enable Promo / Discount Price
                        </label>
                        <div id="p-promo-wrap" style="display:none;margin-top:8px;">
                            <label class="form-label" style="font-size:.72rem;margin-bottom:3px;">Promo Price (₱)</label>
                            <input type="number" class="form-input" id="p-promo-price" placeholder="e.g. 45.00" min="0" step="any" style="width:100%;" oninput="updatePromoHint()" />
                            <div id="p-promo-hint" style="font-size:.74rem;color:var(--text3);margin-top:4px;"></div>
                        </div>
                    </div>
                </div>

                <!-- Bundle -->
                <div class="form-group" style="background:var(--surface2);border:1.5px solid var(--border);border-radius:var(--r-sm);padding:12px 14px;">
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:9px;flex-wrap:wrap;gap:6px;">
                        <span class="badge badge-green">BUNDLE</span>
                        <div style="display:flex;align-items:center;gap:6px;font-size:.82rem;color:var(--text2);white-space:nowrap;">
                            Contains
                            <input type="number" class="form-input" id="p-pack-qty" placeholder="12" min="1" style="width:60px;padding:7px;" oninput="updatePackHints()" />
                            Pcs
                        </div>
                    </div>
                    <div style="display:flex;gap:5px;margin-bottom:8px;">
                        <input type="text" class="form-input" id="p-pack-barcode" placeholder="Optional" style="flex:1;min-width:0;" />
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openProductBarcodeScan('p-pack-barcode')" title="Scan the bundle's printed barcode"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" />
                                <circle cx="12" cy="13" r="4" />
                            </svg></button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="genBarcode('p-pack-barcode')" title="Generate new barcode">↺</button>
                    </div>
                    <label class="form-label" style="font-size:.72rem;margin-bottom:3px;">Selling Price (₱)</label>
                    <input type="number" class="form-input" id="p-pack-price" placeholder="1,000.00" min="0" step="0.01" style="width:100%;" oninput="updatePromoHint('pack')" />
                    <div style="margin-top:10px;padding-top:10px;border-top:1px dashed var(--border);">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:.8rem;font-weight:600;">
                            <input type="checkbox" id="p-promo-pack-enabled" onchange="onPromoToggle('pack')" /> Enable Bundle Promo Price
                        </label>
                        <div id="p-promo-pack-wrap" style="display:none;margin-top:8px;">
                            <input type="number" class="form-input" id="p-promo-pack-price" placeholder="e.g. 900.00" min="0" step="0.01" style="width:100%;" oninput="updatePromoHint('pack')" />
                            <div id="p-promo-pack-hint" style="font-size:.72rem;color:var(--text3);margin-top:4px;"></div>
                        </div>
                    </div>
                </div>

                <!-- Case -->
                <div class="form-group" style="background:var(--surface2);border:1.5px solid var(--border);border-radius:var(--r-sm);padding:12px 14px;">
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:9px;flex-wrap:wrap;gap:6px;">
                        <span class="badge badge-blue">CASE</span>
                        <div style="display:flex;align-items:center;gap:6px;font-size:.82rem;color:var(--text2);white-space:nowrap;">
                            Contains
                            <input type="number" class="form-input" id="p-case-qty" placeholder="120" min="1" style="width:60px;padding:7px;" oninput="updatePackHints()" />
                            Pcs
                        </div>
                    </div>
                    <div style="display:flex;gap:5px;margin-bottom:8px;">
                        <input type="text" class="form-input" id="p-case-barcode" placeholder="Optional" style="flex:1;min-width:0;" />
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openProductBarcodeScan('p-case-barcode')" title="Scan the case's printed barcode"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" />
                                <circle cx="12" cy="13" r="4" />
                            </svg></button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="genBarcode('p-case-barcode')" title="Generate new barcode">↺</button>
                    </div>
                    <label class="form-label" style="font-size:.72rem;margin-bottom:3px;">Selling Price (₱)</label>
                    <input type="number" class="form-input" id="p-case-price" placeholder="9,000.00" min="0" step="0.01" style="width:100%;" oninput="updatePromoHint('case')" />
                    <div style="margin-top:10px;padding-top:10px;border-top:1px dashed var(--border);">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:.8rem;font-weight:600;">
                            <input type="checkbox" id="p-promo-case-enabled" onchange="onPromoToggle('case')" /> Enable Case Promo Price
                        </label>
                        <div id="p-promo-case-wrap" style="display:none;margin-top:8px;">
                            <input type="number" class="form-input" id="p-promo-case-price" placeholder="e.g. 8,200.00" min="0" step="0.01" style="width:100%;" oninput="updatePromoHint('case')" />
                            <div id="p-promo-case-hint" style="font-size:.72rem;color:var(--text3);margin-top:4px;"></div>
                        </div>
                    </div>
                </div>

                <!-- PHYSICAL QUANTITY TRACKING -->
                <div style="border-top:1.5px solid var(--border);margin:4px 0 14px;"></div>
                <div style="font-family:'Poppins',sans-serif;font-size:1rem;font-style:italic;color:var(--text);margin-bottom:6px;">Physical Quantity Tracking</div>
                <div style="font-size:.74rem;color:var(--text3);margin-bottom:10px;">Enter stock however it's counted — by Case/Bundle when the ledger above is filled in, or straight Pcs if not. Everything is combined into a total automatically.</div>

                <div class="form-group">
                    <label class="form-label">Store Stock</label>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <div id="p-qty-cases-wrap" style="flex:1;min-width:72px;display:none;">
                            <label style="font-size:.68rem;color:var(--text3);display:block;margin-bottom:3px;">Cases</label>
                            <input type="number" class="form-input" id="p-qty-cases" min="0" placeholder="0" style="padding:8px;" oninput="updatePackHints()" />
                        </div>
                        <div id="p-qty-bundles-wrap" style="flex:1;min-width:72px;display:none;">
                            <label style="font-size:.68rem;color:var(--text3);display:block;margin-bottom:3px;">Bundles</label>
                            <input type="number" class="form-input" id="p-qty-bundles" min="0" placeholder="0" style="padding:8px;" oninput="updatePackHints()" />
                        </div>
                        <div style="flex:1;min-width:72px;">
                            <label id="p-qty-loose-label" style="font-size:.68rem;color:var(--text3);display:block;margin-bottom:3px;">Pcs</label>
                            <input type="number" class="form-input" id="p-qty-loose" min="0" placeholder="0" style="padding:8px;" oninput="updatePackHints()" />
                        </div>
                    </div>
                    <div id="p-qty-hint" style="font-size:.8rem;color:var(--text2);margin-top:6px;font-weight:600;"></div>
                    <input type="hidden" id="p-qty" />
                </div>

                <div class="form-group">
                    <label class="form-label">Low Stock Alert Threshold</label>
                    <input type="number" class="form-input" id="p-low-stock-threshold" min="0" placeholder="5" />
                    <div style="font-size:.74rem;color:var(--text3);margin-top:4px;">Warn when Store Stock falls to or below this number. Default is 5.</div>
                </div>

                <div class="form-group">
                    <label class="form-label">Warehouse Stock</label>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <div id="p-wh-qty-cases-wrap" style="flex:1;min-width:72px;display:none;">
                            <label style="font-size:.68rem;color:var(--text3);display:block;margin-bottom:3px;">Cases</label>
                            <input type="number" class="form-input" id="p-wh-qty-cases" min="0" placeholder="0" style="padding:8px;" oninput="updatePackHints()" />
                        </div>
                        <div id="p-wh-qty-bundles-wrap" style="flex:1;min-width:72px;display:none;">
                            <label style="font-size:.68rem;color:var(--text3);display:block;margin-bottom:3px;">Bundles</label>
                            <input type="number" class="form-input" id="p-wh-qty-bundles" min="0" placeholder="0" style="padding:8px;" oninput="updatePackHints()" />
                        </div>
                        <div style="flex:1;min-width:72px;">
                            <label id="p-wh-qty-loose-label" style="font-size:.68rem;color:var(--text3);display:block;margin-bottom:3px;">Pcs</label>
                            <input type="number" class="form-input" id="p-wh-qty-loose" min="0" placeholder="0" style="padding:8px;" oninput="updatePackHints()" />
                        </div>
                    </div>
                    <div id="p-wh-qty-hint" style="font-size:.8rem;color:var(--text2);margin-top:6px;font-weight:600;"></div>
                    <input type="hidden" id="p-wh-qty" />
                </div>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;margin-bottom:6px;">
                    <input type="checkbox" id="p-auto-convert" style="width:16px;height:16px;accent-color:var(--accent);" />
                    <span style="font-size:.82rem;color:var(--text2);">Auto-convert bulk cases to pieces when retail stock runs low</span>
                </label>
                <!-- Barcode Preview -->
                <div id="qr-preview-wrap" style="display:none;background:var(--surface2);border-radius:var(--r-sm);padding:14px;text-align:center;margin-bottom:14px;">
                    <div style="font-size:.72rem;color:var(--text3);margin-bottom:8px;text-transform:uppercase;letter-spacing:.05em;">Product Barcode (CODE128)</div>
                    <canvas id="barcode-canvas" style="max-width:100%;height:auto;display:block;margin:0 auto;background:#fff;border-radius:6px;image-rendering:crisp-edges;"></canvas>
                    <!-- Hidden SVG used only as intermediate render target — never shown -->
                    <svg id="barcode-svg" style="position:absolute;left:-9999px;top:-9999px;visibility:hidden;" aria-hidden="true"></svg>
                    <div style="margin-top:8px;display:flex;gap:6px;justify-content:center;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="downloadBarcode()">Download</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="printBarcode()">Print</button>
                    </div>
                </div>
                <div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-primary" style="flex:2;" onclick="saveProduct()" id="save-prod-btn">Save Product</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="show-qr-btn" onclick="showQRPreview()" style="display:none;">Barcode</button>
                    <button type="button" class="btn btn-danger btn-sm" id="delete-prod-btn" onclick="deleteProduct()" style="display:none;">Delete</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('prod-modal')">Cancel</button>
                </div>
            </div>
        </div>

        <!-- CATEGORY MODAL -->
        <div class="modal-overlay" id="cat-modal">
            <div class="modal" style="max-width:380px;">
                <div class="modal-header"><span class="modal-title">Categories</span><button class="modal-close" onclick="closeModal('cat-modal')">✕</button></div>
                <div id="cat-list" style="margin-bottom:14px;"></div>
                <div style="display:flex;gap:7px;">
                    <input type="text" class="form-input" id="new-cat-input" placeholder="New category name…" style="flex:1;" onkeydown="if(event.key==='Enter')addCat()" />
                    <button type="button" class="btn btn-primary" onclick="addCat()">Add</button>
                </div>
            </div>
        </div>

        <!-- SCAN-TO-ADD BARCODE MODAL — used from the Add/Edit Product form so the
     product's barcode is the REAL barcode printed on the item, not a
     typed/guessed value. Checks live for duplicates so owner and staff
     can't accidentally register the same barcode on two different products. -->
        <div class="modal-overlay" id="prod-scan-modal" style="z-index:2200;">
            <div class="modal" style="max-width:420px;">
                <div class="modal-header">
                    <span class="modal-title" id="prod-scan-title">Scan Product Barcode</span>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="switchScannerCamera()" title="Switch Camera" style="padding:4px 8px;font-size:12px;">Switch</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="toggleScannerTorch()" title="Flashlight" style="padding:4px 8px;font-size:12px;">Light</button>
                        <button class="modal-close" onclick="closeProductBarcodeScan()">✕</button>
                    </div>
                </div>
                <div style="background:#000;border-radius:12px;overflow:hidden;margin-bottom:14px;position:relative;">
                    <video id="prod-scan-video" style="width:100%;display:block;" autoplay playsinline></video>
                    <div style="position:absolute;inset:0;pointer-events:none;display:flex;align-items:center;justify-content:center;">
                        <div style="width:240px;height:90px;border:3px solid var(--accent);border-radius:6px;box-shadow:0 0 0 9999px rgba(0,0,0,.5);"></div>
                    </div>
                </div>
                <div id="prod-scan-status" style="text-align:center;font-size:.85rem;color:var(--text3);margin-bottom:10px;">Point the camera at the product's printed barcode — for a new product, this frame is also used as its photo</div>
                <div style="display:flex;gap:7px;">
                    <input type="text" class="form-input" id="prod-scan-manual" placeholder="Or type it manually…" style="flex:1;" onkeydown="if(event.key==='Enter')confirmProductBarcode(this.value)" />
                    <button type="button" class="btn btn-primary btn-sm" onclick="confirmProductBarcode(document.getElementById('prod-scan-manual').value)">Use</button>
                </div>
            </div>
        </div>

        <!-- NEW DELIVERY MODAL (multi-product, one supplier drop-off — each line
                 item becomes its own FEFO batch, split across warehouse/store) -->
        <div class="modal-overlay" id="new-delivery-modal">
            <div class="modal" style="max-width:460px;">
                <div class="modal-header"><span class="modal-title">New Delivery</span><button class="modal-close" onclick="closeModal('new-delivery-modal')">✕</button></div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group"><label class="form-label">Supplier / Reference</label><input type="text" class="form-input" id="nd-supplier" list="nd-supplier-list" placeholder="e.g. ABC Distributors" autocomplete="off" /><datalist id="nd-supplier-list"></datalist></div>
                    <div class="form-group"><label class="form-label">Delivery Date</label><input type="date" class="form-input" id="nd-date" /></div>
                </div>
                <div class="form-group"><label class="form-label">Note <span style="font-weight:400;color:var(--text3);">(optional)</span></label><input type="text" class="form-input" id="nd-note" placeholder="e.g. Invoice #1234" /></div>
                <div style="font-size:.78rem;color:var(--text2);font-weight:600;margin:10px 0 6px;">Products in this delivery</div>
                <div id="nd-items" style="display:flex;flex-direction:column;gap:10px;"></div>
                <div style="display:flex;gap:8px;margin-top:8px;">
                    <button type="button" class="btn btn-secondary btn-sm" style="flex:1;" onclick="addDeliveryLineItem()">+ Add Product</button>
                    <button type="button" class="btn btn-secondary btn-sm" style="flex:1;" onclick="openDeliveryBarcodeScanAuto()" title="Scan product barcode with mobile camera">Scan Product</button>
                </div>
                <div style="display:flex;gap:8px;margin-top:14px;">
                    <button type="button" class="btn btn-primary btn-full" onclick="saveNewDelivery()" id="nd-save-btn">Save Delivery</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('new-delivery-modal')">Cancel</button>
                </div>
            </div>
        </div>

        <!-- QUICK RESTOCK MODAL (from alert banner) -->
        <div class="modal-overlay" id="quick-restock-modal">
            <div class="modal" style="max-width:400px;">
                <div class="modal-header"><span class="modal-title">Quick Restock</span><button class="modal-close" onclick="closeModal('quick-restock-modal')">✕</button></div>
                <input type="hidden" id="qr-product-id" />
                <p style="font-size:.84rem;color:var(--text2);margin-bottom:12px;font-weight:600;" id="qr-product-name">—</p>
                <div class="form-group">
                    <label class="form-label">Destination</label>
                    <select class="form-select" id="qr-destination" onchange="_qrUpdateTotal()">
                        <option value="store">Store Shelf</option>
                        <option value="warehouse">Warehouse Stock</option>
                    </select>
                </div>
                <div id="qr-unit-hint" style="font-size:.72rem;color:var(--text3);margin:-4px 0 8px;"></div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:6px;">
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Cases</label><input type="number" class="form-input" id="qr-cases" min="0" placeholder="0" oninput="_qrUpdateTotal()" /></div>
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Bundle</label><input type="number" class="form-input" id="qr-bundle" min="0" placeholder="0" oninput="_qrUpdateTotal()" /></div>
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Pcs</label><input type="number" class="form-input" id="qr-pcs" min="0" placeholder="0" oninput="_qrUpdateTotal()" /></div>
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Total</label><input type="text" class="form-input" id="qr-total" readonly value="0" style="font-weight:700;background:var(--surface2);" /></div>
                </div>
                <div class="form-group"><label class="form-label">Cost Price <span style="font-weight:400;color:var(--text3);">(optional)</span></label><input type="number" class="form-input" id="qr-cost-price" min="0" step="0.01" placeholder="0.00" /></div>
                <div class="form-group"><label class="form-label">Supplier / Reference (Optional)</label><input type="text" class="form-input" id="qr-supplier" placeholder="e.g. ABC Distributors, Inv#1234" /></div>
                <div class="form-group">
                    <label class="form-label">Restocking Date</label>
                    <input type="date" class="form-input" id="qr-restock-date" />
                    <div style="font-size:.72rem;color:var(--text3);margin-top:3px;">The day this delivery/restock actually happened.</div>
                </div>
                <div class="form-group">
                    <label class="form-label">Expiration Date (Optional)</label>
                    <input type="date" class="form-input" id="qr-expiry" />
                </div>
                <div style="display:flex;gap:8px;margin-top:6px;">
                    <button type="button" class="btn btn-primary btn-full" onclick="submitQuickRestock()" id="qr-save-btn">Save Stock</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('quick-restock-modal')">Cancel</button>
                </div>
            </div>
        </div>

        <!-- PULL-OUT / RETURNS MODAL (from alert banner) -->
        <div class="modal-overlay" id="pullout-modal">
            <div class="modal" style="max-width:400px;">
                <div class="modal-header"><span class="modal-title">Pull-Out / Adjust Stock</span><button class="modal-close" onclick="closeModal('pullout-modal')">✕</button></div>
                <input type="hidden" id="po-product-id" />
                <p style="font-size:.84rem;color:var(--text2);margin-bottom:12px;font-weight:600;" id="po-product-name">—</p>
                <div class="form-group">
                    <label class="form-label">Pull-out From</label>
                    <select class="form-select" id="po-location" onchange="onPulloutLocationChange()">
                        <option value="store">Store Shelf</option>
                        <option value="warehouse">Warehouse Stock</option>
                    </select>
                </div>
                <div id="po-unit-hint" style="font-size:.72rem;color:var(--text3);margin:-4px 0 8px;"></div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:6px;">
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Cases</label><input type="number" class="form-input" id="po-cases" min="0" placeholder="0" oninput="_poUpdateTotal()" /></div>
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Bundle</label><input type="number" class="form-input" id="po-bundle" min="0" placeholder="0" oninput="_poUpdateTotal()" /></div>
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Pcs</label><input type="number" class="form-input" id="po-pcs" min="0" placeholder="0" oninput="_poUpdateTotal()" /></div>
                    <div class="form-group"><label class="form-label" style="font-size:.72rem;">Total</label><input type="text" class="form-input" id="po-total" readonly value="0" style="font-weight:700;background:var(--surface2);" /></div>
                </div>
                <div class="form-group">
                    <label class="form-label">Pull-out Date</label>
                    <input type="date" class="form-input" id="po-date" />
                    <div style="font-size:.72rem;color:var(--text3);margin-top:3px;">The day this was actually pulled from stock.</div>
                </div>
                <div class="form-group">
                    <label class="form-label">Reason Code</label>
                    <div style="display:flex;flex-direction:column;gap:6px;font-size:.85rem;">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="radio" name="po-reason" value="DAMAGE_ON_DELIVERY" checked onclick="onPulloutReasonChange()" /> Damaged on Delivery</label>
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="radio" name="po-reason" value="EXPIRED" onclick="onPulloutReasonChange()" /> Expired</label>
                        <label id="po-reason-customer-return-wrap" style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="radio" name="po-reason" value="CUSTOMER_RETURN" onclick="onPulloutReasonChange()" /> Customer Return</label>
                        <label id="po-reason-return-to-supplier-wrap" style="display:none;align-items:center;gap:8px;cursor:pointer;"><input type="radio" name="po-reason" value="RETURN_TO_SUPPLIER" onclick="onPulloutReasonChange()" /> Return to Supplier</label>
                    </div>
                </div>
                <div class="form-group" id="po-rts-hint-wrap" style="display:none;">
                    <div style="font-size:.72rem;color:var(--text3);background:var(--surface2);border-radius:8px;padding:8px 10px;">Removed from warehouse stock now. If the supplier sends a replacement later, record it as a new delivery — this isn't tracked as a pending return.</div>
                </div>
                <div class="form-group" id="po-return-action-wrap" style="display:none;">
                    <label class="form-label">Customer Return — Disposition</label>
                    <select class="form-select" id="po-return-action">
                        <option value="restock">Return to active inventory</option>
                        <option value="discard">Flag as defective/damaged (write-off)</option>
                    </select>
                </div>
                <div class="form-group"><label class="form-label">Note (Optional)</label><input type="text" class="form-input" id="po-note" placeholder="Optional details…" /></div>
                <div style="display:flex;gap:8px;margin-top:6px;">
                    <button type="button" class="btn btn-primary btn-full" onclick="submitPullout()" id="po-save-btn">Submit Report</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('pullout-modal')">Cancel</button>
                </div>
            </div>
        </div>

        <!-- STOCK MOVEMENT MODAL -->
        <div class="modal-overlay" id="move-modal">
            <div class="modal" style="max-width:400px;">
                <div class="modal-header"><span class="modal-title" id="move-modal-title">Stock Movement</span><button class="modal-close" onclick="closeModal('move-modal')">✕</button></div>
                <div class="form-group">
                    <label class="form-label">Product</label>
                    <select class="form-select" id="move-product"></select>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group">
                        <label class="form-label">Type</label>
                        <select class="form-select" id="move-type" onchange="toggleMoveBatchFields()">
                            <option value="in">Stock In (Restock)</option>
                            <option value="out">Stock Out (Remove)</option>
                        </select>
                    </div>
                    <div class="form-group"><label class="form-label">Quantity</label><input type="number" class="form-input" id="move-qty" min="1" placeholder="0" /></div>
                </div>
                <div class="form-group">
                    <label class="form-label">Target Location</label>
                    <select class="form-select" id="move-target">
                        <option value="warehouse">Warehouse Stock</option>
                        <option value="store">Store Shelf</option>
                    </select>
                </div>
                <div id="move-batch-fields" style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group"><label class="form-label">Cost Price <span style="font-weight:400;color:var(--text3);">(optional)</span></label><input type="number" class="form-input" id="move-cost-price" min="0" step="0.01" placeholder="0.00" /></div>
                    <div class="form-group"><label class="form-label">Expiry Date <span style="font-weight:400;color:var(--text3);">(optional)</span></label><input type="date" class="form-input" id="move-expiry-date" /></div>
                </div>
                <div class="form-group"><label class="form-label">Note / Reason</label><input type="text" class="form-input" id="move-note" placeholder="e.g. Delivery received, Damaged goods…" /></div>
                <div style="display:flex;gap:8px;margin-top:6px;">
                    <button type="button" class="btn btn-primary btn-full" onclick="saveMovement()" id="save-move-btn">Save Movement</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('move-modal')">Cancel</button>
                </div>
            </div>
        </div>

        <!-- PRODUCT DETAILS MODAL — complete detail view based on everything set in
     Add Product (pricing incl. promo, packaging tiers, stock, expiry, brand/
     supplier, etc.), plus that product's own recent stock movements. -->
        <div class="modal-overlay" id="wh-details-modal">
            <div class="modal" style="max-width:640px;max-height:90vh;overflow-y:auto;">
                <div class="modal-header"><span class="modal-title">Product Details</span><button class="modal-close" onclick="closeModal('wh-details-modal')">✕</button></div>
                <div id="wh-details-body">Loading…</div>
            </div>
        </div>


    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     DASHBOARD PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'dashboard'): ?>
        <main class="page">
            <div class="container">
                <div class="page-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                    <div>
                        <h1 class="page-title">Good <span id="greet">Day</span></h1>
                        <p class="page-sub" id="shop-name"><?= htmlspecialchars((!empty($storeSettings['shop_name']) && $storeSettings['shop_name'] !== 'PANGGA STORE' && $storeSettings['shop_name'] !== 'PANGGA POS' && $storeSettings['shop_name'] !== 'POS SYSTEM') ? $storeSettings['shop_name'] : 'ProCast') ?></p>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openCashDrawer(false)" title="Open Cash Drawer (Kick)" style="display:inline-flex;align-items:center;gap:4px;font-weight:600;">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="4" width="20" height="16" rx="2" />
                                <path d="M6 12h12" />
                                <circle cx="12" cy="16" r="1" />
                            </svg> Drawer
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openHardwareModal()" title="Hardware Devices & Diagnostics" style="display:inline-flex;align-items:center;gap:4px;font-weight:600;">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="3" width="20" height="14" rx="2" />
                                <line x1="8" y1="21" x2="16" y2="21" />
                                <line x1="12" y1="17" x2="12" y2="21" />
                            </svg> Devices
                        </button>
                        <button type="button" class="btn btn-sm" onclick="openVoidOrderModal()" style="background:#C0392B;color:#fff;border:none;font-weight:700;">Void</button>
                        <button class="btn btn-primary btn-sm" onclick="openModal('cart-modal')">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle;margin-right:2px;">
                                <circle cx="9" cy="21" r="1" />
                                <circle cx="20" cy="21" r="1" />
                                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6" />
                            </svg> Cart <span id="cart-badge" style="background:#fff;color:var(--accent);border-radius:99px;padding:1px 6px;font-size:.68rem;margin-left:2px;">0</span>
                        </button>
                    </div>
                </div>
                <?php if ($isTrialAccount): ?>
                    <div class="trial-banner" style="background:linear-gradient(90deg, rgba(245,158,11,0.12), rgba(245,158,11,0.06));border:1.5px solid rgba(245,158,11,0.35);border-radius:10px;padding:12px 16px;margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                        <div style="display:flex;align-items:center;gap:10px;">
                            <span style="font-size:1.3rem;">⏱️</span>
                            <div>
                                <div style="font-weight:700;color:#92400e;font-size:0.95rem;">7-Day Free Trial Active</div>
                                <div style="font-size:0.8rem;color:#78350f;">Your store account is active under the 7-day free trial with <strong><?= $trialDaysLeft ?> <?= $trialDaysLeft === 1 ? 'day' : 'days' ?> remaining</strong> (trial ends <?= htmlspecialchars(date('M j, Y g:ia', strtotime((string)$currentUser['trial_ends_at']))) ?>).</div>
                            </div>
                        </div>
                        <span class="badge" style="background:#fef3c7;color:#92400e;border:1px solid #fcd34d;font-weight:700;font-size:0.8rem;padding:4px 10px;border-radius:8px;">Trial Mode</span>
                    </div>
                <?php endif; ?>
                <!-- Stats -->
                <div class="grid-4" style="margin-bottom:24px;">
                    <div class="stat-card orange">
                        <div class="stat-label">Today's Sales</div>
                        <div class="stat-value" id="s-today-rev">—</div>
                        <div class="stat-sub" id="s-today-cnt">—</div>
                    </div>
                    <div class="stat-card red">
                        <div class="stat-label" style="display:flex;align-items:center;justify-content:space-between;gap:4px;">
                            <span>Revenue</span>
                            <!-- Today/7-Day/30-Day/All toggle — the same one appears on the
                                 Profit card below, and both are kept in sync by setDashPeriod()
                                 so either button set switches both cards together. -->
                            <span class="stat-period-group" data-card="rev"></span>
                        </div>
                        <div class="stat-value" id="s-week">—</div>
                        <div class="stat-sub" id="s-week-label">7-day revenue</div>
                    </div>
                    <div class="stat-card purple">
                        <div class="stat-label" style="display:flex;align-items:center;justify-content:space-between;gap:4px;">
                            <span>Profit</span>
                            <span class="stat-period-group" data-card="profit"></span>
                        </div>
                        <div class="stat-value" id="s-profit">—</div>
                        <div class="stat-sub" id="s-profit-label">7-day profit</div>
                    </div>
                    <div class="stat-card green">
                        <div class="stat-label">Products</div>
                        <div class="stat-value" id="s-prods">—</div>
                        <div class="stat-sub" id="s-lowstock">—</div>
                    </div>
                </div>

                <?php if (!$isCashierRole): ?>
                    <!-- ══════════════════════════════════════════
       AI HIGHLIGHTS — Forecasting & Combo Recommendations
       Presented as their own feature cards so they read as a
       standalone smart-insights system, not a buried sub-tab.
       Owner-only — the cashier's dashboard is Sales-focused.
  ══════════════════════════════════════════ -->
                    <div class="card ai-highlights-wrap" style="margin-bottom:14px;padding:0;overflow:hidden;">
                        <div class="card-title collapse-toggle ai-highlights-toggle" onclick="toggleCollapseCard('ai-highlights-body', this)" style="cursor:pointer;display:none;align-items:center;justify-content:space-between;padding:10px 14px;margin:0;">
                            <span style="font-weight:700;font-size:.88rem;">AI Insights (Forecast &amp; Combos)</span>
                            <span class="collapse-chevron">▾</span>
                        </div>
                        <div id="ai-highlights-body" class="collapse-body ai-highlights-body">
                            <div class="ai-highlights" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(260px, 1fr));gap:16px;">
                                <a href="?page=forecast" class="ai-card ai-card-forecast">
                                    <div class="ai-card-icon"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M23 6l-9.5 9.5-5-5L1 18" />
                                            <polyline points="17 6 23 6 23 12" />
                                        </svg></div>
                                    <div class="ai-card-body">
                                        <div class="ai-card-eyebrow">AI-Powered</div>
                                        <div class="ai-card-title">Demand Forecasting</div>
                                        <div class="ai-card-desc">See how much of each product you'll likely sell tomorrow, this week, or this month — and exactly what to restock.</div>
                                        <div class="ai-card-stats" id="dash-fc-preview">
                                            <span class="ai-mini-stat"><span class="ai-mini-num" id="dash-fc-count">—</span><span class="ai-mini-lbl">products tracked</span></span>
                                            <span class="ai-mini-stat"><span class="ai-mini-num" id="dash-fc-restock">—</span><span class="ai-mini-lbl">need restock</span></span>
                                        </div>
                                        <div class="ai-card-cta">Open Forecast →</div>
                                    </div>
                                </a>

                                <a href="?page=analytics#combo" class="ai-card ai-card-combo" onclick="localStorage.setItem('_gotoCombo','1')">
                                    <div class="ai-card-icon"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z" />
                                            <line x1="3" y1="6" x2="21" y2="6" />
                                            <path d="M16 10a4 4 0 0 1-8 0" />
                                        </svg></div>
                                    <div class="ai-card-body">
                                        <div class="ai-card-eyebrow">AI-Powered</div>
                                        <div class="ai-card-title">Combo Recommendations</div>
                                        <div class="ai-card-desc">Discover which products sell well together, so you can bundle, place them side-by-side, or upsell at checkout.</div>
                                        <div class="ai-card-stats" id="dash-combo-preview">
                                            <span class="ai-mini-stat"><span class="ai-mini-num" id="dash-combo-count">—</span><span class="ai-mini-lbl">pairs found</span></span>
                                            <span class="ai-mini-stat"><span class="ai-mini-lbl">Smart Bundles</span></span>
                                        </div>
                                        <div class="ai-card-cta">View Combos →</div>
                                    </div>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Top Sellers — collapsible card -->
                <div class="card" style="margin-bottom:18px;">
                    <div class="card-title collapse-toggle" onclick="toggleCollapseCard('top-sellers-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                        <span>Top Sellers</span><span class="collapse-chevron">▾</span>
                    </div>
                    <div id="top-sellers-wrap" class="collapse-body" style="display:none;">
                        <div id="top-sellers">
                            <div style="text-align:center;padding:16px;color:var(--text3);font-size:.83rem;">Loading…</div>
                        </div>
                    </div>
                </div>

                <!-- Products -->
                <div class="dash-layout" style="margin-bottom:24px;">
                    <div>
                        <div style="display:flex;gap:8px;margin-bottom:12px;">
                            <div class="search-wrap" style="flex:1;position:relative;">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <circle cx="11" cy="11" r="8" />
                                    <line x1="21" y1="21" x2="16.65" y2="16.65" />
                                </svg>
                                <input type="text" class="form-input search-input" id="search-inp" placeholder="Search products…" oninput="onDashSearchInput(this)" onfocus="onDashSearchInput(this)" onblur="hideDashSearchSuggestSoon()" onkeydown="onDashSearchKeyDown(event)" autocomplete="off" />
                                <div id="dash-search-suggest" class="search-suggest-dropdown" style="display:none;"></div>
                            </div>
                        </div>
                        <?php if (!$isCashierRole): ?>
                            <div class="dash-stock-source-bar">
                                <div class="dash-stock-source-title">
                                    <span style="font-size:.82rem;font-weight:700;color:var(--text);">Stock Source:</span>
                                    <span style="font-size:.72rem;color:var(--text3);">(Admin/Owner Mode)</span>
                                </div>
                                <div class="dash-src-group" id="dash-stock-source-tabs">
                                    <button type="button" class="btn btn-sm dash-src-btn active" id="dash-src-store" onclick="setDashStockSource('store', this)" title="Store Stock">
                                        <span class="src-lbl-full">Store Stock</span>
                                        <span class="src-lbl-short">Store</span>
                                    </button>
                                    <button type="button" class="btn btn-sm dash-src-btn" id="dash-src-warehouse" onclick="setDashStockSource('warehouse', this)" title="Warehouse Stock">
                                        <span class="src-lbl-full">Warehouse Stock</span>
                                        <span class="src-lbl-short">Warehouse</span>
                                    </button>
                                    <button type="button" class="btn btn-sm dash-src-btn" id="dash-src-all" onclick="setDashStockSource('all', this)" title="All / Combined Stock">
                                        <span class="src-lbl-full">All / Combined</span>
                                        <span class="src-lbl-short">All Stock</span>
                                    </button>
                                </div>
                            </div>
                        <?php endif; ?>
                        <div class="cat-scroll" id="cat-pills" style="margin-bottom:14px;"></div>
                        <div class="grid-4 fade-in" id="prods-grid">
                            <div style="grid-column:1/-1;text-align:center;padding:40px;color:var(--text3);">Loading…</div>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <!-- CART MODAL -->
        <div class="modal-overlay" id="cart-modal">
            <div class="modal" style="max-width:720px;width:96%;max-height:95vh;padding:22px;">
                <div class="modal-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                    <div style="display:flex;align-items:center;gap:10px;">
                        <span class="modal-title">Cart</span>
                        <button type="button" class="btn btn-secondary btn-sm" id="cart-camera-btn" onclick="toggleCartCameraScanner()" title="Scan barcodes with camera" style="display:inline-flex;align-items:center;gap:6px;padding:4px 10px;font-size:.82rem;border-radius:6px;">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" />
                                <circle cx="12" cy="13" r="4" />
                            </svg>
                            <span id="cart-camera-btn-text">Camera Scan</span>
                        </button>
                    </div>
                    <div style="display:flex;align-items:center;gap:10px;">
                        <button class="modal-close" onclick="closeModal('cart-modal')">✕</button>
                    </div>
                </div>
                <!-- Inline Camera Scanner Panel inside Cart -->
                <div id="cart-camera-panel" style="display:none;margin-bottom:12px;background:#000;border-radius:10px;overflow:hidden;border:1px solid var(--border);">
                    <div style="position:relative;width:100%;max-height:190px;overflow:hidden;display:flex;align-items:center;justify-content:center;background:#000;">
                        <video id="cart-scan-video" style="width:100%;max-height:190px;object-fit:cover;display:block;" autoplay playsinline muted></video>
                        <div style="position:absolute;inset:0;pointer-events:none;display:flex;align-items:center;justify-content:center;">
                            <div style="width:200px;height:75px;border:2px solid var(--accent);border-radius:6px;box-shadow:0 0 0 9999px rgba(0,0,0,.45);"></div>
                        </div>
                    </div>
                    <div style="display:flex;align-items:center;justify-content:space-between;padding:7px 10px;background:var(--card-bg, #111a2e);border-top:1px solid var(--border);gap:6px;flex-wrap:wrap;">
                        <div id="cart-scan-status" style="font-size:.8rem;color:var(--text2);font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:240px;">Point camera at barcode</div>
                        <div style="display:flex;gap:5px;">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="switchScannerCamera()" style="padding:2px 7px;font-size:11px;">Switch</button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleScannerTorch()" style="padding:2px 7px;font-size:11px;">Light</button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="closeCartCameraScanner()" style="padding:2px 7px;font-size:11px;">Hide</button>
                        </div>
                    </div>
                </div>
                <div class="cart-col-header" id="cart-col-header" style="display:none;">
                    <span></span><span>Product / Details</span><span>Unit / Qty</span><span>Price</span><span>Subtotal</span><span></span>
                </div>
                <div id="cart-items"></div>
                <div id="cart-summary" style="margin-top:14px;display:none;">
                    <div class="pay-row"><span>Subtotal</span><span id="cart-sub">—</span></div>
                    <div class="pay-row"><span>VAT (<span id="cart-vat-rate">0</span>%)</span><span id="cart-vat">—</span></div>
                    <div class="pay-row"><span>Tax (<span id="cart-tax-rate">0</span>%)</span><span id="cart-tax">—</span></div>
                    <div class="pay-row total"><span>Total</span><span id="cart-total">—</span></div>
                    <div style="margin:14px 0;" id="cash-tendered-wrap">
                        <label class="form-label" style="display:flex;align-items:center;justify-content:space-between;">
                            <span>Cash Tendered</span>
                            <span style="font-size:.72rem;color:var(--text3);font-weight:normal;">Type amount or select a fixed value</span>
                        </label>
                        <input type="number" class="form-input" id="cash-input" placeholder="Enter amount…" oninput="calcChange()" min="0" step="any" style="font-size:1.08rem;font-weight:600;letter-spacing:.5px;" />
                        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;" id="presets"></div>
                    </div>
                    <div id="change-display"></div>
                    <!-- Shown only once Cash Tendered has an amount entered — lets the
           cashier pick any product already in the cart and mark it down on
           the spot (e.g. it expires tomorrow and nobody set a Promo Price). -->
                    <button type="button" id="cart-discount-trigger-btn" class="btn btn-secondary btn-full" style="display:none;margin-top:8px;border:1.5px dashed #e74c3c;color:#e74c3c;" onclick="openCartDiscountModal()">
                        Give a Discount on a Product
                    </button>
                    <button class="btn btn-primary btn-full btn-lg" style="margin-top:10px;" onclick="processPayment()" id="pay-btn" disabled>
                        Process Payment
                    </button>
                    <div style="display:flex;gap:7px;margin-top:8px;">
                        <button type="button" class="btn cart-hold-btn" style="flex:1;" onclick="holdCurrentCart()">
                            Hold
                        </button>
                        <div style="flex:1;position:relative;">
                            <button type="button" class="btn cart-held-btn" style="width:100%;" id="held-carts-btn" onclick="toggleHeldCartsMenu()">
                                Held Carts (<span id="held-carts-count">0</span>)
                            </button>
                            <div class="held-carts-dropdown" id="held-carts-menu" style="display:none;"></div>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm" style="flex:1;display:inline-flex;align-items:center;justify-content:center;gap:4px;" onclick="openCashDrawer(false)" title="Open Cash Drawer (Kick)">
                            <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="4" width="20" height="16" rx="2" />
                                <path d="M6 12h12" />
                                <circle cx="12" cy="16" r="1" />
                            </svg> Drawer
                        </button>
                        <button type="button" class="btn cart-clear-btn" style="flex:1;" onclick="clearCart()">
                            Clear Cart
                        </button>
                    </div>
                </div>
                <div id="cart-empty" style="text-align:center;padding:36px;color:var(--text3);">
                    <div style="display:flex;justify-content:center;margin-bottom:7px;"><svg viewBox="0 0 24 24" width="48" height="48" fill="none" stroke="var(--text3)" stroke-width="1.6">
                            <circle cx="9" cy="21" r="1" />
                            <circle cx="20" cy="21" r="1" />
                            <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6" />
                        </svg></div>
                    <p>Cart is empty</p>
                    <p style="font-size:.78rem;margin-top:3px;">Scan or tap a product to add it</p>
                </div>
            </div>
        </div>

        <!-- CART LINE DISCOUNT MODAL — an on-the-spot markdown a cashier/admin can
     apply to one cart line at checkout, for cases like a product expiring
     tomorrow that nobody set a Promo Price for ahead of time. This is
     separate from the catalog Promo Price: it only affects the item while
     it's in this cart/sale, it never touches the product's stored price. -->
        <div class="modal-overlay" id="cart-discount-modal">
            <div class="modal" style="max-width:380px;">
                <div class="modal-header"><span class="modal-title">Give a Discount</span><button class="modal-close" onclick="closeModal('cart-discount-modal')">✕</button></div>

                <label class="form-label">Product</label>
                <select class="form-input" id="cd-product-select" onchange="onCartDiscountProductChange()" style="width:100%;margin-bottom:4px;"></select>
                <div style="font-size:.8rem;color:var(--text3);margin-bottom:14px;">Current price: <strong id="cd-current-price">—</strong> / piece</div>

                <label class="form-label">Discount Type</label>
                <div style="display:flex;gap:8px;margin-bottom:12px;">
                    <button type="button" class="btn btn-secondary btn-sm" id="cd-type-percent" style="flex:1;" onclick="setCartDiscountType('percent')">% Percent Off</button>
                    <button type="button" class="btn btn-primary btn-sm" id="cd-type-amount" style="flex:1;" onclick="setCartDiscountType('amount')">₱ Amount Off</button>
                </div>

                <label class="form-label" id="cd-value-label">Amount Off (₱)</label>
                <input type="number" class="form-input" id="cd-value" placeholder="e.g. 5.00" min="0.01" step="0.01" oninput="updateCartDiscountPreview()" />

                <div style="margin-top:10px;">
                    <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
                        <span>Quantity to Discount (pcs)</span>
                        <span style="font-size:.74rem;color:var(--text3);font-weight:normal;">In Cart: <strong id="cd-in-cart-qty">1</strong> pcs</span>
                    </label>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <input type="number" class="form-input" id="cd-qty" min="1" step="1" placeholder="All pieces" oninput="updateCartDiscountPreview()" style="flex:1;" />
                        <button type="button" class="btn btn-secondary btn-sm" id="cd-qty-all-btn" onclick="setCartDiscountAllQty()" style="white-space:nowrap;padding:7px 11px;font-size:.78rem;font-weight:600;">All (<span id="cd-max-qty">1</span> pcs)</button>
                    </div>
                    <div style="font-size:.72rem;color:var(--text3);margin-top:3px;">Specify how many pieces get this discount. The rest stay at regular price.</div>
                </div>

                <label class="form-label" style="margin-top:10px;">Reason <span style="color:var(--text3);font-weight:400;">(optional, shown on receipt)</span></label>
                <input type="text" class="form-input" id="cd-reason" placeholder="e.g. Expiring tomorrow" />

                <div id="cd-preview" style="margin-top:12px;padding:10px;background:var(--surface2);border-radius:var(--r-sm);font-size:.85rem;text-align:center;"></div>

                <div style="display:flex;gap:8px;margin-top:16px;">
                    <button type="button" class="btn btn-danger btn-sm" id="cd-remove-btn" style="display:none;" onclick="removeCartDiscount()">Remove Discount</button>
                    <button type="button" class="btn btn-secondary" style="flex:1;" onclick="closeModal('cart-discount-modal')">Cancel</button>
                    <button type="button" class="btn btn-primary" id="cd-apply-btn" style="flex:1;" onclick="applyCartDiscount()">Apply</button>
                </div>
            </div>
        </div>

        <!-- SUCCESS MODAL -->
        <div class="modal-overlay" id="success-modal">
            <div class="modal" style="max-width:380px;text-align:center;">
                <div style="display:flex;justify-content:center;margin-bottom:6px;"><svg viewBox="0 0 24 24" width="52" height="52" fill="none" stroke="var(--green,#2D7A3A)" stroke-width="2">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" />
                        <polyline points="22 4 12 14.01 9 11.01" />
                    </svg></div>
                <h2 class="modal-title" style="text-align:center;font-size:1.5rem;margin-bottom:10px;">Payment Receipt</h2>
                <div id="receipt-display" class="receipt" style="text-align:left;max-height:260px;overflow-y:auto;margin:14px 0;font-size:.76rem;"></div>
                <div class="change-box" id="change-box">
                    <div class="change-label">Change</div>
                    <div class="change-amount" id="final-change">—</div>
                </div>
                <div id="success-auto-close-hint" style="font-size:.78rem;color:var(--text3);margin-top:10px;display:flex;align-items:center;justify-content:center;gap:6px;">
                    <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--accent);animation:pulse 1.5s infinite;"></span>
                    <span>Auto-closing in <strong id="success-countdown-num" style="color:var(--text1);">4</strong>s… or press <kbd class="kbd">Enter</kbd></span>
                </div>
                <div style="display:flex;gap:8px;margin-top:14px;">
                    <button class="btn btn-secondary btn-full" onclick="dismissSuccessModal()">Done <span class="kbd" style="margin-left:6px;">Enter</span></button>
                    <button class="btn btn-primary btn-full" onclick="printSaleReceipt(true)">Print <span class="kbd" style="margin-left:6px;">P</span></button>
                </div>
            </div>
        </div>


        <!-- Draggable Scanner Float Button (Dashboard only) -->
        <div id="scanner-float" style="display:none;">
            <button id="scan-fab-new" onclick="openDashScan()" title="Camera Barcode Scanner" aria-label="Camera Barcode Scanner"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" />
                    <circle cx="12" cy="13" r="4" />
                </svg></button>
        </div>

        <!-- DASH SCAN MODAL -->
        <div class="modal-overlay" id="dash-scan-modal">
            <div class="modal" style="max-width:420px;">
                <div class="modal-header">
                    <span class="modal-title">Barcode Scanner</span>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="switchScannerCamera()" title="Switch Camera" style="padding:4px 8px;font-size:12px;">Switch</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="toggleScannerTorch()" title="Flashlight" style="padding:4px 8px;font-size:12px;">Light</button>
                        <button class="modal-close" onclick="closeDashScan()">✕</button>
                    </div>
                </div>
                <div style="background:#000;border-radius:12px;overflow:hidden;margin-bottom:14px;position:relative;">
                    <video id="dash-scan-video" style="width:100%;display:block;" autoplay playsinline></video>
                    <div style="position:absolute;inset:0;pointer-events:none;display:flex;align-items:center;justify-content:center;">
                        <div style="width:240px;height:90px;border:3px solid var(--accent);border-radius:6px;box-shadow:0 0 0 9999px rgba(0,0,0,.5);"></div>
                    </div>
                </div>
                <div id="dash-scan-status" style="text-align:center;font-size:.85rem;color:var(--text3);margin-bottom:10px;">Point at barcode — scans one item at a time</div>
                <!-- Shown only right after a scan/lookup genuinely comes back Not Found —
                     lets the cashier add it as a brand-new product on the spot instead of
                     dead-ending at "try next item" for something that just isn't in the
                     system yet. Hidden again the moment any scan succeeds. -->
                <div id="dash-scan-notfound-actions" style="display:none;margin-bottom:10px;">
                    <button type="button" class="btn btn-secondary btn-full btn-sm" onclick="addNewProductFromScan(_lastNotFoundBarcode)">+ Not in system — add as new product</button>
                </div>
                <div style="display:flex;gap:7px;margin-bottom:10px;">
                    <input type="text" class="form-input" id="dash-manual-bc" placeholder="Or type barcode…" style="flex:1;" onkeydown="if(event.key==='Enter')dashManualLookup()" />
                    <button type="button" class="btn btn-primary btn-sm" onclick="dashManualLookup()">Add</button>
                </div>
                <button type="button" class="btn btn-success btn-full" onclick="closeDashScan();openModal('cart-modal');" style="font-size:.93rem;">
                    Pay Now — <span id="scan-cart-count">0</span> item(s) in cart
                </button>
            </div>
        </div>
        <!-- HARDWARE DEVICES & DIAGNOSTICS MODAL (Cashier & Owner accessible) -->
        <div class="modal-overlay" id="hw-diag-modal">
            <div class="modal" style="max-width:540px;">
                <div class="modal-header">
                    <span class="modal-title" style="display:flex;align-items:center;gap:7px;">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="2" y="3" width="20" height="14" rx="2" />
                            <line x1="8" y1="21" x2="16" y2="21" />
                            <line x1="12" y1="17" x2="12" y2="21" />
                        </svg>
                        Hardware Devices &amp; Diagnostics
                    </span>
                    <button class="modal-close" onclick="closeModal('hw-diag-modal')">✕</button>
                </div>
                <p style="font-size:.82rem;color:var(--text3);margin-bottom:14px;">
                    Verify and test all hardware devices: receipt printer, cash drawer, USB scanner, camera scanner, and barcode label printer.
                </p>

                <!-- Device 1: Thermal Receipt Printer -->
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid var(--border);">
                    <div>
                        <div style="font-size:.86rem;font-weight:700;">1. Thermal Receipt Printer</div>
                        <div style="font-size:.74rem;color:var(--text3);">Silent ESC/POS via Native Agent (port 9100) or browser print</div>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="testPrintReceipt()">Test Print</button>
                </div>

                <!-- Device 2: Physical Cash Drawer -->
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid var(--border);">
                    <div>
                        <div style="font-size:.86rem;font-weight:700;">2. Cash Drawer (RJ11 Kick)</div>
                        <div style="font-size:.74rem;color:var(--text3);">Trigger pulse via Native Agent / Web Serial / QZ</div>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="openCashDrawer(false)">Kick Drawer</button>
                </div>

                <!-- Device 3: Camera Barcode Scanner -->
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid var(--border);">
                    <div>
                        <div style="font-size:.86rem;font-weight:700;">3. Camera Barcode Scanner</div>
                        <div style="font-size:.74rem;color:var(--text3);">Integrated 1D/2D reader with flashlight &amp; live beep</div>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('hw-diag-modal');openDashScan();">Test Camera</button>
                </div>

                <!-- Device 4: Barcode Label Printer -->
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid var(--border);">
                    <div>
                        <div style="font-size:.86rem;font-weight:700;">4. Barcode Label Printer</div>
                        <div style="font-size:.74rem;color:var(--text3);">Render and print high-resolution Code128 product label</div>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="testPrintBarcodeLabel()">Test Label</button>
                </div>

                <!-- Device 5: USB / Handheld Barcode Scanner -->
                <div style="padding:10px 0;border-bottom:1px solid var(--border);">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                        <div style="font-size:.86rem;font-weight:700;">5. USB / Handheld Barcode Scanner</div>
                        <span id="hw-diag-lib-status" style="font-size:.72rem;font-weight:700;color:var(--text3);">Checking…</span>
                    </div>
                    <div style="font-size:.74rem;color:var(--text3);margin-bottom:8px;">Click inside the box below, then scan any item with your handheld USB/wireless scanner:</div>
                    <div id="hw-diag-scanner-box" tabindex="0" style="border:1.5px dashed var(--border);border-radius:8px;padding:12px;text-align:center;font-size:.84rem;color:var(--text3);cursor:text;outline:none;background:var(--surface2);">Click here, then scan a barcode…</div>
                    <div id="hw-diag-scanner-result" style="margin-top:8px;font-size:.78rem;"></div>
                </div>

                <div id="hw-diag-result" style="margin-top:10px;font-size:.8rem;min-height:1.2rem;"></div>

                <div style="margin-top:14px;text-align:right;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('hw-diag-modal')">Close</button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     PRODUCTS PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'products'): ?>
        <main class="page">
            <div class="container">
                <div class="page-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                    <div>
                        <h1 class="page-title">Product <span>Inventory</span></h1>
                        <p class="page-sub" id="prod-count">Loading…</p>
                    </div>
                    <div style="display:flex;gap:7px;flex-wrap:wrap;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openCatModal()">Categories</button>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openNewDeliveryModal()">New Delivery</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openNewDeliveryWithCamera()" title="Scan barcode with camera to start a delivery">Scan Delivery</button>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openAddModal()">+ Add Product</button>
                    </div>
                </div>

                <div style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap;">
                    <div class="search-wrap" style="flex:1;min-width:180px;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8" />
                            <line x1="21" y1="21" x2="16.65" y2="16.65" />
                        </svg>
                        <input type="text" class="form-input search-input" id="prod-search" placeholder="Search…" oninput="renderProds()" />
                    </div>
                    <select class="form-select" id="cat-filter" onchange="renderProds()" style="width:auto;min-width:130px;">
                        <option value="">All Categories</option>
                    </select>
                    <select class="form-select" id="sort-sel" onchange="renderProds()" style="width:auto;min-width:120px;">
                        <option value="name">Name</option>
                        <option value="price">Price</option>
                        <option value="qty">Stock</option>
                        <option value="sold">Best Selling</option>
                    </select>
                </div>
                <div class="cat-scroll" id="prod-cat-pills" style="margin-bottom:16px;"></div>
                <div class="grid-4 fade-in" id="prod-grid"></div>
            </div>
        </main>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     WAREHOUSE PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'warehouse'): ?>
        <main class="page">
            <div class="container">
                <div class="page-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                    <div>
                        <h1 class="page-title">Warehouse <span>Inventory</span></h1>
                        <p class="page-sub">Stock movements & expiry tracking</p>
                    </div>
                    <div style="display:flex;gap:7px;flex-wrap:wrap;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openPrintAllModal()">Print All Barcodes</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openHistoryModal()">Product History</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="openMoveModal()">+ Stock Movement</button>
                    </div>
                </div>

                <!-- Search bar: filters the table below by name, brand, or supplier -->
                <div class="search-wrap" style="margin-bottom:14px;width:100%;position:relative;">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="11" cy="11" r="8" />
                        <line x1="21" y1="21" x2="16.65" y2="16.65" />
                    </svg>
                    <input type="text" class="form-input search-input" id="wh-search" placeholder="Search by name, brand, or supplier…" oninput="onWhSearchInput(this)" onfocus="onWhSearchInput(this)" onblur="hideWhSearchSuggestSoon()" style="width:100%;" autocomplete="off" />
                    <div id="wh-search-suggest" class="search-suggest-dropdown" style="display:none;"></div>
                </div>

                <!-- Stats row -->
                <div class="grid-4 wh-stats-grid" style="margin-bottom:20px;">
                    <div class="stat-card orange">
                        <div class="stat-label">Total Products</div>
                        <div class="stat-value" id="wh-total">—</div>
                        <div class="stat-sub">in system</div>
                    </div>
                    <div class="stat-card red">
                        <div class="stat-label">Low Stock</div>
                        <div class="stat-value" id="wh-low">—</div>
                        <div class="stat-sub">at or below threshold, incl. out of stock</div>
                    </div>
                    <div class="stat-card green">
                        <div class="stat-label">Total Stock Value</div>
                        <div class="stat-value" id="wh-value" style="font-size:1.3rem;">—</div>
                        <div class="stat-sub" id="wh-value-sub">at cost price</div>
                    </div>
                    <div class="stat-card blue">
                        <div class="stat-label">Expiring Soon</div>
                        <div class="stat-value" id="wh-expiring">—</div>
                        <div class="stat-sub" id="wh-expiring-sub">within 30 days</div>
                    </div>
                </div>

                <!-- Daily Stock & Expiry Alerts -->
                <div id="alert-banner-wrap">
                    <div id="expiry-alerts"></div>
                </div>

                <!-- Filter tabs -->
                <div style="display:flex;gap:7px;margin-bottom:14px;flex-wrap:wrap;align-items:center;">
                    <div class="cat-scroll" id="wh-filter-pills" style="flex:1;margin-bottom:0;">
                        <button class="cat-pill active" onclick="setWhFilter('all',this)">All Products</button>
                        <button class="cat-pill" onclick="setWhFilter('low',this)">Low Stock</button>
                        <button class="cat-pill" onclick="setWhFilter('out',this)">Out of Stock</button>
                        <button class="cat-pill" onclick="setWhFilter('expiring',this)">Expiring</button>
                        <button class="cat-pill" onclick="setWhFilter('expired',this)">Expired</button>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="exportWhToExcel()">Export to Excel</button>
                </div>

                <!-- Products table -->
                <div class="card" style="padding:0;overflow:hidden;margin-bottom:20px;">
                    <div class="card-title" style="display:flex;align-items:center;justify-content:space-between;margin:0;padding:16px 16px 0;">
                        <span>Products</span>
                    </div>
                    <div id="wh-products-wrap" style="margin-top:8px;">
                        <div class="table-wrap wh-table scroll-panel" tabindex="0" aria-label="Products table — scrollable with arrow keys">
                            <table>
                                <thead>
                                    <tr>
                                        <th rowspan="2">Product</th>
                                        <th rowspan="2">Barcode</th>
                                        <th colspan="4">Store</th>
                                        <th rowspan="2">Restock</th>
                                        <th rowspan="2">Pull-out</th>
                                        <th colspan="4">Warehouse</th>
                                        <th rowspan="2">Wh-In</th>
                                        <th rowspan="2">Restocking Date</th>
                                        <th rowspan="2">Wh-Out</th>
                                        <th rowspan="2">Pull-out Date</th>
                                        <th rowspan="2">Adjustments</th>
                                        <th rowspan="2">Delivery Date</th>
                                        <th rowspan="2">Expiry</th>
                                        <th rowspan="2">Status</th>
                                        <th rowspan="2">Actions</th>
                                    </tr>
                                    <tr>
                                        <th>Cases</th>
                                        <th>Bundle</th>
                                        <th>Pcs</th>
                                        <th>Total</th>
                                        <th>Cases</th>
                                        <th>Bundle</th>
                                        <th>Pcs</th>
                                        <th>Total</th>
                                    </tr>
                                </thead>
                                <tbody id="wh-body"></tbody>
                            </table>
                            <div id="wh-empty" class="empty-state" style="display:none;">
                                <div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z" />
                                        <polyline points="9 22 9 12 15 12 15 22" />
                                    </svg></div>
                                <div class="empty-text">No products found</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Movement Log -->
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                    <div style="display:flex;align-items:center;gap:8px;font-family:'Poppins',sans-serif;font-size:1.1rem;font-style:italic;color:var(--text2);">
                        <span>Recent Stock Movements</span>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="loadWhLog()">↺ Refresh</button>
                </div>
                <div id="wh-log-wrap">
                    <div class="card" style="padding:0;overflow:hidden;">
                        <div class="table-wrap scroll-panel" tabindex="0" aria-label="Recent Stock Movements table — scrollable with arrow keys">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th>Type</th>
                                        <th>Qty</th>
                                        <th>Restocking Date</th>
                                        <th>Pull-out Date</th>
                                        <th>Delivery Date</th>
                                        <th>Batch</th>
                                        <th>Note</th>
                                        <th>By</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>
                                <tbody id="wh-log-body"></tbody>
                            </table>
                            <div id="wh-log-empty" class="empty-state" style="display:none;">
                                <div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2" />
                                        <rect x="8" y="2" width="8" height="4" rx="1" ry="1" />
                                    </svg></div>
                                <div class="empty-text">No movements yet</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <!-- PRINT ALL BARCODES MODAL -->
        <div class="modal-overlay" id="print-all-modal">
            <div class="modal" style="max-width:540px;max-height:88vh;overflow-y:auto;">
                <div class="modal-header"><span class="modal-title">Print Barcodes</span><button class="modal-close" onclick="closeModal('print-all-modal')">✕</button></div>
                <p style="font-size:.82rem;color:var(--text2);margin-bottom:10px;">Search for products, tick the ones you want, set quantities, then Print.</p>
                <div class="form-group" style="margin-bottom:12px;">
                    <label class="form-label">Label Sticker Size</label>
                    <select class="form-select" id="print-label-size">
                        <option value="r6">2 pcs per row (biggest label)</option>
                        <option value="r5">3 pcs per row</option>
                        <option value="r4">4 pcs per row</option>
                        <option value="r3" selected>5 pcs per row</option>
                        <option value="r2">6 pcs per row (smallest label)</option>
                    </select>
                    <div style="font-size:.72rem;color:var(--text3);margin-top:3px;">Match this to the sticker roll loaded in your label printer — e.g. a 30×20mm 3-in-1-row roll.</div>
                </div>
                <div class="search-wrap" style="margin-bottom:12px;width:100%;">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="11" cy="11" r="8" />
                        <line x1="21" y1="21" x2="16.65" y2="16.65" />
                    </svg>
                    <input type="text" class="form-input search-input" id="print-all-search" placeholder="Search by product name or barcode…" oninput="filterPrintAllList()" style="width:100%;" />
                </div>
                <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;">
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem;cursor:pointer;">
                        <input type="checkbox" id="print-all-select-all" onchange="togglePrintAllSelectAll(this)" /> Select All
                    </label>
                    <span id="print-all-selected-count" style="font-size:.75rem;color:var(--text3);">0 selected</span>
                </div>
                <div id="print-all-list" style="margin-bottom:14px;max-height:380px;overflow-y:auto;border:1px solid var(--border);border-radius:var(--r-sm);padding:8px 12px;"></div>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="btn btn-primary btn-full" onclick="doPrintAll()">Print</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('print-all-modal')">Cancel</button>
                </div>
            </div>
        </div>

        <!-- BARCODE SCANNER MODAL (Warehouse) -->



        <!-- PRODUCT HISTORY MODAL -->
        <div class="modal-overlay" id="history-modal">
            <div class="modal" style="max-width:960px;max-height:92vh;overflow-y:auto;">
                <div class="modal-header"><span class="modal-title">Product History</span><button class="modal-close" onclick="closeModal('history-modal')">✕</button></div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:8px;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label" style="font-size:.72rem;">Product Name / Barcode</label>
                        <input type="text" class="form-input" id="hist-q" placeholder="Search…" oninput="renderHistory()" />
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label" style="font-size:.72rem;">Brand</label>
                        <select class="form-select" id="hist-brand" onchange="renderHistory()">
                            <option value="">All Brands</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label class="form-label" style="font-size:.72rem;">Supplier</label>
                        <select class="form-select" id="hist-supplier" onchange="renderHistory()">
                            <option value="">All Suppliers</option>
                        </select>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label class="form-label" style="font-size:.72rem;">From</label>
                            <input type="date" class="form-input" id="hist-date-from" onchange="loadHistory()" />
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label class="form-label" style="font-size:.72rem;">To</label>
                            <input type="date" class="form-input" id="hist-date-to" onchange="loadHistory()" />
                        </div>
                    </div>
                </div>

                <div style="display:flex;gap:8px;margin-bottom:12px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="exportHistoryToExcel()">Export to Excel</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="printHistoryReport()">Print Report</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="loadHistory()">↺ Refresh</button>
                </div>

                <div class="card" style="padding:0;overflow:hidden;">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Product</th>
                                    <th>Brand</th>
                                    <th>Supplier</th>
                                    <th>Restocking Date</th>
                                    <th>Pull-out Date</th>
                                    <th>Delivery Date</th>
                                    <th>Type</th>
                                    <th>In</th>
                                    <th>Out</th>
                                    <th>Batch</th>
                                    <th>Note</th>
                                    <th>By</th>
                                </tr>
                            </thead>
                            <tbody id="history-body"></tbody>
                        </table>
                        <div id="history-empty" class="empty-state" style="display:none;">
                            <div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6">
                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                                    <polyline points="14 2 14 8 20 8" />
                                    <line x1="16" y1="13" x2="8" y2="13" />
                                    <line x1="16" y1="17" x2="8" y2="17" />
                                </svg></div>
                            <div class="empty-text">No history found</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>


    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     SALES PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'sales'): ?>
        <main class="page">
            <div class="container">
                <div class="page-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                    <div>
                        <h1 class="page-title">Sales <span>History</span></h1>
                        <p class="page-sub" id="tx-label">Loading…</p>
                    </div>
                    <div style="display:flex;gap:7px;flex-wrap:wrap;align-items:center;">
                        <!-- Far-left, per spec: red Void Order button before the date filter -->
                        <button type="button" class="btn btn-sm" onclick="openVoidOrderModal()" style="background:#C0392B;color:#fff;border:none;font-weight:700;">Void Order</button>

                        <!-- Unified date-range dropdown — looks/behaves like a single button
           ("styled exactly like the All dropdown") that expands into a small
           popover with Start/End date pickers, instead of a bare date input
           sitting next to a separate "All" button. -->
                        <div style="position:relative;display:inline-block;" id="date-range-wrap">
                            <button type="button" class="btn btn-secondary btn-sm" id="date-range-btn" onclick="toggleDateRangePopover(event)"><span id="date-range-label">Filter by Date</span> ▾</button>
                            <div id="date-range-popover" style="display:none;position:absolute;top:calc(100% + 6px);left:0;z-index:60;background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:12px;box-shadow:var(--shadow-lg);min-width:220px;">
                                <div style="display:flex;flex-direction:column;gap:6px;">
                                    <label style="font-size:.72rem;font-weight:700;color:var(--text2);">Start Date</label>
                                    <input type="date" class="form-input" id="date-from-filter" style="width:100%;" />
                                    <label style="font-size:.72rem;font-weight:700;color:var(--text2);margin-top:4px;">End Date</label>
                                    <input type="date" class="form-input" id="date-to-filter" style="width:100%;" />
                                    <div style="display:flex;gap:6px;margin-top:8px;">
                                        <button type="button" class="btn btn-primary btn-sm" style="flex:1;" onclick="applyDateRange()">Apply</button>
                                        <button type="button" class="btn btn-secondary btn-sm" style="flex:1;" onclick="clearDateFilter()">Clear</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <button type="button" class="btn btn-secondary btn-sm" onclick="exportCSV()">CSV</button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="exportJSON()">JSON</button>
                        <button type="button" class="btn btn-danger btn-sm" onclick="deleteAllTx()">Delete All</button>
                    </div>
                </div>
                <!-- ── SHARED DAILY/WEEKLY/MONTHLY TOGGLE — drives Top Products, Sales by
       Category, AND the 7-Day/Weekly/Monthly Sales chart all at once, so
       switching it here re-scopes every summary card below to the same
       window (Today / Last 7 Days / Last 30 Days) in one action instead of
       three separate controls. ── -->
                <div class="period-toggle" style="display:flex;gap:6px;margin-bottom:16px;">
                    <button type="button" class="btn btn-sm period-btn active" data-period="daily" onclick="setSharedSalesPeriod('daily', this)">Daily</button>
                    <button type="button" class="btn btn-sm period-btn" data-period="weekly" onclick="setSharedSalesPeriod('weekly', this)">Weekly</button>
                    <button type="button" class="btn btn-sm period-btn" data-period="monthly" onclick="setSharedSalesPeriod('monthly', this)">Monthly</button>
                </div>

                <!-- ── TOP PRODUCTS ── -->
                <div class="card" style="margin-bottom:16px;">
                    <div class="card-title" style="display:flex;align-items:center;justify-content:space-between;">
                        <span id="top-list-title">Top Products</span>
                    </div>
                    <div id="top-list-wrap">
                        <div id="top-list">
                            <div style="text-align:center;padding:16px;color:var(--text3);font-size:.83rem;">Loading…</div>
                        </div>
                    </div>
                </div>

                <!-- ── SALES BY CATEGORY & 7-DAY SALES ── -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px;" class="dash-layout">
                    <div class="card">
                        <div class="card-title" style="display:flex;align-items:center;justify-content:space-between;">
                            <span id="cat-chart-title">Sales by Category</span>
                        </div>
                        <div id="cat-chart-wrap">
                            <div class="bar-chart" id="cat-chart">
                                <div style="color:var(--text3);font-size:.83rem;text-align:center;padding:20px;">Loading…</div>
                            </div>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-title" style="display:flex;align-items:center;justify-content:space-between;">
                            <span id="daily-chart-title">7-Day Sales</span>
                        </div>
                        <div id="daily-chart-wrap">
                            <div class="bar-chart" id="daily-chart">
                                <div style="color:var(--text3);font-size:.83rem;text-align:center;padding:20px;">Loading…</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ── SALES HISTORY ── -->
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                    <div style="display:flex;align-items:center;gap:8px;font-family:'Poppins',sans-serif;font-size:1.1rem;font-style:italic;color:var(--text2);">
                        <span>Sales History</span>
                    </div>
                </div>
                <div id="tx-history-wrap">
                    <div class="card" style="padding:0;overflow:hidden;">
                        <div class="table-wrap scroll-panel" tabindex="0" aria-label="Sales History table — scrollable with arrow keys">
                            <table>
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Order Ref</th>
                                        <th>Items</th>
                                        <th>Total</th>
                                        <th>Cash</th>
                                        <th>Change</th>
                                        <th>Cashier</th>
                                        <th>Date/Time</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="tx-body"></tbody>
                            </table>
                            <div id="tx-empty" class="empty-state">
                                <div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                                        <polyline points="14 2 14 8 20 8" />
                                    </svg></div>
                                <div class="empty-text">No transactions yet</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <!-- TX DETAIL MODAL -->
        <div class="modal-overlay" id="tx-modal">
            <div class="modal" style="max-width:420px;">
                <div class="modal-header"><span class="modal-title" id="tx-modal-title">Order Details</span><button class="modal-close" onclick="closeModal('tx-modal')">✕</button></div>
                <div id="tx-modal-body"></div>
            </div>
        </div>

        <!-- DELETE CONFIRM MODAL -->
        <div class="modal-overlay" id="del-all-modal">
            <div class="modal" style="max-width:380px;text-align:center;">
                <div style="display:flex;justify-content:center;margin-bottom:8px;"><svg viewBox="0 0 24 24" width="52" height="52" fill="none" stroke="var(--danger,#C0392B)" stroke-width="2">
                        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
                        <line x1="12" y1="9" x2="12" y2="13" />
                        <line x1="12" y1="17" x2="12.01" y2="17" />
                    </svg></div>
                <h2 style="font-family:'Poppins',sans-serif;font-style:italic;font-size:1.4rem;margin-bottom:10px;">Delete All History?</h2>
                <p style="font-size:.86rem;color:var(--text2);margin-bottom:20px;line-height:1.6;">This will permanently delete <strong>all transaction records</strong> and reset all product sold counts. This <strong>cannot be undone</strong>.</p>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="btn btn-secondary btn-full" onclick="closeModal('del-all-modal')">Cancel</button>
                    <button type="button" class="btn btn-danger btn-full" onclick="confirmDeleteAll()" id="confirm-del-all-btn">Yes, Delete All</button>
                </div>
            </div>
        </div>

    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     ANALYTICS PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'analytics'): ?>
        <main class="page">
            <div class="container">
                <div class="page-header">
                    <h1 class="page-title">Analytics &amp; <span>Insights</span></h1>
                    <p class="page-sub">Data-driven decisions for your canteen</p>
                </div>
                <div class="grid-4" style="margin-bottom:20px;">
                    <div class="stat-card orange">
                        <div class="stat-label">Total Revenue</div>
                        <div class="stat-value" id="a-rev">—</div>
                        <div class="stat-sub">all time</div>
                    </div>
                    <div class="stat-card green">
                        <div class="stat-label">Total Orders</div>
                        <div class="stat-value" id="a-orders">—</div>
                        <div class="stat-sub">all time</div>
                    </div>
                    <div class="stat-card blue">
                        <div class="stat-label">Avg Order</div>
                        <div class="stat-value" id="a-avg">—</div>
                        <div class="stat-sub">per transaction</div>
                    </div>
                    <div class="stat-card red">
                        <div class="stat-label">Best Seller</div>
                        <div class="stat-value" id="a-best" style="font-size:1rem;">—</div>
                        <div class="stat-sub">most sold item</div>
                    </div>
                </div>
                <div class="insight-card">
                    <h3>AI-Powered Insight</h3>
                    <p id="ai-insight">Analyzing your sales data…</p>
                </div>

                <!-- ── MARKET BASKET ANALYSIS (TOP) ── -->
                <div style="margin-top:4px;">
                    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
                        <div>
                            <div style="font-family:'Poppins',sans-serif;font-size:1.4rem;font-weight:800;">Market Basket Analysis</div>
                            <div style="font-size:.85rem;color:var(--text2);margin-top:2px;">Local Apriori — discover products frequently bought together. For ML-powered associations, see <strong>Product Combos</strong> below.</div>
                        </div>
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                            <div>
                                <label style="font-size:.75rem;font-weight:700;color:var(--text3);display:block;margin-bottom:3px;">MIN SUPPORT %</label>
                                <input type="number" id="mba-support" class="form-input" value="5" min="1" max="100" step="1" style="width:80px;padding:6px 9px;font-size:.85rem;" />
                            </div>
                            <div>
                                <label style="font-size:.75rem;font-weight:700;color:var(--text3);display:block;margin-bottom:3px;">MIN CONFIDENCE %</label>
                                <input type="number" id="mba-conf" class="form-input" value="30" min="1" max="100" step="5" style="width:80px;padding:6px 9px;font-size:.85rem;" />
                            </div>
                            <button type="button" class="btn btn-primary btn-sm" onclick="loadBasketAnalysis()" style="margin-top:16px;">Analyze</button>
                        </div>
                    </div>

                    <!-- Legend -->
                    <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
                        <div style="display:flex;align-items:center;gap:5px;font-size:.78rem;color:var(--text2);font-weight:600;"><span style="width:12px;height:12px;border-radius:3px;background:rgba(45,122,58,.7);display:inline-block;"></span>High Lift (&gt;2.0)</div>
                        <div style="display:flex;align-items:center;gap:5px;font-size:.78rem;color:var(--text2);font-weight:600;"><span style="width:12px;height:12px;border-radius:3px;background:rgba(244,160,36,.7);display:inline-block;"></span>Medium Lift (1–2)</div>
                        <div style="display:flex;align-items:center;gap:5px;font-size:.78rem;color:var(--text2);font-weight:600;"><span style="width:12px;height:12px;border-radius:3px;background:rgba(212,80,10,.5);display:inline-block;"></span>Low Lift (&lt;1)</div>
                    </div>

                    <div id="mba-stats" style="display:none;margin-bottom:14px;" class="grid-3">
                        <div class="stat-card green">
                            <div class="stat-label">Transactions Analyzed</div>
                            <div class="stat-value" id="mba-tx-count">—</div>
                        </div>
                        <div class="stat-card blue">
                            <div class="stat-label">Association Rules Found</div>
                            <div class="stat-value" id="mba-rules-count">—</div>
                        </div>
                        <div class="stat-card orange">
                            <div class="stat-label">Top Pair Lift Score</div>
                            <div class="stat-value" id="mba-top-lift">—</div>
                        </div>
                    </div>

                    <div id="mba-result">
                        <div class="empty-state">
                            <div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6">
                                    <circle cx="9" cy="21" r="1" />
                                    <circle cx="20" cy="21" r="1" />
                                    <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6" />
                                </svg></div>
                            <div class="empty-text">Click Analyze to discover product associations</div>
                        </div>
                    </div>
                </div>

                <!-- ── ML PRODUCT COMBO RECOMMENDATIONS (NEXT) ── -->
                <div style="margin-top:28px;" id="combo">
                    <div class="card">
                        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:6px;">
                            <div>
                                <div class="card-title" style="margin-bottom:4px;">Product Combo Recommendations <span style="font-size:.75rem;background:var(--accent);color:#fff;border-radius:99px;padding:2px 8px;vertical-align:middle;font-weight:700;">ML Powered</span></div>
                                <div style="font-size:.85rem;color:var(--text2);">Based on transactional patterns via <strong>pos-ml-api-johv.onrender.com/recommend</strong>. Suggests products to bundle or cross-sell.</div>
                            </div>
                            <button type="button" class="btn btn-primary btn-sm" onclick="loadCombos()">Load Combos</button>
                        </div>
                        <div style="margin-bottom:12px;">
                            <label class="form-label" style="font-size:.75rem;">Cart Items to base on (comma-separated, or leave blank for auto top-sellers)</label>
                            <div style="display:flex;gap:8px;position:relative;flex:1;">
                                <div style="position:relative;flex:1;">
                                    <input type="text" class="form-input" id="combo-cart" placeholder="e.g. Rice 5kg, Ganador Sardines..." style="font-size:.85rem;width:100%;" autocomplete="off" oninput="onComboCartInput()" onfocus="onComboCartInput()" onkeydown="dropdownKeyNav(event,'combo-cart-dropdown')" />
                                    <div id="combo-cart-dropdown" class="cat-dropdown"></div>
                                </div>
                                <input type="number" class="form-input" id="combo-topn" value="5" min="1" max="10" style="width:70px;font-size:.85rem;" title="Top N results" />
                                <button type="button" class="btn btn-secondary btn-sm" onclick="loadCombos()" style="white-space:nowrap;">Run</button>
                            </div>
                        </div>
                        <div id="combo-result">
                            <div class="empty-state">
                                <div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6">
                                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
                                        <circle cx="9" cy="7" r="4" />
                                        <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
                                        <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                                    </svg></div>
                                <div class="empty-text">Click "Load Combos" to get ML-powered combo suggestions</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     FORECAST PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'forecast'): ?>
        <main class="page">
            <div class="container">
                <div class="page-header">
                    <h1 class="page-title">Demand <span>Forecasting</span></h1>
                    <p class="page-sub">AI-powered stock predictions via <strong>pos-ml-api-johv.onrender.com</strong> — daily, weekly &amp; monthly</p>
                </div>

                <!-- Store Selector + Period Tabs -->
                <div style="margin-bottom:20px;">
                    <!-- Store ID dropdown — populated live from the ML API's trained models -->
                    <div style="margin-bottom:14px;">
                        <div style="font-size:.76rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text3);margin-bottom:8px;">Select Store</div>
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                            <select id="fc-store-select" class="form-input" style="max-width:340px;" onchange="onFcStoreChange(this.value)">
                                <option value="">Loading stores…</option>
                            </select>
                            <button type="button" class="btn btn-secondary" style="padding:8px 12px;" onclick="loadStoreDropdown(true)" id="fc-store-refresh-btn" title="Reload store list from the ML API">Refresh</button>
                        </div>
                        <div style="margin-top:7px;font-size:.78rem;color:var(--text3);">
                            Selected: <strong id="fc-store-display" style="color:var(--accent);">—</strong>
                            <span id="fc-store-count" style="margin-left:6px;"></span>
                            <input type="hidden" id="fc-store-id" value="" />
                        </div>
                    </div>
                    <!-- Period Tabs — same label-left/buttons-right bar design as the Sales
         page's Summary Period toggle (no card wrapper), for visual consistency. -->
                    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                        <span style="font-weight:700;font-size:.88rem;color:var(--text2);">Forecast Period</span>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                            <button type="button" class="btn btn-primary" id="fc-tab-daily" onclick="setFcPeriod('daily')">Daily</button>
                            <button type="button" class="btn btn-secondary" id="fc-tab-weekly" onclick="setFcPeriod('weekly')">Weekly</button>
                            <button type="button" class="btn btn-secondary" id="fc-tab-monthly" onclick="setFcPeriod('monthly')">Monthly</button>
                            <button type="button" class="btn btn-secondary" style="margin-left:8px;" onclick="runAllForecasts()" id="fc-run-btn">Run Forecast</button>
                        </div>
                    </div>
                </div>

                <!-- Summary Cards -->
                <div class="grid-4" style="margin-bottom:20px;" id="fc-summary" style="display:none;">
                    <div class="stat-card green">
                        <div class="stat-label">Products Forecasted</div>
                        <div class="stat-value" id="fc-count">—</div>
                    </div>
                    <div class="stat-card orange">
                        <div class="stat-label">Total Predicted Units</div>
                        <div class="stat-value" id="fc-total-pred">—</div>
                    </div>
                    <div class="stat-card red">
                        <div class="stat-label">Total Restock Needed</div>
                        <div class="stat-value" id="fc-total-restock">—</div>
                    </div>
                    <div class="stat-card blue">
                        <div class="stat-label">Period</div>
                        <div class="stat-value" id="fc-period-label">Daily</div>
                    </div>
                </div>

                <!-- Single Product Quick Forecast -->
                <div class="card" style="margin-bottom:20px;">
                    <div class="card-title">Quick Single Forecast</div>
                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:10px;align-items:end;flex-wrap:wrap;" class="dash-layout">
                        <div class="form-group" style="margin:0;position:relative;">
                            <label class="form-label">Product Name</label>
                            <input type="text" class="form-input" id="fc-product" placeholder="e.g. Hotdog on Stick" autocomplete="off" oninput="onFcProductInput()" onfocus="onFcProductInput()" onkeydown="dropdownKeyNav(event,'fc-product-dropdown')" />
                            <div id="fc-product-dropdown" class="cat-dropdown"></div>
                        </div>
                        <div class="form-group" style="margin:0;position:relative;">
                            <label class="form-label">Category</label>
                            <input type="text" class="form-input" id="fc-category" placeholder="e.g. Hot Snacks" autocomplete="off" oninput="onFcCategoryInput()" onfocus="onFcCategoryInput()" onkeydown="dropdownKeyNav(event,'fc-category-dropdown')" />
                            <div id="fc-category-dropdown" class="cat-dropdown"></div>
                        </div>
                        <div class="form-group" style="margin:0;">
                            <label class="form-label">Price (₱)</label>
                            <input type="number" class="form-input" id="fc-price" placeholder="0.00" min="0" step="0.5" />
                        </div>
                        <button type="button" class="btn btn-primary" onclick="runSingleForecast()" id="fc-single-btn" style="white-space:nowrap;">Forecast</button>
                    </div>
                    <div id="fc-single-result" style="display:none;margin-top:16px;">
                        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;" class="dash-layout">
                            <div class="stat-card green" style="padding:16px;">
                                <div class="stat-label">Daily Prediction</div>
                                <div class="stat-value" id="fc-r-daily-pred">—</div>
                                <div class="stat-sub">Restock: <strong id="fc-r-daily-restock">—</strong> units</div>
                            </div>
                            <div class="stat-card orange" style="padding:16px;">
                                <div class="stat-label">Weekly Prediction</div>
                                <div class="stat-value" id="fc-r-weekly-pred">—</div>
                                <div class="stat-sub">Restock: <strong id="fc-r-weekly-restock">—</strong> units</div>
                            </div>
                            <div class="stat-card blue" style="padding:16px;">
                                <div class="stat-label">Monthly Prediction</div>
                                <div class="stat-value" id="fc-r-monthly-pred">—</div>
                                <div class="stat-sub">Restock: <strong id="fc-r-monthly-restock">—</strong> units</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- All Products Forecast Table -->
                <div class="card">
                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:10px;">
                        <div class="card-title" style="margin:0;">All Products Forecast <span id="fc-table-period-label" style="font-size:.8rem;font-weight:400;color:var(--text3);">(Daily)</span></div>
                        <div style="display:flex;gap:8px;">
                            <input type="text" class="form-input" id="fc-search" placeholder="Search product…" oninput="filterFcTable()" style="width:160px;padding:6px 10px;font-size:.83rem;" />
                        </div>
                    </div>
                    <div id="fc-table-wrap" class="table-wrap scroll-panel" tabindex="0" aria-label="All products forecast table — scrollable up, down, left, and right">
                        <div class="empty-state">
                            <div class="empty-icon"><svg viewBox="0 0 24 24" width="42" height="42" fill="none" stroke="currentColor" stroke-width="1.6">
                                    <path d="M23 6l-9.5 9.5-5-5L1 18" />
                                    <polyline points="17 6 23 6 23 12" />
                                </svg></div>
                            <div class="empty-text">Click "Run Forecast" to generate predictions for all products</div>
                        </div>
                    </div>
                </div>

                <!-- Restock Action Panel -->
                <div id="fc-restock-panel" style="display:none;margin-top:20px;">
                    <div class="card">
                        <div class="card-title">Restock Recommendations</div>
                        <p style="font-size:.83rem;color:var(--text2);margin-bottom:14px;">Products where predicted demand exceeds current store stock.</p>
                        <div id="fc-restock-list"></div>
                    </div>
                </div>

            </div>
        </main>
    <?php endif; ?>

    <!-- ══════════════════════════════════════════
     SETTINGS PAGE
══════════════════════════════════════════ -->
    <?php if ($page === 'settings'): ?>
        <main class="page">
            <div class="container" style="max-width:680px;">
                <div class="page-header">
                    <h1 class="page-title">Store <span>Settings</span></h1>
                    <p class="page-sub">Configure your store</p>
                </div>



                <div class="card" style="margin-bottom:16px;">
                    <div class="card-title collapse-toggle" onclick="toggleCollapseCard('shop-info-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                        <span>Shop Information</span><span class="collapse-chevron">▾</span>
                    </div>
                    <div id="shop-info-wrap" class="collapse-body" style="display:none;">
                        <!-- Shop logo — shown on the Login page, the nav bar, and as the
           browser tab favicon once uploaded. -->
                        <div class="form-group">
                            <label class="form-label">Shop Logo</label>
                            <div style="display:flex;align-items:center;gap:12px;">
                                <div id="shop-logo-preview-wrap" style="width:64px;height:64px;border-radius:12px;border:1.5px dashed var(--border);display:flex;align-items:center;justify-content:center;overflow:hidden;flex-shrink:0;background:var(--surface2);">
                                    <img id="shop-logo-preview" src="" alt="" style="width:100%;height:100%;object-fit:contain;display:none;" />
                                    <span id="shop-logo-placeholder" style="font-size:.7rem;color:var(--text3);text-align:center;">No logo</span>
                                </div>
                                <div style="display:flex;flex-direction:column;gap:6px;">
                                    <input type="file" id="shop-logo-file-inp" accept="image/png,image/jpeg,image/webp,image/gif" style="display:none;" onchange="onShopLogoFileChosen(this)" />
                                    <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('shop-logo-file-inp').click()">Upload Logo</button>
                                    <button type="button" class="btn btn-danger btn-sm" id="shop-logo-remove-btn" onclick="removeShopLogo()" style="display:none;">Remove Logo</button>
                                </div>
                            </div>
                            <div style="font-size:.74rem;color:var(--text3);margin-top:4px;">JPG, PNG, WEBP, or GIF — up to 5MB. You'll be able to crop it to a square next. (An animated GIF will flatten to a static image once cropped.)</div>
                        </div>

                        <!-- CROP LOGO MODAL — opens right after a file is chosen, before it's
           ever uploaded, so the shop logo always ends up a clean square
           instead of whatever aspect ratio the original photo happened to
           be. Built with a plain <canvas> (drag to pan, slider to zoom) so
           no extra library/CDN dependency is needed. -->
                        <div class="modal-overlay" id="crop-logo-modal">
                            <div class="modal" style="max-width:360px;">
                                <div class="modal-header"><span class="modal-title">Crop Logo</span><button class="modal-close" onclick="cancelLogoCrop()">✕</button></div>
                                <p style="font-size:.8rem;color:var(--text3);margin-bottom:10px;">Drag the image to reposition it, and use the slider to zoom. The frame shown is exactly what will be used as your logo.</p>
                                <!-- Frame shape — some logos are already circular artwork (like a
               coin/badge design), so cropping them into a square leaves
               awkward corner background showing; Circle exports with
               transparent corners instead. -->
                                <div style="display:flex;gap:8px;margin-bottom:10px;">
                                    <button type="button" class="btn btn-secondary btn-sm" id="crop-shape-square" style="flex:1;" onclick="setCropShape('square')">Square</button>
                                    <button type="button" class="btn btn-secondary btn-sm" id="crop-shape-circle" style="flex:1;" onclick="setCropShape('circle')">Circle</button>
                                </div>
                                <div id="crop-frame-wrap" style="width:280px;height:280px;margin:0 auto;border-radius:14px;overflow:hidden;border:2px solid var(--accent);touch-action:none;background:#1a1a1a;">
                                    <canvas id="crop-canvas" width="280" height="280" style="display:block;cursor:grab;touch-action:none;"></canvas>
                                </div>
                                <div style="display:flex;align-items:center;gap:10px;margin-top:14px;">
                                    <span style="font-size:.95rem;display:inline-flex;align-items:center;"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2">
                                            <circle cx="11" cy="11" r="8" />
                                            <line x1="21" y1="21" x2="16.65" y2="16.65" />
                                        </svg></span>
                                    <input type="range" id="crop-zoom-slider" min="1" max="3" step="0.01" value="1" style="flex:1;" oninput="onCropZoomChange()" />
                                </div>
                                <div style="display:flex;gap:8px;margin-top:16px;">
                                    <button type="button" class="btn btn-secondary" style="flex:1;" onclick="cancelLogoCrop()">Cancel</button>
                                    <button type="button" class="btn btn-primary" style="flex:1;" onclick="applyLogoCrop()">Apply &amp; Upload</button>
                                </div>
                            </div>
                        </div>
                        <div class="form-group"><label class="form-label">Shop Name</label><input type="text" class="form-input" id="shop-name-inp" placeholder="ProCast" /></div>
                        <div class="form-group"><label class="form-label">Currency Symbol</label><input type="text" class="form-input" id="currency-inp" placeholder="₱" maxlength="5" /></div>
                        <!-- New: printed on the redesigned receipt header (Section 1 of the BIR-style
           template) — all optional, the receipt simply skips a line if left blank. -->
                        <div class="form-group"><label class="form-label">Store Address <span style="color:var(--text3);font-weight:400;">(printed on receipts)</span></label><input type="text" class="form-input" id="shop-address-inp" placeholder="123 Business Road, City, Province" /></div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                            <div class="form-group"><label class="form-label">TIN <span style="color:var(--text3);font-weight:400;">(optional)</span></label><input type="text" class="form-input" id="shop-tin-inp" placeholder="000-000-000-000" /></div>
                            <div class="form-group"><label class="form-label">Terminal ID</label><input type="text" class="form-input" id="terminal-id-inp" placeholder="POS-01" /></div>
                        </div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                            <div class="form-group"><label class="form-label">VAT (%)</label><input type="number" class="form-input" id="vat-rate-inp" min="0" max="100" step="0.01" placeholder="0" /></div>
                            <div class="form-group"><label class="form-label">Tax (%)</label><input type="number" class="form-input" id="tax-rate-inp" min="0" max="100" step="0.01" placeholder="0" /></div>
                        </div>
                        <button class="btn btn-primary" onclick="saveSettings()">Save Settings</button>
                    </div>
                </div>

                <!-- (Cloud Image Storage settings removed — Supabase Storage via
       SUPABASE_URL/SUPABASE_SERVICE_KEY env vars remains the automatic,
       zero-config cloud image path; see cloudUploadImage() in the backend.) -->

                <!-- ── SYSTEM THEME ── Background, Surface, Text, and Accent colors
       (every other color the app uses — borders, muted text, hover shades —
       is derived automatically from these 4, see applyCustomThemeVars()),
       plus font and text size. Live-previews instantly as you pick; Save
       Theme makes it stick (stored per-browser, same as the existing
       Light/Dark toggle). Open to every role, not just the owner — it's a
       personal display preference, not a store-wide/security setting. -->
                <!-- ── SYSTEM THEME (Unified Theme Mode, Presets & Custom Palette) ── -->
                <div class="card" style="margin-bottom:16px;">
                    <div class="card-title collapse-toggle" onclick="toggleCollapseCard('system-theme-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                        <span>System Theme</span><span class="collapse-chevron">▾</span>
                    </div>
                    <div id="system-theme-wrap" class="collapse-body" style="display:none;">
                        <p style="font-size:.78rem;color:var(--text2);margin-bottom:14px;">Select your display mode, pick from curated palette presets, or customize background, surfaces, font, and text size. Changes save directly to this browser.</p>

                        <!-- 1. COLOR MODE SELECTOR (Segmented Buttons, Clean SVGs) -->
                        <div style="margin-bottom:16px;">
                            <label class="form-label" style="margin-bottom:6px;">Display Mode</label>
                            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(90px,1fr));gap:8px;" id="theme-mode-group">
                                <button type="button" class="btn btn-secondary theme-mode-btn" id="theme-mode-system" onclick="setThemeMode('system', true)" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:9px 10px;font-size:.82rem;min-height:42px;">
                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="2" y="3" width="20" height="14" rx="2" ry="2" />
                                        <line x1="8" y1="21" x2="16" y2="21" />
                                        <line x1="12" y1="17" x2="12" y2="21" />
                                    </svg>
                                    <span>System</span>
                                </button>
                                <button type="button" class="btn btn-secondary theme-mode-btn" id="theme-mode-light" onclick="setThemeMode('light', true)" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:9px 10px;font-size:.82rem;min-height:42px;">
                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="5" />
                                        <line x1="12" y1="1" x2="12" y2="3" />
                                        <line x1="12" y1="21" x2="12" y2="23" />
                                        <line x1="4.22" y1="4.22" x2="5.64" y2="5.64" />
                                        <line x1="18.36" y1="18.36" x2="19.78" y2="19.78" />
                                        <line x1="1" y1="12" x2="3" y2="12" />
                                        <line x1="21" y1="12" x2="23" y2="12" />
                                        <line x1="4.22" y1="19.78" x2="5.64" y2="18.36" />
                                        <line x1="18.36" y1="5.64" x2="19.78" y2="4.22" />
                                    </svg>
                                    <span>Light</span>
                                </button>
                                <button type="button" class="btn btn-secondary theme-mode-btn" id="theme-mode-dark" onclick="setThemeMode('dark', true)" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:9px 10px;font-size:.82rem;min-height:42px;">
                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" />
                                    </svg>
                                    <span>Dark</span>
                                </button>
                            </div>
                        </div>

                        <!-- 2. CURATED PRESETS -->
                        <div style="margin-bottom:16px;">
                            <label class="form-label" style="margin-bottom:6px;">Theme Presets</label>
                            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px;">
                                <button type="button" class="btn btn-secondary btn-sm" onclick="applyPreset('white')" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px 12px;min-height:38px;">
                                    <span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:#ffffff;border:1px solid #cbd5e1;flex-shrink:0;"></span> <span>Clean White</span>
                                </button>
                                <button type="button" class="btn btn-secondary btn-sm" onclick="applyPreset('midnight')" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px 12px;min-height:38px;">
                                    <span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:#0a1628;border:1px solid #334155;flex-shrink:0;"></span> <span>Midnight Navy</span>
                                </button>
                                <button type="button" class="btn btn-secondary btn-sm" onclick="applyPreset('emerald')" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px 12px;min-height:38px;">
                                    <span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:#10b981;flex-shrink:0;"></span> <span>Emerald Forest</span>
                                </button>
                                <button type="button" class="btn btn-secondary btn-sm" onclick="applyPreset('sapphire')" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px 12px;min-height:38px;">
                                    <span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:#3b82f6;flex-shrink:0;"></span> <span>Royal Sapphire</span>
                                </button>
                            </div>
                        </div>

                        <!-- 3. CUSTOM COLOR PICKERS -->
                        <div style="margin-bottom:14px;">
                            <label class="form-label" style="margin-bottom:6px;">Custom Colors</label>
                            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:10px;">
                                <div class="form-group" style="margin-bottom:0;"><label class="form-label" style="font-size:.72rem;margin-bottom:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Background</label><input type="color" class="form-input" id="theme-bg-inp" style="height:38px;padding:3px;cursor:pointer;width:100%;" oninput="previewSystemTheme()" /></div>
                                <div class="form-group" style="margin-bottom:0;"><label class="form-label" style="font-size:.72rem;margin-bottom:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Surface</label><input type="color" class="form-input" id="theme-surface-inp" style="height:38px;padding:3px;cursor:pointer;width:100%;" oninput="previewSystemTheme()" /></div>
                                <div class="form-group" style="margin-bottom:0;"><label class="form-label" style="font-size:.72rem;margin-bottom:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Text</label><input type="color" class="form-input" id="theme-text-inp" style="height:38px;padding:3px;cursor:pointer;width:100%;" oninput="previewSystemTheme()" /></div>
                                <div class="form-group" style="margin-bottom:0;"><label class="form-label" style="font-size:.72rem;margin-bottom:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Accent</label><input type="color" class="form-input" id="theme-accent-inp" style="height:38px;padding:3px;cursor:pointer;width:100%;" oninput="previewSystemTheme()" /></div>
                            </div>
                        </div>

                        <!-- 4. TYPOGRAPHY & TEXT SIZE -->
                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:16px;">
                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label">Font</label>
                                <select class="form-input" id="theme-font-inp" onchange="previewSystemTheme()" style="min-height:38px;">
                                    <option value="'Inter', sans-serif">Inter (Default)</option>
                                    <option value="'Poppins', sans-serif">Poppins</option>
                                    <option value="'Sora', sans-serif">Sora</option>
                                    <option value="'Roboto', Arial, sans-serif">Roboto</option>
                                    <option value="Georgia, 'Times New Roman', serif">Georgia (Serif)</option>
                                    <option value="'Courier New', monospace">Courier New (Monospace)</option>
                                </select>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label class="form-label">Text Size</label>
                                <select class="form-input" id="theme-fontsize-inp" onchange="previewSystemTheme()" style="min-height:38px;">
                                    <option value="87.5">Small (87.5%)</option>
                                    <option value="100">Medium (100% Default)</option>
                                    <option value="112.5">Large (112.5%)</option>
                                    <option value="125">Extra Large (125%)</option>
                                </select>
                            </div>
                        </div>

                        <!-- 5. ACTIONS -->
                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                            <button type="button" class="btn btn-primary" style="flex:1;min-width:130px;min-height:42px;display:flex;align-items:center;justify-content:center;gap:6px;" onclick="saveSystemTheme()">
                                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z" />
                                    <polyline points="17 21 17 13 7 13 7 21" />
                                    <polyline points="7 3 7 8 15 8" />
                                </svg>
                                <span>Save Theme</span>
                            </button>
                            <button type="button" class="btn btn-secondary" style="flex:1;min-width:130px;min-height:42px;display:flex;align-items:center;justify-content:center;gap:6px;" onclick="resetSystemTheme()">
                                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
                                    <path d="M3 3v5h5" />
                                </svg>
                                <span>Reset to Default</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="card" style="margin-bottom:16px;">
                    <div class="card-title collapse-toggle" onclick="toggleCollapseCard('my-email-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                        <span>My Email</span><span class="collapse-chevron">▾</span>
                    </div>
                    <div id="my-email-wrap" class="collapse-body" style="display:none;">
                        <p style="font-size:.83rem;color:var(--text2);margin-bottom:14px;">Used for password reset links. <?= !empty($currentUser['email']) ? '' : 'No email set yet — Forgot Password won\'t work until you add one.' ?></p>
                        <div class="form-group"><label class="form-label">Email Address</label><input type="email" class="form-input" id="my-email" placeholder="you@example.com" value="<?= htmlspecialchars($currentUser['email'] ?? '') ?>" /></div>
                        <button class="btn btn-primary" onclick="saveMyEmail()">Save Email</button>
                    </div>
                </div>

                <div class="card" style="margin-bottom:16px;">
                    <div class="card-title collapse-toggle" onclick="toggleCollapseCard('change-pw-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                        <span>Change Password</span><span class="collapse-chevron">▾</span>
                    </div>
                    <div id="change-pw-wrap" class="collapse-body" style="display:none;">
                        <div class="form-group"><label class="form-label">Current Password</label>
                            <div class="pw-eye-wrap"><input type="password" class="form-input" id="old-pw" /><button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button></div>
                        </div>
                        <div class="form-group"><label class="form-label">New Password</label>
                            <div class="pw-eye-wrap"><input type="password" class="form-input" id="new-pw" placeholder="Min 6 characters" /><button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button></div>
                        </div>
                        <button class="btn btn-primary" onclick="changePW()">Update Password</button>
                    </div>
                </div>

                <?php if ($currentUser['role'] === 'owner'): ?>
                    <div class="card" style="margin-bottom:16px;">
                        <div class="card-title collapse-toggle" onclick="toggleCollapseCard('users-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                            <span>User Accounts</span><span class="collapse-chevron">▾</span>
                        </div>
                        <div id="users-wrap" class="collapse-body" style="display:none;">
                            <div id="users-list" style="margin-bottom:14px;"></div>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px;">
                                <input type="text" class="form-input" id="new-uname" placeholder="Username" />
                                <div class="pw-eye-wrap"><input type="password" class="form-input" id="new-upass" placeholder="Password" /><button type="button" class="show-pass-btn" onclick="togglePass(this)" aria-label="Show password">👁️</button></div>
                            </div>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px;">
                                <input type="text" class="form-input" id="new-uname-full" placeholder="Full Name" />
                                <select class="form-select" id="new-urole">
                                    <option value="staff">Staff</option>
                                    <option value="owner">Owner</option>
                                </select>
                            </div>
                            <div style="margin-bottom:8px;">
                                <input type="email" class="form-input" id="new-uemail" placeholder="Email (for password reset)" />
                            </div>
                            <button class="btn btn-primary btn-sm" onclick="addUser()">+ Add User</button>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($currentUser['role'] === 'owner'): ?>
                    <!-- CASHIER SHIFT MONITOR — owner-only, shown LAST on the page. Who's clocked
       in right now, what SHOULD be in their drawer, and a shortage/overage
       track record per cashier. -->
                    <div class="card" style="margin-bottom:16px;" id="shift-monitor-card">
                        <div class="card-title collapse-toggle" onclick="toggleCollapseCard('shift-monitor-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                            <span>Cashier Shift Monitor</span><span class="collapse-chevron">▾</span>
                        </div>
                        <div id="shift-monitor-wrap" class="collapse-body" style="display:none;">
                            <p style="font-size:.83rem;color:var(--text2);margin-bottom:14px;">
                                Live drawer status for every cashier, plus a shortage/overage track record so you can see who's consistently
                                accurate and who tends to run short — without walking the floor.
                            </p>
                            <div id="sm-active" style="margin-bottom:16px;"></div>
                            <div id="sm-summary" style="margin-bottom:16px;"></div>
                            <div id="sm-recent"></div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- HARDWARE DIAGNOSTICS — real, run-able checks only. No cash-drawer
       trigger here: browsers have no channel to pulse a drawer's kick-out
       port (that needs a local print agent like QZ Tray, or a backend
       raw-socket ESC/POS send to a network printer — neither exists yet in
       this build). What IS testable from here: the two things that
       actually run in-browser — the receipt print pipeline and the
       barcode-label print pipeline — plus whether the barcode-rendering
       library loaded at all. Pop-up permission isn't checked separately;
       each test-print button doubles as that check, since window.open()
       only reports accurately when called directly from a click (an
       automatic check on page load would nearly always read "blocked"
       regardless of the real setting). -->
                <div class="card" style="margin-bottom:16px;" id="hw-diagnostics-card">
                    <div class="card-title collapse-toggle" onclick="toggleCollapseCard('hw-diagnostics-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                        <span>Hardware Diagnostics</span><span class="collapse-chevron">▾</span>
                    </div>
                    <div id="hw-diagnostics-wrap" class="collapse-body" style="display:none;">
                        <p style="font-size:.83rem;color:var(--text2);margin-bottom:14px;">
                            Run these after setting up a new printer, or if a cashier reports printing isn't working, to see exactly which
                            step is failing instead of guessing.
                        </p>

                        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:9px 0;border-bottom:1px solid var(--border);">
                            <div>
                                <div style="font-size:.85rem;font-weight:700;">Barcode Library (JsBarcode)</div>
                                <div style="font-size:.72rem;color:var(--text3);">Required by both test prints below</div>
                            </div>
                            <span id="hw-diag-lib-status" style="font-size:.78rem;font-weight:700;">Checking…</span>
                        </div>

                        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:11px 0;border-bottom:1px solid var(--border);">
                            <div>
                                <div style="font-size:.85rem;font-weight:700;">Receipt Printer</div>
                                <div style="font-size:.72rem;color:var(--text3);">Prints a sample receipt through the same pipeline as a real sale</div>
                            </div>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="testPrintReceipt()">Test Print</button>
                        </div>

                        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:11px 0;border-bottom:1px solid var(--border);">
                            <div>
                                <div style="font-size:.85rem;font-weight:700;">Barcode Label Printer</div>
                                <div style="font-size:.72rem;color:var(--text3);">Renders + prints one scannable CODE128 test label</div>
                            </div>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="testPrintBarcodeLabel()">Test Print</button>
                        </div>

                        <div style="padding:11px 0;border-bottom:1px solid var(--border);">
                            <div style="margin-bottom:8px;">
                                <div style="font-size:.85rem;font-weight:700;">USB / Handheld Scanner</div>
                                <div style="font-size:.72rem;color:var(--text3);">Click the box below, then scan any barcode — this only checks the wedge is reading correctly, no product lookup happens</div>
                            </div>
                            <div id="hw-diag-scanner-box" tabindex="0" style="border:1.5px dashed var(--border);border-radius:8px;padding:14px;text-align:center;font-size:.85rem;color:var(--text3);cursor:text;outline:none;">Click here, then scan a barcode…</div>
                            <div id="hw-diag-scanner-result" style="margin-top:8px;font-size:.78rem;"></div>
                        </div>

                        <!-- Physical cash drawer & Direct Thermal Printing -->
                        <div style="padding:11px 0;">
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px;">
                                <div>
                                    <div style="font-size:.85rem;font-weight:700;">Cash Drawer &amp; Direct Thermal Printing</div>
                                    <div style="font-size:.72rem;color:var(--text3);">Auto-detected via POS Native Print Agent (port 9100) or QZ Tray</div>
                                </div>
                            </div>
                            <label style="display:flex;align-items:center;gap:8px;font-size:.82rem;margin-bottom:8px;">
                                <input type="checkbox" id="hw-diag-drawer-enabled" /> Automatically open the drawer after a cash sale
                            </label>
                            <input type="text" class="form-input" id="hw-diag-drawer-printer" placeholder="Optional fallback QZ printer name (e.g. Xprinter XP-58)" style="margin-bottom:8px;" />
                            <div style="display:flex;gap:8px;">
                                <button type="button" class="btn btn-secondary btn-sm" style="flex:1;" onclick="saveDrawerConfig()">Save</button>
                                <button type="button" class="btn btn-secondary btn-sm" style="flex:1;" onclick="openCashDrawer(false)">Test Drawer</button>
                            </div>
                        </div>

                        <div id="hw-diag-result" style="margin-top:12px;font-size:.78rem;"></div>
                    </div>
                </div>

                <!-- ── SALES HISTORY RETENTION & CLEANUP CARD ── -->
                <div class="card" style="margin-bottom:16px;" id="sales-retention-card">
                    <div class="card-title collapse-toggle" onclick="toggleCollapseCard('sales-retention-wrap', this)" style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;">
                        <span>Sales History Retention &amp; Auto-Cleanup</span><span class="collapse-chevron">▾</span>
                    </div>
                    <div id="sales-retention-wrap" class="collapse-body" style="display:none;">
                        <p style="font-size:.83rem;color:var(--text2);margin-bottom:14px;">
                            Automatically cleans raw transactions older than the selected retention period to keep your database fast and lean, while preserving all historical revenue, profit, items sold, and earnings totals in monthly summaries.
                        </p>

                        <div class="form-group">
                            <label class="form-label" for="sales-retention-select">Auto-Cleanup Retention Period</label>
                            <select class="form-input" id="sales-retention-select" onchange="saveSalesRetentionSetting()">
                                <option value="7">7 Days (1 Week)</option>
                                <option value="15">15 Days (Half Month)</option>
                                <option value="30">30 Days (1 Month) — Recommended</option>
                                <option value="60">60 Days (2 Months)</option>
                                <option value="90">90 Days (3 Months)</option>
                                <option value="180">180 Days (6 Months)</option>
                                <option value="0">Keep All (Never Auto-Clean)</option>
                            </select>
                            <div style="font-size:.74rem;color:var(--text3);margin-top:4px;">
                                Orders older than the selected retention period will be automatically summarized and cleaned daily in the background.
                            </div>
                        </div>

                        <div style="background:var(--surface2);border-radius:10px;padding:12px 14px;margin:14px 0;display:flex;flex-direction:column;gap:8px;font-size:.82rem;">
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <span style="color:var(--text2);">Active Transactions in DB:</span>
                                <strong id="sales-retention-active-count" style="color:var(--text1);">Loading…</strong>
                            </div>
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <span style="color:var(--text2);">Transactions Older than Retention:</span>
                                <strong id="sales-retention-old-count" style="color:var(--amber, #E67E22);">Loading…</strong>
                            </div>
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <span style="color:var(--text2);">Historical Archived Orders:</span>
                                <strong id="sales-retention-archived-count" style="color:var(--green, #2D7A3A);">Loading…</strong>
                            </div>
                            <div style="display:flex;justify-content:space-between;align-items:center;border-top:1px solid var(--border);padding-top:6px;margin-top:2px;">
                                <span style="color:var(--text3);font-size:.76rem;">Last Cleanup Run:</span>
                                <span id="sales-retention-last-run" style="color:var(--text3);font-size:.76rem;">Never</span>
                            </div>
                        </div>

                        <div style="display:flex;gap:10px;align-items:center;">
                            <button type="button" class="btn btn-secondary" id="sales-cleanup-now-btn" onclick="triggerManualSalesCleanup()" style="flex:1;">
                                Clean Old Transactions Now
                            </button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="loadSalesCleanupStatus()" title="Refresh Status">
                                Refresh
                            </button>
                        </div>
                        <div id="sales-cleanup-result-msg" style="margin-top:10px;font-size:.78rem;display:none;"></div>
                    </div>
                </div>
            </div>
        </main>
    <?php endif; ?>

    <?php if (!$isAuthPage): ?>
        <!-- ── TOAST ── -->
        <div id="toast-wrap"></div>

        <!-- ══════════════════════════════════════════
     JAVASCRIPT — ALL FUNCTIONS GLOBAL SCOPE
══════════════════════════════════════════ -->
        <script>
            const API_BASE = '?api=';
            const CSRF_TOKEN = '<?= htmlspecialchars(CSRF_TOKEN, ENT_QUOTES) ?>';
            let cur_page = '<?= $page ?>';
            // Default product photo (no-photo placeholder + broken-photo fallback
            // everywhere a product image is rendered). Resolved server-side so the
            // cache-buster query string matches the actual file on disk.
            const DEFAULT_PRODUCT_IMG = <?= json_encode(defaultProductImageUrl()) ?>;
            // Builds a product-photo URL with a cache-busting version token (the
            // product's updated_at). Without it, browsers pinned the OLD photo for
            // 30 days (the image endpoint's long cache) even after the owner replaced
            // the photo — making it look like the new upload "didn't save".
            function prodImgUrl(id, v) {
                return '?api=get_product_image&id=' + id + (v ? '&v=' + encodeURIComponent(v) : '');
            }
            const USER_ROLE = '<?= htmlspecialchars($currentUser['role'] ?? '') ?>';
            // Mirrors $storeSettings['shop_name'] server-side so printed receipts show
            // whatever the owner actually named their shop, instead of a hardcoded brand.
            const SHOP_NAME = <?= json_encode($storeSettings['shop_name']) ?>;
            // New, purely additive settings used only by the redesigned printed receipt
            // header — same pattern as SHOP_NAME above. Empty string means "not
            // configured yet", and the receipt template skips that line entirely rather
            // than printing a blank/undefined row.
            const SHOP_ADDRESS = <?= json_encode($storeSettings['shop_address']) ?>;
            const SHOP_TIN = <?= json_encode($storeSettings['shop_tin']) ?>;
            const TERMINAL_ID = <?= json_encode($storeSettings['terminal_id']) ?>;
            // Cash-drawer-via-QZ-Tray config. QZ_DRAWER_ENABLED gates the automatic
            // post-payment kick; QZ_DRAWER_PRINTER is the exact OS printer name the
            // drawer is physically wired to (leave blank until Settings is configured
            // — never guess/fall back to "the first printer found", since that could
            // pulse the wrong device). Both re-read live from Settings if changed
            // there (see saveDrawerConfig()), these are just the page-load values.
            let QZ_DRAWER_ENABLED = <?= json_encode(!empty($storeSettings['qz_drawer_enabled'])) ?>;
            let QZ_DRAWER_PRINTER = <?= json_encode($storeSettings['qz_drawer_printer'] ?? '') ?>;
            const CASHIER_NAME = <?= json_encode($currentUser['full_name'] ?? '') ?>;
            const SHOW_SHIFT_LOCK_ON_LOAD = <?= $showShiftLockOnLoad ? 'true' : 'false' ?>;

            window.JSBARCODE_URL = 'assets/jsbarcode.all.min.js?v=<?= @filemtime(__DIR__ . '/assets/jsbarcode.all.min.js') ?: '1' ?>';
            window.__BOOT_SETTINGS = <?= json_encode(['success' => true, 'data' => $storeSettings]) ?>;
            window.__BOOT_SHIFT = <?= json_encode(['checked' => $isCashierRole, 'initialized' => !$showShiftLockOnLoad, 'role' => $currentUser['role'] ?? '']) ?>;
        </script>
        <script defer src="assets/jsbarcode.all.min.js?v=<?= @filemtime(__DIR__ . '/assets/jsbarcode.all.min.js') ?: '1' ?>"></script>
        <script defer fetchpriority="high" src="assets/app.js?v=<?= @filemtime(__DIR__ . '/assets/app.js') ?: '1' ?>"></script>
    <?php endif; ?>
    </body>

</html>