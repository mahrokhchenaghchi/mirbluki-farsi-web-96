<?php
/**
 * جوما — منطق «چه کسی، کِی، پیامک بگیرد» (نسخهٔ ۱.۰)
 * ------------------------------------------------------------------
 * این فایل فقط تابع تعریف می‌کند. هیچ فایل موجودی را تغییر نمی‌دهد،
 * هیچ جدول جدیدی نمی‌سازد و هیچ کوئری‌ای خارج از خواندن/نوشتنِ
 * همان جدول‌های موجود نمی‌زند (joma_hammasir_messages / joma_hammasir_links /
 * joma_users / joma_settings).
 *
 * قاعده‌ها (مطابق تصمیم مالک محصول):
 *  • مشاور ← مراجع : حداکثر یک پیامک در هر «client_cooldown_minutes» (پیش‌فرض ۳۰ دقیقه)
 *                    و حداکثر «client_daily_cap» در روز (پیش‌فرض ۳) برای هر گفتگو.
 *  • مراجع ← مشاور : فقط اگر پیامِ خوانده‌نشده وجود داشته باشد (یعنی مشاور سر نزده)
 *                    و حداکثر «provider_daily_cap» در روز (پیش‌فرض ۱) برای هر مراجع
 *                    و حداقل «provider_window_hours» از پیامک قبلی گذشته باشد (۲۴ ساعت).
 *  • هر کاربر می‌تواند در تنظیمات، پیامک را خاموش کند (پیش‌فرض: روشن).
 *  • پیام‌های قدیمی‌تر از «max_age_hours» (پیش‌فرض ۴۸ ساعت) هرگز پیامک نمی‌شوند.
 *
 * نکتهٔ مهم: اولین اجرا هیچ پیامکی نمی‌فرستد و فقط «نقطهٔ شروع» را ثبت می‌کند
 * تا پیام‌های تاریخی یک‌باره باعث ارسال انبوه نشوند.
 */

if (!defined('JOMA_SMS_NOTIFY_VERSION')) {
    define('JOMA_SMS_NOTIFY_VERSION', '1.0');
}

/* ---------------------------------------------------------------
 * ابزارهای کوچک
 * --------------------------------------------------------------- */

function joma_sms_cfg_int($key, $default) {
    $cfg = joma_sms_config();
    if (!isset($cfg[$key])) return (int) $default;
    return (int) $cfg[$key];
}

function joma_sms_now_str() {
    return date('Y-m-d H:i:s');
}

/** آیا از آخرین زمان ذخیره‌شده، کمتر از $seconds گذشته است؟ */
function joma_sms_is_recent($key, $seconds) {
    $last = joma_sms_kv_get($key);
    if ($last === null || $last === '') return false;
    $ts = strtotime($last);
    if ($ts === false) return false;
    return ((time() - $ts) < (int) $seconds);
}

function joma_sms_bump_day_counter($key) {
    $today = (joma_sms_kv_get($key) === null) ? 0 : (int) joma_sms_kv_get($key);
    joma_sms_kv_set($key, (string) ($today + 1));
    return $today + 1;
}

function joma_sms_day_counter($key) {
    $v = joma_sms_kv_get($key);
    return ($v === null || $v === '') ? 0 : (int) $v;
}

/* ---------------------------------------------------------------
 * پردازش یک پیام
 * --------------------------------------------------------------- */

/**
 * @return array action: sent | would_send | skip | error
 */
