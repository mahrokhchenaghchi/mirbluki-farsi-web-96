<?php
/**
 * JOMA — ساخت کلیدهای VAPID (یک‌بار برای همیشه)
 * =========================================================================
 * آدرس: index.php?p=setup_push   — یا مستقیم: joma-notification-engine/setup-push.php
 *
 * چرا این صفحه لازم است؟
 *   Web Push بدون یک جفت کلید VAPID کار نمی‌کند. ساخت این کلیدها با
 *   دستور خط فرمان ممکن نیست (هاست اشتراکی، بدون SSH). این صفحه همان کار
 *   را با یک دکمه انجام می‌دهد.
 *
 * ⚠️ قواعد امنیتی:
 *   · فقط مدیر سایت.
 *   · کلید خصوصی **هرگز** در صفحه نمایش داده نمی‌شود — نه کامل، نه بخشی.
 *   · کلیدها فقط در config/notify_secrets.php نوشته می‌شوند که
 *     config/.htaccess آن را از دسترس وب می‌بندد.
 *   · اگر کلید از قبل هست، دوباره ساخته نمی‌شود (ساختن دوباره = مرگ
 *     همهٔ اشتراک‌های موجود).
 */

/*
 * این فایل در دو جا اجرا می‌شود:
 *   · ریشهٔ جوما           → joma/setup-push.php         (مسیر عادی)
 *   · داخل موتور          → joma/joma-notification-engine/setup-push.php
 * پس مسیر bootstrap از محل خود فایل حساب نمی‌شود؛ ریشه را با
 * بالا رفتن تا پیدا‌شدن index.php کشف می‌کنیم.
 */
if (!defined('NTF_SETUP_ROOT')) {
    $__r = __DIR__;
    for ($__i = 0; $__i < 5; $__i++) {
        if (is_file($__r . '/includes/bootstrap.php') && is_file($__r . '/index.php')) break;
        $__r = dirname($__r);
    }
    define('NTF_SETUP_ROOT', $__r);
    unset($__r, $__i);
}

require_once NTF_SETUP_ROOT . '/includes/bootstrap.php';

if (!function_exists('ntf_vapid')) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><div style="font-family:Tahoma,sans-serif;direction:rtl;padding:40px">'
       . '<h2>موتور اعلان نصب نیست</h2><p>اول بسته را نصب کنید.</p></div>';
    exit;
}

