<?php
/**
 * جوما — سرویس پیامک اطلاع‌رسانی «پیام جدید» (نسخهٔ ۱.۰)
 * ------------------------------------------------------------------
 * این فایل فقط تابع تعریف می‌کند و به‌تنهایی هیچ کاری انجام نمی‌دهد.
 * هیچ فایل موجودی را تغییر نمی‌دهد؛ هیچ جدول جدیدی نمی‌سازد.
 *
 * قواعد طراحی (هم‌راستا با بقیهٔ کدبیس):
 *  - هیچ خطایی نباید به کاربر برگردد: همه‌چیز در try/catch و با خروجی آرایه.
 *  - اگر تنظیمات نبود یا کلید خالی بود → «خاموش» و بدون ارسال (fail-safe).
 *  - کلید API فقط از فایل config/sms_config.php خوانده می‌شود و هرگز لاگ نمی‌شود.
 *
 * پروایدر: SMS.ir (همان حساب سامانهٔ آزمون)
 *   حالت pattern (پیشنهادی): POST https://api.sms.ir/v1/send/verify
 *   حالت bulk (جایگزین)    : POST https://api.sms.ir/v1/send/bulk
 */

if (!defined('JOMA_SMS_VERSION')) {
    define('JOMA_SMS_VERSION', '1.0');
}

/* ============================================================
 * ۱) تنظیمات
 * ============================================================ */

function joma_sms_defaults() {
    return array(
        'enabled'                 => false,   // برای ارسال واقعی باید true شود
        'provider'                => 'smsir',
        'api_key'                 => '',      // کلید API — خودتان در فایل پر می‌کنید
        'mode'                    => 'pattern', // pattern | bulk
        'line_number'             => 0,        // فقط حالت bulk
        'template_id'             => 0,        // شناسهٔ قالب در SMS.ir
        'template_id_client'      => 0,        // 0 = همان template_id
        'template_id_provider'    => 0,        // 0 = همان template_id
        'template_params'         => array('name' => 'first_name'),
        'text_template'           => '{name} عزیز، در جوما پیام تازه داری. {site}',
        'site_url'                => 'https://joma.mirbolouki.com/index.php?p=hammasir',
        'site_label'              => 'joma.mirbolouki.com',
        'strip_leading_zero'      => false,   // اگر API «شماره نامعتبر» داد، true کنید
        'client_cooldown_minutes' => 30,
        'client_daily_cap'        => 3,
        'provider_window_hours'   => 24,
        'provider_daily_cap'      => 1,
        'send_to_client'          => true,
        'send_to_provider'        => true,
        'log_dir'                 => 'data/logs',
        'web_token'               => '',
        'timeout_seconds'         => 8,
        'ssl_verify'              => true,
        'max_per_run'             => 10,
        'max_seconds_per_run'     => 20,
    );
}

/** خواندن تنظیمات (یک‌بار در هر درخواست) */
function joma_sms_config() {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $cfg = joma_sms_defaults();
    $file = dirname(__FILE__) . '/../config/sms_config.php';
    if (is_file($file)) {
        $loaded = null;
        try {
            $loaded = include $file;
        } catch (Throwable $e) {
            $loaded = null;
        }
        if (is_array($loaded)) {
            foreach ($loaded as $k => $v) {
                $cfg[$k] = $v;
            }
        }
    }
    return $cfg;
}

/** فایل تنظیمات گذاشته شده است؟ (برای نمایش گزینه در تنظیمات کاربر) */
function joma_sms_installed() {
    return is_file(dirname(__FILE__) . '/../config/sms_config.php');
}

/** تنظیمات کلیدی پر شده است؟ (برای پیش‌نمایش، حتی وقتی enabled=false است) */
function joma_sms_configured() {
    $cfg = joma_sms_config();
    if (trim((string) $cfg['api_key']) === '') return false;
    if ((string) $cfg['mode'] === 'bulk') return ((int) $cfg['line_number'] > 0);
    return ((int) $cfg['template_id'] > 0);
}

/** سرویس آمادهٔ ارسال است؟ */
function joma_sms_ready() {
    $cfg = joma_sms_config();
    if (empty($cfg['enabled'])) return false;
    if (trim((string) $cfg['api_key']) === '') return false;
    if ($cfg['mode'] === 'bulk') {
        return ((int) $cfg['line_number'] > 0);
    }
    return ((int) $cfg['template_id'] > 0);
}

