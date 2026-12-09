<?php
/**
 * JOMA — API ثبت و لغو اشتراک Web Push
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۳.۴، §۱۱.۳، §۱۲.۲
 *
 * مسیر: joma/joma-notification-engine/api/notify_subscribe.php
 *
 * الگوی امنیتی (هم‌راستا با api/notify_user.php):
 *   · بدون کاربر ⇒ 401 — هیچ اشتراکی بی‌صاحب ثبت نمی‌شود
 *   · شناسهٔ کاربر هرگز از ورودی خوانده نمی‌شود — فقط از session
 *   · POST با CSRF برای تغییر وضعیت
 *   · هر endpoint فقط یک بار در جدول (UNIQUE)، و مالکیت قابل انتقال نیست
 *   · Cache-Control: no-store
 *
 * اکشن‌ها:
 *   GET  ?action=status        → آیا اشتراک فعال دارم؟ کلید عمومی VAPID چیست؟
 *   GET  ?action=vapid         → فقط کلید عمومی (برای subscribe اولیه)
 *   POST action=subscribe      → ذخیرهٔ اشتراک این دستگاه
 *   POST action=unsubscribe    → لغو این دستگاه
 *   POST action=unsubscribe_all→ لغو همهٔ دستگاه‌ها
 *   GET  ?action=badge         → فقط عدد نخوانده (برای بج آیکون اپ)
 *
 * ⚠️ چرا «badge» تازه اضافه شد:
 *   Service Worker وقتی اعلان می‌رسد عدد نخوانده را لازم دارد، ولی
 *   نمی‌تواند از «status» استفاده کند چون آن کلید VAPID و وضعیت اشتراک را
 *   هم برمی‌گرداند. این اکشن فقط یک عدد می‌دهد — کم‌ترین سطح افشا.
 */

require_once __DIR__ . '/../../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

function ntf_sub_out($code, $payload) {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- ۰) آماده است؟ ---------- */
if (!function_exists('ntf_push_subscribe')) {
    ntf_sub_out(503, array('ok' => false, 'error' => 'ENGINE_NOT_READY'));
}

/* ---------- ۱) کاربر ---------- */
$u = function_exists('current_user') ? current_user() : null;
if (!$u || empty($u['id'])) {
    ntf_sub_out(401, array('ok' => false, 'error' => 'AUTH_REQUIRED'));
}
$uid = (int) $u['id'];

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
$action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : 'status';

/* ---------- ۲) CSRF برای هر تغییر ---------- */
/*
 * جوما تابع csrf_check() دارد (نه csrf_verify). آن تابع به $_POST نگاه
 * می‌کند و در صورت خطا خودش die می‌کند — برای یک API JSON مناسب نیست.
 * پس همان مقایسه را این‌جا انجام می‌دهیم و پاسخ JSON برمی‌گردانیم.
 * توکن می‌تواند در بدنه، در $_POST یا در هدر X-CSRF-Token باشد.
 */
if ($method === 'POST') {
    $token = '';
    if (!empty($_POST['csrf']))                     $token = (string) $_POST['csrf'];
    elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN']))   $token = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];

    // اگر بدنه JSON بود، توکن داخل همان JSON است
    if ($token === '') {
        $raw0 = @file_get_contents('php://input');
        if ($raw0) {
            $j0 = json_decode($raw0, true);
            if (is_array($j0) && !empty($j0['csrf'])) $token = (string) $j0['csrf'];
        }
    }

    $sessToken = isset($_SESSION['csrf']) ? (string) $_SESSION['csrf'] : '';
    if ($sessToken === '' || $token === '' || !hash_equals($sessToken, $token)) {
        ntf_sub_out(403, array('ok' => false, 'error' => 'CSRF_FAILED'));
    }
}

/* ---------- ۳) دادهٔ ورودی: هم فرم، هم JSON ---------- */
$in = array();
if ($method === 'POST') {
    $raw = @file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) $in = $j;
    }
    if (empty($in)) $in = $_POST;
    // csrf داخل JSON هم باید در $_POST دیده شود (برای بررسی بالا)
    if (!empty($in['csrf']) && empty($_POST['csrf'])) $_POST['csrf'] = $in['csrf'];
}

