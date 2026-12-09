<?php
/**
 * JOMA — کنسول مدیریت اعلان
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۳، §۱۷
 *
 * دسترسی: فقط مدیر با مجوز ntf_admin (fallback: access_level >= 9)
 *
 * محدودیت‌های سخت که در همین فایل اعمال می‌شوند (§۱۳.۳):
 *   · مدیر نمی‌تواند به «همهٔ کاربران» بفرستد بدون تأیید دو مرحله‌ای شمارش
 *   · فقط انواع from_panel=true
 *   · هر ارسال در joma_ntf_admin_log ثبت می‌شود
 *   · مدیر نمی‌تواند ترجیحات کاربر را نادیده بگیرد (همه از ntf_emit می‌روند)
 */

require_login();
$u = current_user();

/* ---------- دسترسی ---------- */
$isAdmin = false;
try {
    if (function_exists('has_perm') && has_perm('ADMIN_ACCESS')) $isAdmin = true;
} catch (Throwable $e) {}
if (!$isAdmin && isset($u['role_key']) && $u['role_key'] === 'admin') $isAdmin = true;

if (!$isAdmin) {
    http_response_code(403);
    joma_header('دسترسی', array());
    echo '<div class="card"><b>این صفحه در دسترس تو نیست.</b>';
    echo '<p class="lede" style="margin-top:6px">دسترسی مدیریت اعلان‌ها لازم است.</p>';
    echo '<p><a class="btn sec" href="' . e(joma_url('index.php?p=dashboard')) . '">بازگشت به داشبورد</a></p></div>';
    joma_footer();
    return;
}

// ماژول تصویر (اختیاری — اگر نبود، همه‌چیز مثل قبل کار می‌کند)
if (is_file(dirname(__FILE__) . '/../joma-notification-engine/includes/notify_image.php')) {
    require_once dirname(__FILE__) . '/../joma-notification-engine/includes/notify_image.php';
}

if (!function_exists('ntf_emit')) {
    joma_header('مدیریت اعلان', array());
    echo '<div class="card"><b>موتور اعلان بارگذاری نشده.</b></div>';
    joma_footer();
    return;
}

$ok = '';
$err = '';

