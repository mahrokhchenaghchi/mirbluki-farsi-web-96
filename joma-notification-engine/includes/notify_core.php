<?php
/**
 * JOMA — موتور اعلان · هسته
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۱۲.۱
 *
 * **تنها دروازهٔ ساخت اعلان:** ntf_emit()
 *
 * هیچ پارامتر skip_policy وجود ندارد (§۱۲.۱.۱).
 * category از کاتالوگ خوانده می‌شود، نه از ورودی (§۱.۳.۴).
 * در هر خطا، fail-open است: هیچ استثنایی به بیرون پرتاب نمی‌شود.
 */

/**
 * ساخت یک اعلان.
 *
 * @param string $kind
 * @param array  $args
 * @return array ['accepted'=>bool,'reason'=>string|null,'id'=>int|null,'deferred_until'=>string|null,'group'=>string]
 */
function ntf_emit($kind, $args) {
    $fail = function ($reason) {
        return array('accepted' => false, 'reason' => $reason, 'id' => null,
                     'deferred_until' => null, 'group' => '');
    };

    try {
        if (store_mode() !== 'mysql') return $fail('store_not_mysql');

        $kind = (string) $kind;
        $kdef = ntf_kind($kind);
        if (!$kdef) return $fail('unknown_kind');       // فقط انواع کاتالوگ

        $user_id = isset($args['user_id']) ? (int) $args['user_id'] : 0;
        if ($user_id <= 0) return $fail('bad_user');

        // دسته از کاتالوگ — هرگز از ورودی (§۱.۳.۴ قاعدهٔ ۴)
        $category = $kdef['category'];
        $group    = ntf_group_of($category);

        $priority = isset($args['priority']) ? (int) $args['priority'] : (int) $kdef['priority'];
        $dedupe   = isset($args['dedupe_key']) ? (string) $args['dedupe_key'] : '';
        $channels = (isset($args['channels']) && is_array($args['channels']))
            ? $args['channels'] : array('inapp');

        $prefs = ntf_prefs_get($user_id);

        /* ---------- سیاست ---------- */
        $cand = array(
            'user_id'    => $user_id,
            'kind'       => $kind,
            'category'   => $category,
            'priority'   => $priority,
            'dedupe_key' => $dedupe,
            'channels'   => $channels,
        );
        $pol = ntf_policy_check($cand, $prefs);

        if ($pol['decision'] === 'SUPPRESS') {
            return array('accepted' => false, 'reason' => $pol['reason'], 'id' => null,
                         'deferred_until' => null, 'group' => $group);
        }

        $scheduled = isset($args['scheduled_at']) ? $args['scheduled_at'] : null;
        if ($pol['decision'] === 'DEFER') {
            $scheduled = $pol['until'];
        }

        /* ---------- متن ---------- */
        $title = (isset($args['title']) && $args['title'] !== '')
            ? (string) $args['title'] : ntf_default_title($kind);
        $body  = isset($args['body'])
            ? (string) $args['body']
            : ntf_default_body($kind, isset($args['params']) ? $args['params'] : array());
        $url   = (isset($args['url']) && $args['url'] !== '')
            ? (string) $args['url'] : (string) $kdef['default_url'];

        $title = ntf_clip($title, 190);
        $body  = ntf_clip($body, 1000);
        $url   = ntf_clip($url, 255);

        $finalChannels = $pol['channels'];
        $needsSend = false;
        foreach ($finalChannels as $c) {
            if ($c === 'push' || $c === 'sms') { $needsSend = true; break; }
        }

        $now = ntf_now();

        // ⚠️ اعلان DEFER‌شده (یا زمان‌بندی‌شده برای آینده) هرگز نباید همین حالا
        // SENT شود — وگرنه در سقف شمرده می‌شود و پیش از موعد نمایش داده می‌شود.
        $isFuture = ($scheduled !== null && $scheduled !== ''
                     && strtotime((string) $scheduled) !== false
                     && strtotime((string) $scheduled) > time());

        $status = ($needsSend || $isFuture) ? 'QUEUED' : 'SENT';
        $sentAt = ($needsSend || $isFuture) ? null : $now;

        $expires = isset($args['expires_at']) ? $args['expires_at'] : null;
        if (!$expires) {
            $dt = ntf_dt_now(); $dt->modify('+14 days');
            $expires = $dt->format('Y-m-d H:i:s');
        }

        $lvl = ntf_eng_level($user_id);

        $sql = 'INSERT INTO joma_ntf_items
                (user_id, category, kind, priority, title, body, url, icon,
                 source_type, source_id, campaign_id, dedupe_key, channels, status,
                 scheduled_at, sent_at, expires_at, is_read, engagement_level,
                 created_by, created_at, updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?)';

        // i=user_id s=category s=kind i=priority s=title s=body s=url s=icon
        // s=source_type i=source_id i=campaign_id s=dedupe_key s=channels s=status
        // s=scheduled_at s=sent_at s=expires_at i=engagement_level i=created_by
        // s=created_at s=updated_at   →  i s s i s s s s s i i s s s s s s i i s s
        $types = 'ississsssiissssssiiss';

        $vals = array(
            $user_id,
            $category,
            $kind,
            $priority,
            $title,
            $body,
            $url,
            (isset($args['icon']) ? (string) $args['icon'] : ''),
            (isset($args['source_type']) ? (string) $args['source_type'] : 'rule'),
            (isset($args['source_id']) ? (int) $args['source_id'] : 0),
            (isset($args['campaign_id']) ? (int) $args['campaign_id'] : 0),
            ($dedupe === '' ? null : $dedupe),
            implode(',', $finalChannels),
            $status,
            $scheduled,
            $sentAt,
            $expires,
            $lvl,
            (isset($args['created_by']) ? (int) $args['created_by'] : 0),
            $now,
            $now,
        );

        if (count($vals) !== strlen($types)) {
            @error_log('[JOMA NTF] emit: types/vals mismatch (' . strlen($types) . '/' . count($vals) . ')');
            return $fail('type_mismatch');
        }

        $ok = joma_exec($sql, $types, $vals);
        if (!$ok) {
            return array('accepted' => false, 'reason' => 'duplicate_or_db',
                         'id' => null, 'deferred_until' => null, 'group' => $group);
        }

        // شناسهٔ ردیف تازه: با UNIQUE(user_id, dedupe_key) یکتاست.
        // (mysqli_insert_id بعد از بستن استیتمنت در joma_exec قابل اعتماد نیست)
        $id = 0;
        try {
            if ($dedupe !== '') {
                $rr = joma_query_one(
                    'SELECT id FROM joma_ntf_items WHERE user_id = ? AND dedupe_key = ? LIMIT 1',
                    'is', array($user_id, $dedupe));
                if ($rr) $id = (int) $rr['id'];
            } else {
                $rr = joma_query_one(
                    'SELECT id FROM joma_ntf_items WHERE user_id = ? ORDER BY id DESC LIMIT 1',
                    'i', array($user_id));
                if ($rr) $id = (int) $rr['id'];
            }
        } catch (Throwable $e) { $id = 0; }

        /* ---------- عوارض جانبی ---------- */
        if ($kind === 'start.first_plan') {
            // S1 فقط یک‌بار در عمر — سابقهٔ دائمی (§۷.۷)
            ntf_s1_mark_sent($user_id, $now);
        }

        if (!$needsSend && $group === 'B') {
            ntf_eng_write($user_id, array(
                'quota_used'     => ntf_quota_used_live($user_id),
                'quota_week_key' => ntf_week_key(),
            ));
        }

        return array(
            'accepted' => true,
            'reason'   => null,
            'id'       => $id,
            'deferred_until' => ($pol['decision'] === 'DEFER' ? $scheduled : null),
            'group'    => $group,
        );

    } catch (Throwable $e) {
        @error_log('[JOMA NTF] emit error: ' . $e->getMessage());
        return $fail('exception');
    }
}

