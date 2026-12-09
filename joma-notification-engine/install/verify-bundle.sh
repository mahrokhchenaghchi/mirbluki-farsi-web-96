#!/bin/bash
# =============================================================================
# JOMA — بازبینی بسته (خودکار تشخیص می‌دهد کدام بسته است)
# =============================================================================
# این فایل در هر دو بسته هست. اول می‌فهمد «Push» است یا «PWA»، بعد فقط
# بررسی‌های مربوط به همان بسته را اجرا می‌کند.
#
# اجرا (از داخل پوشهٔ joma-notification-engine):
#     bash install/verify-bundle.sh
#
# خروجی: فهرست ✓ / ✗ و در پایان «بسته درست است» یا «مشکل دارد».
# =============================================================================
cd "$(dirname "$0")/.." || exit 1
F=0
chk(){ if eval "$2" >/dev/null 2>&1; then echo "  ✓ $1"; else echo "  ✗ $1"; F=$((F+1)); fi; }

# --- تشخیص نوع بسته ---
if [ -f assets/ntf-manifest.webmanifest ] && [ -f includes/notify_pwa.php ]; then
    KIND="PWA"
elif [ -f pages/notify_push_check.php ] && [ ! -f includes/notify_pwa.php ]; then
    KIND="PUSH"
else
    KIND="ناشناخته"
fi
echo "نوع بسته: $KIND"
echo ""

# ---------------------------------------------------------------------------
# مشترک — در هر دو بسته
# ---------------------------------------------------------------------------
echo "مشترک:"
chk "setup.php وجود دارد"                     "[ -f setup.php ]"
chk "install/install.php وجود دارد"            "[ -f install/install.php ]"
chk "install/lib_install.php وجود دارد"        "[ -f install/lib_install.php ]"
chk "includes/notify_set.php وجود دارد"        "[ -f includes/notify_set.php ]"
chk "Service Worker موجود است"                 "[ -f assets/ntf-sw.js ]"
chk "کلاینت Push موجود است"                    "[ -f assets/ntf-push.js ]"
chk "API اشتراک موجود است"                     "[ -f api/notify_subscribe.php ]"
chk "صفحهٔ تشخیص اعلان موجود است"              "[ -f pages/notify_push_check.php ]"
chk "صفحهٔ تنظیمات اعلان موجود است"            "[ -f pages/notify_settings.php ]"
chk "صفحهٔ مرکز اعلان موجود است"               "[ -f pages/notifications.php ]"
chk "کنسول مدیر موجود است"                     "[ -f pages/admin_notifications.php ]"
chk "راهنمای نصب موجود است"                    "[ -f install/README-INSTALL-FA.md ]"
chk "Service Worker نسخه دارد (کش کهنه نمی‌ماند)" "grep -q 'NTF_SW_VERSION' assets/ntf-sw.js"
chk "نسخهٔ SW در کلاینت هم‌تراز است"            "grep -q \"SW_VERSION = '3'\" assets/ntf-push.js"
chk "سقف طول پیام در API احراز هویت می‌خواهد"   "grep -q AUTH_REQUIRED api/notify_subscribe.php"