/* ============================================================
 * ۲) انبار کلید/مقدار (روی joma_settings موجود — بدون جدول جدید)
 * ============================================================ */

/** حافظهٔ موقت مشترک این درخواست (همان الگوی joma_kv_cache در recovery.php) */
function &joma_sms_kv_cache() {
    static $cache = array();
    return $cache;
}

function joma_sms_kv_get($key) {
    $cache = &joma_sms_kv_cache();
    $key = (string) $key;
    if (array_key_exists($key, $cache)) return $cache[$key];
    if (!function_exists('joma_query_one')) return null;
    $val = null;
    try {
        $row = joma_query_one('SELECT setting_value FROM joma_settings WHERE setting_key = ?', 's', array($key));
        if ($row && isset($row['setting_value'])) $val = (string) $row['setting_value'];
    } catch (Throwable $e) {
        $val = null;
    }
    $cache[$key] = $val;
    return $val;
}

function joma_sms_kv_set($key, $value) {
    if (!function_exists('joma_exec')) return false;
    $key = (string) $key;
    $value = (string) $value;
    try {
        $ok = joma_exec(
            'INSERT INTO joma_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            'ss',
            array($key, $value)
        );
        if ($ok) {
            // هم‌زمان با ذخیره در دیتابیس، حافظهٔ موقت همین درخواست هم به‌روز می‌شود
            $cache = &joma_sms_kv_cache();
            $cache[$key] = $value;
        }
        return (bool) $ok;
    } catch (Throwable $e) {
        return false;
    }
}

/* ============================================================
 * ۳) انتخاب کاربر (خاموش‌کردن پیامک) — پیش‌فرض: روشن
 * ============================================================ */

function joma_sms_optout_key($user_id) {
    return 'sms_optout_' . (int) $user_id;
}

function joma_sms_is_opted_out($user_id) {
    return (joma_sms_kv_get(joma_sms_optout_key($user_id)) === '1');
}

function joma_sms_set_optout($user_id, $opted_out) {
    return joma_sms_kv_set(joma_sms_optout_key($user_id), $opted_out ? '1' : '0');
}

/* ============================================================
 * ۴) ابزارهای کمکی
 * ============================================================ */

/** تبدیل ارقام فارسی/عربی و نرمال‌سازی شمارهٔ موبایل ایران */
function joma_sms_mobile($value) {
    $m = trim((string) $value);
    $m = strtr($m, array(
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ));
    $m = preg_replace('/[^0-9]/', '', $m);
    if (strpos($m, '00') === 0) $m = substr($m, 2);   // 0098... → 98...
    if (strlen($m) === 10 && substr($m, 0, 1) === '9') $m = '0' . $m;
    if (strlen($m) === 12 && substr($m, 0, 2) === '98') $m = '0' . substr($m, 2);
    if (strlen($m) === 13 && substr($m, 0, 3) === '098') $m = '0' . substr($m, 3);
    if (!preg_match('/^09[0-9]{9}$/', $m)) return '';
    return $m;
}

/** ماسک شماره برای لاگ (حریم خصوصی) */
function joma_sms_mask_mobile($mobile) {
    $m = (string) $mobile;
    if (strlen($m) < 7) return '***';
    return substr($m, 0, 4) . '***' . substr($m, -3);
}

function joma_sms_first_name($row) {
    $n = '';
    if (is_array($row)) {
        if (isset($row['first_name']) && trim((string) $row['first_name']) !== '') {
            $n = trim((string) $row['first_name']);
        } elseif (isset($row['username'])) {
            $n = trim((string) $row['username']);
        }
    }
    if ($n === '') $n = 'دوست';
    return $n;
}

/** مقدار یک پارامتر قالب بر اساس منبع تعریف‌شده در تنظیمات */
function joma_sms_param_value($source, $user) {
    $cfg = joma_sms_config();
    $source = (string) $source;
    switch ($source) {
        case 'first_name':
            return joma_sms_first_name($user);
        case 'full_name':
            $a = '';
            $b = '';
            if (is_array($user)) {
                $a = isset($user['first_name']) ? trim((string) $user['first_name']) : '';
                $b = isset($user['last_name']) ? trim((string) $user['last_name']) : '';
            }
            $v = trim($a . ' ' . $b);
            return ($v === '') ? 'دوست' : $v;
        case 'username':
            return (is_array($user) && isset($user['username'])) ? (string) $user['username'] : 'دوست';
        case 'site':
            return (string) $cfg['site_label'];
        case 'site_url':
            return (string) $cfg['site_url'];
        default:
            return $source; // متن ثابت
    }
}

