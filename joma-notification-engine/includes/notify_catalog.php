<?php
/**
 * JOMA — موتور اعلان · کاتالوگ (دسته‌ها، گروه‌ها، انواع، متن بی‌خطر)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱.۳، §۴، §۶.۲.۲، §۱۶.۲، §۲۴
 *
 * قاعدهٔ سخت: category **از کاتالوگ** خوانده می‌شود، نه از ورودی.
 * این تنها راه جلوگیری از تزریق دسته و دور زدن سقف است (§۱.۳.۴ قاعدهٔ ۴).
 */

/**
 * دسته‌ها و گروهشان.
 * A = عملیاتی/امنیتی (بدون سقف ترغیبی، بدون تنزل)
 * B = ترغیبی/رفتاری (سقف سخت ۱۲ مشترک، با تنزل)
 * P = تبلیغاتی
 */
function ntf_categories() {
    return array(
        'account'    => array('label' => 'امنیت حساب',   'group' => 'A'),
        'message'    => array('label' => 'پیام',          'group' => 'A'),
        'progress'   => array('label' => 'پیشرفت',        'group' => 'A'),
        'system'     => array('label' => 'اطلاع‌رسانی',   'group' => 'A'),
        'start'      => array('label' => 'شروع',          'group' => 'B'),
        'encourage'  => array('label' => 'همراهی',        'group' => 'B'),
        'motivation' => array('label' => 'تشویق',         'group' => 'B'),
        'reminder'   => array('label' => 'یادآوری',       'group' => 'B'),
        'promo'      => array('label' => 'پیشنهاد',       'group' => 'P'),
    );
}

/**
 * گروه یک دسته. برای دستهٔ ناشناخته ⇐ 'B' (محافظه‌کارانه: مشمول سقف).
 * @param string $category
 * @return string 'A'|'B'|'P'
 */
function ntf_group_of($category) {
    $c = ntf_categories();
    if (isset($c[$category])) return $c[$category]['group'];
    return 'B';   // ناشناخته ⇒ مشمول سقف، نه معاف
}

/**
 * آیا این دسته در سقف ۱۲ شمرده می‌شود؟
 */
function ntf_in_engagement_quota($category) {
    return ntf_group_of($category) === 'B';
}

/**
 * برچسب فارسی دسته.
 */
function ntf_category_label($category) {
    $c = ntf_categories();
    return isset($c[$category]) ? $c[$category]['label'] : $category;
}

/**
 * کاتالوگ انواع اعلان (kind → مشخصات).
 *
 * فیلدها:
 *   category   اجباری — از این‌جا خوانده می‌شود، نه از ورودی
 *   priority   پیش‌فرض
 *   recheck    true = بازبینی وضعیت پیش از ارسال اجباری است (fail-closed)
 *   outcome    true = نتیجه‌اش سنجیده می‌شود (outcome_at)
 *   from_panel آیا مدیر می‌تواند دستی بفرستد؟ (§۱۳.۳)
 *   default_url مسیر مقصد
 *   push_text  متن بی‌خطر برای صفحهٔ قفل (§۱۶.۲) — ثابت، بدون دادهٔ کاربر
 */
function ntf_kinds() {
    return array(

        /* ---------- سناریوهای رفتاری (گروه B) ---------- */
        'start.first_plan' => array(
            'category'    => 'start',
            'priority'    => 3,
            'recheck'     => true,
            'outcome'     => true,
            'from_panel'  => false,
            'default_url' => 'index.php?p=plan',
            'push_text'   => 'جوما: یک قدم کوچک برای شروع آماده است',
        ),
        'reminder.today_log' => array(
            'category'    => 'reminder',
            'priority'    => 3,
            'recheck'     => true,
            'outcome'     => true,
            'from_panel'  => false,
            'default_url' => 'index.php?p=today',
            'push_text'   => 'جوما: یک یادآوری برای امروز داری',
        ),
        'encourage.streak_break' => array(
            'category'    => 'encourage',
            'priority'    => 2,
            'recheck'     => true,
            'outcome'     => true,
            'from_panel'  => false,
            'default_url' => 'index.php?p=dashboard',
            'push_text'   => 'جوما: یک یادداشت کوتاه برایت',
        ),
        'encourage.streak_break_2' => array(
            'category'    => 'encourage',
            'priority'    => 2,
            'recheck'     => true,
            'outcome'     => true,
            'from_panel'  => false,
            'default_url' => 'index.php?p=dashboard',
            'push_text'   => 'جوما: هر وقت آماده بودی، منتظرت هستیم',
        ),
        'motivation.weekly' => array(
            'category'    => 'motivation',
            'priority'    => 1,
            'recheck'     => false,
            'outcome'     => true,
            'from_panel'  => false,
            'default_url' => 'index.php?p=reports',
            'push_text'   => 'جوما: یک خبر تازه دربارهٔ پیشرفتت هست',
        ),

        /* ---------- عملیاتی / امنیتی (گروه A) ---------- */
        'progress.plan_ready' => array(
            'category'    => 'progress',
            'priority'    => 3,
            'recheck'     => true,
            'outcome'     => false,
            'from_panel'  => true,
            'default_url' => 'index.php?p=plan',
            'push_text'   => 'جوما: یک خبر تازه دربارهٔ برنامه‌ات هست',
        ),
        'progress.report_ready' => array(
            'category'    => 'progress',
            'priority'    => 3,
            'recheck'     => false,   // تاریخی است، لغو نمی‌شود (§۱۰.۲.۱.۲)
            'outcome'     => false,
            'from_panel'  => true,
            'default_url' => 'index.php?p=reports',
            'push_text'   => 'جوما: گزارش ماهانه‌ات آماده است',
        ),
        'message.companion' => array(
            'category'    => 'message',
            'priority'    => 4,
            'recheck'     => true,
            'outcome'     => true,
            'from_panel'  => true,
            'default_url' => 'index.php?p=hammasir',
            'push_text'   => 'جوما: یک پیام تازه داری',
        ),
        'account.security' => array(
            'category'    => 'account',
            'priority'    => 5,
            'recheck'     => false,   // امنیتی، هرگز لغو نمی‌شود
            'outcome'     => false,
            'from_panel'  => false,
            'default_url' => 'index.php?p=settings',
            'push_text'   => 'جوما: تغییر امنیتی در حساب تو',
        ),
        'system.notice' => array(
            'category'    => 'system',
            'priority'    => 3,
            'recheck'     => false,
            'outcome'     => false,
            'from_panel'  => true,
            'default_url' => 'index.php?p=dashboard',
            'push_text'   => 'جوما: یک اطلاع‌رسانی کوتاه',
        ),

        /* ---------- تبلیغاتی (گروه P) ---------- */
        'promo.offer' => array(
            'category'    => 'promo',
            'priority'    => 1,
            'recheck'     => false,
            'outcome'     => true,
            'from_panel'  => true,
            'default_url' => 'index.php?p=library',
            'push_text'   => 'جوما: یک پیشنهاد برایت داریم',
        ),
    );
}

