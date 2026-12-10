<?php
/**
 * JOMA — کتابخانهٔ مشترک نصب موتور اعلان
 * =========================================================================
 * این فایل «مغز» نصب است. دو رابط روی آن سوارند:
 *
 *   ۱) install.php   → خط فرمان (برای کسانی که SSH دارند)
 *   ۲) ../setup.php  → صفحهٔ مرورگر با دکمه (برای همه)
 *
 * چون هر دو از همین یک فایل استفاده می‌کنند، نتیجه‌شان دقیقاً یکی است.
 * این مهم است: اگر منطق دو جا تکرار می‌شد، ممکن بود با هم فرق کنند.
 *
 * قواعد امنیتی که رعایت می‌شود:
 *   · هیچ فایلی بیرون از پوشهٔ جوما نوشته نمی‌شود
 *   · قبل از هر تغییر، نسخهٔ اصلی در _install-backup/ ذخیره می‌شود
 *   · هر تغییر فقط وقتی انجام می‌شود که «نقطهٔ لنگر» دقیقاً یک بار
 *     در فایل وجود داشته باشد؛ صفر یا دو بار ⇒ تغییر انجام نمی‌شود
 *   · پس از تغییر، نحو همهٔ فایل‌ها با PHP واقعی بررسی می‌شود
 *   · اگر بررسی شکست بخورد، همه‌چیز خودکار برمی‌گردد
 *   · اجرای دوباره بی‌خطر است (کاری که شده، تکرار نمی‌شود)
 */

if (!defined('NTF_INSTALL_LIB')) {
    define('NTF_INSTALL_LIB', true);
}
/*
 * ⚠️ این فایل را فقط با `require_once` صدا بزنید، نه `require`.
 * دلیل: تابع‌های سطح بالا پیش از اجرای هر خطی کامپایل می‌شوند؛ پس هیچ
 * گاردی داخل خود فایل نمی‌تواند از «Cannot redeclare» جلوگیری کند.
 * فراخوان‌ها: setup.php، install/install.php، includes/notify_boot.php
 */
define('NTF_MARK', 'JOMA-NTF-BEGIN');

/*
 * فهرست فایل‌های هر بسته (Push / PWA) و شناسهٔ محتوای هر فایل.
 * نصب‌کننده با همین شناسه می‌فهمد فایل را قبلاً کدام بسته نوشته و
 * نصب دوباره کاری می‌کند یا نه.
 */
require_once dirname(__DIR__) . '/includes/notify_set.php';

/**
 * مسیرهای پروژه را از محل همین فایل حساب می‌کند.
 * این فایل در: <joma>/joma-notification-engine/install/lib_install.php
 */
function ntf_paths($rootOverride = null)
{
    if ($rootOverride !== null) {
        $root = rtrim(str_replace('\\', '/', $rootOverride), '/');
    } else {
        $root = dirname(dirname(dirname(__FILE__)));
    }
    $engine = $root . '/joma-notification-engine';
    return array(
        'root'    => $root,
        'engine'  => $engine,
        'backup'  => $engine . '/_install-backup',
        'patches' => $engine . '/patches',
    );
}

/** فایل‌هایی که باید در پوشهٔ جوما باشند */
function ntf_required_joma_files()
{
    return array('index.php', 'includes/bootstrap.php', 'includes/v2_shell.php',
                 'pages/settings.php', 'includes/layout.php');
}

/** فایل‌هایی که باید داخل موتور باشند */
function ntf_required_engine_files()
{
    return array(
        'includes/notify_boot.php',
        'includes/notify_core.php',
        'includes/notify_policy.php',
        'includes/notify_settings_box.php',
        'database/notify-schema.sql',
        'pages/notifications.php',
        'pages/notify_settings.php',
        'pages/admin_notifications.php',
        'pages/notify_preflight.php',
    );
}

/** چهار صفحه‌ای که باید به pages/ جوما کپی شوند */
function ntf_pages_to_copy()
{
    return array(
        'notifications.php',
        'notify_settings.php',
        'admin_notifications.php',
        'notify_preflight.php',
        'notify_push_check.php',
        // router جوما همیشه pages/<p>.php را می‌خواند. پس این صفحه هم
        // باید در pages/ باشد، وگرنه p=setup_push به «خانه» می‌افتد.
        'setup_push.php',
        // فاز ۲۹ — «اشتراک من». همین قاعده: باید در pages/ باشد.
        'subscription.php',
    );
}

/**
 * صفحاتی که **اختیاری** هستند: نبودنشان خطا نیست.
 *
 * ⚠️ چرا این تابع لازم شد — باگ واقعی که در آزمون فاز ۲۹ پیدا شد:
 *
 *   بستهٔ «اصلاح Push» فایل‌های اشتراک را ندارد (عمداً: به Push کاری
 *   ندارد). ولی وقتی «subscription.php» به فهرست بالا اضافه شد،
 *   نصب‌کننده روی نصب Push می‌گفت «منبع پیدا نشد» و بعد کل نصب را
 *   **خودکار برمی‌گرداند**. یعنی کارِ انجام‌شده هم پاک می‌شد و کاربر
 *   می‌دید «هیچ چیز عوض نشد».
 *
 *   راه‌حل: نبودِ این فایل‌ها «رد شو و ادامه بده» است، نه «شکست».
 *   مسیر و آیتم منو هم در همان بلوک JOMA-NTF با is_file() محافظت
 *   شده‌اند، پس مرجع مرده ساخته نمی‌شود.
 */
function ntf_pages_optional()
{
    return array(
        'subscription.php',   // فاز ۲۹ — فقط در بستهٔ PWA هست
    );
}

/**
 * فایل‌هایی که باید در **ریشهٔ جوما** بنشینند، نه در pages/.
 *
 * چرا؟ Service Worker فقط محدودهٔ پوشهٔ خودش و زیرشاخه‌هایش را می‌پوشاند.
 * اگر ntf-sw.js داخل joma-notification-engine/ باشد، اعلان روی بقیهٔ
 * صفحه‌های جوما کار نمی‌کند. پس در ریشه می‌نشیند.
 *
 * @return array [منبع در موتور => مقصد در ریشهٔ جوما]
 */
function ntf_root_assets()
{
    return array(
        'assets/ntf-sw.js'      => 'ntf-sw.js',
        'assets/ntf-push.js'    => 'ntf-push.js',
        /*
         * فاز ۲۸ — دو فایل تجربهٔ نصب.
         *
         * چرا در ریشهٔ جوما و نه در پوشهٔ موتور:
         *   بلوک PATCH-28 در layout.php آدرس‌شان را بدون joma_sid می‌سازد
         *   و از ریشهٔ سایت می‌خواند. اگر داخل پوشهٔ موتور بمانند، آدرس
         *   دو برابر می‌شود و ۴۰۴ می‌دهد.
         */
        'assets/ntf-install.css' => 'ntf-install.css',
        'assets/ntf-install.js'  => 'ntf-install.js',
    );
}

/**
 * جدول تغییرات.
 *
 * هر تغییر سه چیز دارد:
 *   anchor → نقطه‌ای که در فایل فعلی پیدا می‌شود (باید دقیقاً یک بار باشد)
 *   add    → متن تازه
 *   pos    → 'before' | 'after' | 'replace'
 *
 * متن `add` عیناً همان چیزی است که در پچ‌های patches/ هست.
 */
/**
 * مسیرهای این بسته + مسیرهای اختیاریِ **موجود در همین بسته**.
 *
 * ⚠️ چرا لازم شد — باگ واقعی فاز ۲۹:
 *   'subscription' به فهرست routes اضافه شد. بستهٔ «اصلاح Push» صفحهٔ
 *   اشتراک را ندارد، پس نصب‌کننده هر بار می‌دید «مسیر نیست»، خط تازه
 *   می‌نوشت، و در گام کپی صفحه شکست می‌خورد و کل نصب را برمی‌گرداند.
 *   نتیجه: روی نصب Push، هیچ چیزی عوض نمی‌شد.
 *
 *   حالا: مسیر اختیاری فقط وقتی در فهرست می‌آید که فایل‌هایش واقعاً
 *   در همین بسته باشند. بستهٔ PWA ⇒ هست. بستهٔ Push ⇒ نیست، و
 *   نصب‌کننده دنبال چیز ناموجود نمی‌گردد.
 */
/**
 * نشانه‌های بلوک منو — وابسته به بسته.
 * کلید «subscription» فقط در بسته‌ای انتظار می‌رود که صفحه‌اش را دارد.
 */
function ntf_menu_markers()
{
    $m = array("JOMA-NTF-BEGIN — PATCH-4", "notifications");
    $engine = __DIR__ . '/..';
    if (is_file($engine . '/includes/notify_sub.php')
        && is_file($engine . '/pages/subscription.php')) {
        $m[] = "subscription";
    }
    return $m;
}

function ntf_routes_for_bundle(array $base)
{
    $engine = __DIR__ . '/..';
    if (is_file($engine . '/includes/notify_sub.php')
        && is_file($engine . '/pages/subscription.php')) {
        $base[] = 'subscription';
    }
    return $base;
}