function joma_sms_handle_message($msg, $dry = false, &$sent_count = 0) {
    $cfg = joma_sms_config();

    $link_id   = (int) $msg['link_id'];
    $sender    = (int) $msg['sender_user_id'];
    $recipient = (int) $msg['recipient_user_id'];
    $mid       = (int) $msg['id'];

    if ($sender === $recipient) {
        return array('action' => 'skip', 'reason' => 'self');
    }

    // قبلاً برای همین پیام ارسال شده؟
    if (joma_sms_kv_get('sms_msg_' . $mid) === '1') {
        return array('action' => 'skip', 'reason' => 'already');
    }

    // پیام خیلی قدیمی؟
    $max_age = joma_sms_cfg_int('max_age_hours', 48);
    if ($max_age > 0 && !empty($msg['created_at'])) {
        $ts = strtotime((string) $msg['created_at']);
        if ($ts !== false && (time() - $ts) > ($max_age * 3600)) {
            return array('action' => 'skip', 'reason' => 'too_old');
        }
    }

    $link = joma_query_one(
        'SELECT id, provider_user_id, client_user_id, status FROM joma_hammasir_links WHERE id = ?',
        'i',
        array($link_id)
    );
    if (!$link) {
        return array('action' => 'skip', 'reason' => 'no_link');
    }
    if ((string) $link['status'] !== 'ACTIVE') {
        return array('action' => 'skip', 'reason' => 'link_not_active');
    }
    $provider_id = (int) $link['provider_user_id'];
    $client_id   = (int) $link['client_user_id'];

    $is_provider_sender = ($provider_id === $sender);
    $is_client_sender   = ($client_id === $sender);
    if (!$is_provider_sender && !$is_client_sender) {
        return array('action' => 'skip', 'reason' => 'not_party');
    }

    $user = joma_query_one(
        'SELECT id, first_name, last_name, username, phone FROM joma_users WHERE id = ?',
        'i',
        array($recipient)
    );
    if (!$user) {
        return array('action' => 'skip', 'reason' => 'no_user');
    }
    $mobile = joma_sms_mobile(isset($user['phone']) ? $user['phone'] : '');
    if ($mobile === '') {
        return array('action' => 'skip', 'reason' => 'no_mobile');
    }
    if (joma_sms_is_opted_out($recipient)) {
        return array('action' => 'skip', 'reason' => 'opted_out');
    }

    $today = date('Y-m-d');

    if ($is_provider_sender) {
        /* ---------- مشاور → مراجع ---------- */
        if (empty($cfg['send_to_client'])) {
            return array('action' => 'skip', 'reason' => 'disabled_client');
        }
        $cooldown = joma_sms_cfg_int('client_cooldown_minutes', 30);
        $cd_key = 'sms_cd_' . $link_id . '_' . $recipient;
        if ($cooldown > 0 && joma_sms_is_recent($cd_key, $cooldown * 60)) {
            return array('action' => 'skip', 'reason' => 'cooldown');
        }
        $cap = joma_sms_cfg_int('client_daily_cap', 3);
        $day_key = 'sms_day_' . $recipient . '_' . $today;
        if ($cap > 0 && joma_sms_day_counter($day_key) >= $cap) {
            return array('action' => 'skip', 'reason' => 'daily_cap');
        }
        $tid = (int) $cfg['template_id_client'];
        if ($tid <= 0) $tid = (int) $cfg['template_id'];
    } else {
        /* ---------- مراجع → مشاور ---------- */
        if (empty($cfg['send_to_provider'])) {
            return array('action' => 'skip', 'reason' => 'disabled_provider');
        }
        // «سر نزده» = حداقل یک پیام خوانده‌نشده از همین مراجع وجود دارد
        $unread_row = joma_query_one(
            'SELECT COUNT(*) AS c FROM joma_hammasir_messages WHERE link_id = ? AND sender_user_id = ? AND recipient_user_id = ? AND is_read = 0',
            'iii',
            array($link_id, $client_id, $provider_id)
        );
        $unread = 0;
        if ($unread_row && isset($unread_row['c'])) $unread = (int) $unread_row['c'];
        if ($unread < 1) {
            return array('action' => 'skip', 'reason' => 'provider_active');
        }
        $window = joma_sms_cfg_int('provider_window_hours', 24);
        $win_key = 'sms_pw_' . $link_id . '_' . $provider_id;
        if ($window > 0 && joma_sms_is_recent($win_key, $window * 3600)) {
            return array('action' => 'skip', 'reason' => 'window');
        }
        $cap = joma_sms_cfg_int('provider_daily_cap', 1);
        $day_key = 'sms_pd_' . $link_id . '_' . $provider_id . '_' . $today;
        if ($cap > 0 && joma_sms_day_counter($day_key) >= $cap) {
            return array('action' => 'skip', 'reason' => 'daily_cap');
        }
        $tid = (int) $cfg['template_id_provider'];
        if ($tid <= 0) $tid = (int) $cfg['template_id'];
    }

    if ($dry) {
        return array(
            'action' => 'would_send',
            'reason' => '',
            'to'     => joma_sms_mask_mobile($mobile),
            'user_id' => $recipient,
            'name'   => joma_sms_first_name($user),
            'direction' => $is_provider_sender ? 'provider_to_client' : 'client_to_provider',
        );
    }

    $res = joma_sms_send($mobile, $user, $tid);
    if (empty($res['ok'])) {
        return array(
            'action' => 'error',
            'reason' => isset($res['error']) ? (string) $res['error'] : 'unknown',
            'to'     => joma_sms_mask_mobile($mobile),
            'user_id' => $recipient,
        );
    }

    // ثبت وضعیت برای جلوگیری از ارسال تکراری
    $now = joma_sms_now_str();
    joma_sms_kv_set('sms_msg_' . $mid, '1');
    if ($is_provider_sender) {
        joma_sms_kv_set('sms_cd_' . $link_id . '_' . $recipient, $now);
        joma_sms_bump_day_counter($day_key);
    } else {
        joma_sms_kv_set('sms_pw_' . $link_id . '_' . $provider_id, $now);
        joma_sms_bump_day_counter($day_key);
    }
    $sent_count = $sent_count + 1;

    return array(
        'action' => 'sent',
        'reason' => '',
        'to'     => joma_sms_mask_mobile($mobile),
        'user_id' => $recipient,
        'direction' => $is_provider_sender ? 'provider_to_client' : 'client_to_provider',
    );
}

