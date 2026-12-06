<?php
/**
 * JOMA — موتور اعلان · Worker
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۰
 *
 * مسیر اجرا:
 *   cron/cli  → api/notify_cron.php?token=...  → ntf_worker_run()
 *
 * ویژگی‌ها:
 *   · قفل فایل مستقل (نه وابسته به hammasir_with_lock)
 *   · محدودیت زمان — هرگز بیش از worker_max_seconds
 *   · دسته‌ای — هرگز همهٔ ردیف‌ها در یک درخواست
 *   · بازبینی fail-closed پیش از ارسال
 *   · تلاش مجدد ۱۵/۶۰/۱۸۰ دقیقه
 *   · شکست یک ردیف ⇒ بقیه ادامه می‌یابند
 */

/**
 * اجرای یک چرخهٔ worker.
 *
 * @param bool $force   نادیده‌گرفتن قفل (فقط برای تست دستی)
 * @return array آمار
 */
function ntf_worker_run($force = false) {
    $stat = array(
        'ok' => false, 'skipped' => '', 'processed' => 0,
        'sent' => 0, 'cancelled' => 0, 'deferred' => 0, 'failed' => 0,
        'cancelled_push' => 0, 'started_at' => ntf_now(), 'elapsed' => 0,
    );

    if (store_mode() !== 'mysql') { $stat['skipped'] = 'store_not_mysql'; return $stat; }
    if (!ntf_cfg('enabled', true))  { $stat['skipped'] = 'engine_off'; return $stat; }

    $t0 = microtime(true);
    $lockPath = ntf_lock_path();

    if (!$force && !ntf_lock_acquire($lockPath)) {
        $stat['skipped'] = 'locked';
        return $stat;
    }

    // اگر در همین درخواست میرا شویم، قفل باید آزاد شود
    @register_shutdown_function('ntf_lock_release_shutdown');

    try {
        $batch = (int) ntf_cfg('worker_batch', 200);
        $maxSec = (int) ntf_cfg('worker_max_seconds', 20);
        $rowGuard = 0;
        $seen = array();

        // ۱) پاک‌سازی محافظت‌شده (یک‌بار در شب)
        try { ntf_cleanup_tick(); } catch (Throwable $e) {}

        // ۲) پردازش صف
        while (true) {
            if ((microtime(true) - $t0) >= $maxSec) {
                $stat['elapsed'] = (int) round(microtime(true) - $t0);
                break;
            }

            $rows = ntf_queue_fetch(50, $seen);
            if (empty($rows)) break;

            foreach ($rows as $row) {
                if ((microtime(true) - $t0) >= $maxSec) break;

                $seen[] = (int) $row['id'];
                $stat['processed']++;
                $rowGuard++;
                if ($rowGuard > $batch) break;

                try {
                    $r = ntf_process_item($row);
                    if (isset($stat[$r])) $stat[$r]++;
                } catch (Throwable $e) {
                    $stat['failed']++;
                    @error_log('[JOMA NTF] worker item ' . (int) $row['id'] . ': ' . $e->getMessage());
                }
            }

            if ($rowGuard > $batch) break;
        }

    } catch (Throwable $e) {
        $stat['skipped'] = 'exception';
        @error_log('[JOMA NTF] worker: ' . $e->getMessage());
    }

    if (!$force) { try { ntf_lock_release($lockPath); } catch (Throwable $e) {} }

    $stat['ok'] = true;
    $stat['elapsed'] = (int) round(microtime(true) - $t0);
    return $stat;
}

/* ================================================================= */
/* صف                                                                */
/* ================================================================= */

/**
 * واکشی ردیف‌های سررسیدشده — با قفل نرم (next_attempt_at به جلو).
 * دو worker هم‌زمان یک ردیف را برنمی‌دارند چون همه UPDATE می‌کنند
 * و تنها یکی از آن‌ها ردیف را می‌گیرد (شرط status=QUEUED).
 *
 * @param int $limit
 * @return array
 */
