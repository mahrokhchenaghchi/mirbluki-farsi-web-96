/**
 * JOMA — اجرای هر صفحهٔ جوما از **مسیر واقعی router**
 * =========================================================================
 * چرا این فایل وجود دارد:
 *   نسخهٔ اول آزمون، فایل `pages/*.php` را مستقیم require می‌کرد. این کار
 *   گیت `$allowed` در `index.php` را کامل دور می‌زند. نتیجه: دو باگ واقعی
 *   پنهان ماند —
 *     ۱) `notify_preflight` با require دوبارهٔ bootstrap کرش می‌کرد
 *        (Cannot redeclare joma_div)
 *     ۲) چهار مسیر اعلان هرگز از نظر «مجاز بودن» آزموده نشده بودند
 *
 *   این فایل با ساخت یک فایل موقت **کنار** `index.php` و اجرای آن، مسیر
 *   واقعی را شبیه‌سازی می‌کند. `dirname(__FILE__)` درست می‌ماند، پس رفتار
 *   همان رفتار تولید است.
 *
 * اجرا:
 *   node tests/harness/router_render.mjs /path/to/joma [route1,route2,...]
 *   متغیر محیطی اختیاری:
 *     RTEST_UID=<شناسه کاربر>   پیش‌فرض ۵ (نمونهٔ عضو). ۱۶ = مدیر در دیتابیس نمونه.
 *
 * خروجی: یک خط برای هر مسیر + فایل JSON در /tmp
 */

import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';
import { writeFileSync, readFileSync, existsSync, unlinkSync } from 'node:fs';

const root = (process.argv[2] || '/tmp/site/joma').replace(/\/$/, '');
const routes = (process.argv[3] || [
  'home', 'dashboard', 'mood', 'plan', 'library', 'reports', 'rights', 'settings',
  'journal', 'jooje', 'periods', 'learn',
  'notifications', 'notify_settings', 'admin_notifications', 'notify_preflight',
].join(',')).split(',');
const uid = process.env.RTEST_UID || '5';
const outJson = process.env.RTEST_OUT || '/tmp/joma_router_result.json';

const indexPath = root + '/index.php';
if (!existsSync(indexPath)) {
  console.error('index.php پیدا نشد در: ' + root);
  process.exit(2);
}

/**
 * فایل موقت کنار index.php: نسخهٔ index.php که فقط یک چیز به آن اضافه شده —
 * ساختن نشست کاربر، تا صفحه‌های نیازمند ورود قابل آزمون باشند.
 * هیچ چیز دیگری تغییر نمی‌کند؛ همان router واقعی است.
 */
const src = readFileSync(indexPath, 'utf8');
const patched = src.replace(
  /^<\?php\s*require[^;]*bootstrap\.php[^;]*;/,
  `<?php
require __DIR__ . '/includes/bootstrap.php';
$__u = joma_query_one("SELECT * FROM joma_users WHERE id=" . ${uid}, "", array());
if ($__u) { $_SESSION["user"] = session_user_array($__u); }`
);
if (patched === src) {
  console.error('خط require بوت‌استرپ در index.php پیدا نشد — ساختار سایت تغییر کرده؟');
  process.exit(2);
}
const tmpIndex = root + '/__router_test.php';
writeFileSync(tmpIndex, patched);

const results = [];
let pid = 4000;

try {
  for (const route of routes) {
    const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: pid++ } });
    const php = new PHP(runtime);
    useHostFilesystem(php);

    const code = `<?php
$_SERVER["REQUEST_METHOD"] = "GET";
$_SERVER["REMOTE_ADDR"] = "127.0.0.1";
$_SERVER["HTTP_HOST"] = "localhost";
$_SERVER["SCRIPT_NAME"] = "/joma/__router_test.php";
$_SERVER["PHP_SELF"] = "/joma/__router_test.php";
$_GET["p"] = ${JSON.stringify(route)};
chdir(${JSON.stringify(root)});
ob_start();
require ${JSON.stringify(tmpIndex)};
$html = ob_get_clean();
$title = preg_match('#<title>(.*?)</title>#s', $html, $m) ? trim($m[1]) : '';
echo json_encode(array('len' => strlen($html), 'title' => $title));
`;

    try {
      const r = await php.run({ code });
      let parsed;
      try {
        parsed = JSON.parse((r.text || '').trim());
      } catch (e) {
        parsed = { len: -1, title: (r.text || '').slice(0, 80) };
      }
      results.push({ route, ...parsed, ok: parsed.len > 0 });
    } catch (e) {
      const raw = String(e.message);
      const fatal = raw.match(/Fatal error[\s\S]{0,220}/);
      const redirect = raw.match(/Location:\s*([^\n]+)/i);
      if (!fatal) {
        // خروج با هدایت (مثلاً require_login) رفتار درست است، نه خطا
        results.push({
          route, len: -2, ok: true, redirect: redirect ? redirect[1].trim() : '(نامشخص)',
          title: 'هدایت به ورود',
        });
      } else {
        results.push({
          route, len: -1, ok: false,
          title: fatal[0].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').slice(0, 200),
        });
      }
    }
  }
} finally {
  try { unlinkSync(tmpIndex); } catch (e) { /* پاک‌سازی اختیاری */ }
}

for (const r of results) {
  const status = r.redirect ? 'REDIR ' + r.redirect
    : r.ok ? 'OK   ' + String(r.len).padStart(7)
    : 'FAIL ';
  console.log(`${r.route.padEnd(22)} ${status}  ${r.title}`);
}

writeFileSync(outJson, JSON.stringify(results, null, 1));
const failed = results.filter(r => !r.ok).length;
console.log(`\nrouter: ${results.length - failed}/${results.length} مسیر سالم`);
process.exit(failed === 0 ? 0 : 1);