/* ================================================================= */
/* اقدام‌ها                                                          */
/* ================================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = isset($_POST['action']) ? (string) $_POST['action'] : '';

    /* ---------- ساخت کمپین ---------- */
    if ($action === 'create_campaign') {
        $kind     = isset($_POST['kind']) ? (string) $_POST['kind'] : '';
        $title    = isset($_POST['title']) ? trim((string) $_POST['title']) : '';
        $body     = isset($_POST['body']) ? trim((string) $_POST['body']) : '';
        $target   = isset($_POST['target']) ? (string) $_POST['target'] : 'me';
        $targetUid = isset($_POST['target_user_id']) ? (int) $_POST['target_user_id'] : 0;

        if (!ntf_kind_from_panel($kind)) {
            $err = 'این نوع اعلان از پنل قابل ارسال نیست.';
        } elseif ($title === '') {
            $err = 'عنوان لازم است.';
        } elseif (ntf_text_is_unsafe($title . ' ' . $body)) {
            $err = 'متن شامل کلمهٔ حساس است. طبق سیاست حریم خصوصی، متن بیرونی باید بی‌طرف باشد.';
        } else {
            // تعیین مخاطب — بدون شمارش کامل، کمپین ساخته نمی‌شود
            $ids = ntf_admin_resolve_target($target, array('user_id' => $targetUid));
            if (empty($ids)) {
                $err = 'مخاطبی پیدا نشد.';
            } else {
                $res = ntf_admin_create_campaign(array(
                    'kind'      => $kind,
                    'title'     => $title,
                    'body'      => $body,
                    'target'    => $target,
                    'user_ids'  => $ids,
                    // فقط نام معتبر؛ اعتبارسنجی دوباره در ntf_admin_create_campaign
                    'icon_name' => isset($_POST['icon_name']) ? (string) $_POST['icon_name'] : '',
                ), (int) $u['id']);

                if ($res['ok']) {
                    // پیام موفقیت باید بگوید «رسید» یا «در صف است»، نه فقط عدد.
                    $parts = array();
                    if ((int) $res['created'] > 0) {
                        $parts[] = (int) $res['created'] . ' اعلان همین حالا در مرکز اعلان گیرنده قرار گرفت';
                    }
                    if ((int) $res['deferred'] > 0) {
                        $parts[] = (int) $res['deferred'] . ' مورد ساخته شد ولی چون الان ساعت سکوت است، '
                                 . 'ساعت ۸ صبح در مرکز اعلان نمایش داده می‌شود';
                    }
                    if ((int) $res['skipped'] > 0) {
                        $parts[] = (int) $res['skipped'] . ' مورد طبق سیاست رد شد';
                    }
                    if (empty($parts)) {
                        $parts[] = 'ارسال ثبت شد';
                    }
                    $ok = 'انجام شد — ' . implode(' · ', $parts) . '.';
                } else {
                    $err = $res['error'];
                }
            }
        }
    }

    /* ---------- بازنشانی سطح یک کاربر ---------- */
    elseif ($action === 'reset_level') {
        $uid = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
        if ($uid > 0 && ntf_eng_reset_admin($uid, (int) $u['id'])) {
            $ok = 'سطح کاربر بازنشانی شد و در لاگ ثبت گردید.';
        } else {
            $err = 'بازنشانی انجام نشد.';
        }
    }

    /* ---------- آپلود تصویر پیام (فقط مدیر) ---------- */
    elseif ($action === 'upload_image') {
        if (!function_exists('ntf_img_store_upload')) {
            $err = 'ماژول تصویر نصب نیست.';
        } else {
            $up = isset($_FILES['ntf_image']) ? $_FILES['ntf_image'] : null;
            $msg = '';
            $res = ntf_img_store_upload($up, $msg);
            if ($res === false) {
                $err = $msg;
            } else {
                $ok = 'تصویر ذخیره شد (' . (int) $res['w'] . '×' . (int) $res['h']
                    . ' · ' . round($res['size'] / 1024) . ' کیلوبایت).';
                // انتخاب‌شده بماند تا مدیر دوباره از فهرست انتخاب نکند
                $GLOBALS['__ntf_new_image'] = $res['name'];
            }
        }
    }

    /* ---------- حذف تصویر ---------- */
    elseif ($action === 'delete_image') {
        $del = isset($_POST['image_name']) ? (string) $_POST['image_name'] : '';
        if (function_exists('ntf_img_delete') && ntf_img_delete($del)) {
            $ok = 'تصویر حذف شد.';
        } else {
            $err = 'حذف تصویر ممکن نشد.';
        }
    }

    /* ---------- تولید توکن کرون ---------- */
    elseif ($action === 'gen_cron_token') {
        $newToken = ntf_cron_token_generate((int) $u['id']);
        $ok = 'توکن تازه ساخته شد. توکن قبلی دیگر کار نمی‌کند.';
        $GLOBALS['__ntf_show_token'] = $newToken;
    }

    /* ---------- اجرای دستی worker ---------- */
    elseif ($action === 'run_worker') {
        $r = ntf_worker_run(true);
        $ok = 'worker: پردازش ' . (int) $r['processed']
            . ' · ارسال ' . (int) $r['sent']
            . ' · لغو ' . (int) $r['cancelled']
            . ' · تعویق ' . (int) $r['deferred']
            . ' · خطا ' . (int) $r['failed']
            . ' · ' . (int) $r['elapsed'] . ' ثانیه';
    }

    else {
        $err = 'درخواست نامعتبر.';
    }
}

/* ================================================================= */
/* داده‌های نمایش                                                     */
/* ================================================================= */
$stats = ntf_admin_stats();
$levels = ntf_admin_level_distribution();
$recent = ntf_admin_recent(30);
$campaigns = ntf_admin_campaigns(20);
$crowded = ntf_admin_crowded_users(5);

// جست‌وجوی کاربر برای انتخاب مخاطب (§۱۳.۲ گام ۱)
$searchQ    = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$searchRes  = ($searchQ !== '' && function_exists('ntf_admin_search_users'))
    ? ntf_admin_search_users($searchQ) : array();
