<?php
/**
 * JOMA — موتور اعلان · فهرست فایل‌های هر مرحله (برای تفکیک بسته‌ها)
 * =========================================================================
 * چرا این فایل وجود دارد:
 *   مالک پروژه دو بستهٔ مستقل خواست: «اصلاح Push» و «PWA». ولی این دو
 *   در پنج فایل مشترک‌اند (ntf-push.js، lib_install.php، verify-bundle.sh،
 *   notify_settings.php، notify_push_check.php). یعنی نمی‌شود گفت «این
 *   فایل مال کدام بسته است» — همان فایل هر دو را دارد.
 *
 *   راه‌حل: فایل مشترک در **هر دو** بسته هست، با محتوای **یکسان** و
 *   **شناسهٔ یکسان**. نصب‌کننده با مقایسهٔ شناسه می‌فهمد فایل را قبلاً
 *   کدام بسته نوشته و آیا نصب دوباره کاری می‌کند یا نه.
 *
 * قاعده‌های سخت:
 *   · هیچ فایلی از این فهرست، دادهٔ کاربر را نگه نمی‌دارد (نه جدول، نه SQL،
 *     نه config/notify_secrets.php). پس بازگردانی هرگز به داده دست نمی‌زند.
 *   · شناسه‌ها ثابت‌اند. تغییرشان فقط با تغییر محتوای فایل مجاز است.
 */

if (!defined('NTF_SET_VERSION')) {

    /** نسخهٔ این جدول — با هر تغییر واقعی در فایل‌ها بالا می‌رود */
    define('NTF_SET_VERSION', '29.1');

    /**
     * فهرست کامل فایل‌های مرحلهٔ PWA.
     *
     * @return array  مسیر نسبت به ریشهٔ موتور => hash محتوا
     */
    function ntf_set_pwa_files()
    {
        return array(
            // ---- تازه (فقط PWA) ----
            'includes/notify_pwa.php'                   => 'pwa-2',
            /*
             * فاز ۲۸ — تجربهٔ نصب از داخل سایت.
             * این دو فایل «تازهٔ PWA» هستند: به Push کاری ندارند. پس در
             * بستهٔ Push نمی‌آیند و نصب/بازگردانی‌شان Push را لمس نمی‌کند.
             */
            'assets/ntf-install.js'                     => 'pwa-2',
            'assets/ntf-install.css'                    => 'pwa-2',
            /*
             * فاز ۲۹ — اشتراک من (فقط نمایش).
             * این فایل هیچ قابلیتی را قفل نمی‌کند؛ صفحه و منطق خواندن است.
             */
            'includes/notify_sub.php'                   => 'sub-29.1',
            'pages/subscription.php'                    => 'sub-29.1',
            'install/REPORT-PHASE29-FA.txt'             => 'sub-29.1',
            'install/CHECKLIST-FA.md'                   => 'sub-29.1',
            'assets/ntf-manifest.webmanifest'           => 'pwa-1',
            'assets/ntf-icon-192.png'                   => 'pwa-1',
            'assets/ntf-icon-512.png'                   => 'pwa-1',
            'assets/ntf-icon-maskable-192.png'          => 'pwa-1',
            'assets/ntf-icon-maskable-512.png'          => 'pwa-1',
            'assets/ntf-apple-touch-180.png'            => 'pwa-1',

            // ---- مشترک با اصلاح Push (محتوای یکسان، شناسهٔ یکسان) ----
            'assets/ntf-sw.js'                          => 'shared-25.1',
            'assets/ntf-push.js'                        => 'shared-25.1',
            'api/notify_subscribe.php'                  => 'shared-25.1',
            'includes/notify_boot.php'                  => 'shared-25.1',
            'install/lib_install.php'                   => 'shared-25.1',
            'install/verify-bundle.sh'                  => 'shared-25.1',
            'pages/notify_settings.php'                 => 'shared-25.1',
            'pages/notifications.php'                   => 'shared-25.1',
            'pages/admin_notifications.php'             => 'shared-25.1',
            'pages/notify_push_check.php'               => 'shared-25.1',
            'install/README-INSTALL-FA.md'              => 'shared-25.1',
            'includes/notify_set.php'                   => 'shared-25.1',
            'install/GUIDE-PWA-FA.html'                 => 'shared-25.1',
        );
    }

    /**
     * فهرست کامل فایل‌های «اصلاح Push».
     *
     * توجه: این بسته فایل‌های مشترک را **همان‌طور** دارد که بستهٔ PWA دارد.
     * پس ترتیب نصب مهم نیست و نصب هر دو، فایل مشترک را دوباره با همان
     * محتوا می‌نویسد — نه نسخهٔ قدیمی‌تر.
     */
    function ntf_set_push_files()
    {
        return array(
            'assets/ntf-sw.js'                          => 'shared-25.1',
            'assets/ntf-push.js'                        => 'shared-25.1',
            'api/notify_subscribe.php'                  => 'shared-25.1',
            'includes/notify_boot.php'                  => 'shared-25.1',
            'install/lib_install.php'                   => 'shared-25.1',
            'install/verify-bundle.sh'                  => 'shared-25.1',
            'pages/notify_settings.php'                 => 'shared-25.1',
            'pages/notifications.php'                   => 'shared-25.1',
            'pages/admin_notifications.php'             => 'shared-25.1',
            'pages/notify_push_check.php'               => 'shared-25.1',
            'install/README-INSTALL-FA.md'              => 'shared-25.1',
            'includes/notify_set.php'                   => 'shared-25.1',
            'install/GUIDE-PUSH-FA.html'                => 'shared-25.1',
        );
    }

    /**
     * آیا دو فهرست، در فایل‌های مشترک کاملاً یکسان‌اند؟
     * (آزمون ساخت بسته از این استفاده می‌کند — اگر روزی کسی یکی را
     *  عوض کند و دیگری را نه، بسته ساخته نمی‌شود.)
     *
     * @return array  فهرست اختلاف‌ها (خالی = سالم)
     */
    function ntf_set_diff()
    {
        $p = ntf_set_pwa_files();
        $q = ntf_set_push_files();
        $bad = array();
        foreach ($q as $f => $h) {
            if (!isset($p[$f])) {
                $bad[] = $f . ' (در PWA نیست)';
            } elseif ($p[$f] !== $h) {
                $bad[] = $f . ' (شناسه متفاوت: ' . $p[$f] . ' ≠ ' . $h . ')';
            }
        }
        return $bad;
    }

    /**
     * نقشهٔ فایل‌هایی که در **ریشهٔ جوما** می‌نشینند (نه داخل موتور).
     * جدا نگه داشته شده چون بازگردانی‌شان باید با احتیاط باشد: این‌ها
     * در ریشهٔ جوما هستند و حذف ساده‌شان می‌تواند Service Worker را روی
     * دستگاه‌های کاربران بی‌صاحب کند.
     */
    function ntf_set_root_files()
    {
        /*
         * فاز ۲۸ — دو فایل تجربهٔ نصب هم در ریشهٔ جوما می‌نشینند.
         *
         * چرا در این فهرست و نه جای دیگر:
         *   این فهرست دقیقاً می‌گوید «چه چیزی بیرون از پوشهٔ موتور، در
         *   ریشهٔ سایت، نوشته می‌شود». ابزار بررسی بسته از همین می‌فهمد
         *   که نصب، فایل جوما را عوض می‌کند یا نه.
         */
        return array('ntf-sw.js', 'ntf-push.js', 'ntf-install.js', 'ntf-install.css');
    }
}
