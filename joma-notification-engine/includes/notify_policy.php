<?php
/**
 * JOMA — موتور اعلان · سیاست (تنها نقطهٔ تصمیم)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۵.۳، §۱.۳، §۷.۵
 *
 * **هیچ مسیری نباید این تابع را دور بزند.**
 * خروجی: ACCEPT | SUPPRESS | DEFER
 *
 * ترتیب حل ۱۳ مرحله (§۵.۳):
 *   ۱  موتور فعال است؟
 *   ۲  دسته برای کاربر مجاز است؟
 *   ۳  کانال مجاز است؟  (در compose فیلتر می‌شود)
 *   ۴  ساعات سکوت؟      (P5 مستثنا)
 *   ۵  سقف روزانهٔ دسته؟
 *   ۶  سقف هفتگی دسته؟
 *   ۷  فاصلهٔ حداقلی؟
 *   ۸  dedupe؟
 *   ۹  متن بیرونی بی‌خطر؟  (در compose)
 *   ۱۰ بازبینی وضعیت؟      (در worker)
 *   ۱۱ گروه A؟            ⇒ مستقیم ACCEPT (بدون دیدن ۱۲ و ۱۳)
 *   ۱۲ سطح تنزل؟
 *   ۱۳ سهمیهٔ گروه B؟
 */

/**
 * تصمیم سیاست. بدون هیچ عارضهٔ جانبی (بدون INSERT/UPDATE).
 *
 * @param array $cand  ['user_id','kind','category','priority','dedupe_key','channels','scheduled_at']
 * @param array $prefs خروجی ntf_prefs_get
 * @return array ['decision'=>'ACCEPT|SUPPRESS|DEFER','reason'=>'','until'=>null,'channels'=>[...],'group'=>'A|B|P']
 */
