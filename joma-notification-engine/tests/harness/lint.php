<?php
// PHP lint واقعی بدون exec(): استفاده از token_get_all با TOKEN_PARSE
// همان کاری که php -l انجام می‌دهد، منهای اجرای اسکریپت.
$root = $argv[1] ?? '/tmp/site/joma';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
$files = [];
foreach ($it as $f) {
    if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
        $p = $f->getPathname();
        if (strpos($p, '/test/') !== false) continue;
        $files[] = $p;
    }
}
sort($files);
$bad = 0;
foreach ($files as $p) {
    $src = file_get_contents($p);
    try {
        token_get_all($src, TOKEN_PARSE);
    } catch (ParseError $e) {
        $bad++;
        echo "ERR " . str_replace($root, '', $p) . " : " . $e->getMessage() . " (line " . $e->getLine() . ")\n";
    }
}
echo "lint: " . (count($files) - $bad) . "/" . count($files) . " سالم، " . $bad . " خطا\n";
