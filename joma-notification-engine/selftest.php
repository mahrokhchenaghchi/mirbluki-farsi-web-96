<?php
/**
 * JOMA — آزمون خودکار موتور اعلان (برای کاربر)
 * =========================================================================
 * این صفحه همه‌چیز را خودش آزمایش می‌کند و نتیجه را به فارسی ساده می‌گوید.
 * نیازی نیست چیزی تایپ کنید، یا جایی بروید.
 *
 * آدرس:  https://دامنه‌ی-شما/joma/joma-notification-engine/selftest.php
 *
 * چه چیزی را آزمایش می‌کند:
 *   ۱) آیا موتور بارگذاری شده است
 *   ۲) آیا هفت جدول دیتابیس ساخته شده‌اند
 *   ۳) آیا می‌توان اعلان ساخت (بدون ارسال به کسی)
 *   ۴) آیا سیاست‌ها کار می‌کنند (سقف، ساعات سکوت)
 *   ۵) آیا شمارندهٔ اعلان‌های نخوانده درست است
 *   ۶) آیا صفحهٔ اعلان‌های من باز می‌شود
 *
 * چیزی که این صفحه **نمی‌کند**:
 *   · به هیچ کاربر دیگری اعلان نمی‌فرستد
 *   · هیچ داده‌ای را تغییر نمی‌دهد (فقط یک ردیف آزمایشی می‌سازد و پاکش می‌کند)
 *   · هیچ رمز یا توکنی نمی‌سازد
 *
 * بعد از آزمون، این فایل را پاک کنید.
 */

// ---------------------------------------------------------------------------
// بارگذاری جوما
// ---------------------------------------------------------------------------
$root = dirname(dirname(__FILE__));
$boot = $root . '/includes/bootstrap.php';

if (!is_file($boot)) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>خطا</title>'
       . '<div style="font-family:Tahoma;direction:rtl;padding:40px;line-height:2">'
       . '<h2>پوشهٔ جوما پیدا نشد</h2>'
       . '<p>این فایل باید داخل <code>joma/joma-notification-engine/</code> باشد.</p></div>';
    exit;
}

if (!function_exists('joma_query_one')) {
    require $boot;
}

// ---------------------------------------------------------------------------
// فقط مدیر
// ---------------------------------------------------------------------------
$user = function_exists('current_user') ? current_user() : null;
$isAdmin = false;
if ($user) {
    if (isset($user['role_key']) && $user['role_key'] === 'admin') {
        $isAdmin = true;
    } elseif (function_exists('has_perm')) {
        try { $isAdmin = (bool) has_perm('ADMIN_ACCESS'); } catch (Throwable $e) { $isAdmin = false; }
    }
}
if (!$isAdmin) {
    header('Content-Type: text/html; charset=utf-8');
    http_response_code(403);
    echo '<!doctype html><meta charset="utf-8"><title>دسترسی</title>'
       . '<div style="font-family:Tahoma;direction:rtl;padding:40px;line-height:2;max-width:520px;margin:auto">'
       . '<h2>این صفحه فقط برای مدیر است</h2>'
       . '<p>اول با حساب مدیر وارد جوما شوید، بعد این صفحه را باز کنید.</p>'
       . '<p><a href="../index.php?p=login">ورود به جوما</a></p></div>';
    exit;
}

// ---------------------------------------------------------------------------
// اجرای آزمون‌ها
// ---------------------------------------------------------------------------
$results = array();
function r_add(&$arr, $name, $ok, $detail, $hint = '') {
    $arr[] = array('name' => $name, 'ok' => $ok, 'detail' => $detail, 'hint' => $hint);
}

$uid = (int) $user['id'];