function ntf_queue_fetch($limit = 50, array $exclude = array()) {
    $limit = max(1, min(200, (int) $limit));
    $now = ntf_now();

    $notIn = '';
    $types = 'ss';
    $vals  = array($now, $now);

    if (!empty($exclude)) {
        $ids = array();
        foreach ($exclude as $x) {
            $xi = (int) $x;
            if ($xi > 0) $ids[] = $xi;
        }
        if (!empty($ids)) {
            // شناسه‌ها int هستند — تزریق ممکن نیست؛ ولی باز هم اعتبارسنجی شد
            $notIn = ' AND id NOT IN (' . implode(',', $ids) . ')';
        }
    }

    try {
        $rows = joma_query(
            "SELECT * FROM joma_ntf_items
              WHERE status = 'QUEUED'
                AND (scheduled_at IS NULL OR scheduled_at <= ?)
                AND (next_attempt_at IS NULL OR next_attempt_at <= ?)"
              . $notIn . "
              ORDER BY priority DESC, id ASC
              LIMIT " . $limit,
            $types, $vals
        );
    } catch (Throwable $e) {
        return array();
    }
    if (!is_array($rows) || empty($rows)) return array();

    // قفل نرم: پنجرهٔ next_attempt_at را جلو می‌بریم تا این ردیف‌ها در همین
    // اجرا دوباره واکشی نشوند. سطح دوم محافظت، قفل فایل worker است؛
    // سطح سوم، شرط status در UPDATEهای پایانی.
    // (به mysqli_affected_rows تکیه نمی‌کنیم: joma_exec استیتمنت را می‌بندد
    //  و affected_rows بعد از آن قابل اعتماد نیست.)
    $wall = ntf_lock_wall();
    $locked = array();
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        try {
            joma_exec(
                "UPDATE joma_ntf_items SET next_attempt_at = ?
                  WHERE id = ? AND status = 'QUEUED'",
                'si', array($wall, $id));
        } catch (Throwable $e) {}
        $locked[] = $r;
    }
    return $locked;
}

/**
 * ۵ دقیقه بعد — پنجرهٔ قفل نرم.
 */
function ntf_lock_wall() {
    $dt = ntf_dt_now();
    $dt->modify('+' . (int) ntf_cfg('worker_lock_timeout', 5) . ' minutes');
    return $dt->format('Y-m-d H:i:s');
}

/* ================================================================= */
/* پردازش یک ردیف                                                     */
/* ================================================================= */

/**
 * @return string sent|cancelled|deferred|failed|cancelled_push
 */
function ntf_process_item($item) {
    $id      = (int) $item['id'];
    $user_id = (int) $item['user_id'];
    $kind    = (string) $item['kind'];

    /* ---- ۰) وضعیت و انقضا ---- */
    if (!empty($item['expires_at'])) {
        $exp = strtotime($item['expires_at']);
        if ($exp !== false && $exp < time()) {
            ntf_cancel($id, 'EXPIRED', 'expired');
            return 'cancelled';
        }
    }

    /* ---- ۱) کاربر هنوز هست؟ ---- */
    $alive = ntf_user_exists_safe($user_id);
    if ($alive === false) {
        ntf_cancel($id, 'CANCELLED', 'user_gone');
        return 'cancelled';
    }
    // $alive === null ⇒ ادامه می‌دهیم (خطای موقت DB نباید اعلان را بسوزاند)

    /* ---- ۲) ترجیحات هنوز روشن است؟ ---- */
    $category = (string) $item['category'];
    $prefs = ntf_prefs_get($user_id);
    if (ntf_prefs_category_off($prefs, $category) && $category !== 'account') {
        ntf_cancel($id, 'CANCELLED', 'category_off');
        return 'cancelled';
    }

    /* ---- ۳) کانال درخواستی ---- */
    $channels = array_filter(explode(',', (string) $item['channels']));
    $wantPush = in_array('push', $channels, true);
    $wantSms  = in_array('sms', $channels, true);

    /* ---- ۴) بازبینی fail-closed (§۱۰.۲.۱) ---- */
    $rc = ntf_recheck($item);

    if ($rc['ok'] === null) {
        // خطا ⇒ تلاش مجدد، هرگز ارسال
        return ntf_retry_or_defer($item, 'recheck_error');
    }

    if ($rc['ok'] === false) {
        ntf_cancel($id, 'CANCELLED', ($rc['reason'] ? $rc['reason'] : 'state_changed'));
        // پیام همراه: Push لغو شد اما in-app می‌ماند (§۱۰.۲.۱.۴)
        if ($kind === 'message.companion') {
            ntf_mark_inapp_only($id);
            return 'cancelled_push';
        }
        return 'cancelled';
    }

    /* ---- ۵) اگر فقط in-app لازم بود (نباید این‌جا بیاید) ---- */
    if (!$wantPush && !$wantSms) {
        ntf_mark_sent_simple($id);
        return 'sent';
    }

    /* ---- ۶) ارسال واقعی ---- */
    $delivered = false;
    $partial   = false;

    if ($wantPush) {
        $pushRes = ntf_channel_push($item);
        $pushState = isset($pushRes['state']) ? $pushRes['state'] : 'fail';
        $pushCount = isset($pushRes['delivered']) ? (int) $pushRes['delivered'] : 0;

        if ($pushState === 'ok') {
            // delivered=0 یعنی کاربر اشتراک فعالی ندارد — خطا نیست (§۹.۱)
            $delivered = true;
        } elseif ($pushState === 'retry') {
            // خطای موقت سرویس Push — In-App رفته، پس PARTIAL
            $partial = true;
        } else {
            // خطای قطعی (VAPID رد شد، کلید ناخوانا…) — In-App رفته
            $partial = true;
            @error_log('[JOMA NTF] push failed item=#' . (int) $item['id']);
        }
    }

    if ($wantSms) {
        // SMS فعلاً فعال نیست (بستهٔ SMS جداست)
        $partial = true;
    }

    if ($delivered && !$partial) {
        ntf_mark_sent_simple($id);
        return 'sent';
    }

    if ($delivered && $partial) {
        ntf_mark_partial($id);
        return 'sent';
    }

    return ntf_retry_or_defer($item, 'channel_failed');
}