/** متن آماده برای حالت bulk */
function joma_sms_render_text($user) {
    $cfg = joma_sms_config();
    $text = (string) $cfg['text_template'];
    $text = str_replace('{name}', joma_sms_param_value('first_name', $user), $text);
    $text = str_replace('{site}', (string) $cfg['site_label'], $text);
    $text = str_replace('{url}', (string) $cfg['site_url'], $text);
    return $text;
}

/* ============================================================
 * ۵) لاگ
 * ============================================================ */

function joma_sms_log($event, $data = array()) {
    try {
        $cfg = joma_sms_config();
        $dir = dirname(__FILE__) . '/../' . trim((string) $cfg['log_dir'], '/');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (!is_dir($dir)) return false;
        $guard = $dir . '/.htaccess';
        if (!is_file($guard)) {
            @file_put_contents($guard, "Require all denied\n", LOCK_EX);
        }
        $file = $dir . '/sms-' . date('Y-m') . '.log';
        $line = json_encode(
            array('ts' => date('Y-m-d H:i:s'), 'event' => (string) $event, 'data' => $data),
            JSON_UNESCAPED_UNICODE
        );
        if ($line === false) $line = '{"event":"' . $event . '"}';
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** آخرین n خط لاگ (برای ابزار آزمایش) */
function joma_sms_log_tail($lines = 25) {
    $out = array();
    try {
        $cfg = joma_sms_config();
        $dir = dirname(__FILE__) . '/../' . trim((string) $cfg['log_dir'], '/');
        $files = glob($dir . '/sms-*.log');
        if (!$files) return $out;
        rsort($files);
        $file = $files[0];
        if (!is_file($file)) return $out;
        $rows = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$rows) return $out;
        $rows = array_slice($rows, -1 * max(1, (int) $lines));
        foreach ($rows as $r) {
            $j = json_decode($r, true);
            $out[] = is_array($j) ? $j : array('ts' => '', 'event' => 'raw', 'data' => $r);
        }
    } catch (Throwable $e) {
        return $out;
    }
    return $out;
}

/* ============================================================
 * ۶) ارسال HTTP
 * ============================================================ */

function joma_sms_http_json($url, $payload) {
    $cfg = joma_sms_config();
    $timeout = (int) $cfg['timeout_seconds'];
    if ($timeout < 3) $timeout = 3;
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        return array('ok' => false, 'http' => 0, 'body' => '', 'error' => 'ساخت بدنهٔ درخواست ناموفق بود.');
    }
    $headers = array(
        'Content-Type: application/json',
        'Accept: application/json',
        'x-api-key: ' . trim((string) $cfg['api_key']),
    );

    // مسیر اصلی: cURL
    if (function_exists('curl_init')) {
        $ch = @curl_init($url);
        if ($ch !== false) {
            @curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            @curl_setopt($ch, CURLOPT_POST, true);
            @curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            @curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            @curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            @curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            @curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, !empty($cfg['ssl_verify']));
            @curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, !empty($cfg['ssl_verify']) ? 2 : 0);
            $resp = @curl_exec($ch);
            $errno = (int) @curl_errno($ch);
            $err = (string) @curl_error($ch);
            $http = (int) @curl_getinfo($ch, CURLINFO_HTTP_CODE);
            @curl_close($ch);
            if ($errno === 0 && $resp !== false) {
                return array('ok' => ($http >= 200 && $http < 300), 'http' => $http, 'body' => (string) $resp, 'error' => '');
            }
            return array('ok' => false, 'http' => $http, 'body' => '', 'error' => 'cURL: ' . $err . ' (' . $errno . ')');
        }
    }

    // مسیر جایگزین: stream (اگر cURL روی هاست نبود)
    $ctx = @stream_context_create(array(
        'http' => array(
            'method'  => 'POST',
            'header'  => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ),
        'ssl' => array(
            'verify_peer'      => !empty($cfg['ssl_verify']),
            'verify_peer_name' => !empty($cfg['ssl_verify']),
        ),
    ));
    $resp = @file_get_contents($url, false, $ctx);
    $http = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $mm)) $http = (int) $mm[1];
        }
    }
    if ($resp === false) {
        return array('ok' => false, 'http' => $http, 'body' => '', 'error' => 'اتصال به سرویس پیامک برقرار نشد.');
    }
    return array('ok' => ($http >= 200 && $http < 300), 'http' => $http, 'body' => (string) $resp, 'error' => '');
}

