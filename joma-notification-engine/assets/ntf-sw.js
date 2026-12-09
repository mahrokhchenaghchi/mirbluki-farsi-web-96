/**
 * JOMA — Service Worker موتور اعلان (فاز ۲)
 * =========================================================================
 * این فایل در ریشهٔ جوما قرار می‌گیرد:  <joma>/ntf-sw.js
 *
 * چرا ریشه و نه پوشهٔ موتور؟
 *   محدودهٔ Service Worker (scope) تابع محل فایل آن است. اگر داخل
 *   joma-notification-engine/ باشد، فقط همان پوشه را می‌پوشاند. ما باید
 *   همهٔ صفحه‌های جوما را بپوشانیم تا اعلان روی هر صفحه‌ای کار کند.
 *
 * نکتهٔ iOS: WebKit اجازهٔ اعلان «نامرئی» نمی‌دهد. هر push باید
 * showNotification بدهد، وگرنه اشتراک باطل می‌شود (§۹.۳).
 */

'use strict';

/* نسخه را وقتی فایل عوض شد بالا ببرید تا مرورگر SW تازه را بگیرد */
var NTF_SW_VERSION = '3';
var NTF_DEFAULT_URL = 'index.php?p=notifications';

/* ------------------------------------------------------------------ */
/* بج روی آیکون اپ                                                    */
/* ------------------------------------------------------------------ */
/*
 * چرا این‌جاست و در صفحه نیست؟
 *   اگر صفحه بسته باشد، تنها چیزی که بیدار می‌شود همین Service Worker
 *   است. تنها راه گذاشتن عدد/نقطه روی آیکون در همان لحظه، همین‌جاست.
 *
 * تفاوت دستگاه‌ها (اندازه‌گیری‌شده از مستندات مرورگرها، نه حدس):
 *   · اندروید: خودِ اندروید روی آیکون PWA نقطه می‌گذارد، ولی API بج
 *     عددی را پشتیبانی نمی‌کند. پس عدد ارسال نمی‌شود.
 *   · ویندوز/مک/کرومیوم دسکتاپ: عدد نمایش داده می‌شود.
 *   · آیفون: بج پشتیبانی نمی‌شود؛ فراخوانی بی‌صدا نادیده می‌رود.
 *
 * هیچ‌کدام از این‌ها خطا نمی‌دهند — نبودشان فقط یعنی «این دستگاه بج ندارد».
 */
function ntfSetBadge(n) {
  try {
    if (!self.navigator) return;
    var isAndroid = /Android/i.test(self.navigator.userAgent || '');
    if (typeof self.navigator.setAppBadge !== 'function') return;
    if (isAndroid) {
      // اندروید خودش نقطه می‌گذارد؛ عدد پشتیبانی نمی‌شود
      return;
    }
    var p = (n > 0)
      ? self.navigator.setAppBadge(n)
      : (typeof self.navigator.clearAppBadge === 'function' ? self.navigator.clearAppBadge() : null);
    if (p && p.catch) p.catch(function () { /* بی‌صدا */ });
  } catch (e) { /* هرگز اعلان را نشکن */ }
}

/* ------------------------------------------------------------------ */
/* نصب و فعال‌سازی                                                     */
/* ------------------------------------------------------------------ */

self.addEventListener('install', function (event) {
  // SW تازه بدون انتظار فعال شود — اعلان‌ها معطل نمانند
  self.skipWaiting();
});

self.addEventListener('activate', function (event) {
  event.waitUntil(self.clients.claim());
});

/*
 * ⚠️ باگ واقعی: ntf-push.js پیام NTF_SKIP_WAITING می‌فرستد تا نسخهٔ
 * در انتظار فوراً فعال شود — ولی **هیچ شنونده‌ای برای آن نبود**.
 * نتیجه: اگر نسخهٔ تازهٔ این فایل روی گوشی در حالت «waiting» می‌ماند
 * (که پس از هر به‌روزرسانی رخ می‌دهد)، هرگز فعال نمی‌شد و گوشی با
 * کد قدیمی اعلان می‌ساخت — مثلاً بدون تصویر.
 * این شنونده همان حلقهٔ گم‌شده است.
 */
self.addEventListener('message', function (event) {
  var d = event.data || {};
  if (d.type === 'NTF_SKIP_WAITING' || d.type === 'SKIP_WAITING') {
    self.skipWaiting();
    if (self.clients && self.clients.claim) {
      event.waitUntil(self.clients.claim());
    }
  }
});

/* ------------------------------------------------------------------ */
/* دریافت Push                                                        */
/* ------------------------------------------------------------------ */

