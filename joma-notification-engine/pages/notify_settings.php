<?php
/**
 * JOMA — تنظیمات اعلان (سمت کاربر)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۵.۱، §۵.۲، §۸.۳
 *
 * مسیر: index.php?p=notify_settings
 *
 * قاعده: هر دسته یک کلید روشن/خاموش دارد. «امنیت حساب» قابل خاموش‌کردن نیست
 * (گروه A، §۴.۳) — و این محدودیت صریح گفته می‌شود، نه پنهان.
 */

require_login();
$u = current_user();

if (!function_exists('ntf_prefs_get')) {
    joma_header('تنظیمات اعلان‌ها', array());
    echo '<div class="card"><b>تنظیمات اعلان‌ها در دسترس نیست.</b>';
    echo '<p class="lede" style="margin-top:6px">این بخش در حال آماده‌سازی است.</p>';
    echo '<p><a class="btn sec" href="' . e(joma_url('index.php?p=dashboard')) . '">بازگشت</a></p></div>';
    joma_footer();
    return;
}

$ok = '';
$err = '';
$cats = ntf_categories();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = isset($_POST['action']) ? (string) $_POST['action'] : '';

    if ($action === 'save') {
        $patch = array('categories' => array());

        foreach ($cats as $key => $meta) {
            $on = !empty($_POST['cat_' . $key]);
            // امنیت حساب: هرگز خاموش نمی‌شود
            if ($key === 'account') $on = true;
            $patch['categories'][$key] = array('inapp' => $on);
        }

        // ساعات سکوت
        $quietOn = !empty($_POST['quiet_on']);
        $qs = isset($_POST['quiet_start']) ? trim((string) $_POST['quiet_start']) : '';
        $qe = isset($_POST['quiet_end'])   ? trim((string) $_POST['quiet_end'])   : '';
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $qs)) $qs = '23:00';
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $qe)) $qe = '08:00';

        $patch['quiet_hours'] = array(
            'enabled'  => $quietOn,
            'start'    => $qs,
            'end'      => $qe,
            'timezone' => NTF_TZ,
        );

        $patch['hide_brand_icon'] = !empty($_POST['hide_brand_icon']);

        if (ntf_prefs_set((int) $u['id'], $patch)) {
            $ok = 'ذخیره شد.';
        } else {
            $err = 'ذخیره نشد. لطفاً دوباره امتحان کن.';
        }

    } elseif ($action === 'reset_engagement') {
        ntf_eng_reset_self((int) $u['id']);
        $ok = 'اعلان‌ها به حالت عادی برگشتند.';

    } else {
        $err = 'درخواست نامعتبر.';
    }
}

$prefs  = ntf_prefs_get((int) $u['id']);
$status = ntf_user_status((int) $u['id']);

joma_header('تنظیمات اعلان‌ها', array(
    array('label' => 'داشبورد', 'href' => joma_url('index.php?p=dashboard')),
    array('label' => 'اعلان‌ها', 'href' => joma_url('index.php?p=notifications')),
    array('label' => 'تنظیمات اعلان‌ها'),
));
?>

<?php joma_v2_pagehead('اعلان‌ها', 'اعلان‌ها را خودت تنظیم کن', 'هر چیزی که نمی‌خواهی، همین‌جا خاموش کن.', ''); ?>

<?php if ($ok) echo '<p class="toast ok">' . e($ok) . '</p>'; ?>
<?php if ($err) echo '<p class="toast bad">' . e($err) . '</p>'; ?>

