<?php
/**
 * جوما — جعبهٔ «پیامک اطلاع‌رسانی» در صفحهٔ تنظیمات کاربر
 * ------------------------------------------------------------------
 * این فایل فقط از داخل pages/settings.php خوانده می‌شود (توسط وصله‌ای که
 * ابزار tools/sms-settings-patch.php اضافه می‌کند).
 * اگر مستقیم از مرورگر باز شود، هیچ کاری نمی‌کند.
 *
 * چرا داخل خود صفحه: تا هیچ تغییری در منطق ذخیرهٔ تنظیمات موجود لازم نباشد.
 * ذخیره‌سازی انتخاب کاربر در جدول موجود joma_settings انجام می‌شود
 * (کلید sms_optout_<user_id>) — بدون هیچ جدول یا ستون تازه.
 */

$__sms_box_ok = function_exists('current_user');

if ($__sms_box_ok) {

    // اگر سرویس هنوز بارگذاری نشده، همین‌جا یک‌بار بارگذاری می‌شود (fail-safe)
    $__sms_inc = dirname(__FILE__) . '/sms.php';
    if (!function_exists('joma_sms_config') && is_file($__sms_inc)) {
        require_once $__sms_inc;
    }
    unset($__sms_inc);

    if (!function_exists('joma_sms_config')
        || !function_exists('joma_sms_is_opted_out')
        || !function_exists('joma_sms_set_optout')
        || !joma_sms_installed()) {
        $__sms_box_ok = false;
    }
}

if ($__sms_box_ok) {

    $__sms_user = current_user();
    if (!$__sms_user) {
        $__sms_box_ok = false;
    } else {
        $__sms_uid = (int) $__sms_user['id'];
        $__sms_saved = false;

        // ذخیره: فقط اگر فرم همین صفحه با فیلد نشانگر ارسال شده باشد
        // (تا «ذخیره‌های قدیمی» یا ارسال بدون فیلد، تنظیم کاربر را عوض نکند)
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST'
            && isset($_POST['sms_notify_present']) && (string) $_POST['sms_notify_present'] === '1') {
            $__sms_on = !empty($_POST['sms_notify']);
            if (function_exists('joma_sms_set_optout')) {
                joma_sms_set_optout($__sms_uid, !$__sms_on);
                $__sms_saved = true;
            }
        }

        $__sms_opted_out = joma_sms_is_opted_out($__sms_uid);
        $__sms_cfg = joma_sms_config();
        $__sms_active_service = !empty($__sms_cfg['enabled']);

        ?>
        <h2 style="margin-top:14px">پیامک اطلاع‌رسانی</h2>
        <label class="row" style="gap:8px;font-weight:700;color:var(--ink-2);margin-top:6px">
          <input type="hidden" name="sms_notify_present" value="1">
          <input type="checkbox" name="sms_notify" value="1" style="width:auto" <?php echo $__sms_opted_out ? '' : 'checked'; ?>>
          وقتی پیام تازه دارم، پیامک بگیرم
        </label>
        <p class="tiny">
          اگر مشاورت در جوما به تو پیام بدهد، یک پیامک کوتاه می‌گیری که «در جوما پیام تازه داری».
          متن پیام و هیچ اطلاعات درمانی داخل پیامک نمی‌آید.
          اگر این گزینه را خاموش کنی، هیچ پیامکی برایت فرستاده نمی‌شود.
          <?php if (!$__sms_active_service) { ?>
            <br><b>توجه:</b> سرویس پیامک هنوز از طرف مدیریت فعال نشده است؛ انتخاب تو ذخیره می‌شود و از لحظهٔ فعال‌شدن اثر دارد.
          <?php } ?>
        </p>
        <?php if ($__sms_saved) { ?>
          <p class="ok">انتخاب پیامک ذخیره شد.</p>
        <?php } ?>
        <?php
    }
}

unset($__sms_box_ok, $__sms_user, $__sms_uid, $__sms_saved, $__sms_opted_out, $__sms_cfg, $__sms_active_service);
