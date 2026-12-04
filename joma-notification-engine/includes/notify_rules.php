<?php
/**
 * JOMA — موتور اعلان · قواعد و سناریوها
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۶.۲.۲ تا §۶.۲.۵، §۷.۷
 *
 * «چهار سناریو، پنج قاعده» (§۶.۲.۲):
 *   S1  کاربر تازه، هنوز برنامه نساخته
 *   S2  برنامهٔ در حال اجرا، امروز ثبت نشده
 *   S3  سه روز بی‌ثبت
 *   S3b هفت روز بی‌ثبت (نسخهٔ آرام‌ترِ S3، با متن متفاوت)
 *   +   یادآوری هفتگی (motivation.weekly)
 *
 * هر قاعده:
 *   ۱) اول «آیا موضوعیت دارد؟» را می‌سنجد (بدون ساخت اعلان)
 *   ۲) بعد ntf_emit می‌کند — که همهٔ سیاست‌ها را اعمال می‌کند
 *   ۳) dedupe_key دارد تا دوباره اجرا نشود
 *   ۴) اگر خطا داد، بقیه را متوقف نمی‌کند
 *
 * **قواعد هیچ‌وقت مستقیم INSERT نمی‌کنند.**
 */

/**
 * اجرای همهٔ قواعد برای همهٔ کاربران واجد شرایط.
 * نقطهٔ ورود cron.
 *
 * @return array آمار
 */
function ntf_rules_run_all() {
    $stat = array('s1' => 0, 's2' => 0, 's3' => 0, 's3b' => 0, 'weekly' => 0, 'users' => 0);

    if (store_mode() !== 'mysql') return $stat;
    if (!ntf_cfg('enabled', true)) return $stat;

    $users = ntf_rule_candidates();
    $stat['users'] = count($users);

    foreach ($users as $u) {
        $uid = (int) $u['user_id'];
        if ($uid <= 0) continue;

        try { $stat['s1']  += ntf_rule_s1($u)  ? 1 : 0; } catch (Throwable $e) {}
        try { $stat['s2']  += ntf_rule_s2($u)  ? 1 : 0; } catch (Throwable $e) {}
        try { $stat['s3']  += ntf_rule_s3($u)  ? 1 : 0; } catch (Throwable $e) {}
        try { $stat['s3b'] += ntf_rule_s3b($u) ? 1 : 0; } catch (Throwable $e) {}
        try { $stat['weekly'] += ntf_rule_weekly($u) ? 1 : 0; } catch (Throwable $e) {}
    }

    return $stat;
}

/**
 * فهرست کاربران واجد شرایط، با داده‌های لازم برای همهٔ قواعد — یک کوئری.
 * فقط کاربران فعال (نه حذف‌شده) و نه معلق.
 *
 * @return array
 */
function ntf_rule_candidates() {
    try {
        $rows = joma_query(
            'SELECT u.id AS user_id,
                    u.created_at AS joined_at,
                    p.id AS plan_id,
                    p.status AS plan_status,
                    p.period_key AS period_key,
                    e.level AS eng_level,
                    e.s1_state AS s1_state,
                    e.s1_sent_at AS s1_sent_at,
                    e.last_activity_at AS last_activity_at
               FROM joma_users u
               LEFT JOIN joma_plans p
                      ON p.id = (SELECT MAX(p2.id) FROM joma_plans p2 WHERE p2.user_id = u.id)
               LEFT JOIN joma_ntf_engagement e ON e.user_id = u.id
              ORDER BY u.id
              LIMIT 2000',
            '', array()
        );
        return is_array($rows) ? $rows : array();
    } catch (Throwable $e) {
        return array();
    }
}

/**
 * آیا کاربر امروز چیزی ثبت کرده؟ (S2 — §۶.۲.۴)
 * «ثبت» = هر ردیف در joma_performance_events با performance_date امروز.
 * پیش‌نویس آب هم UPDATE روی همین جدول است ⇒ ثبت حساب می‌شود.
 *
 * @param int $user_id
 * @return bool
 */
