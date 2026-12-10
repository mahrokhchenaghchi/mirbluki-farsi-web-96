<?php
/**
 * JOMA — صفحهٔ نصب موتور اعلان (از مرورگر)
 * =========================================================================
 * این صفحه کار مرحلهٔ ۳ راهنمای نصب را با یک دکمه انجام می‌دهد. بدون Terminal،
 * بدون SSH، بدون کدنویسی.
 *
 * آدرس:  https://دامنه‌ی-شما/joma/joma-notification-engine/setup.php
 *
 * قواعد امنیتی:
 *   · فقط با حساب مدیر جوما کار می‌کند
 *   · بعد از پایان، خودش را قفل می‌کند و هیچ کاری نمی‌کند
 *   · هیچ رمز/توکنی نمی‌سازد و ذخیره نمی‌کند
 *   · فقط داخل پوشهٔ جوما می‌نویسد
 *   · هر تغییر با پشتیبان‌گیری و بررسی نحو همراه است
 */

// ---------------------------------------------------------------------------
// بارگذاری جوما
// ---------------------------------------------------------------------------
$root = dirname(dirname(__FILE__));            // پوشهٔ جوما
$boot = $root . '/includes/bootstrap.php';

if (!is_file($boot)) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>خطا</title>'
       . '<div style="font-family:Tahoma,sans-serif;direction:rtl;padding:40px;line-height:2">'
       . '<h2>پوشهٔ جوما پیدا نشد</h2>'
       . '<p>این فایل باید داخل پوشهٔ <code>joma/joma-notification-engine/</code> باشد.</p>'
       . '</div>';
    exit;
}

// اگر از داخل جوما باز شده باشد، bootstrap قبلاً اجرا شده است.
// require دوبارهٔ آن باعث «Cannot redeclare joma_div()» می‌شود.
if (!function_exists('joma_query_one')) {
    require $boot;
}

require_once __DIR__ . '/install/lib_install.php';

// ---------------------------------------------------------------------------
// فقط مدیر
// ---------------------------------------------------------------------------
$user = null;
if (function_exists('current_user')) {
    $user = current_user();
}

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
       . '<div style="font-family:Tahoma,sans-serif;direction:rtl;padding:40px;line-height:2;max-width:520px;margin:auto">'
       . '<h2>این صفحه فقط برای مدیر است</h2>'
       . '<p>اگر مدیر جوما هستید، اول با حساب مدیر وارد شوید و بعد این صفحه را باز کنید.</p>'
       . '<p><a href="' . htmlspecialchars($root === '' ? '/joma/' : '../index.php?p=login', ENT_QUOTES, 'UTF-8') . '">ورود به جوما</a></p>'
       . '</div>';
    exit;
}

