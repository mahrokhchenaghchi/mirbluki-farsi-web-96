<?php
/**
 * JOMA — موتور اعلان · نقطهٔ بارگذاری
 * =========================================================================
 * این فایل در includes/bootstrap.php با is_file() بارگذاری می‌شود:
 *
 *   $f = __DIR__ . '/../joma-notification-engine/includes/notify_boot.php';
 *   if (is_file($f)) { require_once $f; }
 *
 * بنابراین نبودن کامل پوشه، هیچ اثری روی جوما ندارد (fail-open).
 *
 * همهٔ تعریف‌ها با prefix `ntf_` هستند و در برابر تکرار محافظت شده‌اند.
 */

if (defined('JOMA_NTF_BOOT_LOADED')) return true;
define('JOMA_NTF_BOOT_LOADED', 1);

$__ntf_dir = __DIR__;

/* ---------- ۱) پیکربندی ---------- */
$__ntf_cfg = $__ntf_dir . '/../config/notify_config.php';
if (is_file($__ntf_cfg)) {
    require_once $__ntf_cfg;
} else {
    // بدون پیکربندی، هیچ چیز کار نمی‌کند — ولی چیزی هم نمی‌شکند
    if (!function_exists('ntf_cfg')) {
        function ntf_cfg($key, $default = null) { return $default; }
    }
}

/* ---------- ۲) هسته‌ها — ترتیب مهم است ---------- */
$__ntf_files = array(
    'notify_time.php',        // TZ
    'notify_catalog.php',     // دسته‌ها و انواع
    'notify_prefs.php',       // ترجیحات
    'notify_cleanup.php',     // KV + نگهبان (ntf_admin_log بعداً بازتعریف نمی‌شود)
    'notify_engagement.php',  // سطح + سهمیه + S1
    'notify_policy.php',      // تصمیم
    'notify_core.php',        // emit + admin_log + متن‌ها
    'notify_recheck.php',     // fail-closed
    'notify_worker.php',      // صف
    'notify_rules.php',       // سناریوها
    'notify_query.php',       // خواندن
    'notify_admin.php',       // کنسول مدیر
    'notify_pwa.php',         // کارت نصب روی صفحهٔ اصلی (PWA)
    'notify_sub.php',         // اشتراک من (فاز ۲۹) — فقط خواندن، بدون قفل
);

foreach ($__ntf_files as $__ntf_f) {
    $__ntf_path = $__ntf_dir . '/' . $__ntf_f;
    if (is_file($__ntf_path)) {
        require_once $__ntf_path;
    }
}

/* ---------- ۳) فاز ۲ — Push (در صورت وجود) ---------- */
$__ntf_push = $__ntf_dir . '/notify_push.php';
if (is_file($__ntf_push)) {
    require_once $__ntf_push;
}

/* ---------- ۴) به‌روزرسانی خودکار صفحات ---------- */
/*
 * چرا این‌جاست:
 *   جوما صفحه‌ها را از `pages/` خودش می‌خواند، نه از `joma-notification-engine/pages/`.
 *   بدون این بلوک، هر بار که ZIP تازه را استخراج می‌کنید، نسخهٔ جدید فقط
 *   داخل موتور می‌نشیند و رابط سایت همان نسخهٔ قبلی می‌ماند.
 *
 * این بلوک فقط چهار فایل صفحه را کپی می‌کند، آن هم اگر متفاوت باشند.
 * هیچ خطایی به بیرون نمی‌دهد و اگر مجوز نبود، بی‌صدا رد می‌شود.
 */
if (!function_exists('ntf_deploy_pages')) {
    $__ntf_engine = dirname($__ntf_dir);   // includes/ → ریشهٔ موتور
    $__ntf_lib = $__ntf_engine . '/install/lib_install.php';
    if (is_file($__ntf_lib)) {
        require_once $__ntf_lib;
    }
}
if (function_exists('ntf_deploy_pages')) {
    try {
        $__ntf_deployed = ntf_deploy_pages();
        if (!empty($__ntf_deployed)) {
            @error_log('[JOMA NTF] pages refreshed: ' . implode(', ', $__ntf_deployed));
        }
    } catch (Throwable $__ntf_deploy_e) {
        @error_log('[JOMA NTF] page deploy skipped: ' . $__ntf_deploy_e->getMessage());
    }
    unset($__ntf_deployed, $__ntf_deploy_e);
}
unset($__ntf_lib, $__ntf_engine);

unset($__ntf_dir, $__ntf_cfg, $__ntf_files, $__ntf_f, $__ntf_path, $__ntf_push);
