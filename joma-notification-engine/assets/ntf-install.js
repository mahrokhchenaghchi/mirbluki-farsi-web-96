/**
 * JOMA — تجربهٔ نصب از داخل خود سایت
 * =========================================================================
 * محل فایل:  <joma>/ntf-install.js
 *
 * چرا یک فایل جدا و نه کد داخل صفحه؟
 *   ۱) صفحهٔ اصلی جوما (pages/home.php) در دسترسی من نیست. اگر کد را داخل
 *      صفحه می‌نوشتم، باید فایل جوما را عوض می‌کردم — و همان کاری است که
 *      مالک پروژه صریحاً ممنوع کرده.
 *      راه‌حل: خودِ موتور یک بلوک کوچک در انتهای layout.php می‌گذارد که این
 *      فایل را صدا می‌زند. هیچ صفحه‌ای بازنویسی نمی‌شود.
 *   ۲) منطق `beforeinstallprompt` باید دقیقاً یک بار ثبت شود. رویداد فقط
 *      «یک بار» قابل استفاده است؛ اگر دو کامپوننت جدا آن را بگیرند، دکمهٔ
 *      دومی بی‌اثر می‌شود.
 *
 * قواعد سخت (از درخواست مالک):
 *   · نصب هرگز بدون کلیک کاربر آغاز نمی‌شود.
 *   · هیچ پنجرهٔ نصب جعلی ساخته نمی‌شود. فقط prompt() رسمی مرورگر.
 *   · اگر مرورگر دکمهٔ نصب نداد، راهنمای دستی نشان داده می‌شود — نه ادعا.
 *   · در آیفون هیچ ادعای نصب خودکار نمی‌شود؛ فقط راهنمای Share → Add.
 *   · کارت پیشنهاد مزاحم نیست: یک بار بسته شود، ۳۰ روز نمی‌آید.
 */