function ntf_edits()
{
    $defs = array(
        array(
            'file'   => 'index.php',
            'label'  => 'اجازه‌دادن به پنج آدرس اعلان',
            /*
             * نصب‌های قدیمی‌تر این بلوک را بدون «setup_push» دارند. با
             * این فهرست، نصب‌کننده می‌فهمد کدام خط کم است و فقط همان را
             * اضافه می‌کند — بدون دست‌زدن به بقیهٔ بلوک.
             */
            /*
             * فاز ۲۹: 'subscription' اضافه شد.
             * ⚠️ مسیرهای تازه فقط به همین آرایه اضافه می‌شوند — نصب‌کننده
             * خودش می‌فهمد کدام خط در فایل نیست و فقط همان را می‌نویسد.
             * بلوک موجود دست‌نخورده می‌ماند.
             */
            'routes' => ntf_routes_for_bundle(array('notifications', 'notify_settings', 'admin_notifications', 'notify_preflight', 'setup_push', 'notify_push_check')),
            'anchor' => "    'admin_recovery', // (B1-2) صدور کد بازیابی رمز — فقط مدیر\n);",
            'add'    => "\n// JOMA-NTF-BEGIN — PATCH-1 (§۱۸.۱)\n"
                      . "// پنج مسیر اعلان فقط وقتی مجاز می‌شوند که موتور اعلان روی هاست باشد.\n"
                      . "// با حذف/غیرفعال‌کردن پوشه، رفتار router دقیقاً مثل قبل (بدون این پنج مسیر) می‌شود.\n"
                      . "if (is_file(dirname(__FILE__) . '/joma-notification-engine/includes/notify_boot.php')) {\n"
                      . "    \$allowed[] = 'notifications';        // مرکز اعلان کاربر (§۱۳ / A-00)\n"
                      . "    \$allowed[] = 'notify_settings';      // تنظیمات اعلان کاربر (دسته‌ها + ساعات سکوت)\n"
                      . "    \$allowed[] = 'admin_notifications';  // پنل مدیر (§۱۳.۱ / A-01…A-06)\n"
                      . "    \$allowed[] = 'notify_preflight';     // بررسی سلامت نصب (ابزار مدیر)\n"
                      . "    \$allowed[] = 'setup_push';           // ساخت کلید اعلان بیرونی (فقط مدیر)\n"
                      . "    \$allowed[] = 'notify_push_check';   // تشخیص اعلان (فقط مدیر)\n"
                      . "}\n"
                      . "/*\n"
                      . " * فاز ۲۹ — «اشتراک من».\n"
                      . " * عمداً جدا از بلوک بالا: بستهٔ «اصلاح Push» فایل اشتراک را\n"
                      . " * ندارد. اگر مسیر را باز کنیم ولی صفحه نباشد، router به\n"
                      . " * «خانه» می‌افتد — یعنی لینک مرده. پس مسیر فقط وقتی باز\n"
                      . " * می‌شود که هر دو فایل (منطق + صفحه) سر جایشان باشند.\n"
                      . " */\n"
                      . "if (is_file(dirname(__FILE__) . '/joma-notification-engine/includes/notify_sub.php')\n"
                      . "    && is_file(dirname(__FILE__) . '/joma-notification-engine/pages/subscription.php')) {\n"
                      . "    \$allowed[] = 'subscription';\n"
                      . "} /* 'subscription' — فاز ۲۹؛ اگر نباشد، مسیر بسته می‌ماند */\n"
                      . "// JOMA-NTF-END",
            'pos'    => 'after',
        ),
        array(
            'file'   => 'includes/bootstrap.php',
            'label'  => 'روشن‌کردن موتور هنگام بالا آمدن جوما',
            'anchor' => "require dirname(__FILE__) . '/layout.php';",
            'add'    => "// JOMA-NTF-BEGIN — PATCH-6 (§۱۸.۱)\n"
                      . "\$_joma_ntf = dirname(__FILE__) . '/../joma-notification-engine/includes/notify_boot.php';\n"
                      . "if (is_file(\$_joma_ntf)) {\n"
                      . "    try { require_once \$_joma_ntf; }\n"
                      . "    catch (Throwable \$_joma_ntf_e) { @error_log('[JOMA NTF] boot: ' . \$_joma_ntf_e->getMessage()); }\n"
                      . "}\n"
                      . "unset(\$_joma_ntf, \$_joma_ntf_e);\n"
                      . "// JOMA-NTF-END\n",
            'pos'    => 'before',
        ),
        array(
            'file'   => 'includes/v2_shell.php',
            'label'  => 'افزودن آیتم «اعلان‌ها» به منو',
            'anchor' => "    \$groups['main'] = joma_v2_nav_hide_personal(\$groups['main']);",
            /*
             * ⚠️ چرا نشانهٔ اختصاصی و upgrade لازم شد — باگ واقعی فاز ۲۹:
             *
             *   این پچ قبلاً نشانهٔ عمومی فایل را داشت. وقتی فاز ۲۹ آیتم
             *   «اشتراک من» را به همان بلوک اضافه کرد، نصب‌کننده فقط
             *   «آیتم اعلان‌ها هست» را دید و گفت «قبلاً انجام شده».
             *   نتیجه: مسیر باز شد ولی هیچ آیتمی در منو نیامد — صفحه‌ای
             *   که کاربر نمی‌تواند پیدایش کند.
             *
             *   حالا: اگر بلوک قدیمی است (نشانهٔ «subscrip» را ندارد) با
             *   نسخهٔ تازه عوض می‌شود. بلوک فقط ۱۴ خط است و بازنویسی‌اش
             *   چیزی بیرون از خودش را لمس نمی‌کند.
             */
            'upgrade' => true,
            'tag'     => 'PATCH-4',
            /*
             * نشانه‌ها **وابسته به بسته‌اند**.
             *
             * در بستهٔ PWA بلوک باید «subscription» را هم داشته باشد، وگرنه
             * قدیمی است و به‌روز می‌شود.
             * در بستهٔ Push که صفحهٔ اشتراک را ندارد، انتظار «subscription»
             * نداشتن یعنی هر نصب دوباره بلوک را بازنویسی می‌کند.
             */
            'markers' => ntf_menu_markers(),
            'add'    => "    // JOMA-NTF-BEGIN — PATCH-4 (§۱۸.۱ + فاز ۲۹)\n"
                      . "    // آیتم «اعلان‌ها» فقط اگر موتور اعلان روی هاست نصب شده باشد.\n"
                      . "    // حذف/غیرفعال‌کردن پوشه ⇒ منو دقیقاً به حالت قبل برمی‌گردد.\n"
                      . "    if (is_file(dirname(__FILE__) . '/../joma-notification-engine/includes/notify_boot.php')) {\n"
                      . "        \$groups['more'] = array_slice(\$groups['more'], 0, 4, true)\n"
                      . "            + array('notifications' => array('اعلان‌ها', 'i-bell'))\n"
                      . "            + array_slice(\$groups['more'], 4, null, true);\n"
                      . "        /*\n"
                      . "         * فاز ۲۹ — «اشتراک من».\n"
                      . "         * فقط اگر فایل منطق اشتراک روی هاست باشد. با حذف\n"
                      . "         * پوشهٔ موتور، منو دقیقاً به حالت قبل برمی‌گردد.\n"
                      . "         */\n"
                      . "        if (is_file(dirname(__FILE__) . '/../joma-notification-engine/includes/notify_sub.php')\n"
                      . "            && is_file(dirname(__FILE__) . '/../joma-notification-engine/pages/subscription.php')) {\n"
                      . "            // هر دو فایل لازم‌اند، وگرنه آیتم منو به صفحهٔ ناموجود اشاره می‌کند.\n"
                      . "            // i-cal: آیکون موجود در sprite جوماست (i-card وجود ندارد).\n"
                      . "            \$groups['more'] = array_slice(\$groups['more'], 0, 5, true)\n"
                      . "                + array('subscription' => array('اشتراک من', 'i-cal'))\n"
                      . "                + array_slice(\$groups['more'], 5, null, true);\n"
                      . "        }\n"
                      . "    }\n"
                      . "    // JOMA-NTF-END\n",
            'pos'    => 'before',
        ),
        array(
            'file'   => 'pages/settings.php',
            'label'  => 'جای‌گذاری جعبهٔ تنظیمات در صفحهٔ تنظیمات',
            'anchor' => "  <p class=\"tiny\">اعلان خودکار فعلاً فعال نیست؛ این گزینه فقط انتخاب تو را نگه می‌دارد.</p>",
            'add'    => "  <!-- JOMA-NTF-BEGIN — PATCH-5 (§۱۸.۱) -->\n"
                      . "  <?php\n"
                      . "  \$_ntf_box = dirname(__FILE__) . '/../joma-notification-engine/includes/notify_settings_box.php';\n"
                      . "  if (is_file(\$_ntf_box)) {\n"
                      . "      // موتور نصب است ⇒ متن قدیمی لازم نیست\n"
                      . "      try { require \$_ntf_box; }\n"
                      . "      catch (Throwable \$_e) { @error_log('[JOMA NTF] settings box: ' . \$_e->getMessage()); }\n"
                      . "  } else {\n"
                      . "      // موتور نیست ⇒ متن قبلی دست‌نخورده\n"
                      . "      echo '<p class=\"tiny\">اعلان خودکار فعلاً فعال نیست؛ این گزینه فقط انتخاب تو را نگه می‌دارد.</p>';\n"
                      . "  }\n"
                      . "  unset(\$_ntf_box, \$_e);\n"
                      . "  ?>\n"
                      . "  <!-- JOMA-NTF-END -->",
            'pos'    => 'replace',
        ),
        /*
         * PATCH-7 — لینک manifest در <head>.
         *
         * چرا: در آیفون، Web Push فقط وقتی کار می‌کند که سایت روی صفحهٔ
         * اصلی نصب شده باشد، و «Add to Home Screen» بدون manifest درست
         * رفتار نمی‌کند. این خط فقط در صورت وجود موتور اضافه می‌شود، پس
         * اگر پوشه حذف شود، جوما دقیقاً به حالت قبل برمی‌گردد.
         */
        array(
            'file'   => 'includes/layout.php',
            'label'  => 'افزودن manifest برای نصب روی صفحهٔ اصلی (آیفون)',
            'anchor' => "    echo '<title>' . e(\$title) . ' | جوما</title>';",
            'add'    => "\n    // JOMA-NTF-BEGIN — PATCH-7 (نصب روی صفحهٔ اصلی + آیکون)\n"
                      . "    if (is_file(dirname(__FILE__) . '/../joma-notification-engine/install/lib_install.php')) {\n"
                      . "        /*\n"
                      . "         * چرا این خط‌ها مستقیم ساخته می‌شوند و از joma_url نمی‌آیند؟\n"
                      . "         * joma_url پارامتر joma_sid (شناسهٔ نشست) را به هر آدرس می‌چسباند.\n"
                      . "         * برای فایل ایستا یعنی هر ورود یک آدرس تازه ⇒ آیکون در هر نشست\n"
                      . "         * دوباره دانلود می‌شود و مرورگر آیکون نصب را دوباره می‌سازد.\n"
                      . "         * برای Service Worker بدتر بود (هر نشست یک registration جدا).\n"
                      . "         */\n"
                      . "        \$__ntf_base = rtrim((string) (isset(\$GLOBALS['JOMA_BASE']) ? \$GLOBALS['JOMA_BASE'] : ''), '/');\n"
                      . "        \$__ntf_as = \$__ntf_base . '/joma-notification-engine/assets/';\n"
                      . "        echo '<link rel=\"manifest\" href=\"' . e(\$__ntf_as . 'ntf-manifest.webmanifest') . '\">'\n"
                      . "           . '<link rel=\"icon\" type=\"image/png\" sizes=\"192x192\" href=\"' . e(\$__ntf_as . 'ntf-icon-192.png') . '\">'\n"
                      . "           . '<link rel=\"apple-touch-icon\" sizes=\"180x180\" href=\"' . e(\$__ntf_as . 'ntf-apple-touch-180.png') . '\">'\n"
                      . "           . '<meta name=\"apple-mobile-web-app-capable\" content=\"yes\">'\n"
                      . "           . '<meta name=\"apple-mobile-web-app-title\" content=\"جوما\">';\n"
                      . "    }\n"
                      . "    // JOMA-NTF-END\n",
            'pos'    => 'after',
            /*
             * این پچ «بلوکی» است و در نسخه‌های بعدی عوض شده.
             * upgrade=true یعنی: اگر بلوک قدیمی روی فایل نشسته، با نسخهٔ
             * تازه عوضش کن. نشانه‌ها همان چیزهایی هستند که فقط نسخهٔ تازه
             * دارد — نبودشان یعنی بلوک قدیمی است.
             */
            'upgrade' => true,
            'tag'     => 'PATCH-7',
            'markers' => array(
                "ntf-apple-touch-180.png",       // آیکون آیفون (تازه)
                "apple-mobile-web-app-title",    // عنوان آیفون (تازه)
                // note: «theme-color» نشانهٔ خوبی نیست — خودِ layout.php از قبل
                // یک theme-color دارد؛ وجودش ثابت نمی‌کند بلوک تازه است.
                "joma-notification-engine/assets/", // آدرس بدون joma_sid (تازه)
            ),
        ),
        /*
         * PATCH-28 — جای دکمه و کارت نصب، در «صفحهٔ اصلی».
         *
         * چرا این‌جا و نه در pages/home.php:
         *   صفحهٔ اصلی جوما، هم برای مهمان و هم برای کاربر واردشده، از
         *   مسیر p=home رندر می‌شود و در پوشهٔ pages/ است. ویرایش آن یعنی
         *   جای‌گزینی یک فایل جوما — که مالک پروژه ممنوع کرده.
         *
         * چرا این لنگر:
         *   در head، دقیقاً بعد از مشخص‌شدن نوع صفحه (عمومی/داخل) و پیش از
         *   باز شدن <body>، یک «نقطهٔ تصمیم» یکتاست: خطی که پوستهٔ عمومی
         *   را true می‌کند. برخلاف بستن main که شش بار تکرار می‌شود.
         *
         * چه می‌کند:
         *   ۱) اگر درخواست «صفحهٔ اصلی» بود (p خالی یا home)، کارت نصب را
         *      بالای محتوا چاپ می‌کند.
         *   ۲) همیشه CSS/JS کوچک نصب را بار می‌کند تا دکمهٔ داخل صفحهٔ
         *      تنظیمات اعلان هم کار کند — یک بار در هر صفحه، با شناسهٔ
         *      یکتا (نه با joma_sid).
         *
         * شرط is_file یعنی با حذف پوشهٔ موتور، این بلوک هم بی‌اثر می‌شود.
         */
        array(
            'file'   => 'includes/layout.php',
            'label'  => 'دکمهٔ نصب جوما در صفحهٔ اصلی (فاز ۲۸)',
            'anchor' => "        \$GLOBALS['JOMA_V2_SHELL_PUBLIC'] = true;",
            'add'    => "\n"
                      . "    // JOMA-NTF-BEGIN — PATCH-28 (نصب از داخل سایت)\n"
                      . "    /*\n"
                      . "     * یک بلوک، و فقط یک بار در هر صفحه: CSS/JS نصب را می‌گذارد.\n"
                      . "     * خطای احتمالی گرفته می‌شود تا صفحهٔ کاربر هرگز نشکند —\n"
                      . "     * نصب قابلیت اضافه است، نه شرط باز شدن سایت.\n"
                      . "     */\n"
                      . "    if (is_file(dirname(__FILE__) . '/../joma-notification-engine/includes/notify_pwa.php')) {\n"
                      . "        try {\n"
                      . "            require_once dirname(__FILE__) . '/../joma-notification-engine/includes/notify_pwa.php';\n"
                      . "            if (function_exists('ntf_install_assets')) ntf_install_assets();\n"
                      . "        } catch (Throwable \$e) {\n"
                      . "            error_log('joma install assets skipped: ' . \$e->getMessage());\n"
                      . "        }\n"
                      . "    }\n"
                      . "    // JOMA-NTF-END\n",
            'pos'    => 'before',
            'upgrade' => true,
            'tag'     => 'PATCH-28',
            'needs_pwa' => true,   // در بستهٔ Push نصب نمی‌شود
            /*
             * نشانهٔ اختصاصی همین پچ.
             *
             * ⚠️ چرا لازم است: هر دو پچِ layout.php در یک فایل‌اند. نشانهٔ
             * عمومی فایل (manifest) می‌گوید «یک بلوک اعلان این‌جاست» — نه
             * این‌که «همین پچ نصب شده». بدون این، نصب‌کننده PATCH-28 را
             * ندیده می‌گرفت و می‌نوشت «قبلاً انجام شده» — یعنی دکمهٔ نصب
             * هرگز نمی‌آمد. این باگ در آزمون فاز ۲۸ دیده شد.
             */
            'marker'  => 'PATCH-28',
            'markers' => array("PATCH-28", "ntf_install_assets"),
        ),
    );

    /*
     * نشانهٔ اختصاصی هر پچ.
     *
     * نصب‌کننده با همین نشانه می‌فهمد پچِ بی‌فهرست‌مسیر (مثل PATCH-7) روی
     * فایل نشسته یا نه. نشانهٔ عمومی JOMA-NTF کافی نیست: با چند پچ روی یک
     * فایل، وجود آن چیزی را ثابت نمی‌کند.
     */
    $markers = array(
        'index.php'              => '$allowed[] =',
        'includes/bootstrap.php' => 'notify_boot.php',
        'includes/v2_shell.php'  => "'notifications' => array('اعلان‌ها'",
        'pages/settings.php'     => 'JOMA-NTF-BEGIN',
        'includes/layout.php'    => 'ntf-manifest.webmanifest',
    );
    foreach ($defs as $i => $d) {
        // نشانهٔ اختصاصیِ خودِ پچ مقدم است — وگرنه دو پچ روی یک فایل،
        // همدیگر را «قبلاً انجام شده» جا می‌زنند.
        if (!empty($d['marker'])) continue;
        $defs[$i]['marker'] = isset($markers[$d['file']]) ? $markers[$d['file']] : NTF_MARK;
    }
    return $defs;
}