$pickedUser = isset($_GET['uid']) ? (int) $_GET['uid'] : 0;
$pickedInfo = null;
if ($pickedUser > 0) {
    try {
        $pu = joma_query_one('SELECT id, username, first_name, last_name FROM joma_users WHERE id = ?', 'i', array($pickedUser));
        if ($pu) {
            $pickedInfo = array(
                'id'       => (int) $pu['id'],
                'username' => (string) $pu['username'],
                'name'     => trim((string) $pu['first_name'] . ' ' . (string) $pu['last_name']),
            );
        }
    } catch (Throwable $e) { $pickedInfo = null; }
}

/*
 * ⚠️ دلیل وجود این بلوک: مدیر وارد می‌شد، بخش «۲) پیام را بنویسید» را می‌دید،
 * ولی هیچ گیرنده‌ای انتخاب نشده بود و فرم بی‌اثر به‌نظر می‌رسید («امکان ارسال
 * پیام نبود»). حالا تا وقتی کسی انتخاب نشده، فهرست کوتاهی از کاربران همان‌جا
 * هست و با یک کلیک انتخاب می‌شود.
 */
$quickUsers = array();
if (!$pickedInfo) {
    // ⚠️ جوما تابع joma_query_all ندارد — فقط joma_query / joma_query_one.
    // نسخهٔ اول این کد joma_query_all را صدا می‌زد و آزمون واقعی خطای
    // «تابع تعریف نشده» داد. با همان API موجود بازنویسی شد.
    try {
        $quickUsers = joma_query(
            'SELECT id, username, first_name, last_name FROM joma_users ORDER BY id DESC LIMIT 12',
            '', array());
    } catch (Throwable $e) { $quickUsers = array(); }
}

$panelKinds = array();
foreach (ntf_kinds() as $k => $def) {
    if (!empty($def['from_panel'])) $panelKinds[$k] = $def;
}

// تصویرهای موجود برای انتخاب در فرم ارسال
$imageList = function_exists('ntf_img_list') ? ntf_img_list(30) : array();
$newImage  = isset($GLOBALS['__ntf_new_image']) ? (string) $GLOBALS['__ntf_new_image'] : '';

joma_header('مدیریت اعلان', array(
    array('label' => 'داشبورد', 'href' => joma_url('index.php?p=dashboard')),
    array('label' => 'مدیریت اعلان'),
));
?>

<?php joma_v2_pagehead('مدیریت', 'کنسول اعلان', 'نظارت، ارسال کنترل‌شده، و شفافیت کامل.', ''); ?>

<?php if ($ok) echo '<p class="toast ok">' . e($ok) . '</p>'; ?>
<?php if ($err) echo '<p class="toast bad">' . e($err) . '</p>'; ?>

<?php
$tokStatus = ntf_cron_token_status();
$showToken = isset($GLOBALS['__ntf_show_token']) ? (string) $GLOBALS['__ntf_show_token'] : '';
?>

