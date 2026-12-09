<?php
/**
 * JOMA — مرکز اعلان (سمت کاربر)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۸
 *
 * مسیر: index.php?p=notifications
 * نیاز: ورود کاربر · هیچ دسترسی مدیریتی لازم نیست.
 */

require_login();
$u = current_user();

// تصویر پیام (اختیاری)
if (is_file(dirname(__FILE__) . '/../joma-notification-engine/includes/notify_image.php')) {
    require_once dirname(__FILE__) . '/../joma-notification-engine/includes/notify_image.php';
}

if (!function_exists('ntf_for_user')) {
    // موتور نصب یا بارگذاری نشده — صفحه نباید بشکند
    joma_header('اعلان‌ها', array());
    echo '<div class="card"><b>اعلان‌ها در دسترس نیست.</b>';
    echo '<p class="lede" style="margin-top:6px">این بخش در حال آماده‌سازی است. بقیهٔ جوما مثل همیشه کار می‌کند.</p>';
    echo '<p><a class="btn sec" href="' . e(joma_url('index.php?p=dashboard')) . '">بازگشت به داشبورد</a></p></div>';
    joma_footer();
    return;
}

$ok = '';
$err = '';

/* ---------- اقدام‌ها ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = isset($_POST['action']) ? (string) $_POST['action'] : '';
    $nid = isset($_POST['id']) ? (int) $_POST['id'] : 0;

    if ($action === 'read_one' && $nid > 0) {
        ntf_mark_read((int) $u['id'], $nid);
        // مقصد اعلان: هرگز به بیرون از جوما نمی‌رود
        $item = ntf_get_owned((int) $u['id'], $nid);
        $target = ($item && !empty($item['url'])) ? (string) $item['url'] : '';
        if ($target !== '' && ntf_is_safe_internal_url($target)) {
            // PRG: POST → redirect → GET (جلوگیری از ارسال دوبارهٔ فرم)
            header('Location: ' . joma_url($target));
            exit;
        }
        // بدون مقصد: برگشت به همین صفحه، نه نمایش دوبارهٔ فرم */
        header('Location: ' . joma_url('index.php?p=notifications'));
        exit;
        $ok = 'خوانده شد.';

    } elseif ($action === 'read_all') {
        $n = ntf_mark_read((int) $u['id'], 0);
        $ok = ($n > 0) ? 'همه خوانده شد.' : 'چیز خوانده‌نشده‌ای نبود.';

    } elseif ($action === 'engagement_reset') {
        ntf_eng_reset_self((int) $u['id']);
        $ok = 'تنظیمات اعلان‌ها به حالت عادی برگشت.';

    } else {
        $err = 'درخواست نامعتبر.';
    }
}

$status = ntf_user_status((int) $u['id']);
$items  = ntf_for_user((int) $u['id'], false, 40, 0);

joma_header('اعلان‌ها', array(
    array('label' => 'داشبورد', 'href' => joma_url('index.php?p=dashboard')),
    array('label' => 'اعلان‌ها'),
));
?>

<?php joma_v2_pagehead('اعلان‌ها', 'اعلان‌های من', 'هر چه این‌جاست، خودت کنترلش می‌کنی.', ''); ?>

<?php
/*
 * پل به کنسول مدیر.
 *
 * ⚠️ دلیل وجود این بلوک: مدیر برای «فرستادن پیام آزمایشی» مسیر را پیدا نمی‌کرد.
 * منو فقط «اعلان‌ها» دارد و آن صفحه، مرکز اعلانِ خودِ کاربر است و به‌درستی هیچ
 * امکان ارسالی ندارد. کنسول مدیر صفحهٔ جدایی است و از هیچ‌جای سایت لینک نداشت.
 * این لینک فقط برای کسی رندر می‌شود که واقعاً مجوز مدیریت دارد — کاربر عادی
 * حتی وجود آن را نمی‌بیند.
 */
$__ntfIsAdmin = false;
try {
    if (function_exists('has_perm') && has_perm('ADMIN_ACCESS')) $__ntfIsAdmin = true;
} catch (Throwable $e) {}
if (!$__ntfIsAdmin && isset($u['role_key']) && $u['role_key'] === 'admin') $__ntfIsAdmin = true;
?>
<?php if ($__ntfIsAdmin): ?>
<section class="card" style="margin-bottom:16px;border-color:#bfe6cd;background:#f4fbf7">
  <div class="k">تو مدیر هستی</div>
  <p class="lede" style="margin-top:6px">
    این صفحه اعلان‌های <b>خودت</b> را نشان می‌دهد. برای فرستادن پیام به یک کاربر،
    کنسول مدیر را باز کن.
  </p>
  <p style="margin-top:10px">
    <a class="btn" href="<?php echo e(joma_url('index.php?p=admin_notifications')); ?>">
      باز کردن کنسول مدیر (ارسال پیام)
    </a>
  </p>
  <p class="tiny" style="margin-top:8px">
    در کنسول: اول کاربر را جست‌وجو کن و انتخاب کن، بعد بخش «۲) پیام را بنویسید و بفرستید».
  </p>
</section>
<?php endif; ?>

<?php if ($ok) echo '<p class="toast ok">' . e($ok) . '</p>'; ?>
<?php if ($err) echo '<p class="toast bad">' . e($err) . '</p>'; ?>