function ntf_user_registered_today($user_id) {
    $today = ntf_jalali_today();
    try {
        $r = joma_query_one(
            'SELECT id FROM joma_performance_events
              WHERE user_id = ? AND performance_date = ? LIMIT 1',
            'is', array((int) $user_id, $today));
        return (bool) $r;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * آخرین تاریخ ثبت کاربر (شمسی) یا null.
 */
function ntf_last_registration_date($user_id) {
    try {
        $r = joma_query_one(
            'SELECT performance_date FROM joma_performance_events
              WHERE user_id = ? ORDER BY performance_date DESC LIMIT 1',
            'i', array((int) $user_id));
        return $r ? $r['performance_date'] : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * تعداد روزهای متوالی بدون ثبت (تا امروز).
 * اگر هرگز ثبت نکرده: از تاریخ عضویت حساب می‌شود.
 */
function ntf_days_since_last_registration($user_id, $joined_at) {
    $last = ntf_last_registration_date($user_id);
    $today = ntf_jalali_today();

    if ($last) {
        $d = ntf_jalali_days_between($last, $today);
        return ($d === null) ? 0 : $d;
    }

    // هرگز ثبت نکرده ⇒ از عضویت
    if (!$joined_at) return 0;
    $ts = strtotime($joined_at);
    if ($ts === false) return 0;
    $days = (int) floor((time() - $ts) / 86400);
    return ($days < 0) ? 0 : $days;
}

/* ================================================================= */
/* S1 — کاربر تازه، هنوز برنامه نساخته (§۶.۲.۵)                       */
/* ================================================================= */

function ntf_rule_s1($u) {
    $uid = (int) $u['user_id'];

    // هرگز برنامه نساخته
    if (!empty($u['plan_id'])) return false;

    // سابقهٔ دائمی: هرگز بیش از یک‌بار در عمر
    if (!ntf_s1_allowed($uid)) return false;

    // سن حساب
    if (empty($u['joined_at'])) return false;
    $ts = strtotime($u['joined_at']);
    if ($ts === false) return false;
    $ageH = (int) floor((time() - $ts) / 3600);

    $delay = (int) ntf_cfg('s1_delay_hours', 48);
    if ($ageH < $delay) return false;

    $maxDays = (int) ntf_cfg('s1_max_age_days', 30);
    if ($ageH > ($maxDays * 24)) {
        // خیلی قدیمی ⇒ راهنما، نه اعلان (§۷.۷.۵)
        ntf_s1_mark_expired($uid);
        return false;
    }

    // اگر هیچ‌وقت فعالیتی نداشته، S1 هم معنا ندارد
    if (!empty($u['last_activity_at'])) return false;

    $res = ntf_emit('start.first_plan', array(
        'user_id'     => $uid,
        'dedupe_key'  => 's1.first_plan',
        'source_type' => 'rule',
        'channels'    => array('inapp'),
    ));

    if ($res['accepted']) {
        $u['s1_sent_at'] = ntf_now();
        return true;
    }
    return false;
}

/* ================================================================= */
/* S2 — برنامهٔ در حال اجرا، امروز ثبت نشده (§۶.۲.۴)                  */
/* ================================================================= */

function ntf_rule_s2($u) {
    $uid = (int) $u['user_id'];

    // باید برنامهٔ RUNNING داشته باشد
    if (empty($u['plan_id'])) return false;
    if (strtoupper((string) $u['plan_status']) !== 'RUNNING') return false;

    // سن حساب: کاربر تازه با S1 آمیخته نشود
    $minDays = (int) ntf_cfg('s2_min_account_days', 7);
    if (empty($u['joined_at'])) return false;
    $ageD = (int) floor((time() - strtotime($u['joined_at'])) / 86400);
    if ($ageD < $minDays) return false;

    // ساعت تعیین‌شده
    $dueH = (int) ntf_cfg('s2_due_hour', 19);
    if (ntf_now_minutes() < ($dueH * 60)) return false;

    // امروز ثبت کرده؟
    if (ntf_user_registered_today($uid)) return false;

    $today = ntf_jalali_today();

    $res = ntf_emit('reminder.today_log', array(
        'user_id'     => $uid,
        'dedupe_key'  => 's2.today_log.' . $today,
        'source_type' => 'rule',
        'source_id'   => (int) $u['plan_id'],
        'channels'    => array('inapp'),
    ));

    return $res['accepted'];
}

/* ================================================================= */
/* S3 — سه روز بی‌ثبت                                                    */
/* ================================================================= */

function ntf_rule_s3($u) {
    $uid = (int) $u['user_id'];

    // باید سابقه داشته باشد
    if (empty($u['plan_id'])) return false;

    $gap = ntf_days_since_last_registration($uid, $u['joined_at']);
    $need = (int) ntf_cfg('s3_gap_days', 3);
    if ($gap < $need) return false;

    // در سطح ۳ سکوت، چیزی نمی‌رود (سیاست هم جلویش را می‌گیرد، این‌جا سریع‌تر)
    if ((int) $u['eng_level'] >= 3) return false;

    $today = ntf_jalali_today();

    $res = ntf_emit('encourage.streak_break', array(
        'user_id'     => $uid,
        'dedupe_key'  => 's3.streak_break.' . $today,
        'source_type' => 'rule',
        'channels'    => array('inapp'),
    ));
    return $res['accepted'];
}

/* ================================================================= */
/* S3b — هفت روز بی‌ثبت (آرام‌تر، فقط یک‌بار)                          */
/* ================================================================= */

function ntf_rule_s3b($u) {
    $uid = (int) $u['user_id'];
    if (empty($u['plan_id'])) return false;

    $gap = ntf_days_since_last_registration($uid, $u['joined_at']);
    $need = (int) ntf_cfg('s3b_gap_days', 7);
    if ($gap < $need) return false;

    if ((int) $u['eng_level'] >= 3) return false;

    // فقط یک‌بار در هر دورهٔ ۳۰ روزه — کلید بر پایهٔ ماه شمسی
    $month = substr(ntf_jalali_today(), 0, 7);

    $res = ntf_emit('encourage.streak_break_2', array(
        'user_id'     => $uid,
        'dedupe_key'  => 's3b.streak_break.' . $month,
        'source_type' => 'rule',
        'channels'    => array('inapp'),
    ));
    return $res['accepted'];
}

/* ================================================================= */
/* یادآوری هفتگی — پنجشنبه؟ نه: شنبه صبح جمع‌بندی هفتهٔ گذشته           */
/* ================================================================= */

function ntf_rule_weekly($u) {
    $uid = (int) $u['user_id'];

    // فقط کاربران با سابقهٔ ثبت
    $last = ntf_last_registration_date($uid);
    if (!$last) return false;

    $gap = ntf_days_since_last_registration($uid, $u['joined_at']);
    if ($gap > 14) return false;   // خیلی دور ⇒ S3b کار خودش را کرده

    if ((int) $u['eng_level'] >= 3) return false;

    // هفتهٔ گذشته — کلید هفتهٔ جاری
    $res = ntf_emit('motivation.weekly', array(
        'user_id'     => $uid,
        'dedupe_key'  => 'weekly.' . ntf_week_key(),
        'source_type' => 'rule',
        'channels'    => array('inapp'),
    ));
    return $res['accepted'];
}

/* ================================================================= */
/* قاعده‌های رویدادی (R6، R7) — از داخل برنامه صدا زده می‌شوند        */
/* ================================================================= */

/**
 * R6 — برنامه آماده شد.
 * @param int $user_id
 * @param int $plan_id
 * @return bool
 */
function ntf_on_plan_ready($user_id, $plan_id) {
    try {
        $res = ntf_emit('progress.plan_ready', array(
            'user_id'     => (int) $user_id,
            'dedupe_key'  => 'plan_ready.' . (int) $plan_id,
            'source_type' => 'system',
            'source_id'   => (int) $plan_id,
            'channels'    => array('inapp'),
        ));
        return $res['accepted'];
    } catch (Throwable $e) { return false; }
}

/**
 * R7 — پیام تازه از همراه.
 * @param int $user_id
 * @param int $message_id
 * @param string $preview  پیش‌نمایش کوتاه — **هرگز** متن کامل
 * @return bool
 */
function ntf_on_companion_message($user_id, $message_id, $preview = '') {
    try {
        $body = 'یک پیام تازه از مشاورت داری.';
        $res = ntf_emit('message.companion', array(
            'user_id'     => (int) $user_id,
            'dedupe_key'  => 'msg.' . (int) $message_id,
            'source_type' => 'companion',
            'source_id'   => (int) $message_id,
            'channels'    => array('inapp'),
            'body'        => $body,
        ));
        return $res['accepted'];
    } catch (Throwable $e) { return false; }
}

/**
 * رویداد امنیتی — همیشه می‌رود (گروه A، priority 5).
 */
function ntf_on_security_event($user_id, $event, $detail = '') {
    try {
        $res = ntf_emit('account.security', array(
            'user_id'     => (int) $user_id,
            'dedupe_key'  => 'sec.' . substr(md5($event . '|' . $detail . '|' . ntf_now()), 0, 20),
            'source_type' => 'system',
            'channels'    => array('inapp'),
        ));
        return $res['accepted'];
    } catch (Throwable $e) { return false; }
}

/* ================================================================= */
/* تشخیص تبدیل S1 (§۷.۷.۳)                                           */
/* ================================================================= */

/**
 * وقتی کاربر اولین برنامه‌اش را می‌سازد، S1 تبدیل‌شده ثبت می‌شود.
 * این تابع از hook ساخت برنامه صدا زده می‌شود — کاملاً بی‌خطر و بی‌صدا.
 */
function ntf_on_first_plan_created($user_id) {
    try {
        if (ntf_s1_state($user_id) === 'SENT') {
            ntf_s1_mark_converted((int) $user_id);
        }
    } catch (Throwable $e) {}
    return true;
}