function ntf_policy_check($cand, $prefs) {
    $user_id  = isset($cand['user_id']) ? (int) $cand['user_id'] : 0;
    $kind     = isset($cand['kind']) ? (string) $cand['kind'] : '';
    $category = isset($cand['category']) ? (string) $cand['category'] : ntf_kind_category($kind);
    $priority = isset($cand['priority']) ? (int) $cand['priority'] : 3;
    $group    = ntf_group_of($category);

    $channels = isset($cand['channels']) && is_array($cand['channels'])
        ? $cand['channels']
        : array('inapp');

    $out = array(
        'decision' => 'ACCEPT',
        'reason'   => '',
        'until'    => null,
        'channels' => $channels,
        'group'    => $group,
    );

    /* ---- ۰) ورودی نامعتبر ---- */
    if ($user_id <= 0) {
        $out['decision'] = 'SUPPRESS'; $out['reason'] = 'bad_user'; return $out;
    }
    if ($kind === '') {
        $out['decision'] = 'SUPPRESS'; $out['reason'] = 'bad_kind'; return $out;
    }

    /* ---- ۱) موتور فعال است؟ ---- */
    if (!ntf_cfg('enabled', true)) {
        // اعلان‌ها ثبت می‌شوند ولی ارسال نمی‌شوند (فقط in-app نگه داشته می‌شود)
        $out['decision'] = 'SUPPRESS'; $out['reason'] = 'engine_off'; return $out;
    }

    /* ---- ۲) دسته برای کاربر مجاز است؟ (in-app اجباری برای account) ---- */
    $inapp_ok = ntf_prefs_allows($prefs, $category, 'inapp');
    $push_ok  = ntf_prefs_allows($prefs, $category, 'push');

    if ($category === 'account') {
        // امنیتی: in-app همیشه روشن (§۴.۳)
        $inapp_ok = true;
        $push_ok  = ntf_prefs_allows($prefs, 'account', 'push');
    }

    // فیلتر کانال‌ها
    $ch = array();
    foreach ($channels as $c) {
        if ($c === 'inapp' && $inapp_ok) $ch[] = 'inapp';
        if ($c === 'push'  && $push_ok)  $ch[] = 'push';
        if ($c === 'sms')  $ch[] = 'sms';   // SMS سیاست خودش را دارد (بستهٔ پیامک)
    }
    if (empty($ch)) {
        $out['decision'] = 'SUPPRESS'; $out['reason'] = 'category_off'; return $out;
    }
    $out['channels'] = $ch;

    /* ---- ۴) ساعات سکوت (P5 مستثنا) ---- */
    $isP5 = ($priority >= 5);
    if (ntf_in_quiet_hours($isP5)) {
        $out['decision'] = 'DEFER';
        $out['reason']   = 'quiet_hours';
        $out['until']    = ntf_quiet_end_datetime();
        return $out;
    }

    /* ---- ۵) سقف روزانهٔ دسته ----
       §۵.۳: «DEFER یا اگر اولویت پایین ⇒ SUPPRESS»
       §۷.۱ سد ۳: «پر شد ⇒ اولویت پایین SUPPRESS، اولویت بالا DEFER»
       اولویت پایین (<=2) هرگز در صف نمی‌ماند؛ فردا دیگر موضوعیت ندارد. */
    $dayCap = ntf_cap_for($category, 'day');
    if ($dayCap !== null && $dayCap > 0) {
        $usedToday = ntf_count_sent_today($user_id, $category);
        if ($usedToday >= $dayCap) {
            if ($priority <= 2) {
                $out['decision'] = 'SUPPRESS'; $out['reason'] = 'cap_day'; return $out;
            }
            $out['decision'] = 'DEFER';
            $out['reason']   = 'cap_day';
            $out['until']    = ntf_next_day_start();
            return $out;
        }
    }

    /* ---- ۶) سقف هفتگی دسته (مستقل از ۱۲) ---- */
    $weekCap = ntf_cap_for($category, 'week');
    if ($weekCap !== null && $weekCap > 0) {
        $usedWeek = ntf_count_sent_week($user_id, $category);
        if ($usedWeek >= $weekCap) {
            $out['decision'] = 'SUPPRESS'; $out['reason'] = 'cap_week'; return $out;
        }
    }

    /* ---- ۷) فاصلهٔ حداقلی از آخرین اعلان همین دسته ---- */
    $gap = ntf_min_gap($category);
    if ($gap > 0) {
        $last = ntf_last_sent_at($user_id, $category);
        if ($last) {
            $mins = ntf_minutes_between($last, ntf_now());
            if ($mins >= 0 && $mins < $gap) {
                // §۷.۱ سد ۲: فاصلهٔ کم ⇒ همیشه DEFER (نه SUPPRESS)
                $out['decision'] = 'DEFER';
                $out['reason']   = 'min_gap';
                $out['until']    = date('Y-m-d H:i:s', strtotime($last) + ($gap * 60));
                return $out;
            }
        }
    }

    /* ---- ۸) dedupe — فقط اطلاع (UNIQUE در DB سد نهایی است) ---- */
    if (!empty($cand['dedupe_key'])) {
        if (ntf_dedupe_exists($user_id, $cand['dedupe_key'])) {
            $out['decision'] = 'SUPPRESS'; $out['reason'] = 'duplicate'; return $out;
        }
    }

    /* ================================================================ */
    /* از این‌جا: تفکیک گروه (§۱.۳.۵)                                    */
    /* ================================================================ */

    /* ---- ۱۱) گروه A ⇒ مستقیم ACCEPT ---- */
    if ($group === 'A') {
        // فقط سقف فنی ضداسپم — که در مراحل ۵ و ۶ بررسی شد
        $out['decision'] = 'ACCEPT';
        $out['reason']   = '';
        return $out;
    }

    /* ---- ۱۲) سطح تنزل ---- */
    $lvl = ntf_eng_level($user_id);
    if ($lvl >= 3) {
        // سطح ۳: صفر اعلان ترغیبی. گروه P هم مثل B.
        if ($group === 'B' || $group === 'P') {
            $out['decision'] = 'SUPPRESS'; $out['reason'] = 'degraded_silent'; return $out;
        }
    }

    /* ---- ۱۳) سهمیهٔ گروه B / P ---- */
    if ($group === 'B') {
        $cap = ntf_quota_cap($user_id);
        if ($cap <= 0) {
            $out['decision'] = 'SUPPRESS'; $out['reason'] = 'engagement_quota'; return $out;
        }
        $used = ntf_quota_used($user_id);
        if ($used >= $cap) {
            $out['decision'] = 'SUPPRESS'; $out['reason'] = 'engagement_quota'; return $out;
        }
    }
    if ($group === 'P') {
        $pcap = (int) ntf_cfg('cap_promo_week', 1);
        if ($pcap > 0 && ntf_count_sent_week($user_id, 'promo') >= $pcap) {
            $out['decision'] = 'SUPPRESS'; $out['reason'] = 'cap_week'; return $out;
        }
    }

    return $out;
}

