<?php
/**
 * JOMA — تشخیص اعلان (ابزار مدیر)
 * =========================================================================
 * مسیر: index.php?p=notify_push_check
 *
 * چرا این صفحه ساخته شد:
 *   سه دور پیاپی، «اعلان نمی‌آید» را با حدس و استدلال دنبال کردیم و هر بار
 *   علت جای دیگری بود. این صفحه حالت واقعی **گوشی** و **سرور** را کنار هم
 *   می‌گذارد و می‌گوید کدام حلقه قطع است — بدون خواندن لاگ، بدون حدس.
 *
 * دسترسی: فقط مدیر. هیچ دادهٔ حساسی نمایش نمی‌شود (نه کلید خصوصی، نه
 * endpoint کامل اشتراک‌ها).
 */

require_login();
$u = current_user();

$isAdmin = false;
try {
    if (function_exists('has_perm') && has_perm('ADMIN_ACCESS')) $isAdmin = true;
} catch (Throwable $e) {}
if (!$isAdmin && isset($u['role_key']) && $u['role_key'] === 'admin') $isAdmin = true;

if (!$isAdmin) {
    http_response_code(403);
    joma_header('دسترسی', array());
    echo '<div class="card"><b>دسترسی ندارید</b></div>';
    joma_footer();
    return;
}

/* ---------- وضعیت سمت سرور ---------- */
$pushReady = function_exists('ntf_push_ready') ? ntf_push_ready() : false;
$vapid     = function_exists('ntf_vapid') ? ntf_vapid() : false;
$uid       = (int) $u['id'];

$subs = array();
$activeSubs = 0;
$revokedSubs = 0;
$lastDeliver = array();
try {
    $rows = joma_query(
        "SELECT id, status, last_seen_at, created_at, revoked_at, user_agent
           FROM joma_ntf_subscriptions WHERE user_id = ? ORDER BY id DESC LIMIT 20",
        'i', array($uid));
    $subs = is_array($rows) ? $rows : array();
    foreach ($subs as $r) {
        if ($r['status'] === 'ACTIVE') $activeSubs++;
        else $revokedSubs++;
    }

    // آخرین ارسال‌های بیرونی همین کاربر
    $d = joma_query(
        "SELECT channel, result, created_at FROM joma_ntf_deliveries
          WHERE user_id = ? ORDER BY id DESC LIMIT 8",
        'i', array($uid));
    $lastDeliver = is_array($d) ? $d : array();
} catch (Throwable $e) {}

$prefs = function_exists('ntf_prefs_get') ? ntf_prefs_get($uid) : array();
$pushPref = isset($prefs['master']['push']) ? (bool) $prefs['master']['push'] : false;

$quietOn = function_exists('ntf_in_quiet_hours') ? ntf_in_quiet_hours() : false;
$cronToken = '';
try { $cronToken = (string) ntf_kv_get('cron_token', ''); } catch (Throwable $e) {}
$lastCron = 0;
try { $lastCron = (int) ntf_kv_get('ntf_cron_last_run', 0); } catch (Throwable $e) {}

// آدرس SW — همان چیزی که به مرورگر داده می‌شود (باید تمیز باشد)
$swUrl = '';
try {
    $swUrl = joma_url('ntf-sw.js');
    $swUrl = preg_replace('/([?&])joma_sid=[^&]*(&|$)/', '$1', $swUrl);
    $swUrl = rtrim(str_replace(array('?&', '&&'), array('?', '&'), $swUrl), '?&');
} catch (Throwable $e) {}
$hasSid = (strpos($swUrl, 'joma_sid') !== false);

joma_header('تشخیص اعلان', array(
    array('label' => 'داشبورد', 'href' => joma_url('index.php?p=dashboard')),
    array('label' => 'تشخیص اعلان'),
));
?>
<?php joma_v2_pagehead('مدیریت', 'تشخیص اعلان', 'وضعیت واقعی سرور و گوشی، کنار هم.', ''); ?>