$u = function_exists('current_user') ? current_user() : null;
$isAdmin = false;
if ($u) {
    // همان معیاری که پنل مدیر اعلان استفاده می‌کند
    try {
        if (function_exists('has_perm') && has_perm('ADMIN_ACCESS')) $isAdmin = true;
    } catch (Throwable $e) {}
    if (!$isAdmin && isset($u['role_key']) && $u['role_key'] === 'admin') $isAdmin = true;
    if (!$isAdmin) {
        $role = isset($u['role']) ? (string) $u['role'] : '';
        if ($role === 'admin' || !empty($u['is_admin'])) $isAdmin = true;
    }
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

if (!$isAdmin) {
    http_response_code(403);
    echo '<!doctype html><meta charset="utf-8"><div style="font-family:Tahoma,sans-serif;direction:rtl;padding:40px">'
       . '<h2>دسترسی ندارید</h2><p>این صفحه فقط برای مدیر سایت است.</p>'
       . '<p><a href="' . htmlspecialchars(joma_url('index.php?p=home'), ENT_QUOTES, 'UTF-8') . '">بازگشت</a></p></div>';
    exit;
}

$secretsPath = NTF_SETUP_ROOT . '/joma-notification-engine/config/notify_secrets.php';
$msg = '';
$err = '';
$publicKey = '';

/* ---------- وضعیت فعلی ---------- */
$existing = ntf_vapid();
if ($existing !== false) {
    $publicKey = (string) $existing['public'];
}

/* ---------- ساخت کلید ---------- */
if (isset($_POST['action']) && $_POST['action'] === 'generate') {

    $csrfOk = true;
    if (function_exists('csrf_verify')) {
        $csrfOk = (bool) csrf_verify(isset($_POST['csrf']) ? $_POST['csrf'] : '');
    } elseif (function_exists('csrf_check')) {
        // csrf_check در صورت نامعتبر بودن، خودش صفحه را می‌بندد
        csrf_check();
    }
    if (!$csrfOk) {
        $err = 'درخواست معتبر نبود. صفحه را نوسازی کنید.';
    } elseif ($existing !== false) {
        // ساختن دوباره، همهٔ اشتراک‌های موجود را می‌کُشد
        $err = 'کلید از قبل وجود دارد و دوباره ساخته نشد. (ساختن دوباره همهٔ اشتراک‌های فعلی را باطل می‌کند.)';
    } elseif (!function_exists('openssl_pkey_derive') || !in_array('aes-128-gcm', openssl_get_cipher_methods())) {
        $err = 'افزونهٔ openssl روی این هاست کامل نیست. با میزبان خود تماس بگیرید.';
    } else {
        $kp = ntf_push_generate_vapid_keys();
        if ($kp === false) {
            $err = 'ساخت کلید ناموفق بود. اگر openssl خطا می‌دهد، در صفحهٔ «بررسی پیش‌پرواز» جزئیات را ببینید.';
        } elseif (!is_dir(dirname($secretsPath)) || !is_writable(dirname($secretsPath))) {
            $err = 'پوشهٔ config/ اجازهٔ نوشتن ندارد. مجوز پوشه را ۷۵۵ کنید.';
        } else {
            $php = "<?php\n"
                 . "/**\n"
                 . " * JOMA — کلیدهای VAPID\n"
                 . " * ⚠️ این فایل محرمانه است. هرگز در مخزن، ZIP یا پیام قرار نگیرد.\n"
                 . " * ساخته‌شده در: " . date('Y-m-d H:i:s') . "\n"
                 . " *\n"
                 . " * تغییر این کلیدها = باطل‌شدن همهٔ اشتراک‌های Push.\n"
                 . " */\n"
                 // لایهٔ دوم محافظت: اگر .htaccess نادیده گرفته شود (nginx)
                 // و کسی فایل را با آدرس مستقیم باز کند، فقط متن خالی می‌بیند.
                 . "if (!defined('JOMA_NTF_CONFIG_LOADED') && !defined('NTF_SETUP_ROOT')\n"
                 . "    && PHP_SAPI !== 'cli' && !function_exists('ntf_vapid')) {\n"
                 . "    http_response_code(404);\n"
                 . "    exit;\n"
                 . "}\n"
                 . "return array(\n"
                 . "    'vapid_public'  => " . var_export($kp['public'], true) . ",\n"
                 . "    'vapid_private' => " . var_export($kp['private'], true) . ",\n"
                 . "    'vapid_subject' => 'mailto:" . str_replace("'", '', $kp['subject']) . "',\n"
                 . ");\n";

            if (@file_put_contents($secretsPath, $php) === false) {
                $err = 'نوشتن فایل کلید ناموفق بود.';
            } else {
                @chmod($secretsPath, 0640);
                $GLOBALS['__ntf_vapid_cache'] = null;
                $existing = ntf_vapid();
                $publicKey = $existing !== false ? (string) $existing['public'] : '';
                $msg = 'کلید ساخته شد. اعلان Push حالا آمادهٔ استفاده است.';
            }
        }
    }
}

/* ---------- بررسی آمادگی ---------- */
$checks = array();
$checks[] = array('openssl با منحنی EC', function_exists('openssl_pkey_get_private'), 'بدون این، کلید خوانده نمی‌شود.');
$checks[] = array('ECDH (openssl_pkey_derive)', function_exists('openssl_pkey_derive'), 'لازم برای رمزنگاری پیام.');
$checks[] = array('aes-128-gcm', in_array('aes-128-gcm', openssl_get_cipher_methods()), 'لازم برای رمزنگاری پیام.');
$checks[] = array('curl', function_exists('curl_init'), 'لازم برای ارسال به سرویس Push.');
$checks[] = array('HTTPS', (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strpos($_SERVER['HTTP_X_FORWARDED_PROTO'], 'https') !== false),
    'Web Push فقط روی HTTPS کار می‌کند.');
$checks[] = array('فایل کلید', $existing !== false, 'این صفحه می‌سازدش.');
$checks[] = array('پوشهٔ config قابل نوشتن', is_writable(dirname($secretsPath)), 'لازم برای ذخیرهٔ کلید.');

?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ساخت کلید اعلان — جوما</title>
<style>
  body{font-family:Tahoma,Vazirmatn,sans-serif;background:#FDFEFB;color:#1f2937;
       margin:0;padding:24px;line-height:2}
  .wrap{max-width:760px;margin:0 auto}
  .card{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:20px;margin-bottom:16px}
  h1{font-size:20px;margin:0 0 6px}
  h2{font-size:15px;margin:0 0 12px;color:#374151}
  .tiny{font-size:12.5px;color:#6b7280}
  .row{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-bottom:1px dashed #eee}
  .ok{color:#067647;font-weight:bold}
  .bad{color:#b42318;font-weight:bold}
  .msg{background:#ecfdf3;border:1px solid #abefc6;color:#067647;padding:12px;border-radius:10px;margin-bottom:14px}
  .err{background:#fef3f2;border:1px solid #fecdca;color:#b42318;padding:12px;border-radius:10px;margin-bottom:14px}
  .btn{background:#0f766e;color:#fff;border:0;border-radius:10px;padding:12px 20px;
       font-family:inherit;font-size:14px;cursor:pointer}
  .btn:disabled{background:#9ca3af;cursor:not-allowed}
  code{background:#f3f4f6;padding:2px 6px;border-radius:5px;font-size:12px;
       direction:ltr;display:inline-block;word-break:break-all}
  ol{padding-inline-start:20px}
</style>
</head>
<body>
<div class="wrap">

  <div class="card">
    <h1>ساخت کلید اعلان بیرونی (Push)</h1>
    <p class="tiny" style="margin:0">
      این کار فقط یک بار لازم است. بعد از آن، کاربران می‌توانند از صفحهٔ تنظیمات،
      اعلان روی گوشی و کامپیوترشان را روشن کنند.
    </p>
  </div>

  <?php if ($msg !== '') { ?><div class="msg"><?php echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'); ?></div><?php } ?>
  <?php if ($err !== '') { ?><div class="err"><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></div><?php } ?>

  <div class="card">
    <h2>وضعیت پیش‌نیازها</h2>
    <?php foreach ($checks as $c) { ?>
      <div class="row">
        <span><?php echo htmlspecialchars($c[0], ENT_QUOTES, 'UTF-8'); ?></span>
        <span class="<?php echo $c[1] ? 'ok' : 'bad'; ?>">
          <?php echo $c[1] ? '✓ آماده' : '✗ نیست'; ?>
        </span>
      </div>
      <?php if (!$c[1]) { ?>
        <div class="tiny" style="margin-bottom:6px"><?php echo htmlspecialchars($c[2], ENT_QUOTES, 'UTF-8'); ?></div>
      <?php } ?>
    <?php } ?>
  </div>

  <div class="card">
    <h2><?php echo $existing !== false ? 'کلید ساخته شده است' : 'ساخت کلید'; ?></h2>

    <?php if ($existing !== false) { ?>
      <p class="tiny">کلید عمومی (این را می‌توان عمومی کرد — به مرورگر فرستاده می‌شود):</p>
      <code><?php echo htmlspecialchars($publicKey, ENT_QUOTES, 'UTF-8'); ?></code>
      <p class="tiny" style="margin-top:14px">
        کلید خصوصی در <code>config/notify_secrets.php</code> است و هرگز نمایش داده نمی‌شود.
        آن فایل را دانلود نکنید و در هیچ پیام یا مخزنی نگذارید.
      </p>
    <?php } else { ?>
      <p class="tiny">
        با زدن دکمه، یک جفت کلید ساخته می‌شود و در
        <code>joma-notification-engine/config/notify_secrets.php</code>
        ذخیره می‌شود. کلید خصوصی جایی نمایش داده نمی‌شود.
      </p>
      <form method="post" style="margin-top:14px">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="generate">
        <button class="btn" type="submit">ساخت کلید اعلان</button>
      </form>
    <?php } ?>
  </div>

  <?php if ($existing !== false) { ?>
  <div class="card">
    <h2>قدم بعدی</h2>
    <ol class="tiny">
      <li>به <b>تنظیمات اعلان‌ها</b> برو و «فعال‌کردن اعلان» را بزن.</li>
      <li>مجوز مرورگر را قبول کن.</li>
      <li>از پنل مدیر برای همان کاربر یک پیام آزمایشی بفرست.</li>
      <li>جوما را ببند و منتظر بمان — اعلان باید روی صفحه بیاید.</li>
    </ol>
    <p class="tiny" style="margin-top:10px">
      اگر اعلان نیامد: صفحهٔ <code>index.php?p=notify_preflight</code> را ببین،
      و مطمئن شو cron هر ۵ دقیقه اجرا می‌شود.
    </p>
  </div>
  <?php } ?>

</div>
</body>
</html>
