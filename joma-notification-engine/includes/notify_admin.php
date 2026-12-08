<?php
/**
 * JOMA — موتور اعلان · توابع مدیر
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۳
 *
 * همهٔ کمپین‌ها از ntf_emit عبور می‌کنند — هیچ مسیر میان‌بری وجود ندارد.
 * یعنی سقف، ساعت سکوت، ترجیحات و تنزل روی ارسال مدیر هم اعمال می‌شود.
 * این محدودیت عمدی است (§۱۳.۳ قاعدهٔ ۵).
 */

/**
 * تبدیل «نوع مخاطب» به فهرست شناسه‌های کاربر.
 *
 * @param string $target
 * @return array
 */
function ntf_admin_resolve_target($target, array $args = array()) {
    $ids = array();

    try {
        if ($target === 'me') {
            $u = current_user();
            return $u ? array((int) $u['id']) : array();
        }

        if ($target === 'plan_running') {
            $rows = joma_query(
                "SELECT DISTINCT u.id FROM joma_users u
                   INNER JOIN joma_plans p ON p.user_id = u.id
                  WHERE p.status = 'RUNNING'",
                '', array());
            foreach ((array) $rows as $r) $ids[] = (int) $r['id'];
            return $ids;
        }

        if ($target === 'no_plan') {
            $rows = joma_query(
                'SELECT u.id FROM joma_users u
                  WHERE NOT EXISTS (SELECT 1 FROM joma_plans p WHERE p.user_id = u.id)',
                '', array());
            foreach ((array) $rows as $r) $ids[] = (int) $r['id'];
            return $ids;
        }

        if ($target === 'active_7d') {
            $since = ntf_jalali_days_ago(7);
            $rows = joma_query(
                'SELECT DISTINCT user_id AS id FROM joma_performance_events WHERE performance_date >= ?',
                's', array($since));
            foreach ((array) $rows as $r) $ids[] = (int) $r['id'];
            return $ids;
        }

        // §۱۳.۲ گام ۱: «یک کاربر» — شناسه از ورودی می‌آید، پس فقط عدد مثبت.
        if ($target === 'one_user') {
            $one = isset($args['user_id']) ? (int) $args['user_id'] : 0;
            if ($one > 0) {
                $exists = joma_query_one('SELECT id FROM joma_users WHERE id = ?', 'i', array($one));
                if ($exists) $ids[] = $one;
            }
            return $ids;
        }

        if ($target === 'inactive_14d') {
            $rows = joma_query(
                'SELECT user_id AS id FROM joma_ntf_engagement
                  WHERE last_activity_at IS NOT NULL
                    AND last_activity_at < (NOW() - INTERVAL 14 DAY)',
                '', array());
            foreach ((array) $rows as $r) $ids[] = (int) $r['id'];
            return $ids;
        }

    } catch (Throwable $e) {
        return array();
    }

    return $ids;
}

/**
 * جست‌وجوی کاربر برای انتخاب مخاطب (§۱۳.۲ گام ۱).
 * فقط به مدیر نمایش داده می‌شود؛ فقط فیلدهای لازم برمی‌گردند (بدون ایمیل/تلفن).
 *
 * @param string $q
 * @param int    $limit
 * @return array  [{id, name, username, has_plan}]
 */
