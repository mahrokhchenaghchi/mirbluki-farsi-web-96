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
  var SW_VERSION = '2';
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

    return navigator.serviceWorker.register(swUrl, { scope: CFG.scope || './' })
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
            if (existing) return existing;
            return ready.pushManager.subscribe({
              userVisibleOnly: true,
              applicationServerKey: appServerKey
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
        return { ok: true, devices: r.devices || 1 };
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
        return {
          supported: true,
          permission: Notification.permission,
          subscribed: !!sub,
          serverActive: (r && r.active) || 0,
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

  window.JomaPush = {
    detect: detect,
    enable: enable,
    disable: disable,
    getState: getState,
    registerSW: registerSW
  };

  // Service Worker را زود ثبت کن — لازم نیست کاربر کاری کند.
  // ثبت به‌تنهایی هیچ مجوزی نمی‌گیرد و هیچ اعلانی نشان نمی‌دهد.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', registerSW);
  } else {
    registerSW();
  }

})();
