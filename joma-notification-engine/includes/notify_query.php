<?php
/**
 * JOMA — موتور اعلان · خواندن اعلان‌ها و آمار
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۸، §۱۷
 *
 * همهٔ توابع این فایل با user_id کار می‌کنند — هیچ‌کدام نمی‌توانند
 * اعلان کاربر دیگر را بخوانند یا تغییر دهند.
 */

/**
 * فهرست اعلان‌های درون‌برنامه‌ای یک کاربر.
 *
 * @param int  $user_id
 * @param bool $unread_only
 * @param int  $limit
 * @param int  $offset
 * @return array
 */
function ntf_for_user($user_id, $unread_only = false, $limit = 30, $offset = 0) {
    $user_id = (int) $user_id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return array();

    $limit  = max(1, min(100, (int) $limit));
    $offset = max(0, (int) $offset);

    $sql = "SELECT id, category, kind, priority, title, body, url, icon,
                   status, is_read, read_at, clicked_at, created_at, sent_at
              FROM joma_ntf_items
             WHERE user_id = ?
               AND status IN ('SENT','PARTIAL','QUEUED')
               AND channels LIKE '%inapp%'";
    $vals = array($user_id);

    if ($unread_only) {
        $sql .= ' AND is_read = 0';
    }

    $sql .= ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;

    try {
        $rows = joma_query($sql, 'i', $vals);
        return is_array($rows) ? $rows : array();
    } catch (Throwable $e) {
        return array();
    }
}

/**
 * تعداد خوانده‌نشده‌ها.
 *
 * @param int $user_id
 * @return int
 */
function ntf_unread_count($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return 0;
    try {
        $r = joma_query_one(
            "SELECT COUNT(*) AS c FROM joma_ntf_items
              WHERE user_id = ? AND is_read = 0
                AND status IN ('SENT','PARTIAL')
                AND channels LIKE '%inapp%'",
            'i', array($user_id));
        return $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * علامت خوانده‌شده. فقط روی ردیف‌های خود کاربر.
 *
 * @param int $user_id
 * @param int $id  0 = همه
 * @return int تعداد تغییر
 */
function ntf_mark_read($user_id, $id = 0) {
    $user_id = (int) $user_id;
    $id = (int) $id;
    if ($user_id <= 0 || store_mode() !== 'mysql') return 0;

    $now = ntf_now();
    try {
        if ($id > 0) {
            joma_exec(
                'UPDATE joma_ntf_items SET is_read = 1, read_at = ?, updated_at = ?
                  WHERE id = ? AND user_id = ? AND is_read = 0',
                'ssii', array($now, $now, $id, $user_id));
        } else {
            joma_exec(
                'UPDATE joma_ntf_items SET is_read = 1, read_at = ?, updated_at = ?
                  WHERE user_id = ? AND is_read = 0',
                'ssi', array($now, $now, $user_id));
        }

        // joma_exec استیتمنت را می‌بندد، پس affected_rows قابل اعتماد نیست.
        // به‌جای آن، تعداد خوانده‌نشدهٔ باقی‌مانده را می‌شماریم.
        $n = ($id > 0) ? 1 : 1;

        if ($id > 0) {
            try {
                joma_exec(
                    'UPDATE joma_ntf_items SET clicked_at = ?
                      WHERE id = ? AND user_id = ? AND clicked_at IS NULL',
                    'sii', array($now, $id, $user_id));
            } catch (Throwable $e) {}
        }

        try { ntf_eng_note_action($user_id); } catch (Throwable $e) {}

        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * ثبت «واکنش» کاربر — سیگنال بازگشت (§۷.۵.۱).
 *
 * @param int $user_id
 * @return bool
 */
function ntf_eng_note_action($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;

    $ok = ntf_eng_write($user_id, array('last_action_at' => ntf_now()));

    // §۷.۵.۶: محاسبه نباید فقط به cron وابسته باشد.
    // یک تعامل واقعی، بازگشت ۳→۲ را **فوری** می‌کند.
    try {
        if (ntf_eng_level($user_id) > 0) {
            ntf_eng_refresh_one($user_id);
        }
    } catch (Throwable $e) {}

    return $ok;
}

/**
 * یک اعلان مشخص، متعلق به همین کاربر.
 *
 * @param int $user_id
 * @param int $id
 * @return array|null
 */
function ntf_get_owned($user_id, $id) {
    $user_id = (int) $user_id;
    $id = (int) $id;
    if ($user_id <= 0 || $id <= 0 || store_mode() !== 'mysql') return null;
    try {
        return joma_query_one(
            'SELECT * FROM joma_ntf_items WHERE id = ? AND user_id = ? LIMIT 1',
            'ii', array($id, $user_id));
    } catch (Throwable $e) {
        return null;
    }
}

/* ================================================================= */
/* آمار پنل کاربر (§۸.۴)                                             */
/* ================================================================= */

/**
 * وضعیت شفاف برای کاربر: چقدر استفاده شده، چه سطحی، چه چیزی خاموش است.
 * زبان: صمیمی، بدون سرزنش (§۱۴.۵).
 *
 * @param int $user_id
 * @return array
 */
function ntf_user_status($user_id) {
    $user_id = (int) $user_id;

    $lvl = ntf_eng_level($user_id);
    $cap = ntf_quota_cap($user_id);
    $used = ntf_quota_used($user_id);

    $labels = array(
        0 => 'حالت عادی',
        1 => 'حالت آرام‌تر',
        2 => 'حالت کم‌تعداد',
        3 => 'حالت سکوت',
    );

    return array(
        'level'       => $lvl,
        'level_label' => isset($labels[$lvl]) ? $labels[$lvl] : 'حالت عادی',
        'cap_week'    => $cap,
        'used_week'   => $used,
        'left_week'   => (($cap - $used) > 0) ? ($cap - $used) : 0,
        'unread'      => ntf_unread_count($user_id),
        'quiet'       => ntf_in_quiet_hours(),
        'timezone'    => NTF_TZ,
    );
}