function ntf_admin_search_users($q, $limit = 12) {
    $q = trim((string) $q);
    if ($q === '') return array();
    $limit = max(1, min(30, (int) $limit));

    // LIKE با escape: % و _ و بک‌اسلش ورودی نباید وحشی شوند.
    // chr(92) می‌نویسیم تا لایه‌های escape PHP و SQL قاطی نشوند.
    $bs   = chr(92);
    $safe = str_replace(array($bs, '%', '_'), array($bs . $bs, $bs . '%', $bs . '_'), $q);
    $like = '%' . $safe . '%';

    $sql = 'SELECT u.id, u.username, u.first_name, u.last_name,'
         . ' EXISTS(SELECT 1 FROM joma_plans p WHERE p.user_id = u.id) AS has_plan'
         . ' FROM joma_users u'
         . " WHERE u.username LIKE ? ESCAPE '" . $bs . $bs . "'"
         . " OR CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))"
         . " LIKE ? ESCAPE '" . $bs . $bs . "'"
         . ' ORDER BY u.id ASC LIMIT ' . $limit;

    try {
        $rows = joma_query($sql, 'ss', array($like, $like));
    } catch (Throwable $e) {
        return array();
    }

    $out = array();
    foreach ((array) $rows as $r) {
        $name = trim((string) $r['first_name'] . ' ' . (string) $r['last_name']);
        $out[] = array(
            'id'       => (int) $r['id'],
            'name'     => $name !== '' ? $name : (string) $r['username'],
            'username' => (string) $r['username'],
            'has_plan' => !empty($r['has_plan']),
        );
    }
    return $out;
}

/**
 * ساخت کمپین و ارسال از مسیر ntf_emit.
 *
 * @param array $data  kind, title, body, target, user_ids
 * @param int   $admin_id
 * @return array ['ok'=>bool,'error'=>''|string,'created'=>int,'skipped'=>int,'deferred'=>int,'campaign_id'=>int]
 */
function ntf_admin_create_campaign($data, $admin_id) {
    $out = array('ok' => false, 'error' => '', 'created' => 0, 'skipped' => 0, 'deferred' => 0, 'campaign_id' => 0);

    $kind = isset($data['kind']) ? (string) $data['kind'] : '';
    if (!ntf_kind_from_panel($kind)) {
        $out['error'] = 'این نوع از پنل مجاز نیست.';
        return $out;
    }

    $ids = isset($data['user_ids']) && is_array($data['user_ids']) ? $data['user_ids'] : array();
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (empty($ids)) {
        $out['error'] = 'مخاطبی وجود ندارد.';
        return $out;
    }

    // سقف ایمنی: یک کمپین بیش از ۵۰۰۰ مخاطب نمی‌پذیرد
    if (count($ids) > 5000) {
        $out['error'] = 'تعداد مخاطبان بیش از حد مجاز است.';
        return $out;
    }

    $kdef = ntf_kind($kind);
    $category = $kdef['category'];
    $now = ntf_now();

    /* ---------- ثبت کمپین ---------- */
    try {
        joma_exec(
            'INSERT INTO joma_ntf_campaigns
             (title, body, category, priority, url, target_type, target_json,
              target_count, created_count, status, created_by, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,0,?,?,?,?)',
            'sssisssissss',
            array(
                ntf_clip((string) $data['title'], 190),
                ntf_clip((string) $data['body'], 1000),
                $category,
                (int) $kdef['priority'],
                (string) $kdef['default_url'],
                (string) $data['target'],
                json_encode(array('count' => count($ids)), JSON_UNESCAPED_UNICODE),
                count($ids),
                'SENDING',
                (int) $admin_id,
                $now,
                $now,
            ));
        // شناسهٔ کمپین: آخرین کمپین این مدیر در همین لحظه
        $campaign_id = 0;
        $rr = joma_query_one(
            'SELECT id FROM joma_ntf_campaigns WHERE created_by = ? ORDER BY id DESC LIMIT 1',
            'i', array((int) $admin_id));
        if ($rr) $campaign_id = (int) $rr['id'];
    } catch (Throwable $e) {
        $out['error'] = 'ثبت کمپین ناموفق بود.';
        return $out;
    }

    $out['campaign_id'] = $campaign_id;

    /* ---------- ارسال از مسیر سیاست ---------- */
    foreach ($ids as $uid) {
        try {
            $res = ntf_emit($kind, array(
                'user_id'     => (int) $uid,
                'title'       => (string) $data['title'],
                'body'        => (string) $data['body'],
                'source_type' => 'admin',
                'campaign_id' => $campaign_id,
                'created_by'  => (int) $admin_id,
                /*
                 * ⚠️ این‌جا نقطه‌ای بود که Push هرگز درخواست نمی‌شد.
                 * inapp همیشه هست (پیام باید در مرکز اعلان بماند).
                 * push فقط وقتی واقعاً به کاربر می‌رسد که:
                 *   · کاربر اشتراک فعال داشته باشد،
                 *   · کلید اصلی push در ترجیحاتش روشن باشد،
                 *   · ساعت سکوت نباشد.
                 * سیاست (ntf_policy_check) خودش این‌ها را می‌سنجد و اگر
                 * نشد، فقط inapp می‌ماند — پیام از دست نمی‌رود.
                 */
                'channels'    => array('inapp', 'push'),
                /*
                 * تصویر عمومی پیام (اختیاری).
                 * فقط نام معتبر الگوی img_<hex>.<jpg|png> پذیرفته می‌شود —
                 * حتی اگر این مقدار دستکاری شود، نام دلخواه رد می‌شود.
                 * اعتبارسنجی در ntf_img_is_valid_name است.
                 */
                'icon'        => (isset($data['icon_name']) && function_exists('ntf_img_is_valid_name')
                                    && ntf_img_is_valid_name($data['icon_name']))
                                    ? (string) $data['icon_name'] : '',
            ));

            if (!empty($res['accepted'])) {
                if (!empty($res['deferred_until'])) $out['deferred']++;
                else $out['created']++;
            } else {
                $out['skipped']++;
            }
        } catch (Throwable $e) {
            $out['skipped']++;
        }
    }

    /* ---------- بستن کمپین ---------- */
    try {
        joma_exec(
            "UPDATE joma_ntf_campaigns
                SET status = 'DONE', created_count = ?, started_at = ?, finished_at = ?, updated_at = ?
              WHERE id = ?",
            'isssi',
            array((int) $out['created'], $now, ntf_now(), ntf_now(), $campaign_id));
    } catch (Throwable $e) {}

    /* ---------- حسابرسی ---------- */
    ntf_admin_log((int) $admin_id, 'campaign_send', $campaign_id, (string) $data['target'], count($ids),
        'kind=' . $kind . ' · created=' . $out['created'] . ' · skipped=' . $out['skipped']
        . ' · deferred=' . $out['deferred']);

    $out['ok'] = true;
    return $out;
}

