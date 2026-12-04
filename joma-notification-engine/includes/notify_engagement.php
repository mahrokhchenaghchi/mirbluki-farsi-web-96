<?php
/**
 * JOMA — موتور اعلان · تنزل تطبیقی + سابقهٔ دائمی S1
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۷.۵، §۷.۷
 *
 * چهار سطح:
 *   ۰ عادی    → سقف ۱۲/هفته
 *   ۱ ملایم   → سقف ۳/هفته
 *   ۲ محتاط   → سقف ۱/هفته
 *   ۳ سکوت    → سقف ۰ (فقط گروه A می‌رسد)
 *
 * سه تضمین ساختاری (§۷.۵.۹):
 *   ۱) هیچ‌کس برای همیشه در سطح ۳ نمی‌ماند  → بازگشت زمانی ۳۰ روز
 *   ۲) بازگشت کاربر بلافاصله پاداش می‌گیرد → ۳→۲ با یک تعامل، فوری
 *   ۳) نوسان رخ نمی‌دهد                     → پله‌به‌پله + حداقل ۵ نمونه
 *
 * اصل حاکم: «نبود داده ≠ بی‌توجهی» (§۷.۵.۴)
 */

/* ================================================================= */
/* ردیف پایه                                                          */
/* ================================================================= */

/**
 * ردیف engagement کاربر را می‌خواند. اگر نباشد، ردیف پیش‌فرض می‌سازد.
 * @return array
 */
function ntf_eng_row($user_id) {
    $user_id = (int) $user_id;
    $empty = array(
        'user_id' => $user_id, 'level' => 0,
        'sent_30d' => 0, 'ignored_30d' => 0, 'ignore_rate' => 0,
        'last_action_at' => null, 'last_calc_at' => null,
        'entered_level_at' => null, 'last_activity_at' => null,
        'activity_7d' => 0, 'manual_reset_at' => null,
        'quota_used' => 0, 'quota_week_key' => '',
        's1_sent_at' => null, 's1_outcome_at' => null,
        's1_state' => 'PENDING', 's1_delivery_count' => 0,
        'updated_at' => null,
    );
    if ($user_id <= 0 || store_mode() !== 'mysql') return $empty;

    try {
        $row = joma_query_one(
            'SELECT * FROM joma_ntf_engagement WHERE user_id = ?', 'i', array($user_id));
        if (!$row) return $empty;
        return array_merge($empty, $row);
    } catch (Throwable $e) {
        return $empty;
    }
}

/**
 * تضمین وجود ردیف (فقط وقتی لازم است چیزی بنویسیم).
 */