<!-- ==================== اتصال کرون ==================== -->
<section class="card" style="margin-top:16px">
  <div class="k">اتصال کرون</div>

  <?php if (!$tokStatus['exists']) { ?>
    <p class="tiny" style="margin-top:6px">
      توکن کرون ساخته نشده. تا ساخته نشود، endpoint کرون بسته است و هیچ اعلانی به‌صورت زمان‌بندی‌شده پردازش نمی‌شود.
    </p>
  <?php } else { ?>
    <p class="tiny" style="margin-top:6px">
      توکن فعال است (<?php echo (int) $tokStatus['len']; ?> کاراکتر، شروع با <code><?php echo e($tokStatus['preview']); ?></code>).
      مقدار کامل فقط یک‌بار — همان لحظهٔ ساخت — نمایش داده می‌شود.
    </p>
  <?php } ?>

  <?php if ($showToken !== '') { ?>
    <div style="margin-top:10px;padding:10px;background:var(--line,#f5f5f5);border-radius:8px">
      <div class="tiny">آدرس کامل برای cron — همین حالا کپی کن؛ دیگر نمایش داده نمی‌شود:</div>
      <code style="display:block;margin-top:6px;word-break:break-all;font-size:12px"><?php echo e(ntf_cron_url($showToken)); ?></code>
    </div>
  <?php } ?>

  <form method="post" style="margin-top:12px">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="gen_cron_token">
    <button class="btn <?php echo $tokStatus['exists'] ? 'sec' : ''; ?> sm" type="submit">
      <?php echo $tokStatus['exists'] ? 'ساخت توکن تازه (توکن قبلی باطل می‌شود)' : 'ساخت توکن کرون'; ?>
    </button>
  </form>

  <details style="margin-top:12px">
    <summary class="tiny" style="cursor:pointer">راهنمای تنظیم cron</summary>
    <p class="tiny" style="margin-top:8px">
      در cPanel یا پنل هاست، یک Cron Job با این مشخصات بساز:
    </p>
    <ul class="tiny" style="margin:6px 18px">
      <li>تکرار: <b>هر ۵ دقیقه</b> (<code>*/5 * * * *</code>)</li>
      <li>فرمان: <code>curl -s "ADDRESS" &gt;/dev/null 2&gt;&amp;1</code></li>
      <li>به‌جای <code>ADDRESS</code> همان آدرسی را بگذار که بالا ساختی.</li>
    </ul>
    <p class="tiny">
      تا وقتی cron تنظیم نشده، اعلان‌های درون‌برنامه‌ای ساخته می‌شوند ولی ارسال بیرونی
      (Push) انجام نمی‌شود. مرکز اعلان کاربر همچنان کار می‌کند.
    </p>
  </details>
</section>

<!-- ==================== آمار ==================== -->
<div class="grid grid-2">
  <section class="card">
    <div class="k">وضعیت امروز</div>
    <div class="profile-list" style="margin-top:8px">
      <div class="row"><span>اعلان امروز (ارسال‌شده)</span><b><?php echo (int) $stats['sent_today']; ?></b></div>
      <div class="row"><span>لغو امروز</span><b><?php echo (int) $stats['cancelled_today']; ?></b></div>
      <div class="row"><span>در صف</span><b><?php echo (int) $stats['queued']; ?></b></div>
      <div class="row"><span>خوانده‌نشده (کل)</span><b><?php echo (int) $stats['unread_total']; ?></b></div>
      <div class="row"><span>نرخ بی‌توجهی ۳۰ روز</span><b><?php echo (int) $stats['ignore_rate']; ?>%</b></div>
      <div class="row"><span>دستگاه‌های دارای اعلان</span>
        <b><?php echo (int) $stats['push_devices']; ?></b>
        <a href="<?php echo e(joma_url('index.php?p=notify_push_check')); ?>"
           class="tiny" style="margin-right:6px">جزئیات هر دستگاه</a></div>
      <div class="row"><span>کاربران دارای اعلان</span><b><?php echo (int) $stats['push_users']; ?></b></div>
      <div class="row"><span>ارسال بیرونی موفق امروز</span><b><?php echo (int) $stats['push_ok_today']; ?></b></div>
      <?php if ((int) $stats['push_fail_today'] > 0) { ?>
        <div class="row"><span>ارسال بیرونی ناموفق امروز</span><b><?php echo (int) $stats['push_fail_today']; ?></b></div>
      <?php } ?>
      <?php if ((int) $stats['push_gone_today'] > 0) { ?>
        <div class="row"><span>دستگاه‌های منقضی امروز</span><b><?php echo (int) $stats['push_gone_today']; ?></b></div>
      <?php } ?>
    </div>

    <?php if (empty($stats['push_ready'])) { ?>
      <p class="tiny" style="margin-top:10px;line-height:2">
        اعلان بیرونی هنوز تنظیم نشده است. یک بار
        <a href="<?php echo e(joma_url('index.php?p=setup_push')); ?>">صفحهٔ ساخت کلید اعلان</a>
        را باز کن و دکمه را بزن.
      </p>
    <?php } elseif ((int) $stats['push_devices'] === 0) { ?>
      <p class="tiny" style="margin-top:10px;line-height:2">
        کلید اعلان آماده است، ولی هنوز هیچ کاربری اعلان را روشن نکرده.
        کاربران از <b>تنظیمات اعلان‌ها</b> می‌توانند روشنش کنند.
      </p>
    <?php } ?>

    <form method="post" style="margin-top:12px">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="run_worker">
      <button class="btn sec sm" type="submit">اجرای دستی صف</button>
    </form>
    <p class="tiny" style="margin-top:6px">در حالت عادی cron این کار را می‌کند؛ این دکمه فقط برای آزمون است.</p>
  </section>

  <section class="card">
    <div class="k">توزیع سطح تنزل</div>
    <div class="profile-list" style="margin-top:8px">
      <?php foreach ($levels as $lvl => $cnt) { ?>
        <div class="row">
          <span><?php echo (int) $lvl; ?> — <?php
            $names = array(0 => 'عادی', 1 => 'آرام‌تر', 2 => 'کم‌تعداد', 3 => 'سکوت');
            echo e(isset($names[$lvl]) ? $names[$lvl] : '?');
          ?></span>
          <b><?php echo (int) $cnt; ?></b>
        </div>
      <?php } ?>
    </div>
    <p class="tiny" style="margin-top:8px">
      سطح ۳ یعنی اعلان ترغیبی نمی‌رود. کاربر همیشه می‌تواند خودش برگردد.
    </p>
  </section>