# ---------------------------------------------------------------------------
# PWA
# ---------------------------------------------------------------------------
if [ "$KIND" = "PWA" ]; then
    echo ""
    echo "PWA:"
    chk "manifest موجود است"                   "[ -f assets/ntf-manifest.webmanifest ]"
    chk "آیکون ۱۹۲ موجود است"                  "[ -f assets/ntf-icon-192.png ]"
    chk "آیکون ۵۱۲ موجود است"                  "[ -f assets/ntf-icon-512.png ]"
    chk "آیکون maskable ۱۹۲ موجود است"         "[ -f assets/ntf-icon-maskable-192.png ]"
    chk "آیکون maskable ۵۱۲ موجود است"         "[ -f assets/ntf-icon-maskable-512.png ]"
    chk "آیکون آیفون ۱۸۰ موجود است"             "[ -f assets/ntf-apple-touch-180.png ]"
    chk "manifest معتبر JSON است"              "python3 -m json.tool assets/ntf-manifest.webmanifest"
    chk "start_url به جوما برمی‌گردد نه به موتور" "grep -q '\"start_url\": \"../../index.php' assets/ntf-manifest.webmanifest"
    chk "scope درست است"                       "grep -q '\"scope\": \"../../\"' assets/ntf-manifest.webmanifest"
    chk "آیکون‌های manifest همه موجودند"        "python3 -c \"import json,os,sys; m=json.load(open('assets/ntf-manifest.webmanifest',encoding='utf-8')); sys.exit(0 if all(os.path.isfile(os.path.join('assets',i['src'])) for i in m['icons']) else 1)\""
    chk "آیکون any با اندازهٔ ≥ ۱۴۴ هست"        "python3 -c \"import json,sys; m=json.load(open('assets/ntf-manifest.webmanifest',encoding='utf-8')); sys.exit(0 if any(int(i['sizes'].split('x')[0])>=144 for i in m['icons'] if 'any' in i['purpose']) else 1)\""
    chk "کارت نصب PWA موجود است"                "[ -f includes/notify_pwa.php ]"
    chk "صفحهٔ اعلان‌ها کارت نصب را صدا می‌زند"    "grep -q ntf_pwa_install_card pages/notifications.php"
    chk "تنظیمات کارت نصب را صدا می‌زند"          "grep -q ntf_pwa_install_card pages/notify_settings.php"
    chk "Service Worker بج را می‌گذارد"          "grep -q setAppBadge assets/ntf-sw.js"
    chk "API عدد نخوانده را می‌دهد"              "grep -q \"case 'badge'\" api/notify_subscribe.php"
    chk "بازگردانی فقط-PWA در نصب‌کننده هست"      "grep -q ntf_pwa_revert install/lib_install.php"
    chk "دکمهٔ بازگردانی PWA در صفحهٔ نصب هست"    "grep -q revert_pwa setup.php"
    chk "لوگوی خام در بسته نیست"                 "[ ! -f assets/ntf-icon-src.png ]"
    chk "ابزارهای توسعه در بسته نیستند"           "[ ! -d tools ]"
    chk "راهنمای PWA موجود است"                  "[ -f install/GUIDE-PWA-FA.html ]"
fi

# ---------------------------------------------------------------------------
# Push
# ---------------------------------------------------------------------------
if [ "$KIND" = "PUSH" ]; then
    echo ""
    echo "اصلاح Push:"
    chk "صفحهٔ تشخیص اعلان موجود است"            "[ -f pages/notify_push_check.php ]"
    chk "تشخیص، دستگاه‌های کاربر را نشان می‌دهد"   "grep -q 'دستگاه‌های ثبت‌شدهٔ این کاربر' pages/notify_push_check.php"
    chk "تشخیص، نتیجهٔ ارسال‌ها را نشان می‌دهد"    "grep -q 'آخرین ارسال‌های بیرونی به این کاربر' pages/notify_push_check.php"
    chk "پاک‌سازی SW قدیمی در کلاینت هست"         "grep -q purgeStaleWorkers assets/ntf-push.js"
    chk "آدرس SW پارامتر نشست را حذف می‌کند"      "grep -q \"joma_sid=\\[^&\\]\\*\" pages/notify_settings.php"
    chk "حالت «ناهمخوان» به کاربر توضیح داده می‌شود" "grep -q 'ناهمخوان' pages/notify_settings.php"
    chk "ارتقای وصلهٔ قدیمی در نصب‌کننده هست"      "grep -q ntf_block_is_current install/lib_install.php"
    chk "راهنمای Push موجود است"                  "[ -f install/GUIDE-PUSH-FA.html ]"
fi

# ---------------------------------------------------------------------------
# چیزهایی که هرگز نباید در بسته باشند
# ---------------------------------------------------------------------------
echo ""
echo "امنیت:"
chk "فایل کلید محرمانه در بسته نیست"          "[ ! -f config/notify_secrets.php ]"
chk "مقدار کلید VAPID در بسته نیست"           "! grep -rqsF 'vapid_private' --include=notify_secrets.php ."
chk "هیچ ALTER/DROP در SQL نیست"              "! grep -Eqs '(^|[^A-Z])(ALTER|DROP)[[:space:]]+TABLE' database/notify-schema.sql 2>/dev/null || [ ! -f database/notify-schema.sql ]"

echo ""
if [ $F -eq 0 ]; then
    echo "نتیجه: بسته درست است."
    exit 0
else
    echo "نتیجه: $F مشکل — بسته را نصب نکنید."
    exit 1
fi