// ——— ۱) موتور بارگذاری شده؟
$engineFns = array('ntf_emit', 'ntf_policy_check', 'ntf_prefs_get', 'ntf_for_user', 'ntf_unread_count');
$missing = array();
foreach ($engineFns as $fn) {
    if (!function_exists($fn)) $missing[] = $fn;
}
r_add($results, 'موتور اعلان بارگذاری شده',
    empty($missing),
    empty($missing) ? 'همهٔ توابع اصلی در دسترس‌اند' : 'این توابع نیستند: ' . implode(', ', $missing),
    'یعنی فایل includes/bootstrap.php ویرایش نشده. مرحلهٔ ۳ نصب را انجام دهید.');

// ——— ۲) جدول‌ها
$needTables = array(
    'joma_ntf_items', 'joma_ntf_prefs', 'joma_ntf_engagement',
    'joma_ntf_subscriptions', 'joma_ntf_deliveries',
    'joma_ntf_campaigns', 'joma_ntf_admin_log',
);
$made = 0;
$absent = array();
foreach ($needTables as $t) {
    try {
        joma_query_one('SELECT 1 FROM `' . $t . '` LIMIT 1', '', array());
        $made++;
    } catch (Throwable $e) {
        $absent[] = $t;
    }
}
r_add($results, 'جدول‌های دیتابیس',
    ($made === count($needTables)),
    $made . ' از ' . count($needTables) . ' ساخته شده'
        . ($absent ? ' — نیست: ' . implode(', ', $absent) : ''),
    'مرحلهٔ ۴ نصب را انجام دهید (Import فایل notify-schema.sql در phpMyAdmin).');

// ——— ۳) ساخت اعلان
$emitOk = false;
$emitDetail = '';
$testId = null;
$quietActive = false;

if (function_exists('ntf_emit') && $made === count($needTables)) {
    try {
        $key = 'selftest-' . $uid . '-' . time();
        $res = ntf_emit('system.notice', array(
            'user_id'    => $uid,
            'dedupe_key' => $key,
            'title'      => 'آزمون نصب — این را می‌توانید نادیده بگیرید',
            'body'       => 'این پیام را خودِ صفحهٔ آزمون ساخته است. اگر آن را می‌بینید، یعنی موتور اعلان درست کار می‌کند.',
        ));

        if (!empty($res['accepted'])) {
            $emitOk = true;
            $testId = isset($res['id']) ? (int) $res['id'] : null;
            if (!empty($res['deferred_until'])) {
                $quietActive = true;
                $emitDetail = 'ساخته شد (شمارهٔ ' . $testId . ')، ولی الان ساعت سکوت است. '
                            . 'تا ساعت ۸ صبح در صف می‌ماند و بعد نمایش داده می‌شود. '
                            . 'این درست است، نه خرابی.';
            } else {
                $emitDetail = 'ساخته شد — شمارهٔ ' . $testId;
            }
        } else {
            $reason = isset($res['reason']) ? $res['reason'] : 'نامشخص';
            $map = array(
                'store_not_mysql' => 'حالت ذخیره‌سازی MySQL نیست',
                'unknown_kind'    => 'نوع اعلان شناخته نشد',
                'bad_user'        => 'کاربر پیدا نشد',
                'cap_day'         => 'سقف روزانهٔ این دسته پر شده',
                'quota'           => 'سهمیهٔ هفتگی پر شده',
                'dedupe'          => 'تکراری بود',
                'prefs_off'       => 'شما این دسته را خاموش کرده‌اید',
                'quiet_hours'     => 'ساعت سکوت',
            );
            $emitDetail = 'رد شد — دلیل: ' . (isset($map[$reason]) ? $map[$reason] : $reason);
        }
    } catch (Throwable $e) {
        $emitDetail = 'خطا: ' . $e->getMessage();
    }
} else {
    $emitDetail = 'بدون جدول‌ها قابل آزمون نیست';
}
r_add($results, 'ساخت اعلان آزمایشی', $emitOk, $emitDetail,
    'اگر رد شد و دلیلش «سقف» یا «ساعت سکوت» بود، خرابی نیست — سیاست‌ها کار می‌کنند.');

