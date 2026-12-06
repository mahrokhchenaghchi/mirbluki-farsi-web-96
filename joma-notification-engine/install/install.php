<?php
/**
 * JOMA — نصب‌کنندهٔ موتور اعلان (خط فرمان)
 * =========================================================================
 * این فایل فقط پوستهٔ خط فرمان است. منطق نصب در `lib_install.php` است و
 * صفحهٔ مرورگر (`setup.php`) هم از همان استفاده می‌کند. بنابراین نتیجهٔ
 * هر دو دقیقاً یکی است.
 *
 * طرز استفاده (از داخل پوشهٔ جوما):
 *     php joma-notification-engine/install/install.php            نصب
 *     php joma-notification-engine/install/install.php --check    فقط بررسی
 *     php joma-notification-engine/install/install.php --undo     بازگشت
 *
 * اگر SSH ندارید، از صفحهٔ مرورگر استفاده کنید:
 *     https://دامنه‌ی-شما/joma/joma-notification-engine/setup.php
 */

require_once dirname(__FILE__) . '/lib_install.php';

// ---------------------------------------------------------------------------
// مسیرها و حالت
// ---------------------------------------------------------------------------
$rootOverride = null;
$mode = 'install';

$args = isset($argv) && is_array($argv) ? $argv : array();
foreach ($args as $a) {
    if ($a === '--undo')  $mode = 'undo';
    if ($a === '--check') $mode = 'check';
    if ($a === '--help')  $mode = 'help';
    if (strpos($a, '--root=') === 0) $rootOverride = substr($a, 7);
}

$p = ntf_paths($rootOverride);

function say($m)  { echo $m . "\n"; }
function head($n, $t) { echo "\n" . str_repeat('=', 66) . "\n" . $n . ') ' . $t . "\n" . str_repeat('=', 66) . "\n"; }
function dump_rows($rows) {
    $mark = array('ok' => '[OK]   ', 'skip' => '[قبلاً] ', 'warn' => '[هشدار] ', 'bad' => '[خطا]  ', 'info' => '[i]    ');
    foreach ($rows as $r) {
        echo '  ' . (isset($mark[$r['kind']]) ? $mark[$r['kind']] : '       ') . $r['text'] . "\n";
    }
}

if ($mode === 'help') {
    say('');
    say('  استفاده:');
    say('    php install.php           نصب');
    say('    php install.php --check   فقط بررسی');
    say('    php install.php --undo    بازگشت به حالت قبل');
    say('');
    say('  بدون SSH؟ از مرورگر استفاده کنید:');
    say('    .../joma/joma-notification-engine/setup.php');
    say('');
    exit(0);
}

say('');
say('  نصب موتور اعلان جوما — فاز ۱');
say('  پوشهٔ جوما: ' . $p['root']);
say('  حالت: ' . ($mode === 'undo' ? 'بازگشت' : ($mode === 'check' ? 'فقط بررسی' : 'نصب')));
say('');

// ---------------------------------------------------------------------------
// بازگشت
// ---------------------------------------------------------------------------
if ($mode === 'undo') {
    head(1, 'بازگشت به وضعیت قبل از نصب');
    $restored = ntf_install_undo($rootOverride);
    if (!$restored) {
        say('  پشتیبانی پیدا نشد — یعنی این نصب‌کننده قبلاً چیزی تغییر نداده است.');
        say('');
        say('  اگر مطمئن نیستید، پوشهٔ joma-notification-engine را rename کنید');
        say('  به joma-notification-engine-OFF.');
        exit(0);
    }
    foreach ($restored as $r) say('  [OK]   برگردانده شد: ' . $r);
    say('');
    say('  ' . count($restored) . ' فایل به وضعیت قبل برگشت.');
    say('  حالا پوشهٔ joma-notification-engine را rename کنید به -OFF');
    say('  تا منو و آدرس‌ها هم کامل به حالت قبل برگردند.');
    exit(0);
}

// ---------------------------------------------------------------------------
// بررسی محیط — در هر حالت، اول این
// ---------------------------------------------------------------------------
head(0, 'بررسی این‌که همه‌چیز سر جایش است');
$env = ntf_check_environment($rootOverride);
dump_rows($env);

if (ntf_count_bad($env) > 0) {
    say('');
    say('  نصب متوقف شد. هیچ فایلی تغییر نکرد.');
    say('  موردهای بالا را درست کنید و دوباره اجرا کنید.');
    exit(3);
}

// ---------------------------------------------------------------------------
// بررسی یا نصب
// ---------------------------------------------------------------------------
if ($mode === 'check') {
    head(1, 'آنچه انجام می‌شد (هیچ چیزی تغییر نمی‌کند)');
    dump_rows(ntf_install_run($rootOverride, true));
    say('');
    say('  بررسی تمام شد. برای انجام واقعی، بدون --check اجرا کنید.');
    exit(0);
}

head(1, 'ویرایش فایل‌های جوما و کپی صفحه‌ها');
$rows = ntf_install_run($rootOverride);
dump_rows($rows);

head(2, 'بررسی نهایی: آیا فایل‌های تغییرکرده سالم‌اند؟');
$ver = ntf_install_verify($rootOverride);
dump_rows($ver['rows']);

if ($ver['reverted']) {
    say('');
    say('  ┌──────────────────────────────────────────────────────────┐');
    say('  │  یک فایل خراب شد. همه‌چیز خودکار برگشت.                   │');
    say('  └──────────────────────────────────────────────────────────┘');
    say('  جوما باید مثل قبل کار کند. لطفاً همین خروجی را بفرستید.');
    exit(4);
}

if (ntf_count_bad($ver['rows']) > 0) {
    say('');
    say('  بررسی نهایی مشکل داشت. خروجی بالا را بفرستید.');
    exit(5);
}

head(3, 'تمام شد');
$st = ntf_install_status($rootOverride);
foreach ($rows as $r) {
    if ($r['kind'] === 'ok') say('  · ' . $r['text']);
}
say('');
say('  گام بعدی:');
say('    ۱) فایل database/notify-schema.sql را در phpMyAdmin اجرا کنید (مرحلهٔ ۴ راهنما)');
say('    ۲) یک‌بار جوما را در مرورگر باز کنید و ببینید صفحهٔ اصلی می‌آید');
say('    ۳) به index.php?p=notify_preflight بروید');
say('');
say('  برای بازگشت کامل:  php install.php --undo');
say('');
exit(0);
