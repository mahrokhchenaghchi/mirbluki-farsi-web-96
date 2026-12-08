#!/bin/bash
# بررسی می‌کند که بسته واقعاً نسخهٔ درست را دارد — جلوی اشتباه «کپی نسخهٔ قدیمی» را می‌گیرد
cd "$(dirname "$0")/.." || exit 1
F=0
chk(){ if eval "$2" >/dev/null 2>&1; then echo "  ✓ $1"; else echo "  ✗ $1"; F=$((F+1)); fi; }

echo "بررسی محتوای بسته:"
chk "setup.php وجود دارد"                    "[ -f setup.php ]"
chk "install/lib_install.php وجود دارد"       "[ -f install/lib_install.php ]"
chk "راهنما نسخهٔ جدید است (setup.php دارد)"   "grep -q setup.php install/README-INSTALL-FA.md"
chk "راهنما ۷ مرحله دارد"                     "[ \$(grep -cE '^# مرحلهٔ [۰-۹]+ —' install/README-INSTALL-FA.md) -eq 7 ]"
chk "راهنما دیگر SSH را الزامی نمی‌کند"        "! grep -q 'مرحلهٔ ۳ تنها مرحله‌ای است که کمی دانش فنی' install/README-INSTALL-FA.md"
chk "ROLLBACK صفحهٔ نصب را معرفی می‌کند"        "grep -q setup.php install/ROLLBACK-FA.md"
chk "چک‌لیست موجود است"                       "[ -f install/CHECKLIST-FA.md ]"
chk "SQL موجود است"                           "[ -f database/notify-schema.sql ]"
chk "۴ پچ موجود است"                          "[ \$(ls patches/*.patch | wc -l) -eq 4 ]"
chk "۵ صفحه موجود است"                        "[ \$(ls pages/*.php | wc -l) -eq 5 ]"
chk "Service Worker موجود است"                "[ -f assets/ntf-sw.js ]"
chk "کلاینت Push موجود است"                    "[ -f assets/ntf-push.js ]"
chk "هستهٔ Push موجود است"                     "[ -f includes/notify_push.php ]"
chk "API اشتراک موجود است"                     "[ -f api/notify_subscribe.php ]"
chk "صفحهٔ ساخت کلید موجود است"                "[ -f setup-push.php ]"
chk "کپی صفحه در pages/ یکسان است"            "diff -q setup-push.php pages/setup_push.php >/dev/null 2>&1"
chk "manifest آیفون موجود است"                "[ -f assets/ntf-manifest.webmanifest ]"
chk "آیکون ۱۹۲ موجود است"                     "[ -f assets/ntf-icon-192.png ]"
chk "آیکون ۵۱۲ موجود است"                     "[ -f assets/ntf-icon-512.png ]"
chk "manifest معتبر JSON است"                 "python3 -m json.tool assets/ntf-manifest.webmanifest"
chk "پوشهٔ تصویر موجود است"                   "[ -f assets/upload/.htaccess ]"
chk "پوشهٔ تصویر اجرای کد را می‌بندد"          "grep -q 'php_flag engine off' assets/upload/.htaccess"
chk "ماژول تصویر موجود است"                   "[ -f includes/notify_image.php ]"
chk "طول نام تصویر در حد ستون icon است"        "grep -q 'i\[a-f0-9\]{24}' includes/notify_image.php"
# فایل کلید واقعی نباید در بسته باشد (نامش در کد طبیعی است، خودِ فایل نه)
chk "فایل کلید محرمانه در بسته نیست"           "[ ! -f config/notify_secrets.php ]"
# مقدار واقعی کلید: رشتهٔ base64url حدود ۴۳ کاراکتر بعد از vapid_private
chk "مقدار کلید VAPID در بسته نیست"       "! grep -rqsF 'vapid_private'  --include=notify_secrets.php . "

echo ""
[ $F -eq 0 ] && { echo "نتیجه: بسته درست است."; exit 0; } || { echo "نتیجه: $F مشکل — بسته را نسازید."; exit 1; }
