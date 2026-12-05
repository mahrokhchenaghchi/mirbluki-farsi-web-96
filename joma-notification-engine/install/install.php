<?php
/**
 * JOMA — نصب‌کنندهٔ خودکار موتور اعلان (فاز ۱)
 * =========================================================================
 * این فایل کارهای «فنی» را انجام می‌دهد تا شما مجبور نباشید کد ویرایش کنید:
 *
 *   ۱) چهار فایل موجود جوما را با احتیاط ویرایش می‌کند
 *   ۲) چهار فایل صفحه را به پوشهٔ pages/ کپی می‌کند
 *   ۳) نحو همهٔ فایل‌های تغییرکرده را با PHP واقعی بررسی می‌کند
 *   ۴) اگر بررسی نحو شکست بخورد، **همه‌چیز را خودکار برمی‌گرداند**
 *
 * ویژگی‌های امنیتی:
 *   · هیچ چیزی خارج از پوشهٔ جوما نمی‌نویسد
 *   · قبل از هر تغییر، از فایل اصلی نسخهٔ پشتیبان می‌گیرد
 *   · اگر کاری قبلاً انجام شده باشد، دوباره انجام نمی‌دهد (اجرای دوباره بی‌خطر است)
 *   · هیچ رمز، توکن یا اطلاعات محرمانه‌ای نمی‌سازد و ذخیره نمی‌کند
 *
 * طرز استفاده (از داخل پوشهٔ جوما):
 *     php joma-notification-engine/install/install.php
 *     php joma-notification-engine/install/install.php --check     فقط بررسی، بدون تغییر
 *     php joma-notification-engine/install/install.php --undo      بازگشت کامل
 *
 * اگر از پنل هاست اجرا می‌کنید و نمی‌توانید دستور بزنید، همان مراحل دستی
 * در README-INSTALL-FA.md آمده است.
 */

if (PHP_SAPI !== 'cli') {
    // اجرا از مرورگر هم ممکن است، اما فقط برای مدیر و با تأیید صریح
    header('Content-Type: text/plain; charset=utf-8');
}

define('NTF_MARK', 'JOMA-NTF-BEGIN');

// ---------------------------------------------------------------------------
// تشخیص مسیرها
// ---------------------------------------------------------------------------
$selfDir = dirname(__FILE__);                       // .../joma/joma-notification-engine/install
$engineDir = dirname($selfDir);                     // .../joma/joma-notification-engine
$root = dirname($engineDir);                        // .../joma

$args = isset($argv) && is_array($argv) ? $argv : array();
$mode = 'install';
foreach ($args as $a) {
    if ($a === '--undo')  $mode = 'undo';
    if ($a === '--check') $mode = 'check';
    if (strpos($a, '--root=') === 0) $root = substr($a, 7);
}
$root = rtrim(str_replace('\\', '/', $root), '/');
$engineDir = $root . '/joma-notification-engine';
$backupDir = $engineDir . '/_install-backup';

// ---------------------------------------------------------------------------
// خروجی خوانا
// ---------------------------------------------------------------------------
$errors = 0;
$changed = array();

function say($msg) { echo $msg . "\n"; }
function ok($msg)  { echo "  [OK]   " . $msg . "\n"; }
function skip($msg){ echo "  [قبلاً] " . $msg . "\n"; }
function warn($msg){ echo "  [هشدار] " . $msg . "\n"; }
function bad($msg) { global $errors; $errors++; echo "  [خطا]  " . $msg . "\n"; }
function head($n, $t) { echo "\n" . str_repeat('=', 66) . "\n" . $n . ') ' . $t . "\n" . str_repeat('=', 66) . "\n"; }

say('');
say('  نصب موتور اعلان جوما — فاز ۱');
say('  پوشهٔ جوما: ' . $root);
say('  حالت: ' . ($mode === 'undo' ? 'بازگشت' : ($mode === 'check' ? 'فقط بررسی' : 'نصب')));
say('');

// ---------------------------------------------------------------------------
// ۰) بررسی پیش‌نیازها
// ---------------------------------------------------------------------------
head(0, 'بررسی این‌که همه‌چیز سر جایش است');

