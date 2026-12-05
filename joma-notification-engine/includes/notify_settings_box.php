<?php
/**
 * JOMA — جعبهٔ تنظیمات اعلان (درون‌گذاری در pages/settings.php)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۸.۱ PATCH-5، §۲۰.۱
 *
 * این فایل با require از داخل pages/settings.php بارگذاری می‌شود.
 * قاعده‌های سخت:
 *   · هیچ متغیری از بیرون را بازنویسی نمی‌کند (همه با پیشوند $_ntf_)
 *   · در خطا هیچ چیزی چاپ نمی‌کند و به بیرون پرتاب نمی‌کند
 *   · اگر موتور بارگذاری نشده باشد، بی‌صدا بیرون می‌رود
 */

if (!function_exists('ntf_prefs_get')) return;

$_ntf_u = function_exists('current_user') ? current_user() : null;
if (!is_array($_ntf_u) || empty($_ntf_u['id'])) return;

$_ntf_uid  = (int) $_ntf_u['id'];
$_ntf_p    = ntf_prefs_get($_ntf_uid);
$_ntf_off  = !ntf_prefs_allows($_ntf_p, 'promo', 'inapp');
?>
<div class="ntf-settings-box" style="margin-top:10px">
  <p class="tiny" style="margin:0 0 8px">
    اعلان خودکار فعال است. هر دسته را می‌توانی جدا خاموش کنی — بدون این‌که چیزی از دست برود.
  </p>

  <div class="btn-row">
    <a class="btn sec sm" href="<?php echo e(joma_url('index.php?p=notify_settings')); ?>">تنظیمات اعلان‌ها</a>
    <a class="btn ghost sm" href="<?php echo e(joma_url('index.php?p=notifications')); ?>">دیدن اعلان‌ها</a>
  </div>

  <?php if ($_ntf_off) { ?>
    <p class="tiny" style="margin-top:8px">پیشنهادهای تبلیغاتی خاموش است.</p>
  <?php } ?>
</div>
<?php
unset($_ntf_u, $_ntf_uid, $_ntf_p, $_ntf_off);