// ---------------------------------------------------------------------------
// گزارش‌گیری: هر تابع آرایه‌ای از ردیف‌ها برمی‌گرداند
//   array('kind' => 'ok'|'skip'|'warn'|'bad'|'info', 'text' => '...')
// ---------------------------------------------------------------------------

function ntf_row($kind, $text)
{
    return array('kind' => $kind, 'text' => $text);
}

function ntf_count_bad($rows)
{
    $n = 0;
    foreach ($rows as $r) {
        if ($r['kind'] === 'bad') $n++;
    }
    return $n;
}

/**
 * گام ۰ — بررسی این‌که همه‌چیز سر جایش است.
 */
function ntf_check_environment($root = null)
{
    $p = ntf_paths($root);
    $rows = array();

    foreach (ntf_required_joma_files() as $f) {
        if (is_file($p['root'] . '/' . $f)) $rows[] = ntf_row('ok', $f);
        else $rows[] = ntf_row('bad', $f . ' — پیدا نشد (پوشهٔ جوما درست نیست؟)');
    }

    if (!is_dir($p['engine'])) {
        $rows[] = ntf_row('bad', 'پوشهٔ joma-notification-engine پیدا نشد');
        return $rows;
    }
    $rows[] = ntf_row('ok', 'joma-notification-engine');

    foreach (ntf_required_engine_files() as $f) {
        if (file_exists($p['engine'] . '/' . $f)) $rows[] = ntf_row('ok', 'joma-notification-engine/' . $f);
        else $rows[] = ntf_row('bad', 'joma-notification-engine/' . $f . ' — نیست (بسته ناقص است)');
    }

    // اجازهٔ نوشتن
    foreach (ntf_required_joma_files() as $f) {
        $path = $p['root'] . '/' . $f;
        if (is_file($path) && !is_writable($path)) {
            $rows[] = ntf_row('bad', $f . ' قابل نوشتن نیست — مجوز فایل را روی ۶۴۴ بگذارید');
        }
    }
    if (!is_dir($p['root'] . '/pages') || !is_writable($p['root'] . '/pages')) {
        $rows[] = ntf_row('bad', 'پوشهٔ pages/ قابل نوشتن نیست — مجوز را روی ۷۵۵ بگذارید');
    } else {
        $rows[] = ntf_row('ok', 'پوشهٔ pages/ قابل نوشتن است');
    }

    return $rows;
}