/* ---------------------------------------------------------------
 * پردازش همهٔ پیام‌های تازه
 * --------------------------------------------------------------- */

/**
 * @param array $opts dry_run(bool)
 * @return array گزارش کامل برای نمایش/لاگ
 */
function joma_sms_process($opts = array()) {
    $dry = !empty($opts['dry_run']);
    $cfg = joma_sms_config();

    $report = array(
        'ok'          => true,
        'dry_run'     => $dry,
        'initialized' => false,
        'ready'       => false,
        'cursor'      => 0,
        'scanned'     => 0,
        'sent'        => 0,
        'would_send'  => 0,
        'skipped'     => array(),
        'errors'      => array(),
        'items'       => array(),
        'message'     => '',
    );

    // پیش‌نمایش (dry_run) حتی وقتی سرویس خاموش است هم مجاز است،
    // به شرطی که کلید و شناسهٔ قالب پر شده باشند.
    $__ready = joma_sms_ready();
    $__configured = joma_sms_configured();
    if (!$__ready && !($dry && $__configured)) {
        $report['ok'] = false;
        $report['message'] = 'سرویس پیامک آماده نیست (enabled/کلید API/شناسهٔ قالب را بررسی کنید).';
        return $report;
    }
    $report['ready'] = $__ready;

    // بالاترین شناسهٔ موجود
    $max_row = joma_query_one('SELECT MAX(id) AS m FROM joma_hammasir_messages', '', array());
    $max_id = 0;
    if ($max_row && isset($max_row['m']) && $max_row['m'] !== null) $max_id = (int) $max_row['m'];

    $cursor_raw = joma_sms_kv_get('sms_cursor_id');
    if ($cursor_raw === null) {
        // اولین اجرا: فقط نقطهٔ شروع ثبت می‌شود؛ هیچ پیامکی نمی‌رود
        if (!$dry) {
            joma_sms_kv_set('sms_cursor_id', (string) $max_id);
        }
        joma_sms_log('initialize', array('cursor' => $max_id, 'dry_run' => $dry));
        $report['initialized'] = true;
        $report['cursor'] = $max_id;
        if ($dry) {
            $report['message'] = 'نقطهٔ شروع هنوز ثبت نشده است. در اولین اجرای واقعی ثبت می‌شود و برای پیام‌های قبلی هیچ پیامکی نمی‌رود.';
        } else {
            $report['message'] = 'اولین اجرا: نقطهٔ شروع ثبت شد و هیچ پیامکی ارسال نشد.';
        }
        return $report;
    }

    $cursor = (int) $cursor_raw;
    $report['cursor'] = $cursor;
    if ($max_id <= $cursor) {
        $report['message'] = 'پیام تازه‌ای نیست.';
        return $report;
    }

    $rows = joma_query(
        'SELECT id, link_id, sender_user_id, recipient_user_id, is_read, jalali_date, created_at FROM joma_hammasir_messages WHERE id > ? ORDER BY id ASC LIMIT 100',
        'i',
        array($cursor)
    );
    if (!is_array($rows) || !$rows) {
        $report['message'] = 'پیام تازه‌ای نیست.';
        return $report;
    }

    $max_per_run = joma_sms_cfg_int('max_per_run', 10);
    if ($max_per_run < 1) $max_per_run = 10;

    // سقف زمانی هر اجرا (برای اینکه کرون وب روی هاست‌های اشتراکی قطع نشود)
    $max_seconds = joma_sms_cfg_int('max_seconds_per_run', 20);
    if ($max_seconds < 0) $max_seconds = 0;
    $started_at = microtime(true);

    $last_id = $cursor;
    $sent_here = 0;

    foreach ($rows as $msg) {
        $mid = (int) $msg['id'];
        $last_id = $mid;
        $report['scanned'] = $report['scanned'] + 1;

        if (!$dry && $sent_here >= $max_per_run) {
            // سقف تعداد هر اجرا پر شد؛ بقیه در اجرای بعدی
            $last_id = $mid - 1;
            break;
        }
        if (!$dry && $max_seconds > 0 && (microtime(true) - $started_at) >= $max_seconds) {
            // سقف زمان هر اجرا پر شد؛ بقیه در اجرای بعدی
            $last_id = $mid - 1;
            break;
        }

        $res = joma_sms_handle_message($msg, $dry, $sent_here);

        if ($res['action'] === 'sent') {
            $report['sent'] = $report['sent'] + 1;
            $report['items'][] = array('id' => $mid, 'action' => 'sent', 'to' => isset($res['to']) ? $res['to'] : '', 'direction' => isset($res['direction']) ? $res['direction'] : '');
        } elseif ($res['action'] === 'would_send') {
            $report['would_send'] = $report['would_send'] + 1;
            $report['items'][] = array('id' => $mid, 'action' => 'would_send', 'to' => isset($res['to']) ? $res['to'] : '', 'direction' => isset($res['direction']) ? $res['direction'] : '', 'name' => isset($res['name']) ? $res['name'] : '');
        } elseif ($res['action'] === 'error') {
            $report['errors'][] = array('id' => $mid, 'message' => isset($res['reason']) ? $res['reason'] : '');
        } else {
            $reason = isset($res['reason']) ? (string) $res['reason'] : 'unknown';
            if (!isset($report['skipped'][$reason])) $report['skipped'][$reason] = 0;
            $report['skipped'][$reason] = $report['skipped'][$reason] + 1;
        }
    }

    if (!$dry) {
        joma_sms_kv_set('sms_cursor_id', (string) $last_id);
        $report['cursor'] = $last_id;
    }

    $report['message'] = 'بررسی شد: ' . $report['scanned'] . ' پیام، ارسال: ' . $report['sent'] . '.';
    if ($dry) {
        $report['message'] = 'حالت آزمایشی: ' . $report['would_send'] . ' پیامک ارسال می‌شد (هیچ پیامکی نرفت).';
    }

    if ($report['sent'] > 0 || count($report['errors']) > 0) {
        joma_sms_log('run', array(
            'scanned' => $report['scanned'],
            'sent'    => $report['sent'],
            'errors'  => count($report['errors']),
            'cursor'  => $report['cursor'],
        ));
    }

    return $report;
}

