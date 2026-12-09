#!/bin/bash
# =============================================================================
# JOMA — ساخت بستهٔ نصب (ZIP)
# =============================================================================
# چرا این فایل در مخزن است:
#   قبلاً مرحلهٔ ساخت بسته فقط در حافظهٔ من بود و هر بار دستی نوشته می‌شد.
#   نتیجه: یک بار فایل خام لوگو (۳۵۰ کیلوبایت) و یک بار پوشهٔ آزمون وارد
#   بسته شد. این فایل همان مرحله را قابل تکرار می‌کند.
#
# اجرا:
#   bash tools/make-bundle.sh
#
# خروجی:
#   public/joma-notification-engine-v1-phase1.zip
# =============================================================================
set -e

ENGINE="$(cd "$(dirname "$0")/.." && pwd)"
REPO="$(cd "$ENGINE/.." && pwd)"
ZIP="$REPO/public/joma-notification-engine-v1-phase1.zip"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

echo "۱) آماده‌سازی…"
mkdir -p "$STAGE/joma-notification-engine"
cp -a "$ENGINE"/. "$STAGE/joma-notification-engine/"

cd "$STAGE/joma-notification-engine"

echo "۲) حذف چیزهایی که روی هاست لازم نیست:"
# پشتیبان نصب قبلی — روی هاست خودش ساخته می‌شود
rm -rf _install-backup
# آزمون‌های داخلی
rm -rf tests
# گزارش فاز ۱ (سند داخلی، نه راهنمای نصب)
rm -f PHASE-1-REPORT-FA.md
# لوگوی خام: آیکون‌های ساخته‌شده از آن در assets/ هستند، خودش لازم نیست
rm -f assets/ntf-icon-src.png
# ابزارهای ساخت — فقط برای توسعه، نه برای نصب
rm -rf tools
for x in _install-backup tests PHASE-1-REPORT-FA.md assets/ntf-icon-src.png tools; do
    [ -e "$x" ] && echo "   ✗ $x" || echo "   · $x (نبود)"
done

echo "۳) ساخت ZIP…"
rm -f "$ZIP"
cd "$STAGE"
zip -rq "$ZIP" joma-notification-engine

echo "۴) نتیجه:"
ls -l "$ZIP" | awk '{print "   حجم: " $5 " بایت"}'
echo -n "   md5: "; md5sum "$ZIP" | awk '{print $1}'
echo -n "   تعداد فایل: "; unzip -l "$ZIP" | tail -1 | awk '{print $2}'

echo "۵) بازبینی محتوا (روی همان فایل‌های بسته‌شده):"
# ⚠️ چرا این‌جا و نه در مخزن: بعضی بررسی‌ها فقط وقتی معنا دارند که فایل‌های
# توسعه (tools/، لوگوی خام، tests/) حذف شده باشند. اجرای verify در مخزن،
# «لوگوی خام در بسته نیست» را رد می‌کرد — نه چون بسته غلط بود، چون خودِ
# مخزن هنوز آن فایل را دارد. پس بررسی روی نسخهٔ آماده‌شده اجرا می‌شود.
#
# پوشهٔ tools داخل stage نیست، پس نسخهٔ موقت بازبینی را از مخزن می‌آوریم.
cp "$ENGINE/install/verify-bundle.sh" "$STAGE/joma-notification-engine/install/verify-bundle.sh"
if (cd "$STAGE/joma-notification-engine" && bash install/verify-bundle.sh); then
    echo "   ✓ بسته سالم است"
else
    echo "   ✗ بسته مشکل دارد — تحویل نده"
    exit 1
fi