/**
 * گام ۱ و ۲ — انجام تغییرات (یا فقط گزارش در حالت check).
 *
 * @return array ردیف‌ها
 */
/**
 * آیا بلوکی که در فایل نشسته، نسخهٔ قدیمی‌تر از بلوک فعلی است؟
 *
 * ⚠️ چرا این تابع لازم شد (باگ واقعی، اندازه‌گیری‌شده):
 *   نصب‌کننده هر فایلی را که نشانگر JOMA-NTF-BEGIN داشت «قبلاً انجام شده»
 *   می‌شمرد. نتیجه: روی سایتی که نسخهٔ قبلی را داشت، هیچ بهبودی در بلوک
 *   اعمال نمی‌شد — نه مسیر تازه، نه آیکون تازه، نه manifest درست.
 *   کاربر بستهٔ تازه را نصب می‌کرد و هیچ چیز عوض نمی‌شد.
 *
 * منطق: اگر **همهٔ** نشانه‌های بلوک تازه در فایل باشند، بلوک به‌روز است.
 * اگر یکی نباشد، بلوک قدیمی است و باید با نسخهٔ تازه عوض شود.
 *
 * فقط وقتی استفاده می‌شود که پچ 'upgrade'=>true داشته باشد؛ بقیهٔ پچ‌ها
 * همان رفتار محافظه‌کارانهٔ قبلی را دارند.
 */
function ntf_block_is_current($src, array $e)
{
    if (empty($e['markers']) || !is_array($e['markers'])) return true;
    foreach ($e['markers'] as $m) {
        if ($m !== '' && strpos($src, $m) === false) return false;
    }
    return true;
}

/**
 * جای‌گزینی یک بلوک JOMA-NTF با نسخهٔ تازه، بدون دست‌زدن به بقیهٔ فایل.
 * بلوک از خط حاوی NTF_MARK-BEGIN تا خط حاوی JOMA-NTF-END عوض می‌شود.
 *
 * @return string|false  متن تازه، یا false اگر ساختار بلوک پیدا نشد
 */
function ntf_block_replace($src, $newBlock, $tag = '')
{
    /*
     * ⚠️ باگ واقعی که همین‌جا بود و رفع شد:
     *   نسخهٔ قبلی همیشه سراغ «PATCH-7» می‌رفت. از فاز ۲۸ دو بلوک مستقل
     *   در layout.php هست؛ اگر بلوک تازه (PATCH-28) به‌روزرسانی می‌شد،
     *   این تابع بلوک PATCH-7 را پیدا می‌کرد و با متن تازه عوض می‌کرد —
     *   یعنی پچ manifest پاک می‌شد و آیفون دیگر نصب نمی‌شد.
     *   حالا صریحاً برچسب بلوک را می‌گیرد.
     */
    $needle = ($tag !== '') ? (NTF_MARK . ' — ' . $tag) : NTF_MARK;
    $bStart = strpos($src, $needle);
    if ($bStart === false) return false;

    /*
     * ⚠️ باگ سوم که همین‌جا بود و در آزمون فاز ۲۸ دیده شد:
     *
     *   strpos نشانگر «JOMA-NTF-BEGIN» را پیدا می‌کند، که بعد از «// »
     *   در همان خط است. اگر از همان نقطه ببریم، «    // » اولِ خطِ
     *   قدیمی در فایل جا می‌ماند و بلوک تازه زیرش می‌نشیند:
     *
     *       //                    ← ته‌ماندهٔ خط قدیمی
     *       // JOMA-NTF-BEGIN — … ← بلوک تازه
     *
     *   نتیجه: هر بار به‌روزرسانی، یک خط زائد. روی سایت مالک پروژه
     *   همین اتفاق افتاده بود و بعداً بازگردانی نمی‌توانست پاکش کند.
     *
     *   درست: از **ابتدای همان خط** ببر، و «\n» اولِ بلوک تازه را
     *   بردار تا خط خالی اضافه هم نیاید.
     */
    $nlPrev = strrpos(substr($src, 0, $bStart), "\n");
    $bStart = ($nlPrev === false) ? 0 : $nlPrev + 1;
    if (substr($newBlock, 0, 1) === "\n") $newBlock = substr($newBlock, 1);

    $bEnd = strpos($src, '// JOMA-NTF-END', $bStart);
    if ($bEnd === false) return false;
    $bEnd += strlen('// JOMA-NTF-END');
    // تا انتهای همان خط، تا خط خالی جا نماند
    $nl = strpos($src, "\n", $bEnd);
    if ($nl !== false) $bEnd = $nl + 1;

    return substr($src, 0, $bStart) . $newBlock . substr($src, $bEnd);
}

/**
 * بازیابی فایل موتور از پشتیبان «بازگردانی PWA».
 * =====================================================================
 * چرا این تابع لازم شد — باگ واقعی که در آزمون فاز ۲۸ دیده شد:
 *   `ntf_pwa_revert()` فایل‌های اختصاصی PWA را از پوشهٔ موتور حذف می‌کند
 *   (که درست است: «برداشتن مرحلهٔ PWA» یعنی واقعاً برداشته شود). ولی نسخهٔ
 *   پشتیبان را در `_pwa-revert/` نگه می‌دارد.
 *   نتیجه: اگر مالک پروژه بعد از بازگردانی، دوباره نصب را بزند، نصب‌کننده
 *   دنبال `assets/ntf-install.js` می‌گردد، پیدایش نمی‌کند و می‌نویسد
 *   «منبع پیدا نشد» — نصب نیمه‌کاره می‌ماند. یعنی بازگشت به عقب، راه
 *   برگشت به جلو را می‌بست.
 *
 * این تابع پیش از هر کپی صدا زده می‌شود: اگر فایل موتور نبود و نسخهٔ
 * پشتیبان بود، همان را برمی‌گرداند. هیچ فایل جوما را لمس نمی‌کند.
 *
 * @param string $root     ریشهٔ جوما
 * @param string $rel      مسیر نسبت به ریشهٔ موتور، مثل assets/ntf-install.js
 * @return bool  آیا فایل (از قبل یا با بازیابی) موجود است؟
 */
function ntf_engine_restore($root, $rel)
{
    $p = ntf_paths($root);
    $src = $p['engine'] . '/' . $rel;
    if (is_file($src)) return true;

    /*
     * ⚠️ جست‌وجوی پشتیبان باید در هر دو جا باشد.
     *
     * باگ واقعی که در نخستین آزمون همین تابع دیدم:
     *   مسیر ریشه را از نصب‌کننده می‌گیرم، ولی `ntf_pwa_revert()` وقتی
     *   بدون آرگومان صدا زده شود، ریشه را از محل خودِ فایل حساب می‌کند.
     *   اگر این دو یکی نباشند (مثل اجرای setup.php با مسیر دیگر، یا
     *   سایت منتقل‌شده)، پشتیبان در یک جا نوشته و در جای دیگر جست‌وجو
     *   می‌شود و بازیابی بی‌صدا شکست می‌خورد.
     *   راه درست: هر دو محل را بگرد.
     */
    $bases = array($p['engine'], dirname(dirname(dirname(__FILE__))));
    $name  = str_replace('/', '__', $rel);

    foreach ($bases as $base) {
        if ($base === '') continue;
        $keep = rtrim($base, '/') . '/_pwa-revert/' . $name;
        if (!is_file($keep)) continue;
        if (!is_dir(dirname($src)) && !@mkdir(dirname($src), 0775, true)) return false;
        if (@copy($keep, $src)) return true;
    }
    return false;
}

