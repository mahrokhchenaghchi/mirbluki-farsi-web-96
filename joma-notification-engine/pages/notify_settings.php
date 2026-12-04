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
