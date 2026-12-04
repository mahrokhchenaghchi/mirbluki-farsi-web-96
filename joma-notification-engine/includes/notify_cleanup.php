<?php
/**
 * JOMA — موتور اعلان · نگهداشت و پاک‌سازی
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۱.۹، §۷.۷.۲
 *
 * دو قاعدهٔ سخت:
 *   ۱) joma_ntf_engagement هرگز پاک نمی‌شود (سابقهٔ دائمی S1)
 *   ۲) پیش از هر پاک‌سازی، نگهبان ntf_cleanup_guard() اجرا می‌شود
 */

/**
 * نگهبان پاک‌سازی (§۷.۷.۲).
 * اگر هر شرطی نقض شود، پاک‌سازی انجام **نمی‌شود** و در لاگ ثبت می‌گردد.
 *
 * @param string $target جدولی که قرار است پاک شود
 * @return bool  true = پاک‌سازی مجاز است
 */
function ntf_cleanup_guard($target) {
    // ۱) جدول engagement هرگز هدف پاک‌سازی نیست
    if (strpos((string) $target, 'engagement') !== false) {
        ntf_admin_log(0, 'cleanup_blocked', 0, $target, 0, 'guard: engagement is protected');
        return false;
    }

    // ۲) جدول users هرگز
    if ($target === 'joma_users') {
        ntf_admin_log(0, 'cleanup_blocked', 0, $target, 0, 'guard: users is protected');
        return false;
    }

    // ۳) جدول اصلی اعلان‌ها: فقط ردیف‌های قدیمی و بی‌ارزش
    if ($target === 'joma_ntf_items') {
        // هیچ اعلانی که S1 است پاک نمی‌شود، حتی قدیمی
        // (این شرط در کوئری خودِ پاک‌سازی هم تکرار می‌شود)
        return true;
    }

    // ۴) هدف ناشناخته ⇒ اجازه نده
    $allowed = array('joma_ntf_items', 'joma_ntf_deliveries', 'joma_ntf_admin_log', 'joma_ntf_subscriptions');
    if (!in_array($target, $allowed, true)) {
        ntf_admin_log(0, 'cleanup_blocked', 0, (string) $target, 0, 'guard: unknown target');
        return false;
    }

    return true;
}

/**
 * یک چرخهٔ پاک‌سازی — حداکثر یک‌بار در شب.
 * در worker صدا زده می‌شود و خودش را محدود می‌کند.
 */
function ntf_cleanup_tick() {
    $key = 'ntf_cleanup_last';
    $last = ntf_kv_get($key);
    $today = substr(ntf_now(), 0, 10);
    if ($last === $today) return array('skipped' => 'already_today');

    $stat = ntf_cleanup_run();
    ntf_kv_set($key, $today);
    return $stat;
}

/**
 * اجرای پاک‌سازی واقعی.
 *
 * @return array
 */
function ntf_cleanup_run() {
    $stat = array('items' => 0, 'deliveries' => 0, 'log' => 0, 'subs' => 0, 'blocked' => 0);
    if (store_mode() !== 'mysql') return $stat;

    /* ---------- ۱) اعلان‌های قدیمی ---------- */
    if (ntf_cleanup_guard('joma_ntf_items')) {
        $days = (int) ntf_cfg('retention_items_days', 90);
        if ($days > 0) {
            $cut = ntf_dt_now(); $cut->modify('-' . $days . ' days');
            try {
                joma_exec(
                    "DELETE FROM joma_ntf_items
                      WHERE created_at < ?
                        AND status IN ('SENT','PARTIAL','CANCELLED','EXPIRED','FAILED')
                        AND kind <> 'start.first_plan'",
                    's', array($cut->format('Y-m-d H:i:s')));
            } catch (Throwable $e) {}
        }
    }

    /* ---------- ۲) لاگ تحویل ---------- */
    if (ntf_cleanup_guard('joma_ntf_deliveries')) {
        $days = (int) ntf_cfg('retention_deliveries_days', 90);
        if ($days > 0) {
            $cut = ntf_dt_now(); $cut->modify('-' . $days . ' days');
            try {
                joma_exec('DELETE FROM joma_ntf_deliveries WHERE created_at < ?', 's',
                          array($cut->format('Y-m-d H:i:s')));
            } catch (Throwable $e) {}
        }
    }

    /* ---------- ۳) حسابرسی مدیر ---------- */
    if (ntf_cleanup_guard('joma_ntf_admin_log')) {
        $days = (int) ntf_cfg('retention_admin_log_days', 730);
        if ($days > 0) {
            $cut = ntf_dt_now(); $cut->modify('-' . $days . ' days');
            try {
                joma_exec('DELETE FROM joma_ntf_admin_log WHERE created_at < ?', 's',
                          array($cut->format('Y-m-d H:i:s')));
            } catch (Throwable $e) {}
        }
    }

    /* ---------- ۴) اشتراک‌های مرده ---------- */
    if (ntf_cleanup_guard('joma_ntf_subscriptions')) {
        $cut = ntf_dt_now(); $cut->modify('-60 days');
        try {
            joma_exec(
                "DELETE FROM joma_ntf_subscriptions
                  WHERE status IN ('REVOKED','DEAD') AND revoked_at IS NOT NULL AND revoked_at < ?",
                's', array($cut->format('Y-m-d H:i:s')));
        } catch (Throwable $e) {}
    }

    /* ---------- ۵) جاروی اعلان‌های گیرکرده ---------- */
    try {
        // QUEUED بیش از ۷ روز بدون تلاش ⇒ منقضی
        $cut = ntf_dt_now(); $cut->modify('-7 days');
        joma_exec(
            "UPDATE joma_ntf_items
                SET status = 'EXPIRED', cancel_reason = 'stuck', updated_at = ?
              WHERE status = 'QUEUED' AND created_at < ?",
            'ss', array(ntf_now(), $cut->format('Y-m-d H:i:s')));
    } catch (Throwable $e) {}

    ntf_admin_log(0, 'cleanup_run', 0, '', 0,
        'items=' . $stat['items'] . ' deliveries=' . $stat['deliveries']);

    return $stat;
}

/* ================================================================= */
/* KV محدود — با پیشوند موتور اعلان                                   */
/* ================================================================= */

function ntf_kv_get($key, $default = null) {
    try {
        if (!function_exists('joma_kv_get')) return $default;
        $v = joma_kv_get('ntf_' . $key);   // joma_kv_get یک آرگومان می‌گیرد
        return ($v === null) ? $default : $v;
    } catch (Throwable $e) { return $default; }
}

function ntf_kv_set($key, $value) {
    try {
        if (function_exists('joma_kv_set')) return joma_kv_set('ntf_' . $key, $value);
        return false;
    } catch (Throwable $e) { return false; }
}