(function () {
  'use strict';

  /* ================================================================ */
  /* ابزار                                                             */
  /* ================================================================ */

  function cfg() { return window.JOMA_NTF_INSTALL || {}; }
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }

  /**
   * آیا همین حالا داخل «حالت نصب‌شده» هستیم؟
   *
   * سه راه استاندارد، به ترتیب اعتماد:
   *   ۱) display-mode: standalone  (اندروید، دسکتاپ، کروم)
   *   ۲) display-mode: minimal-ui  (پنجرهٔ کوچک نصب‌شده)
   *   ۳) navigator.standalone      (آیفون — راه قدیمی ولی هنوز تنها راه)
   */
  function isStandalone() {
    try {
      if (window.matchMedia) {
        if (window.matchMedia('(display-mode: standalone)').matches) return true;
        if (window.matchMedia('(display-mode: minimal-ui)').matches) return true;
        if (window.matchMedia('(display-mode: fullscreen)').matches) return true;
      }
      if (window.navigator.standalone === true) return true;
    } catch (e) {}
    return false;
  }

  function env() {
    var ua = navigator.userAgent || '';
    var isIOS = /iPad|iPhone|iPod/.test(ua)
             || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var isAndroid = /Android/i.test(ua);
    // در آیفون فقط Safari نصب روی صفحهٔ اصلی را می‌دهد
    var isSafari = /Safari/.test(ua) && !/Chrome|CriOS|Edg|OPR|Firefox|FxiOS|GSA/.test(ua);
    return { isIOS: isIOS, isAndroid: isAndroid, isSafari: isSafari };
  }

  /* ================================================================ */
  /* وضعیت مشترک — یک نمونه برای کل صفحه                                */
  /* ================================================================ */

  var S = {
    deferred: null,   // رویداد beforeinstallprompt نگه‌داشته‌شده
    installed: false, // با appinstalled یا display-mode
    listeners: []
  };

  function state() {
    var e = env();
    return {
      standalone: isStandalone(),
      installed: S.installed || isStandalone(),
      canPrompt: !!S.deferred,
      isIOS: e.isIOS,
      isAndroid: e.isAndroid,
      isSafari: e.isSafari
    };
  }

  function notify() {
    var st = state();
    for (var i = 0; i < S.listeners.length; i++) {
      try { S.listeners[i](st); } catch (e) {}
    }
  }

  function onChange(fn) {
    S.listeners.push(fn);
    try { fn(state()); } catch (e) {}
  }

  /* ================================================================ */
  /* رویدادهای مرورگر                                                   */
  /* ================================================================ */

  window.addEventListener('beforeinstallprompt', function (e) {
    // نوار خودکار مرورگر را می‌گیریم تا جای خودمان را داشته باشیم.
    // ⚠️ این کار نصب را «خودکار» نمی‌کند — فقط پیام مرورگر را نگه می‌دارد
    //    تا با کلیک کاربر باز شود.
    e.preventDefault();
    S.deferred = e;
    notify();
  });

  window.addEventListener('appinstalled', function () {
    S.installed = true;
    S.deferred = null;
    try { localStorage.setItem('joma_pwa_installed', '1'); } catch (e) {}
    notify();
  });

  if (isStandalone()) {
    S.installed = true;
    try { localStorage.setItem('joma_pwa_installed', '1'); } catch (e) {}
  }

  // اگر مرورگر بعد از نصب، حالت نمایش را عوض کند (بدون نوسازی)
  try {
    var mq = window.matchMedia('(display-mode: standalone)');
    var onMq = function (ev) { if (ev.matches) { S.installed = true; notify(); } };
    if (mq.addEventListener) mq.addEventListener('change', onMq);
    else if (mq.addListener) mq.addListener(onMq);
  } catch (e) {}

  /* ================================================================ */
  /* اجرای نصب                                                          */
  /* ================================================================ */

  /**
   * باز کردن پنجرهٔ رسمی نصب مرورگر.
   *
   * @return Promise<{ok:bool, reason:string}>
   *   reason: 'accepted' | 'dismissed' | 'no-prompt' | 'ios'
   */
  function promptInstall() {
    var e = env();

    // آیفون: پنجرهٔ نصب خودکار وجود ندارد. صادق باش، راهنما بده.
    if (e.isIOS) {
      return Promise.resolve({ ok: false, reason: 'ios' });
    }

    if (!S.deferred) {
      return Promise.resolve({ ok: false, reason: 'no-prompt' });
    }

    var d = S.deferred;
    // ⚠️ رویداد فقط یک بار قابل استفاده است. اگر دوباره prompt بزنیم،
    //    مرورگر خطا می‌دهد و دکمه برای همیشه می‌شکند.
    S.deferred = null;

    try {
      d.prompt();
    } catch (err) {
      notify();
      return Promise.resolve({ ok: false, reason: 'no-prompt' });
    }

    return d.userChoice.then(function (choice) {
      var accepted = !!(choice && choice.outcome === 'accepted');
      if (accepted) {
        S.installed = true;
        try { localStorage.setItem('joma_pwa_installed', '1'); } catch (e2) {}
      }
      notify();
      return { ok: accepted, reason: accepted ? 'accepted' : 'dismissed' };
    }).catch(function () {
      notify();
      return { ok: false, reason: 'no-prompt' };
    });
  }

  /* ================================================================ */
  /* راهنمای دستی — وقتی پنجرهٔ نصب مرورگر در دسترس نیست                 */
  /* ================================================================ */

  function openSheet() {
    var e = env();

    var existing = document.getElementById('joma-pwa-sheet');
    if (existing && existing.parentNode) existing.parentNode.removeChild(existing);

    var head, steps;

    if (e.isIOS) {
      head = 'نصب روی آیفون';
      steps =
        '<ol class="jp-steps">' +
          '<li>این صفحه را در <b>Safari</b> باز کنید — کروم در آیفون این کار را انجام نمی‌دهد.</li>' +
          '<li>دکمهٔ <b>Share</b> را بزنید: مربع با فلش رو به بالا، وسط نوار پایین.</li>' +
          '<li>در فهرست به پایین بروید و <b>Add to Home Screen</b> را بزنید.</li>' +
          '<li>بالا سمت راست، <b>Add</b> را بزنید.</li>' +
          '<li>جوما را از <b>آیکون صفحهٔ اصلی</b> باز کنید — نه از Safari.</li>' +
        '</ol>' +
        '<p class="jp-note">در آیفون، اعلان بیرونی فقط وقتی کار می‌کند که جوما را از آیکون ' +
        'صفحهٔ اصلی باز کرده باشید. این محدودیت خود اپل است و از سمت سایت قابل تغییر نیست.</p>';
    } else if (e.isAndroid) {
      head = 'نصب روی اندروید';
      steps =
        '<ol class="jp-steps">' +
          '<li>در کروم، منوی سه‌نقطه (⋮) بالا سمت راست را بزنید.</li>' +
          '<li><b>Add to Home screen</b> یا <b>Install app</b> را انتخاب کنید.</li>' +
          '<li><b>Install</b> را تأیید کنید.</li>' +
        '</ol>' +
        '<p class="jp-note">اگر این گزینه را نمی‌بینید: مطمئن شوید جوما را در <b>کروم</b> باز ' +
        'کرده‌اید (نه مرورگر دیگری) و چند ثانیه صبر کنید.</p>';
    } else {
      head = 'نصب روی کامپیوتر';
      steps =
        '<ol class="jp-steps">' +
          '<li>در نوار آدرس، سمت راست، آیکون <b>نصب</b> را بزنید (⊕ یا نمایشگر با فلش).</li>' +
          '<li>یا از منوی مرورگر، گزینهٔ <b>Install</b> را انتخاب کنید.</li>' +
          '<li>روی <b>Install</b> تأیید کنید.</li>' +
        '</ol>' +
        '<p class="jp-note">این دکمه در کروم و اج کار می‌کند. در فایرفاکس و سافاری دسکتاپ، ' +
        'نصب از منوی مرورگر انجام می‌شود.</p>';
    }

    var wrap = document.createElement('div');
    wrap.id = 'joma-pwa-sheet';
    wrap.className = 'jp-wrap';
    wrap.innerHTML =
      '<div class="jp-back" id="joma-pwa-sheet-back"></div>' +
      '<div class="jp-sheet" role="dialog" aria-modal="true" aria-label="' + head + '">' +
        '<div class="jp-head"><b>' + head + '</b>' +
          '<button type="button" class="jp-close" id="joma-pwa-sheet-x" aria-label="بستن">✕</button>' +
        '</div>' +
        steps +
      '</div>';

    document.body.appendChild(wrap);

    function close() {
      if (wrap.parentNode) wrap.parentNode.removeChild(wrap);
      document.removeEventListener('keydown', esc);
    }
    function esc(ev) { if (ev.key === 'Escape') close(); }

    var back = document.getElementById('joma-pwa-sheet-back');
    var x = document.getElementById('joma-pwa-sheet-x');
    if (back) back.addEventListener('click', close);
    if (x) x.addEventListener('click', close);
    document.addEventListener('keydown', esc);

    // فوکوس برای دسترس‌پذیری
    if (x && x.focus) x.focus();
  }

  /* ================================================================ */
  /* کارت پیشنهاد نصب — درون صفحهٔ اصلی، نه شناور                      */
  /* ================================================================ */

  var DISMISS_KEY = 'joma_pwa_promo_dismissed';
  var DISMISS_DAYS = 30;

  function promoDismissed() {
    try {
      var v = localStorage.getItem(DISMISS_KEY);
      if (!v) return false;
      var t = parseInt(v, 10);
      if (!t) return true;                       // مقدار نامعتبر = بسته
      return (Date.now() - t) < (DISMISS_DAYS * 86400000);
    } catch (e) {
      return false;                              // حالت خصوصی: نشان بده
    }
  }

  /**
   * کارت را می‌سازد و **داخل** صفحهٔ اصلی می‌گذارد.
   *
   * چرا با جاوااسکریپت و نه با کد PHP:
   *   صفحهٔ اصلی جوما (pages/home.php) در دسترسی من نیست و ویرایشش یعنی
   *   جای‌گزینی یک فایل جوما — که ممنوع است. این‌جا فقط چند گره به DOM
   *   اضافه می‌شود؛ هیچ فایل جوما عوض نمی‌شود.
   *
   * محل نشستن:
   *   داخل `.land` — پوستهٔ صفحهٔ اصلی؛ برای مهمان و کاربر واردشده
   *   یکسان است. دقیقاً **بعد از نوار بالای صفحه** و پیش از قهرمان
   *   می‌نشیند: دیده می‌شود، ولی تیتر اصلی و دکمهٔ «شروع رایگان» را
   *   کنار نمی‌زند.
   *
   *   اگر `.lnav` نبود، اولین فرزند `.land`؛ اگر `.land` نبود، داخل
   *   `main`؛ و اگر آن هم نبود، به body (آن‌وقت ناچار شناور می‌شود).
   *   یعنی هرگز گم نمی‌شود و هیچ‌وقت روی محتوا نمی‌افتد.
   */
  function buildPromo() {
    if (document.getElementById('joma-pwa-promo')) return;
    if (isStandalone() || S.installed) return;
    if (promoDismissed()) return;
    if (cfg().promo !== true) return;            // فقط صفحهٔ اصلی

    var c = cfg();
    var title  = c.promoTitle  || 'برای دسترسی سریع‌تر، جوما را روی صفحهٔ اصلی دستگاه خود نصب کنید.';
    var btnTxt = c.promoButton || 'نصب جوما';
    var later  = c.promoLater  || 'بعداً';

    var box = document.createElement('div');
    box.id = 'joma-pwa-promo';
    box.className = 'jp-card';
    box.setAttribute('role', 'region');
    box.setAttribute('aria-label', 'نصب جوما روی صفحهٔ اصلی');

    box.innerHTML =
      '<span class="jp-ico" aria-hidden="true">' +
        '<svg viewBox="0 0 24 24" width="23" height="23" fill="none" stroke="currentColor" ' +
        'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' +
          '<rect x="6" y="2" width="12" height="20" rx="2.5"/><path d="M10.5 18.5h3"/>' +
          '<path d="M12 8v5"/><path d="m9.8 10.8 2.2 2.2 2.2-2.2"/>' +
        '</svg>' +
      '</span>' +
      '<span class="jp-txt">' +
        '<b>نصب جوما روی صفحهٔ اصلی</b>' +
        title +
      '</span>' +
      '<span class="jp-acts">' +
        '<button type="button" class="jp-btn" id="joma-pwa-promo-go">' + btnTxt + '</button>' +
        '<button type="button" class="jp-x" id="joma-pwa-promo-x" aria-label="بستن">' + later + '</button>' +
      '</span>' +
      '<span class="joma-install-msg"></span>';

    // ---- محل نشستن ----
    var host = document.querySelector('.land') || document.querySelector('main');
    if (!host) {
      box.classList.add('jp-card-fixed');       // هیچ پوسته‌ای نبود
      document.body.appendChild(box);
    } else {
      var lnav = host.querySelector('.lnav');
      if (lnav && lnav.parentNode === host && lnav.nextSibling) {
        host.insertBefore(box, lnav.nextSibling);   // بعد از نوار بالای صفحه
      } else if (lnav && lnav.parentNode === host) {
        host.appendChild(box);
      } else {
        host.insertBefore(box, host.firstChild);
      }
    }

    var go = document.getElementById('joma-pwa-promo-go');
    if (go) {
      go.addEventListener('click', function () {
        if (go.disabled) return;
        go.disabled = true;
        promptInstall().then(function (r) {
          go.disabled = false;
          if (r.ok) {
            setMsg(go, 'جوما نصب شد. آیکونش را روی صفحهٔ اصلی دستگاه ببینید.', 'ok');
          } else if (r.reason === 'ios' || r.reason === 'no-prompt') {
            openSheet();
          } else if (r.reason === 'dismissed') {
            setMsg(go, 'نصب لغو شد. هر وقت خواستید دوباره بزنید.', '');
          }
        });
      });
    }

    var x = document.getElementById('joma-pwa-promo-x');
    if (x) x.addEventListener('click', function () { dismissPromo(); });
  }

  function dismissPromo() {
    try { localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch (e) {}
    removePromo();
  }

  function removePromo() {
    var el = document.getElementById('joma-pwa-promo');
    if (el && el.parentNode) el.parentNode.removeChild(el);
  }

  function applyDismissal() {
    if (promoDismissed() || S.installed) removePromo();
  }

  /* ================================================================ */
  /* اتصال به عناصر صفحه                                                */
  /* ================================================================ */

  function setMsg(btn, text, kind) {
    var sel = btn.getAttribute('data-joma-install-msg');
    var el = sel ? document.querySelector(sel) : null;
    if (!el && btn.parentNode) el = btn.parentNode.querySelector('.joma-install-msg');
    if (!el) return;
    el.textContent = text || '';
    el.className = 'joma-install-msg' + (kind === 'ok' ? ' is-ok' : '');
  }

  function bind() {
    /* --- دکمه‌های نصب --- */
    $$('[data-joma-install]').forEach(function (btn) {
      if (btn.getAttribute('data-joma-install-bound')) return;
      btn.setAttribute('data-joma-install-bound', '1');

      btn.addEventListener('click', function (ev) {
        ev.preventDefault();
        if (btn.disabled) return;

        // در آیفون مستقیم راهنما — نه پیام خطا
        if (env().isIOS) { openSheet(); return; }

        btn.disabled = true;
        promptInstall().then(function (r) {
          btn.disabled = false;
          if (r.ok) {
            setMsg(btn, 'جوما نصب شد. آیکونش را روی صفحهٔ اصلی دستگاه ببینید.', 'ok');
          } else if (r.reason === 'no-prompt') {
            setMsg(btn, 'مرورگرتان پنجرهٔ نصب نداد؛ راهنمای دستی باز شد.', '');
            openSheet();
          } else if (r.reason === 'dismissed') {
            setMsg(btn, 'نصب لغو شد. هر وقت خواستید دوباره بزنید.', '');
          }
        });
      });
    });

    /* --- بستن کارت --- */
    $$('[data-joma-install-dismiss]').forEach(function (x) {
      if (x.getAttribute('data-joma-install-bound')) return;
      x.setAttribute('data-joma-install-bound', '1');
      x.addEventListener('click', function (ev) {
        ev.preventDefault();
        dismissPromo();
      });
    });

    applyDismissal();
  }

  /* ================================================================ */
  /* نمایش/پنهان بر اساس وضعیت نصب                                      */
  /* ================================================================ */

  function applyState(st) {
    $$('[data-joma-install-when]').forEach(function (el) {
      var want = (el.getAttribute('data-joma-install-when') === 'installed');
      el.style.display = (want === st.installed) ? '' : 'none';
    });

    // اگر نصب شد، کارت پیشنهاد دیگر معنا ندارد
    if (st.installed) removePromo();

    // اگر مرورگر پنجرهٔ نصب نداد، برچسب دکمه صادق باشد
    $$('[data-joma-install]').forEach(function (b) {
      var alt = b.getAttribute('data-joma-install-manual-label');
      var orig = b.getAttribute('data-joma-install-label');
      if (!alt) return;
      if (orig === null) {
        b.setAttribute('data-joma-install-label', b.textContent);
      }
      var label = b.getAttribute('data-joma-install-label');
      if (!st.canPrompt && !st.isIOS) b.textContent = alt;
      else b.textContent = label;
    });
  }

  /* ================================================================ */
  /* شروع                                                              */
  /* ================================================================ */

  function boot() {
    bind();
    buildPromo();
    onChange(applyState);
    // رویدادهای مرورگر ممکن است بعد از DOM بیایند — یک بار دیگر هم رنگ بزنیم
    setTimeout(function () { applyState(state()); }, 1500);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }

  /* ================================================================ */
  /* API عمومی                                                         */
  /* ================================================================ */

  window.JomaInstall = {
    state: state,
    prompt: promptInstall,
    sheet: openSheet,
    isStandalone: isStandalone,
    onChange: onChange
  };

})();