function ntf_eng_ensure($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return false;
    try {
        $row = joma_query_one('SELECT user_id FROM joma_ntf_engagement WHERE user_id = ?', 'i', array($user_id));
        if ($row) return true;
        return (bool) joma_exec(
            'INSERT INTO joma_ntf_engagement (user_id, level, updated_at, entered_level_at)
             VALUES (?, 0, ?, ?)',
            'iss', array($user_id, ntf_now(), ntf_now()));
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * سطح فعلی.
 * @return int 0..3
 */
function ntf_eng_level($user_id) {
    $r = ntf_eng_row($user_id);
    $l = (int) $r['level'];
    return ($l < 0) ? 0 : (($l > 3) ? 3 : $l);
}

/**
 * سقف مؤثر گروه B بر اساس سطح (§۷.۵.۲).
 * سطح ۰ ⇐ ۱۲ · ۱ ⇐ ۳ · ۲ ⇐ ۱ · ۳ ⇐ ۰
 */
function ntf_quota_cap($user_id) {
    $lvl = ntf_eng_level($user_id);

    if ($lvl <= 0) return (int) ntf_cfg('cap_engagement_week', 12);   // ۱۲
    if ($lvl === 1) return (int) ntf_cfg('eng_l1_cap', 3);            // ۳
    if ($lvl === 2) return (int) ntf_cfg('eng_l2_cap', 1);            // ۱
    return (int) ntf_cfg('eng_l3_cap', 0);                            // ۰

    // نکته: cap_inactive_user_week از §۵.۴ فقط برای سطح ≥۲ معنا دارد
    // که سقفش همان ۱ است — پس هیچ مسیر جداگانه‌ای لازم نیست.
    // (پیش‌تر یک بازنویسی برای «۱۴ روز بی‌تعامل در سطح ۰» این‌جا بود که
    //  با جدول صریح §۷.۵.۲ ناسازگار بود و حذف شد.)
}

/* ================================================================= */
/* شمارش مصرف سقف (§۵.۶)                                             */
/* ================================================================= */

/**
 * تعداد اعلان‌های گروه B در هفتهٔ جاری که در سقف شمرده می‌شوند.
 * فقط SENT و PARTIAL — نه QUEUED، CANCELLED، FAILED، EXPIRED.
 *
 * @return int
 */
function ntf_quota_used_live($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return 0;

    try {
        $week = ntf_week_key();
        // شروع هفته به وقت تهران را با jalali محاسبه می‌کنیم؛ برای بازهٔ
        // created_at از یک بازهٔ امن ۸ روزه استفاده می‌کنیم و بعد در PHP
        // بر اساس کلید هفته دقیق می‌شماریم.
        $rows = joma_query(
            'SELECT category, status, created_at FROM joma_ntf_items
              WHERE user_id = ?
                AND category IN (?,?,?,?)
                AND status IN (?,?)
                AND created_at >= ?',
            'isssssss',
            array($user_id, 'start', 'encourage', 'motivation', 'reminder',
                  'SENT', 'PARTIAL', ntf_week_key_start_datetime())
        );
        $n = 0;
        foreach ($rows as $r) {
            if (ntf_in_engagement_quota($r['category'])) $n++;
        }
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * شروع هفتهٔ شمسی جاری به‌عنوان datetime تهران.
 */
function ntf_week_key_start_datetime() {
    $wk = ntf_week_key();                       // مثلاً 1405-08-02
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $wk)) return date('Y-m-d 00:00:00');
    if (!function_exists('jalali_to_gregorian')) return date('Y-m-d 00:00:00');
    $p = explode('-', $wk);
    $g = jalali_to_gregorian((int) $p[0], (int) $p[1], (int) $p[2]);
    if (!$g) return date('Y-m-d 00:00:00');
    return sprintf('%04d-%02d-%02d 00:00:00', $g[0], $g[1], $g[2]);
}

/**
 * مصرف سقف — مسیر سریع از شمارنده، با بازبینی روزانه.
 * (§۵.۶.۷)
 *
 * @return int
 */
function ntf_quota_used($user_id) {
    $user_id = (int) $user_id;
    $r = ntf_eng_row($user_id);
    $week = ntf_week_key();

    $fresh = ($r['quota_week_key'] === $week)
          && ($r['last_calc_at'] !== null)
          && (strpos((string) $r['last_calc_at'], substr(ntf_now(), 0, 10)) === 0);

    if ($fresh) return (int) $r['quota_used'];

    $live = ntf_quota_used_live($user_id);
    ntf_eng_write($user_id, array('quota_used' => $live, 'quota_week_key' => $week));
    return $live;
}

/**
 * باقی‌ماندهٔ سقف.
 */
function ntf_quota_left($user_id) {
    $cap = ntf_quota_cap($user_id);
    if ($cap <= 0) return 0;
    $left = $cap - ntf_quota_used($user_id);
    return ($left < 0) ? 0 : $left;
}

/**
 * نوشتن فیلدهای engagement (بدون تغییر level — level فقط در refresh).
 */
function ntf_eng_write($user_id, array $fields) {
    $user_id = (int) $user_id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return false;
    if (empty($fields)) return true;

    ntf_eng_ensure($user_id);

    $allowed = array('level','sent_30d','ignored_30d','ignore_rate','last_action_at',
                     'last_calc_at','entered_level_at','last_activity_at','activity_7d',
                     'manual_reset_at','quota_used','quota_week_key','s1_sent_at',
                     's1_outcome_at','s1_state','s1_delivery_count');
    $sets = array();
    $types = '';
    $vals = array();
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) continue;
        $sets[] = '`' . $k . '` = ?';
        if (is_int($v)) { $types .= 'i'; $vals[] = $v; }
        else { $types .= 's'; $vals[] = ($v === null ? null : (string) $v); }
    }
    if (empty($sets)) return true;
    $sets[] = '`updated_at` = ?';
    $types .= 's';
    $vals[] = ntf_now();
    $vals[] = $user_id;
    $types .= 'i';

    try {
        return (bool) joma_exec(
            'UPDATE joma_ntf_engagement SET ' . implode(', ', $sets) . ' WHERE user_id = ?',
            $types, $vals);
    } catch (Throwable $e) {
        return false;
    }
}