/**
 * تلاش مجدد یا شکست نهایی.
 * @return string deferred|failed
 */
function ntf_retry_or_defer($item, $reason) {
    $id = (int) $item['id'];
    $attempt = (int) (isset($item['retry_count']) ? $item['retry_count'] : 0);
    if ($attempt <= 0) {
        // ستون retry_count نداریم؛ از تعداد ردیف‌های delivery می‌شماریم
        $attempt = ntf_delivery_attempts($id);
    }
    $attempt++;
    $max = (int) ntf_cfg('worker_max_attempts', 3);
    $waits = ntf_cfg('worker_retry_minutes', array(15, 60, 180));
    if (!is_array($waits) || empty($waits)) $waits = array(15, 60, 180);

    if ($attempt >= $max) {
        ntf_cancel($id, 'FAILED', $reason . '_max_attempts');
        return 'failed';
    }

    $idx = min($attempt - 1, count($waits) - 1);
    $dt = ntf_dt_now();
    $dt->modify('+' . (int) $waits[$idx] . ' minutes');
    $when = $dt->format('Y-m-d H:i:s');

    try {
        joma_exec(
            "UPDATE joma_ntf_items
                SET next_attempt_at = ?, updated_at = ?
              WHERE id = ? AND status = 'QUEUED'",
            'ssi', array($when, ntf_now(), $id));
        ntf_delivery_log($id, (int) $item['user_id'], '', 'FAILED', 0, $reason, $attempt, $when);
    } catch (Throwable $e) {}

    return 'deferred';
}

function ntf_delivery_attempts($item_id) {
    try {
        $r = joma_query_one(
            'SELECT COUNT(*) AS c FROM joma_ntf_deliveries WHERE notification_id = ?',
            'i', array((int) $item_id));
        return $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) { return 0; }
}