/* ================================================================= */
/* آمار                                                               */
/* ================================================================= */

function ntf_admin_stats() {
    $s = array(
        'sent_today' => 0, 'cancelled_today' => 0, 'queued' => 0,
        'unread_total' => 0, 'ignore_rate' => 0,
        // فاز ۲ — وضعیت اعلان بیرونی
        'push_ready' => false, 'push_devices' => 0, 'push_users' => 0,
        'push_ok_today' => 0, 'push_fail_today' => 0, 'push_gone_today' => 0,
    );
    if (store_mode() !== 'mysql') return $s;

    $today = substr(ntf_now(), 0, 10) . ' 00:00:00';

    try {
        $r = joma_query_one(
            "SELECT COUNT(*) AS c FROM joma_ntf_items
              WHERE status IN ('SENT','PARTIAL') AND sent_at >= ?", 's', array($today));
        $s['sent_today'] = $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) {}

    try {
        $r = joma_query_one(
            "SELECT COUNT(*) AS c FROM joma_ntf_items
              WHERE status IN ('CANCELLED','EXPIRED','FAILED') AND updated_at >= ?", 's', array($today));
        $s['cancelled_today'] = $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) {}

    try {
        $r = joma_query_one("SELECT COUNT(*) AS c FROM joma_ntf_items WHERE status = 'QUEUED'", '', array());
        $s['queued'] = $r ? (int) $r['c'] : 0;

        /* ---- فاز ۲: اعلان بیرونی ---- */
        $s['push_ready'] = function_exists('ntf_push_ready') ? (bool) ntf_push_ready() : false;

        $r = joma_query_one(
            "SELECT COUNT(*) AS c FROM joma_ntf_subscriptions WHERE status='ACTIVE'", '', array());
        $s['push_devices'] = $r ? (int) $r['c'] : 0;

        $r = joma_query_one(
            "SELECT COUNT(DISTINCT user_id) AS c FROM joma_ntf_subscriptions WHERE status='ACTIVE'", '', array());
        $s['push_users'] = $r ? (int) $r['c'] : 0;

        $r = joma_query_one(
            "SELECT COUNT(*) AS c FROM joma_ntf_deliveries
              WHERE channel='push' AND created_at >= ?", 's', array($today));
        $s['push_ok_today'] = $r ? (int) $r['c'] : 0;

        $r = joma_query_one(
            "SELECT
               SUM(result='OK')     AS ok,
               SUM(result='FAILED') AS failed,
               SUM(result='GONE')   AS gone
             FROM joma_ntf_deliveries
             WHERE channel='push' AND created_at >= ?", 's', array($today));
        if ($r) {
            $s['push_ok_today']   = (int) $r['ok'];
            $s['push_fail_today'] = (int) $r['failed'];
            $s['push_gone_today'] = (int) $r['gone'];
        }
    } catch (Throwable $e) {}

    try {
        $r = joma_query_one(
            "SELECT COUNT(*) AS c FROM joma_ntf_items
              WHERE is_read = 0 AND status IN ('SENT','PARTIAL')", '', array());
        $s['unread_total'] = $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) {}

    try {
        $since = ntf_dt_now(); $since->modify('-30 days');
        $r = joma_query_one(
            "SELECT COUNT(*) AS sent,
                    SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) AS ign
               FROM joma_ntf_items
              WHERE status IN ('SENT','PARTIAL') AND sent_at >= ?
                AND category IN ('start','encourage','motivation','reminder')",
            's', array($since->format('Y-m-d H:i:s')));
        if ($r && (int) $r['sent'] > 0) {
            $s['ignore_rate'] = (int) round(((int) $r['ign'] * 100) / (int) $r['sent']);
        }
    } catch (Throwable $e) {}

    return $s;
}

/**
 * توزیع سطح تنزل.
 * @return array [0=>n,1=>n,2=>n,3=>n]
 */
function ntf_admin_level_distribution() {
    $out = array(0 => 0, 1 => 0, 2 => 0, 3 => 0);
    if (store_mode() !== 'mysql') return $out;
    try {
        $rows = joma_query('SELECT level, COUNT(*) AS c FROM joma_ntf_engagement GROUP BY level', '', array());
        foreach ((array) $rows as $r) {
            $l = (int) $r['level'];
            if (isset($out[$l])) $out[$l] = (int) $r['c'];
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * آخرین اعلان‌ها.
 */
function ntf_admin_recent($limit = 30) {
    if (store_mode() !== 'mysql') return array();
    $limit = max(1, min(200, (int) $limit));
    try {
        $rows = joma_query(
            'SELECT id, user_id, kind, category, status, cancel_reason, created_at
               FROM joma_ntf_items ORDER BY id DESC LIMIT ' . $limit,
            '', array());
        return is_array($rows) ? $rows : array();
    } catch (Throwable $e) { return array(); }
}

/**
 * کمپین‌های اخیر.
 */
function ntf_admin_campaigns($limit = 20) {
    if (store_mode() !== 'mysql') return array();
    $limit = max(1, min(100, (int) $limit));
    try {
        $rows = joma_query(
            'SELECT id, title, category, target_count, created_count, status, created_at
               FROM joma_ntf_campaigns ORDER BY id DESC LIMIT ' . $limit,
            '', array());
        return is_array($rows) ? $rows : array();
    } catch (Throwable $e) { return array(); }
}

/**
 * پرتعدادترین دریافت‌کنندگان ۳۰ روز — برای بررسی رعایت سقف.
 */
function ntf_admin_crowded_users($limit = 10) {
    if (store_mode() !== 'mysql') return array();
    $limit = max(5, min(50, (int) $limit));
    try {
        $since = ntf_dt_now(); $since->modify('-30 days');
        $rows = joma_query(
            "SELECT user_id, COUNT(*) AS n
               FROM joma_ntf_items
              WHERE status IN ('SENT','PARTIAL') AND sent_at >= ?
              GROUP BY user_id ORDER BY n DESC LIMIT " . $limit,
            's', array($since->format('Y-m-d H:i:s')));
        return is_array($rows) ? $rows : array();
    } catch (Throwable $e) { return array(); }
}

/* ================================================================= */
/* توکن کرون                                                        */
/* ================================================================= */

/**
 * وضعیت توکن کرون — هرگز توکن را در لاگ نمی‌نویسد.
 * @return array ['exists'=>bool,'len'=>int,'preview'=>string]
 */
function ntf_cron_token_status() {
    $t = '';
    try { $t = (string) ntf_kv_get('cron_token', ''); } catch (Throwable $e) { $t = ''; }
    $exists = (strlen($t) >= 32);
    return array(
        'exists'  => $exists,
        'len'     => strlen($t),
        'preview' => $exists ? (substr($t, 0, 6) . '…' . substr($t, -4)) : '',
    );
}

/**
 * تولید توکن تازه. توکن قبلی باطل می‌شود.
 *
 * @param int $admin_id
 * @return string توکن تازه (۶۴ کاراکتر hex)
 */
function ntf_cron_token_generate($admin_id) {
    try {
        $raw = random_bytes(32);
    } catch (Throwable $e) {
        // فallback فقط اگر random_bytes نبود (PHP < 7)
        $raw = hash('sha256', uniqid('', true) . mt_rand(), true);
    }
    $token = bin2hex($raw);   // ۶۴ کاراکتر

    ntf_kv_set('cron_token', $token);
    ntf_kv_set('cron_token_created_at', ntf_now());
    ntf_admin_log((int) $admin_id, 'cron_token_generate', 0, '', 0, 'len=' . strlen($token));

    return $token;
}

/**
 * آدرس کامل endpoint کرون روی همین نصب.
 */
function ntf_cron_url($token = '') {
    $base = '';
    /*
     * ⚠️ باگ واقعی که مالک روی هاست گرفت.
     *
     * پیش از این «api/notify_cron.php» بود، یعنی آدرس <joma>/api/... — ولی
     * فایل واقعاً در <joma>/joma-notification-engine/api/ است. آدرسی که
     * کنسول به کاربر می‌داد به ۴۰۴ می‌خورد و cron هیچ‌وقت کار نمی‌کرد،
     * بدون هیچ پیامی. آدرس درست همان است که در پیامِ خطای خود این فایل
     * نوشته شده بود؛ فقط اینجا از قلم افتاده بود.
     */
    try { $base = joma_url('joma-notification-engine/api/notify_cron.php'); }
    catch (Throwable $e) { $base = 'joma-notification-engine/api/notify_cron.php'; }

    // آدرس مطلق بساز
    $scheme = 'http';
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')) {
        $scheme = 'https';
    }
    $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';

    if ($host !== '' && strpos($base, 'http') !== 0) {
        $base = $scheme . '://' . $host . '/' . ltrim($base, '/');
    }
    /*
     * ⚠️ باگ دوم در همین آدرس: joma_url() یک پارامتر joma_sid به آدرس اضافه
     * می‌کند (نشست، برای وقتی کوکی در دسترس نیست). در cron این پارامتر
     * بی‌فایده است و فقط آدرس را طولانی و کپی‌کردنش را خطاپذیر می‌کند.
     * اینجا حذفش می‌کنیم تا آدرسی که به کاربر نشان داده می‌شود تمیز باشد.
     */
    $base = preg_replace('/([?&])joma_sid=[^&]*(&|$)/', '$1', (string) $base);
    $base = rtrim(str_replace(array('?&', '&&'), array('?', '&'), $base), '?&');

    if ($token !== '') {
        $base .= (strpos($base, '?') === false ? '?' : '&') . 'token=' . urlencode($token);
    }
    return $base;
}
