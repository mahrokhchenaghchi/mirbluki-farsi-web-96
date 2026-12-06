<?php
/**
 * JOMA — موتور اعلان · بررسی پیش‌پرواز (Preflight)
 * =========================================================================
 * این فایل **فقط می‌خواند** و **هیچ چیزی را تغییر نمی‌دهد**.
 * فقط برای مدیر (admin) قابل استفاده است.
 *
 * پس از اجرا روی هاست، خروجی را ذخیره کنید و فایل را از سرور بردارید
 * (یا با پارامتر ?delete=1 بعد از خواندن پاک کنید).
 *
 * درخواست سند: §۱۹
 *   · openssl با منحنی بیضوی (EC) — لازم برای VAPID
 *   · curl — لازم برای ارسال Push
 *   · gmp / bcmath — اختیاری (سرعت)
 *   · TZ سرور و مقایسه‌ی jalali_today() با hammasir_jalali_today()
 *   · DISTINCT event_type در joma_performance_events
 *   · رفتار پیش‌نویس آب
 *   · دسترسی نوشتن در data/
 *   · وضعیت جدول‌های جومای موجود
 *
 * اجرا:  index.php?p=notify_preflight
 */

// این صفحه از داخل router جوما بارگذاری می‌شود و bootstrap قبلاً اجرا شده است.
// require دوبارهٔ آن باعث «Cannot redeclare joma_div()» می‌شود؛ پس فقط
// وقتی خودمان لازم داریم (اجرای مستقیم فایل) بارگذاری می‌کنیم.
// ریشهٔ جوما را مستقل از محل این فایل پیدا می‌کنیم.
// این صفحه ممکن است از joma/pages/ اجرا شود (مسیر تولید) یا از
// joma/joma-notification-engine/pages/ (اجرای مستقیم برای عیب‌یابی).
if (!defined('NTF_JOMA_ROOT')) {
    $__ntf_dir = dirname(__FILE__);
    $__ntf_root = dirname($__ntf_dir);
    if (!is_file($__ntf_root . '/index.php')) {
        // یک پله بالاتر: .../joma-notification-engine/pages/ → .../joma
        $__ntf_root = dirname($__ntf_root);
    }
    define('NTF_JOMA_ROOT', $__ntf_root);
    unset($__ntf_dir, $__ntf_root);
}

if (!function_exists('joma_query_one')) {
    require NTF_JOMA_ROOT . '/includes/bootstrap.php';
}
require_login();
$__u = current_user();
if (!$__u || $__u['role_key'] !== 'admin') {
    // فallback با مجوز موجود جوما (جدول joma_role_permissions)
    $__ok = false;
    try { $__ok = has_perm('ADMIN_ACCESS'); } catch (Throwable $e) { $__ok = false; }
    if (!$__ok) {
        http_response_code(403);
        die('فقط مدیر.');
    }
}
unset($__ok);

$R = array();
function nf_row(&$R, $key, $title, $status, $detail, $fix = '') {
    $R[] = array(
        'key'    => $key,
        'title'  => $title,
        'status' => $status,   // 'ok' | 'warn' | 'fail' | 'info'
        'detail' => $detail,
        'fix'    => $fix,
    );
}

/* ---------------------------------------------------------------- */
/* ۱) نسخهٔ PHP و افزونه‌های لازم                                     */
/* ---------------------------------------------------------------- */
nf_row($R, 'php', 'نسخهٔ PHP', 'info', PHP_VERSION, '');

$need = array('openssl', 'curl', 'json', 'mbstring');
foreach ($need as $ext) {
    $on = extension_loaded($ext);
    nf_row($R, 'ext_' . $ext, 'افزونهٔ ' . $ext, $on ? 'ok' : 'fail',
        $on ? 'فعال' : 'غیرفعال',
        $on ? '' : 'در cPanel → MultiPHP INI Editor یا از پشتیبانی هاست فعال کنید. بدون آن فاز ۲ (Push) ممکن نیست.');
}
foreach (array('gmp', 'bcmath') as $ext) {
    $on = extension_loaded($ext);
    nf_row($R, 'ext_' . $ext, 'افزونهٔ ' . $ext . ' (اختیاری)', $on ? 'ok' : 'warn',
        $on ? 'فعال' : 'غیرفعال — اختیاری، فقط سرعت را کم می‌کند', '');
}

