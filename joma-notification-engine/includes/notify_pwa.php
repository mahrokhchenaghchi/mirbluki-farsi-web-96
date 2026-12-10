<?php
/**
 * JOMA — موتور اعلان · کارت «نصب جوما روی صفحهٔ اصلی» (PWA)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۲۶ (PWA)، §۱۳
 *
 * چرا این فایل وجود دارد:
 *   PWA از فاز ۲ نصب می‌شد، ولی هیچ‌جای رابط کاربر دکمه یا راهنمایی برای
 *   نصب نداشت. کاربر باید حدس می‌زد که از منوی مرورگر چنین کاری ممکن است.
 *   مهم‌تر: در آیفون، اعلان بیرونی **فقط** وقتی کار می‌کند که جوما روی
 *   صفحهٔ اصلی نصب شده باشد — یعنی بدون این راهنما، نصف کاربران هرگز
 *   نمی‌توانستند اعلان بگیرند و دلیلش را هم نمی‌دانستند.
 *
 * قواعد این کارت (هم‌راستا با اصل «اجازه، نه فرض»):
 *   · هیچ‌چیز به‌زور نصب نمی‌شود؛ فقط دکمه و راهنما.
 *   · اگر مرورگر از نصب پشتیبانی نکند، کارت بی‌صدا پنهان می‌شود — نه خطا.
 *   · هرگز پیام «نصب کن وگرنه…» داده نمی‌شود. اعلان درون‌برنامه‌ای همیشه هست.
 */

