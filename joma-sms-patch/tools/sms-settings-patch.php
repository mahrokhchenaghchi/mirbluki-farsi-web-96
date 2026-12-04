<?php
/**
 * جوما — ابزار یک‌کلیکی افزودن گزینهٔ «پیامک اطلاع‌رسانی» به صفحهٔ تنظیمات
 * ------------------------------------------------------------------
 * چه کار می‌کند؟
 *   فقط «یک خط» به فایل pages/settings.php اضافه می‌کند تا جعبهٔ تنظیمات پیامک
 *   از فایل includes/sms_settings_box.php داخل فرم تنظیمات نمایش داده شود.
 *   هیچ خط دیگری از برنامه تغییر نمی‌کند.
 *
 * ایمنی:
 *   • فقط مدیر می‌تواند بازش کند (ورود + مجوز ADMIN_ACCESS).
 *   • قبل از هر تغییر، پشتیبان با تاریخ می‌سازد: settings.php.bak-YYYYMMDD-HHMMSS
 *   • کد جدید قبل از نوشتن «اعتبارسنجی نحوی» می‌شود (token_get_all).
 *   • اگر بررسی بعد از نوشتن شکست بخورد، خودکار از پشتیبان برمی‌گرداند.
 *   • دکمهٔ «بازگردانی» هر زمان کار می‌کند.
 *
 * بعد از انجام کار، این فایل را می‌توانید نگه دارید یا پاک کنید.
 */

require dirname(__DIR__) . '/includes/bootstrap.php';
require_login();
require_perm('ADMIN_ACCESS');

$__settings_path = dirname(__DIR__) . '/pages/settings.php';
$__anchor = '<p class="tiny">اعلان خودکار فعلاً فعال نیست؛ این گزینه فقط انتخاب تو را نگه می‌دارد.</p>';
$__snippet = "<?php if (is_file(__DIR__ . '/../includes/sms_settings_box.php')) require __DIR__ . '/../includes/sms_settings_box.php'; ?>";
$__marker = 'sms_settings_box.php';
$__msg_ok = '';
$__msg_err = '';