<div class="card">
  <div class="k">۱) وضعیت سرور</div>
  <div class="profile-list" style="margin-top:8px">
    <div class="row"><span>کلید اعلان (VAPID)</span><b><?php echo $pushReady ? 'آماده ✓' : 'تنظیم نشده ✗'; ?></b></div>
    <div class="row"><span>طول کلید عمومی</span><b><?php echo $vapid !== false ? strlen((string) $vapid['public']) . ' کاراکتر' : '—'; ?></b></div>
    <div class="row"><span>دستگاه فعال این کاربر (شما)</span><b style="color:<?php echo $activeSubs > 0 ? '#067647' : '#b42318'; ?>"><?php echo (int) $activeSubs; ?></b></div>
    <div class="row"><span>دستگاه لغوشده</span><b><?php echo (int) $revokedSubs; ?></b></div>
    <div class="row"><span>ترجیح Push شما</span><b style="color:<?php echo $pushPref ? '#067647' : '#b42318'; ?>"><?php echo $pushPref ? 'روشن ✓' : 'خاموش ✗'; ?></b></div>
    <div class="row"><span>ساعت سکوت (الان)</span><b><?php echo $quietOn ? 'در سکوت ✗ — پیام به گوشی نمی‌رود' : 'آزاد ✓'; ?></b></div>
    <div class="row"><span>توکن کرون</span><b><?php echo strlen($cronToken) >= 32 ? 'وجود دارد ✓' : 'ساخته نشده ✗'; ?></b></div>
    <div class="row"><span>آخرین اجرای کرون</span><b><?php echo $lastCron > 0 ? e(ntf_now()) . ' (' . (int) round((time() - $lastCron) / 60) . ' دقیقه پیش)' : 'هرگز ✗'; ?></b></div>
    <div class="row"><span>آدرس Service Worker</span><b style="font-size:11px;direction:ltr"><?php echo e($swUrl); ?></b></div>
    <div class="row"><span>آدرس SW پارامتر نشست دارد؟</span><b style="color:<?php echo $hasSid ? '#b42318' : '#067647'; ?>"><?php echo $hasSid ? 'دارد ✗ (باید نداشته باشد)' : 'ندارد ✓'; ?></b></div>
  </div>
</div>

<!-- ==================== وضعیت گوشی (جاوااسکریپت) ==================== -->
<div class="card">
  <div class="k">۲) وضعیت همین گوشی/مرورگر</div>
  <p class="tiny" style="margin-top:4px">
    این بخش با جاوااسکریپت خوانده می‌شود؛ آنچه مرورگر همین دستگاه می‌بیند.
  </p>
  <div id="ntf-diag" class="profile-list" style="margin-top:8px">
    <div class="row"><span>در حال خواندن…</span><b>…</b></div>
  </div>
  <pre id="ntf-diag-raw" style="margin-top:12px;padding:12px;background:#f6f7f9;border-radius:8px;
       font-size:11px;direction:ltr;text-align:left;overflow:auto;max-height:260px;white-space:pre-wrap"></pre>
  <p class="tiny" style="margin-top:8px">
    اگر خواستید برای پشتیبانی بفرستید، همین متن بالا را کپی کنید — هیچ دادهٔ حساسی در آن نیست.
  </p>
</div>

<!-- ==================== ارسال‌های اخیر ==================== -->
<div class="card">
<?php
/*
 * ⚠️ دلیل وجود این بلوک (اندازه‌گیری، نه حدس):
 * گزارش مالک: «روی لپ‌تاپ پیام با عکس رسید، روی گوشی اندروید نرسید».
 * برای پاسخ دادن به این «چرا»، باید دیده شود که گوشی در سرور ثبت است یا نه.
 * این بلوک فقط می‌خواند: هر دستگاه، وضعیت، آخرین تماس، و نتیجهٔ آخرین
 * ارسال بیرونی به همان کاربر. هیچ دکمه‌ای اینجا چیزی را تغییر نمی‌دهد.
 */
