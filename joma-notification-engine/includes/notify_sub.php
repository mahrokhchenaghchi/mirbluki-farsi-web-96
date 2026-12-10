<?php
/**
 * JOMA — اشتراک من (فاز ۲۹) · موتور دادهٔ اشتراک
 * =========================================================================
 * ⚠️ این فایل در این مرحله **هیچ چیزی را قفل نمی‌کند.**
 *
 * مرحلهٔ ۱ از ۲ — فقط نمایش.
 *   مالک پروژه تصمیم گرفت اول ساختار صفحه را ببیند و بعد دربارهٔ قفل
 *   تصمیم بگیرد. پس این فایل فقط «می‌خواند و نشان می‌دهد»؛ هیچ صفحه‌ای
 *   با آن مسدود نمی‌شود. اگر روزی بخواهید قفل را روشن کنید، یک تابع
 *   `joma_sub_enforce()` اضافه می‌شود و یک خط در router — و همین.
 *
 * چرا داده را در `joma_settings` می‌گذاریم و نه یک جدول تازه:
 *   ۱) قاعدهٔ مالک پروژه: «بدون جدول تازه مگر واقعاً لازم».
 *   ۲) `joma_settings` از قبل هست (کلید/مقدار، با `ON DUPLICATE KEY UPDATE`)
 *      و همین حالا هم استفاده می‌شود: کد بازیابی رمز، جوجه، آب، بینش.
 *      یعنی زیرساختش آزموده است — نه این‌که من روی سیستمی با کاربر واقعی
 *      یک جدول تازه بسازم و امیدوار باشم درست باشد.
 *   ۳) یک کاربر = یک کلید = یک ردیف. برای این حجم، هیچ چیز بهتر از این
 *      لازم نیست. اگر روزی گزارش‌گیری مدیریتی سنگین لازم شد، مهاجرت به
 *      جدول تازه یک اسکریپت کوچک است — داده همین‌جاست.
 *
 * چه چیزی این فایل **نمی‌کند** (مهم):
 *   ✗ هیچ صفحه‌ای را مسدود نمی‌کند
 *   ✗ به `functions/success.php` یا `includes/store.php` دست نمی‌زند
 *   ✗ هیچ دادهٔ موجودی را عوض نمی‌کند
 *   ✗ هیچ تصمیمی خودکار نمی‌گیرد (تاریخ شروع/پایان فقط با درخواست صریح)
 */