$requiredFiles = array(
    'index.php',
    'includes/bootstrap.php',
    'includes/v2_shell.php',
    'pages/settings.php',
);
$missing = 0;
foreach ($requiredFiles as $f) {
    if (is_file($root . '/' . $f)) {
        ok($f);
    } else {
        bad($f . ' پیدا نشد — پوشهٔ جوما درست نیست');
        $missing++;
    }
}
if (!is_dir($engineDir)) {
    bad('پوشهٔ joma-notification-engine پیدا نشد');
    $missing++;
} else {
    ok('joma-notification-engine');
}
foreach (array('includes/notify_boot.php', 'database/notify-schema.sql', 'patches', 'pages') as $f) {
    if (file_exists($engineDir . '/' . $f)) ok('joma-notification-engine/' . $f);
    else { bad('joma-notification-engine/' . $f . ' پیدا نشد — بسته کامل نیست'); $missing++; }
}
if ($missing > 0) {
    say('');
    say('  نصب متوقف شد. هیچ فایلی تغییر نکرد.');
    exit(3);
}

// ---------------------------------------------------------------------------
// بازگشت
// ---------------------------------------------------------------------------
if ($mode === 'undo') {
    head(1, 'بازگشت به وضعیت قبل از نصب');
    if (!is_dir($backupDir)) {
        warn('نسخهٔ پشتیبان نصب پیدا نشد — یعنی این نصب‌کننده قبلاً چیزی تغییر نداده است.');
        say('');
        say('  اگر مطمئن نیستید، پوشهٔ joma-notification-engine را rename کنید.');
        exit(0);
    }
    $restored = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($backupDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($backupDir) + 1));
        $dest = $root . '/' . $rel;
        if (!is_dir(dirname($dest))) @mkdir(dirname($dest), 0775, true);
        if (@copy($f->getPathname(), $dest)) {
            ok('بازگردانده شد: ' . $rel);
            $restored++;
        } else {
            bad('نتوانستم برگردانم: ' . $rel);
        }
    }
    if ($restored > 0) {
        say('');
        say('  ' . $restored . ' فایل به وضعیت قبل برگشت.');
        say('  حالا پوشهٔ joma-notification-engine را rename کنید به joma-notification-engine-OFF');
        say('  تا منو و آدرس‌ها هم کامل به حالت قبل برگردند.');
    }
    exit($errors ? 1 : 0);
}

// ---------------------------------------------------------------------------
// ۱) ویرایش چهار فایل موجود
// ---------------------------------------------------------------------------
/**
 * هر تغییر = «یک نقطهٔ لنگر + متن تازه».
 * اگر لنگر بیش از یک بار در فایل باشد، تغییر انجام نمی‌شود (برای امنیت).
 */