</div>

<!-- ==================== انتخاب کاربر ==================== -->
<section class="card" style="margin-top:16px">
  <div class="k">۱) گیرنده را انتخاب کنید</div>
  <p class="tiny" style="margin-top:4px">
    نام یا نام کاربری را بنویسید. برای آزمایش، بهتر است اول به خودتان بفرستید.
  </p>

  <form method="get" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
    <input type="hidden" name="p" value="admin_notifications">
    <input class="inp" type="text" name="q" value="<?php echo e($searchQ); ?>"
           placeholder="مثلاً: javad یا مینا" style="flex:1;min-width:180px">
    <button class="btn" type="submit">جست‌وجو</button>
  </form>

  <?php if (!$pickedInfo && !empty($quickUsers)): ?>
    <p class="tiny" style="margin-top:14px;font-weight:700">یا همین‌جا یکی را انتخاب کنید:</p>
    <div style="margin-top:8px">
      <?php foreach (array_slice($quickUsers, 0, 12) as $qu):
        $qn = trim((string) ($qu['first_name'] ?? '') . ' ' . (string) ($qu['last_name'] ?? ''));
        if ($qn === '') $qn = (string) ($qu['username'] ?? ('#' . (int) $qu['id']));
      ?>
        <a class="btn sec sm" style="margin:3px;display:inline-block;text-decoration:none"
           href="<?php echo e(joma_url('index.php?p=admin_notifications&uid=' . (int) $qu['id'])); ?>">
          <?php echo e($qn); ?>
          <span class="tiny" style="opacity:.7">(<?php echo e((string) ($qu['username'] ?? '')); ?>)</span>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($searchQ !== ''): ?>
    <?php if (empty($searchRes)): ?>
      <p class="tiny" style="margin-top:10px">کاربری با این نام پیدا نشد.</p>
    <?php else: ?>
      <p class="tiny" style="margin-top:10px"><?php echo count($searchRes); ?> کاربر پیدا شد. یکی را انتخاب کنید:</p>
      <div style="margin-top:8px">
        <?php foreach ($searchRes as $su): ?>
          <a class="btn sec sm" style="margin:3px;display:inline-block;text-decoration:none"
             href="<?php echo e(joma_url('index.php?p=admin_notifications&q=' . urlencode($searchQ) . '&uid=' . (int) $su['id'])); ?>">
            <?php echo e($su['name']); ?>
            <span class="tiny" style="opacity:.7">(<?php echo e($su['username']); ?>)</span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($pickedInfo): ?>
    <div style="margin-top:14px;padding:12px;border-radius:10px;background:#e8f7ee;border:1px solid #bfe6cd">
      <b>گیرنده انتخاب شد:</b>
      <?php echo e($pickedInfo['name']); ?>
      <span class="tiny">(<?php echo e($pickedInfo['username']); ?> — شناسهٔ <?php echo (int) $pickedInfo['id']; ?>)</span>
    </div>
  <?php endif; ?>