/* ================================================================= */
/* محاسبهٔ نرخ بی‌توجهی (§۷.۵.۳)                                     */
/* ================================================================= */

/**
 * اعلان‌های «واجد شرایط نمونه» — فقط SENT/PARTIAL گروه B با عمر > ۴۸ ساعت.
 * NEVER سیگنال Push؛ فقط read_at ملاک است (§۷.۵.۴).
 *
 * @return array ['sent'=>int, 'ignored'=>int]
 */
function ntf_eng_sample($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return array('sent' => 0, 'ignored' => 0);

    $hours = (int) ntf_cfg('eng_ignored_after_h', 48);
    $days  = (int) ntf_cfg('eng_window_days', 30);
    $since = ntf_dt_now();
    $since->modify('-' . $days . ' days');
    $until = ntf_dt_now();
    $until->modify('-' . $hours . ' hours');

    try {
        $row = joma_query_one(
            'SELECT COUNT(*) AS sent,
                    SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) AS ignored
               FROM joma_ntf_items
              WHERE user_id = ?
                AND category IN (?,?,?,?)
                AND status IN (?,?)
                AND sent_at IS NOT NULL
                AND sent_at >= ?
                AND sent_at <= ?',
            'issssssss',
            array($user_id, 'start', 'encourage', 'motivation', 'reminder',
                  'SENT', 'PARTIAL', $since->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s'))
        );
        if (!$row) return array('sent' => 0, 'ignored' => 0);
        return array('sent' => (int) $row['sent'], 'ignored' => (int) $row['ignored']);
    } catch (Throwable $e) {
        return array('sent' => 0, 'ignored' => 0);
    }
}

/**
 * تعداد تعامل‌های واقعی کاربر در n روز اخیر (§۷.۵.۱).
 * فقط: ثبت عملکرد، ثبت حال، ساخت/تغییر برنامه، یادداشت دفترچه.
 */
function ntf_eng_activity($user_id, $days = 7) {
    $user_id = (int) $user_id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return 0;

    $since = ntf_jalali_days_ago((int) $days);
    $n = 0;
    try {
        $r = joma_query_one(
            'SELECT COUNT(*) AS c FROM joma_performance_events
              WHERE user_id = ? AND performance_date >= ?',
            'is', array($user_id, $since));
        if ($r) $n += (int) $r['c'];

        $r2 = joma_query_one(
            'SELECT COUNT(*) AS c FROM joma_mood_records
              WHERE user_id = ? AND jalali_date >= ?',
            'is', array($user_id, $since));
        if ($r2) $n += (int) $r2['c'];
    } catch (Throwable $e) {
        return 0;
    }
    return $n;
}

/* ================================================================= */
/* بازبینی سطح — تنها نقطهٔ تغییر (§۷.۵.۱۰)                          */
/* ================================================================= */

/**
 * بازبینی و اصلاح سطح تنزل. idempotent.
 *
 * @param int $user_id  0 = همهٔ کاربران (برای cron)
 * @return int  تعداد کاربرانی که سطحشان تغییر کرد
 */
function ntf_eng_refresh($user_id = 0) {
    if (store_mode() !== 'mysql') return 0;

    if ((int) $user_id > 0) {
        return ntf_eng_refresh_one((int) $user_id) ? 1 : 0;
    }

    $changed = 0;
    try {
        $rows = joma_query(
            'SELECT user_id FROM joma_ntf_engagement ORDER BY user_id LIMIT 500', '', array());
        foreach ((array) $rows as $r) {
            if (ntf_eng_refresh_one((int) $r['user_id'])) $changed++;
        }
    } catch (Throwable $e) {
        return $changed;
    }
    return $changed;
}

/**
 * بازبینی یک کاربر — دقیقاً طبق جدول §۷.۵.۵ و §۷.۵.۹.
 *
 * ترتیب سخت:
 *   ۱) مسیر حرکتی (بازگشت با تعامل) — اولویت مطلق
 *   ۲) مسیر زمانی (۳۰ روز کامل در همان سطح)
 *   ۳) ورود به سطح بدتر (با حداقل ۵ نمونه، یا ۱۴ روز بی‌تعامل از سطح ۲ به ۳)
 *
 * @param int $user_id
 * @return bool آیا سطح تغییر کرد
 */