<form method="post">
  <?php echo csrf_field(); ?>
  <input type="hidden" name="action" value="save">

  <div class="grid grid-2">

    <!-- ==================== دسته‌ها ==================== -->
    <section class="card">
      <div class="k">چه چیزی برایت بیاید؟</div>
      <p class="tiny" style="margin-top:4px">هر کدام را جدا می‌توانی خاموش کنی.</p>

      <div class="profile-list" style="margin-top:10px">
        <?php foreach ($cats as $key => $meta) {
            $isAccount = ($key === 'account');
            $checked = $isAccount ? true : ntf_prefs_allows($prefs, $key, 'inapp');
        ?>
          <label class="row" style="display:flex;align-items:center;gap:8px;cursor:<?php echo $isAccount ? 'default' : 'pointer'; ?>">
            <input type="checkbox" name="cat_<?php echo e($key); ?>" value="1"
                   <?php echo $checked ? 'checked' : ''; ?>
                   <?php echo $isAccount ? 'disabled' : ''; ?>>
            <span style="flex:1">
              <?php echo e($meta['label']); ?>
              <?php if ($isAccount) { ?>
                <span class="tiny" style="display:block;color:var(--muted,#888)">همیشه روشن — برای امنیت حسابت</span>
              <?php } ?>
            </span>
          </label>
        <?php } ?>
      </div>

      <?php if ($prefs['categories']['account']['inapp'] === true) { ?>
        <input type="hidden" name="cat_account" value="1">
      <?php } ?>
    </section>

    <!-- ==================== سکوت و نمایش ==================== -->
    <section class="card">
      <div class="k">چه ساعتی ساکت باشد؟</div>

      <label class="row" style="display:flex;align-items:center;gap:8px;margin-top:10px;cursor:pointer">
        <input type="checkbox" name="quiet_on" value="1" <?php echo !empty($prefs['quiet_hours']['enabled']) ? 'checked' : ''; ?>>
        <span>در ساعات مشخصی اعلان نیاید</span>
      </label>

      <div class="grid grid-2" style="margin-top:10px">
        <label>
          <span class="tiny">از ساعت</span>
          <input class="inp" type="time" name="quiet_start"
                 value="<?php echo e($prefs['quiet_hours']['start']); ?>">
        </label>
        <label>
          <span class="tiny">تا ساعت</span>
          <input class="inp" type="time" name="quiet_end"
                 value="<?php echo e($prefs['quiet_hours']['end']); ?>">
        </label>
      </div>

      <p class="tiny" style="margin-top:8px">
        اعلان امنیتی حساب، حتی در ساعات سکوت هم می‌رسد — چون ممکن است فوری باشد.
      </p>

      <hr style="margin:14px 0;border:0;border-top:1px solid var(--line,#eee)">

      <div class="k">نمایش</div>
      <label class="row" style="display:flex;align-items:center;gap:8px;margin-top:8px;cursor:pointer">
        <input type="checkbox" name="hide_brand_icon" value="1"
               <?php echo !empty($prefs['hide_brand_icon']) ? 'checked' : ''; ?>>
        <span>نام جوما کنار اعلان‌ها نمایش داده نشود</span>
      </label>
      <p class="tiny" style="margin-top:6px">
        اگر خاموشش کنی، نام جوما روی اعلان‌ها می‌ماند تا بدانی از کجا آمده.
      </p>
    </section>

  </div>

  <p style="margin-top:14px">
    <button class="btn" type="submit">ذخیره</button>
  </p>
</form>

<!-- ==================== اعلان روی دستگاه (Web Push) ==================== -->
<section class="card" style="margin-top:16px" id="ntf-push-card">
  <div class="k">اعلان روی گوشی و کامپیوتر</div>

  <p class="tiny" style="margin-top:6px;line-height:2">
    اگر این را روشن کنی، وقتی جوما بسته باشد هم اعلان روی صفحه‌ات می‌آید —
    به‌شرط این که خودت اجازه بدهی. هر وقت بخواهی خاموشش می‌کنی.
  </p>

  <!-- حالت ۱: مرورگر پشتیبانی نمی‌کند -->
  <div id="ntf-push-unsupported" style="display:none">
    <p class="tiny" style="margin-top:8px">
      مرورگری که الان استفاده می‌کنی از این قابلیت پشتیبانی نمی‌کند.
      پیام‌ها همچنان در مرکز اعلان جوما برایت می‌مانند و چیزی از دست نمی‌رود.
    </p>
  </div>

  <!-- حالت ۲: آیفون بدون نصب -->
  <div id="ntf-push-ios" style="display:none">
    <p class="tiny" style="margin-top:8px;line-height:2">
      در آیفون، اعلان فقط وقتی کار می‌کند که جوما روی صفحهٔ اصلی نصب شده باشد:
      <br>دکمهٔ <b>Share</b> (مربع با فلش) ← <b>Add to Home Screen</b> ← بعد جوما را از
      آیکون صفحهٔ اصلی باز کن و همین‌جا روشنش کن.
    </p>
  </div>

  <!-- حالت ۳: قابل استفاده -->
  <div id="ntf-push-main" style="display:none">
    <div id="ntf-push-status" class="tiny" style="margin:10px 0;line-height:2"></div>

    <div class="btn-row" style="display:flex;gap:8px;flex-wrap:wrap">
      <button class="btn sm" type="button" id="ntf-push-on">فعال‌کردن اعلان</button>
      <button class="btn sec sm" type="button" id="ntf-push-off" style="display:none">خاموش‌کردن</button>
    </div>

    <p class="tiny" id="ntf-push-msg" style="margin-top:10px;line-height:2"></p>
  </div>