</section>

<!-- ==================== ارسال از پنل ==================== -->
<section class="card" style="margin-top:16px">
  <div class="k">۲) پیام را بنویسید و بفرستید</div>
  <p class="tiny" style="margin-top:4px">
    فقط انواع مجاز. هر ارسال در لاگ ثبت می‌شود و از همان مسیر سیاست‌ها می‌گذرد —
    سقف، ساعت سکوت و ترجیحات کاربر نادیده گرفته نمی‌شود.
  </p>

  <?php if (!$pickedInfo): ?>
    <div style="margin-top:10px;padding:12px;border-radius:10px;background:#fff7e6;border:1px solid #f4dcae">
      <b>اول گیرنده را انتخاب کنید</b> — تا انتخاب نشود، پیام فقط به خودتان می‌رود.
      از بخش «۱) گیرنده را انتخاب کنید» بالا یکی را بزنید.
    </div>
  <?php endif; ?>

  <form method="post" style="margin-top:12px">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action" value="create_campaign">

    <input type="hidden" name="target_user_id" value="<?php echo (int) ($pickedInfo ? $pickedInfo['id'] : 0); ?>">

    <div class="grid grid-2">
      <label>
        <span class="tiny">نوع</span>
        <select class="inp" name="kind">
          <?php foreach ($panelKinds as $k => $def) { ?>
            <option value="<?php echo e($k); ?>"><?php echo e($k); ?> — <?php echo e(ntf_category_label($def['category'])); ?></option>
          <?php } ?>
        </select>
      </label>

      <label>
        <span class="tiny">مخاطب</span>
        <select class="inp" name="target">
          <?php if ($pickedInfo): ?>
            <option value="one_user" selected>
              همان کاربر انتخاب‌شده: <?php echo e($pickedInfo['name']); ?>
            </option>
          <?php endif; ?>
          <option value="me"<?php echo $pickedInfo ? '' : ' selected'; ?>>فقط خودم (آزمون امن)</option>
          <option value="plan_running">کاربران با برنامهٔ در حال اجرا</option>
          <option value="no_plan">کاربران بدون برنامه</option>
          <option value="active_7d">فعال در ۷ روز گذشته</option>
          <option value="inactive_14d">بی‌تعامل بیش از ۱۴ روز</option>
        </select>
      </label>
    </div>

    <label style="display:block;margin-top:10px">
      <span class="tiny">عنوان</span>
      <input class="inp" type="text" name="title" maxlength="190" required
             placeholder="کوتاه و بی‌طرف">
    </label>

    <label style="display:block;margin-top:10px">
      <span class="tiny">متن</span>
      <textarea class="inp" name="body" rows="3" maxlength="1000"
                placeholder="متن درون‌برنامه — بدون دادهٔ حساس"></textarea>
    </label>

    <p class="tiny" style="margin-top:8px">
      متن نباید شامل کلمات مربوط به وضعیت روانی، آزمون یا نمره باشد.
      این محدودیت برای محافظت از حریم خصوصی کاربر روی صفحهٔ قفل است.
    </p>

    <?php /* ---------- تصویر پیام (اختیاری) ---------- */ ?>
    <div style="display:block;margin-top:14px">
      <span class="tiny">تصویر پیام (اختیاری)</span>

      <?php if (!empty($imageList)): ?>
        <select class="inp" name="icon_name" style="margin-top:6px">
          <option value="">— بدون تصویر —</option>
          <?php foreach ($imageList as $im): ?>
            <option value="<?php echo e($im['name']); ?>"
              <?php echo ($newImage === $im['name'] ? 'selected' : ''); ?>>
              <?php echo e($im['name']); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
          <?php foreach (array_slice($imageList, 0, 6) as $im): ?>
            <div style="text-align:center">
              <img src="<?php echo e(ntf_img_page_url($im['name'])); ?>" alt=""
                   style="width:74px;height:74px;object-fit:cover;border-radius:8px;border:1px solid #e2e7ee">
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <input type="hidden" name="icon_name" value="">
        <p class="tiny" style="margin-top:6px">هنوز تصویری آپلود نشده است. از کادر زیر اضافه کنید.</p>
      <?php endif; ?>

      <p class="tiny" style="margin-top:10px;line-height:2">
        <b>تصویر عمومی است</b> — هر کسی که آدرسش را داشته باشد می‌تواند ببیند.
        تصویر شخصی آپلود نکنید.
        روی گوشی: تصویر بزرگ فقط در کروم اندروید دیده می‌شود؛ بقیهٔ مرورگرها اعلان عادی می‌دهند.
      </p>
    </div>

    <button class="btn" type="submit" style="margin-top:10px">ساخت و ارسال</button>
  </form>

  <?php /* آپلود و مدیریت تصویر — فرم جدا، چون فایل با فرم ارسال قاطی نشود */ ?>
  <div style="margin-top:16px;padding-top:14px;border-top:1px dashed var(--line,#e6ebf2)">
    <span class="tiny">افزودن تصویر تازه</span>
    <form method="post" enctype="multipart/form-data" style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="action" value="upload_image">
      <input class="inp" type="file" name="ntf_image" accept="image/jpeg,image/png" required style="flex:1;min-width:200px">
      <button class="btn sec sm" type="submit">آپلود</button>
    </form>
    <p class="tiny" style="margin-top:6px">فقط JPG یا PNG · حداکثر ۱ مگابایت · نام فایل خودکار عوض می‌شود.</p>
  </div>