// ---------------------------------------------------------------------------
// محافظت در برابر درخواست جعلی (CSRF)
// ---------------------------------------------------------------------------
function ntf_setup_token()
{
    if (empty($_SESSION['ntf_setup_token'])) {
        $_SESSION['ntf_setup_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['ntf_setup_token'];
}

$token = ntf_setup_token();
$action = isset($_POST['ntf_action']) ? (string) $_POST['ntf_action'] : '';
$posted = isset($_POST['ntf_token']) ? (string) $_POST['ntf_token'] : '';
$csrOk = ($action !== '' && hash_equals($token, $posted));

$status = ntf_install_status();
$rows = array();
$headline = '';
$reverted = false;
$done = false;

// ---------------------------------------------------------------------------
// انجام کار
// ---------------------------------------------------------------------------
if ($action !== '' && !$csrOk) {
    $rows[] = ntf_row('bad', 'درخواست معتبر نبود. صفحه را نوسازی کنید و دوباره امتحان کنید.');
} elseif ($csrOk) {

    if ($action === 'install') {
        // اول محیط را بررسی کن؛ اگر مشکلی هست، تغییر نده
        $env = ntf_check_environment();
        $envBad = ntf_count_bad($env);
        if ($envBad > 0) {
            $rows = $env;
            $headline = 'قبل از نصب باید یک چیز درست شود';
        } else {
            $rows = ntf_install_run();
            $ver = ntf_install_verify();
            $rows = array_merge($rows, $ver['rows']);
            $reverted = $ver['reverted'];
            $status = ntf_install_status();
            if ($reverted) {
                $headline = 'یک فایل خراب شد — همه‌چیز خودکار برگشت';
            } elseif (ntf_count_bad($rows) > 0) {
                $headline = 'نصب کامل نشد — چند مورد را ببینید';
            } else {
                $headline = 'نصب انجام شد';
                $done = true;
            }
        }
    } elseif ($action === 'check') {
        $rows = ntf_check_environment();
        $rows = array_merge($rows, ntf_install_run(null, true));
        $headline = 'بررسی انجام شد — هیچ فایلی تغییر نکرد';
    } elseif ($action === 'revert_pwa') {
        /*
         * بازگردانی فقط مرحلهٔ PWA.
         * Push، مرکز اعلان و دیتابیس لمس نمی‌شوند — این تفاوت اصلی این
         * دکمه با «بازگشت کامل» است و دلیل وجودش هم همین است.
         */
        $rev = ntf_pwa_revert();
        foreach ($rev as $line) {
            $rows[] = ntf_row(strpos($line, 'دست‌نخورده') !== false ? 'info' : 'ok', $line);
        }
        $rows[] = ntf_row('warn', 'حالا یک بار جوما را در مرورگر باز کنید و صفحه را نوسازی کنید.');
        $status = ntf_install_status();
        $headline = 'مرحلهٔ PWA برداشته شد — بقیهٔ سیستم دست‌نخورده است';
    } elseif ($action === 'undo') {
        $restored = ntf_install_undo();
        if (!$restored) {
            $rows[] = ntf_row('warn', 'پشتیبانی پیدا نشد — یعنی این صفحه قبلاً چیزی تغییر نداده است.');
        } else {
            foreach ($restored as $r) $rows[] = ntf_row('ok', 'برگردانده شد: ' . $r);
            $rows[] = ntf_row('info', 'حالا پوشهٔ joma-notification-engine را rename کنید به joma-notification-engine-OFF تا منو هم برگردد.');
        }
        $status = ntf_install_status();
        $headline = 'بازگشت انجام شد';
    }
}

// ---------------------------------------------------------------------------
// نمایش
// ---------------------------------------------------------------------------
$kindStyle = array(
    'ok'   => array('bg' => '#e8f7ee', 'bd' => '#bfe6cd', 'ic' => '✓'),
    'skip' => array('bg' => '#eef2f7', 'bd' => '#d3dce6', 'ic' => '•'),
    'warn' => array('bg' => '#fff7e6', 'bd' => '#f4dcae', 'ic' => '!'),
    'bad'  => array('bg' => '#fdecec', 'bd' => '#f3c2c2', 'ic' => '×'),
    'info' => array('bg' => '#eef4fd', 'bd' => '#cfdff7', 'ic' => 'i'),
);

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
/**
 * ارقام لاتین را فارسی می‌کند تا شمارش با بقیهٔ متن یکدست باشد.
 *
 * ⚠️ نام باید پیشوند ntf_ داشته باشد: جوما خودش تابعی به نام fa_num() در
 * includes/jalali.php دارد و تعریف دوباره، خطای مرگبار و صفحهٔ سفید می‌دهد.
 * این را آزمون واقعی نشان داد، نه بازبینی چشمی.
 */
if (!function_exists('ntf_fa_num')) {
    function ntf_fa_num($n) {
        return str_replace(array('0','1','2','3','4','5','6','7','8','9'),
                           array('۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'), (string) $n);
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>نصب موتور اعلان — جوما</title>
<style>
  body{font-family:Tahoma,"Segoe UI",sans-serif;background:#f6f7f9;color:#1c2430;margin:0;padding:24px 14px;line-height:1.9}
  .wrap{max-width:760px;margin:0 auto}
  .card{background:#fff;border:1px solid #e2e7ee;border-radius:14px;padding:22px 20px;margin-bottom:16px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
  h1{font-size:21px;margin:0 0 6px}
  h2{font-size:16px;margin:0 0 10px}
  .sub{color:#5c6b7e;font-size:13px;margin:0}
  .bar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:16px}
  button{font-family:inherit;font-size:15px;border-radius:10px;padding:12px 20px;border:1px solid transparent;cursor:pointer;font-weight:700}
  .primary{background:#1f6feb;color:#fff}
  .primary:hover{background:#1a5fd0}
  .ghost{background:#fff;border-color:#ccd5e0;color:#334155}
  .danger{background:#fff;border-color:#e6b8b8;color:#a52a2a}
  .row{display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border-radius:10px;margin:7px 0;font-size:14px;border:1px solid}
  .ic{font-weight:800;width:18px;flex:0 0 18px;text-align:center}
  .step{display:flex;gap:12px;padding:12px 0;border-bottom:1px dashed #e6ebf2}
  .step:last-child{border-bottom:0}
  .num{flex:0 0 26px;height:26px;border-radius:50%;background:#eef2f7;color:#334155;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:13px}
  .ok-num{background:#1f9d55;color:#fff}
  code{background:#f1f4f8;padding:2px 6px;border-radius:5px;font-size:13px;direction:ltr;display:inline-block}
  .banner{padding:14px 16px;border-radius:12px;font-weight:700;margin-bottom:14px}
  .b-ok{background:#e8f7ee;border:1px solid #bfe6cd;color:#14663a}
  .b-bad{background:#fdecec;border:1px solid #f3c2c2;color:#8f2222}
  .note{font-size:13px;color:#5c6b7e;margin-top:10px}
  .proto{background:#fbfcfe;border:1px dashed #cfd9e6;border-radius:10px;padding:12px 14px;font-size:13px;color:#43536b;margin-top:14px}
</style>
</head>
<body>
<div class="wrap">

  <div class="card">
    <h1>نصب موتور اعلان جوما</h1>
    <p class="sub">این صفحه کارهای فنی را برای شما انجام می‌دهد. بدون دستور، بدون کد.</p>

    <div style="display:flex;gap:8px;margin-top:16px;flex-wrap:wrap">
      <?php
      $chips = array(
        array('ویرایش فایل‌های جوما', $status['edits_done'], $status['edits_total']),
        array('کپی صفحه‌ها', $status['pages_done'], $status['pages_total']),
      );
      foreach ($chips as $c) {
          $isDone = ($c[1] === $c[2] && $c[2] > 0);
          echo '<span style="font-size:13px;padding:6px 12px;border-radius:20px;border:1px solid '
             . ($isDone ? '#bfe6cd' : '#e2e7ee') . ';background:' . ($isDone ? '#e8f7ee' : '#f6f7f9') . '">'
             . h($c[0]) . ': ' . h(ntf_fa_num($c[1]) . ' از ' . ntf_fa_num($c[2])) . '</span>';
      }
      ?>
    </div>
  </div>

  <?php if ($headline !== ''): ?>
  <div class="card">
    <div class="banner <?php echo ($done || $action === 'check') ? 'b-ok' : 'b-bad'; ?>">
      <?php echo h($headline); ?>
    </div>
    <?php foreach ($rows as $r):
        $s = isset($kindStyle[$r['kind']]) ? $kindStyle[$r['kind']] : $kindStyle['info']; ?>
      <div class="row" style="background:<?php echo $s['bg']; ?>;border-color:<?php echo $s['bd']; ?>">
        <span class="ic"><?php echo h($s['ic']); ?></span>
        <span><?php echo h($r['text']); ?></span>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($status['complete'] && $action === ''): ?>
  <div class="card">
    <div class="banner b-ok">نصب کامل است — همهٔ صفحه‌ها و مسیرها سر جایشان هستند.</div>
    <p class="note">اگر می‌خواهید مطمئن شوید همه‌چیز سالم است، «بررسی» را بزنید.</p>
  </div>
  <?php endif; ?>

  <?php /* اگر نشانه در فایل هست ولی مسیری غایب است (نسخهٔ قبلی نصب بوده)،
           این کارت دقیقاً می‌گوید چه چیزی مانده و دکمهٔ نصب پایین‌تر ظاهر می‌شود. */ ?>
  <?php if (!empty($status['routes_missing']) && $action === ''): ?>
  <div class="card">
    <div class="banner b-bad">یک کار مانده: یک مسیر تازه در index.php اضافه نشده.</div>
    <p class="sub">بدون این مسیر، آدرس‌های اعلان بی‌صدا به صفحهٔ خانه می‌روند. پایین همین صفحه
    دکمهٔ <b>«۲) نصب کن»</b> را بزنید — فقط همین یک مسیر اضافه می‌شود و بقیهٔ فایل‌ها دست‌نخورده می‌مانند.</p>
    <?php foreach ($status['routes_missing'] as $mr): ?>
      <div class="row" style="background:#fff7e6;border-color:#f4dcae"><span class="ic">!</span><span><?php echo h($mr); ?></span></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($done): ?>
  <div class="card">
    <h2>نصب انجام شد — این سه کار باقی مانده</h2>
    <div class="step">
      <div class="num ok-num">۱</div>
      <div><b>جدول‌های دیتابیس را بسازید</b><br>
      <span class="sub">این صفحه نمی‌تواند. باید در phpMyAdmin فایل <code>database/notify-schema.sql</code> را Import کنید.</span></div>
    </div>
    <div class="step">
      <div class="num ok-num">۲</div>
      <div><b>یک‌بار جوما را باز کنید</b><br>
      <span class="sub">ببینید صفحهٔ اصلی می‌آید و در منو «اعلان‌ها» هست.</span></div>
    </div>
    <div class="step">
      <div class="num ok-num">۳</div>
      <div><b>بررسی پیش‌پرواز</b><br>
      <span class="sub"><a href="../index.php?p=notify_preflight">باز کردن صفحهٔ پیش‌پرواز</a> — هیچ کارت قرمزی نباید باشد.</span></div>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!$done): ?>
  <div class="card">
    <h2>چه کاری انجام دهم؟</h2>

    <?php if ($status['complete']): ?>
      <p class="sub" style="margin-bottom:14px">همه‌چیز نصب است. برای اطمینان، <b>بررسی</b> را بزنید —
      هیچ چیزی تغییر نمی‌کند و فهرست کامل وضعیت را می‌بینید.</p>
    <?php else: ?>
      <p class="sub" style="margin-bottom:14px">اگر مطمئن نیستید، اول <b>بررسی</b> را بزنید. هیچ چیزی تغییر نمی‌کند.</p>
    <?php endif; ?>
    <?php /* دکمه‌ها همیشه دیده می‌شوند. پیش از این، وقتی نصب کامل بود این دکمه‌ها
             پنهان می‌شدند و کاربر هیچ راهی برای «بررسی» نداشت — فقط متن. */ ?>
    <form method="post" style="margin:0">
      <input type="hidden" name="ntf_token" value="<?php echo h($token); ?>">
      <div class="bar">
        <button class="ghost" type="submit" name="ntf_action" value="check">۱) بررسی کن (بدون تغییر)</button>
        <?php if (!$status['complete']): ?>
        <button class="primary" type="submit" name="ntf_action" value="install"
          onclick="return confirm('فایل‌های جوما ویرایش می‌شوند. قبل از تغییر، خودکار پشتیبان گرفته می‌شود. ادامه؟')">
          ۲) نصب کن
        </button>
        <?php endif; ?>
      </div>
    </form>
    <?php if ($status['complete']): ?>
      <p class="sub" style="margin-top:12px">یا مستقیم بروید به
      <a href="../index.php?p=notify_preflight">صفحهٔ پیش‌پرواز</a>.</p>
    <?php endif; ?>

    <div class="proto">
      <b>قبل از زدن «نصب کن»، این را بدانید:</b><br>
      چهار فایل جوما تغییر می‌کند: <code>index.php</code>،
      <code>includes/bootstrap.php</code>، <code>includes/v2_shell.php</code>،
      <code>pages/settings.php</code>.<br>
      از هر کدام نسخهٔ اصلی در <code>joma-notification-engine/_install-backup/</code> ذخیره می‌شود.
      اگر چیزی خراب شود، همین صفحه خودکار برمی‌گرداند.
    </div>
  </div>
  <?php endif; ?>

  <?php if ($status['has_backup']): ?>
  <div class="card">
    <h2>راه بازگشت</h2>

    <h3 style="margin-top:0">الف) فقط مرحلهٔ PWA را بردار</h3>
    <p class="sub">
      اگر آیکون جغد، بج، کارت نصب، یا <b>دکمهٔ نصب در صفحهٔ اصلی</b> را نمی‌خواهید،
      این دکمه فقط همان‌ها را برمی‌دارد.
      <b>اشتراک‌های Push، پیام‌ها و دیتابیس دست‌نخورده می‌مانند.</b>
    </p>
    <form method="post" style="margin:12px 0 20px">
      <input type="hidden" name="ntf_token" value="<?php echo h($token); ?>">
      <button class="ghost" type="submit" name="ntf_action" value="revert_pwa"
        onclick="return confirm('فقط آیکون‌ها، manifest، کارت نصب و دکمهٔ نصب صفحهٔ اصلی برداشته می‌شوند. اعلان، پیام‌ها و دیتابیس دست نمی‌خورند. بعداً می‌شود دوباره نصب کرد. ادامه؟')">
        برداشتن مرحلهٔ PWA (اعلان سالم می‌ماند)
      </button>
    </form>

    <h3>ب) بازگشت کامل موتور اعلان</h3>
    <p class="sub">اگر خواستید همه‌چیز به حالت قبل برگردد، این دکمه فایل‌های اصلی را برمی‌گرداند.</p>
    <form method="post" style="margin:12px 0 0">
      <input type="hidden" name="ntf_token" value="<?php echo h($token); ?>">
      <button class="danger" type="submit" name="ntf_action" value="undo"
        onclick="return confirm('فایل‌های اصلی برگردانده می‌شوند. ادامه؟')">برگرداندن فایل‌های اصلی</button>
    </form>
    <p class="note">بعد از این، پوشه را rename کنید به <code>joma-notification-engine-OFF</code> تا منو هم به حالت قبل برگردد.</p>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>بعد از نصب، این صفحه را پاک کنید</h2>
    <p class="sub">این صفحه فقط برای نصب است. وقتی کارش تمام شد، از File Manager فایل
    <code>joma-notification-engine/setup.php</code> را حذف کنید. (اگر یادتان برود هم مشکلی
    ایجاد نمی‌کند، چون فقط با حساب مدیر کار می‌کند.)</p>
  </div>

</div>
</body>
</html>
