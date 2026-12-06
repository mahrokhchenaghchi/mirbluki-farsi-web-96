<?php
/**
 * JOMA — موتور اعلان · بازبینی وضعیت پیش از ارسال (fail-closed)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۰.۲.۱
 *
 * قاعدهٔ سخت: «بدون تأیید، ارسال نکن.»
 *
 * برای انواع S1، S2، S3، S3b، R7، R6 — که وضعیت را می‌سنجند:
 *
 *   true    ⇒ ارسال
 *   false   ⇒ لغو با دلیل «state_changed»
 *   خطا     ⇒ DEFERRED / «recheck_error» با تلاش ۳ باره در ۱۵/۶۰/۱۸۰ دقیقه
 *   نبود توابع لازم ⇒ لغو با «no_recheck» — **هرگز پیش‌فرض «ارسال»**
 *
 * §۱۰.۲.۱.۵: اگر تابع بازبینی تعریف نشده باشد، ارسال انجام نمی‌شود.
 */

/**
 * بازبینی یک اعلان. بدون عارضهٔ جانبی.
 *
 * @param array $item ردیف joma_ntf_items
 * @return array ['ok'=>true|false|null,'reason'=>'','retry'=>bool]
 *   ok=null یعنی «خطا/نامعلوم» ⇒ defer
 */
function ntf_recheck($item) {
    $kind    = isset($item['kind']) ? (string) $item['kind'] : '';
    $user_id = isset($item['user_id']) ? (int) $item['user_id'] : 0;
    $sid     = isset($item['source_id']) ? (int) $item['source_id'] : 0;

    // انواعی که بازبینی لازم ندارند
    if (!ntf_kind_needs_recheck($kind)) {
        return array('ok' => true, 'reason' => 'no_recheck_needed', 'retry' => false);
    }

    try {
        switch ($kind) {

            /* ---- S1 ---- */
            case 'start.first_plan':
                // اگر برنامه ساخته، دیگر لازم نیست
                $has = ntf_user_has_plan($user_id);
                if ($has === null) return array('ok' => null, 'reason' => 'recheck_error', 'retry' => true);
                if ($has) return array('ok' => false, 'reason' => 'state_changed', 'retry' => false);
                // سابقهٔ دائمی: اگر در این فاصله ارسال شده باشد، لغو
                if (!ntf_s1_allowed($user_id)) {
                    return array('ok' => false, 'reason' => 'state_changed', 'retry' => false);
                }
                return array('ok' => true, 'reason' => '', 'retry' => false);

            /* ---- S2 ---- */
            case 'reminder.today_log':
                $reg = ntf_user_registered_today_safe($user_id);
                if ($reg === null) return array('ok' => null, 'reason' => 'recheck_error', 'retry' => true);
                if ($reg) return array('ok' => false, 'reason' => 'state_changed', 'retry' => false);
                // برنامهٔ RUNNING هنوز هست؟
                $run = ntf_user_plan_running($user_id);
                if ($run === null) return array('ok' => null, 'reason' => 'recheck_error', 'retry' => true);
                if (!$run) return array('ok' => false, 'reason' => 'state_changed', 'retry' => false);
                return array('ok' => true, 'reason' => '', 'retry' => false);

            /* ---- S3 / S3b ---- */
            case 'encourage.streak_break':
            case 'encourage.streak_break_2':
                $last = ntf_last_registration_date_safe($user_id);
                if ($last === 'ERROR') return array('ok' => null, 'reason' => 'recheck_error', 'retry' => true);
                $today = ntf_jalali_today();
                if ($last) {
                    $gap = ntf_jalali_days_between($last, $today);
                    if ($gap !== null && $gap < 3) {
                        return array('ok' => false, 'reason' => 'state_changed', 'retry' => false);
                    }
                }
                // سطح ۳ سکوت
                if (ntf_eng_level($user_id) >= 3) {
                    return array('ok' => false, 'reason' => 'degraded_silent', 'retry' => false);
                }
                return array('ok' => true, 'reason' => '', 'retry' => false);

            /* ---- R7 پیام همراه ---- */
            case 'message.companion':
                /*
                 * دو منبع دارد:
                 *   ۱) قاعدهٔ خودکار R7 — با source_id از hammasir_messages.
                 *      باید بررسی شود که پیام هنوز خوانده نشده. اگر شده،
                 *      اعلانش بی‌معنی است.
                 *   ۲) پیام دستی مدیر از پنل — هیچ ردیف پیامی پشتش نیست،
                 *      پس source_id صفر است. این پیام محتوایش را در همان
                 *      ردیف اعلان دارد و ممکن نیست «بی‌معنی» شود.
                 *
                 * باگ پیشین: حالت دوم هم به بازبینی فرستاده می‌شد، بازبینی
                 * شکست می‌خورد، و worker هر پیام پنل را برای همیشه DEFER
                 * می‌کرد — پیام در صف می‌ماند و هرگز نمی‌رفت.
                 */
                if ($sid <= 0) {
                    return array('ok' => true, 'reason' => 'panel_direct', 'retry' => false);
                }
                $m = ntf_message_still_unread($user_id, $sid);
                if ($m === null) return array('ok' => null, 'reason' => 'recheck_error', 'retry' => true);
                if (!$m) return array('ok' => false, 'reason' => 'state_changed', 'retry' => false);
                return array('ok' => true, 'reason' => '', 'retry' => false);

            /* ---- R6 برنامه آماده ---- */
            case 'progress.plan_ready':
                $p = ntf_plan_exists_safe($sid);
                if ($p === null) return array('ok' => null, 'reason' => 'recheck_error', 'retry' => true);
                if (!$p) return array('ok' => false, 'reason' => 'state_changed', 'retry' => false);
                return array('ok' => true, 'reason' => '', 'retry' => false);

            /* ---- انواع دیگر: بازبینی لازم نیست ---- */
            default:
                return array('ok' => true, 'reason' => '', 'retry' => false);
        }
    } catch (Throwable $e) {
        // خطا = نامعلوم ⇒ defer، هرگز ارسال
        return array('ok' => null, 'reason' => 'recheck_error', 'retry' => true);
    }
}

