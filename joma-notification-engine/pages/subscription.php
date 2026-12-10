<?php
/**
 * JOMA — «اشتراک من» · صفحهٔ کاربر (فاز ۲۹، مرحلهٔ ۱)
 * =========================================================================
 * ⚠️ این صفحه **هیچ چیزی را قفل نمی‌کند.**
 *
 * فقط وضعیت اشتراک را نشان می‌دهد. هیچ دکمه‌ای برای خرید نیست، چون
 * درگاه پرداخت در پروژه وجود ندارد و ساختن دکمهٔ بی‌اثر بدترین کار
 * ممکن است. اگر روزی درگاه اضافه شد، همان‌جا دکمه‌اش می‌آید.
 *
 * چه چیزی نشان می‌دهد:
 *   · وضعیت (فعال / تمام‌شده / ثبت‌نشده) با رنگ و متن
 *   · نوار پیشرفت روزهای مصرف‌شده
 *   · تاریخ شروع و پایان به جلالی، خوانا (نه ۲۰۲۶-۰۱-۰۵)
 *   · تاریخچهٔ تمدیدها
 *   · اگر رکوردی نیست: توضیح صادقانه + راه تماس
 *
 * چه چیزی نشان نمی‌دهد (آگاهانه):
 *   · قیمت — چون قیمت را مالک پروژه تعیین می‌کند، نه من
 *   · دکمهٔ «خرید» — چون درگاهی نیست
 *   · «فقط ۳ روز مانده، تمدید کن!» — چون فشار فروش تصمیم مالک است، نه من
 */

require_login();
$u = current_user();
if (!$u) { joma_redirect('index.php?p=login'); }

$uid    = (int) $u['id'];
$status = joma_sub_status($uid, $u);
$today  = jalali_today();

joma_header('اشتراک من', array());

/* رنگ و برچسب بر اساس وضعیت — یک منبع، سه جا استفاده می‌شود */
$tones = array(
    'active'  => array('bg' => '#ECFDF3', 'brd' => '#ABEFC6', 'ink' => '#067647', 'dot' => '#12B76A'),
    'expired' => array('bg' => '#FEF3F2', 'brd' => '#FECDCA', 'ink' => '#B42318', 'dot' => '#F04438'),
    'pending' => array('bg' => '#FFFAEB', 'brd' => '#FEDF89', 'ink' => '#93370D', 'dot' => '#F79009'),
    'none'    => array('bg' => '#F9FAFB', 'brd' => '#EAECF0', 'ink' => '#475467', 'dot' => '#98A2B3'),
);
$tone = isset($tones[$status['state']]) ? $tones[$status['state']] : $tones['none'];

/** تاریخ جلالی ← خوانا: «۵ آبان ۱۴۰۵» */
/*
 * joma_sub_fa_date() به includes/notify_sub.php منتقل شد.
 * دلیل: تعریف تابع در صفحه یعنی اگر صفحه دو بار در یک درخواست
 * require شود (مثلاً پیش‌نمایش یا آزمون)، PHP با «redeclare» می‌میرد.
 * منطق تاریخ به فایل منطق تعلق دارد، نه به قالب.
 */
?>

<div class="pagehead" style="margin-bottom:14px">
  <div>
    <h1>اشتراک من</h1>
    <div class="sub">وضعیت دسترسی حساب شما به قابلیت‌های جوما</div>
  </div>
</div>