if (!function_exists('ntf_pwa_installed_hint')) {

    /**
     * آیا کاربر الان داخل «حالت نصب‌شده» است؟
     *
     * راه اول (استاندارد و قابل اعتماد): display-mode: standalone
     * راه دوم (فقط iOS قدیمی): navigator.standalone
     *
     * این تابع فقط سمت مرورگر معنا دارد؛ در PHP اثری ندارد و برای
     * هم‌نامی با الگوی بقیهٔ فایل‌ها این‌جا نگه داشته شده.
     */
    function ntf_pwa_asset_urls() {
        $out = array('manifest' => '', 'icon' => '');
        if (!function_exists('joma_url')) return $out;

        $base = 'joma-notification-engine/assets/';
        $out['manifest'] = joma_url($base . 'ntf-manifest.webmanifest');
        $out['icon']     = joma_url($base . 'ntf-icon-192.png');

        // پارامتر نشست را از آدرس‌های نصب بردار — همان باگی که Service Worker
        // را خواباند، در manifest هم کش تازه می‌سازد.
        foreach ($out as $k => $v) {
            $v = preg_replace('/([?&])joma_sid=[^&]*(&|$)/', '$1', (string) $v);
            $out[$k] = rtrim(str_replace(array('?&', '&&'), array('?', '&'), $v), '?&');
        }
        return $out;
    }

    /**
     * آدرس ثابت یک فایل موتور — بدون پارامتر نشست.
     *
     * ⚠️ چرا لازم است: joma_url() به هر آدرسی joma_sid می‌چسباند. برای
     * فایل‌های ایستا (js، manifest، آیکون) این فقط باعث کش تازه در هر
     * ورود می‌شود؛ و برای Service Worker فاجعه بود (هر نشست = یک
     * registration جدا). هرجا فایل ایستا را به مرورگر می‌دهیم، از این
     * تابع رد می‌شود.
     */
    function ntf_static_url($path) {
        $u = function_exists('joma_url') ? joma_url($path) : $path;
        $u = preg_replace('/([?&])joma_sid=[^&]*(&|$)/', '$1', (string) $u);
        return rtrim(str_replace(array('?&', '&&'), array('?', '&'), $u), '?&');
    }

    /**
     * بارگذاری دارایی‌های مشترک نصب (CSS + JS) — فقط یک بار در هر صفحه.
     *
     * چرا این‌جا و نه در layout.php:
     *   layout.php برای ویرایش آزاد نیست؛ نصب‌کننده فقط یک بلوک کوچک در
     *   انتهای آن می‌گذارد (PATCH-28) که همین تابع و کارت صفحهٔ اصلی را
     *   صدا می‌زند. بقیهٔ صفحه‌ها دست نمی‌خورند.
     */
    function ntf_install_assets() {
        if (!empty($GLOBALS['__ntf_install_assets'])) return;
        $GLOBALS['__ntf_install_assets'] = 1;

        $base = rtrim((string) (isset($GLOBALS['JOMA_BASE']) ? $GLOBALS['JOMA_BASE'] : ''), '/');
        $css  = $base . '/joma-notification-engine/assets/ntf-install.css';
        $js   = $base . '/joma-notification-engine/assets/ntf-install.js';

        /*
         * ⚠️ آدرس با joma_url ساخته نمی‌شود.
         * دلیل: joma_url پارامتر joma_sid (شناسهٔ نشست) را به هر آدرس
         * می‌چسباند. برای فایل ایستا یعنی هر ورود یک آدرس تازه ⇒ مرورگر
         * فایل را از نو دانلود می‌کند. بدتر از آن، همین باگ باعث می‌شد
         * Service Worker در هر نشست دوباره ثبت شود و اشتراک اعلانِ قبلی
         * یتیم بماند. این درس در فاز ۱–۲ گران تمام شد.
         */
        echo '<link rel="stylesheet" href="' . e($css) . '">' . "\n";

        /*
         * کارت پیشنهاد فقط در «صفحهٔ اصلی».
         *
         * خواستهٔ مالک: «نباید در هر بار بازشدن همهٔ صفحه‌ها بیاید».
         * پس به‌جای این‌که جاوااسکریپت آدرس را حدس بزند، خودِ PHP که
         * مسیر درخواست را می‌داند این پرچم را می‌دهد. یک منبع حقیقت.
         */
        $home = function_exists('ntf_is_home_request') ? ntf_is_home_request() : false;

        $cfg = array(
            'promo'       => (bool) $home,
            'promoTitle'  => 'برای دسترسی سریع‌تر، جوما را روی صفحهٔ اصلی دستگاه خود نصب کنید.',
            'promoButton' => 'نصب جوما',
            'promoLater'  => 'بعداً',
        );
        echo '<script>window.JOMA_NTF_INSTALL = '
           . json_encode($cfg, JSON_UNESCAPED_UNICODE) . ';</script>' . "\n";
        echo '<script src="' . e($js) . '" defer></script>' . "\n";
    }

    /**
     * کارت نصب در صفحهٔ تنظیمات اعلان و مرکز اعلان.
     *
     * @param string $variant  'settings' (کامل) یا 'compact'
     */
    function ntf_pwa_install_card($variant = 'settings') {
        ntf_install_assets();
        $compact = ($variant === 'compact');
        ?>
<section class="card" style="margin-top:16px" data-joma-install-box>
  <div class="k">جوما روی صفحهٔ اصلی گوشی</div>

  <p class="tiny" style="margin-top:6px;line-height:2">
    <?php if ($compact): ?>
      جوما را روی صفحهٔ اصلی بگذار تا مثل یک اپ باز شود — در آیفون
      <b>اعلان بیرونی فقط در همین حالت کار می‌کند</b>.
    <?php else: ?>
      اگر جوما را روی صفحهٔ اصلی بگذاری، مثل یک اپ باز می‌شود — بدون نوار آدرس —
      و در آیفون <b>اعلان بیرونی فقط در همین حالت کار می‌کند</b>.
    <?php endif; ?>
  </p>

  <!-- حالت الف: نصب‌شده -->
  <p class="tiny" style="margin-top:8px;color:#067647;display:none"
     data-joma-install-when="installed">
    ✓ جوما روی این دستگاه نصب شده و از همین حالت باز شده است.
  </p>

  <!-- حالت ب: هنوز نصب نشده -->
  <div data-joma-install-when="not">
    <p style="margin-top:10px">
      <button class="btn sm" type="button"
              data-joma-install
              data-joma-install-manual-label="راهنمای نصب جوما">نصب جوما روی صفحهٔ اصلی</button>
    </p>
    <p class="joma-install-msg" style="margin-top:8px"></p>
    <p class="tiny" style="margin-top:6px;line-height:2;opacity:.78">
      نصب فقط با تأیید خودت انجام می‌شود. اگر مرورگرت پنجرهٔ نصب نداد،
      راهنمای گام‌به‌گام باز می‌شود.
    </p>
  </div>
</section>
        <?php
    }

    /**
     * آیا این درخواست برای «صفحهٔ اصلی» است؟
     *
     * صفحهٔ اصلی دو حالت دارد: p=home (مهمان) و آدرس بدون پارامتر (کاربر
     * واردشده هم همان را می‌بیند). هر دو باید کارت را ببینند.
     *
     * ⚠️ چرا فقط این‌جا:
     *   خواستهٔ مالک صریح بود: «نباید در هر بار بازشدن همهٔ صفحه‌ها بیاید».
     */
    function ntf_is_home_request() {
        $p = isset($_GET['p']) ? (string) $_GET['p'] : '';
        return ($p === '' || $p === 'home');
    }
}
