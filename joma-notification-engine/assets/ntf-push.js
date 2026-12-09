/**
 * JOMA — کلاینت Web Push (فاز ۲)
 * =========================================================================
 * این فایل در ریشهٔ جوما قرار می‌گیرد:  <joma>/ntf-push.js
 *
 * چرا ریشه؟ چون Service Worker در ریشه است و scope آن باید همهٔ جومـا
 * را بپوشاند.
 *
 * سه قانون غیرقابل‌مذاکره (سند §۱ اصل P2 «اجازه، نه فرض»):
 *   ۱) هیچ مجوزی بدون کلیک کاربر خواسته نمی‌شود.
 *   ۲) اگر مجوز رد شد، هیچ اشتراکی ساخته نمی‌شود و هیچ خطایی به کاربر
 *      نشان داده نمی‌شود — فقط راهنما.
 *   ۳) شکست Push هرگز باعث از دست رفتن پیام نمی‌شود؛ پیام در مرکز
 *      اعلان جوما هست.
 */

(function () {
  'use strict';

  var CFG = window.JOMA_NTF_PUSH_CFG || {};
  var API = CFG.api || 'joma-notification-engine/api/notify_subscribe.php';
  var SW_URL = CFG.sw || 'ntf-sw.js';
  // نسخهٔ Service Worker — با هر تغییر در ntf-sw.js این را یکی زیاد کنید
  var SW_VERSION = '3';
  var CSRF = CFG.csrf || '';

  var state = {
    supported: false,
    permission: 'default',
    subscribed: false
  };

  /* ---------------------------------------------------------------- */
  /* ابزار                                                             */
  /* ---------------------------------------------------------------- */

  function b64uToBytes(s) {
    var pad = s.length % 4;
    if (pad) s += new Array(5 - pad).join('=');
    var raw = atob(s.replace(/-/g, '+').replace(/_/g, '/'));
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }

  function api(action, body) {
    var opts = {
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' }
    };

    if (body) {
      opts.method = 'POST';
      body.csrf = CSRF;
      opts.body = JSON.stringify(body);
    }

    var url = API + (API.indexOf('?') === -1 ? '?' : '&') + 'action=' + encodeURIComponent(action);
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'BAD_JSON' }; });
    });
  }

  /* ---------------------------------------------------------------- */
  /* تشخیص پشتیبانی — با دقت به iOS                                   */
  /* ---------------------------------------------------------------- */

  function detect() {
    var hasSW = 'serviceWorker' in navigator;
    var hasPush = 'PushManager' in window;
    var hasNotif = 'Notification' in window;

    state.supported = hasSW && hasPush && hasNotif;
    if (hasNotif && state.supported) {
      state.permission = Notification.permission;
    }

    // iOS/iPadOS: فقط وقتی کار می‌کند که سایت به صفحهٔ اصلی اضافه شده باشد
    var nav = (typeof navigator !== 'undefined') ? navigator : (window.navigator || {});
    var ua = nav.userAgent || '';
    var isIOS = /iPad|iPhone|iPod/.test(ua) ||
                (nav.platform === 'MacIntel' && nav.maxTouchPoints > 1);
    var standalone = nav.standalone === true ||
                     (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);

    state.isIOS = isIOS;
    state.iosNeedsInstall = isIOS && !standalone;
    return state;
  }

  /* ---------------------------------------------------------------- */
  /* ثبت Service Worker                                                */
  /* ---------------------------------------------------------------- */

  /*
   * پاک‌سازی ثبت‌های کهنه.
   *
   * ⚠️ چرا لازم است: پیش از این، آدرس ثبت SW یک پارامتر نشست داشت
   * (joma_sid). مرورگر هر آدرس متفاوت را یک registration جدا می‌داند،
   * پس گوشی کاربر ممکن است چندین ثبت کهنه داشته باشد — بعضی با نشست
   * منقضی. آن‌ها هنگام به‌روزرسانی شکست می‌خورند و اعلان را قطع می‌کنند.
   * اینجا همهٔ ثبت‌های همین دامنه پاک می‌شوند و یکی تمیز ساخته می‌شود.
   */
  function purgeStaleWorkers() {
    if (!navigator || !('serviceWorker' in navigator) || !navigator.serviceWorker.getRegistrations) {
      return Promise.resolve();
    }
    return navigator.serviceWorker.getRegistrations().then(function (regs) {
      var jobs = [];
      for (var i = 0; i < regs.length; i++) {
        var reg = regs[i];
        var url = (reg.active && reg.active.scriptURL) || (reg.installing && reg.installing.scriptURL)
                || (reg.waiting && reg.waiting.scriptURL) || '';
        if (url.indexOf('ntf-sw.js') === -1) continue;   // فقط SW خودمان
        // آدرس باید پایه باشد؛ اگر پارامتر داشت یا ثبت مرده بود ⇒ دور بریز
        var stale = url.indexOf('joma_sid') !== -1;
        try {
          if (reg.scope && CFG.scope && reg.scope !== CFG.scope) stale = true;
        } catch (e) {}
        if (stale) {
          jobs.push(reg.unregister().catch(function () { return false; }));
        }
      }
      return Promise.all(jobs);
    }).catch(function () { return null; });
  }

  function registerSW() {
    if (!navigator || !('serviceWorker' in navigator)) return Promise.resolve(null);
    /*
     * به‌روزرسانی Service Worker.
     *
     * ⚠️ قاعدهٔ مهم: مرورگر فقط وقتی نسخهٔ تازهٔ SW را می‌گیرد که فایل
     * با یک آدرس تازه درخواست شود. بدون تغییر آدرس، مرورگر ممکن است
     * کد قدیمی را تا ۲۴ ساعت نگه دارد — و گوشی با کد قدیمی اعلان
     * بسازد (مثلاً بدون تصویر). با نسخه در آدرس، این قطع می‌شود.
     */
    var swUrl = SW_URL + (SW_URL.indexOf('?') === -1 ? '?' : '&') + 'v=' + SW_VERSION;

    // اول ثبت‌های کهنه، بعد ثبت تازه
    return purgeStaleWorkers().then(function () {
      return navigator.serviceWorker.register(swUrl, { scope: CFG.scope || './' });
    })
      .then(function (reg) {
        // اگر نسخهٔ تازه در انتظار است، فوراً فعالش کن
        if (reg.waiting) reg.waiting.postMessage({ type: 'NTF_SKIP_WAITING' });
        try { reg.update(); } catch (e) {}
        return reg;
      })
      .catch(function (e) {
        // شکست SW نباید صفحه را بشکند
        if (window.console) console.warn('[JOMA NTF] SW register failed', e);
        return null;
      });
  }

  /* ---------------------------------------------------------------- */
  /* فعال‌سازی — فقط با کلیک کاربر                                     */
  /* ---------------------------------------------------------------- */

  function enable() {
    var d = detect();

    if (!d.supported) {
      return Promise.reject({
        code: 'UNSUPPORTED',
        message: 'مرورگر تو از اعلان Push پشتیبانی نمی‌کند.'
      });
    }
    if (d.iosNeedsInstall) {
      return Promise.reject({
        code: 'IOS_INSTALL',
        message: 'در آیفون اول جوما را به صفحهٔ اصلی اضافه کن، بعد اعلان را روشن کن.'
      });
    }

    // ۱) مجوز — در پاسخ به کلیک، همان لحظه
    return Notification.requestPermission().then(function (perm) {
      state.permission = perm;

      if (perm !== 'granted') {
        return Promise.reject({
          code: perm === 'denied' ? 'PERMISSION_DENIED' : 'PERMISSION_DISMISSED',
          message: perm === 'denied'
            ? 'مجوز اعلان رد شده. از تنظیمات مرورگر می‌توانی روشنش کنی.'
            : 'بدون اجازهٔ مرورگر، اعلان بیرونی فرستاده نمی‌شود.'
        });
      }

      // ۲) Service Worker
      return registerSW();
    }).then(function (reg) {
      if (!reg) {
        return Promise.reject({ code: 'NO_SW', message: 'ثبت Service Worker ناموفق بود.' });
      }

      // ۳) کلید عمومی VAPID از سرور
      return api('vapid').then(function (r) {
        if (!r.ok || !r.publicKey) {
          return Promise.reject({
            code: 'NO_VAPID',
            message: 'کلید اعلان روی سرور تنظیم نشده است.'
          });
        }
        var appServerKey = b64uToBytes(r.publicKey);

        // ۴) اشتراک مرورگر
        return navigator.serviceWorker.ready.then(function (ready) {
          return ready.pushManager.getSubscription().then(function (existing) {
            /*
             * ⚠️ باگ واقعی که مالک گرفت («یک مرحله به عقب برگشتیم»).
             *
             * پیش از این، اگر گوشی از قبل یک اشتراک داشت، همان را برمی‌گرداند
             * و **دوباره در سرور ثبت نمی‌کرد** — حتی اگر سرور آن اشتراک را
             * لغو کرده بود. نتیجه: کاربر «فعال‌کردن اعلان» می‌زد، پیام موفقیت
             * می‌دید، ولی سرور هیچ اشتراک فعالی نداشت و هیچ اعلانی نمی‌آمد.
             *
             * حالا: اشتراک موجود از نظر کلید VAPID بررسی می‌شود؛ اگر کلید
             * عوض شده باشد یا کلید نداشته باشد، دور ریخته و تازه ساخته
             * می‌شود. در هر حال، در پایان **دوباره در سرور ثبت** می‌شود.
             */
            if (!existing) {
              return ready.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: appServerKey
              });
            }

            // کلید فعلی اشتراک با کلید سرور می‌خواند؟
            var sameKey = false;
            try {
              var cur = existing.options && existing.options.applicationServerKey;
              if (cur) {
                var a = new Uint8Array(cur);
                var b = new Uint8Array(appServerKey);
                if (a.length === b.length) {
                  sameKey = true;
                  for (var i = 0; i < a.length; i++) {
                    if (a[i] !== b[i]) { sameKey = false; break; }
                  }
                }
              }
            } catch (e) { sameKey = false; }

            if (sameKey) return existing;

            // کلید متفاوت ⇒ اشتراک کهنه دور ریخته می‌شود
            return existing.unsubscribe().then(function () {
              return ready.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: appServerKey
              });
            }).catch(function () {
              return ready.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: appServerKey
              });
            });
          });
        });
      });
    }).then(function (sub) {
      var s = sub.toJSON();

      // ۵) ذخیره روی سرور
      return api('subscribe', {
        endpoint: s.endpoint,
        keys: s.keys
      }).then(function (r) {
        if (!r.ok) {
          return Promise.reject({
            code: r.error || 'STORE_FAILED',
            message: 'ثبت اشتراک روی سرور ناموفق بود.'
          });
        }
        state.subscribed = true;
        return { ok: true, devices: r.devices || 1, linked: true };
      });
    });
  }

  /* ---------------------------------------------------------------- */
  /* خاموش‌کردن                                                        */
  /* ---------------------------------------------------------------- */

  function disable(all) {
    return navigator.serviceWorker.ready.then(function (ready) {
      return ready.pushManager.getSubscription();
    }).then(function (sub) {
      var endpoint = sub ? sub.endpoint : '';
      var action = all ? 'unsubscribe_all' : 'unsubscribe';

      return api(action, { endpoint: endpoint }).then(function (r) {
        if (sub && sub.unsubscribe) return sub.unsubscribe().then(function () { return r; });
        return r;
      });
    }).then(function (r) {
      state.subscribed = false;
      return { ok: true, devices: (r && r.devices) || 0 };
    });
  }

  /* ---------------------------------------------------------------- */
  /* وضعیت فعلی — بدون درخواست مجوز                                    */
  /* ---------------------------------------------------------------- */

  function getState() {
    var d = detect();

    if (!d.supported) {
      return Promise.resolve({ supported: false, permission: 'unsupported', subscribed: false });
    }

    return navigator.serviceWorker.ready.then(function (ready) {
      return ready.pushManager.getSubscription();
    }).then(function (sub) {
      return api('status').then(function (r) {
        var serverActive = (r && r.active) || 0;
        return {
          supported: true,
          permission: Notification.permission,
          /*
           * «روشن» یعنی هر دو طرف بله گفته باشند:
           *   · مرورگر اشتراک دارد
           *   · سرور هم آن را فعال می‌شناسد
           *
           * ⚠️ باگ واقعی: پیش از این فقط سمت مرورگر سنجیده می‌شد. اگر سرور
           * اشتراک را لغو کرده بود (مثلاً کاربر «خاموش‌کردن» زده بود، یا
           * ابزار توسعه‌دهنده اشتراک را پاک کرده بود)، صفحه می‌گفت
           * «روشن است» و دکمهٔ روشن‌کردن را پنهان می‌کرد — بن‌بست کامل.
           * کاربر هیچ راهی برای برگشت نداشت. دقیقاً همان «یک مرحله عقب».
           */
          subscribed: !!sub && serverActive > 0,
          // گوشی اشتراک دارد ولی سرور نه — حالت ناهمخوان
          hasLocalSub: !!sub,
          ready: (r && r.ready) || false,
          enabled: (r && r.enabled) || false,
          isIOS: d.isIOS,
          iosNeedsInstall: d.iosNeedsInstall
        };
      });
    }).catch(function () {
      return {
        supported: d.supported,
        permission: (window.Notification ? Notification.permission : 'default'),
        subscribed: false,
        isIOS: d.isIOS,
        iosNeedsInstall: d.iosNeedsInstall
      };
    });
  }

  /* ---------------------------------------------------------------- */
  /* بج روی آیکون اپ (Badging API)                                     */
  /* ---------------------------------------------------------------- */
  /*
   * چرا در صفحه هم لازم است؟
   *   Service Worker فقط وقتی بج را تازه می‌کند که اعلانی برسد یا پیامی
   *   بگیرد. وقتی کاربر اعلانی را «خواندم» می‌زند، صفحه باز است و باید
   *   خودش عدد را صفر کند — وگرنه عدد کهنه روی آیکون می‌ماند.
   *
   * محدودیت‌ها (از مستندات مرورگرها، نه حدس):
   *   · اندروید: عدد پشتیبانی نمی‌شود؛ خود اندروید نقطه می‌گذارد.
   *   · آیفون: بج کلّاً پشتیبانی نمی‌شود.
   *   · دسکتاپ کروم/اج: عدد کار می‌کند.
   * در هیچ حالتی خطا به کاربر نشان داده نمی‌شود.
   */
  function badgeSupported() {
    return !!(window.navigator && typeof navigator.setAppBadge === 'function');
  }

  function isAndroidUA() {
    return /Android/i.test(navigator.userAgent || '');
  }

  /**
   * گذاشتن عدد روی آیکون. n صفر ⇒ پاک‌کردن بج.
   */
  function setBadge(n) {
    n = parseInt(n, 10);
    if (isNaN(n) || n < 0) n = 0;
    if (isAndroidUA()) return;              // اندروید بج عددی ندارد
    try {
      if (n > 0) {
        if (badgeSupported()) {
          var p = navigator.setAppBadge(n);
          if (p && p.catch) p.catch(function () {});
        }
      } else if (navigator.clearAppBadge) {
        var q = navigator.clearAppBadge();
        if (q && q.catch) q.catch(function () {});
      }
    } catch (e) { /* بی‌صدا */ }
  }

  /**
   * خواندن عدد نخوانده از سرور و گذاشتنش روی آیکون.
   * هرگز خطا نمی‌دهد — صفحه نباید به‌خاطر بج بشکند.
   */
  function refreshBadge() {
    var url = API + (API.indexOf('?') === -1 ? '?' : '&') + 'action=badge';
    return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (j && j.ok) setBadge(j.unread);
        return j;
      })
      .catch(function () { return null; });
  }

  /* ---------------------------------------------------------------- */

  window.JomaPush = {
    detect: detect,
    enable: enable,
    disable: disable,
    getState: getState,
    registerSW: registerSW,
    setBadge: setBadge,
    refreshBadge: refreshBadge,
    badgeSupported: badgeSupported
  };

  // Service Worker را زود ثبت کن — لازم نیست کاربر کاری کند.
  // ثبت به‌تنهایی هیچ مجوزی نمی‌گیرد و هیچ اعلانی نشان نمی‌دهد.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', registerSW);
  } else {
    registerSW();
  }

})();