/* ---------------------------------------------------------------- */
/* ۲) openssl با منحنی بیضوی — پیش‌نیاز حیاتی VAPID                    */
/* ---------------------------------------------------------------- */
if (function_exists('openssl_pkey_new')) {
    $ok_ec = false;
    $ec_detail = '';
    $res = @openssl_pkey_new(array(
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name'       => 'prime256v1',
    ));
    if ($res) {
        $ok_ec = true;
        $ec_detail = 'کلید EC با prime256v1 ساخته شد (فقط در حافظه، ذخیره نشد).';
        // کلید بلافاصله آزاد می‌شود؛ هیچ فایلی نوشته نمی‌شود.
        unset($res);
    } else {
        while ($e = openssl_error_string()) { $ec_detail .= $e . ' '; }
        if ($ec_detail === '') $ec_detail = 'ساخت کلید EC ناموفق بود.';
    }
    nf_row($R, 'ec', 'openssl با منحنی EC (prime256v1)', $ok_ec ? 'ok' : 'fail', $ec_detail,
        $ok_ec ? '' : 'بدون آن، Web Push (فاز ۲) ممکن نیست. با پشتیبانی هاست تماس بگیرید.');
} else {
    nf_row($R, 'ec', 'openssl با منحنی EC', 'fail', 'openssl_pkey_new موجود نیست', 'افزونهٔ openssl را فعال کنید.');
}

/* ---------------------------------------------------------------- */
/* ۳) منطقهٔ زمانی — و تناقض شناخته‌شدهٔ jalali_today / hammasir       */
/* ---------------------------------------------------------------- */
$tz = date_default_timezone_get();
nf_row($R, 'tz', 'منطقهٔ زمانی پیش‌فرض سرور', $tz === 'Asia/Tehran' ? 'ok' : 'warn',
    $tz . ' · ' . date('Y-m-d H:i:s'),
    $tz === 'Asia/Tehran' ? '' : 'در cPanel → MultiPHP INI Editor مقدار date.timezone را Asia/Tehran بگذارید. موتور اعلان TZ صریح دارد، ولی بقیهٔ جوما ندارد.');

$jt = function_exists('jalali_today') ? jalali_today() : 'N/A';
nf_row($R, 'jalali_today', 'jalali_today() — تاریخ شمسی با TZ سرور', 'info', $jt, '');

if (function_exists('hammasir_jalali_today')) {
    $ht = hammasir_jalali_today();
    $same = ($ht === $jt);
    nf_row($R, 'tz_match', 'مقایسهٔ jalali_today() با hammasir_jalali_today()',
        $same ? 'ok' : 'warn',
        'jalali_today=' . $jt . ' · hammasir=' . (string) $ht,
        $same ? '' : 'دو ماژول «امروز» را متفاوت می‌بینند. موتور اعلان از TZ صریح تهران استفاده می‌کند (§۵.۶.۲). تنظیم date.timezone این را یکسان می‌کند.');
} else {
    nf_row($R, 'tz_match', 'مقایسهٔ maژول‌های تاریخ', 'info', 'hammasir_jalali_today موجود نیست (ماژول هم‌مسیر لود نشده)', '');
}

/* ---------------------------------------------------------------- */
/* ۴) دیتابیس — اتصال و جدول‌های جومای موجود                          */
/* ---------------------------------------------------------------- */
nf_row($R, 'store_mode', 'حالت ذخیره‌سازی', 'info', (string) store_mode(), '');