</section>

<!-- ==================== کمپین‌های اخیر ==================== -->
<section class="card" style="margin-top:16px">
  <div class="k">کمپین‌های اخیر</div>
  <?php if (empty($campaigns)) { ?>
    <p class="tiny" style="margin-top:8px">هنوز کمپینی ساخته نشده.</p>
  <?php } else { ?>
    <div class="profile-list" style="margin-top:8px">
      <?php foreach ($campaigns as $c) { ?>
        <div class="row">
          <span><?php echo e($c['title']); ?> <span class="tiny">(<?php echo e($c['kind']); ?>)</span></span>
          <b><?php echo (int) $c['created_count']; ?> / <?php echo (int) $c['target_count']; ?></b>
        </div>
      <?php } ?>
    </div>
  <?php } ?>
</section>

<!-- ==================== پرترافیک‌ترین کاربران ==================== -->
<section class="card" style="margin-top:16px">
  <div class="k">پرتعدادترین دریافت‌کنندگان ۳۰ روز</div>
  <p class="tiny" style="margin-top:4px">برای دیدن اینکه هیچ‌کس بیش از سقف دریافت نکرده.</p>
  <?php if (empty($crowded)) { ?>
    <p class="tiny">داده‌ای نیست.</p>
  <?php } else { ?>
    <div class="profile-list" style="margin-top:8px">
      <?php foreach ($crowded as $c) { ?>
        <div class="row">
          <span>کاربر #<?php echo (int) $c['user_id']; ?></span>
          <b><?php echo (int) $c['n']; ?> اعلان</b>
        </div>
      <?php } ?>
    </div>
  <?php } ?>
</section>

<!-- ==================== آخرین رخدادها ==================== -->
<section class="card" style="margin-top:16px">
  <div class="k">آخرین اعلان‌ها</div>
  <?php if (empty($recent)) { ?>
    <p class="tiny" style="margin-top:8px">هنوز اعلانی ساخته نشده.</p>
  <?php } else { ?>
    <div class="profile-list" style="margin-top:8px">
      <?php foreach ($recent as $r) { ?>
        <div class="row">
          <span class="tiny">
            #<?php echo (int) $r['id']; ?>
            · <?php echo e($r['kind']); ?>
            · <?php echo e($r['status']); ?>
            <?php if (!empty($r['cancel_reason'])) echo '· ' . e($r['cancel_reason']); ?>
          </span>
          <span class="tiny"><?php echo e((string) $r['created_at']); ?></span>
        </div>
      <?php } ?>
    </div>
  <?php } ?>
</section>

<?php joma_footer(); ?>