<?php /* ==================== کارت اصلی: وضعیت ==================== */ ?>
<section class="card" style="border:1.5px solid <?php echo e($tone['brd']); ?>;background:<?php echo e($tone['bg']); ?>">

  <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
    <span style="display:inline-flex;align-items:center;gap:7px;
                 background:#fff;border:1px solid <?php echo e($tone['brd']); ?>;
                 color:<?php echo e($tone['ink']); ?>;border-radius:999px;
                 padding:5px 13px;font-size:13px;font-weight:600">
      <span style="width:8px;height:8px;border-radius:50%;background:<?php echo e($tone['dot']); ?>;display:inline-block"></span>
      <?php echo e($status['state_fa']); ?>
    </span>

    <?php if ($status['has_record']) { ?>
      <span class="tiny" style="color:<?php echo e($tone['ink']); ?>">
        سطح: <b><?php echo e($status['level_fa']); ?></b>
      </span>
    <?php } ?>
  </div>

  <?php if ($status['state'] === 'active') { ?>

    <h2 style="margin:14px 0 6px;font-size:20px">
      <?php echo e(joma_sub_fa_num($status['days_left'])); ?> روز باقی مانده
    </h2>
    <p class="tiny" style="color:<?php echo e($tone['ink']); ?>;margin:0">
      از <?php echo e(joma_sub_fa_date($status['start'])); ?>
      تا <?php echo e(joma_sub_fa_date($status['end'])); ?>
      &nbsp;·&nbsp; <?php echo e(joma_sub_fa_num($status['days_total'])); ?> روز
    </p>

    <?php /* نوار پیشرفت — فقط اگر واقعاً داده داریم */ ?>
    <?php if ($status['days_total'] > 0) { ?>
      <div style="margin-top:14px">
        <div style="height:9px;border-radius:99px;background:rgba(16,24,40,.10);overflow:hidden">
          <div style="height:100%;width:<?php echo (int) $status['percent']; ?>%;
                      border-radius:99px;background:<?php echo e($tone['dot']); ?>;
                      transition:width .3s"></div>
        </div>
        <div class="tiny" style="margin-top:6px;display:flex;justify-content:space-between">
          <span><?php echo e(joma_sub_fa_num($status['percent'])); ?>٪ گذشته</span>
          <span><?php echo e(joma_sub_fa_num($status['days_left'])); ?> روز مانده</span>
        </div>
      </div>
    <?php } ?>

  <?php } elseif ($status['state'] === 'expired') { ?>

    <h2 style="margin:14px 0 6px;font-size:20px">اشتراک شما تمام شده است</h2>
    <p class="tiny" style="color:<?php echo e($tone['ink']); ?>;margin:0 0 10px">
      آخرین روز: <?php echo e(joma_sub_fa_date($status['end'])); ?>
      <?php if ($status['last_plan'] && $status['last_plan'] !== '—') { ?>
        &nbsp;·&nbsp; بستهٔ <?php echo e($status['last_plan']); ?>
      <?php } ?>
    </p>

    <div style="background:#fff;border:1px solid <?php echo e($tone['brd']); ?>;
                border-radius:11px;padding:12px 14px;margin-top:10px">
      <p class="tiny" style="margin:0;line-height:2;color:#344054">
        <b>داده‌های شما پاک نشده‌اند.</b>
        همهٔ برنامه‌ها، ثبت‌ها، حال‌ها و دفترچه‌تان سر جایشان هستند و می‌توانید
        ببینیدشان. برای تمدید، با پشتیبانی تماس بگیرید.
      </p>
    </div>

  <?php } elseif ($status['state'] === 'pending') { ?>

    <h2 style="margin:14px 0 6px;font-size:20px">
      <?php echo $status['state_fa'] === 'در انتظار شروع' ? 'اشتراک شما از تاریخ زیر شروع می‌شود' : 'در انتظار فعال‌سازی'; ?>
    </h2>
    <?php if ($status['start']) { ?>
      <p class="tiny" style="color:<?php echo e($tone['ink']); ?>;margin:0">
        از <?php echo e(joma_sub_fa_date($status['start'])); ?>
        تا <?php echo e(joma_sub_fa_date($status['end'])); ?>
        &nbsp;·&nbsp; <?php echo e(joma_sub_fa_num($status['days_total'])); ?> روز
      </p>
      <p class="tiny" style="color:#475467;margin:8px 0 0;line-height:2">
        تا آن روز همه‌چیز مثل قبل در دسترس است. محدودیتی اعمال نشده.
      </p>
    <?php } else { ?>
      <p class="tiny" style="color:<?php echo e($tone['ink']); ?>;margin:0">
        درخواست شما ثبت شده است. به‌محض فعال‌شدن، همین‌جا تاریخ پایان را می‌بینید.
      </p>
    <?php } ?>

  <?php } else { ?>

    <h2 style="margin:14px 0 6px;font-size:20px">اشتراکی ثبت نشده است</h2>
    <p class="tiny" style="color:#475467;margin:0 0 8px;line-height:2">
      برای حساب شما هنوز بستهٔ اشتراکی ثبت نشده. این یعنی محدودیتی هم برایتان
      اعمال نشده — همهٔ قابلیت‌های فعلی مثل قبل در دسترس است.
    </p>
    <p class="tiny" style="color:#475467;margin:0;line-height:2">
      اگر بسته‌ای خریده‌اید و این پیام را می‌بینید، با پشتیبانی تماس بگیرید.
    </p>

  <?php } ?>