</section>

<script>
window.JOMA_NTF_PUSH_CFG = {
  api: <?php echo json_encode(joma_url('joma-notification-engine/api/notify_subscribe.php'), JSON_UNESCAPED_UNICODE); ?>,
  <?php
  /*
   * ⚠️ باگ بنیادی که اعلان را کامل خواباند.
   *
   * joma_url() به هر آدرسی پارامتر joma_sid (شناسهٔ نشست) می‌چسباند.
   * برای Service Worker این فاجعه است:
   *
   *   /joma/ntf-sw.js?joma_sid=A   ← ورود اول
   *   /joma/ntf-sw.js?joma_sid=B   ← ورود دوم
   *
   * مرورگر هر آدرس متفاوت را یک registration **جدا** می‌داند. پس با هر
   * ورود تازه، یک Service Worker تازه ثبت می‌شد و اشتراک Push قبلی
   * بی‌صاحب می‌ماند. و آدرس حاوی شناسهٔ نشستِ منقضی، بعداً هنگام
   * به‌روزرسانی SW شکست می‌خورد — و اعلان کامل قطع می‌شد.
   *
   * راه‌حل: آدرس ثابت و بدون نشست. نسخه در ntf-push.js اضافه می‌شود.
   */
  $__swUrl = joma_url('ntf-sw.js');
  $__swUrl = preg_replace('/([?&])joma_sid=[^&]*(&|$)/', '$1', $__swUrl);
  $__swUrl = rtrim(str_replace(array('?&', '&&'), array('?', '&'), $__swUrl), '?&');
  ?>
  sw:  <?php echo json_encode($__swUrl, JSON_UNESCAPED_UNICODE); ?>,
  scope: <?php echo json_encode(rtrim($GLOBALS['JOMA_BASE'], '/') . '/', JSON_UNESCAPED_UNICODE); ?>,
  scopePrefix: <?php echo json_encode(rtrim($GLOBALS['JOMA_BASE'], '/'), JSON_UNESCAPED_UNICODE); ?>,
  csrf: <?php echo json_encode(csrf_token(), JSON_UNESCAPED_UNICODE); ?>
};
</script>
<script src="<?php echo e(joma_url('ntf-push.js')); ?>" defer></script>
<script>
(function () {
  function $(id) { return document.getElementById(id); }
  function show(el, yes) { if (el) el.style.display = yes ? '' : 'none'; }

  function paint(st) {
    var card = $('ntf-push-card');
    if (!card) return;

    if (!st.supported) { show($('ntf-push-unsupported'), true); return; }
    if (st.iosNeedsInstall) { show($('ntf-push-ios'), true); return; }

    show($('ntf-push-main'), true);

    var on = $('ntf-push-on'), off = $('ntf-push-off'), box = $('ntf-push-status');

    if (st.permission === 'denied') {
      box.innerHTML = 'مجوز اعلان در مرورگر رد شده است. برای روشن‌کردن، از تنظیمات'
        + ' مرورگر (قفل کنار آدرس سایت ← اعلان‌ها) اجازه بده، بعد این صفحه را نوسازی کن.'
        + '<br>پیام‌هایت همچنان در مرکز اعلان جوما می‌مانند.';
      show(on, false); show(off, false);
      return;
    }

    if (st.subscribed) {
      box.innerHTML = 'اعلان روی این دستگاه <b>روشن</b> است'
        + (st.serverActive > 1 ? ' — و روی ' + st.serverActive + ' دستگاه دیگر.' : '.')
        + '<br>یعنی وقتی جوما بسته باشد هم خبردار می‌شوی.';
      show(on, false); show(off, true);
    } else {
      /*
       * دو حالت متفاوت که قبلاً یکی دیده می‌شد:
       *   · گوشی اشتراک دارد ولی سرور ندارد  (ناهمخوان)
       *   · هیچ‌کدام ندارند
       * حالت اول نیاز به توضیح دارد وگرنه کاربر فکر می‌کند سیستم خراب است.
       */
      if (st.hasLocalSub) {
        box.innerHTML = 'اعلان روی این دستگاه <b>ناهمخوان</b> است:'
          + ' گوشی آماده است ولی سرور این دستگاه را نمی‌شناسد.'
          + '<br>دکمهٔ زیر را بزن — همین حالا هم‌خوان می‌شود و اعلان برمی‌گردد.';
      } else {
        box.innerHTML = 'اعلان روی این دستگاه <b>خاموش</b> است.';
      }
      show(on, true); show(off, false);
    }

    if (!st.ready) {
      box.innerHTML += '<br><span style="opacity:.75">اعلان بیرونی هنوز روی سرور تنظیم نشده؛'
        + ' به مدیر بگو کلید اعلان را تنظیم کند.</span>';
      show(on, false);
    }
  }

  function msg(t, isErr) {
    var m = $('ntf-push-msg');
    if (!m) return;
    m.textContent = t || '';
    m.style.color = isErr ? '#b42318' : '#067647';
  }

  function refresh() {
    if (!window.JomaPush) return;
    window.JomaPush.getState().then(paint).catch(function () {});
  }

  document.addEventListener('DOMContentLoaded', function () {
    refresh();

    var on = $('ntf-push-on');
    if (on) on.addEventListener('click', function () {
      var btn = this;
      btn.disabled = true;
      btn.textContent = 'در حال فعال‌سازی…';
      msg('');

      window.JomaPush.enable().then(function (r) {
        if (r && r.linked === false) {
          msg('اشتراک در سرور ثبت نشد. دوباره «فعال‌کردن اعلان» را بزن.', true);
        } else {
          msg('اعلان روشن شد. حالا اگر جوما بسته باشد هم خبردار می‌شوی.');
        }
        refresh();
      }).catch(function (e) {
        msg(e && e.message ? e.message : 'روشن نشد.', true);
      }).then(function () {
        btn.disabled = false;
        btn.textContent = 'فعال‌کردن اعلان';
      });
    });

    var off = $('ntf-push-off');
    if (off) off.addEventListener('click', function () {
      if (!window.confirm('اعلان روی این دستگاه خاموش شود؟ پیام‌ها همچنان در مرکز اعلان می‌مانند.')) return;
      var btn = this;
      btn.disabled = true;
      window.JomaPush.disable(false).then(function () {
        msg('خاموش شد. پیام‌ها همچنان در مرکز اعلان جوما برایت می‌مانند.');
        refresh();
      }).catch(function () {
        msg('خاموش نشد. دوباره تلاش کن.', true);
      }).then(function () { btn.disabled = false; });
    });
  });
})();
</script>