$ntfDiagUid = isset($_GET['uid']) ? (int) $_GET['uid'] : (int) $u['id'];
if ($ntfDiagUid <= 0) $ntfDiagUid = (int) $u['id'];

$ntfDiagDevices = array();
$ntfDiagWho = '';
try {
    $ntfDiagWhoRow = joma_query_one(
        'SELECT id, username, first_name, last_name FROM joma_users WHERE id = ?',
        'i', array($ntfDiagUid));
    if ($ntfDiagWhoRow) {
        $ntfDiagWho = trim((string) $ntfDiagWhoRow['first_name'] . ' '
            . (string) $ntfDiagWhoRow['last_name']);
        if ($ntfDiagWho === '') $ntfDiagWho = (string) $ntfDiagWhoRow['username'];
    }
    $ntfDiagDevices = joma_query(
        "SELECT id, device_label, user_agent, status, fail_count,
                created_at, last_seen_at, revoked_at
           FROM joma_ntf_subscriptions
          WHERE user_id = ?
          ORDER BY COALESCE(last_seen_at, created_at) DESC
          LIMIT 20", 'i', array($ntfDiagUid));
    if (!is_array($ntfDiagDevices)) $ntfDiagDevices = array();
} catch (Throwable $e) { $ntfDiagDevices = array(); }

// آخرین نتایج ارسال بیرونی به همین کاربر (برای دیدن اینکه گوشی جواب داد یا نه)
$ntfDiagDeliv = array();
try {
    $ntfDiagDeliv = joma_query(
        "SELECT result, http_code, error, created_at
           FROM joma_ntf_deliveries
          WHERE channel = 'push' AND user_id = ?
          ORDER BY id DESC LIMIT 12", 'i', array($ntfDiagUid));
    if (!is_array($ntfDiagDeliv)) $ntfDiagDeliv = array();
} catch (Throwable $e) { $ntfDiagDeliv = array(); }
?>
  <div class="k">۲-ب) دستگاه‌های ثبت‌شدهٔ این کاربر</div>
  <p style="margin:6px 0 10px;opacity:.8;line-height:1.9">
    کاربر: <b><?php echo e($ntfDiagWho !== '' ? $ntfDiagWho : ('#' . $ntfDiagUid)); ?></b>
    · برای دیدن کاربر دیگر، به آدرس <code>&amp;uid=شناسه</code> اضافه کن.
    <br>اگر گوشی در این فهرست <b>نیست</b>، یعنی سرور آن را نمی‌شناسد و ارسال به آن
    ممکن نیست — نه اینکه تصویر خراب باشد.
  </p>
  <?php if (empty($ntfDiagDevices)): ?>
    <div class="row"><span>هیچ دستگاهی برای این کاربر ثبت نیست</span><b style="color:#b42318">✗</b></div>
  <?php else: ?>
  <table style="width:100%;border-collapse:collapse;font-size:13px">
    <tr style="opacity:.65;text-align:right">
      <th style="padding:4px">#</th><th style="padding:4px">دستگاه</th>
      <th style="padding:4px">وضعیت</th><th style="padding:4px">آخرین تماس</th>
      <th style="padding:4px">خطا</th>
    </tr>
    <?php foreach ($ntfDiagDevices as $dv):
        $isAct = ((string) $dv['status'] === 'ACTIVE');
        $lab = (string) $dv['device_label'];
        if ($lab === '') $lab = ntf_clip((string) $dv['user_agent'], 48);
    ?>
    <tr style="border-top:1px solid rgba(0,0,0,.08)">
      <td style="padding:4px"><?php echo (int) $dv['id']; ?></td>
      <td style="padding:4px"><?php echo e($lab !== '' ? $lab : 'ناشناس'); ?></td>
      <td style="padding:4px;color:<?php echo $isAct ? '#067647' : '#b42318'; ?>">
        <?php echo $isAct ? 'فعال' : 'لغوشده'; ?>
      </td>
      <td style="padding:4px"><?php echo e((string) ($dv['last_seen_at'] ? $dv['last_seen_at'] : $dv['created_at'])); ?></td>
      <td style="padding:4px"><?php echo (int) $dv['fail_count']; ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>

  <div class="k" style="margin-top:16px">۲-ج) آخرین ارسال‌های بیرونی به این کاربر</div>
  <?php if (empty($ntfDiagDeliv)): ?>
    <div class="row"><span>هیچ ارسال بیرونی برای این کاربر ثبت نشده</span><b>—</b></div>
  <?php else: ?>
  <table style="width:100%;border-collapse:collapse;font-size:13px">
    <tr style="opacity:.65;text-align:right">
      <th style="padding:4px">زمان</th><th style="padding:4px">نتیجه</th>
      <th style="padding:4px">HTTP</th><th style="padding:4px">خطا</th>
    </tr>
    <?php foreach ($ntfDiagDeliv as $dl): ?>
    <tr style="border-top:1px solid rgba(0,0,0,.08)">
      <td style="padding:4px"><?php echo e((string) $dl['created_at']); ?></td>
      <td style="padding:4px;color:<?php echo ((string) $dl['result'] === 'OK') ? '#067647' : '#b42318'; ?>">
        <?php echo e((string) $dl['result']); ?>
      </td>
      <td style="padding:4px"><?php echo (int) $dl['http_code']; ?></td>
      <td style="padding:4px"><?php echo e(ntf_clip((string) $dl['error'], 60)); ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>

  <div class="k">۳) آخرین ارسال‌های بیرونی شما</div>
  <?php if (empty($lastDeliver)) { ?>
    <p class="tiny" style="margin-top:8px">هنوز هیچ ارسال بیرونی برای شما ثبت نشده است.</p>
  <?php } else { ?>
    <div class="profile-list" style="margin-top:8px">
      <?php foreach ($lastDeliver as $d) { ?>
        <div class="row">
          <span><?php echo e((string) $d['created_at']); ?> · <?php echo e((string) $d['channel']); ?></span>
          <b style="color:<?php echo ($d['result'] === 'OK') ? '#067647' : '#b42318'; ?>">
            <?php echo e((string) $d['result']); ?>
          </b>
        </div>
      <?php } ?>
    </div>
  <?php } ?>