/**
 * مشخصات یک نوع اعلان. اگر ناشناخته باشد، null.
 */
function ntf_kind($kind) {
    $k = ntf_kinds();
    return isset($k[$kind]) ? $k[$kind] : null;
}

/**
 * آیا این نوع، بازبینی پیش از ارسال اجباری دارد؟
 * نوع ناشناخته ⇐ **true** (fail-closed: بدون بازبینی نمی‌رود)
 */
function ntf_kind_needs_recheck($kind) {
    $k = ntf_kind($kind);
    if (!$k) return true;                     // ناشناخته ⇒ محافظه‌کارانه
    return !empty($k['recheck']);
}

/**
 * آیا مدیر می‌تواند این نوع را دستی بفرستد؟ (§۱۳.۳)
 */
function ntf_kind_from_panel($kind) {
    $k = ntf_kind($kind);
    return $k ? !empty($k['from_panel']) : false;
}

/**
 * دستهٔ یک نوع اعلان (منبع اصلی دسته — نه ورودی).
 */
function ntf_kind_category($kind) {
    $k = ntf_kind($kind);
    return $k ? $k['category'] : 'system';
}

/* ================================================================= */
/* متن بی‌خطر برای بیرون (§۱۶.۲)                                     */
/* ================================================================= */

/**
 * ساخت متن بی‌خطر برای صفحهٔ قفل.
 * فقط از متن ثابت کاتالوگ استفاده می‌کند — هیچ دادهٔ کاربر در آن نیست.
 *
 * @param string $kind
 * @param string $fallback_title  اگر نوع ناشناخته بود، عنوان کلی استفاده می‌شود
 * @return array ['title'=>..., 'body'=>...]
 */
function ntf_safe_outbound($kind, $fallback_title = 'جوما') {
    $k = ntf_kind($kind);
    $text = ($k && !empty($k['push_text'])) ? $k['push_text'] : 'جوما: یک اعلان تازه داری';

    // سد دفاعی دوم: اگر متن حاوی کلمهٔ حساس بود، به پیش‌فرض برمی‌گردد.
    if (ntf_text_is_unsafe($text)) {
        $text = 'جوما: یک اعلان تازه داری';
    }

    $max = (int) ntf_cfg('safe_text_max_len', 100);
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $max) {
        $text = mb_substr($text, 0, $max, 'UTF-8');
    } elseif (strlen($text) > $max * 3) {
        $text = substr($text, 0, $max);
    }

    // عنوان روی صفحهٔ قفل: همیشه فقط «جوما»
    return array('title' => $fallback_title, 'body' => $text);
}

/**
 * آیا متن، کلمهٔ حساس دارد؟ (لیست سیاه §۱۶.۲)
 * @param string $text
 * @return bool
 */
function ntf_text_is_unsafe($text) {
    $text = (string) $text;
    if ($text === '') return false;
    $list = ntf_cfg('safe_text_blacklist', array());
    if (!is_array($list)) return false;
    $hay = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    foreach ($list as $w) {
        $w = trim((string) $w);
        if ($w === '') continue;
        $needle = function_exists('mb_strtolower') ? mb_strtolower($w, 'UTF-8') : strtolower($w);
        if (mb_strpos($hay, $needle, 0, 'UTF-8') !== false) return true;
    }
    return false;
}