/* ---------- اعتبارسنجی نحوی ---------- */
function joma_patch_syntax_ok($code) {
    if (!function_exists('token_get_all')) return true; // اگر نبود، بررسی ممکن نیست
    try {
        token_get_all($code, TOKEN_PARSE);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/* ---------- وضعیت ---------- */
function joma_patch_state($path, $marker) {
    if (!is_file($path)) return 'missing';
    $src = @file_get_contents($path);
    if ($src === false) return 'unreadable';
    return (strpos($src, $marker) !== false) ? 'patched' : 'clean';
}

function joma_patch_backups($path) {
    $list = glob($path . '.bak-*');
    if (!$list) return array();
    rsort($list);
    return $list;
}

$__action = isset($_POST['joma_patch_action']) ? (string) $_POST['joma_patch_action'] : '';

if ($__action !== '') {
    csrf_check();
}

/* ---------- اعمال وصله ---------- */
if ($__action === 'apply') {
    $__state = joma_patch_state($__settings_path, $__marker);
    if ($__state === 'missing') {
        $__msg_err = 'فایل pages/settings.php پیدا نشد.';
    } elseif ($__state === 'unreadable') {
        $__msg_err = 'فایل settings.php قابل خواندن نیست (دسترسی فایل را بررسی کنید).';
    } elseif ($__state === 'patched') {
        $__msg_ok = 'این وصله از قبل اعمال شده است؛ کاری لازم نیست.';
    } elseif (!is_file(dirname(__DIR__) . '/includes/sms_settings_box.php')) {
        $__msg_err = 'فایل includes/sms_settings_box.php موجود نیست. اول فایل‌های بسته را آپلود کنید.';
    } else {
        $__src = @file_get_contents($__settings_path);
        if ($__src === false) {
            $__msg_err = 'خواندن settings.php ناموفق بود.';
        } else {
            $__count = substr_count($__src, $__anchor);
            if ($__count !== 1) {
                $__msg_err = 'نقطهٔ اتصال در settings.php پیدا نشد یا تکراری است (' . $__count . ' بار). برای احتیاط، هیچ تغییری انجام نشد.';
            } else {
                $__pos = strpos($__src, $__anchor);
                $__after = $__pos + strlen($__anchor);
                $__new = substr($__src, 0, $__after) . "\n" . $__snippet . substr($__src, $__after);

                if (!joma_patch_syntax_ok($__new)) {
                    $__msg_err = 'کد ساخته‌شده از نظر نحوی معتبر نبود؛ هیچ تغییری ذخیره نشد.';
                } else {
                    $__stamp = date('Ymd-His');
                    $__backup = $__settings_path . '.bak-' . $__stamp;
                    $__backup_ok = @copy($__settings_path, $__backup);
                    if (!$__backup_ok) {
                        $__msg_err = 'ساخت پشتیبان ناموفق بود (دسترسی نوشتن در پوشهٔ pages). هیچ تغییری انجام نشد.';
                    } else {
                        $__tmp = $__settings_path . '.tmp-' . $__stamp;
                        $__w = @file_put_contents($__tmp, $__new, LOCK_EX);
                        if ($__w === false) {
                            $__msg_err = 'نوشتن فایل موقت ناموفق بود. هیچ تغییری انجام نشد.';
                        } else {
                            $__perms = @fileperms($__settings_path);
                            if ($__perms !== false) @chmod($__tmp, $__perms & 0777);
                            if (!@rename($__tmp, $__settings_path)) {
                                @unlink($__tmp);
                                $__msg_err = 'جایگزینی فایل ناموفق بود؛ فایل اصلی دست‌نخورده است.';
                            } else {
                                // بررسی نهایی
                                $__check = @file_get_contents($__settings_path);
                                if ($__check === false || strpos($__check, $__marker) === false || !joma_patch_syntax_ok($__check)) {
                                    @copy($__backup, $__settings_path);
                                    $__msg_err = 'بررسی نهایی ناموفق بود؛ فایل به‌طور خودکار از پشتیبان بازگردانده شد.';
                                } else {
                                    $__msg_ok = 'انجام شد. پشتیبان: ' . basename($__backup);
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

/* ---------- بازگردانی ---------- */
if ($__action === 'restore') {
    $__list = joma_patch_backups($__settings_path);
    if (!$__list) {
        $__msg_err = 'پشتیبانی برای بازگردانی پیدا نشد.';
    } else {
        $__src_backup = $__list[0];
        $__content = @file_get_contents($__src_backup);
        if ($__content === false) {
            $__msg_err = 'خواندن پشتیبان ناموفق بود.';
        } elseif (!joma_patch_syntax_ok($__content)) {
            $__msg_err = 'پشتیبان از نظر نحوی معتبر نیست؛ برای احتیاط بازگردانی انجام نشد.';
        } else {
            $__stamp = date('Ymd-His');
            if (@copy($__settings_path, $__settings_path . '.before-restore-' . $__stamp)
                && @copy($__src_backup, $__settings_path)) {
                $__msg_ok = 'فایل از پشتیبان بازگردانده شد: ' . basename($__src_backup);
            } else {
                $__msg_err = 'بازگردانی ناموفق بود. با File Manager فایل پشتیبان را دستی جایگزین کنید.';
            }
        }
    }
}

$__state = joma_patch_state($__settings_path, $__marker);
$__backups = joma_patch_backups($__settings_path);

joma_header('افزودن گزینهٔ پیامک به تنظیمات', array(
    array('label' => 'کنسول مدیر', 'href' => joma_url('index.php?p=admin_console')),
    array('label' => 'ابزار پیامک'),
));
?>
<?php joma_v2_pagehead('ابزار پیامک', 'افزودن گزینهٔ پیامک به تنظیمات', 'یک تغییر کوچک و قابل برگشت در صفحهٔ تنظیمات کاربر.'); ?>

<section class="card">
  <div class="k">وضعیت فعلی</div>
  <p class="lede" style="margin-top:8px">
    <?php if ($__state === 'patched') { ?>
      ✅ گزینهٔ «پیامک اطلاع‌رسانی» به صفحهٔ تنظیمات اضافه شده است.
    <?php } elseif ($__state === 'clean') { ?>
      ⬜ هنوز اضافه نشده است. با دکمهٔ پایین اضافه می‌شود.
    <?php } elseif ($__state === 'missing') { ?>
      ❌ فایل <b>pages/settings.php</b> پیدا نشد. مسیر نصب جوما را بررسی کنید.
    <?php } else { ?>
      ❌ فایل settings.php قابل خواندن نیست.
    <?php } ?>
  </p>

  <?php if ($__msg_ok !== '') { ?><p class="ok"><?php echo e($__msg_ok); ?></p><?php } ?>
  <?php if ($__msg_err !== '') { ?><p class="bad"><?php echo e($__msg_err); ?></p><?php } ?>

  <?php if ($__state === 'clean') { ?>
    <form method="post" style="margin-top:10px">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="joma_patch_action" value="apply">
      <p class="tiny">قبل از تغییر، یک پشتیبان با تاریخ ساخته می‌شود. تغییر فقط یک خط است.</p>
      <button class="btn" type="submit">افزودن گزینهٔ پیامک به تنظیمات</button>
    </form>
  <?php } ?>
</section>

<section class="card">
  <div class="k">پشتیبان‌ها</div>
  <?php if (!$__backups) { ?>
    <p class="lede" style="margin-top:8px">هنوز پشتیبانی ساخته نشده است.</p>
  <?php } else { ?>
    <p class="lede" style="margin-top:8px">آخرین پشتیبان: <b dir="ltr"><?php echo e(basename($__backups[0])); ?></b></p>
    <form method="post" onsubmit="return confirm('فایل تنظیمات به آخرین پشتیبان برگردد؟');">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="joma_patch_action" value="restore">
      <button class="btn sec" type="submit">بازگردانی به آخرین پشتیبان</button>
    </form>
    <p class="tiny">قبل از بازگردانی هم یک نسخهٔ امن (.before-restore) نگه داشته می‌شود.</p>
  <?php } ?>
</section>

<section class="card">
  <div class="k">راهنما</div>
  <ol class="lede" style="margin-top:8px;line-height:2.1">
    <li>این ابزار را فقط یک‌بار اجرا کنید.</li>
    <li>بعد از آن، صفحهٔ «تنظیمات» هر کاربر یک گزینهٔ تازه دارد: «وقتی پیام تازه دارم، پیامک بگیرم» (پیش‌فرض: روشن).</li>
    <li>بررسی: <a href="<?php echo e(joma_url('index.php?p=settings')); ?>">رفتن به صفحهٔ تنظیمات</a></li>
    <li>برای آزمایش ارسال پیامک: <a href="<?php echo e(joma_url('tools/sms-test.php')); ?>">ابزار آزمایش پیامک</a></li>
  </ol>
</section>

<?php joma_footer(); ?>
