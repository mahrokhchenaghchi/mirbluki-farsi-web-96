<?php
/**
 * جوما — ابزار آزمایش و کنترل پیامک اطلاع‌رسانی
 * ------------------------------------------------------------------
 * فقط برای مدیر. چهار کار:
 *   ۱) ارسال یک پیامک آزمایشی به شمارهٔ دلخواه
 *   ۲) پیش‌نمایش («چه کسی الان پیامک می‌گرفت؟») بدون ارسال
 *   ۳) اجرای واقعی همین حالا (به‌جای انتظار برای کرون)
 *   ۴) صفر کردن نقطهٔ شروع (اگر خواستید از این لحظه به بعد بررسی شود)
 *
 * این فایل هیچ تغییری در برنامه نمی‌دهد؛ فقط می‌خواند و پیامک می‌فرستد.
 * پس از پایان راه‌اندازی می‌توانید نگه دارید یا پاک کنید.
 */

require dirname(__DIR__) . '/includes/bootstrap.php';
require_login();
require_perm('ADMIN_ACCESS');

$__sms_files = array(
    dirname(__DIR__) . '/includes/sms.php',
    dirname(__DIR__) . '/includes/sms_notify.php',
);
foreach ($__sms_files as $__f) {
    if (is_file($__f)) require_once $__f;
}
unset($__sms_files);

$__ok = '';
$__err = '';
$__report = null;
$__test_result = null;

if (!function_exists('joma_sms_config')) {
    $__err = 'فایل includes/sms.php بارگذاری نشد. نصب را ناقص است.';
} else {

    $__action = isset($_POST['sms_action']) ? (string) $_POST['sms_action'] : '';
    if ($__action !== '') csrf_check();

    /* ---------- ۱) ارسال آزمایشی ---------- */
    if ($__action === 'test_send') {
        $__mobile = isset($_POST['mobile']) ? trim((string) $_POST['mobile']) : '';
        $__name = isset($_POST['name']) ? trim((string) $_POST['name']) : '';
        $__tid = isset($_POST['template_id']) ? (int) $_POST['template_id'] : 0;
        $__fake_user = array(
            'id' => 0,
            'first_name' => ($__name !== '') ? $__name : 'آزمایش',
            'last_name' => '',
            'username' => 'test',
            'phone' => $__mobile,
        );
        $__test_result = joma_sms_send($__mobile, $__fake_user, $__tid);
        if (!empty($__test_result['ok'])) {
            $__ok = 'پیامک آزمایشی به سرویس سپرده شد. اگر نرسید، اعتبار پنل و متن قالب را بررسی کنید.';
        } else {
            $__err = 'ارسال ناموفق: ' . (isset($__test_result['error']) ? $__test_result['error'] : 'خطای نامشخص');
        }
    }

    /* ---------- ۲) پیش‌نمایش ---------- */
    if ($__action === 'preview') {
        try {
            $__report = joma_sms_process(array('dry_run' => true));
        } catch (Throwable $e) {
            $__err = 'خطای غیرمنتظره در پیش‌نمایش: ' . $e->getMessage();
        }
    }

    /* ---------- ۳) اجرای واقعی ---------- */
    if ($__action === 'run_now') {
        try {
            $__report = joma_sms_process(array('dry_run' => false));
        } catch (Throwable $e) {
            $__err = 'خطای غیرمنتظره در اجرا: ' . $e->getMessage();
        }
    }

    /* ---------- ۴) صفر کردن نقطهٔ شروع ---------- */
    if ($__action === 'reset_cursor' && !empty($_POST['confirm_reset'])) {
        $__row = joma_query_one('SELECT MAX(id) AS m FROM joma_hammasir_messages', '', array());
        $__max = ($__row && isset($__row['m']) && $__row['m'] !== null) ? (int) $__row['m'] : 0;
        if (joma_sms_kv_set('sms_cursor_id', (string) $__max)) {
            $__ok = 'نقطهٔ شروع روی پیام شمارهٔ ' . $__max . ' تنظیم شد. از این لحظه به بعد بررسی می‌شود.';
            joma_sms_log('cursor_reset_manual', array('cursor' => $__max));
        } else {
            $__err = 'ذخیرهٔ نقطهٔ شروع ناموفق بود.';
        }
    }
}