function ntf_eng_refresh_one($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;

    $row = ntf_eng_row($user_id);
    $cur = (int) $row['level'];
    if ($cur < 0) $cur = 0;
    if ($cur > 3) $cur = 3;

    $now  = ntf_now();
    $act7 = ntf_eng_activity($user_id, 7);

    $fields = array(
        'activity_7d'  => $act7,
        'last_calc_at' => $now,
    );
    if ($act7 > 0) $fields['last_activity_at'] = $now;

    $sample = ntf_eng_sample($user_id);
    $fields['sent_30d']    = $sample['sent'];
    $fields['ignored_30d'] = $sample['ignored'];
    // ignore_rate بر اساس قرارداد §۱۱.۹.۱: درصد ×۱۰۰ (۷۲۵۰ = ۷۲.۵٪)
    $fields['ignore_rate'] = ($sample['sent'] > 0)
        ? (int) round($sample['ignored'] * 10000 / $sample['sent']) : 0;

    $new = $cur;

    /* ---------- ۱) مسیر حرکتی — بازگشت فوری ---------- */
    //   ۳ → ۲ با ۱ تعامل · ۲ → ۱ با ۲ تعامل · ۱ → ۰ با ۳ تعامل
    if ($cur === 3 && $act7 >= 1) {
        $new = 2;
    } elseif ($cur === 2 && $act7 >= 2) {
        $new = 1;
    } elseif ($cur === 1 && $act7 >= 3) {
        $new = 0;
    }

    /* ---------- ۲) مسیر زمانی — ۳۰ روز کامل در همان سطح ---------- */
    if ($new === $cur && $cur > 0) {
        $decay   = (int) ntf_cfg('eng_decay_days', 30);
        $entered = $row['entered_level_at'];
        $reset   = $row['manual_reset_at'];

        // مبدأ = جدیدترینِ ورود به سطح و بازنشانی دستی
        $base = null;
        if ($entered) $base = $entered;
        if ($reset && (!$base || strtotime($reset) > strtotime($base))) $base = $reset;

        if ($base) {
            $idleDays = ntf_minutes_between($base, $now) / 1440;
            if ($idleDays >= $decay) $new = $cur - 1;
        } else {
            // سطح > ۰ ولی تاریخ ورود ثبت نشده ⇒ همین حالا ثبت می‌شود
            $fields['entered_level_at'] = $now;
        }
    }

    /* ---------- ۳) ورود به سطح بدتر ---------- */
    if ($new === $cur) {
        $minN = (int) ntf_cfg('eng_min_sample', 5);
        // آستانه‌ها در پیکربندی به «درصد» هستند (۵۰/۷۰/۸۵)؛ این‌جا ×۱۰۰ می‌شوند
        // تا با واحد ذخیره‌شدهٔ ignore_rate هم‌واحد باشند.
        $r1 = (int) ntf_cfg('eng_l1_rate', 50) * 100;
        $r2 = (int) ntf_cfg('eng_l2_rate', 70) * 100;
        $r3 = (int) ntf_cfg('eng_l3_rate', 85) * 100;
        $rate = (int) $fields['ignore_rate'];
        $idleDays = ntf_eng_idle_days($row, $now);

        if ($cur === 0 && $sample['sent'] >= $minN && $rate >= $r1) {
            $new = 1;
        } elseif ($cur === 1 && $sample['sent'] >= $minN && $rate >= $r2) {
            $new = 2;
        } elseif ($cur === 2) {
            $toL3 = false;
            if ($sample['sent'] >= $minN && $rate >= $r3) $toL3 = true;
            if ($act7 === 0 && $idleDays >= (int) ntf_cfg('eng_l3_idle_days', 14)) $toL3 = true;
            if ($toL3) $new = 3;
        }
        // نبود داده هرگز ورود نمی‌سازد (§۷.۵.۴) — شرط‌ها خودشان نمونه را می‌سنجند
    }

    /* ---------- اعمال ---------- */
    if ($new !== $cur) {
        $fields['level'] = $new;
        $fields['entered_level_at'] = $now;
        ntf_eng_write($user_id, $fields);

        ntf_admin_log(0, 'engagement_level_change', 0, '', 0,
            $cur . '→' . $new
            . ' · activity_7d=' . $act7
            . ' · rate=' . round($fields['ignore_rate'] / 100, 1) . '%'
            . ' · sample=' . $sample['sent']);
        return true;
    }

    ntf_eng_write($user_id, $fields);
    return false;
}