</section>

<?php /* ==================== تاریخچه ==================== */ ?>
<?php if (!empty($status['history'])) { ?>
<section class="card" style="margin-top:16px">
  <div class="k">تاریخچهٔ اشتراک</div>
  <p class="tiny" style="margin-top:4px">هر تمدید یک ردیف. قدیمی‌ترها پایین‌تر.</p>

  <div class="profile-list" style="margin-top:10px">
    <?php
    $rows = array_reverse($status['history']);   // تازه‌ترین بالا
    foreach ($rows as $h) {
        $hDays  = isset($h['days'])  ? (int) $h['days']  : 0;
        $hStart = isset($h['start']) ? (string) $h['start'] : '';
        $hEnd   = isset($h['end'])   ? (string) $h['end']   : '';
        $hName  = isset($h['name'])  ? (string) $h['name']  : '';
        $hAt    = isset($h['at'])    ? (string) $h['at']    : '';
    ?>
      <div class="row" style="display:flex;align-items:center;gap:10px;
                              padding:10px 0;border-bottom:1px solid rgba(0,0,0,.06)">
        <span style="flex:0 0 auto;width:34px;height:34px;border-radius:10px;
                     background:#F2F4F7;display:flex;align-items:center;
                     justify-content:center;font-size:14px">📦</span>
        <span style="flex:1;min-width:0">
          <b style="font-size:13.5px"><?php echo e($hName !== '' ? $hName : joma_sub_fa_num($hDays) . ' روزه'); ?></b>
          <span class="tiny" style="display:block;color:#667085;line-height:1.9">
            <?php echo e(joma_sub_fa_date($hStart)); ?>
            تا <?php echo e(joma_sub_fa_date($hEnd)); ?>
          </span>
        </span>
        <span class="tiny" style="flex:0 0 auto;color:#98A2B3">
          ثبت: <?php echo e(joma_sub_fa_date($hAt)); ?>
        </span>
      </div>
    <?php } ?>
  </div>
</section>
<?php } ?>

<?php /* ==================== توضیح صریح ==================== */ ?>
<section class="card" style="margin-top:16px">
  <div class="k">چه چیزی با اشتراک تغییر می‌کند؟</div>
  <p class="tiny" style="margin-top:6px;line-height:2.1;color:#475467">
    <b>در حال حاضر: هیچ‌چیز.</b>
    این صفحه فقط وضعیت را نشان می‌دهد. هیچ قابلیتی قفل نشده و هیچ‌کسی از
    امروز محدود نمی‌شود. اگر روزی محدودیتی اضافه شود، <b>قبل از اعمال</b>
    همین‌جا و در اعلان‌ها به شما اطلاع داده می‌شود.
  </p>
  <p class="tiny" style="margin-top:8px;line-height:2.1;color:#475467">
    داده‌های شما همیشه مال خودتان است. پایان اشتراک، داده‌ها را پاک نمی‌کند.
  </p>
</section>

<?php joma_footer(); ?>