/**
 * آیا این بسته، مرحلهٔ PWA را دارد؟
 * =====================================================================
 * چرا لازم شد — باگ واقعی که در آزمون ترتیب نصب دیده شد:
 *   دو بسته داریم: «اصلاح Push» و «PWA». فایل `install/lib_install.php`
 *   بین دو بسته مشترک است و در هر دو یکی است. ولی بلوک PATCH-28 فقط
 *   مال PWA است.
 *
 *   اتفاقی که می‌افتاد: کاربر اول بستهٔ Push را نصب می‌کرد؛ نصب‌کننده
 *   بلوک PATCH-28 را می‌گذاشت، بعد دنبال `assets/ntf-install.js` می‌گشت
 *   که در بستهٔ Push نیست، و دو خط «منبع پیدا نشد» می‌داد. نصب کار
 *   می‌کرد ولی کاربر فکر می‌کرد خراب است — و بدتر: بلوکی نصب می‌شد که
 *   فایلش وجود نداشت.
 *
 * راه‌حل: پیش از هر کاری ببین فایل‌های PWA در بسته هستند یا نه. اگر
 * نیستند، پچ PATCH-28 و کپی دو فایل را کامل رد کن.
 */
function ntf_bundle_has_pwa($root)
{
    $p = ntf_paths($root);
    return is_file($p['engine'] . '/assets/ntf-install.js')
        && is_file($p['engine'] . '/includes/notify_pwa.php');
}

function ntf_install_run($root = null, $dryRun = false)
{
    $p = ntf_paths($root);
    $rows = array();

    // ——— ویرایش فایل‌های موجود
    $hasPwa = ntf_bundle_has_pwa($root);
    foreach (ntf_edits() as $e) {
        /*
         * بستهٔ «اصلاح Push» فایل‌های PWA را ندارد. پچ PATCH-28 به آن‌ها
         * وابسته است، پس در آن بسته نباید گذاشته شود.
         */
        if (!empty($e['needs_pwa']) && !$hasPwa) {
            $rows[] = ntf_row('info', $e['file'] . ' — ' . $e['label'] . ' (این بسته فایل‌های PWA را ندارد — طبیعی است)');
            continue;
        }
        $path = $p['root'] . '/' . $e['file'];
        $src = @file_get_contents($path);
        if ($src === false) {
            $rows[] = ntf_row('bad', $e['file'] . ' — خواندن ممکن نشد');
            continue;
        }

        /*
         * ⚠️ پچ‌های وقفی (upgrade) پیش از بررسی نشانگر بررسی می‌شوند.
         *
         * باگ واقعی که این ترتیب را لازم کرد:
         *   بلوک قدیمی PATCH-7 هم نشانگر JOMA-NTF-BEGIN دارد. نصب‌کننده
         *   اول می‌دید «نشانگر هست» و می‌رفت داخل شاخهٔ مسیرها؛ آن‌جا
         *   $e['routes'] خالی بود و می‌نوشت «قبلاً انجام شده».
         *   نتیجه: منطق ارتقا هرگز اجرا نمی‌شد — یعنی کد نوشته بودیم و
         *   هرگز به آن نمی‌رسیدیم.
         */
        /*
         * ⚠️ باگ دوم که همین‌جا بود و رفع شد (فاز ۲۸):
         *   شرط قبلی «نشانگر JOMA-NTF در فایل هست» را هم می‌خواست. برای
         *   پچ تازه‌ای که هنوز هیچ بلوکی در فایل ندارد (مثل PATCH-28 روی
         *   سایتی که فقط PATCH-7 دارد) این شرط درست است — ولی اگر سایت
         *   هیچ بلوکی نداشت، پچ تازه هرگز نصب نمی‌شد و پیام «بلوک اعلان
         *   پیدا نشد» می‌داد. حالا دو حالت جدا داریم:
         *     الف) بلوک خودش هست ⇒ با نسخهٔ تازه عوضش کن.
         *     ب) بلوک نیست ⇒ مثل یک پچ معمولی جایش بگذار.
         */
        $hasOwnBlock = false;
        if (!empty($e['tag'])) {
            $hasOwnBlock = (strpos($src, NTF_MARK . ' — ' . $e['tag']) !== false);
        }
        $needUpgrade = !empty($e['upgrade']) && $hasOwnBlock
                     && !ntf_block_is_current($src, $e);

        if (!empty($e['upgrade']) && !$hasOwnBlock) {
            // بلوک هنوز نیست — از مسیر عادی برو (لنگر جست‌وجو می‌شود)
            $needUpgrade = false;
        }

        if ($needUpgrade) {
            if ($dryRun) {
                $rows[] = ntf_row('ok', $e['file'] . ' — آمادهٔ به‌روزرسانی: ' . $e['label']);
                continue;
            }
            $tag = isset($e['tag']) ? (string) $e['tag'] : '';
            $out = ntf_block_replace($src, "\n" . ltrim($e['add'], "\n"), $tag);
            if ($out === false) {
                $rows[] = ntf_row('bad', $e['file'] . ' — بلوک اعلان پیدا نشد؛ دست نزدم.');
                continue;
            }
            $bk = $p['backup'] . '/' . $e['file'];
            if (!is_dir(dirname($bk)) && !@mkdir(dirname($bk), 0775, true)) {
                $rows[] = ntf_row('bad', $e['file'] . ' — ساخت پوشهٔ پشتیبان ممکن نشد');
                continue;
            }
            if (!is_file($bk) && !@copy($path, $bk)) {
                $rows[] = ntf_row('bad', $e['file'] . ' — پشتیبان‌گیری ممکن نشد');
                continue;
            }
            if (@file_put_contents($path, $out) === false) {
                $rows[] = ntf_row('bad', $e['file'] . ' — نوشتن ممکن نشد');
                continue;
            }
            $rows[] = ntf_row('ok', $e['file'] . ' — به‌روزرسانی شد: ' . $e['label']);
            continue;
        }

        /*
         * آیا «همین پچ» نصب شده؟
         *
         * نشانهٔ عمومی فایل کافی نیست: دو پچ مستقل روی layout.php هستند.
         * اگر نشانهٔ اختصاصی پچ نبود، یعنی این پچ نصب نشده — پس نباید
         * بگوییم «قبلاً انجام شده»؛ باید از مسیر لنگر رد شود.
         */
        $patchApplied = isset($e['marker']) && $e['marker'] !== ''
            ? (strpos($src, $e['marker']) !== false)
            : (strpos($src, NTF_MARK) !== false);

        if ($patchApplied) {
            /*
             * ⚠️ این‌جا یک باگ واقعی بود.
             *
             * پیش از این، هر فایلی که نشانگر داشت کامل رد می‌شد. نتیجه:
             * روی سایتی که فاز ۱ را نصب کرده بود، مسیرهای تازه (مثل
             * setup_push) هرگز به $allowed اضافه نمی‌شدند. صفحه وجود
             * داشت، ولی router آن را نمی‌شناخت و بی‌صدا به «خانه»
             * می‌انداخت — بدون هیچ خطایی.
             *
             * حالا وصلهٔ افزایشی: اگر پچ فهرست مسیر دارد، فقط مسیرهایی
             * که در فایل نیستند اضافه می‌شوند. بقیهٔ بلوک دست‌نخورده
             * می‌ماند و اگر همه موجود باشند، همان «قبلاً انجام شده».
             */
            if (empty($e['routes'])) {
                $rows[] = ntf_row('skip', $e['file'] . ' — ' . $e['label'] . ' (قبلاً انجام شده)');
                continue;
            }

            $missing = array();
            foreach ($e['routes'] as $r) {
                if (strpos($src, "'" . $r . "'") === false) $missing[] = $r;
            }
            if (empty($missing)) {
                $rows[] = ntf_row('skip', $e['file'] . ' — ' . $e['label'] . ' (قبلاً انجام شده)');
                continue;
            }

            if ($dryRun) {
                $rows[] = ntf_row('ok', $e['file'] . ' — آمادهٔ افزودن مسیر: ' . implode(', ', $missing));
                continue;
            }

            /*
             * خطوط تازه را **داخل بلوک JOMA-NTF** اضافه می‌کنیم، نه هر جای
             * فایل. اولین تلاش با strrpos آخرین $allowed[] را در بلوک
             * hammasir پیدا کرد و مسیر را داخل یک حلقهٔ شرطی انداخت —
             * یعنی اگر ماژول هم‌مسیر خاموش بود، مسیر باز نمی‌شد.
             * حالا فقط بین نشانگرهای BEGIN و END جست‌وجو می‌کنیم.
             */
            $out = $src;
            $added = 0;

            $bStart = strpos($out, NTF_MARK . ' — PATCH-1');
            if ($bStart === false) $bStart = strpos($out, NTF_MARK);
            $bEnd = ($bStart === false) ? false : strpos($out, '// JOMA-NTF-END', $bStart);

            if ($bStart === false || $bEnd === false) {
                $rows[] = ntf_row('bad', $e['file'] . ' — بلوک اعلان پیدا نشد؛ دست نزدم.');
                continue;
            }

            $block = substr($out, $bStart, $bEnd - $bStart);
            $pos = strrpos($block, '$allowed[]');
            if ($pos === false) {
                $rows[] = ntf_row('bad', $e['file'] . ' — داخل بلوک اعلان هیچ $allowed[] نبود.');
                continue;
            }
            // انتهای همان خط (شامل \n) — تا خط تازه **بعد** از آن بنشیند
            $lineEnd = strpos($block, "\n", $pos);
            if ($lineEnd === false) $lineEnd = strlen($block);
            $lineEnd += 1;   // بعد از \n

            $insert = '';
            foreach ($missing as $r) {
                $insert .= "    \$allowed[] = '" . $r . "';\n";
                $added++;
            }
            $block = substr($block, 0, $lineEnd) . $insert . substr($block, $lineEnd);

            $out = substr($out, 0, $bStart) . $block . substr($out, $bEnd);

            if ($added === 0 || $out === $src) {
                $rows[] = ntf_row('bad', $e['file'] . ' — افزودن مسیر ممکن نشد');
                continue;
            }

            $bk = $p['backup'] . '/' . $e['file'];
            if (!is_dir(dirname($bk))) @mkdir(dirname($bk), 0775, true);
            if (!is_file($bk)) @copy($path, $bk);

            if (@file_put_contents($path, $out) === false) {
                $rows[] = ntf_row('bad', $e['file'] . ' — نوشتن ممکن نشد');
                continue;
            }
            $rows[] = ntf_row('ok', $e['file'] . ' — مسیر افزوده شد: ' . implode(', ', $missing));
            continue;
        }

        $count = substr_count($src, $e['anchor']);
        if ($count === 0) {
            $rows[] = ntf_row('bad', $e['file'] . ' — نقطهٔ موردنظر پیدا نشد. نسخهٔ جوما با این بسته نمی‌خواند.');
            continue;
        }
        if ($count > 1) {
            $rows[] = ntf_row('bad', $e['file'] . ' — نقطهٔ موردنظر ' . $count . ' بار تکرار شده؛ برای امنیت تغییر ندادم.');
            continue;
        }

        if ($dryRun) {
            $rows[] = ntf_row('ok', $e['file'] . ' — آمادهٔ تغییر: ' . $e['label']);
            continue;
        }

        $bk = $p['backup'] . '/' . $e['file'];
        if (!is_dir(dirname($bk)) && !@mkdir(dirname($bk), 0775, true)) {
            $rows[] = ntf_row('bad', $e['file'] . ' — ساخت پوشهٔ پشتیبان ممکن نشد');
            continue;
        }
        if (!is_file($bk) && !@copy($path, $bk)) {
            $rows[] = ntf_row('bad', $e['file'] . ' — پشتیبان‌گیری ممکن نشد؛ تغییر انجام نشد');
            continue;
        }

        if ($e['pos'] === 'replace') {
            $out = str_replace($e['anchor'], $e['add'], $src);
        } elseif ($e['pos'] === 'before') {
            $out = str_replace($e['anchor'], $e['add'] . $e['anchor'], $src);
        } else {
            $out = str_replace($e['anchor'], $e['anchor'] . $e['add'], $src);
        }

        if ($out === $src || @file_put_contents($path, $out) === false) {
            $rows[] = ntf_row('bad', $e['file'] . ' — نوشتن ممکن نشد (مجوز فایل؟)');
            continue;
        }
        $rows[] = ntf_row('ok', $e['file'] . ' — ' . $e['label']);
    }

    // ——— کپی صفحات
    $optionalPages = ntf_pages_optional();
    foreach (ntf_pages_to_copy() as $pg) {
        ntf_engine_restore($root, 'pages/' . $pg);
        $srcPath = $p['engine'] . '/pages/' . $pg;
        $dstPath = $p['root'] . '/pages/' . $pg;

        if (!is_file($srcPath)) {
            if (in_array($pg, $optionalPages, true)) {
                // فایل اختیاری در این بسته نیست — طبیعی است، نه خطا.
                $rows[] = ntf_row('info', 'pages/' . $pg . ' — در این بسته نیست (طبیعی است)');
            } else {
                $rows[] = ntf_row('bad', 'منبع پیدا نشد: joma-notification-engine/pages/' . $pg);
            }
            continue;
        }
        if (is_file($dstPath) && md5_file($srcPath) === md5_file($dstPath)) {
            $rows[] = ntf_row('skip', 'pages/' . $pg . ' (قبلاً کپی شده)');
            continue;
        }
        if ($dryRun) {
            $rows[] = ntf_row('ok', 'آمادهٔ کپی: pages/' . $pg);
            continue;
        }

        if (is_file($dstPath)) {
            $bk = $p['backup'] . '/pages/' . $pg;
            if (!is_dir(dirname($bk))) @mkdir(dirname($bk), 0775, true);
            @copy($dstPath, $bk);
        }
        if (@copy($srcPath, $dstPath)) {
            $rows[] = ntf_row('ok', 'pages/' . $pg);
        } else {
            $rows[] = ntf_row('bad', 'کپی pages/' . $pg . ' نشد (مجوز پوشه؟)');
        }
    }

    // ——— کپی دارایی‌های ریشه (Service Worker و کلاینت Push)
    /*
     * این‌ها باید در ریشهٔ جوما باشند، نه در pages/:
     * Service Worker فقط محدودهٔ پوشهٔ خودش را می‌پوشاند. اگر داخل پوشهٔ
     * موتور باشد، اعلان فقط روی همان پوشه کار می‌کند و روی بقیهٔ صفحه‌ها نه.
     */
    foreach (ntf_root_assets() as $relSrc => $dstName) {
        ntf_engine_restore($root, $relSrc);
        $srcPath = $p['engine'] . '/' . $relSrc;
        $dstPath = $p['root'] . '/' . $dstName;

        if (!is_file($srcPath)) {
            /*
             * فایل‌های PWA در بستهٔ «اصلاح Push» نیستند. نبودشان خطا
             * نیست — فقط یعنی این بسته آن مرحله را ندارد.
             */
            $pwaOnly = in_array($dstName, array('ntf-install.js', 'ntf-install.css'), true);
            if ($pwaOnly && !$hasPwa) {
                $rows[] = ntf_row('info', $dstName . ' (این بسته فایل‌های PWA را ندارد — طبیعی است)');
            } else {
                $rows[] = ntf_row('bad', 'منبع پیدا نشد: ' . $relSrc);
            }
            continue;
        }
        if (is_file($dstPath) && md5_file($srcPath) === md5_file($dstPath)) {
            $rows[] = ntf_row('skip', $dstName . ' (قبلاً کپی شده)');
            continue;
        }
        if ($dryRun) {
            $rows[] = ntf_row('ok', 'آمادهٔ کپی: ' . $dstName);
            continue;
        }

        if (is_file($dstPath)) {
            $bk = $p['backup'] . '/root/' . $dstName;
            if (!is_dir(dirname($bk))) @mkdir(dirname($bk), 0775, true);
            @copy($dstPath, $bk);
        }
        if (@copy($srcPath, $dstPath)) {
            $rows[] = ntf_row('ok', $dstName);
        } else {
            $rows[] = ntf_row('bad', 'کپی ' . $dstName . ' نشد (مجوز پوشه؟)');
        }
    }

    return $rows;
}

