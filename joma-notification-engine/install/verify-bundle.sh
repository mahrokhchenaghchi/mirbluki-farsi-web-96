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
chk "۴ صفحه موجود است"                        "[ \$(ls pages/*.php | wc -l) -eq 4 ]"

echo ""
[ $F -eq 0 ] && { echo "نتیجه: بسته درست است."; exit 0; } || { echo "نتیجه: $F مشکل — بسته را نسازید."; exit 1; }