<?php
/*
 * کارت «نصب روی صفحهٔ اصلی».
 * در آیفون اعلان بیرونی فقط در حالت نصب‌شده کار می‌کند؛ بدون این کارت
 * کاربر نمی‌دانست چرا اعلانش نمی‌آید. کارت اگر پشتیبانی نباشد پنهان می‌شود.
 */
if (function_exists('ntf_pwa_install_card')) {
    ntf_pwa_install_card('settings');
}
?>

<!-- ==================== وضعیت و بازنشانی ==================== -->
<section class="card" style="margin-top:16px">
  <div class="k">وضعیت</div>
  <div class="profile-list" style="margin-top:8px">
    <div class="row"><span>حالت</span><b><?php echo e($status['level_label']); ?></b></div>
    <?php if ((int) $status['cap_week'] > 0) { ?>
      <div class="row"><span>سهم این هفته</span><b><?php echo (int) $status['left_week']; ?> از <?php echo (int) $status['cap_week']; ?> باقی</b></div>
    <?php } ?>
  </div>

  <?php if ((int) $status['level'] > 0) { ?>
    <p class="tiny" style="margin-top:10px">
      وقتی مدتی با اعلان‌ها کاری نداشته باشی، جوما خودش کم‌تر می‌فرستد.
      این برای آرامش توست، نه تنبیه. و هر وقت بخواهی، این‌جا برمی‌گردد.
    </p>
    <form method="post" style="margin-top:8px">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="reset_engagement">
      <button class="btn sec sm" type="submit">برگرد به حالت عادی</button>
    </form>
  <?php } else { ?>
    <p class="tiny" style="margin-top:10px">
      اعلان‌ها در حالت عادی هستند — سقف کامل هفتگی برایت فعال است.
    </p>
  <?php } ?>
</section>

<?php joma_footer(); ?>