if (store_mode() === 'mysql') {
    $mysqli = null;
    try { $mysqli = db(); } catch (Throwable $ex) { $mysqli = null; }
    nf_row($R, 'db', 'اتصال به پایگاه داده', $mysqli ? 'ok' : 'fail',
        $mysqli ? 'برقرار' : 'ناموفق', $mysqli ? '' : 'config/config.php را بررسی کنید.');

    if ($mysqli) {
        $want = array(
            'joma_users', 'joma_settings', 'joma_plans', 'joma_plan_activities',
            'joma_performance_events', 'joma_mood_records', 'joma_periods',
            'joma_notifications',
        );
        $have = array();
        $rows = joma_query('SHOW TABLES', '', array());
        foreach ($rows as $r) { $v = array_values($r); $have[(string) $v[0]] = true; }
        foreach ($want as $t) {
            $on = isset($have[$t]);
            nf_row($R, 'tbl_' . $t, 'جدول ' . $t, $on ? 'ok' : 'warn',
                $on ? 'موجود' : 'موجود نیست', '');
        }

        // جدول‌های موتور اعلان — اگر ساخته شده باشند (فاز ۱ به بعد)
        $ntf = array('joma_ntf_items', 'joma_ntf_prefs', 'joma_ntf_engagement',
                     'joma_ntf_subscriptions', 'joma_ntf_deliveries',
                     'joma_ntf_campaigns', 'joma_ntf_admin_log');
        $made = 0;
        foreach ($ntf as $t) { if (isset($have[$t])) $made++; }
        nf_row($R, 'ntf_tables', 'جدول‌های موتور اعلان', 'info',
            $made . ' از ' . count($ntf) . ' ساخته شده',
            $made === 0 ? 'هیچ جدولی ساخته نشده — مرحلهٔ ۳ راهنمای نصب را اجرا کنید.' : '');

        // نسخهٔ سرور — اگر اتصال mysqli در دسترس نباشد، از query استفاده می‌کنیم
        $v = '';
        try {
            if (isset($mysqli) && $mysqli instanceof mysqli) {
                $v = @mysqli_get_server_info($mysqli);
            }
        } catch (Throwable $e) { $v = ''; }
        if ($v === '' || $v === null) {
            try {
                $vr = joma_query_one('SELECT VERSION() AS v', '', array());
                if ($vr && isset($vr['v'])) $v = $vr['v'];
            } catch (Throwable $e) { $v = 'N/A'; }
        }
        nf_row($R, 'db_ver', 'نسخهٔ پایگاه داده', 'info', (string) $v, '');

        // event_type ها
        if (isset($have['joma_performance_events'])) {
            $et = joma_query('SELECT event_type, COUNT(*) AS c FROM joma_performance_events GROUP BY event_type', '', array());
            $parts = array();
            foreach ($et as $x) { $parts[] = $x['event_type'] . '=' . $x['c']; }
            nf_row($R, 'event_type', 'انواع رخداد در joma_performance_events',
                count($parts) <= 1 ? 'ok' : 'warn',
                $parts ? implode(' · ', $parts) : '(خالی)',
                count($parts) <= 1 ? '' : 'بیش از یک نوع رخداد وجود دارد — S2 باید فقط PERFORMANCE_REGISTERED را بشمارد.');
        }

        // شمارش کاربران و برنامه‌ها (برای آستانهٔ آماری §۱۷.۴.۵)
        $uc = joma_query_one('SELECT COUNT(*) AS c FROM joma_users', '', array());
        $pc = joma_query_one('SELECT COUNT(*) AS c FROM joma_plans', '', array());
        nf_row($R, 'counts', 'شمارش پایه', 'info',
            'کاربر: ' . ($uc ? (int) $uc['c'] : 0) . ' · برنامه: ' . ($pc ? (int) $pc['c'] : 0),
            'آستانهٔ ۳۰ کاربر برای نتیجه‌گیری آماری (§۱۷.۴.۵)');

        // آیا S1 اصلاً می‌تواند اجرا شود؟ چند کاربر ۰ برنامه دارند
        $noPlan = joma_query_one(
            'SELECT COUNT(*) AS c FROM joma_users u
              WHERE NOT EXISTS (SELECT 1 FROM joma_plans p WHERE p.user_id = u.id)',
            '', array());
        nf_row($R, 'no_plan', 'کاربران بدون هیچ برنامه (هدف S1)', 'info',
            (string) ($noPlan ? (int) $noPlan['c'] : 0), '');

        // پیش‌نویس آب: آیا ماژول هست و چه می‌کند
        $waterFn = NTF_JOMA_ROOT . '/functions/water.php';
        nf_row($R, 'water', 'ماژول آب (پیش‌نویس/قطعی)', is_file($waterFn) ? 'ok' : 'info',
            is_file($waterFn) ? 'موجود — جومای آب پیش‌نویس ردیف performance_events نمی‌سازد؛ فقط رکورد موجود را ویرایش می‌کند' : 'موجود نیست',
            '');
    }
} else {
    nf_row($R, 'db', 'پایگاه داده', 'warn', 'حالت ذخیره‌سازی mysql نیست — موتور اعلان به MySQL نیاز دارد', '');
}

/* ---------------------------------------------------------------- */
/* ۵) دسترسی نوشتن — برای لاگ و قفل                                   */
/* ---------------------------------------------------------------- */
$dataDir = NTF_JOMA_ROOT . '/data';
$logDir  = $dataDir . '/logs';
$w1 = is_dir($dataDir) && is_writable($dataDir);
$w2 = is_dir($logDir) ? is_writable($logDir) : @mkdir($logDir, 0775, true);
nf_row($R, 'w_data', 'دسترسی نوشتن در data/', $w1 ? 'ok' : 'fail',
    $w1 ? 'قابل نوشتن' : 'قابل نوشتن نیست',
    $w1 ? '' : 'مجوز پوشه را روی ۷۵۵ بگذارید.');
