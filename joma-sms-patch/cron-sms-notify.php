<?php
/**
 * جوما — اجراکنندهٔ پیامک اطلاع‌رسانی (کرون)
 * ------------------------------------------------------------------
 * این فایل هیچ چیز را در برنامه تغییر نمی‌دهد؛ فقط پیام‌های تازهٔ «هم‌مسیر»
 * را می‌خواند و بر اساس قاعده‌های تعریف‌شده پیامک می‌فرستد.
 *
 * روش اجرا روی هاست (cPanel → Cron Jobs) — پیشنهاد: هر ۵ دقیقه:
 *
 *   /usr/local/bin/php /home/USERNAME/public_html/joma/cron-sms-notify.php
 *
 * (اگر مسیر php پیدا نشد، از پنل هاست → «Select PHP Version» مسیر دقیق را بردارید
 *  یا از /opt/cpanel/ea-php82/root/usr/bin/php استفاده کنید.)
 *
 * اجرای دستی از مرورگر (فقط با توکن):
 *   https://joma.mirbolouki.com/cron-sms-notify.php?token=TOKEN
 *
 * اجرای آزمایشی (هیچ پیامکی نمی‌رود):
 *   php cron-sms-notify.php --dry
 *
 * نکتهٔ بسیار مهم: اولین اجرا فقط «نقطهٔ شروع» را ذخیره می‌کند و
 * هیچ پیامکی برای پیام‌های قبلی نمی‌فرستد.
 */

$__is_cli = (php_sapi_name() === 'cli');

if (!$__is_cli) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

$__root = dirname(__FILE__);

/* ---------- ۱) تنظیمات دیتابیس ---------- */
$__config_file = $__root . '/config/config.php';
if (!is_file($__config_file)) {
    if ($__is_cli) { echo "[JOMA SMS] config/config.php پیدا نشد.\n"; }
    else { http_response_code(500); echo json_encode(array('ok' => false, 'error' => 'config missing')); }
    exit;
}
require $__config_file;
if (!isset($JOMA_CONFIG) || !is_array($JOMA_CONFIG)) {
    if ($__is_cli) { echo "[JOMA SMS] پیکربندی نامعتبر است.\n"; }
    else { http_response_code(500); echo json_encode(array('ok' => false, 'error' => 'config invalid')); }
    exit;
}
$GLOBALS['JOMA_CONFIG'] = $JOMA_CONFIG;

/* ---------- ۲) فایل‌های لازم ---------- */
$__needed = array(
    $__root . '/includes/store.php',
    $__root . '/includes/sms.php',
    $__root . '/includes/sms_notify.php',
);
foreach ($__needed as $__f) {
    if (!is_file($__f)) {
        if ($__is_cli) { echo "[JOMA SMS] فایل لازم پیدا نشد: " . basename($__f) . "\n"; }
        else { http_response_code(500); echo json_encode(array('ok' => false, 'error' => 'missing file: ' . basename($__f))); }
        exit;
    }
}
require $__needed[0];
require $__needed[1];
require $__needed[2];

/* ---------- ۳) دسترسی ---------- */
$__cfg_sms = joma_sms_config();
if (!$__is_cli) {
    $__token = isset($_GET['token']) ? (string) $_GET['token'] : '';
    $__want  = trim((string) $__cfg_sms['web_token']);
    if ($__want === '' || !function_exists('hash_equals') || !hash_equals($__want, $__token)) {
        http_response_code(403);
        echo json_encode(array('ok' => false, 'error' => 'forbidden'), JSON_UNESCAPED_UNICODE);
        exit;
    }
}

/* ---------- ۴) قفل اجرا (جلوگیری از اجرای هم‌زمان) ---------- */
$__lock_file = $__root . '/data/sms-notify.lock';
$__lock = null;
if (is_dir($__root . '/data')) {
    $__lock = @fopen($__lock_file, 'c');
    if ($__lock !== false) {
        if (!@flock($__lock, LOCK_EX | LOCK_NB)) {
            if ($__is_cli) { echo "[JOMA SMS] اجرای قبلی هنوز تمام نشده است.\n"; }
            else { echo json_encode(array('ok' => false, 'error' => 'busy'), JSON_UNESCAPED_UNICODE); }
            exit;
        }
    }
}

/* ---------- ۵) حالت آزمایشی ---------- */
$__dry = false;
if ($__is_cli) {
    global $argv;
    if (isset($argv) && is_array($argv)) {
        foreach ($argv as $__arg) {
            if ($__arg === '--dry' || $__arg === '-n') $__dry = true;
        }
    }
} else {
    if (isset($_GET['dry']) && (string) $_GET['dry'] === '1') $__dry = true;
}

/* ---------- ۶) اجرا ---------- */
$__report = array('ok' => false, 'error' => 'unknown');
try {
    $__report = joma_sms_process(array('dry_run' => $__dry));
} catch (Throwable $e) {
    $__report = array('ok' => false, 'error' => 'exception', 'message' => $e->getMessage());
    joma_sms_log('fatal', array('error' => $e->getMessage()));
}

/* ---------- ۷) خروجی ---------- */
if ($__is_cli) {
    $__line = '[JOMA SMS]';
    if (!empty($__report['initialized'])) {
        $__line .= ' اولین اجرا — نقطهٔ شروع ثبت شد (cursor=' . (int) $__report['cursor'] . ')، بدون ارسال.';
    } elseif (empty($__report['ok'])) {
        $__line .= ' اجرا نشد: ' . (isset($__report['message']) ? $__report['message'] : (isset($__report['error']) ? $__report['error'] : ''));
    } else {
        $__scanned = isset($__report['scanned']) ? (int) $__report['scanned'] : 0;
        $__line .= ' scanned=' . $__scanned . ' sent=' . (int) $__report['sent'];
        if (!empty($__report['dry_run'])) $__line .= ' would_send=' . (int) $__report['would_send'];
        if (!empty($__report['errors'])) $__line .= ' errors=' . count($__report['errors']);
        if (!empty($__report['skipped'])) {
            $__parts = array();
            foreach ($__report['skipped'] as $__k => $__v) $__parts[] = $__k . ':' . $__v;
            $__line .= ' skipped[' . implode(',', $__parts) . ']';
        }
    }
    echo $__line . "\n";
} else {
    echo json_encode($__report, JSON_UNESCAPED_UNICODE);
}

if ($__lock !== false && $__lock !== null) {
    @flock($__lock, LOCK_UN);
    @fclose($__lock);
}
