<?php
/**
 * JOMA — موتور اعلان · تصویر پیام
 * =========================================================================
 * تصویر عمومی برای پیام‌های کنسول مدیر.
 *
 * تصمیم‌های مالک (تأییدشده):
 *   · تصویرها **عمومی** هستند → پوشهٔ قابل خواندن از وب
 *   · کاربر روی صفحهٔ قفل هم تصویر را ببیند → فیلد image در payload
 *   · آپلود **فقط از کنسول مدیر** — کاربر عادی هیچ راهی به این کد ندارد
 *
 * چرا این فایل جدا است:
 *   امنیت آپلود، شکننده‌ترین قسمت هر قابلیت تصویر است. جدا نگه‌داشتنش
 *   یعنی می‌شود آزمودش بدون دست‌زدن به هیچ صفحه‌ای.
 *
 * قاعدهٔ سخت: **هیچ تغییری در دیتابیس.** مسیر تصویر در ستون icon
 * (varchar 32) جای می‌گیرد، نه ستون تازه.
 */

if (defined('JOMA_NTF_IMAGE_LOADED')) return;
define('JOMA_NTF_IMAGE_LOADED', 1);

/** پوشهٔ تصویرها داخل موتور اعلان. */
function ntf_img_dir() {
    return dirname(__DIR__) . '/assets/upload';
}

/** پوشهٔ دست‌نخوردهٔ موقت (خارج از وب نیست، ولی اجرای کد در آن بسته است). */
function ntf_img_tmp_dir() {
    return dirname(__DIR__) . '/assets/upload/.tmp';
}

/** سقف حجم: ۱ مگابایت. بیشتر از این برای اعلان بی‌معنی است. */
function ntf_img_max_bytes() {
    return 1024 * 1024;
}

/**
 * آیا نام فایل با الگوی امن ما می‌خواند؟
 *
 * ⚠️ طول نام عمداً کوتاه است: ستون icon در joma_ntf_items از نوع
 * varchar(32) است و نام بلندتر **بی‌صدا بریده می‌شد** — آزمون واقعی این
 * را گرفت: درج کامل شکست می‌خورد و هیچ خطایی دیده نمی‌شد.
 *
 * الگو: i<۲۴ hex>.<jpg|png>  →  ۱ + ۲۴ + ۴ = ۲۹ کاراکتر (۲۴ بیت… ۹۶ بیت آنتروپی)
 * با این آنتروپی، حدس‌زدن نام فایل عملاً ناممکن است.
 */
function ntf_img_is_valid_name($name) {
    return (bool) preg_match('/^i[a-f0-9]{24}\.(jpg|png)$/', (string) $name);
}

/**
 * آدرس نسبی برای استفاده در <img> و payload پوش.
 * همیشه با joma-notification-engine/ شروع می‌شود تا از هر صفحه‌ای کار کند.
 */
function ntf_img_rel_url($name) {
    if (!ntf_img_is_valid_name($name)) return '';
    return 'joma-notification-engine/assets/upload/' . $name;
}

/**
 * آدرس تصویر برای نمایش در صفحه.
 *
 * ⚠️ چرا joma_url() مستقیم استفاده نمی‌شود: آن تابع پارامتر joma_sid
 * (شناسهٔ نشست) را به آدرس می‌چسباند. برای تصویر لازم نیست و بدتر،
 * شناسهٔ نشست را در URL پخش می‌کند (خطر نشت از راه Referer).
 */
function ntf_img_page_url($name) {
    $rel = ntf_img_rel_url($name);
    if ($rel === '') return '';
    $u = '';
    try { $u = (string) joma_url($rel); } catch (Throwable $e) { $u = $rel; }
    $u = (string) preg_replace('/([?&])joma_sid=[^&]*(&|$)/', '$1', $u);
    return rtrim(str_replace(array('?&', '&&'), array('?', '&'), $u), '?&');
}

/**
 * آدرس مطلق (برای payload پوش).
 *
 * فیلد image در Web Push باید آدرس کامل باشد؛ مرورگر آن را خودش
 * می‌گیرد و در آن درخواست، کوکی/نشست کاربر **نمی‌رود**. پس تصویر
 * باید عمومی باشد — و همین دلیل تصمیم «عمومی» است.
 */
function ntf_img_abs_url($name) {
    $rel = ntf_img_rel_url($name);
    if ($rel === '') return '';

    $scheme = 'http';
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')) {
        $scheme = 'https';
    }
    $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
    if ($host === '') return '';

    $base = '';
    try {
        // ریشهٔ نصب (مثلاً /joma). joma_url() پارامتر نشست می‌چسباند؛
        // این‌جا عمداً از خودِ مسیر مبنا استفاده می‌کنیم.
        $base = (string) $GLOBALS['JOMA_BASE'];
        $base = (string) preg_replace('/[?&]joma_sid=[^&]*/', '', $base);
        $base = rtrim($base, '/');
    } catch (Throwable $e) { $base = ''; }

    return $scheme . '://' . $host . $base . '/' . $rel;
}

/**
 * بررسی و ذخیرهٔ تصویر آپلودی.
 *
 * @param array  $file  یک عضو از $_FILES
 * @param string $err   پیام خطای فارسی (خروجی)
 * @return array|false  ['name'=>..., 'rel'=>..., 'abs'=>..., 'w'=>.., 'h'=>..]
 *
 * ⚠️ ترتیب بررسی‌ها عمدی است:
 *   ۱) خطای آپلود PHP
 *   ۲) حجم (پیش از هر کاری، تا حافظه نخوریم)
 *   ۳) نوع واقعی با getimagesize — پسوند هیچ ارزشی ندارد
 *   ۴) فقط JPEG و PNG
 *   ۵) نام تصادفی و ذخیره
 */