/**
 * گام ۳ — بررسی نحو. اگر خراب باشد، خودکار برمی‌گرداند.
 *
 * @return array array('rows'=>..., 'reverted'=>bool)
 */
function ntf_install_verify($root = null)
{
    $p = ntf_paths($root);
    $rows = array();
    $bad = 0;

    $files = ntf_required_joma_files();
    /*
     * صفحات اختیاری (فاز ۲۹): فقط اگر در **همین بسته** باشند بررسی می‌شوند.
     * در بستهٔ Push صفحهٔ اشتراک نیست و نبودنش خطا نیست — وگرنه نصب سالم
     * هم «۱ مشکل» می‌داد و کاربر فکر می‌کرد چیزی خراب است.
     */
    $optional = ntf_pages_optional();
    foreach (ntf_pages_to_copy() as $pg) {
        if (in_array($pg, $optional, true) && !is_file($p['engine'] . '/pages/' . $pg)) {
            continue;
        }
        $files[] = 'pages/' . $pg;
    }

    foreach ($files as $f) {
        $path = $p['root'] . '/' . $f;
        if (!is_file($path)) {
            $rows[] = ntf_row('bad', $f . ' — وجود ندارد');
            $bad++;
            continue;
        }
        try {
            token_get_all(file_get_contents($path), TOKEN_PARSE);
            $rows[] = ntf_row('ok', $f);
        } catch (ParseError $ex) {
            $rows[] = ntf_row('bad', $f . ' — ' . $ex->getMessage() . ' (خط ' . $ex->getLine() . ')');
            $bad++;
        }
    }

    if ($bad === 0) {
        return array('rows' => $rows, 'reverted' => false);
    }

    // برگرداندن خودکار
    $restored = ntf_install_undo($root, true);
    $rows[] = ntf_row('warn', 'به‌خاطر خرابی، همه‌چیز خودکار برگردانده شد (' . count($restored) . ' فایل).');
    foreach ($restored as $r) {
        $rows[] = ntf_row('info', 'برگشت: ' . $r);
    }
    return array('rows' => $rows, 'reverted' => true);
}

/**
 * بازگرداندن فایل‌های اصلی از پشتیبان.
 *
 * @return array فهرست مسیرهای برگردانده‌شده
 */
function ntf_install_undo($root = null, $quiet = false)
{
    $p = ntf_paths($root);
    $restored = array();

    if (!is_dir($p['backup'])) {
        return $restored;
    }

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($p['backup'], FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($p['backup']) + 1));
        $dest = $p['root'] . '/' . $rel;
        if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0775, true);
        if (@copy($f->getPathname(), $dest)) {
            $restored[] = $rel;
        }
    }
    return $restored;
}