/* ================================================================= */
/* کمک‌کننده‌های سیاست                                                */
/* ================================================================= */

/**
 * سقف دسته برای 'day' یا 'week'؛ null اگر تعریف نشده باشد.
 */
function ntf_cap_for($category, $scope) {
    $key = 'cap_' . $category . '_' . $scope;
    $v = ntf_cfg($key, null);
    return ($v === null) ? null : (int) $v;
}

/**
 * فاصلهٔ حداقلی (دقیقه) برای یک دسته.
 */
function ntf_min_gap($category) {
    $key = 'min_gap_' . $category;
    $v = ntf_cfg($key, null);
    if ($v !== null) return (int) $v;
    return (int) ntf_cfg('min_gap_default', 90);
}

/**
 * تعداد اعلان‌های شمرده‌شدهٔ امروز برای یک دسته (SENT|PARTIAL).
 */
function ntf_count_sent_today($user_id, $category) {
    if (store_mode() !== 'mysql') return 0;
    try {
        $from = substr(ntf_now(), 0, 10) . ' 00:00:00';
        $r = joma_query_one(
            'SELECT COUNT(*) AS c FROM joma_ntf_items
              WHERE user_id = ? AND category = ? AND status IN (?,?) AND created_at >= ?',
            'issss', array((int) $user_id, (string) $category, 'SENT', 'PARTIAL', $from));
        return $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) { return 0; }
}

/**
 * تعداد اعلان‌های شمرده‌شدهٔ هفتهٔ جاری برای یک دسته.
 */
function ntf_count_sent_week($user_id, $category) {
    if (store_mode() !== 'mysql') return 0;
    try {
        $r = joma_query_one(
            'SELECT COUNT(*) AS c FROM joma_ntf_items
              WHERE user_id = ? AND category = ? AND status IN (?,?) AND created_at >= ?',
            'issss', array((int) $user_id, (string) $category, 'SENT', 'PARTIAL', ntf_week_key_start_datetime()));
        return $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) { return 0; }
}

/**
 * زمان آخرین اعلان ارسال‌شده در یک دسته.
 */
function ntf_last_sent_at($user_id, $category) {
    if (store_mode() !== 'mysql') return null;
    try {
        $r = joma_query_one(
            'SELECT created_at FROM joma_ntf_items
              WHERE user_id = ? AND category = ? AND status IN (?,?)
              ORDER BY id DESC LIMIT 1',
            'isss', array((int) $user_id, (string) $category, 'SENT', 'PARTIAL'));
        return $r ? $r['created_at'] : null;
    } catch (Throwable $e) { return null; }
}

/**
 * آیا کلید dedupe برای این کاربر وجود دارد؟ (هر وضعیتی)
 */
function ntf_dedupe_exists($user_id, $dedupe_key) {
    if (store_mode() !== 'mysql') return false;
    $dedupe_key = (string) $dedupe_key;
    if ($dedupe_key === '') return false;
    try {
        $r = joma_query_one(
            'SELECT id FROM joma_ntf_items WHERE user_id = ? AND dedupe_key = ? LIMIT 1',
            'is', array((int) $user_id, $dedupe_key));
        return (bool) $r;
    } catch (Throwable $e) { return false; }
}

/**
 * شروع روز بعد (برای DEFER سقف روزانه).
 */
function ntf_next_day_start() {
    $dt = ntf_dt_now();
    $dt->modify('+1 day');
    return $dt->format('Y-m-d') . ' 08:00:00';
}
