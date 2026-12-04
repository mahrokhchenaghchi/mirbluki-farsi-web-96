<?php
/**
 * JOMA — موتور اعلان · لایهٔ زمان (TZ صریح)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۵.۶.۲
 *
 * مشکل واقعی که این فایل حل می‌کند:
 *   jalali_today()  (includes/jalali.php:58)  → date() سرور
 *   joma_now()      (includes/helpers.php:6)  → date() سرور
 * هیچ‌کدام TZ صریح ندارند. اگر سرور UTC باشد، «امروز» جوما از ساعت
 * ۲۰:۳۰ تهران عوض می‌شود.
 *
 * این ماژول **هیچ تابع موجودی را تغییر نمی‌دهد**؛ فقط نسخهٔ TZ-صریح
 * خودش را دارد و موتور اعلان از آن استفاده می‌کند.
 * (الگو گرفته از functions/hammasir.php:151 — D35)
 */

define('NTF_TZ', 'Asia/Tehran');

/**
 * زمان فعلی «به وقت تهران».
 * @return DateTime
 */
function ntf_dt_now() {
    $tz = function_exists('ntf_cfg') ? ntf_cfg('timezone', NTF_TZ) : NTF_TZ;
    try {
        return new DateTime('now', new DateTimeZone($tz));
    } catch (Throwable $e) {
        return new DateTime('now', new DateTimeZone(NTF_TZ));
    }
}

/**
 * زمان فعلی به قالب MySQL (Y-m-d H:i:s) به وقت تهران.
 * @return string
 */
function ntf_now() {
    return ntf_dt_now()->format('Y-m-d H:i:s');
}

/**
 * ساعت فعلی به وقت تهران، به دقیقه از نیمه‌شب (۰..۱۴۳۹).
 * @return int
 */
function ntf_now_minutes() {
    $dt = ntf_dt_now();
    return ((int) $dt->format('G')) * 60 + (int) $dt->format('i');
}

/**
 * تاریخ شمسی امروز به وقت تهران.
 * اگر توابع تبدیل موجود نباشند، به date() سرور برمی‌گردد (fail-open).
 * @return string  مثل 1405-08-02
 */
function ntf_jalali_today() {
    if (!function_exists('gregorian_to_jalali') || !function_exists('jalali_pad')) {
        return date('Y-m-d');
    }
    $dt = ntf_dt_now();
    $p = gregorian_to_jalali((int) $dt->format('Y'), (int) $dt->format('n'), (int) $dt->format('j'));
    return $p[0] . '-' . jalali_pad($p[1]) . '-' . jalali_pad($p[2]);
}

/**
 * کلید هفتهٔ شمسی (شنبه‌محور) با TZ تهران.
 * از jalali_week_start() موجود استفاده می‌کند (§۵.۶.۱).
 * @return string  مثل 1405-08-02
 */
function ntf_week_key() {
    $today = ntf_jalali_today();
    if (function_exists('jalali_week_start')) {
        return jalali_week_start($today);
    }
    return $today; // فallback: روز = هفته (سقف سخت‌گیرانه‌تر می‌شود، نه شل‌تر)
}

/**
 * ساعت «دقیقه از نیمه‌شب» را از رشتهٔ "HH:MM" می‌خواند.
 * @param string $hhmm
 * @param int    $default
 * @return int
 */
function ntf_hhmm_to_minutes($hhmm, $default = 0) {
    if (!is_string($hhmm) || strpos($hhmm, ':') === false) return $default;
    $p = explode(':', $hhmm);
    $h = (int) $p[0];
    $m = isset($p[1]) ? (int) $p[1] : 0;
    if ($h < 0 || $h > 23 || $m < 0 || $m > 59) return $default;
    return $h * 60 + $m;
}

/**
 * آیا الان در ساعات سکوت هستیم؟ (§۵.۵)
 * منطق: پشتیبانی از بازه‌های عبورکننده از نیمه‌شب.
 *
 * @param bool     $ignore  اگر true، همیشه false برمی‌گرداند (برای P5)
 * @return bool
 */
function ntf_in_quiet_hours($ignore = false) {
    if ($ignore) return false;
    if (!ntf_cfg('quiet_enabled', true)) return false;
    $s = ntf_hhmm_to_minutes(ntf_cfg('quiet_start', '23:00'), 1380);
    $e = ntf_hhmm_to_minutes(ntf_cfg('quiet_end', '08:00'), 480);
    if ($s === $e) return false;                 // بازهٔ صفر = غیرفعال
    $n = ntf_now_minutes();
    if ($s < $e) return ($n >= $s && $n < $e);   // داخل همان روز
    return ($n >= $s || $n < $e);                // عبور از نیمه‌شب
}

/**
 * پایان ساعات سکوت به‌عنوان یک datetime کامل (برای DEFER).
 * @return string
 */
function ntf_quiet_end_datetime() {
    $e = ntf_hhmm_to_minutes(ntf_cfg('quiet_end', '08:00'), 480);
    $n = ntf_now_minutes();
    $dt = ntf_dt_now();
    if ($e <= $n && ntf_in_quiet_hours()) {
        $dt->modify('+1 day');   // پایان سکوت فردا صبح است
    }
    $h = (int) floor($e / 60);
    $m = $e % 60;
    $dt->setTime($h, $m, 0);
    return $dt->format('Y-m-d H:i:s');
}

/**
 * فاصلهٔ دقیقه‌ای بین دو datetime مای‌اس‌کیوال.
 * @return int  اگر a > b، منفی برمی‌گرداند.
 */
function ntf_minutes_between($from, $to) {
    if (!$from || !$to) return 0;
    $ta = strtotime($from);
    $tb = strtotime($to);
    if ($ta === false || $tb === false) return 0;
    return (int) round(($tb - $ta) / 60);
}

/**
 * تعداد روزهای شمسی بین دو تاریخ شمسی (b - a).
 * با تقویم شمسی محاسبه می‌شود، نه DATEDIFF میلادی (§۶.۲.۴).
 *
 * @return int|null  null اگر نامعتبر باشد
 */
function ntf_jalali_days_between($a, $b) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $a)) return null;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $b)) return null;
    if (!function_exists('jalali_to_gregorian')) return null;

    $pa = explode('-', $a);
    $pb = explode('-', $b);
    $ga = jalali_to_gregorian((int) $pa[0], (int) $pa[1], (int) $pa[2]);
    $gb = jalali_to_gregorian((int) $pb[0], (int) $pb[1], (int) $pb[2]);
    if (!$ga || !$gb) return null;

    $ta = gmmktime(0, 0, 0, $ga[1], $ga[2], $ga[0]);
    $tb = gmmktime(0, 0, 0, $gb[1], $gb[2], $gb[0]);
    if ($ta === false || $tb === false) return null;
    return (int) round(($tb - $ta) / 86400);
}

/**
 * تاریخ شمسی «n روز پیش» نسبت به امروز تهران.
 * @return string
 */
function ntf_jalali_days_ago($n) {
    $today = ntf_jalali_today();
    $p = explode('-', $today);
    if (count($p) !== 3 || !function_exists('jalali_to_gregorian')) return $today;
    $g = jalali_to_gregorian((int) $p[0], (int) $p[1], (int) $p[2]);
    if (!$g) return $today;
    $ts = gmmktime(0, 0, 0, $g[1], $g[2], $g[0]) - ($n * 86400);
    $j = gregorian_to_jalali((int) gmdate('Y', $ts), (int) gmdate('n', $ts), (int) gmdate('j', $ts));
    return $j[0] . '-' . jalali_pad($j[1]) . '-' . jalali_pad($j[2]);
}