if (!defined('JOMA_SUB_VERSION')) {

    /** نسخهٔ منطق — برای تشخیص «کد قدیمی روی هاست مانده» */
    define('JOMA_SUB_VERSION', '29.1');

    /** پیشوند کلید در joma_settings */
    define('JOMA_SUB_PREFIX', 'sub_');

    /* ================================================================ */
    /* ۱) خواندن                                                         */
    /* ================================================================ */

    /**
     * کلید انبار برای یک کاربر.
     */
    function joma_sub_key($user_id)
    {
        return JOMA_SUB_PREFIX . 'user_' . (int) $user_id;
    }

    /**
     * آیا کاربر اصلاً رکورد اشتراک دارد؟
     *
     * @return array|null
     */
    function joma_sub_raw($user_id)
    {
        if (!function_exists('joma_kv_get_json')) return null;
        $rec = joma_kv_get_json(joma_sub_key($user_id));
        return is_array($rec) ? $rec : null;
    }

    /**
     * وضعیت کامل اشتراک یک کاربر — تنها منبع حقیقت برای نمایش.
     *
     * ⚠️ این تابع «وضعیت» را حساب می‌کند، ولی هیچ‌جا اعمال نمی‌کند.
     *    اعمال (قفل) در مرحلهٔ ۲ و فقط با تأیید صریح مالک پروژه.
     *
     * @param int $user_id
     * @param array|null $user  ردیف کاربر (برای access_level)
     * @return array
     */
    function joma_sub_status($user_id, $user = null)
    {
        $today = function_exists('jalali_today') ? jalali_today() : date('Y-m-d');
        $rec   = joma_sub_raw($user_id);

        /*
         * کاربری که هیچ رکوردی ندارد: «بدون اشتراک».
         *
         * ⚠️ تصمیم مهم و آگاهانه:
         *    «بدون رکورد» را «منقضی» نمی‌گیریم. کاربری که از قبل هست و
         *    هرگز اشتراک نداشته، نباید پیام قرمز «تمام شد» ببیند. وضعیتش
         *    «ثبت نشده» است — صادقانه‌ترین توصیف.
         */
        if (!$rec) {
            return array(
                'state'       => 'none',      // none | active | expired | pending
                'state_fa'    => 'ثبت نشده',
                'is_active'   => false,
                'level'       => 0,
                'level_fa'    => '—',
                'plan_name'   => '—',
                'days_total'  => 0,
                'start'       => null,
                'end'         => null,
                'days_left'   => 0,
                'percent'     => 0,
                'last_plan'   => null,
                'history'     => array(),
                'has_record'  => false,
            );
        }

        $start = isset($rec['start']) ? (string) $rec['start'] : null;
        $end   = isset($rec['end'])   ? (string) $rec['end']   : null;
        $level = isset($rec['level']) ? (int) $rec['level']    : 1;

        /*
         * ⚠️ سدِ دادهٔ خراب (باگ واقعی که در آزمون لبه پیدا شد).
         *
         *   رکوردی با start/end نامعتبر (مثلاً «abc») باعث می‌شد نوار
         *   پیشرفت ۱۰۰٪ و «۱ روز مانده» نشان دهد، در حالی که وضعیت
         *   «ثبت نشده» بود — سه عدد که همدیگر را نقض می‌کنند.
         *
         *   دادهٔ خراب فقط از ویرایش دستی KV می‌آید، نه از کد. ولی
         *   همان هم نباید به کاربر عدد بی‌معنی نشان دهد. پس: اگر تاریخ
         *   معتبر نیست، رکورد را **نبود** می‌گیریم — همان رفتاری که
         *   برای کاربر بدون اشتراک داریم. هیچ‌کس با این کار قفل نمی‌شود.
         */
        $valid = function ($v) {
            return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
        };
        if ($start !== null && !$valid($start)) $start = null;
        if ($end   !== null && !$valid($end))   $end   = null;
        if ($end === null) { $start = null; }   // پایان لازم است، وگرنه عدد بی‌معنی است

        /*
         * شروع بعد از پایان = بازهٔ ناممکن. چنین رکوردی هیچ‌گاه وجود
         * نخواهد داشت مگر با ویرایش دستی، ولی اگر بود نباید «در انتظار
         * شروع» نشان دهد. کاملاً نادیده گرفته می‌شود.
         */
        if ($start !== null && $end !== null && $start > $end) {
            $start = null;
            $end   = null;
        }

        /*
         * ⚠️ باگ واقعی که در آزمون پیدا شد: تعداد روز یکی کم می‌شد.
         *
         *   بستهٔ ۳۰ روزه از ۱۹ آذر تا ۱۸ دی است. فاصلهٔ این دو تاریخ
         *   ۲۹ روز است، ولی **تعداد روزهای اشتراک ۳۰** است — چون روز
         *   شروع هم شمرده می‌شود.
         *
         *   اثرش کجا بود: نوار پیشرفت «۲۹ روز» نشان می‌داد و کاربر فکر
         *   می‌کرد یک روز کم گذاشته‌اند. +۱ همین را درست می‌کند.
         */
        $total = 0;
        if ($start && $end) {
            $total = joma_sub_days_between($start, $end) + 1;
            if ($total < 1) $total = 1;
        }

        /*
         * روزهای باقی‌مانده — +۱ شامل امروز.
         *
         *   چرا: روز اول یک بستهٔ ۳۰ روزه، فاصلهٔ امروز تا پایان ۲۹ است.
         *   ولی نوشتن «۲۹ روز باقی مانده» در روز اول، حس «یک روز کم
         *   گذاشته‌اند» می‌دهد. «۳۰ روز مانده» درست است و با «۳۰ روز»
         *   بالای کارت هم می‌خواند. روز آخر = ۱، نه صفر.
         */
        $left = 0;
        if ($end && $today <= $end) {
            $left = joma_sub_days_between($today, $end) + 1;
            if ($left < 1) $left = 1;
        }
        /*
         * «باقی‌مانده» هرگز از «کل» بیشتر نمی‌شود.
         * باگ لبه: رکوردی با پایان در آینده ولی شروع دورتر، ۴۲ روز
         * باقی‌مانده روی بستهٔ ۳۰ روزه نشان می‌داد. عددی که از کل بیشتر
         * باشد اولین چیزی است که کاربر را بی‌اعتماد می‌کند.
         */
        if ($total > 0 && $left > $total) $left = $total;

        /* وضعیت */
        if (!empty($rec['pending'])) {
            $state = 'pending';
            $state_fa = 'در انتظار فعال‌سازی';
        } elseif ($start && $today < $start) {
            /*
             * اشتراکی که از آینده شروع می‌شود.
             *
             * قبلاً در شاخهٔ «ثبت نشده» می‌افتاد و پیام «اشتراکی ثبت
             * نشده است» می‌داد — در حالی که رکورد وجود داشت. کاربر حق
             * داشت فکر کند ثبتش گم شده. حالا «در انتظار شروع» است و
             * تاریخ شروع را نشان می‌دهد.
             */
            $state = 'pending';
            $state_fa = 'در انتظار شروع';
        } elseif ($end && $today > $end) {
            $state = 'expired';
            $state_fa = 'تمام شده';
        } elseif ($start && $end && $today >= $start && $today <= $end) {
            $state = 'active';
            $state_fa = 'فعال';
        } else {
            $state = 'none';
            $state_fa = 'ثبت نشده';
        }

        /* درصد مصرف‌شده — برای نوار پیشرفت */
        $pct = 0;
        if ($total > 0 && $start) {
            $used = joma_sub_days_between($start, $today) + 1;   // روز شروع هم شمرده می‌شود
            if ($used < 0) $used = 0;
            if ($used > $total) $used = $total;
            $pct = (int) round(($used * 100) / $total);
        } elseif ($state === 'expired') {
            $pct = 100;
        }

        return array(
            'state'      => $state,
            'state_fa'   => $state_fa,
            'is_active'  => ($state === 'active'),
            'level'      => $level,
            'level_fa'   => joma_sub_level_label($level),
            'plan_name'  => isset($rec['plan_name']) ? (string) $rec['plan_name'] : '—',
            'days_total' => $total,
            'start'      => $start,
            'end'        => $end,
            'days_left'  => $left,
            'percent'    => $pct,
            'last_plan'  => isset($rec['last_plan']) ? $rec['last_plan'] : null,
            'history'    => (isset($rec['history']) && is_array($rec['history'])) ? $rec['history'] : array(),
            'has_record' => true,
            'activated_by' => isset($rec['activated_by']) ? (string) $rec['activated_by'] : '',
            'note'       => isset($rec['note']) ? (string) $rec['note'] : '',
        );
    }

    /* ================================================================ */
    /* ۲) محاسبهٔ تاریخ                                                   */
    /* ================================================================ */

    /**
     * فاصلهٔ دو تاریخ جلالی، بر حسب روز.
     *
     * از توابع جلالی خود جوما استفاده می‌کند (includes/jalali.php) —
     * نه از تاریخ میلادی مستقیم. دلیل: همهٔ تاریخ‌های پروژه جلالی‌اند و
     * اختلاف یک‌روزه در مرز ماه‌ها، کاربر را گیج می‌کند.
     *
     * @return int  مثبت اگر $b بعد از $a باشد
     */
    function joma_sub_days_between($a, $b)
    {
        if (!$a || !$b) return 0;
        if (!function_exists('jalali_to_gregorian')) return 0;

        $ta = joma_sub_ts($a);
        $tb = joma_sub_ts($b);
        if ($ta === null || $tb === null) return 0;

        return (int) round(($tb - $ta) / 86400);
    }

    /**
     * تاریخ جلالی ← timestamp (نیمه‌شب).
     */
    function joma_sub_ts($jalali)
    {
        $p = explode('-', (string) $jalali);
        if (count($p) !== 3) return null;
        $g = jalali_to_gregorian((int) $p[0], (int) $p[1], (int) $p[2]);
        if (!is_array($g) || count($g) !== 3) return null;
        return mktime(0, 0, 0, (int) $g[1], (int) $g[2], (int) $g[0]);
    }

    /**
     * تاریخ پایان از روی تاریخ شروع + تعداد روز.
     *
     * ⚠️ چرا «۳۰ روز» یک روز کم نمی‌شود:
     *    اگر شروع ۱ فروردین باشد و بسته ۳۰ روزه، آخرین روز ۳۰ فروردین
     *    است — یعنی ۲۹ روز بعد از شروع. این تفاوت یک‌روزه، منبع بیشترین
     *    شکایت کاربران در سیستم‌های اشتراک است. این‌جا صریح نوشته شده.
     *
     * @return string|null تاریخ جلالی پایان
     */
    function joma_sub_end_date($start_jalali, $days)
    {
        $days = (int) $days;
        if ($days < 1) return null;
        $ts = joma_sub_ts($start_jalali);
        if ($ts === null) return null;

        // روز آخر = شروع + (روزها - ۱)
        $endTs = $ts + (($days - 1) * 86400);
        $g = explode('-', date('Y-n-j', $endTs));
        $j = gregorian_to_jalali((int) $g[0], (int) $g[1], (int) $g[2]);

        return $j[0] . '-' . jalali_pad($j[1]) . '-' . jalali_pad($j[2]);
    }

    /* ================================================================ */
    /* ۳) برچسب‌ها                                                        */
    /* ================================================================ */

    /**
     * نام سطح.
     *
     * ⚠️ از همان نام‌های موجود پروژه استفاده می‌کند (access_label در
     *    helpers: ۱=عضو، ۲=پلاس، ۳=مربی، ۴=مدیر) تا دو واژگان متفاوت
     *    در یک سایت نداشته باشیم.
     */
    function joma_sub_level_label($level)
    {
        $m = array(1 => 'عضو', 2 => 'پلاس', 3 => 'مربی', 4 => 'مدیر');
        return isset($m[(int) $level]) ? $m[(int) $level] : '—';
    }

    /**
     * بسته‌های آماده — فقط برای نمایش و انتخاب در پنل.
     *
     * اعداد این‌جا «پیش‌فرض» هستند، نه قانون. هر بسته‌ای که مالک پروژه
     * بخواهد، با همین ساختار اضافه می‌شود. هیچ منطقی به این فهرست
     * وابسته نیست: قیمت و نام فقط نمایش داده می‌شوند.
     */
    function joma_sub_plans()
    {
        return array(
            30 => array('days' => 30,  'label' => '۳۰ روزه',  'level' => 1),
            45 => array('days' => 45,  'label' => '۴۵ روزه',  'level' => 1),
            60 => array('days' => 60,  'label' => '۶۰ روزه',  'level' => 1),
            90 => array('days' => 90,  'label' => '۹۰ روزه',  'level' => 2),
        );
    }

    /* ================================================================ */
    /* ۳.۵) نمایش                                                                 */
    /* ================================================================ */

    /**
     * تاریخ جلالی خوانا: «۱۹ آذر ۱۴۰۵»
     * خالی ⇒ خط تیره. نامعتبر ⇒ همان رشته، escape‌شده.
     *
     * ⚠️ این‌جا و با محافظ است، نه در صفحه — اگر روزی صفحه در یک
     *    درخواست دو بار require شود، تعریف داخل صفحه PHP را با
     *    «Cannot redeclare» می‌کشت.
     */
    if (!function_exists('joma_sub_fa_date')) {
        function joma_sub_fa_date($j)
        {
            if (!$j) return '—';
            $p = explode('-', (string) $j);
            if (count($p) !== 3) return e($j);
            $m = (int) $p[1];
            $d = (int) $p[2];
            $fa = array('۰','۱','۲','۳','۴','۵','۶','۷','۸','۹');
            $dn = str_replace(range(0, 9), $fa, (string) $d);
            $yn = str_replace(range(0, 9), $fa, (string) $p[0]);
            return $dn . ' ' . jalali_month_name($m) . ' ' . $yn;
        }
    }

    /* ================================================================ */
    /* ۴) نوشتن — فقط با درخواست صریح                                    */
    /* ================================================================ */

    /**
     * ثبت/تمدید اشتراک.
     *
     * ⚠️ این تابع خودش هیچ‌جا صدا زده نمی‌شود. در این مرحله فقط از پنل
     *    مدیر (با تأیید صریح) یا از یک اسکریپت دستی صدایش می‌زنیم.
     *    هیچ مسیری در سایت به‌طور خودکار اشتراک نمی‌سازد.
     *
     * @param int   $user_id
     * @param int   $days       تعداد روز
     * @param array $opts       level, plan_name, activated_by, note
     * @return array ok/error
     */
    function joma_sub_activate($user_id, $days, $opts = array())
    {
        $user_id = (int) $user_id;
        $days    = (int) $days;

        if ($user_id <= 0) return array('ok' => false, 'error' => 'کاربر نامعتبر است.');
        if ($days < 1 || $days > 3650) return array('ok' => false, 'error' => 'تعداد روز باید بین ۱ و ۳۶۵۰ باشد.');
        if (!function_exists('joma_kv_set_json')) return array('ok' => false, 'error' => 'انبار کلید/مقدار در دسترس نیست.');

        $today = jalali_today();
        $rec   = joma_sub_raw($user_id);

        /*
         * ⚠️ باگ طراحی که در آزمون پیدا شد و این‌جا رفع شده:
         *
         *   نسخهٔ اول، در تمدید، «شروع» را هم جلو می‌برد. نتیجه:
         *   کارت می‌نوشت «۵۹ روز باقی مانده» ولی پایینش «۳۰ روز»
         *   و «از ۱۸ آذر تا ۱۷ دی». کاربر دو عدد ناسازگار می‌دید و
         *   حق داشت فکر کند چیزی خراب است.
         *
         *   درست: «شروع» یعنی **اولین روز این دورهٔ پیوسته** و دست
         *   نمی‌خورد؛ فقط «پایان» جلو می‌رود. پس کارت می‌گوید
         *   «۵۹ روز باقی مانده · از ۱۹ آذر تا ۱۷ بهمن · ۶۰ روز» —
         *   سه عدد که با هم می‌خوانند.
         *
         *   تاریخ هر تمدید جداگانه در history می‌ماند، پس هیچ اطلاعاتی
         *   از دست نمی‌رود.
         */
        $activeNow = ($rec && !empty($rec['end']) && $rec['end'] >= $today);

        if ($activeNow && !empty($rec['start'])) {
            // تمدید روی اشتراک فعال: شروع همان شروع دورهٔ جاری می‌ماند
            $start = (string) $rec['start'];

            /* روزهای تازه از فردای پایان فعلی اضافه می‌شوند — نه از امروز،
               وگرنه روزهای باقی‌ماندهٔ کاربر می‌سوزد. */
            $ts = joma_sub_ts($rec['end']);
            if ($ts === null) return array('ok' => false, 'error' => 'تاریخ پایان فعلی خوانده نشد.');
            $base = $rec['end'];

            $g = explode('-', date('Y-n-j', $ts + 86400));
            $j = gregorian_to_jalali((int) $g[0], (int) $g[1], (int) $g[2]);
            $newBlockStart = $j[0] . '-' . jalali_pad($j[1]) . '-' . jalali_pad($j[2]);

            $end = joma_sub_end_date($newBlockStart, $days);
            if (!$end) return array('ok' => false, 'error' => 'محاسبهٔ تاریخ پایان ممکن نشد.');
        } else {
            // اشتراک تازه (یا منقضی‌شده): از امروز
            $start = $today;
            $base  = null;
            $newBlockStart = $today;

            $end = joma_sub_end_date($start, $days);
            if (!$end) return array('ok' => false, 'error' => 'محاسبهٔ تاریخ پایان ممکن نشد.');
        }

        $level = isset($opts['level']) ? (int) $opts['level'] : 1;
        $name  = isset($opts['plan_name']) ? (string) $opts['plan_name']
                                           : (function_exists('joma_sub_fa_num')
                                              ? joma_sub_fa_num($days) . ' روزه'
                                              : $days . ' روزه');

        /* تاریخچه — فقط ۲۰ مورد آخر نگه داشته می‌شود تا ردیف بی‌نهایت رشد نکند */
        $history = ($rec && isset($rec['history']) && is_array($rec['history'])) ? $rec['history'] : array();
        // تاریخچه: بازهٔ همین بلوکِ تازه (نه کل دوره) — تا هر تمدید جدا دیده شود
        $history[] = array(
            'at'     => $today,
            'days'   => $days,
            'start'  => $newBlockStart,
            'end'    => $end,
            'level'  => $level,
            'name'   => $name,
            'by'     => isset($opts['activated_by']) ? (string) $opts['activated_by'] : '',
        );
        if (count($history) > 20) $history = array_slice($history, -20);

        $new = array(
            'start'        => $start,
            'end'          => $end,
            'days'         => $days,
            'level'        => $level,
            'plan_name'    => $name,
            'last_plan'    => $name,
            'history'      => $history,
            'activated_by' => isset($opts['activated_by']) ? (string) $opts['activated_by'] : '',
            'note'         => isset($opts['note']) ? (string) $opts['note'] : '',
            'updated_at'   => joma_sub_now(),
            'version'      => JOMA_SUB_VERSION,
        );

        $ok = joma_kv_set_json(joma_sub_key($user_id), $new);
        if (!$ok) return array('ok' => false, 'error' => 'ذخیره در دیتابیس ممکن نشد.');

        return array('ok' => true, 'start' => $start, 'end' => $end, 'days' => $days);
    }

    /**
     * برداشتن اشتراک یک کاربر.
     *
     * ⚠️ فقط رکورد اشتراک را پاک می‌کند. به هیچ دادهٔ دیگری دست نمی‌زند:
     *    نه برنامه‌ها، نه رویدادها، نه حال، نه پیام‌ها، نه حساب.
     */
    function joma_sub_clear($user_id)
    {
        if (!function_exists('joma_kv_forget')) return array('ok' => false, 'error' => 'انبار در دسترس نیست.');
        $had = (bool) joma_sub_raw($user_id);
        joma_kv_forget(joma_sub_key($user_id));
        return array('ok' => true, 'had' => $had);
    }

    /* ================================================================ */
    /* ۵) کمکی‌ها                                                         */
    /* ================================================================ */

    /** عدد لاتین ← فارسی، برای متن‌های نمایشی */
    function joma_sub_fa_num($n)
    {
        $fa = array('۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹');
        return str_replace(range(0, 9), $fa, (string) $n);
    }

    function joma_sub_now()
    {
        return date('Y-m-d H:i:s');
    }

    /**
     * آیا این کاربر مجاز است کسی را مدیریت کند؟
     *
     * همان قاعدهٔ جاهای دیگر پروژه — نه یک قاعدهٔ تازه.
     */
    function joma_sub_can_manage($user = null)
    {
        if (!$user) return false;
        if (!isset($user['role_key']) || $user['role_key'] !== 'admin') return false;
        if (!function_exists('has_perm') || !has_perm('ADMIN_ACCESS')) return false;
        return true;
    }
}