<div class="grid grid-2">

  <!-- ==================== فهرست ==================== -->
  <section class="card">
    <div class="k">اعلان‌های تازه</div>

    <?php if (empty($items)) { ?>
      <p class="lede" style="margin-top:8px">فعلاً اعلانی نداری. همین‌که چیزی برای گفتن باشد، این‌جا پیدایش می‌شود.</p>
    <?php } else { ?>
      <div class="profile-list" style="margin-top:8px">
        <?php foreach ($items as $it) { ?>
          <div style="padding:10px 0;border-bottom:1px solid var(--line, #eee)">
            <div style="display:flex;gap:8px;align-items:flex-start">
              <div style="flex:1">
                <?php
                /*
                 * تصویر پیام — فقط اگر نام معتبر باشد.
                 * نبودِ تصویر هیچ چیزی را نمی‌شکند.
                 */
                $__img = (isset($it['icon']) && function_exists('ntf_img_rel_url'))
                    ? ntf_img_rel_url($it['icon']) : '';
                if ($__img !== ''):
                ?>
                  <img src="<?php echo e(ntf_img_page_url($it['icon'])); ?>" alt=""
                       style="width:100%;max-width:260px;border-radius:10px;margin-bottom:8px;display:block">
                <?php endif; ?>
                <b<?php echo empty($it['is_read']) ? '' : ' style="font-weight:500;color:var(--muted,#777)"'; ?>>
                  <?php echo e($it['title']); ?>
                </b>
                <?php if (!empty($it['body'])) { ?>
                  <div class="tiny" style="margin-top:3px"><?php echo nl2br(e($it['body'])); ?></div>
                <?php } ?>
                <div class="tiny" style="margin-top:4px;color:var(--muted,#888)">
                  <?php
                    echo e(ntf_category_label($it['category']));
                    if (!empty($it['created_at'])) {
                        echo ' · ' . e(jalali_format(substr((string) $it['created_at'], 0, 10)));
                    }
                  ?>
                </div>
              </div>
              <?php if (empty($it['is_read'])) { ?>
                <form method="post" style="margin:0">
                  <?php echo csrf_field(); ?>
                  <input type="hidden" name="action" value="read_one">
                  <input type="hidden" name="id" value="<?php echo (int) $it['id']; ?>">
                  <button class="btn ghost sm" type="submit">خواندم</button>
                </form>
              <?php } else { ?>
                <span class="tiny" style="color:var(--muted,#999)">خوانده</span>
              <?php } ?>
            </div>
          </div>
        <?php } ?>
      </div>

      <form method="post" style="margin-top:12px">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="read_all">
        <button class="btn sec sm" type="submit">همه را خوانده کن</button>
      </form>
    <?php } ?>
  </section>

  <!-- ==================== وضعیت و کنترل ==================== -->
  <section class="card">
    <div class="k">وضعیت اعلان‌ها</div>

    <div class="profile-list" style="margin-top:8px">
      <div class="row"><span>حالت</span><b><?php echo e($status['level_label']); ?></b></div>
      <div class="row"><span>خوانده‌نشده</span><b><?php echo (int) $status['unread']; ?></b></div>
      <?php if ((int) $status['cap_week'] > 0) { ?>
        <div class="row"><span>سهم این هفته</span><b><?php echo (int) $status['left_week']; ?> از <?php echo (int) $status['cap_week']; ?> باقی</b></div>
      <?php } ?>
    </div>

    <?php if ((int) $status['level'] > 0) { ?>
      <p class="tiny" style="margin-top:10px">
        جوما اعلان‌هایش را کم‌تر کرده چون مدتی با آن‌ها کاری نداشتی.
        هر وقت بخواهی، همین‌جا می‌توانی به حالت عادی برگردی — بدون هیچ شرطی.
      </p>
      <form method="post" style="margin-top:8px">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="engagement_reset">
        <button class="btn sec sm" type="submit">برگرد به حالت عادی</button>
      </form>
    <?php } else { ?>
      <p class="tiny" style="margin-top:10px">
        اعلان‌ها در حالت عادی هستند. اگر ترجیح می‌دهی کم‌تر بشنود، از تنظیمات اعلان‌ها انتخاب کن.
      </p>
    <?php } ?>

    <p style="margin-top:12px">
      <a class="btn" href="<?php echo e(joma_url('index.php?p=notify_settings')); ?>">تنظیمات اعلان‌ها</a>
    </p>
  </section>

</div>

<?php
/*
 * کارت نصب روی صفحهٔ اصلی.
 * آیفون: بدون نصب، اعلان بیرونی کار نمی‌کند — این همان جایی است که
 * کاربر باید بفهمد چرا. اندروید و کامپیوتر: فقط راحتی.
 */
if (function_exists('ntf_pwa_install_card')) {
    ntf_pwa_install_card('compact');
}
?>

<script>
/*
 * بج روی آیکون اپ — با عدد واقعی نخوانده‌ها.
 * روی صفحهٔ اعلان‌ها، عدد درست همان چیزی است که کاربر می‌بیند.
 * اگر مرورگر بج نداشته باشد (اندروید/آیفون)، بی‌صدا هیچ.
 */
(function () {
  var n = <?php echo (int) $status['unread']; ?>;
  if (!window.JomaPush) {
    // ntf-push.js هنوز بار نشده — مستقیم و بی‌خطر
    try {
      if (location.protocol === 'https:' && navigator.setAppBadge
          && !/Android/i.test(navigator.userAgent || '')) {
        var p = (n > 0) ? navigator.setAppBadge(n)
                        : (navigator.clearAppBadge ? navigator.clearAppBadge() : null);
        if (p && p.catch) p.catch(function () {});
      }
    } catch (e) {}
    return;
  }
  try { window.JomaPush.setBadge(n); } catch (e) {}
})();
</script>

<?php joma_footer(); ?>