</div>

<!-- ==================== تعمیر ==================== -->
<div class="card">
  <div class="k">۴) تعمیر خودکار</div>
  <p class="tiny" style="margin-top:6px;line-height:2">
    دکمهٔ زیر ثبت‌های کهنهٔ Service Worker را پاک می‌کند، نسخهٔ تازه را ثبت می‌کند،
    و اگر اجازهٔ اعلان داده شده باشد اشتراک را دوباره در سرور ثبت می‌کند.
  </p>
  <button class="btn" type="button" id="ntf-repair" style="margin-top:10px">تعمیر اعلان روی این دستگاه</button>
  <div id="ntf-repair-msg" class="tiny" style="margin-top:10px;line-height:2"></div>
</div>

<script>
(function () {
  var out = document.getElementById('ntf-diag');
  var raw = document.getElementById('ntf-diag-raw');

  function row(label, value, ok) {
    var color = ok === true ? '#067647' : (ok === false ? '#b42318' : '#1c2430');
    return '<div class="row"><span>' + label + '</span><b style="color:' + color + '">' + value + '</b></div>';
  }

  function collect() {
    var d = { };
    d.secure = (location.protocol === 'https:');
    d.hasNotification = (typeof Notification !== 'undefined');
    d.permission = d.hasNotification ? Notification.permission : 'n/a';
    d.hasSW = !!(navigator.serviceWorker);
    d.standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
                   || navigator.standalone === true;
    d.ua = navigator.userAgent;

    var jobs = [];

    // ثبت‌های SW
    if (d.hasSW && navigator.serviceWorker.getRegistrations) {
      jobs.push(navigator.serviceWorker.getRegistrations().then(function (regs) {
        d.registrations = regs.map(function (r) {
          return {
            scope: r.scope,
            active: r.active ? r.active.scriptURL : '',
            waiting: r.waiting ? r.waiting.scriptURL : '',
            installing: r.installing ? r.installing.scriptURL : ''
          };
        });
      }).catch(function () { d.registrations = []; }));
    }

    // اشتراک Push
    if (d.hasSW) {
      jobs.push(navigator.serviceWorker.getRegistration().then(function (reg) {
        if (!reg || !reg.pushManager) { d.subscription = null; return; }
        return reg.pushManager.getSubscription().then(function (sub) {
          d.subscription = sub ? { endpointHost: (sub.endpoint || '').split('/')[2] || '' } : null;
        });
      }).catch(function () { d.subscription = null; }));
    }

    return Promise.all(jobs).then(function () { return d; });
  }

  function paint() {
    collect().then(function (d) {
      var h = '';
      h += row('HTTPS', d.secure ? 'بله ✓' : 'نه ✗', d.secure);
      h += row('مرورگر از اعلان پشتیبانی می‌کند', d.hasNotification ? 'بله ✓' : 'نه ✗', d.hasNotification);
      h += row('اجازهٔ اعلان', d.permission, d.permission === 'granted');
      h += row('Service Worker پشتیبانی می‌شود', d.hasSW ? 'بله ✓' : 'نه ✗', d.hasSW);
      h += row('حالت نصب‌شده (Add to Home Screen)', d.standalone ? 'بله' : 'نه', null);

      var regs = d.registrations || [];
      h += row('تعداد ثبت Service Worker', String(regs.length), regs.length === 1);
      for (var i = 0; i < regs.length; i++) {
        var r = regs[i];
        var bad = (r.active || r.waiting || r.installing || '').indexOf('joma_sid') !== -1;
        h += row('ثبت ' + (i + 1) + ': ' + (r.scope || ''),
                 (r.active ? 'فعال' : (r.waiting ? 'در انتظار' : 'غیرفعال')) + (bad ? ' — پارامتر نشست دارد ✗' : ''),
                 !bad);
      }

      h += row('اشتراک Push روی این دستگاه', d.subscription ? 'دارد ✓ (' + d.subscription.endpointHost + ')' : 'ندارد ✗', !!d.subscription);

      out.innerHTML = h;
      raw.textContent = JSON.stringify(d, null, 2);
    }).catch(function (e) {
      out.innerHTML = row('خطا در خواندن وضعیت', String(e), false);
    });
  }

  paint();

  // دکمهٔ تعمیر
  var btn = document.getElementById('ntf-repair');
  var box = document.getElementById('ntf-repair-msg');
  if (btn) btn.addEventListener('click', function () {
    btn.disabled = true;
    box.textContent = 'در حال تعمیر…';

    var steps = [];
    function log(t) { steps.push(t); box.innerHTML = steps.join('<br>'); }

    // ۱) مجوز
    var permJob = (typeof Notification !== 'undefined' && Notification.permission !== 'granted')
      ? Notification.requestPermission()
      : Promise.resolve(typeof Notification !== 'undefined' ? Notification.permission : 'denied');

    permJob.then(function (perm) {
      if (perm !== 'granted') {
        log('✗ اجازهٔ اعلان داده نشد (' + perm + '). از قفل کنار آدرس سایت اجازه بده.');
        btn.disabled = false;
        return;
      }
      log('✓ اجازهٔ اعلان داده شده');

      // ۲) پاک‌سازی ثبت‌های کهنه
      return navigator.serviceWorker.getRegistrations().then(function (regs) {
        var jobs = [];
        for (var i = 0; i < regs.length; i++) {
          var r = regs[i];
          var u = (r.active && r.active.scriptURL) || (r.waiting && r.waiting.scriptURL)
                || (r.installing && r.installing.scriptURL) || '';
          if (u.indexOf('ntf-sw.js') !== -1) jobs.push(r.unregister());
        }
        return Promise.all(jobs).then(function () {
          log('✓ ' + jobs.length + ' ثبت Service Worker پاک شد');
        });
      });
    }).then(function (r) {
      if (r === undefined && btn.disabled === false) return null;   // راه متوقف شد

      // ۳) ثبت تازه — همین رمز و مسیر یکسان با صفحهٔ تنظیمات
      var cfg = window.JOMA_NTF_PUSH_CFG || {};
      var swUrl = (cfg.sw || 'ntf-sw.js') + (String(cfg.sw || '').indexOf('?') === -1 ? '?' : '&') + 'v=3';
      return navigator.serviceWorker.register(swUrl, { scope: cfg.scope || './' }).then(function (reg) {
        log('✓ Service Worker تازه ثبت شد');
        return navigator.serviceWorker.ready;
      });
    }).then(function (ready) {
      if (!ready) return null;

      // ۴) کلید عمومی
      var api = (window.JOMA_NTF_PUSH_CFG || {}).api;
      var csrf = (window.JOMA_NTF_PUSH_CFG || {}).csrf;
      return fetch(api + (api.indexOf('?') === -1 ? '?' : '&') + 'action=vapid', { credentials: 'same-origin' })
        .then(function (res) { return res.json(); })
        .then(function (j) {
          if (!j || !j.publicKey) {
            log('✗ کلید اعلان روی سرور نیست');
            return null;
          }
          log('✓ کلید اعلان از سرور گرفته شد');
          return { key: j.publicKey, api: api, csrf: csrf };
        });
    }).then(function (c) {
      if (!c) return null;

      function b64u(s) {
        var pad = s.length % 4;
        if (pad) s += new Array(5 - pad).join('=');
        var raw = atob(s.replace(/-/g, '+').replace(/_/g, '/'));
        var o = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) o[i] = raw.charCodeAt(i);
        return o;
      }

      // ۵) اشتراک
      return navigator.serviceWorker.ready.then(function (ready) {
        return ready.pushManager.getSubscription().then(function (sub) {
          if (sub) return sub;
          return ready.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: b64u(c.key)
          });
        });
      }).then(function (sub) {
        log('✓ اشتراک روی گوشی ساخته شد');
        var s = sub.toJSON();
        return fetch(c.api + (c.api.indexOf('?') === -1 ? '?' : '&') + 'action=subscribe', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ endpoint: s.endpoint, keys: s.keys, csrf: c.csrf })
        }).then(function (r) { return r.json(); }).then(function (j) {
          if (j && j.ok) {
            log('✓ اشتراک در سرور ثبت شد (' + (j.devices || 1) + ' دستگاه فعال)');
            log('<b>تمام — حالا یک پیام آزمایشی بفرست.</b>');
          } else {
            log('✗ سرور اشتراک را نپذیرفت: ' + ((j && j.error) || 'نامشخص'));
          }
        });
      });
    }).catch(function (e) {
      log('✗ خطا: ' + (e && e.message ? e.message : e));
    }).then(function () {
      btn.disabled = false;
      paint();
    });
  });
})();
</script>

<script>
/* پیکربندی برای دکمهٔ تعمیر — همان مقادیر صفحهٔ تنظیمات */
window.JOMA_NTF_PUSH_CFG = window.JOMA_NTF_PUSH_CFG || {
  api: <?php echo json_encode(joma_url('joma-notification-engine/api/notify_subscribe.php'), JSON_UNESCAPED_UNICODE); ?>,
  sw:  <?php echo json_encode($swUrl, JSON_UNESCAPED_UNICODE); ?>,
  scope: <?php echo json_encode(rtrim($GLOBALS['JOMA_BASE'], '/') . '/', JSON_UNESCAPED_UNICODE); ?>,
  csrf: <?php echo json_encode(csrf_token(), JSON_UNESCAPED_UNICODE); ?>
};
</script>

<?php joma_footer(); ?>