/* ================================================================= */
/* توابع کمکی — هر کدام «null» برای خطا برمی‌گردانند                   */
/* ================================================================= */

function ntf_user_has_plan($user_id) {
    try {
        $r = joma_query_one('SELECT id FROM joma_plans WHERE user_id = ? LIMIT 1', 'i', array((int) $user_id));
        return (bool) $r;
    } catch (Throwable $e) { return null; }
}

function ntf_user_plan_running($user_id) {
    try {
        $r = joma_query_one(
            "SELECT id FROM joma_plans WHERE user_id = ? AND status = 'RUNNING' LIMIT 1",
            'i', array((int) $user_id));
        return (bool) $r;
    } catch (Throwable $e) { return null; }
}

/**
 * @return bool|null  null = خطا
 */
function ntf_user_registered_today_safe($user_id) {
    try {
        $r = joma_query_one(
            'SELECT id FROM joma_performance_events WHERE user_id = ? AND performance_date = ? LIMIT 1',
            'is', array((int) $user_id, ntf_jalali_today()));
        return (bool) $r;
    } catch (Throwable $e) { return null; }
}

/**
 * @return string|null|'ERROR'
 */
function ntf_last_registration_date_safe($user_id) {
    try {
        $r = joma_query_one(
            'SELECT performance_date FROM joma_performance_events
              WHERE user_id = ? ORDER BY performance_date DESC LIMIT 1',
            'i', array((int) $user_id));
        return $r ? $r['performance_date'] : null;
    } catch (Throwable $e) { return 'ERROR'; }
}

/**
 * آیا پیام همراه هنوز خوانده نشده؟
 * @return bool|null
 */
function ntf_message_still_unread($user_id, $message_id) {
    $message_id = (int) $message_id;
    if ($message_id <= 0) return null;   // بدون شناسه، بازبینی ممکن نیست ⇒ defer
    try {
        $r = joma_query_one(
            'SELECT id, is_read, read_at FROM joma_hammasir_messages
              WHERE id = ? AND recipient_user_id = ? LIMIT 1',
            'ii', array($message_id, (int) $user_id));
        if (!$r) return false;                       // پیام نیست ⇒ لغو
        if ((int) $r['is_read'] === 1) return false; // خوانده‌شده ⇒ لغو
        if (!empty($r['read_at'])) return false;
        return true;
    } catch (Throwable $e) {
        return null;                                 // خطا ⇒ defer
    }
}

function ntf_plan_exists_safe($plan_id) {
    $plan_id = (int) $plan_id;
    if ($plan_id <= 0) return true;
    try {
        $r = joma_query_one('SELECT id FROM joma_plans WHERE id = ? LIMIT 1', 'i', array($plan_id));
        return (bool) $r;
    } catch (Throwable $e) { return null; }
}