$__status = function_exists('joma_sms_status') ? joma_sms_status() : array();
$__logs = function_exists('joma_sms_log_tail') ? joma_sms_log_tail(30) : array();
$__me = current_user();

joma_header('ابزار پیامک', array(
    array('label' => 'کنسول مدیر', 'href' => joma_url('index.php?p=admin_console')),
    array('label' => 'ابزار پیامک'),
));
?>
<?php joma_v2_pagehead('ابزار پیامک', 'ابزار پیامک اطلاع‌رسانی', 'وضعیت سرویس، آزمایش ارسال و پیش‌نمایش — بدون هیچ تغییری در داده‌ها.'); ?>

<?php if ($__ok !== '') { ?><p class="ok"><?php echo e($__ok); ?></p><?php } ?>
<?php if ($__err !== '') { ?><p class="bad"><?php echo e($__err); ?></p><?php } ?>

<section class="card">
  <div class="k">وضعیت سرویس</div>
  <table style="width:100%;margin-top:8px;border-collapse:collapse" class="tiny">
    <tr><td style="padding:4px 0">فایل تنظیمات</td><td><b><?php echo !empty($__status['installed']) ? 'موجود ✅' : 'موجود نیست ❌'; ?></b></td></tr>
    <tr><td style="padding:4px 0">فعال (enabled)</td><td><b><?php echo !empty($__status['enabled']) ? 'بله ✅' : 'خیر ⬜'; ?></b></td></tr>
    <tr><td style="padding:4px 0">آمادهٔ ارسال</td><td><b><?php echo !empty($__status['ready']) ? 'بله ✅' : 'خیر ❌'; ?></b></td></tr>
    <tr><td style="padding:4px 0">روش ارسال</td><td><b dir="ltr"><?php echo e(isset($__status['mode']) ? $__status['mode'] : '-'); ?></b></td></tr>
    <tr><td style="padding:4px 0">کلید API</td><td><b dir="ltr"><?php echo !empty($__status['key_set']) ? e($__status['key_hint']) : 'خالی ❌'; ?></b></td></tr>
    <tr><td style="padding:4px 0">شناسهٔ قالب</td><td><b dir="ltr"><?php echo (int) (isset($__status['template_id']) ? $__status['template_id'] : 0); ?></b>
      (مراجع: <?php echo (int) (isset($__status['template_client']) ? $__status['template_client'] : 0); ?> · مشاور: <?php echo (int) (isset($__status['template_provider']) ? $__status['template_provider'] : 0); ?>)</td></tr>
    <tr><td style="padding:4px 0">پیامک به مراجع / مشاور</td><td>
      <?php echo !empty($__status['send_to_client']) ? 'مراجع ✅' : 'مراجع ⬜'; ?> ·
      <?php echo !empty($__status['send_to_provider']) ? 'مشاور ✅' : 'مشاور ⬜'; ?></td></tr>
    <tr><td style="padding:4px 0">نقطهٔ شروع (cursor)</td><td><b dir="ltr"><?php echo e(isset($__status['cursor']) && $__status['cursor'] !== null ? $__status['cursor'] : 'ثبت نشده'); ?></b></td></tr>
  </table>
  <p class="tiny" style="margin-top:8px">اگر «فعال» خیر است، فایل <b dir="ltr">config/sms_config.php</b> را باز کنید و <b dir="ltr">enabled</b> را true کنید. اگر «آمادهٔ ارسال» خیر است، کلید API یا شناسهٔ قالب خالی است.</p>
</section>

