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
     * چاپ کارت نصب.
     *
     * @param string $variant  'settings' (کامل، با راهنما) یا 'compact'
     */
    function ntf_pwa_install_card($variant = 'settings') {
        $urls = ntf_pwa_asset_urls();
        $uid  = 'ntf-pwa-' . substr(md5(uniqid('', true)), 0, 6);
        ?>
<section class="card" id="<?php echo e($uid); ?>-card" style="margin-top:16px">
  <div class="k">جوما روی صفحهٔ اصلی گوشی</div>

  <p class="tiny" style="margin-top:6px;line-height:2">
    اگر جوما را روی صفحهٔ اصلی بگذاری، مثل یک اپ باز می‌شود — بدون نوار آدرس —
    و در آیفون <b>اعلان بیرونی فقط در همین حالت کار می‌کند</b>.
  </p>

  <!-- حالت الف: نصب‌شده -->
  <div id="<?php echo e($uid); ?>-installed" style="display:none">
    <p class="tiny" style="margin-top:8px;color:#067647">
      ✓ جوما روی این دستگاه نصب شده و از همین حالت باز شده است.
    </p>
  </div>

  <!-- حالت ب: می‌شود نصب کرد -->
  <div id="<?php echo e($uid); ?>-can" style="display:none">
    <p style="margin-top:10px">
      <button class="btn sm" type="button" id="<?php echo e($uid); ?>-btn">نصب روی صفحهٔ اصلی</button>
    </p>
    <p class="tiny" id="<?php echo e($uid); ?>-msg" style="margin-top:8px;line-height:2"></p>
  </div>

  <!-- حالت ج: مرورگر دکمهٔ نصب نمی‌دهد (اندروید/آیفون/فایرفاکس) -->
  <div id="<?php echo e($uid); ?>-manual" style="display:none">
    <div id="<?php echo e($uid); ?>-manual-android" style="display:none">
      <p class="tiny" style="margin-top:8px;line-height:2">
        در کروم اندروید: منوی سه‌نقطه (⋮) ← <b>Add to Home screen</b>
        (یا <b>Install app</b>) ← <b>Install</b>.
      </p>
    </div>
    <div id="<?php echo e($uid); ?>-manual-ios" style="display:none">
      <p class="tiny" style="margin-top:8px;line-height:2">
        در آیفون باید از <b>Safari</b> باز کنی (نه کروم): دکمهٔ
        <b>Share</b> (مربع با فلش) ← <b>Add to Home Screen</b> ←
        <b>Add</b>. بعد جوما را از آیکون صفحهٔ اصلی باز کن.
      </p>
    </div>
    <div id="<?php echo e($uid); ?>-manual-desktop" style="display:none">
      <p class="tiny" style="margin-top:8px;line-height:2">
        در کامپیوتر: در نوار آدرس، سمت راست، آیکون
        <b>نصب</b> (⊕ یا مانیتور با فلش) را بزن — یا از منوی مرورگر
        <b>Install</b> را انتخاب کن.
      </p>
    </div>
  </div>

  <!-- حالت د: مرورگر پشتیبانی نمی‌کند -->
  <div id="<?php echo e($uid); ?>-none" style="display:none">
    <p class="tiny" style="margin-top:8px;line-height:2;opacity:.8">
      این مرورگر از نصب روی صفحهٔ اصلی پشتیبانی نمی‌کند. پیام‌ها همچنان در
      مرکز اعلان جوما برایت می‌مانند.
    </p>
  </div>
</section>

<script>
(function () {
  var UID = <?php echo json_encode($uid); ?>;
  function $(s) { return document.getElementById(UID + s); }
  function show(el, yes) { if (el) el.style.display = yes ? '' : 'none'; }

  var card = $( '-card' );
  if (!card) return;

  /* ---- ۱) الان نصب‌شده است؟ ---- */
  var standalone = false;
  try {
    standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
              || window.navigator.standalone === true;
  } catch (e) {}

  if (standalone) { show($('-installed'), true); return; }

  /* ---- ۲) این مرورگر چیست؟ ---- */
  var ua = navigator.userAgent || '';
  var isIOS = /iPad|iPhone|iPod/.test(ua)
           || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var isAndroid = /Android/i.test(ua);
  var isSafari = /Safari/.test(ua) && !/Chrome|CriOS|Edg|OPR|Firefox|FxiOS/.test(ua);

  var canPrompt = false;
  var deferred = null;

  /* ---- ۳) رویداد نصب کروم ---- */
  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferred = e;
    canPrompt = true;
    show($('-manual'), false);
    show($('-none'), false);
    show($('-can'), true);
  });

  /* اگر نصب شد، کارت را به حالت «نصب‌شده» ببر — بدون نوسازی صفحه */
  window.addEventListener('appinstalled', function () {
    show($('-can'), false);
    show($('-manual'), false);
    show($('-installed'), true);
  });

  function paintManual() {
    show($('-can'), false);
    show($('-installed'), false);
    show($('-none'), false);
    show($('-manual'), true);
    show($('-manual-ios'), isIOS && isSafari);
    show($('-manual-android'), isAndroid && !isIOS);
    show($('-manual-desktop'), !isIOS && !isAndroid);
  }

  /* ---- ۴) منتظر رویداد بمان، ولی بی‌نهایت نه ---- */
  setTimeout(function () {
    if (canPrompt) return;
    if (isIOS || isAndroid) { paintManual(); return; }
    /*
     * کامپیوتر: کروم رویداد را دیر می‌فرستد (بعد از چند بازدید).
     * اگر نیامد، راهنمای دستی نشان می‌دهیم — نه «پشتیبانی نمی‌شود»،
     * چون در عمل منوی مرورگر همیشه نصب را ممکن می‌کند.
     */
    paintManual();
  }, 1200);

  /* ---- ۵) دکمهٔ نصب ---- */
  var btn = $('-btn');
  if (btn) {
    btn.addEventListener('click', function () {
      if (!deferred) {
        var m = $('-msg');
        if (m) {
          m.textContent = 'مرورگر دکمهٔ نصب نداد. از منوی مرورگر نصب کن — راهنمایش پایین همین کارت است.';
          m.style.color = '#b42318';
        }
        paintManual();
        return;
      }
      btn.disabled = true;
      deferred.prompt();
      deferred.userChoice.then(function (choice) {
        btn.disabled = false;
        deferred = null;
        canPrompt = false;
        if (choice && choice.outcome === 'accepted') {
          show($('-can'), false);
          show($('-installed'), true);
        } else {
          paintManual();
        }
      }).catch(function () { btn.disabled = false; paintManual(); });
    });
  }
})();
</script>
        <?php
    }
}