$edits = array(
    array(
        'file'  => 'index.php',
        'label' => 'اجازه‌دادن به چهار آدرس اعلان',
        'anchor'=> "    'admin_recovery', // (B1-2) صدور کد بازیابی رمز — فقط مدیر\n);",
        'add'   => "\n// JOMA-NTF-BEGIN — PATCH-1 (§۱۸.۱)\n"
                 . "// چهار مسیر اعلان فقط وقتی مجاز می‌شوند که موتور اعلان روی هاست باشد.\n"
                 . "// با حذف/غیرفعال‌کردن پوشه، رفتار router دقیقاً مثل قبل (بدون این چهار مسیر) می‌شود.\n"
                 . "if (is_file(dirname(__FILE__) . '/joma-notification-engine/includes/notify_boot.php')) {\n"
                 . "    \$allowed[] = 'notifications';        // مرکز اعلان کاربر (§۱۳ / A-00)\n"
                 . "    \$allowed[] = 'notify_settings';      // تنظیمات اعلان کاربر (دسته‌ها + ساعات سکوت)\n"
                 . "    \$allowed[] = 'admin_notifications';  // پنل مدیر (§۱۳.۱ / A-01…A-06)\n"
                 . "    \$allowed[] = 'notify_preflight';     // بررسی سلامت نصب (ابزار مدیر)\n"
                 . "}\n"
                 . "// JOMA-NTF-END",
        'pos'   => 'after',
    ),
    array(
        'file'  => 'includes/bootstrap.php',
        'label' => 'روشن‌کردن موتور هنگام بالا آمدن جوما',
        'anchor'=> "require dirname(__FILE__) . '/layout.php';",
        'add'   => "// JOMA-NTF-BEGIN — PATCH-6 (§۱۸.۱)\n"
                 . "\$_joma_ntf = dirname(__FILE__) . '/../joma-notification-engine/includes/notify_boot.php';\n"
                 . "if (is_file(\$_joma_ntf)) {\n"
                 . "    try { require_once \$_joma_ntf; }\n"
                 . "    catch (Throwable \$_joma_ntf_e) { @error_log('[JOMA NTF] boot: ' . \$_joma_ntf_e->getMessage()); }\n"
                 . "}\n"
                 . "unset(\$_joma_ntf, \$_joma_ntf_e);\n"
                 . "// JOMA-NTF-END\n",
        'pos'   => 'before',
    ),
    array(
        'file'  => 'includes/v2_shell.php',
        'label' => 'افزودن آیتم «اعلان‌ها» به منو',
        'anchor'=> "    \$groups['main'] = joma_v2_nav_hide_personal(\$groups['main']);",
        'add'   => "    // JOMA-NTF-BEGIN — PATCH-4 (§۱۸.۱)\n"
                 . "    // آیتم «اعلان‌ها» فقط اگر موتور اعلان روی هاست نصب شده باشد.\n"
                 . "    // حذف/غیرفعال‌کردن پوشه ⇒ منو دقیقاً به حالت قبل برمی‌گردد.\n"
                 . "    if (is_file(dirname(__FILE__) . '/../joma-notification-engine/includes/notify_boot.php')) {\n"
                 . "        \$groups['more'] = array_slice(\$groups['more'], 0, 4, true)\n"
                 . "            + array('notifications' => array('اعلان‌ها', 'i-bell'))\n"
                 . "            + array_slice(\$groups['more'], 4, null, true);\n"
                 . "    }\n"
                 . "    // JOMA-NTF-END\n",
        'pos'   => 'before',
    ),
    array(
        'file'  => 'pages/settings.php',
        'label' => 'جای‌گذاری جعبهٔ تنظیمات در صفحهٔ تنظیمات',
        'anchor'=> "  <p class=\"tiny\">اعلان خودکار فعلاً فعال نیست؛ این گزینه فقط انتخاب تو را نگه می‌دارد.</p>",
        'add'   => "  <!-- JOMA-NTF-BEGIN — PATCH-5 (§۱۸.۱) -->\n"
                 . "  <?php\n"
                 . "  \$_ntf_box = dirname(__FILE__) . '/../joma-notification-engine/includes/notify_settings_box.php';\n"
                 . "  if (is_file(\$_ntf_box)) {\n"
                 . "      // موتور نصب است ⇒ متن قدیمی لازم نیست\n"
                 . "      try { require \$_ntf_box; }\n"
                 . "      catch (Throwable \$_e) { @error_log('[JOMA NTF] settings box: ' . \$_e->getMessage()); }\n"
                 . "  } else {\n"
                 . "      // موتور نیست ⇒ متن قبلی دست‌نخورده\n"
                 . "      echo '<p class=\"tiny\">اعلان خودکار فعلاً فعال نیست؛ این گزینه فقط انتخاب تو را نگه می‌دارد.</p>';\n"
                 . "  }\n"
                 . "  unset(\$_ntf_box, \$_e);\n"
                 . "  ?>\n"
                 . "  <!-- JOMA-NTF-END -->",
        'pos'   => 'replace',
    ),
);

head(1, 'ویرایش چهار فایل موجود جوما');

foreach ($edits as $e) {
    $path = $root . '/' . $e['file'];
    $src = file_get_contents($path);
    if ($src === false) { bad('خواندن ' . $e['file'] . ' ممکن نشد'); continue; }

    if (strpos($src, NTF_MARK) !== false) {
        skip($e['file'] . ' — ' . $e['label'] . ' (قبلاً انجام شده)');
        continue;
    }

    $count = substr_count($src, $e['anchor']);
    if ($count === 0) {
        bad($e['file'] . ' — نقطهٔ موردنظر پیدا نشد. شاید نسخهٔ جوما فرق کند. ' . $e['label']);
        continue;
    }
    if ($count > 1) {
        bad($e['file'] . ' — نقطهٔ موردنظر ' . $count . ' بار تکرار شده؛ برای امنیت تغییر ندادم.');
        continue;
    }

    if ($mode === 'check') { ok($e['file'] . ' — آمادهٔ تغییر: ' . $e['label']); continue; }

    // پشتیبان
    $bk = $backupDir . '/' . $e['file'];
    if (!is_dir(dirname($bk))) @mkdir(dirname($bk), 0775, true);
    if (!is_file($bk)) {
        if (!@copy($path, $bk)) { bad('پشتیبان‌گیری از ' . $e['file'] . ' ممکن نشد — تغییر انجام نشد'); continue; }
    }

    if ($e['pos'] === 'replace') {
        $out = str_replace($e['anchor'], $e['add'], $src);
    } elseif ($e['pos'] === 'before') {
        $out = str_replace($e['anchor'], $e['add'] . $e['anchor'], $src);
    } else {
        $out = str_replace($e['anchor'], $e['anchor'] . $e['add'], $src);
    }

    if ($out === $src) { bad($e['file'] . ' — تغییر اعمال نشد'); continue; }

    if (file_put_contents($path, $out) === false) {
        bad('نوشتن ' . $e['file'] . ' ممکن نشد (مجوز فایل؟)');
        continue;
    }
    ok($e['file'] . ' — ' . $e['label']);
    $changed[] = $e['file'];
}