/**
 * آیا مقصد اعلان، یک مسیر داخلی امن است؟
 * هرگز اجازهٔ رفتن به دامنهٔ دیگر، javascript:، data: یا // نیست.
 * (جلوگیری از open redirect و XSS از طریق فیلد url)
 *
 * @param string $url
 * @return bool
 */
function ntf_is_safe_internal_url($url) {
    $url = trim((string) $url);
    if ($url === '') return false;
    if (strlen($url) > 255) return false;

    // طرح‌واره‌های خطرناک
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) return false;   // http:, javascript:, data:, mailto:
    if (substr($url, 0, 2) === '//') return false;                   // protocol-relative
    if (strpos($url, '\\') !== false) return false;                // backslash trick

    // فقط کاراکترهای بی‌خطر در مسیر
    if (!preg_match('#^[A-Za-z0-9._/?=&%+\-\#~]*$#', $url)) return false;

    return true;
}

/**
 * برش امن رشته.
 */
function ntf_clip($s, $len) {
    $s = (string) $s;
    if (function_exists('mb_substr') && function_exists('mb_strlen')) {
        if (mb_strlen($s, 'UTF-8') > $len) return mb_substr($s, 0, $len, 'UTF-8');
        return $s;
    }
    return (strlen($s) > $len) ? substr($s, 0, $len) : $s;
}