/**
 * بازگردانی **فقط مرحلهٔ PWA** — بدون دست‌زدن به Push، پیام‌ها یا دیتابیس.
 * =====================================================================
 * چرا این تابع لازم بود:
 *   `ntf_install_undo()` همهٔ فایل‌های پشتیبان را برمی‌گرداند — یعنی هم
 *   اصلاح Push و هم PWA. مالک پروژه صریح خواست: «بازگردانی PWA نباید
 *   اشتراک‌های Push، پیام‌ها یا دیتابیس کاربران را حذف کند».
 *
 * چه کاری می‌کند و چه کاری نمی‌کند:
 *   ✅ فایل‌های اختصاصی PWA را حذف می‌کند (manifest، آیکون‌ها، notify_pwa)
 *   ✅ بلوک PATCH-7 را در includes/layout.php به نسخهٔ قبلی برمی‌گرداند
 *   ✅ فایل‌های مشترک را **دست نمی‌زند** (Push همچنان سالم می‌ماند)
 *   ✅ یک نسخهٔ پشتیبان کنار می‌گذارد تا بشود دوباره PWA را نصب کرد
 *   ❌ هیچ جدولی را لمس نمی‌کند · هیچ SQL اجرا نمی‌کند
 *   ❌ فایل‌های ریشه (ntf-sw.js / ntf-push.js) را حذف نمی‌کند
 *      چون Service Worker هستند و حذفشان اعلان دستگاه‌ها را می‌شکند
 *
 * @param string|null $root
 * @return array فهرست کارهایی که انجام شد
 */
function ntf_pwa_revert($root = null)
{
    $p = ntf_paths($root);
    $done = array();

    /* ---- ۱) بلوک‌های layout.php (PATCH-7 و PATCH-28) ---- */
    /*
     * ⚠️ چرا حلقه و نه یک بلوک:
     *   از فاز ۲۸ دو بلوک مستقل در layout.php هست. اگر فقط یکی برداشته
     *   شود، سایت یا نصب را نشان نمی‌دهد یا manifest را از دست می‌دهد —
     *   و در هر دو حالت «بازگردانی» ناقص است.
     *
     * ترتیب مهم است: از انتهای فایل به ابتدا، چون حذف هر بلوک شمارهٔ
     * خط‌های بلوک‌های بعدی را جابه‌جا می‌کند. این‌جا با جست‌وجوی متنی
     * کار می‌کنیم، پس ترتیب فقط برای خوانایی است — ولی همان را هم
     * رعایت می‌کنیم تا کد شکننده نباشد.
     */
    $layout = $p['root'] . '/includes/layout.php';
    if (is_file($layout)) {
        foreach (array('PATCH-28', 'PATCH-7') as $tag) {
            $src = (string) @file_get_contents($layout);
            $needle = NTF_MARK . ' — ' . $tag;
            if (strpos($src, $needle) === false) continue;

            $bStart = strpos($src, $needle);

            /*
             * ⚠️ مرزِ حذف، دقیقاً باید همان چیزی باشد که نصب‌کننده اضافه کرد.
             *
             * نصب‌کننده متن پچ را با یک «\n» در ابتدا می‌نویسد و در انتها
             * هم «\n» دارد (پایان // JOMA-NTF-END). اگر بازگردانی فقط از
             * ابتدای خط حذف کند، آن «\n» اول جا می‌ماند و یک خط خالی
             * اضافه در فایل می‌نشیند — بی‌خطر، ولی فایل دیگر بایت‌به‌بایت
             * با نسخهٔ پیش از نصب یکی نیست و هر مقایسه‌ای را گمراه می‌کند.
             * پس «\n» قبل از خط شروع را هم داخل مرز می‌آوریم.
             */
            $nlPrev = strrpos(substr($src, 0, $bStart), "\n");
            if ($nlPrev === false) {
                $lineStart = 0;
            } else {
                $prevLine = substr($src, $nlPrev + 1, $bStart - $nlPrev - 1);
                /*
                 * ⚠️ حالت واقعی روی سایت مالک پروژه (دیده‌شده در آزمون):
                 *
                 * نسخهٔ قدیمی PATCH-7 با «    // » تمام می‌شد و بعدش
                 * «JOMA-NTF-BEGIN» می‌آمد. یعنی خطِ پیش از بلوک، یک
                 * «    // » ناتمام است که **بخشی از همان بلوک قدیمی**
                 * بوده و باید با آن برود. اگر نرود، بازگردانی یک
                 * «    // » بی‌صاحب در فایل جا می‌گذارد.
                 *
                 * شرط: خط پیشین فقط فاصله و «//» باشد ⇒ مال خودِ بلوک است.
                 */
                $lineStart = $nlPrev + 1;
                if (trim($prevLine) === '') {
                    $lineStart = $nlPrev;
                } elseif (preg_match('#^[ \t]*//[ \t]*$#', $prevLine)) {
                    $lineStart = $nlPrev;   // «    // » ته‌ماندهٔ بلوک قدیمی
                }

                /*
                 * پس از برداشتن بلوک، ممکن است یک خط خالی اضافه بماند
                 * (چون نصب‌کننده با «\n» شروع می‌کند). یک «\n» بعد از
                 * نقطهٔ شروع را — فقط اگر خط خالی باشد — هم برمی‌داریم.
                 */
            }

            $bEnd = strpos($src, '// JOMA-NTF-END', $bStart);
            if ($bEnd === false) continue;

            $bEnd += strlen('// JOMA-NTF-END');
            // تا انتهای همان خط (شامل «\n» پایان بلوک)
            $nl = strpos($src, "\n", $bEnd);
            if ($nl !== false) $bEnd = $nl + 1;

            // پشتیبان کنار گذاشته می‌شود تا بشود دوباره نصب کرد
            $keep = $p['engine'] . '/_pwa-revert/layout.' . $tag . '.txt';
            if (!is_dir(dirname($keep))) @mkdir(dirname($keep), 0775, true);
            @file_put_contents($keep, substr($src, $lineStart, $bEnd - $lineStart));

            $out = substr($src, 0, $lineStart) . substr($src, $bEnd);
            if (@file_put_contents($layout, $out) !== false) {
                $done[] = 'includes/layout.php — بلوک ' . $tag . ' برداشته شد';
            }
        }
    }

    /* ---- ۲) فایل‌های اختصاصی PWA ---- */
    $only = array(
        'includes/notify_pwa.php',
        'assets/ntf-manifest.webmanifest',
        'assets/ntf-icon-maskable-192.png',
        'assets/ntf-icon-maskable-512.png',
        'assets/ntf-apple-touch-180.png',
        // فاز ۲۸ — دو فایل تجربهٔ نصب
        'assets/ntf-install.js',
        'assets/ntf-install.css',
    );
    foreach ($only as $rel) {
        $f = $p['engine'] . '/' . $rel;
        if (is_file($f)) {
            // بکاپ کنار، بعد حذف
            $keep = $p['engine'] . '/_pwa-revert/' . str_replace('/', '__', $rel);
            if (!is_dir(dirname($keep))) @mkdir(dirname($keep), 0775, true);
            @copy($f, $keep);
            if (@unlink($f)) $done[] = $rel . ' — حذف شد';
        }
    }

    /*
     * دو نسخهٔ کپی‌شده در ریشهٔ جوما.
     *
     * ⚠️ این‌ها را فقط اگر «همان فایل موتور» باشند حذف می‌کنیم.
     * اگر کسی نسخهٔ خودش را گذاشته باشد، پاک‌کردنش خرابکاری است.
     */
    foreach (array('ntf-install.js', 'ntf-install.css') as $name) {
        $rootFile = $p['root'] . '/' . $name;
        $engFile  = $p['engine'] . '/assets/' . $name;
        if (!is_file($rootFile)) continue;
        if (is_file($engFile) && md5_file($rootFile) !== md5_file($engFile)) {
            $done[] = $name . ' (ریشهٔ سایت) — دست‌نخورده: محتوا با موتور یکی نیست';
            continue;
        }
        $keep = $p['engine'] . '/_pwa-revert/root__' . $name;
        if (!is_dir(dirname($keep))) @mkdir(dirname($keep), 0775, true);
        @copy($rootFile, $keep);
        if (@unlink($rootFile)) $done[] = $name . ' (ریشهٔ سایت) — حذف شد';
    }

    /*
     * ---- ۳) آیکون‌های قدیمی برمی‌گردند، نه حذف ----
     * ntf-icon-192.png و ntf-icon-512.png از فاز ۲ وجود داشتند و فقط
     * محتوایشان عوض شد. پشتیبان نسخهٔ قبلی در _install-backup هست.
     * این‌جا دست نمی‌زنیم — حذفشان کارت اعلان فاز ۲ را می‌شکند.
     */
    $done[] = 'assets/ntf-icon-192.png و ntf-icon-512.png — دست‌نخورده (فاز ۲ به آن‌ها نیاز دارد)';

    /* ---- ۴) صریحاً: چیزهایی که لمس نشدند ---- */
    $done[] = 'اشتراک‌های Push — دست‌نخورده';
    $done[] = 'جدول‌های دیتابیس — دست‌نخورده';
    $done[] = 'پیام‌ها و اعلان‌های درون‌برنامه‌ای — دست‌نخورده';
    $done[] = 'فایل‌های ریشه (ntf-sw.js / ntf-push.js) — دست‌نخورده';

    return $done;
}