/* ============================================================
 * ۷) ارسال پیامک
 * ============================================================ */

/**
 * ارسال یک پیامک.
 * @param string $mobile  شمارهٔ گیرنده (هر قالبی)
 * @param array  $user    ردیف کاربر گیرنده (برای مقادیر پارامترها)
 * @param int    $template_id  شناسهٔ قالب (0 = از تنظیمات)
 * @return array ok|error|detail
 */
function joma_sms_send($mobile, $user, $template_id = 0) {
    $cfg = joma_sms_config();
    $out = array('ok' => false, 'error' => '', 'detail' => array());

    $mob = joma_sms_mobile($mobile);
    if ($mob === '') {
        $out['error'] = 'شمارهٔ موبایل گیرنده معتبر نیست.';
        return $out;
    }
    if (trim((string) $cfg['api_key']) === '') {
        $out['error'] = 'کلید API تنظیم نشده است.';
        return $out;
    }
    if ((string) $cfg['provider'] !== 'smsir') {
        $out['error'] = 'این نسخه فقط SMS.ir را پشتیبانی می‌کند.';
        return $out;
    }

    $api_mobile = $mob;
    if (!empty($cfg['strip_leading_zero'])) {
        $api_mobile = substr($mob, 1); // 9123456789
    }

    if ((string) $cfg['mode'] === 'bulk') {
        $line = (int) $cfg['line_number'];
        if ($line <= 0) {
            $out['error'] = 'شمارهٔ خط ارسال تنظیم نشده است.';
            return $out;
        }
        $payload = array(
            'lineNumber'   => $line,
            'messageText'  => joma_sms_render_text($user),
            'mobiles'      => array($api_mobile),
            'sendDateTime' => null,
        );
        $res = joma_sms_http_json('https://api.sms.ir/v1/send/bulk', $payload);
    } else {
        $tid = (int) $template_id;
        if ($tid <= 0) $tid = (int) $cfg['template_id'];
        if ($tid <= 0) {
            $out['error'] = 'شناسهٔ قالب تنظیم نشده است.';
            return $out;
        }
        $params = array();
        $map = $cfg['template_params'];
        if (is_array($map)) {
            foreach ($map as $pname => $source) {
                $params[] = array(
                    'name'  => (string) $pname,
                    'value' => (string) joma_sms_param_value($source, $user),
                );
            }
        }
        $payload = array(
            'mobile'     => $api_mobile,
            'templateId' => $tid,
            'parameters' => $params,
        );
        $res = joma_sms_http_json('https://api.sms.ir/v1/send/verify', $payload);
    }

    $json = null;
    if (isset($res['body']) && $res['body'] !== '') {
        $json = json_decode($res['body'], true);
    }
    $status = 0;
    $message = '';
    if (is_array($json)) {
        if (isset($json['status'])) $status = (int) $json['status'];
        if (isset($json['message'])) $message = (string) $json['message'];
    }

    $ok = (!empty($res['ok']) && $status === 1);
    $out['ok'] = $ok;
    if (!$ok) {
        if ($message !== '') {
            $out['error'] = $message;
        } elseif (!empty($res['error'])) {
            $out['error'] = $res['error'];
        } else {
            $out['error'] = 'پاسخ ناموفق از سرویس پیامک (HTTP ' . (int) $res['http'] . ').';
        }
    }
    $out['detail'] = array(
        'http'   => isset($res['http']) ? (int) $res['http'] : 0,
        'status' => $status,
        'mode'   => (string) $cfg['mode'],
    );

    joma_sms_log($ok ? 'sent' : 'send_failed', array(
        'to'      => joma_sms_mask_mobile($mob),
        'mode'    => (string) $cfg['mode'],
        'error'   => $ok ? '' : $out['error'],
        'http'    => $out['detail']['http'],
        'status'  => $status,
        'user_id' => (is_array($user) && isset($user['id'])) ? (int) $user['id'] : 0,
    ));

    return $out;
}