/* ================================================================= */
/* متن‌های پیش‌فرض درون‌برنامه (§۲۴)                                   */
/* ================================================================= */

function ntf_default_title($kind) {
    $t = array(
        'start.first_plan'          => 'آماده‌ای اولین برنامه‌ات را بسازی؟',
        'reminder.today_log'        => 'امروز چه کاری انجام دادی؟',
        'encourage.streak_break'    => 'چند روزی است اینجا نبودی',
        'encourage.streak_break_2'  => 'هر وقت خواستی برگردی، همین‌جا هستیم',
        'motivation.weekly'         => 'این هفته چه کردی؟',
        'progress.plan_ready'       => 'برنامه‌ات آماده است',
        'progress.report_ready'     => 'گزارشت آماده است',
        'message.companion'         => 'پیام تازه‌ای داری',
        'account.security'          => 'تغییر امنیتی در حساب',
        'system.notice'             => 'اطلاع‌رسانی جوما',
        'promo.offer'               => 'یک پیشنهاد برایت داریم',
    );
    return isset($t[$kind]) ? $t[$kind] : 'اعلان تازه';
}

function ntf_default_body($kind, $params = array()) {
    $b = array(
        'start.first_plan'         => 'یک برنامهٔ ماهانه، فقط چند دقیقه وقت می‌گیرد. بعدش هر روز فقط ثبت می‌کنی که چه کردی — بدون فشار، بدون قضاوت.',
        'reminder.today_log'       => 'حتی یک ثبت کوچک هم کافی است. هر وقت خواستی — بدون فشار.',
        'encourage.streak_break'   => 'بعضی روزها زندگی شلوغ می‌شود. اشکالی ندارد.',
        'encourage.streak_break_2' => 'هیچ چیزی از دست نرفته. هر وقت آماده بودی، از همان‌جا ادامه می‌دهیم.',
        'motivation.weekly'        => 'ثبت‌هایت را ببین — همان‌قدر که بوده، ارزش دارد.',
        'progress.plan_ready'      => 'برنامه‌ات نهایی شد. هر وقت خواستی شروع کن.',
        'progress.report_ready'    => 'گزارش این دوره آماده است.',
        'message.companion'        => 'یک پیام تازه از مشاورت داری.',
        'account.security'         => 'تغییری در امنیت حسابت ثبت شد. اگر خودت نبودی، همین حالا رمزت را عوض کن.',
        'system.notice'            => 'یک اطلاع‌رسانی کوتاه از جوما.',
        'promo.offer'              => 'یک بخش تازه در کتابخانه اضافه شده.',
    );
    return isset($b[$kind]) ? $b[$kind] : '';
}

/* ================================================================= */
/* حسابرسی مدیر (§۷.۵.۷)                                            */
/* ================================================================= */

/**
 * ثبت یک رویداد در لاگ حسابرسی. هرگز خطا نمی‌دهد.
 */
function ntf_admin_log($admin_id, $action, $campaign_id = 0, $target_type = '', $target_count = 0, $note = '') {
    if (store_mode() !== 'mysql') return false;
    try {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : '';
        return (bool) joma_exec(
            'INSERT INTO joma_ntf_admin_log
             (admin_user_id, action, campaign_id, target_type, target_count, note, ip, created_at)
             VALUES (?,?,?,?,?,?,?,?)',
            'isisisss',
            array((int) $admin_id, (string) $action, (int) $campaign_id,
                  (string) $target_type, (int) $target_count,
                  ntf_clip($note, 255), $ip, ntf_now())
        );
    } catch (Throwable $e) {
        return false;
    }
}
