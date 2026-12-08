<?php
/**
 * JOMA — نقطهٔ ورود cron موتور اعلان
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۰.۱
 *
 * **امنیت این فایل حیاتی است.** یک endpoint عمومی که worker را اجرا کند،
 * اجازهٔ DoS می‌دهد. سه لایه محافظت:
 *
 *   ۱) توکن ۶۴ کاراکتری در joma_settings (نه در مخزن)
 *   ۲) مقایسهٔ hash_equals (ضد timing attack)
 *   ۳) محدودیت نرخ: حداکثر یک اجرا در هر ۲۰ ثانیه
 *
 * راه‌اندازی (یک‌بار):
 *   مرورگر → index.php?p=notify_preflight → بخش «توکن کرون» → تولید
 *
 * cron روی هاست (هر ۵ دقیقه) — مسیر کامل را از کنسول مدیر کپی کنید:
 *   *‌/5 * * * * curl -s "https://DOMAIN/joma/joma-notification-engine/api/notify_cron.php?token=TOKEN" >/dev/null 2>&1
 *
 * اجرای دستی برای آزمون:
 *   https://DOMAIN/joma/joma-notification-engine/api/notify_cron.php?token=TOKEN&dry=1
 *
 * ⚠️ مسیر <joma>/api/notify_cron.php وجود ندارد — فایل داخل پوشهٔ موتور است.
 *    آدرس درست را همیشه از کنسول مدیر بردارید، نه از حافظه.
 */

require_once __DIR__ . '/../../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

/**
 * پاسخ و خروج.
 */
function ntf_cron_out($code, $payload) {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- ۰) آماده است؟ ---------- */
if (!function_exists('ntf_worker_run')) {
    ntf_cron_out(503, array('ok' => false, 'error' => 'ENGINE_NOT_READY'));
}

/* ---------- ۱) توکن ---------- */
$expected = '';
try {
    if (function_exists('joma_kv_get')) {
        $expected = (string) joma_kv_get('ntf_cron_token');
    }
} catch (Throwable $e) {
    $expected = '';
}

if ($expected === '' || strlen($expected) < 32) {
    // توکن ساخته نشده ⇒ endpoint بسته است، نه باز
    ntf_cron_out(503, array('ok' => false, 'error' => 'CRON_TOKEN_NOT_SET'));
}

$given = isset($_GET['token']) ? (string) $_GET['token'] : '';
if ($given === '' || !hash_equals($expected, $given)) {
    // پاسخ یکسان برای «توکن غلط» و «نبود توکن» — بدون افشا
    ntf_cron_out(403, array('ok' => false, 'error' => 'FORBIDDEN'));
}

/* ---------- ۲) محدودیت نرخ ---------- */
$lastRun = (int) ntf_kv_get('ntf_cron_last_run', 0);
$now = time();
if ($lastRun > 0 && ($now - $lastRun) < 20) {
    ntf_cron_out(429, array('ok' => false, 'error' => 'TOO_SOON', 'retry_after' => (20 - ($now - $lastRun))));
}
ntf_kv_set('ntf_cron_last_run', $now);

/* ---------- ۳) اجرا ---------- */
$t0 = microtime(true);
$result = array();

try {
    // الف) قواعد (سناریوها) — فقط اگر بیش از ۵۰ دقیقه از آخرین اجرا گذشته
    $lastRules = (int) ntf_kv_get('ntf_rules_last_run', 0);
    $runRules = (($now - $lastRules) >= 3000);

    if ($runRules) {
        $result['rules'] = ntf_rules_run_all();
        ntf_kv_set('ntf_rules_last_run', $now);
    } else {
        $result['rules'] = array('skipped' => 'recent');
    }

    // ب) بازبینی سطح تنزل — یک‌بار در ساعت
    $lastEng = (int) ntf_kv_get('ntf_eng_last_run', 0);
    if (($now - $lastEng) >= 3600) {
        $result['engagement_refresh'] = ntf_eng_refresh(0);
        ntf_kv_set('ntf_eng_last_run', $now);
    } else {
        $result['engagement_refresh'] = 'skipped';
    }

    // ج) worker — پردازش صف
    $result['worker'] = ntf_worker_run(false);

} catch (Throwable $e) {
    @error_log('[JOMA NTF] cron: ' . $e->getMessage());
    ntf_cron_out(500, array('ok' => false, 'error' => 'CRON_ERROR'));
}

$result['ok'] = true;
$result['elapsed'] = round(microtime(true) - $t0, 3);

ntf_cron_out(200, $result);