/**
 * چند روز از آخرین تعامل واقعی گذشته؟ (برای آستانهٔ ۱۴ روز)
 */
function ntf_eng_idle_days($row, $now) {
    $last = !empty($row['last_activity_at']) ? $row['last_activity_at'] : null;
    if (!$last) return 999;   // هرگز تعاملی نداشته
    return (int) floor(ntf_minutes_between($last, $now) / 1440);
}

/**
 * بازنشانی دستی توسط کاربر (§۷.۵.۱۱)
 */
function ntf_eng_reset_self($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;
    ntf_eng_ensure($user_id);
    $ok = ntf_eng_write($user_id, array(
        'level' => 0,
        'entered_level_at' => ntf_now(),
        'manual_reset_at' => ntf_now(),
        'quota_used' => 0,
        'quota_week_key' => ntf_week_key(),
    ));
    if ($ok) {
        ntf_admin_log(0, 'engagement_manual_reset', 0, '', 0,
            'بازنشانی دستی توسط کاربر ' . $user_id);
    }
    return $ok;
}

/**
 * بازنشانی توسط مدیر — با ثبت اجباری
 */
function ntf_eng_reset_admin($user_id, $admin_id) {
    $user_id = (int) $user_id;
    $admin_id = (int) $admin_id;
    if ($user_id <= 0 || $admin_id <= 0) return false;
    ntf_eng_ensure($user_id);
    $ok = ntf_eng_write($user_id, array(
        'level' => 0,
        'entered_level_at' => ntf_now(),
        'manual_reset_at' => ntf_now(),
        'quota_used' => 0,
        'quota_week_key' => ntf_week_key(),
    ));
    if ($ok) {
        ntf_admin_log($admin_id, 'engagement_admin_reset', 0, '', 0,
            'بازنشانی سطح برای کاربر ' . $user_id);
    }
    return $ok;
}

/* ================================================================= */
/* سابقهٔ دائمی S1 (§۷.۷)                                            */
/* ================================================================= */

/**
 * وضعیت S1: PENDING | SENT | CONVERTED | EXPIRED
 * تنها منبع حقیقت: joma_ntf_engagement — نه joma_ntf_items.
 */
function ntf_s1_state($user_id) {
    $r = ntf_eng_row($user_id);
    $s = (string) $r['s1_state'];
    if (!in_array($s, array('PENDING', 'SENT', 'CONVERTED', 'EXPIRED'), true)) {
        $s = ($r['s1_sent_at']) ? 'SENT' : 'PENDING';
    }
    return $s;
}

/**
 * آیا S1 مجاز به ارسال است؟
 * هرگز به وجود ردیف در joma_ntf_items تکیه نمی‌کند (§۷.۷.۶).
 *
 * @return bool
 */
function ntf_s1_allowed($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;

    if (ntf_s1_state($user_id) !== 'PENDING') return false;

    $r = ntf_eng_row($user_id);
    if (!empty($r['s1_sent_at'])) return false;      // سد دوم
    if ((int) $r['s1_delivery_count'] > 0) return false;  // سد سوم

    return true;
}

/**
 * ثبت ارسال S1 — بی‌قید و شرط، خارج از پاک‌سازی.
 */
function ntf_s1_mark_sent($user_id, $when = null) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;
    ntf_eng_ensure($user_id);
    $r = ntf_eng_row($user_id);
    $cnt = (int) $r['s1_delivery_count'] + 1;
    return ntf_eng_write($user_id, array(
        's1_sent_at' => ($when ? $when : ntf_now()),
        's1_state'   => 'SENT',
        's1_delivery_count' => $cnt,
    ));
}

/**
 * ثبت ساخت اولین برنامه.
 */
function ntf_s1_mark_converted($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;
    if (ntf_s1_state($user_id) === 'CONVERTED') return true;
    ntf_eng_ensure($user_id);
    return ntf_eng_write($user_id, array(
        's1_state'      => 'CONVERTED',
        's1_outcome_at' => ntf_now(),
    ));
}

/**
 * منقضی‌کردن S1 برای کاربر خیلی قدیمی.
 */
function ntf_s1_mark_expired($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;
    ntf_eng_ensure($user_id);
    return ntf_eng_write($user_id, array('s1_state' => 'EXPIRED'));
}
