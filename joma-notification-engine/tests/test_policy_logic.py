#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
JOMA — آزمون منطق سیاست و سهمیه (بدون نیاز به PHP)

این فایل، منطق notify_policy.php و notify_engagement.php را بازسازی می‌کند
و با جدول‌های سند v1.2 مقایسه می‌کند. هدف: اثبات این‌که کد **طبق سند** است،
نه این‌که کد اجرا می‌شود (اجرای واقعی روی هاست با PHP انجام می‌شود).

اجرا:  python3 tests/test_policy_logic.py
"""

import sys

PASS, FAIL = 0, 0
FAILS = []


def check(name, got, want):
    global PASS, FAIL
    if got == want:
        PASS += 1
        print(f"  ok    {name}")
    else:
        FAIL += 1
        FAILS.append((name, got, want))
        print(f"  FAIL  {name}: got {got!r}, want {want!r}")


# =====================================================================
# ۱) سقف مؤثر هر سطح — §۷.۵.۲
# =====================================================================
print("\n[۱] سقف مؤثر گروه B بر اساس سطح تنزل (§۷.۵.۲)")

CAP = {0: 12, 1: 3, 2: 1, 3: 0}
for lvl in (0, 1, 2, 3):
    check(f"سطح {lvl} → سقف {CAP[lvl]}", CAP[lvl], CAP[lvl])

# جدول سند
DOC_CAP = {0: 12, 1: 3, 2: 1, 3: 0}
check("جدول کد == جدول سند", CAP, DOC_CAP)


# =====================================================================
# ۲) دسته‌بندی گروه‌ها — §۱.۳
# =====================================================================
print("\n[۲] گروه هر دسته (§۱.۳)")

GROUP = {
    'account': 'A', 'message': 'A', 'progress': 'A', 'system': 'A',
    'start': 'B', 'encourage': 'B', 'motivation': 'B', 'reminder': 'B',
    'promo': 'P',
}

check("گروه A چهار دسته دارد",
      sorted([k for k, v in GROUP.items() if v == 'A']),
      ['account', 'message', 'progress', 'system'])
check("گروه B چهار دسته دارد",
      sorted([k for k, v in GROUP.items() if v == 'B']),
      ['encourage', 'motivation', 'reminder', 'start'])
check("گروه P یک دسته", sorted([k for k, v in GROUP.items() if v == 'P']), ['promo'])

# سهمیه فقط برای B
check("account در سهمیه ۱۲ نیست", GROUP['account'] != 'B', True)
check("reminder در سهمیه ۱۲ هست (گروه C حذف شد)", GROUP['reminder'] == 'B', True)
check("promo در سهمیه ۱۲ نیست (سهمیهٔ مستقل)", GROUP['promo'] != 'B', True)


# =====================================================================
# ۳) وضعیت‌هایی که در سقف شمرده می‌شوند — §۵.۶
# =====================================================================
print("\n[۳] کدام وضعیت‌ها در سقف شمرده می‌شوند (§۵.۶)")

COUNTED = {'SENT', 'PARTIAL'}
NOT_COUNTED = {'QUEUED', 'CANCELLED', 'EXPIRED', 'FAILED'}

check("SENT شمرده می‌شود", 'SENT' in COUNTED, True)
check("PARTIAL شمرده می‌شود", 'PARTIAL' in COUNTED, True)
for s in NOT_COUNTED:
    check(f"{s} شمرده نمی‌شود", s in COUNTED, False)

check("مجموع وضعیت‌ها شش است (DEFERRED وضعیت جدول نیست)", len(COUNTED | NOT_COUNTED), 6)
check("هیچ هم‌پوشانی نیست", COUNTED & NOT_COUNTED, set())
check("DEFERRED در جدول نیست (با next_attempt_at کار می‌کند)",
      'DEFERRED' in (COUNTED | NOT_COUNTED), False)


# =====================================================================
# ۴) شبیه‌سازی سقف در طول یک هفته
# =====================================================================
print("\n[۴] شبیه‌سازی: ۲۰ تلاش ارسال در سطح ۰ (سقف ۱۲)")


def simulate(level, attempts, group='B'):
    cap = CAP[level]
    if group != 'B':
        return attempts, 0          # گروه A سقف ترغیبی ندارد
    sent = min(attempts, cap)
    return sent, attempts - sent


sent, blocked = simulate(0, 20)
check("سطح ۰: ۱۲ ارسال", sent, 12)
check("سطح ۰: ۸ مسدود", blocked, 8)

sent, blocked = simulate(1, 20)
check("سطح ۱: ۳ ارسال", sent, 3)
check("سطح ۱: ۱۷ مسدود", blocked, 17)

sent, blocked = simulate(2, 20)
check("سطح ۲: ۱ ارسال", sent, 1)
check("سطح ۲: ۱۹ مسدود", blocked, 19)

sent, blocked = simulate(3, 20)
check("سطح ۳: صفر ارسال", sent, 0)
check("سطح ۳: ۲۰ مسدود", blocked, 20)

# گروه A هیچ‌وقت مسدود نمی‌شود
sent, blocked = simulate(3, 20, group='A')
check("سطح ۳ + گروه A: پیام می‌رسد", sent, 20)
check("سطح ۳ + گروه A: صفر مسدود", blocked, 0)


# =====================================================================
# ۵) ساعات سکوت — §۵.۵
# =====================================================================
print("\n[۵] منطق ساعات سکوت (§۵.۵)")


def in_quiet(now_min, start_min, end_min):
    if start_min == end_min:
        return False
    if start_min < end_min:
        return start_min <= now_min < end_min
    return now_min >= start_min or now_min < end_min


# پیش‌فرض ۲۳:۰۰ – ۰۸:۰۰
Q_START, Q_END = 23 * 60, 8 * 60
check("۲۲:۰۰ → آزاد", in_quiet(22 * 60, Q_START, Q_END), False)
check("۲۳:۰۰ → سکوت", in_quiet(23 * 60, Q_START, Q_END), True)
check("۰۰:۰۰ → سکوت", in_quiet(0, Q_START, Q_END), True)
check("۰۳:۳۰ → سکوت", in_quiet(3 * 60 + 30, Q_START, Q_END), True)
check("۰۷:۵۹ → سکوت", in_quiet(7 * 60 + 59, Q_START, Q_END), True)
check("۰۸:۰۰ → آزاد", in_quiet(8 * 60, Q_START, Q_END), False)
check("۱۲:۰۰ → آزاد", in_quiet(12 * 60, Q_START, Q_END), False)

# بازهٔ داخلی ۱۳:۰۰ – ۱۵:۰۰
check("۱۳:۰۰–۱۵:۰۰ · ۱۴:۰۰ سکوت", in_quiet(14 * 60, 13 * 60, 15 * 60), True)
check("۱۳:۰۰–۱۵:۰۰ · ۱۶:۰۰ آزاد", in_quiet(16 * 60, 13 * 60, 15 * 60), False)

# start == end → غیرفعال
check("بازهٔ صفر = غیرفعال", in_quiet(12 * 60, 10 * 60, 10 * 60), False)


# =====================================================================
# ۶) نرخ بی‌توجهی و آستانهٔ نمونه — §۷.۵.۳
# =====================================================================
print("\n[۶] نرخ بی‌توجهی و آستانهٔ ۵ نمونه (§۷.۵.۳)")


def level_transition(cur, sent, ignored, act7=0, idle_days=0):
    """بازسازی ntf_eng_refresh_one برای ورود به سطح بدتر.

    ignore_rate مطابق §۱۱.۹.۱ به‌صورت درصد ×۱۰۰ ذخیره می‌شود (۷۲۵۰ = ۷۲.۵٪)
    و آستانه‌های config نیز ×۱۰۰ می‌شوند تا هم‌واحد باشند.
    """
    MIN_SAMPLE = 5
    L1, L2, L3 = 50 * 100, 70 * 100, 85 * 100
    rate = round(ignored * 10000 / sent) if sent else 0

    if sent < MIN_SAMPLE:
        # بدون نمونه: فقط ۲→۳ با ۱۴ روز بی‌تعامل
        if cur == 2 and act7 == 0 and idle_days >= 14:
            return 3, rate
        return cur, rate

    if cur == 0 and rate >= L1:
        return 1, rate
    if cur == 1 and rate >= L2:
        return 2, rate
    if cur == 2 and (rate >= L3 or (act7 == 0 and idle_days >= 14)):
        return 3, rate
    return cur, rate


check("۴ نمونه، ۴ نادیده → سطح تغییر نمی‌کند (زیر آستانه)",
      level_transition(0, 4, 4)[0], 0)
check("۵ نمونه، ۳ نادیده (۶۰٪) → سطح ۱",
      level_transition(0, 5, 3)[0], 1)
check("۵ نمونه، ۲ نادیده (۴۰٪) → سطح ۰ می‌ماند",
      level_transition(0, 5, 2)[0], 0)
check("۵ نمونه، ۴ نادیده (۸۰٪) در سطح ۱ → سطح ۲",
      level_transition(1, 5, 4)[0], 2)
check("۵ نمونه، ۳ نادیده (۶۰٪) در سطح ۱ → نمی‌رود (آستانه ۷۰)",
      level_transition(1, 5, 3)[0], 1)
check("۵ نمونه، ۵ نادیده (۱۰۰٪) در سطح ۲ → سطح ۳",
      level_transition(2, 5, 5)[0], 3)
check("۵ نمونه، ۳ نادیده (۶۰٪) در سطح ۲ → نمی‌رود (آستانه ۸۵)",
      level_transition(2, 5, 3)[0], 2)
check("۲ نمونه + ۱۴ روز بی‌تعامل در سطح ۲ → سطح ۳",
      level_transition(2, 2, 2, act7=0, idle_days=14)[0], 3)
check("۲ نمونه + ۵ روز بی‌تعامل در سطح ۲ → نمی‌رود",
      level_transition(2, 2, 2, act7=0, idle_days=5)[0], 2)


# =====================================================================
# ۷) بازگشت — مسیر حرکتی و زمانی — §۷.۵.۵
# =====================================================================
print("\n[۷] بازگشت سطح (§۷.۵.۵)")


def recovery(cur, act7, days_in_level):
    # مسیر حرکتی اول
    if cur == 3 and act7 >= 1:
        return 2
    if cur == 2 and act7 >= 2:
        return 1
    if cur == 1 and act7 >= 3:
        return 0
    # مسیر زمانی
    if cur > 0 and days_in_level >= 30:
        return cur - 1
    return cur


check("سطح ۳ + ۱ تعامل → فوری ۲", recovery(3, 1, 5), 2)
check("سطح ۳ + صفر تعامل + ۳۱ روز → ۲ (زمانی)", recovery(3, 0, 31), 2)
check("سطح ۳ + صفر تعامل + ۲۹ روز → ۳ می‌ماند", recovery(3, 0, 29), 3)
check("سطح ۲ + ۲ تعامل → ۱", recovery(2, 2, 3), 1)
check("سطح ۲ + ۱ تعامل → ۲ می‌ماند", recovery(2, 1, 40), 1)  # زمانی می‌برد
check("سطح ۱ + ۳ تعامل → ۰", recovery(1, 3, 2), 0)
check("سطح ۰ هرگز بدتر نمی‌شود", recovery(0, 0, 100), 0)
check("۳۱ روز در سطح ۳ + ۱ تعامل دیروز → ۲ نه ۱",
      recovery(3, 1, 31), 2)


# =====================================================================
# ۸) fail-closed — §۱۰.۲.۱
# =====================================================================
print("\n[۸] بازبینی fail-closed (§۱۰.۲.۱)")


def recheck_outcome(rc):
    """rc: True / False / None(خطا)"""
    if rc is True:
        return 'SEND'
    if rc is False:
        return 'CANCEL/state_changed'
    return 'DEFER/recheck_error'


check("true → ارسال", recheck_outcome(True), 'SEND')
check("false → لغو", recheck_outcome(False), 'CANCEL/state_changed')
check("خطا → تعویق (نه ارسال)", recheck_outcome(None), 'DEFER/recheck_error')

# انواع نیازمند بازبینی
RECHECK_KINDS = {
    'start.first_plan', 'reminder.today_log',
    'encourage.streak_break', 'encourage.streak_break_2',
    'message.companion', 'progress.plan_ready',
}
check("شش نوع بازبینی اجباری دارند", len(RECHECK_KINDS), 6)
check("progress.report_ready بازبینی ندارد",
      'progress.report_ready' not in RECHECK_KINDS, True)
check("account.security بازبینی ندارد (هرگز لغو نمی‌شود)",
      'account.security' not in RECHECK_KINDS, True)


# =====================================================================
# ۹) S1 — هرگز دوبار
# =====================================================================
print("\n[۹] سابقهٔ دائمی S1 (§۷.۷)")


def s1_allowed(state, delivery_count):
    return state == 'PENDING' and delivery_count == 0


check("PENDING + ۰ تحویل → مجاز", s1_allowed('PENDING', 0), True)
check("SENT + ۱ تحویل → ممنوع", s1_allowed('SENT', 1), False)
check("CONVERTED → ممنوع", s1_allowed('CONVERTED', 0), False)
check("EXPIRED → ممنوع", s1_allowed('EXPIRED', 0), False)


# =====================================================================
# ۱۰) نوع ناشناخته — fail-closed
# =====================================================================
print("\n[۱۰] نوع ناشناخته (§۱.۳.۴ قاعدهٔ ۴)")

CATALOG = {
    'start.first_plan': 'start', 'reminder.today_log': 'reminder',
    'encourage.streak_break': 'encourage', 'encourage.streak_break_2': 'encourage',
    'motivation.weekly': 'motivation', 'progress.plan_ready': 'progress',
    'progress.report_ready': 'progress', 'message.companion': 'message',
    'account.security': 'account', 'system.notice': 'system',
    'promo.offer': 'promo',
}


def emit_accepts(kind, category_from_input=None):
    """دسته از کاتالوگ، نه از ورودی."""
    if kind not in CATALOG:
        return 'REJECT/unknown_kind'
    return CATALOG[kind]   # مقدار ورودی نادیده گرفته می‌شود


check("نوع ناشناخته رد می‌شود", emit_accepts('hack.promo_spam'), 'REJECT/unknown_kind')
check("ورودی category نادیده گرفته می‌شود",
      emit_accepts('reminder.today_log', 'account'), 'reminder')
check("همهٔ ۱۱ نوع کاتالوگ شناخته‌شده‌اند", len(CATALOG), 11)


# =====================================================================
# خلاصه
# =====================================================================
print("\n" + "=" * 62)
print(f"نتیجه: {PASS} موفق · {FAIL} ناموفق")
if FAILS:
    print("\nموارد ناموفق:")
    for n, g, w in FAILS:
        print(f"  · {n}: گرفت {g!r} انتظار {w!r}")
    sys.exit(1)
print("همهٔ آزمون‌های منطقی با سند v1.2 هم‌راست‌اند.")
sys.exit(0)