<section class="card" style="margin-top:12px">
  <div class="k">۱) ارسال یک پیامک آزمایشی</div>
  <p class="tiny" style="margin-top:6px">این پیامک فقط برای آزمایش است و به هیچ گفتگویی مربوط نیست. اعتبار پنل کم می‌شود (یک پیامک).</p>
  <form method="post" style="margin-top:8px">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="sms_action" value="test_send">
    <label>شمارهٔ موبایل</label>
    <input name="mobile" dir="ltr" value="<?php echo e($__me ? $__me['phone'] : ''); ?>" placeholder="09123456789">
    <label>نام برای متغیر قالب (اختیاری)</label>
    <input name="name" value="<?php echo e($__me ? $__me['first_name'] : ''); ?>">
    <label>شناسهٔ قالب (خالی = مقدار تنظیمات)</label>
    <input name="template_id" dir="ltr" value="" placeholder="0">
    <p style="margin-top:10px"><button class="btn" type="submit">ارسال پیامک آزمایشی</button></p>
  </form>
  <?php if (is_array($__test_result)) { ?>
    <p class="tiny">پاسخ سرویس: <b dir="ltr">HTTP <?php echo (int) (isset($__test_result['detail']['http']) ? $__test_result['detail']['http'] : 0); ?> · status <?php echo (int) (isset($__test_result['detail']['status']) ? $__test_result['detail']['status'] : 0); ?></b></p>
  <?php } ?>
</section>

<section class="card" style="margin-top:12px">
  <div class="k">۲) پیش‌نمایش — چه کسی الان پیامک می‌گرفت؟</div>
  <p class="tiny" style="margin-top:6px">هیچ پیامکی ارسال نمی‌شود و هیچ چیزی ذخیره نمی‌شود. فقط قاعده‌ها بررسی می‌شوند.</p>
  <form method="post" style="margin-top:8px">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="sms_action" value="preview">
    <button class="btn sec" type="submit">پیش‌نمایش</button>
  </form>
</section>

<section class="card" style="margin-top:12px">
  <div class="k">۳) اجرای واقعی همین حالا</div>
  <p class="tiny" style="margin-top:6px">برای وقتی که کرون هنوز تنظیم نشده یا می‌خواهید فوراً بررسی شود. همین کار را کرون هم انجام می‌دهد.</p>
  <form method="post" style="margin-top:8px" onsubmit="return confirm('همین حالا پیام‌های تازه بررسی و برای موارد مجاز پیامک ارسال شود؟');">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="sms_action" value="run_now">
    <button class="btn" type="submit">اجرای واقعی</button>
  </form>
</section>

<?php if (is_array($__report)) { ?>
<section class="card" style="margin-top:12px">
  <div class="k">نتیجهٔ اجرا</div>
  <p class="lede" style="margin-top:8px"><?php echo e(isset($__report['message']) ? $__report['message'] : ''); ?></p>
  <p class="tiny">
    بررسی‌شده: <b><?php echo (int) $__report['scanned']; ?></b> ·
    ارسال‌شده: <b><?php echo (int) $__report['sent']; ?></b> ·
    قابل‌ارسال (در حالت آزمایشی): <b><?php echo (int) $__report['would_send']; ?></b> ·
    خطا: <b><?php echo count($__report['errors']); ?></b>
  </p>
  <?php if (!empty($__report['items'])) { ?>
    <table class="tiny" style="width:100%;border-collapse:collapse;margin-top:8px">
      <tr><th style="text-align:right">پیام #</th><th style="text-align:right">کار</th><th style="text-align:right">به</th><th style="text-align:right">جهت</th></tr>
      <?php foreach ($__report['items'] as $__it) { ?>
        <tr>
          <td><?php echo (int) $__it['id']; ?></td>
          <td><?php echo $__it['action'] === 'sent' ? 'ارسال شد' : 'ارسال می‌شد'; ?></td>
          <td dir="ltr"><?php echo e(isset($__it['to']) ? $__it['to'] : ''); ?></td>
          <td><?php echo (isset($__it['direction']) && $__it['direction'] === 'provider_to_client') ? 'مشاور → مراجع' : 'مراجع → مشاور'; ?></td>
        </tr>
      <?php } ?>
    </table>
  <?php } ?>
  <?php if (!empty($__report['skipped'])) { ?>
    <p class="tiny" style="margin-top:8px">رد‌شده‌ها:
      <?php
      $__labels = array(
          'cooldown' => 'فاصلهٔ زمانی رعایت نشده',
          'daily_cap' => 'سقف روزانه پر شده',
          'window' => 'کمتر از بازهٔ تعیین‌شده از پیامک قبلی',
          'provider_active' => 'مشاور پیام‌ها را خوانده (سر زده)',
          'opted_out' => 'کاربر پیامک را خاموش کرده',
          'no_mobile' => 'شمارهٔ معتبر ندارد',
          'link_not_active' => 'ارتباط فعال نیست',
          'too_old' => 'پیام قدیمی است',
          'already' => 'قبلاً پیامک شده',
          'self' => 'فرستنده و گیرنده یکی است',
          'no_user' => 'کاربر پیدا نشد',
          'no_link' => 'ارتباط پیدا نشد',
          'not_party' => 'فرستنده طرف ارتباط نیست',
          'disabled_client' => 'ارسال به مراجع خاموش است',
          'disabled_provider' => 'ارسال به مشاور خاموش است',
      );
      $__parts = array();
      foreach ($__report['skipped'] as $__k => $__v) {
          $__parts[] = (isset($__labels[$__k]) ? $__labels[$__k] : $__k) . ' (' . (int) $__v . ')';
      }
      echo e(implode(' · ', $__parts));
      ?>
    </p>
  <?php } ?>
  <?php if (!empty($__report['errors'])) { ?>
    <div class="bad" style="margin-top:8px">
      <?php foreach ($__report['errors'] as $__e) { ?>
        <div>پیام #<?php echo (int) $__e['id']; ?>: <?php echo e($__e['message']); ?></div>
      <?php } ?>
    </div>
  <?php } ?>
</section>
<?php } ?>