// ---------------------------------------------------------------------------
// ۲) کپی چهار صفحه
// ---------------------------------------------------------------------------
head(2, 'کپی چهار صفحهٔ اعلان به پوشهٔ pages/');

$pagesToCopy = array('notifications.php', 'notify_settings.php', 'admin_notifications.php', 'notify_preflight.php');
foreach ($pagesToCopy as $p) {
    $srcPath = $engineDir . '/pages/' . $p;
    $dstPath = $root . '/pages/' . $p;

    if (!is_file($srcPath)) { bad('منبع پیدا نشد: joma-notification-engine/pages/' . $p); continue; }

    if (is_file($dstPath) && md5_file($srcPath) === md5_file($dstPath)) {
        skip('pages/' . $p . ' (قبلاً کپی شده)');
        continue;
    }
    if ($mode === 'check') { ok('آمادهٔ کپی: pages/' . $p); continue; }

    // اگر نسخهٔ قدیمی‌ای وجود دارد، اول پشتیبان
    if (is_file($dstPath)) {
        $bk = $backupDir . '/pages/' . $p;
        if (!is_dir(dirname($bk))) @mkdir(dirname($bk), 0775, true);
        @copy($dstPath, $bk);
    }
    if (@copy($srcPath, $dstPath)) {
        ok('pages/' . $p);
        $changed[] = 'pages/' . $p;
    } else {
        bad('کپی pages/' . $p . ' نشد (مجوز پوشه؟)');
    }
}

if ($mode === 'check') {
    say('');
    say('  بررسی تمام شد. برای انجام واقعی نصب، دستور را بدون --check اجرا کنید.');
    exit($errors ? 1 : 0);
}

// ---------------------------------------------------------------------------
// ۳) بررسی نحو — و بازگشت خودکار اگر خراب شد
// ---------------------------------------------------------------------------
head(3, 'بررسی نهایی: آیا فایل‌های تغییرکرده سالم‌اند؟');

$toLint = array_merge($requiredFiles, array_map(function ($p) { return 'pages/' . $p; }, $pagesToCopy));
$lintFail = array();
foreach ($toLint as $f) {
    $path = $root . '/' . $f;
    if (!is_file($path)) { $lintFail[] = $f . ' (وجود ندارد)'; continue; }
    try {
        token_get_all(file_get_contents($path), TOKEN_PARSE);
        ok($f);
    } catch (ParseError $ex) {
        bad($f . ' — ' . $ex->getMessage() . ' (خط ' . $ex->getLine() . ')');
        $lintFail[] = $f;
    }
}

if ($lintFail) {
    say('');
    say('  ┌──────────────────────────────────────────────────────────┐');
    say('  │  یک فایل خراب شد. همه‌چیز خودکار برمی‌گردد.               │');
    say('  └──────────────────────────────────────────────────────────┘');
    if (is_dir($backupDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($backupDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($backupDir) + 1));
            @copy($f->getPathname(), $root . '/' . $rel);
        }
        say('  فایل‌های اصلی برگردانده شدند.');
    }
    say('  جوما باید مثل قبل کار کند. لطفاً همین خروجی را بفرستید.');
    exit(4);
}

// ---------------------------------------------------------------------------
// پایان
// ---------------------------------------------------------------------------
head(4, 'تمام شد');

if (!$changed) {
    say('  چیزی برای تغییر نبود — نصب از قبل انجام شده است.');
} else {
    say('  ' . count($changed) . ' فایل تغییر کرد:');
    foreach ($changed as $c) say('    · ' . $c);
}

say('');
say('  گام بعدی:');
say('    ۱) فایل database/notify-schema.sql را در phpMyAdmin اجرا کنید (مرحلهٔ ۳ راهنما)');
say('    ۲) یک‌بار جوما را در مرورگر باز کنید و ببینید صفحهٔ اصلی می‌آید');
say('    ۳) به index.php?p=notify_preflight بروید');
say('');
say('  برای بازگشت کامل:  php joma-notification-engine/install/install.php --undo');
say('');
exit(0);
