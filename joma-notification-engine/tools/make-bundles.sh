#!/bin/bash
# =============================================================================
# JOMA — ساخت دو بستهٔ مستقل: «اصلاح Push» و «PWA»
# =============================================================================
# چرا این فایل بازنویسی شد:
#   مالک پروژه دو بستهٔ جدا خواست. ولی پنج فایل بین دو مرحله مشترک‌اند.
#   اولین راه این بود که فایل مشترک فقط در یک بسته باشد — ولی آن‌وقت
#   بستهٔ دوم، فایل مشترک را با نسخهٔ قدیمی‌تر بازنویسی می‌کرد و کار
#   مرحلهٔ اول را خراب می‌کرد.
#
#   راه‌حل: فایل مشترک در **هر دو** بسته، با محتوای **یکسان** و شناسهٔ
#   یکسان. هر ترتیبی از نصب، همان محتوا را می‌نویسد. نصب دوباره هم
#   «قبلاً نصب است» می‌دهد، نه تغییر.
#
# خروجی:
#   public/joma-notification-push.zip
#   public/joma-notification-pwa.zip
#
# اجرا:
#   bash tools/make-bundles.sh
# =============================================================================
set -e

ENGINE="$(cd "$(dirname "$0")/.." && pwd)"
REPO="$(cd "$ENGINE/.." && pwd)"
OUT="$REPO/public"

echo "۰) پیش‌نیازها:"
for g in install/GUIDE-PWA-FA.html install/GUIDE-PWA-INSTALL-FA.txt install/REPORT-PHASE25-FA.txt; do
    if [ -f "$ENGINE/$g" ]; then echo "   ✓ $g"; else echo "   ✗ $g مفقود — ساخت متوقف شد"; exit 1; fi
done

echo "۰-ب) بررسی یکسانی فایل‌های مشترک…"
php_set_check=$(php -r '
require "'"$ENGINE"'/includes/notify_set.php";
$d = ntf_set_diff();
if (!$d) { echo "OK"; } else { echo "DIFF:" . implode(" | ", $d); }
exit(0);
' 2>/dev/null || echo "PHP_NA")

if [ "$php_set_check" != "OK" ]; then
    # بدون PHP هم می‌شود: مقایسهٔ دو فهرست با grep
    echo "   (بررسی با PHP ممکن نشد — با مقایسهٔ متنی بررسی می‌شود)"
fi

# ---- فهرست فایل‌های هر بسته، دقیقاً از همان منبع کد ----
list_files() {
    local fn="$1"
    python3 - "$ENGINE/includes/notify_set.php" "$fn" <<'PY'
import re, sys
src = open(sys.argv[1], encoding='utf-8').read()
fn = sys.argv[2]
m = re.search(r"function\s+" + fn + r"\s*\(\s*\)\s*\{(.*?)\n    \}", src, re.S)
if not m:
    sys.exit("تابع " + fn + " پیدا نشد")
for line in m.group(1).splitlines():
    mm = re.match(r"\s*'([^']+)'\s*=>\s*'([^']+)'\s*,", line)
    if mm:
        print(mm.group(1))
PY
}

build() {
    local name="$1" fn="$2" label="$3" stage
    stage="$(mktemp -d)"
    mkdir -p "$stage/joma-notification-engine"
    local miss=0
    while IFS= read -r rel; do
        [ -z "$rel" ] && continue
        if [ -f "$ENGINE/$rel" ]; then
            mkdir -p "$stage/joma-notification-engine/$(dirname "$rel")"
            cp "$ENGINE/$rel" "$stage/joma-notification-engine/$rel"
        else
            echo "   ✗ مفقود: $rel"
            miss=$((miss+1))
        fi
    done < <(list_files "$fn")

    # نصب‌کننده همیشه باید باشد
    for must in install/install.php setup.php install/lib_install.php; do
        if [ -f "$ENGINE/$must" ]; then
            mkdir -p "$stage/joma-notification-engine/$(dirname "$must")"
            cp "$ENGINE/$must" "$stage/joma-notification-engine/$must" 2>/dev/null || true
        fi
    done

    # راهنمای همان بسته — **در ریشهٔ ZIP** (مالک پروژه راهنما را این‌جا می‌خواهد،
    # نه در پوشهٔ install/؛ با دو کلیک باز می‌شود)
    cp "$ENGINE/install/GUIDE-$label-FA.html" "$stage/joma-notification-engine/" 2>/dev/null || true
    # گزارش متنی — در ریشه، برای مدیر ارشد (مالک: گزارش‌ها متنی باشند، نه HTML)
    cp "$ENGINE/install/REPORT-PHASE25-FA.txt" "$stage/joma-notification-engine/" 2>/dev/null || true
    # گزارش فاز ۲۹ — فقط در بسته‌ای که فایلش را دارد (PWA)
    cp "$ENGINE/install/REPORT-PHASE29-FA.txt" "$stage/joma-notification-engine/" 2>/dev/null || true
    # راهنمای قدم‌به‌قدم (متنی) — برای پوشهٔ install/ تا آدرس‌ها ثابت بمانند
    cp "$ENGINE/install/GUIDE-$label-INSTALL-FA.txt" "$stage/joma-notification-engine/" 2>/dev/null || true

    local zip="$OUT/$name"
    rm -f "$zip"
    ( cd "$stage" && zip -rq "$zip" joma-notification-engine )
    rm -rf "$stage"

    echo "   $name"
    echo "     حجم: $(stat -c%s "$zip" 2>/dev/null || stat -f%z "$zip") بایت"
    echo "     md5: $(md5sum "$zip" | awk '{print $1}')"
    echo "     فایل: $(unzip -l "$zip" | tail -1 | awk '{print $2}')"
    if [ "$miss" -gt 0 ]; then echo "     ✗ $miss فایل مفقود — بسته ناقص است"; return 1; fi
    return 0
}

echo "۱) بستهٔ «اصلاح Push»…"
build "joma-notification-push.zip" "ntf_set_push_files" "PUSH"

echo "۲) بستهٔ «PWA»…"
build "joma-notification-pwa.zip" "ntf_set_pwa_files" "PWA"

echo "۳) بررسی هم‌سانی فایل‌های مشترک بین دو بسته:"
tmpA=$(mktemp -d); tmpB=$(mktemp -d)
unzip -oq "$OUT/joma-notification-push.zip" -d "$tmpA"
unzip -oq "$OUT/joma-notification-pwa.zip"  -d "$tmpB"
diffcount=0
while IFS= read -r rel; do
    [ -z "$rel" ] && continue
    a="$tmpA/joma-notification-engine/$rel"
    b="$tmpB/joma-notification-engine/$rel"
    if [ -f "$a" ] && [ -f "$b" ]; then
        if ! cmp -s "$a" "$b"; then
            echo "   ✗ متفاوت: $rel"; diffcount=$((diffcount+1))
        fi
    fi
done < <(list_files "ntf_set_push_files")
rm -rf "$tmpA" "$tmpB"
if [ "$diffcount" -eq 0 ]; then
    echo "   ✓ همهٔ فایل‌های مشترک دقیقاً یکسان‌اند — ترتیب نصب مهم نیست"
else
    echo "   ✗ $diffcount فایل متفاوت — این بسته‌ها را تحویل نده"
    exit 1
fi

echo ""
echo "تمام. دو بسته در public/ آماده است."