/**
 * به‌روزرسانی خودکار صفحات — بی‌صدا و امن.
 * =====================================================================
 * چرا این تابع وجود دارد:
 *   جوما صفحه‌ها را از `joma/pages/` می‌خواند، نه از
 *   `joma/joma-notification-engine/pages/`. پس اگر فقط ZIP را دوباره
 *   استخراج کنید، نسخهٔ جدید داخل موتور می‌نشیند ولی سایت همچنان
 *   نسخهٔ قدیمی را نشان می‌دهد. این دقیقاً همان چیزی است که مالک
 *   گزارش کرد: «فایل‌ها به‌روز شدند ولی رابط عوض نشد».
 *
 *   این تابع هنگام بالا آمدن موتور اجرا می‌شود و اگر یکی از چهار صفحه
 *   قدیمی بود، نسخهٔ تازه را کپی می‌کند. بنابراین «استخراج ZIP» به‌تنهایی
 *   کافی است و هیچ مرحلهٔ دستی جا نمی‌افتد.
 *
 * چرا امن است:
 *   · فقط چهار فایل مشخص را لمس می‌کند (بیرون از آن‌ها هیچ‌چیز)
 *   · فقط اگر مقصد قابل نوشتن باشد
 *   · فقط اگر محتوا واقعاً متفاوت باشد (md5)
 *   · خطا را می‌بلعد و هیچ‌وقت باعث خطای جوما نمی‌شود
 *   · نسخهٔ قبلی را در _install-backup/ نگه می‌دارد
 *
 * @param int $throttleSeconds فاصلهٔ حداقلی بین تلاش‌ها
 * @return array فهرست صفحاتی که تازه شدند
 */
function ntf_deploy_pages($throttleSeconds = 300)
{
    $p = ntf_paths();
    $done = array();

    if (!is_dir($p['engine'] . '/pages') || !is_dir($p['root'] . '/pages')) {
        return $done;
    }
    if (!is_writable($p['root'] . '/pages')) {
        return $done;
    }

    /*
     * گلوگاه: در هر بار بارگذاری، همهٔ فایل‌ها را md5 نمی‌کنیم.
     *
     * استثنا: اگر خودِ موتور تازه‌تر از آخرین بررسی باشد، یعنی کاربر
     * بستهٔ تازه را استخراج کرده — آن‌وقت بدون معطلی بررسی می‌کنیم.
     * این همان حالتی است که قبلاً باعث می‌شد رابط سایت کهنه بماند.
     */
    $stampFile = $p['engine'] . '/_install-pages.stamp';
    if (is_file($stampFile)) {
        $last = (int) @file_get_contents($stampFile);
        if ($last > 0 && (time() - $last) < (int) $throttleSeconds) {
            /*
             * ⚠️ یک باگ واقعی این‌جا بود.
             *
             * بررسی قبلی فقط filemtime را می‌دید. پس از استخراج ZIP، زمان
             * تغییر فایل‌ها **قدیمی‌تر** از stamp است (ZIP تاریخ اصلی را
             * نگه می‌دارد). نتیجه: تا ۵ دقیقه فایل قدیمی سرو می‌شد و
             * گوشی با کد کهنه اعلان می‌ساخت — بدون هیچ خطایی.
             *
             * حالا **محتوا** هم سنجیده می‌شود: اگر حتی یک فایل با نسخهٔ
             * مقصد فرق کند، تازگی رد می‌شود و کپی انجام می‌گیرد.
             */
            $newer = false;

            foreach (ntf_pages_to_copy() as $pg) {
                $src = $p['engine'] . '/pages/' . $pg;
                if (!is_file($src)) continue;
                $dst = $p['root'] . '/pages/' . $pg;
                $srcM = @filemtime($src);
                if ($srcM !== false && $srcM > $last) { $newer = true; break; }
                if (!is_file($dst) || @md5_file($src) !== @md5_file($dst)) { $newer = true; break; }
            }
            if (!$newer) {
                foreach (ntf_root_assets() as $relSrc => $dstName) {
                    $src = $p['engine'] . '/' . $relSrc;
                    if (!is_file($src)) continue;
                    $srcM = @filemtime($src);
                    if ($srcM !== false && $srcM > $last) { $newer = true; break; }
                    $dst = $p['root'] . '/' . $dstName;
                    if (!is_file($dst) || @md5_file($src) !== @md5_file($dst)) { $newer = true; break; }
                }
            }
            if (!$newer) {
                return $done;
            }
        }
    }
    @file_put_contents($stampFile, (string) time());

    foreach (ntf_pages_to_copy() as $pg) {
        $src = $p['engine'] . '/pages/' . $pg;
        $dst = $p['root'] . '/pages/' . $pg;
        if (!is_file($src)) continue;

        $need = true;
        if (is_file($dst)) {
            $need = (@md5_file($src) !== @md5_file($dst));
        }
        if (!$need) continue;

        if (is_file($dst)) {
            $bk = $p['backup'] . '/pages/' . $pg;
            if (!is_dir(dirname($bk))) @mkdir(dirname($bk), 0775, true);
            @copy($dst, $bk);
        }
        if (@copy($src, $dst)) {
            $done[] = $pg;
        }
    }

    /*
     * دارایی‌های ریشه (Service Worker و کلاینت Push).
     * این‌ها هم مثل صفحه‌ها فقط یک بار کپی می‌شدند و بعد کهنه می‌ماندند.
     */
    foreach (ntf_root_assets() as $relSrc => $dstName) {
        $src = $p['engine'] . '/' . $relSrc;
        $dst = $p['root'] . '/' . $dstName;
        if (!is_file($src)) continue;

        $need = !is_file($dst) || (@md5_file($src) !== @md5_file($dst));
        if (!$need) continue;

        if (is_file($dst)) {
            $bk = $p['backup'] . '/root/' . $dstName;
            if (!is_dir(dirname($bk))) @mkdir(dirname($bk), 0775, true);
            @copy($dst, $bk);
        }
        if (@copy($src, $dst)) {
            $done[] = $dstName;
        }
    }

    return $done;
}

/**
 * وضعیت کلی: آیا نصب انجام شده است؟
 */
function ntf_install_status($root = null)
{
    $p = ntf_paths($root);
    $done = 0;
    $missingRoutes = array();
    foreach (ntf_edits() as $e) {
        $path = $p['root'] . '/' . $e['file'];
        if (!is_file($path)) continue;

        $src = file_get_contents($path);
        if (strpos($src, NTF_MARK) === false) continue;

        /*
         * ⚠️ باگ سوم — و بدترینش.
         *
         * پیش از این، فقط وجود «نشانه» بررسی می‌شد. سایتی که نسخهٔ قبلی را
         * نصب کرده بود نشانه را داشت، پس وضعیت «۴ از ۴» و «نصب کامل است»
         * گزارش می‌شد — و دکمهٔ «نصب کن» پنهان می‌شد. نتیجه: مسیر تازه
         * (setup_push) هرگز اضافه نمی‌شد و کاربر هیچ راهی برای اضافه‌کردنش
         * نداشت. صفحهٔ نصب می‌گفت «کاری لازم نیست»، در حالی که لازم بود.
         *
         * حالا مسیرها هم شمرده می‌شوند: فایلی که نشانه دارد ولی یکی از
         * مسیرهایش غایب است، «کامل» حساب نمی‌شود.
         */
        if (!empty($e['routes'])) {
            $miss = array();
            foreach ($e['routes'] as $r) {
                if (strpos($src, "'" . $r . "'") === false) $miss[] = $r;
            }
            if (!empty($miss)) {
                foreach ($miss as $m) $missingRoutes[] = $e['file'] . ': ' . $m;
                continue;
            }
            $done++;
        } elseif (strpos($src, $e['marker']) !== false) {
            // پچ‌هایی که فهرست مسیر ندارند: نشانهٔ اختصاصی خودشان باید باشد،
            // نه فقط نشانهٔ عمومی. وگرنه فایلی که پچ‌های دیگر را دارد، برای
            // این پچ هم «انجام‌شده» شمرده می‌شود.
            $done++;
        } else {
            $missingRoutes[] = $e['file'] . ': ' . $e['label'];
        }
    }
    $pages = 0;
    foreach (ntf_pages_to_copy() as $pg) {
        if (is_file($p['root'] . '/pages/' . $pg)) $pages++;
    }
    // اعلان‌های فاز ۲: Service Worker و کلاینت Push باید در ریشه باشند
    $assets = 0;
    foreach (ntf_root_assets() as $relSrc => $dstName) {
        if (is_file($p['root'] . '/' . $dstName)) $assets++;
    }
    return array(
        'edits_done'    => $done,
        'edits_total'   => count(ntf_edits()),
        'pages_done'    => $pages,
        'pages_total'   => count(ntf_pages_to_copy()),
        'assets_done'   => $assets,
        'assets_total'  => count(ntf_root_assets()),
        'complete'      => ($done === count(ntf_edits())
                            && $pages === count(ntf_pages_to_copy())
                            && empty($missingRoutes)),
        'routes_missing' => $missingRoutes,
        'has_backup'    => is_dir($p['backup']),
    );
}