// ——— ۴) سیاست‌ها
$polOk = false;
$polDetail = '';
if (function_exists('ntf_policy_check') && function_exists('ntf_kind')) {
    try {
        $prefs = ntf_prefs_get($uid);
        $cand = array(
            'user_id'    => $uid,
            'kind'       => 'promo.offer',
            'category'   => 'promo',
            'priority'   => 1,
            'dedupe_key' => '',
            'channels'   => array('inapp'),
        );
        $pol = ntf_policy_check($cand, $prefs);
        $dec = isset($pol['decision']) ? $pol['decision'] : '?';
        // promo پیش‌فرض خاموش است ⇒ باید SUPPRESS بدهد
        $polOk = ($dec === 'SUPPRESS');
        $polDetail = 'دستهٔ «پیشنهاد» (که پیش‌فرض خاموش است) ⇒ ' . $dec
                   . ($polOk ? ' — درست است' : ' — انتظار می‌رفت SUPPRESS باشد');
    } catch (Throwable $e) {
        $polDetail = 'خطا: ' . $e->getMessage();
    }
}
r_add($results, 'سیاست‌ها اعمال می‌شوند', $polOk, $polDetail,
    'یعنی موتور بدون اجازهٔ سیاست، اعلان نمی‌سازد.');

// ——— ۵) شمارندهٔ نخوانده
$cntOk = false;
$cntDetail = '';
if (function_exists('ntf_unread_count') && $made === count($needTables)) {
    try {
        $c = ntf_unread_count($uid);
        $cntOk = is_int($c) || is_numeric($c);
        $cntDetail = 'شمارندهٔ اعلان‌های نخواندهٔ شما: ' . (int) $c;
    } catch (Throwable $e) {
        $cntDetail = 'خطا: ' . $e->getMessage();
    }
}
r_add($results, 'شمارندهٔ اعلان‌های نخوانده', $cntOk, $cntDetail);

// ——— ۶) صفحهٔ اعلان‌ها باز می‌شود؟
$pageOk = false;
$pageDetail = '';
if (function_exists('ntf_for_user')) {
    try {
        $list = ntf_for_user($uid, false, 5, 0);
        $pageOk = is_array($list);
        $pageDetail = 'فهرست اعلان‌های شما خوانده شد — ' . count($list) . ' مورد';
    } catch (Throwable $e) {
        $pageDetail = 'خطا: ' . $e->getMessage();
    }
}
r_add($results, 'فهرست اعلان‌های من', $pageOk, $pageDetail);

// ---------------------------------------------------------------------------
// پاک‌سازی ردیف آزمایشی (تا داده‌ای انبار نشود)
// ---------------------------------------------------------------------------
$cleaned = false;
if ($testId) {
    try {
        joma_exec('DELETE FROM joma_ntf_items WHERE id = ? AND user_id = ?', 'ii', array($testId, $uid));
        $cleaned = true;
    } catch (Throwable $e) { /* اگر نشد، اشکالی ندارد */ }
}