self.addEventListener('push', function (event) {
  var data = {};

  if (event.data) {
    try {
      data = event.data.json();
    } catch (e) {
      // اگر JSON نبود، متن خام را نشان بده — هرگز بی‌صدا رد نکن
      data = { title: 'جوما', body: event.data.text() };
    }
  }

  var title = data.title || 'جوما';
  var options = {
    body: data.body || 'یک اعلان تازه داری',
    tag: data.tag || 'joma-ntf',
    // اعلان‌های هم‌موضوع جای هم را می‌گیرند، نه این‌که روی هم تلنبار شوند
    renotify: true,
    requireInteraction: false,
    data: {
      url: data.url || NTF_DEFAULT_URL,
      id: data.id || 0
    }
  };

  if (data.icon)  options.icon  = data.icon;
  if (data.badge) options.badge = data.badge;

  /*
   * تصویر بزرگ روی اعلان (صفحهٔ قفل).
   *
   * ⚠️ فقط کروم اندروید این را نشان می‌دهد. فایرفاکس، Safari و
   * آیفون فیلد image را بی‌صدا نادیده می‌گیرند — اعلان عادی می‌آید،
   * هیچ خطایی نمی‌دهد. پس این خط هرگز اعلان را نمی‌شکند.
   */
  if (data.image) options.image = data.image;

  // ⚠️ اجباری برای iOS — بدون showNotification اشتراک باطل می‌شود
  event.waitUntil(self.registration.showNotification(title, options).then(function () {
    /*
     * بج: عدد نخوانده را از خودِ سرور می‌خوانیم، ولی هرگز اعلان را
     * معطل یا خراب نمی‌کنیم. اگر شبکه یا نشست نبود، فقط بج به‌روز نمی‌شود.
     */
    return ntfRefreshBadge();
  }));
});

/*
 * گرفتن عدد نخوانده از سرور و گذاشتنش روی آیکون.
 * مسیر نسبی است تا با هر دامنه و زیرپوشه‌ای کار کند.
 */
function ntfRefreshBadge() {
  if (!self.navigator || typeof self.navigator.setAppBadge !== 'function') return;
  try {
    return fetch('joma-notification-engine/api/notify_subscribe.php?action=badge',
                 { credentials: 'include', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j || !j.ok) return;
        ntfSetBadge(parseInt(j.unread, 10) || 0);
      })
      .catch(function () { /* بی‌صدا — بج ارزش شکستن اعلان را ندارد */ });
  } catch (e) { return; }
}

/* پیام از صفحه: «بج را روی این عدد بگذار» (وقتی کاربر اعلان را خوانده) */
self.addEventListener('message', function (event) {
  var d = event.data || {};
  if (d.type === 'NTF_BADGE') {
    ntfSetBadge(parseInt(d.count, 10) || 0);
  }
});

/* ------------------------------------------------------------------ */
/* کلیک روی اعلان                                                     */
/* ------------------------------------------------------------------ */

self.addEventListener('notificationclick', function (event) {
  event.notification.close();

  var target = (event.notification.data && event.notification.data.url)
      ? event.notification.data.url
      : NTF_DEFAULT_URL;

  // مسیر مطلق نسبت به ریشهٔ سایت
  var url;
  try {
    url = new URL(target, self.registration.scope).href;
  } catch (e) {
    url = self.registration.scope;
  }

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true })
      .then(function (list) {
        // اگر جوما باز است، همان تب را ببر — تب تازه نساز
        for (var i = 0; i < list.length; i++) {
          var c = list[i];
          if (c.url.indexOf(self.registration.scope) === 0 && 'focus' in c) {
            if ('navigate' in c) {
              return c.navigate(url).then(function (cl) {
                return cl && cl.focus ? cl.focus() : undefined;
              }).catch(function () { return c.focus(); });
            }
            return c.focus();
          }
        }
        // جوما بسته است ⇒ پنجرهٔ تازه
        if (self.clients.openWindow) return self.clients.openWindow(url);
      })
  );
});

/* ------------------------------------------------------------------ */
/* اشتراک منقضی‌شده — مرورگر خبر می‌دهد                                */
/* ------------------------------------------------------------------ */

self.addEventListener('pushsubscriptionchange', function (event) {
  // مرورگر اشتراک را نو کرده؛ اشتراک تازه باید به سرور برسد.
  event.waitUntil(
    self.registration.pushManager.getSubscription().then(function (sub) {
      if (!sub) return;
      var s = sub.toJSON();
      return fetch('joma-notification-engine/api/notify_subscribe.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'subscribe',
          endpoint: s.endpoint,
          keys: s.keys
        })
      }).catch(function () { /* بی‌صدا — دفعهٔ بعد دوباره تلاش می‌شود */ });
    })
  );
});