<section class="card" style="margin-top:12px">
  <div class="k">۴) صفر کردن نقطهٔ شروع</div>
  <p class="tiny" style="margin-top:6px">
    اگر می‌خواهید «از همین حالا به بعد» بررسی شود و پیام‌های قبلی نادیده گرفته شوند.
    معمولاً لازم نیست؛ فقط وقتی که کرون مدت‌ها خاموش بوده و نمی‌خواهید پیام‌های قدیمی پیامک شوند.
  </p>
  <form method="post" style="margin-top:8px" onsubmit="return confirm('نقطهٔ شروع صفر شود؟ پیام‌های قبل از این لحظه دیگر بررسی نمی‌شوند.');">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="sms_action" value="reset_cursor">
    <label class="row" style="gap:8px"><input type="checkbox" name="confirm_reset" value="1" style="width:auto"> تأیید می‌کنم</label>
    <p style="margin-top:8px"><button class="btn sec" type="submit">صفر کردن نقطهٔ شروع</button></p>
  </form>
</section>

<section class="card" style="margin-top:12px">
  <div class="k">آخرین رویدادها (لاگ)</div>
  <?php if (!$__logs) { ?>
    <p class="lede" style="margin-top:8px">هنوز رویدادی ثبت نشده است.</p>
  <?php } else { ?>
    <table class="tiny" style="width:100%;border-collapse:collapse;margin-top:8px">
      <tr><th style="text-align:right">زمان</th><th style="text-align:right">رویداد</th><th style="text-align:right">جزئیات</th></tr>
      <?php foreach (array_reverse($__logs) as $__lg) { ?>
        <tr>
          <td dir="ltr"><?php echo e(isset($__lg['ts']) ? $__lg['ts'] : ''); ?></td>
          <td dir="ltr"><?php echo e(isset($__lg['event']) ? $__lg['event'] : ''); ?></td>
          <td dir="ltr" style="word-break:break-all">
            <?php
            $__d = isset($__lg['data']) ? $__lg['data'] : '';
            echo e(is_array($__d) ? json_encode($__d, JSON_UNESCAPED_UNICODE) : (string) $__d);
            ?>
          </td>
        </tr>
      <?php } ?>
    </table>
  <?php } ?>
</section>

<section class="card" style="margin-top:12px">
  <div class="k">تنظیم گزینه برای کاربران</div>
  <p class="lede" style="margin-top:8px">برای اینکه خود کاربران بتوانند پیامک را خاموش/روشن کنند، یک‌بار ابزار زیر را اجرا کنید:</p>
  <p><a class="btn sec sm" href="<?php echo e(joma_url('tools/sms-settings-patch.php')); ?>">افزودن گزینه به صفحهٔ تنظیمات</a></p>
</section>

<?php joma_footer(); ?>
