<?php
/**
 * JOMA — موتور اعلان · ترجیحات کاربر
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۵.۱، §۵.۲
 *
 * طراحی: یک ستون JSON. اگر کاربر ردیف ندارد، **مقادیر پیش‌فرض** اعمال
 * می‌شوند و هیچ ردیفی ساخته نمی‌شود (تا ثبت‌نام‌ها کند نشود).
 */

/**
 * ترجیحات پیش‌فرض — همان ساختار JSON سند §۵.۲.
 * @return array
 */
function ntf_prefs_default() {
    $cats = array();
    foreach (ntf_categories() as $key => $meta) {
        // promo پیش‌فرض خاموش است (§۴.۱)
        $on = ($key !== 'promo');
        $cats[$key] = array('inapp' => $on, 'push' => null);
    }
    return array(
        'version' => 1,
        'master'  => array('inapp' => true, 'push' => false),
        'categories' => $cats,
        'quiet_hours' => array(
            'enabled'  => true,
            'start'    => (string) ntf_cfg('quiet_start', '23:00'),
            'end'      => (string) ntf_cfg('quiet_end', '08:00'),
            'timezone' => NTF_TZ,
        ),
        'hide_brand_icon' => false,
        'guide' => array(
            'dismissed_until' => '',
        ),
    );
}

/**
 * ادغام بازگشتی ساده (پیش‌فرض ← کاربر).
 */
function ntf_array_merge_deep($base, $over) {
    if (!is_array($over)) return $base;
    foreach ($over as $k => $v) {
        if (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
            $base[$k] = ntf_array_merge_deep($base[$k], $v);
        } else {
            $base[$k] = $v;
        }
    }
    return $base;
}

/**
 * ترجیحات کامل یک کاربر (پیش‌فرض + ذخیره‌شده).
 * هرگز خطا نمی‌دهد؛ در خطا، پیش‌فرض برمی‌گرداند.
 *
 * @param int $user_id
 * @return array
 */
function ntf_prefs_get($user_id) {
    $def = ntf_prefs_default();
    $user_id = (int) $user_id;
    if ($user_id <= 0) return $def;

    try {
        if (store_mode() !== 'mysql') return $def;
        $row = joma_query_one('SELECT prefs_json FROM joma_ntf_prefs WHERE user_id = ?', 'i', array($user_id));
        if (!$row || empty($row['prefs_json'])) return $def;
        $saved = json_decode($row['prefs_json'], true);
        if (!is_array($saved)) return $def;
        return ntf_array_merge_deep($def, $saved);
    } catch (Throwable $e) {
        return $def;
    }
}

/**
 * ذخیرهٔ تغییرات ترجیحات.
 * patch با مقدارهای موجود ادغام می‌شود (نه جایگزینی کامل).
 *
 * @param int   $user_id
 * @param array $patch
 * @return bool
 */
function ntf_prefs_set($user_id, $patch) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;
    if (!is_array($patch)) return false;

    try {
        if (store_mode() !== 'mysql') return false;
        $cur = ntf_prefs_get($user_id);
        $merged = ntf_array_merge_deep($cur, $patch);
        $json = json_encode($merged, JSON_UNESCAPED_UNICODE);
        if ($json === false) return false;

        $now = ntf_now();
        $ver = (int) (isset($merged['version']) ? $merged['version'] : 1);
        $ok = joma_exec(
            'INSERT INTO joma_ntf_prefs (user_id, prefs_json, version, updated_at) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE prefs_json = VALUES(prefs_json),
                                     version = VALUES(version),
                                     updated_at = VALUES(updated_at)',
            'isis',
            array($user_id, $json, $ver, $now)
        );
        return (bool) $ok;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * آیا دسته برای این کاربر روشن است؟
 * @param array  $prefs خروجی ntf_prefs_get
 * @param string $category
 * @param string $channel 'inapp' | 'push'
 * @return bool
 */
function ntf_prefs_allows($prefs, $category, $channel = 'inapp') {
    if (!is_array($prefs)) return false;

    // کلید اصلی کانال
    $master = isset($prefs['master'][$channel]) ? $prefs['master'][$channel] : ($channel === 'inapp');
    if ($channel === 'inapp' && !$master) return false;
    if ($channel === 'push' && !$master) return false;

    if (!isset($prefs['categories'][$category])) {
        // دستهٔ ناشناخته ⇒ بسته (محافظه‌کارانه)
        return ($channel === 'inapp');
    }
    $c = $prefs['categories'][$category];
    $v = isset($c[$channel]) ? $c[$channel] : null;

    if ($v === null) {
        // ارث از master
        return (bool) $master;
    }
    return (bool) $v;
}

/**
 * آیا دستهٔ داده‌شده در هیچ کانالی روشن نیست؟
 * (برای لغو اعلان‌های در انتظار هنگام خاموش‌کردن)
 */
function ntf_prefs_category_off($prefs, $category) {
    return !ntf_prefs_allows($prefs, $category, 'inapp')
        && !ntf_prefs_allows($prefs, $category, 'push');
}

/* ================================================================= */
/* روشن/خاموش‌کردن کلید اصلی Push (فاز ۲)                             */
/* ================================================================= */

/**
 * وقتی کاربر مجوز مرورگر می‌دهد و اشتراک ثبت می‌شود.
 *
 * قاعده: اگر کاربر قبلاً دسته‌ای را صریحاً روشن/خاموش کرده، همان می‌ماند.
 * فقط مقادیر «ارث‌بر» (null) از کلید اصلی پیروی می‌کنند.
 * دستهٔ promo هرگز خودکار روشن نمی‌شود (§۴.۱).
 */
function ntf_push_enable_pref($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;

    $cur = ntf_prefs_get($user_id);
    $patch = array(
        'master' => array('push' => true),
        'categories' => array(),
    );

    foreach (ntf_categories() as $key => $meta) {
        $isOnByDefault = ($key !== 'promo');
        $curVal = isset($cur['categories'][$key]['push'])
            ? $cur['categories'][$key]['push'] : null;

        // انتخاب صریح کاربر دست‌نخورده می‌ماند
        if ($curVal === true || $curVal === false) continue;

        // ارث‌بر ⇒ حالا مقدار روشن/خاموش صریح می‌گیرد
        $patch['categories'][$key] = array('push' => $isOnByDefault ? true : false);
    }

    return ntf_prefs_set($user_id, $patch);
}

/**
 * وقتی آخرین دستگاه کاربر لغو می‌شود یا مجوز مرورگر پس گرفته می‌شود.
 * در-App دست‌نخورده می‌ماند — پیام‌ها همچنان در مرکز اعلان می‌رسند.
 */
function ntf_push_disable_pref($user_id) {
    $user_id = (int) $user_id;
    if ($user_id <= 0) return false;
    return ntf_prefs_set($user_id, array('master' => array('push' => false)));
}
