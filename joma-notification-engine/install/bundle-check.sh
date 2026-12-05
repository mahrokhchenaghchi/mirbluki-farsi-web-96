#!/bin/bash
# ============================================================================
# بررسی بستهٔ نصب — قبل از آپلود، مطمئن شوید همه‌چیز سر جایش است
# ============================================================================
# این اسکریپت فقط «نگاه می‌کند» و هیچ‌چیز را تغییر نمی‌دهد.
#
# اجرا (روی کامپیوتر خودتان، اگر bash دارید — مک و لینوکس):
#     bash bundle-check.sh
#
# اجرا از داخل پوشهٔ بسته (جایی که install/ و patches/ هست).
# ============================================================================

# این اسکریپت داخل install/ است، اما فایل‌ها یک پله بالاترند.
HERE="$(cd "$(dirname "$0")" && pwd)"
if [ -f "$HERE/../includes/notify_boot.php" ]; then
  cd "$HERE/.." || exit 1      # از داخل بسته اجرا شده
elif [ -f "$HERE/includes/notify_boot.php" ]; then
  cd "$HERE" || exit 1          # کنار فایل‌ها کپی شده
else
  echo "پوشهٔ بسته پیدا نشد. این فایل باید داخل joma-notification-engine/install/ باشد."
  exit 2
fi

FAIL=0
say()  { echo "  $1"; }
ok()   { echo "  [OK]    $1"; }
miss() { echo "  [نیست]  $1"; FAIL=$((FAIL+1)); }

echo ""
echo "  بررسی بستهٔ نصب موتور اعلان جوما"
echo "  ==================================="
echo ""

echo "۱) فایل‌های موتور:"
for f in \
  "includes/notify_boot.php" \
  "includes/notify_core.php" \
  "includes/notify_policy.php" \
  "includes/notify_settings_box.php" \
  "includes/notify_worker.php" \
  "includes/notify_engagement.php" \
  "includes/notify_rules.php" \
  "includes/notify_recheck.php" \
  "includes/notify_cleanup.php" \
  "includes/notify_query.php" \
  "includes/notify_admin.php" \
  "includes/notify_prefs.php" \
  "includes/notify_catalog.php" \
  "includes/notify_time.php" \
  "api/notify_cron.php" \
  "api/notify_user.php" \
  "config/notify_config.php"
do
  [ -f "$f" ] && ok "$f" || miss "$f"
done

echo ""
echo "۲) صفحات اعلان (باید در pages/ هم کپی شوند):"
for f in notifications.php notify_settings.php admin_notifications.php notify_preflight.php; do
  [ -f "pages/$f" ] && ok "pages/$f" || miss "pages/$f"
done

echo ""
echo "۳) فایل SQL:"
[ -f "database/notify-schema.sql" ] && ok "database/notify-schema.sql" || miss "database/notify-schema.sql"

echo ""
echo "۴) پچ‌ها:"
for f in index.php includes_bootstrap.php includes_v2_shell.php pages_settings.php; do
  [ -f "patches/$f.patch" ] && ok "patches/$f.patch" || miss "patches/$f.patch"
done

echo ""
echo "۵) نصب‌کننده:"
[ -f "install/install.php" ] && ok "install/install.php" || miss "install/install.php"

echo ""
echo "۶) راهنماها:"
[ -f "install/README-INSTALL-FA.md" ] && ok "install/README-INSTALL-FA.md" || miss "install/README-INSTALL-FA.md"
[ -f "install/ROLLBACK-FA.md" ]       && ok "install/ROLLBACK-FA.md"       || miss "install/ROLLBACK-FA.md"
[ -f "install/CHECKLIST-FA.md" ]      && ok "install/CHECKLIST-FA.md"      || miss "install/CHECKLIST-FA.md"

echo ""
echo "۷) محافظت پوشه‌ها:"
for d in . config database includes; do
  [ -f "$d/.htaccess" ] && ok "$d/.htaccess" || miss "$d/.htaccess"
done

echo ""
echo "۸) بررسی این‌که اطلاعات محرمانه داخل بسته نباشد:"
# فقط «مقدارِ ثابتِ محرمانه» مشکوک است، نه کدی که با توکن کار می‌کند.
# الگو: کلمهٔ محرمانه + = یا : + رشتهٔ ثابت طولانی
HITS=$(grep -rnE "(password|passwd|db_pass|api_?key|secret_?key|access_?token)[\"']?\s*[=:]\s*[\"'][^\"']{8,}[\"']" \
  --include="*.php" --include="*.md" --include="*.sql" --include="*.json" . 2>/dev/null \
  | grep -viE "(placeholder|example|نمونه|\bbe\b.*مثال|xxx|changeme|your[_-]|\$)" | head -5)
if [ -z "$HITS" ]; then
  ok "هیچ رمز یا توکن واقعی پیدا نشد"
else
  say "این موارد را بررسی کنید:"
  echo "$HITS" | while read -r l; do say "   · $l"; done
fi

echo ""
echo "  ==================================="
if [ "$FAIL" -eq 0 ]; then
  echo "  نتیجه: بسته کامل است — $FAIL مورد کمبود ندارد."
  echo "  می‌توانید آن را آپلود کنید."
else
  echo "  نتیجه: $FAIL مورد کمبود دارد — بسته ناقص است."
  echo "  این را به من بگویید."
fi
echo ""
exit $FAIL