function ntf_img_store_upload($file, &$err = '') {
    $err = '';

    if (!is_array($file) || !isset($file['error'])) {
        $err = 'فایلی انتخاب نشده است.';
        return false;
    }

    // ۱) خطای آپلود
    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        $map = array(
            UPLOAD_ERR_INI_SIZE   => 'حجم فایل بیش از سقف سرور است.',
            UPLOAD_ERR_FORM_SIZE  => 'حجم فایل بیش از سقف فرم است.',
            UPLOAD_ERR_PARTIAL    => 'آپلود کامل نشد؛ دوباره امتحان کنید.',
            UPLOAD_ERR_NO_FILE    => 'فایلی انتخاب نشده است.',
        );
        $code = (int) $file['error'];
        $err = isset($map[$code]) ? $map[$code] : 'آپلود فایل ممکن نشد.';
        return false;
    }

    $tmp = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        $err = 'فایل معتبر نیست.';
        return false;
    }

    // ۲) حجم
    $size = isset($file['size']) ? (int) $file['size'] : 0;
    if ($size <= 0) {
        $size = (int) @filesize($tmp);
    }
    if ($size <= 0) {
        $err = 'فایل خالی است.';
        return false;
    }
    if ($size > ntf_img_max_bytes()) {
        $err = 'حجم تصویر بیش از ۱ مگابایت است.';
        return false;
    }

    // ۳) نوع واقعی — از بایت‌های فایل، نه از نام یا پسوند
    $info = @getimagesize($tmp);
    if ($info === false || empty($info[0]) || empty($info[1])) {
        $err = 'این فایل تصویر نیست.';
        return false;
    }

    $w = (int) $info[0];
    $h = (int) $info[1];
    $type = isset($info[2]) ? (int) $info[2] : 0;

    // ۴) فقط JPEG و PNG
    $ext = '';
    if ($type === IMAGETYPE_JPEG) {
        $ext = 'jpg';
    } elseif ($type === IMAGETYPE_PNG) {
        $ext = 'png';
    } else {
        $err = 'فقط تصویر JPG یا PNG پذیرفته می‌شود.';
        return false;
    }

    // ابعاد بی‌معنی رد می‌شوند (هم از نظر فنی و هم از نظر سوءاستفاده)
    if ($w < 16 || $h < 16 || $w > 6000 || $h > 6000) {
        $err = 'ابعاد تصویر نامناسب است (حداقل ۱۶×۱۶ و حداکثر ۶۰۰۰×۶۰۰۰).';
        return false;
    }

    // ۵) پوشه
    $dir = ntf_img_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        $err = 'ساخت پوشهٔ تصویر ممکن نشد.';
        return false;
    }
    if (!is_writable($dir)) {
        $err = 'پوشهٔ تصویر قابل نوشتن نیست (مجوز ۷۵۵).';
        return false;
    }

    // ۲۴ کاراکتر hex = ۱۲ بایت آنتروپی → نام در varchar(32) جا می‌شود
    $name = 'i' . bin2hex(random_bytes(12)) . '.' . $ext;
    $dest = $dir . '/' . $name;

    $moved = false;
    if (function_exists('move_uploaded_file')) {
        $moved = @move_uploaded_file($tmp, $dest);
    }
    if (!$moved) {
        $moved = @copy($tmp, $dest);
    }
    if (!$moved || !is_file($dest)) {
        $err = 'ذخیرهٔ تصویر ممکن نشد.';
        return false;
    }

    @chmod($dest, 0644);

    /*
     * بازبینی نهایی: فایل ذخیره‌شده هم باید تصویر باشد.
     * این جلوی حملهٔ «فایل چندشکلی» را می‌گیرد که با پسوند مجاز،
     * محتوای اجرایی دارد.
     */
    $check = @getimagesize($dest);
    if ($check === false) {
        @unlink($dest);
        $err = 'تصویر پس از ذخیره معتبر نبود و پاک شد.';
        return false;
    }

    return array(
        'name' => $name,
        'rel'  => ntf_img_rel_url($name),
        'abs'  => ntf_img_abs_url($name),
        'w'    => $w,
        'h'    => $h,
        'ext'  => $ext,
        'size' => (int) @filesize($dest),
    );
}

/**
 * حذف تصویر با نام معتبر.
 * فقط فایل‌هایی که الگوی امن ما را دارند؛ هیچ مسیر دلخواهی پذیرفته نمی‌شود.
 */
function ntf_img_delete($name) {
    if (!ntf_img_is_valid_name($name)) return false;
    $path = ntf_img_dir() . '/' . $name;
    if (!is_file($path)) return false;
    return @unlink($path);
}

/**
 * فهرست تصویرهای موجود (برای انتخاب در کنسول).
 * فقط ۳۰ تای تازه — بیشتر از این در یک فهرست کشویی بی‌معنی است.
 */
function ntf_img_list($limit = 30) {
    $dir = ntf_img_dir();
    $out = array();
    if (!is_dir($dir)) return $out;

    $files = @scandir($dir);
    if (!is_array($files)) return $out;

    $found = array();
    foreach ($files as $f) {
        if ($f === '.' || $f === '..') continue;
        if (!ntf_img_is_valid_name($f)) continue;
        $found[] = $f;
    }
    // تازه‌ترین اول
    usort($found, function ($a, $b) use ($dir) {
        return @filemtime($dir . '/' . $b) <=> @filemtime($dir . '/' . $a);
    });

    $found = array_slice($found, 0, max(1, (int) $limit));
    foreach ($found as $f) {
        $out[] = array(
            'name' => $f,
            'rel'  => ntf_img_rel_url($f),
            'abs'  => ntf_img_abs_url($f),
        );
    }
    return $out;
}