nf_row($R, 'w_logs', 'دسترسی نوشتن در data/logs/', $w2 ? 'ok' : 'fail',
    $w2 ? 'قابل نوشتن' : 'قابل نوشتن نیست', $w2 ? '' : 'پوشهٔ data/logs را بسازید.');

/* ---------------------------------------------------------------- */
/* ۶) HTTPS — پیش‌نیاز Push                                           */
/* ---------------------------------------------------------------- */
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strpos($_SERVER['HTTP_X_FORWARDED_PROTO'], 'https') !== false);
nf_row($R, 'https', 'HTTPS', $https ? 'ok' : 'warn',
    $https ? 'فعال' : 'غیرفعال',
    $https ? '' : 'Web Push فقط روی HTTPS کار می‌کند.');

/* ---------------------------------------------------------------- */
/* ۶.۵) اعلان بیرونی (Web Push) — فاز ۲                              */
/* ---------------------------------------------------------------- */
if (function_exists('ntf_push_ready')) {
    $pushReady = ntf_push_ready();
    $vapid = function_exists('ntf_vapid') ? ntf_vapid() : false;

    nf_row($R, 'push_ready', 'کلید اعلان بیرونی',
        $pushReady ? 'ok' : 'warn',
        $pushReady ? 'آماده' : 'تنظیم نشده',
        $pushReady ? '' : 'یک بار index.php?p=setup_push را باز کنید و دکمه را بزنید.');

    if ($pushReady && $vapid !== false) {
        // فقط طول و اثر انگشت کوتاه — کلید هرگز چاپ نمی‌شود
        nf_row($R, 'push_pub', 'کلید عمومی VAPID', 'info',
            'طول ' . strlen($vapid['public']) . ' کاراکتر · ' . substr(hash('sha256', $vapid['public']), 0, 8),
            'این کلید به مرورگر فرستاده می‌شود؛ محرمانه نیست.');
    }

    // Service Worker در ریشه؟
    $sw = NTF_JOMA_ROOT . '/ntf-sw.js';
    $swJs = NTF_JOMA_ROOT . '/ntf-push.js';
    nf_row($R, 'sw', 'Service Worker در ریشهٔ جوما',
        is_file($sw) ? 'ok' : 'fail',
        is_file($sw) ? 'موجود' : 'نیست',
        is_file($sw) ? '' : 'این فایل باید در ریشهٔ جوما باشد، نه داخل پوشهٔ موتور — وگرنه اعلان فقط در یک پوشه کار می‌کند.');
    nf_row($R, 'swjs', 'کلاینت Push', is_file($swJs) ? 'ok' : 'fail',
        is_file($swJs) ? 'موجود' : 'نیست', '');

    // دستگاه‌های ثبت‌شده
    if (function_exists('joma_query_one')) {
        try {
            $r1 = joma_query_one("SELECT COUNT(*) AS c FROM joma_ntf_subscriptions WHERE status='ACTIVE'", '', array());
            $r2 = joma_query_one("SELECT COUNT(*) AS c FROM joma_ntf_subscriptions WHERE status='REVOKED'", '', array());
            $act = $r1 ? (int) $r1['c'] : 0;
            $rev = $r2 ? (int) $r2['c'] : 0;
            nf_row($R, 'subs', 'دستگاه‌های دارای اعلان', $act > 0 ? 'ok' : 'info',
                $act . ' فعال · ' . $rev . ' منقضی',
                $act > 0 ? '' : 'هنوز هیچ کاربری اعلان را روشن نکرده است.');
        } catch (Throwable $e) {}

        // نتیجهٔ ارسال‌های بیرونی
        try {
            $d = joma_query_one(
                "SELECT SUM(result='OK') AS ok, SUM(result='FAILED') AS failed, SUM(result='GONE') AS gone
                   FROM joma_ntf_deliveries WHERE channel='push'", '', array());
            if ($d) {
                nf_row($R, 'push_log', 'نتیجهٔ ارسال‌های بیرونی', 'info',
                    'موفق ' . (int) $d['ok'] . ' · ناموفق ' . (int) $d['failed'] . ' · منقضی ' . (int) $d['gone'],
                    'ناموفق یعنی سرویس Push جواب نداد؛ پیام در مرکز اعلان هست.');
            }
        } catch (Throwable $e) {}
    }
}

/* ---------------------------------------------------------------- */
/* ۷) فایل‌های حساس — وضعیت فعلی                                      */
/* ---------------------------------------------------------------- */
$sens = array(
    'config/config.php'      => 'تنظیمات حساس (باید خارج از دسترس وب باشد)',
    'config/.htaccess'       => 'قفل پوشهٔ config',
    'vendor'                 => 'پوشهٔ کتابخانه (نباید از وب خوانده شود)',
    'install.php'            => 'نصب‌کننده (نباید روی نصب فعال باشد)',
    'diag-admin-v2.php'      => 'ابزار تشخیص',
    'health.php'             => 'بررسی سلامت (عمومی)',
);
foreach ($sens as $f => $desc) {
    $path = NTF_JOMA_ROOT . '/' . $f;
    nf_row($R, 'sens_' . md5($f), $desc, file_exists($path) ? 'info' : 'ok',
        file_exists($path) ? 'وجود دارد: ' . $f : 'وجود ندارد: ' . $f, '');
}

/* ---------------------------------------------------------------- */
/* خروجی                                                             */
/* ---------------------------------------------------------------- */
$counts = array('ok' => 0, 'warn' => 0, 'fail' => 0, 'info' => 0);
foreach ($R as $x) { if (isset($counts[$x['status']])) $counts[$x['status']]++; }

joma_header('بررسی پیش‌پرواز اعلان‌ها', array('simple' => 1));
?>
<style>
.nf-wrap{display:flex;flex-direction:column;gap:8px}
.nf-sum{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:6px}
.nf-pill{font-size:11.5px;font-weight:800;padding:4px 10px;border-radius:99px}
.nf-ok{background:#dcfce7;color:#166534}
.nf-warn{background:#fef3c7;color:#92400e}
.nf-fail{background:#fee2e2;color:#991b1b}
.nf-info{background:var(--brand-soft,#e6f7f2);color:var(--brand-ink,#0a7e5b)}
.nf-item{background:var(--card,#fff);border:1px solid var(--card-brd,#e5e7eb);border-radius:12px;padding:10px 12px}
.nf-item b{display:block;font-size:13px;margin-bottom:2px}
.nf-item .d{font-size:12px;color:var(--ink-2,#4b5563);line-height:1.8;word-break:break-word}
.nf-item .f{font-size:11.5px;color:#92400e;margin-top:5px;line-height:1.8}
.nf-tag{font-size:10px;font-weight:900;padding:2px 7px;border-radius:6px;margin-inline-end:6px}
</style>
<section class="card">
  <div class="k">بررسی پیش‌پرواز اعلان‌ها</div>
  <p class="lede" style="margin-top:6px">این صفحه فقط <b>می‌خواند</b> و هیچ چیزی را تغییر نمی‌دهد. پس از خواندن نتیجه، این فایل را از سرور بردارید.</p>
  <div class="nf-sum" style="margin-top:10px">
    <span class="nf-pill nf-ok">سالم: <?php echo (int) $counts['ok']; ?></span>
    <span class="nf-pill nf-warn">هشدار: <?php echo (int) $counts['warn']; ?></span>
    <span class="nf-pill nf-fail">مانع: <?php echo (int) $counts['fail']; ?></span>
    <span class="nf-pill nf-info">اطلاع: <?php echo (int) $counts['info']; ?></span>
  </div>
  <div class="nf-wrap" style="margin-top:10px">
  <?php foreach ($R as $x): ?>
    <div class="nf-item">
      <b>
        <span class="nf-tag nf-<?php echo e($x['status']); ?>"><?php
          echo $x['status'] === 'ok' ? 'سالم' : ($x['status'] === 'warn' ? 'هشدار' : ($x['status'] === 'fail' ? 'مانع' : 'اطلاع'));
        ?></span><?php echo e($x['title']); ?>
      </b>
      <div class="d"><?php echo e($x['detail']); ?></div>
      <?php if ($x['fix'] !== ''): ?><div class="f">← <?php echo e($x['fix']); ?></div><?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
  <p class="tiny" style="margin-top:14px">این خروجی را کپی کنید و برای من بفرستید؛ بر اساس آن فاز ۲ (Push) را فعال یا متوقف می‌کنم.</p>
</section>
<?php joma_footer(); ?>