try {

    switch ($action) {

        /* ============ وضعیت ============ */
        case 'status':
        case 'vapid':
            $v = function_exists('ntf_vapid') ? ntf_vapid() : false;
            $ready = function_exists('ntf_push_ready') ? ntf_push_ready() : false;

            ntf_sub_out(200, array(
                'ok'        => true,
                // اگر کلید نباشد، این رشته خالی است — فرانت‌اند دکمه را غیرفعال می‌کند
                'publicKey' => ($v !== false) ? (string) $v['public'] : '',
                'ready'     => (bool) $ready,
                'active'    => function_exists('ntf_push_active_count')
                                 ? (int) ntf_push_active_count($uid) : 0,
                'enabled'   => function_exists('ntf_prefs_get')
                                 ? (bool) ntf_prefs_get($uid)['master']['push'] : false,
            ));
            break;

        /* ============ عدد نخوانده (برای بج آیکون) ============ */
        /*
         * فقط عدد. هیچ شناسه، متن یا دادهٔ دیگری برنمی‌گردد.
         * GET است چون فقط می‌خواند و هیچ چیزی را تغییر نمی‌دهد.
         */
        case 'badge':
            $n = function_exists('ntf_unread_count') ? (int) ntf_unread_count($uid) : 0;
            ntf_sub_out(200, array('ok' => true, 'unread' => $n));
            break;

        /* ============ ثبت اشتراک ============ */
        case 'subscribe':
            if ($method !== 'POST') {
                ntf_sub_out(405, array('ok' => false, 'error' => 'METHOD_NOT_ALLOWED'));
            }

            if (!function_exists('ntf_push_ready') || !ntf_push_ready()) {
                ntf_sub_out(503, array('ok' => false, 'error' => 'PUSH_NOT_READY'));
            }

            $endpoint = isset($in['endpoint']) ? (string) $in['endpoint'] : '';
            $keys     = isset($in['keys']) && is_array($in['keys']) ? $in['keys'] : array();
            $p256dh   = isset($keys['p256dh']) ? (string) $keys['p256dh'] : '';
            $auth     = isset($keys['auth'])   ? (string) $keys['auth']   : '';

            if ($endpoint === '' || $p256dh === '' || $auth === '') {
                ntf_sub_out(400, array('ok' => false, 'error' => 'MISSING_FIELDS'));
            }

            $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
            $r  = ntf_push_subscribe($uid, $endpoint, $p256dh, $auth, $ua);

            if (!$r['ok']) {
                ntf_sub_out(400, array('ok' => false, 'error' => $r['error']));
            }

            /*
             * روشن‌کردن کلید اصلی Push در ترجیحات — بدون این، سیاست ارسال را می‌بندد.
             *
             * ⚠️ باگ واقعی: مقدار برگشتی این تابع بررسی نمی‌شد. اگر ذخیرهٔ
             * ترجیحات شکست می‌خورد، اشتراک ثبت می‌شد ولی push در ترجیحات
             * خاموش می‌ماند — گوشی «روشن» به‌نظر می‌رسید و هیچ اعلانی نمی‌آمد.
             * حالا شکست، خطای صریح برمی‌گرداند تا کاربر بداند.
             */
            $prefOk = true;
            if (function_exists('ntf_push_enable_pref')) {
                $prefOk = (bool) ntf_push_enable_pref($uid);
            }

            if (!$prefOk) {
                // اشتراک ذخیره شده؛ فقط ترجیح روشن نشد. صریح بگوییم.
                ntf_sub_out(500, array(
                    'ok' => false,
                    'error' => 'PREF_NOT_SAVED',
                    'message' => 'اشتراک ذخیره شد ولی تنظیمات اعلان به‌روز نشد. '
                               . 'یک بار دیگر «فعال‌کردن اعلان» را بزن.',
                ));
            }

            ntf_sub_out(200, array('ok' => true, 'id' => (int) $r['id'], 'devices' => ntf_push_active_count($uid)));
            break;

        /* ============ لغو این دستگاه ============ */
        case 'unsubscribe':
            if ($method !== 'POST') {
                ntf_sub_out(405, array('ok' => false, 'error' => 'METHOD_NOT_ALLOWED'));
            }
            $endpoint = isset($in['endpoint']) ? (string) $in['endpoint'] : '';
            ntf_push_unsubscribe($uid, $endpoint, false);

            $left = ntf_push_active_count($uid);
            if ($left === 0 && function_exists('ntf_push_disable_pref')) {
                ntf_push_disable_pref($uid);
            }
            ntf_sub_out(200, array('ok' => true, 'devices' => $left));
            break;

        /* ============ لغو همه ============ */
        case 'unsubscribe_all':
            if ($method !== 'POST') {
                ntf_sub_out(405, array('ok' => false, 'error' => 'METHOD_NOT_ALLOWED'));
            }
            ntf_push_unsubscribe($uid, '', true);
            if (function_exists('ntf_push_disable_pref')) {
                ntf_push_disable_pref($uid);
            }
            ntf_sub_out(200, array('ok' => true, 'devices' => 0));
            break;

        default:
            ntf_sub_out(400, array('ok' => false, 'error' => 'BAD_ACTION'));
    }

} catch (Throwable $e) {
    @error_log('[JOMA NTF] subscribe api: ' . $e->getMessage());
    ntf_sub_out(500, array('ok' => false, 'error' => 'SERVER_ERROR'));
}