function ntf_delivery_log($notification_id, $user_id, $channel, $result, $http = 0, $error = '', $attempt = 1, $next = null) {
    try {
        return (bool) joma_exec(
            'INSERT INTO joma_ntf_deliveries
             (notification_id, user_id, subscription_id, channel, result, http_code, error, attempt, next_attempt_at, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            'iiissisiss',
            array((int) $notification_id, (int) $user_id, 0, (string) $channel,
                  (string) $result, (int) $http, ntf_clip($error, 255),
                  (int) $attempt, $next, ntf_now()));
    } catch (Throwable $e) { return false; }
}

/* ================================================================= */
/* کانال Push — در فاز ۲ پر می‌شود                                     */
/* ================================================================= */

/**
 * ارسال Push.
 * فاز ۲: پیاده‌سازی کامل در includes/notify_push.php است (ntf_push_send).
 * اگر آن فایل نباشد یا کلید VAPID تنظیم نشده باشد ⇒ 'ok' با صفر تحویل؛
 * یعنی «کاربر اعلان بیرونی ندارد»، نه «خطا». In-App در هر حال رفته است.
 *
 * @return array ['state'=>'ok'|'retry'|'fail','delivered'=>int]
 */
function ntf_channel_push($item) {
    // اگر ماژول Push هنوز فعال نیست، این یک عدم‌تحویل نیست — فقط نبود مشترک
    if (!function_exists('ntf_push_send')) {
        return array('state' => 'ok', 'delivered' => 0);
    }
    try {
        return ntf_push_send($item);
    } catch (Throwable $e) {
        return array('state' => 'retry', 'delivered' => 0);
    }
}

/* ================================================================= */
/* تغییر وضعیت                                                        */
/* ================================================================= */

function ntf_mark_sent_simple($id) {
    $now = ntf_now();
    try {
        joma_exec(
            "UPDATE joma_ntf_items SET status = 'SENT', sent_at = ?, next_attempt_at = NULL,
                    cancel_reason = '', updated_at = ?
              WHERE id = ? AND status = 'QUEUED'",
            'ssi', array($now, $now, (int) $id));
    } catch (Throwable $e) {}
    return true;
}

function ntf_mark_partial($id) {
    $now = ntf_now();
    try {
        joma_exec(
            "UPDATE joma_ntf_items SET status = 'PARTIAL', sent_at = ?, next_attempt_at = NULL,
                    updated_at = ?
              WHERE id = ? AND status = 'QUEUED'",
            'ssi', array($now, $now, (int) $id));
    } catch (Throwable $e) {}
    return true;
}

function ntf_mark_inapp_only($id) {
    try {
        joma_exec(
            "UPDATE joma_ntf_items SET channels = 'inapp', updated_at = ?
              WHERE id = ? AND status = 'QUEUED'",
            'si', array(ntf_now(), (int) $id));
    } catch (Throwable $e) {}
    return true;
}

/**
 * لغو با دلیل. idempotent.
 */
function ntf_cancel($id, $status, $reason) {
    $status = in_array($status, array('CANCELLED', 'EXPIRED', 'FAILED'), true) ? $status : 'CANCELLED';
    try {
        joma_exec(
            "UPDATE joma_ntf_items
                SET status = ?, cancel_reason = ?, next_attempt_at = NULL, updated_at = ?
              WHERE id = ? AND status = 'QUEUED'",
            'sssi', array($status, ntf_clip($reason, 24), ntf_now(), (int) $id));
    } catch (Throwable $e) {}
    return true;
}

function ntf_user_exists_safe($user_id) {
    try {
        $r = joma_query_one('SELECT id FROM joma_users WHERE id = ? LIMIT 1', 'i', array((int) $user_id));
        return (bool) $r;
    } catch (Throwable $e) { return null; }
}

/* ================================================================= */
/* قفل                                                                */
/* ================================================================= */

function ntf_lock_path() {
    $dir = defined('JOMA_ROOT') ? JOMA_ROOT . '/data' : dirname(__DIR__, 2) . '/data';
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
    return rtrim($dir, '/') . '/ntf_worker.lock';
}

function ntf_lock_acquire($path) {
    try {
        $fp = @fopen($path, 'c');
        if (!$fp) return false;
        if (!@flock($fp, LOCK_EX | LOCK_NB)) { @fclose($fp); return false; }
        @ftruncate($fp, 0);
        @fwrite($fp, (string) getmypid() . ' ' . ntf_now());
        @fflush($fp);
        // دستهٔ فایل را برای آزادسازی نگه می‌داریم
        $GLOBALS['__ntf_lock_fp'] = $fp;
        return true;
    } catch (Throwable $e) { return false; }
}

/**
 * آزادسازی قفل در پایان درخواست (اگر exit یا fatal رخ داد).
 */
function ntf_lock_release_shutdown() {
    try { ntf_lock_release(''); } catch (Throwable $e) {}
}

function ntf_lock_release($path) {
    if (!empty($GLOBALS['__ntf_lock_fp'])) {
        try { @flock($GLOBALS['__ntf_lock_fp'], LOCK_UN); @fclose($GLOBALS['__ntf_lock_fp']); } catch (Throwable $e) {}
        $GLOBALS['__ntf_lock_fp'] = null;
    }
    return true;
}