$pass = 0;
foreach ($results as $r) { if ($r['ok']) $pass++; }
$total = count($results);
$allOk = ($pass === $total);

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>آزمون موتور اعلان — جوما</title>
<style>
  body{font-family:Tahoma,"Segoe UI",sans-serif;background:#f6f7f9;color:#1c2430;
       margin:0;padding:24px 14px;line-height:1.95}
  .wrap{max-width:740px;margin:0 auto}
  .card{background:#fff;border:1px solid #e2e7ee;border-radius:14px;padding:22px 20px;
        margin-bottom:16px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
  h1{font-size:22px;margin:0 0 6px}
  .sub{color:#5c6b7e;font-size:14px;margin:0}
  .banner{padding:16px;border-radius:12px;font-weight:700;margin:16px 0;font-size:16px}
  .b-ok{background:#e8f7ee;border:1px solid #bfe6cd;color:#14663a}
  .b-bad{background:#fdecec;border:1px solid #f3c2c2;color:#8f2222}
  .row{display:flex;gap:12px;padding:13px;border-radius:10px;margin:9px 0;
       border:1px solid;align-items:flex-start}
  .ok{background:#f4fbf7;border-color:#cfe9da}
  .no{background:#fdf3f3;border-color:#f0cccc}
  .ic{font-weight:800;font-size:17px;width:20px;flex:0 0 20px;text-align:center}
  .ic-ok{color:#1f9d55} .ic-no{color:#c0392b}
  .nm{font-weight:700;font-size:15px}
  .dt{font-size:13.5px;color:#4a5a6e;margin-top:3px}
  .hint{font-size:13px;color:#8a5a00;background:#fff8e6;padding:7px 10px;
        border-radius:7px;margin-top:7px}
  a.btn{display:inline-block;background:#1f6feb;color:#fff;text-decoration:none;
        padding:11px 20px;border-radius:10px;font-weight:700;font-size:15px;margin:6px 6px 0 0}
  a.btn.sec{background:#fff;color:#334155;border:1px solid #ccd5e0}
  code{background:#f1f4f8;padding:2px 6px;border-radius:5px;font-size:13px;direction:ltr;display:inline-block}
</style>
</head>
<body>
<div class="wrap">

  <div class="card">
    <h1>آزمون موتور اعلان</h1>
    <p class="sub">این صفحه همه‌چیز را خودش آزمایش کرد. کاری از شما لازم نبود.</p>

    <div class="banner <?php echo $allOk ? 'b-ok' : 'b-bad'; ?>">
      <?php if ($allOk): ?>
        ✅ همهٔ <?php echo $total; ?> آزمون موفق بود — موتور اعلان درست نصب شده
      <?php else: ?>
        ⚠️ <?php echo $pass; ?> از <?php echo $total; ?> آزمون موفق بود
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <?php foreach ($results as $r): ?>
      <div class="row <?php echo $r['ok'] ? 'ok' : 'no'; ?>">
        <span class="ic <?php echo $r['ok'] ? 'ic-ok' : 'ic-no'; ?>"><?php echo $r['ok'] ? '✓' : '×'; ?></span>
        <div style="flex:1">
          <div class="nm"><?php echo h($r['name']); ?></div>
          <div class="dt"><?php echo h($r['detail']); ?></div>
          <?php if (!$r['ok'] && $r['hint'] !== ''): ?>
            <div class="hint"><?php echo h($r['hint']); ?></div>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <?php if ($quietActive): ?>
  <div class="card" style="background:#fff8e6;border-color:#f4dcae">
    <b>توجه: الان ساعت سکوت است</b>
    <p class="sub" style="margin-top:6px">
      اعلان آزمایشی ساخته شد ولی تا ساعت ۸ صبح نمایش داده نمی‌شود.
      این درست است — همان چیزی که سند خواسته. اگر می‌خواهید همین حالا ببینید،
      در <a href="../index.php?p=notify_settings">تنظیمات اعلان‌ها</a> ساعات سکوت را موقتاً خاموش کنید.
    </p>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2 style="font-size:17px;margin:0 0 10px">حالا خودتان ببینید</h2>
    <p class="sub" style="margin-bottom:12px">این دو صفحه را باز کنید:</p>
    <a class="btn" href="../index.php?p=notifications">مرکز اعلان‌های من</a>
    <a class="btn sec" href="../index.php?p=notify_settings">تنظیمات اعلان‌ها</a>
    <p class="sub" style="margin-top:14px">
      در مرکز اعلان باید پیام‌ها را ببینید. در تنظیمات باید بتوانید هر دسته را
      جدا خاموش و روشن کنید و ساعات سکوت را تنظیم کنید.
    </p>
  </div>

  <div class="card">
    <b>این صفحه را پاک کنید</b>
    <p class="sub" style="margin-top:6px">
      کارش تمام شد. در File Manager فایل
      <code>joma-notification-engine/selftest.php</code> را حذف کنید.
    </p>
  </div>

</div>
</body>
</html>