/* ---------------------------------------------------------------
 * وضعیت سرویس (برای ابزار آزمایش/مدیر)
 * --------------------------------------------------------------- */

function joma_sms_status() {
    $cfg = joma_sms_config();
    $key = trim((string) $cfg['api_key']);
    $key_set = ($key !== '');
    $key_hint = '';
    if ($key_set) {
        $key_hint = (strlen($key) > 8) ? (substr($key, 0, 4) . '…' . substr($key, -4)) : 'ثبت‌شده';
    }
    return array(
        'installed'   => joma_sms_installed(),
        'enabled'     => !empty($cfg['enabled']),
        'ready'       => joma_sms_ready(),
        'mode'        => (string) $cfg['mode'],
        'key_set'     => $key_set,
        'key_hint'    => $key_hint,
        'template_id' => (int) $cfg['template_id'],
        'template_client'   => (int) $cfg['template_id_client'],
        'template_provider' => (int) $cfg['template_id_provider'],
        'line_number' => (int) $cfg['line_number'],
        'site'        => (string) $cfg['site_label'],
        'send_to_client'   => !empty($cfg['send_to_client']),
        'send_to_provider' => !empty($cfg['send_to_provider']),
        'cursor'      => joma_sms_kv_get('sms_cursor_id'),
        'web_token_set' => (trim((string) $cfg['web_token']) !== ''),
        'version'     => JOMA_SMS_VERSION,
    );
}
