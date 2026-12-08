<?php
/**
 * JOMA — کانال Web Push (فاز ۲)
 * =========================================================================
 * مرجع: JOMA-NOTIFICATION-ENGINE-ARCHITECTURE.md §۹.۳، §۳.۴، §۱۱.۳، §۱۱.۵
 *
 * چرا این فایل خودش پروتکل را پیاده کرده و از Composer استفاده نمی‌کند؟
 *   روی هاست اشتراکی Composer نیست. سند می‌گفت `vendor/` آماده را آپلود
 *   کنیم، ولی این کار یعنی: ۱) بستهٔ چند مگابایتی، ۲) کدی که نمی‌توان
 *   بازبینی کرد، ۳) وابستگی‌ای که با PHP هاست ممکن است نسازد.
 *   فقط چهار قطعهٔ رمزنگاری لازم است و PHP همه را دارد:
 *     · ECDH روی prime256v1       → openssl_pkey_derive
 *     · HKDF-SHA256 (RFC 5869)    → hash_hmac
 *     · aes-128-gcm (RFC 8291)    → openssl_encrypt
 *     · ES256 برای VAPID (RFC 8292)→ openssl_sign
 *
 * قواعد سخت این فایل:
 *   · هیچ کلید خصوصی‌ای هرگز چاپ/لاگ نمی‌شود.
 *   · نبود کلید یا نبود افزونه ⇒ Push خاموش، نه خطا. (fail-open برای سایت،
 *     fail-closed برای ارسال — یعنی هیچ‌وقت بدون VAPID چیزی نمی‌فرستیم.)
 *   · ۴۱۰/۴۰۴ ⇒ اشتراک همان‌جا مرده اعلام می‌شود (نه retry بی‌پایان).
 *   · In-App هیچ‌وقت به‌خاطر شکست Push لغو نمی‌شود.
 */

if (defined('JOMA_NTF_PUSH_LOADED')) return;
define('JOMA_NTF_PUSH_LOADED', 1);

/* ================================================================= */
/* ابزار پایه                                                         */
/* ================================================================= */

/** base64url بدون padding (RFC 7515 §۲). */
function ntf_b64u($bin) {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/** بازگشت base64url با تحمل padding. */
function ntf_b64u_dec($str) {
    $s = strtr((string) $str, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    $out = base64_decode($s, true);
    return $out === false ? '' : $out;
}

/** قرائت تنظیمات Push با پیش‌فرض امن. */
function ntf_push_cfg($key, $default = null) {
    $all = isset($GLOBALS['JOMA_NTF_PUSH']) && is_array($GLOBALS['JOMA_NTF_PUSH'])
        ? $GLOBALS['JOMA_NTF_PUSH'] : array();
    return array_key_exists($key, $all) ? $all[$key] : $default;
}

/**
 * بارگذاری کلیدهای VAPID از فایل مخفی.
 * فایل: <joma>/joma-notification-engine/config/notify_secrets.php
 * آن فایل هرگز در مخزن و هرگز در ZIP نیست — خودِ مالک یک بار می‌سازد.
 *
 * @return array|false ['public'=>b64u,'private'=>b64u,'subject'=>mailto:...]
 */
function ntf_vapid() {
    if (isset($GLOBALS['__ntf_vapid_cache'])) return $GLOBALS['__ntf_vapid_cache'];

    $path = defined('NTF_ENGINE_DIR')
        ? NTF_ENGINE_DIR . '/config/notify_secrets.php'
        : dirname(__DIR__) . '/config/notify_secrets.php';

    $v = false;
    if (is_file($path)) {
        try {
            $cfg = include $path;
            if (is_array($cfg)
                && !empty($cfg['vapid_public'])
                && !empty($cfg['vapid_private'])) {
                $v = array(
                    'public'  => (string) $cfg['vapid_public'],
                    'private' => (string) $cfg['vapid_private'],
                    'subject' => isset($cfg['vapid_subject'])
                        ? (string) $cfg['vapid_subject'] : 'mailto:admin@example.com',
                );
            }
        } catch (Throwable $e) {
            $v = false;
        }
    }

    $GLOBALS['__ntf_vapid_cache'] = $v;
    return $v;
}

/** آیا Push از نظر پیکربندی آماده است؟ (بدون بررسی کاربر) */
function ntf_push_ready() {
    if (!ntf_cfg('push_enabled', true)) return false;
    if (!function_exists('openssl_sign') || !function_exists('openssl_pkey_get_private')) return false;
    if (!in_array('aes-128-gcm', openssl_get_cipher_methods())) return false;
    $v = ntf_vapid();
    return ($v !== false);
}

/* ================================================================= */
/* رمزنگاری payload — RFC 8291 (aes128gcm)                            */
/* ================================================================= */

/** HKDF کامل (extract + expand) — RFC 5869. */
function ntf_hkdf($ikm, $salt, $info, $len = 32) {
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $okm = '';
    $t   = '';
    $n   = (int) ceil($len / 32);
    for ($i = 1; $i <= $n; $i++) {
        $t = hash_hmac('sha256', $t . $info . chr($i), $prk, true);
        $okm .= $t;
    }
    return substr($okm, 0, $len);
}

/**
 * ساخت بدنهٔ رمزشدهٔ Push طبق RFC 8291.
 *
 * ساختار خروجی (aes128gcm):
 *   salt(16) | rs(4, big-endian) | idlen(1) | keyid(65, کلید عمومی سرور) | ciphertext
 *
 * @param string $payload  متن JSON — نباید از ۳۰۵۲ بایت بیشتر شود
 * @param string $p256dh   کلید عمومی مرورگر (base64url، ۶۵ بایت خام)
 * @param string $auth     راز احراز مرورگر (base64url، ۱۶ بایت خام)
 * @return array|false     ['body'=>string,'salt'=>string,'server_pub'=>string] یا false
 */
function ntf_push_encrypt($payload, $p256dh, $auth) {
    $ua_pub = ntf_b64u_dec($p256dh);
    $auth_raw = ntf_b64u_dec($auth);
    if (strlen($ua_pub) !== 65 || $ua_pub[0] !== "\x04") return false;
    if (strlen($auth_raw) < 16) return false;

    /* ---- ۱) جفت‌کلید موقت سرور برای همین پیام ---- */
    // هر پیام کلید تازه می‌گیرد (RFC 8291 §۳.۲ — رازِ پیش‌رو).
    $as_priv = ntf_push_ephemeral_key();
    if (!$as_priv) return false;
    $as_det = @openssl_pkey_get_details($as_priv);
    if (!$as_det || !isset($as_det['ec']['x'], $as_det['ec']['y'])) return false;

    /* نقطهٔ فشرده‌نشده ۰x04 || X || Y — همان چیزی که مرورگر انتظار دارد */
    $as_pub = "\x04" . str_pad($as_det['ec']['x'], 32, "\x00", STR_PAD_LEFT)
                    . str_pad($as_det['ec']['y'], 32, "\x00", STR_PAD_LEFT);

    /* ---- ۲) ECDH با کلید عمومی مرورگر ---- */
    $ua_key = @openssl_pkey_get_public(ntf_push_pem_from_point($ua_pub));
    if (!$ua_key) return false;
    $ecdh = @openssl_pkey_derive($ua_key, $as_priv, 32);
    if (!is_string($ecdh) || strlen($ecdh) === 0) return false;

    /* ---- ۳) دو مرحله HKDF (RFC 8291 §۳.۴) ---- */
    // مرحله ۱: PRK_key = HKDF(auth_secret, ecdh_secret, "WebPush: info\0" || ua_pub || as_pub, 32)
    $key_info = "WebPush: info\x00" . $ua_pub . $as_pub;
    $ikm      = ntf_hkdf($ecdh, $auth_raw, $key_info, 32);

    $salt = random_bytes(16);
    // مرحله ۲: CEK و NONCE
    $cek   = ntf_hkdf($ikm, $salt, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = ntf_hkdf($ikm, $salt, "Content-Encoding: nonce\x00", 12);

    /* ---- ۴) padding: 0x02 یعنی «آخرین رکورد» (RFC 8188) ---- */
    $plain = $payload . "\x02";

    $tag = '';
    $ct = @openssl_encrypt($plain, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ct === false) return false;

    /* ---- ۵) چیدمان هدر aes128gcm ---- */
    $rs   = 4096;
    $body = $salt
          . pack('N', $rs)
          . chr(strlen($as_pub))
          . $as_pub
          . $ct . $tag;

    return array('body' => $body, 'salt' => $salt, 'server_pub' => $as_pub);
}

/**
 * ساخت جفت‌کلید موقت برای رمزنگاری یک پیام.
 *
 * چرا جدا شده؟ چون بعضی هاست‌های اشتراکی و محیط‌های آزمون به فایل
 * openssl.cnf دسترسی ندارند و openssl_pkey_new شکست می‌خورد. در آن حالت
 * فقط آزمون می‌تواند کلید از پیش ساخته تزریق کند (درز آزمون، نه مسیر تولید).
 *
 * @return resource|false
 */
function ntf_push_ephemeral_key() {
    if (function_exists('openssl_pkey_new')) {
        $k = @openssl_pkey_new(array(
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name'       => 'prime256v1',
        ));
        if ($k) return $k;
    }
    // درز آزمون — فقط اگر آزمون صریحاً کلید گذاشته باشد
    if (!empty($GLOBALS['__ntf_push_test_priv_pem'])) {
        $k = @openssl_pkey_get_private($GLOBALS['__ntf_push_test_priv_pem']);
        if ($k) return $k;
    }
    return false;
}

/**
 * تبدیل نقطهٔ خام EC (۰x04||X||Y) به PEM عمومی.
 * openssl_pkey_get_public فقط PEM/DER می‌پذیرد، نه نقطهٔ خام.
 */
function ntf_push_pem_from_point($point) {
    // ساختار SubjectPublicKeyInfo برای prime256v1 — ثابت و کوتاه
    $der = "\x30\x59"
         . "\x30\x13"
         . "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01"   // id-ecPublicKey
         . "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07" // prime256v1
         . "\x03\x42\x00" . $point;
    return "-----BEGIN PUBLIC KEY-----\n"
         . chunk_split(base64_encode($der), 64, "\n")
         . "-----END PUBLIC KEY-----\n";
}

/* ================================================================= */
/* VAPID — RFC 8292                                                   */
/* ================================================================= */

/**
 * ساخت هدر Authorization برای یک endpoint مشخص.
 * امضای ES256 روی «origin + exp»، با کلید خصوصی VAPID.
 *
 * @return string|false مثلاً: "vapid t=eyJ...,k=BFg..."
 */
function ntf_vapid_header($endpoint) {
    $v = ntf_vapid();
    if ($v === false) return false;

    $parts = @parse_url($endpoint);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return false;
    $origin = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

    $exp = time() + (int) ntf_push_cfg('vapid_ttl', 12 * 3600);

    $header  = ntf_b64u(json_encode(array('typ' => 'JWT', 'alg' => 'ES256')));
    $claims  = ntf_b64u(json_encode(array('aud' => $origin, 'exp' => $exp, 'sub' => $v['subject'])));
    $signing = $header . '.' . $claims;

    $priv = ntf_vapid_private_pem($v['private']);
    if ($priv === false) return false;
    $key = @openssl_pkey_get_private($priv);
    if (!$key) return false;

    $sig_der = '';
    if (!@openssl_sign($signing, $sig_der, $key, OPENSSL_ALGO_SHA256)) return false;

    // DER → JOSE (r||s). امضای ES256 در JOSE باید 64 بایت خام باشد.
    $raw = ntf_push_der_to_jose($sig_der);
    if ($raw === false) return false;

    return 'vapid t=' . $signing . '.' . ntf_b64u($raw) . ',k=' . $v['public'];
}

/**
 * تبدیل کلید خصوصی VAPID (base64url از d خام) به PEM.
 *
 * چرا PEM دستی می‌سازیم؟ چون openssl_pkey_new روی بعضی هاست‌ها (و در
 * سندباکس ما) به openssl.cnf دسترسی ندارد و شکست می‌خورد. از d خام،
 * ساختار PKCS#8 استاندارد را خودمان می‌سازیم — بدون فایل پیکربندی.
 *
 * هر طول با ترکیب بایت‌ها حساب می‌شود، نه با جمع دستی — چون یک عدد
 * اشتباه در ASN.1 یعنی کلید خوانده نمی‌شود.
 */
function ntf_vapid_private_pem($d_b64u) {
    $d = ntf_b64u_dec($d_b64u);
    if (strlen($d) !== 32) return false;

    // نقطهٔ عمومی اختیاری است؛ OpenSSL خودش از d حسابش می‌کند.
    // (اگر این‌جا نباشد، حلقهٔ بازگشتی هم پیش نمی‌آید.)
    $pub = false;

    // ECPrivateKey ::= SEQUENCE { version, privateKey, [0] curve, [1] publicKey OPTIONAL }
    $body = ntf_der_tlv(0x02, "\x01")                       // version = 1
          . ntf_der_tlv(0x04, $d)                            // privateKey
          . ntf_der_tlv(0xa0, ntf_der_tlv(0x06, NTF_OID_P256));  // [0] curve

    if ($pub !== false) {
        // [1] publicKey BIT STRING (۰ بایت padding + نقطهٔ ۶۵ بایتی)
        $body .= ntf_der_tlv(0xa1, ntf_der_tlv(0x03, "\x00" . $pub));
    }

    $ec = ntf_der_tlv(0x30, $body);

    // PrivateKeyInfo ::= SEQUENCE { version, AlgorithmIdentifier, privateKey }
    $alg = ntf_der_tlv(0x30,
             ntf_der_tlv(0x06, NTF_OID_EC_PUBKEY)
           . ntf_der_tlv(0x06, NTF_OID_P256));

    $pkcs8 = ntf_der_tlv(0x30, ntf_der_tlv(0x02, "\x00") . $alg . ntf_der_tlv(0x04, $ec));

    return "-----BEGIN PRIVATE KEY-----\n"
         . chunk_split(base64_encode($pkcs8), 64, "\n")
         . "-----END PRIVATE KEY-----\n";
}

/* شناسه‌های استاندارد ASN.1 (DER محتوای OID، بدون تگ و طول) */
if (!defined('NTF_OID_EC_PUBKEY')) define('NTF_OID_EC_PUBKEY', "\x2a\x86\x48\xce\x3d\x02\x01");
if (!defined('NTF_OID_P256'))      define('NTF_OID_P256',      "\x2a\x86\x48\xce\x3d\x03\x01\x07");

/** ساخت یک TLV در DER: تگ، طول، مقدار. */
function ntf_der_tlv($tag, $value) {
    return chr($tag) . ntf_push_len(strlen($value)) . $value;
}

/**
 * طول DER — فرم کوتاه و بلند (X.690 §۸.۱.۳).
 * مثال: ۱۲۲ → 0x7A · ۲۴۱ → 0x81 0xF1
 */
function ntf_push_len($n) {
    $n = (int) $n;
    if ($n < 0x80) return chr($n);
    $out = '';
    while ($n > 0) { $out = chr($n & 0xff) . $out; $n >>= 8; }
    return chr(0x80 | strlen($out)) . $out;
}

/** کلید عمومی VAPID را از کلید خصوصی حساب می‌کند (نقطهٔ ۰x04||X||Y). */
function ntf_vapid_public_point($d_b64u) {
    $d = ntf_b64u_dec($d_b64u);
    if (strlen($d) !== 32) return false;

    $k = @openssl_pkey_get_private(ntf_vapid_private_pem($d_b64u));
    if (!$k) return false;
    $det = @openssl_pkey_get_details($k);
    if (!$det || !isset($det['ec']['x'], $det['ec']['y'])) return false;

    return "\x04" . str_pad($det['ec']['x'], 32, "\x00", STR_PAD_LEFT)
                  . str_pad($det['ec']['y'], 32, "\x00", STR_PAD_LEFT);
}

/** DER (SEQUENCE of r,s) → 64 بایت r||s. */
function ntf_push_der_to_jose($der) {
    $len = strlen($der);
    if ($len < 8 || $der[0] !== "\x30") return false;

    $i = 2;
    if (ord($der[1]) & 0x80) {
        $i = 2 + (ord($der[1]) & 0x7f);
    }
    if ($i >= $len || $der[$i] !== "\x02") return false;
    $rlen = ord($der[$i + 1]);
    $r = substr($der, $i + 2, $rlen);

    $j = $i + 2 + $rlen;
    if ($j >= $len || $der[$j] !== "\x02") return false;
    $slen = ord($der[$j + 1]);
    $s = substr($der, $j + 2, $slen);

    $r = ltrim($r, "\x00");
    $s = ltrim($s, "\x00");
    if (strlen($r) > 32 || strlen($s) > 32) return false;

    return str_pad($r, 32, "\x00", STR_PAD_LEFT)
         . str_pad($s, 32, "\x00", STR_PAD_LEFT);
}

/* ================================================================= */
/* ارسال به سرویس Push                                                */
/* ================================================================= */

/**
 * ارسال یک پیام به یک اشتراک.
 *
 * @param array $sub  ردیف joma_ntf_subscriptions
 * @param array $msg  ['title','body','url','tag','icon','badge']
 * @return array ['result'=>'ok'|'gone'|'retry'|'fail','http'=>int,'error'=>'']
 */
function ntf_push_send_one($sub, $msg) {
    $endpoint = isset($sub['endpoint']) ? (string) $sub['endpoint'] : '';
    if ($endpoint === '' || strpos($endpoint, 'https://') !== 0) {
        return array('result' => 'fail', 'http' => 0, 'error' => 'bad_endpoint');
    }

    $auth = ntf_vapid_header($endpoint);
    if ($auth === false) {
        return array('result' => 'fail', 'http' => 0, 'error' => 'no_vapid');
    }

    // payload کوچک و بی‌خطر نگه داشته می‌شود (§۱۶.۲)
    $payload = json_encode(array(
        'title' => ntf_clip((string) $msg['title'], 120),
        'body'  => ntf_clip((string) $msg['body'], 300),
        'url'   => ntf_clip((string) $msg['url'], 255),
        'tag'   => ntf_clip((string) $msg['tag'], 64),
        'icon'  => isset($msg['icon']) ? (string) $msg['icon'] : '',
        'badge' => isset($msg['badge']) ? (string) $msg['badge'] : '',
        /*
         * تصویر بزرگ اعلان (صفحهٔ قفل).
         * فقط کروم اندروید آن را نشان می‌دهد؛ بقیهٔ مرورگرها بی‌صدا
         * نادیده می‌گیرند و اعلان عادی نمایش داده می‌شود — نه خطا.
         * فیلد فقط وقتی فرستاده می‌شود که مقدار داشته باشد، تا payload
         * بی‌جهت بزرگ نشود (سقف ۳۰۵۲ بایت).
         */
        'id'    => isset($msg['id']) ? (int) $msg['id'] : 0,
    ), JSON_UNESCAPED_UNICODE);

    // image بعد از ساخت آرایه اضافه می‌شود تا کلید خالی در payload نباشد
    if (!empty($msg['image'])) {
        $payload = substr($payload, 0, -1)
                 . ',"image":' . json_encode((string) $msg['image'], JSON_UNESCAPED_UNICODE) . '}';
    }

    if (strlen($payload) > 3052) {
        return array('result' => 'fail', 'http' => 0, 'error' => 'payload_too_big');
    }

    $enc = ntf_push_encrypt($payload, (string) $sub['p256dh'], (string) $sub['auth']);
    if ($enc === false) {
        return array('result' => 'fail', 'http' => 0, 'error' => 'encrypt_failed');
    }

    $headers = array(
        'Authorization: ' . $auth,
        'Content-Encoding: aes128gcm',
        'Content-Type: application/octet-stream',
        'TTL: ' . (int) ntf_push_cfg('ttl', 2419200),
        'Urgency: ' . (string) ntf_push_cfg('urgency', 'normal'),
        'Content-Length: ' . strlen($enc['body']),
    );

    if (!function_exists('curl_init')) {
        return array('result' => 'fail', 'http' => 0, 'error' => 'no_curl');
    }

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, array(
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $enc['body'],
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_TIMEOUT        => (int) ntf_push_cfg('timeout', 10),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ));
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);

    /* ---- تفسیر پاسخ (§۹.۳) ---- */
    if ($code === 201 || $code === 200 || $code === 202) {
        return array('result' => 'ok', 'http' => $code, 'error' => '');
    }
    if ($code === 404 || $code === 410) {
        // اشتراک مرده — برای همیشه
        return array('result' => 'gone', 'http' => $code, 'error' => 'subscription_gone');
    }
    if ($code === 429) {
        return array('result' => 'retry', 'http' => $code, 'error' => 'rate_limited');
    }
    if ($code >= 500 || $code === 0) {
        return array('result' => 'retry', 'http' => $code,
                     'error' => $cerr !== '' ? ntf_clip($cerr, 200) : 'server_error');
    }
    if ($code === 401 || $code === 403) {
        // VAPID نادرست — تلاش دوباره فایده ندارد
        return array('result' => 'fail', 'http' => $code, 'error' => 'vapid_rejected');
    }
    return array('result' => 'fail', 'http' => $code, 'error' => 'http_' . $code);
}

/* ================================================================= */
/* اشتراک‌ها                                                          */
/* ================================================================= */

/**
 * ذخیرهٔ اشتراک یک دستگاه برای یک کاربر.
 * همان endpoint دوباره ⇒ فقط به‌روزرسانی (نه ردیف تازه).
 * همان دستگاه با endpoint تازه ⇒ اشتراک قبلی همان دستگاه بازنشسته می‌شود.
 *
 * @return array ['ok'=>bool,'id'=>int,'error'=>'']
 */
function ntf_push_subscribe($user_id, $endpoint, $p256dh, $auth, $ua = '') {
    $user_id  = (int) $user_id;
    $endpoint = trim((string) $endpoint);
    $p256dh   = trim((string) $p256dh);
    $auth     = trim((string) $auth);
    $ua       = ntf_clip((string) $ua, 255);

    if ($user_id <= 0)                                    return array('ok' => false, 'id' => 0, 'error' => 'bad_user');
    if (strpos($endpoint, 'https://') !== 0 || strlen($endpoint) > 500)
                                                          return array('ok' => false, 'id' => 0, 'error' => 'bad_endpoint');
    if (strlen($p256dh) < 40 || strlen($p256dh) > 255)     return array('ok' => false, 'id' => 0, 'error' => 'bad_p256dh');
    if (strlen($auth) < 8 || strlen($auth) > 64)          return array('ok' => false, 'id' => 0, 'error' => 'bad_auth');

    // سقف دستگاه برای هر کاربر (جلوگیری از رشد بی‌پایان)
    $max = (int) ntf_push_cfg('max_subscriptions_per_user', 5);

    $hash   = hash('sha256', $endpoint);
    $uaHash = substr(md5($ua), 0, 32);
    $now    = ntf_now();

    try {
        $existing = joma_query_one(
            'SELECT id, user_id, status FROM joma_ntf_subscriptions WHERE endpoint_hash = ? LIMIT 1',
            's', array($hash));

        if ($existing) {
            // همان endpoint — اگر مال کاربر دیگری است، مالکیت منتقل نمی‌شود
            if ((int) $existing['user_id'] !== $user_id) {
                return array('ok' => false, 'id' => 0, 'error' => 'endpoint_owned');
            }
            joma_exec(
                "UPDATE joma_ntf_subscriptions
                    SET p256dh = ?, auth = ?, user_agent = ?, ua_hash = ?,
                        status = 'ACTIVE', revoked_at = NULL, fail_count = 0,
                        last_seen_at = ?
                  WHERE id = ?",
                'sssssi',
                array($p256dh, $auth, $ua, $uaHash, $now, (int) $existing['id']));
            return array('ok' => true, 'id' => (int) $existing['id'], 'error' => '');
        }

        // همین دستگاه ولی endpoint تازه (مرورگر اشتراک را نو کرده)
        if ($uaHash !== '') {
            try {
                joma_exec(
                    "UPDATE joma_ntf_subscriptions
                        SET status = 'REVOKED', revoked_at = ?
                      WHERE user_id = ? AND ua_hash = ? AND status = 'ACTIVE'",
                    'sis', array($now, $user_id, $uaHash));
            } catch (Throwable $e) {}
        }

        // سقف: قدیمی‌ترین‌ها را بازنشسته کن
        try {
            $cnt = joma_query_one(
                "SELECT COUNT(*) AS c FROM joma_ntf_subscriptions
                  WHERE user_id = ? AND status = 'ACTIVE'", 'i', array($user_id));
            $active = $cnt ? (int) $cnt['c'] : 0;
            if ($max > 0 && $active >= $max) {
                joma_exec(
                    "UPDATE joma_ntf_subscriptions
                        SET status = 'REVOKED', revoked_at = ?
                      WHERE user_id = ? AND status = 'ACTIVE'
                      ORDER BY COALESCE(last_seen_at, created_at) ASC
                      LIMIT ?",
                    'sii', array($now, $user_id, $active - $max + 1));
            }
        } catch (Throwable $e) {}

        joma_exec(
            'INSERT INTO joma_ntf_subscriptions
             (user_id, endpoint_hash, endpoint, p256dh, auth, ua_hash, device_label,
              user_agent, status, fail_count, created_at, last_seen_at)
             VALUES (?,?,?,?,?,?,?,?,?,0,?,?)',
            'issssssssss',
            array($user_id, $hash, $endpoint, $p256dh, $auth, $uaHash,
                  ntf_push_device_label($ua), $ua, 'ACTIVE', $now, $now));

        $row = joma_query_one(
            'SELECT id FROM joma_ntf_subscriptions WHERE endpoint_hash = ? LIMIT 1',
            's', array($hash));
        return array('ok' => true, 'id' => $row ? (int) $row['id'] : 0, 'error' => '');

    } catch (Throwable $e) {
        @error_log('[JOMA NTF] subscribe: ' . $e->getMessage());
        return array('ok' => false, 'id' => 0, 'error' => 'db_error');
    }
}

/** برچسب خوانا برای دستگاه — فقط برای نمایش به خود کاربر. */
function ntf_push_device_label($ua) {
    $ua = (string) $ua;
    if (stripos($ua, 'iPhone') !== false)      return 'آیفون';
    if (stripos($ua, 'iPad') !== false)        return 'آیپد';
    if (stripos($ua, 'Android') !== false)     return 'اندروید';
    if (stripos($ua, 'Windows') !== false)     return 'ویندوز';
    if (stripos($ua, 'Macintosh') !== false)   return 'مک';
    if (stripos($ua, 'Linux') !== false)       return 'لینوکس';
    return 'مرورگر';
}

/** لغو اشتراک (کاربر خودش خاموش می‌کند). */
function ntf_push_unsubscribe($user_id, $endpoint = '', $all = false) {
    $user_id = (int) $user_id;
    $now = ntf_now();
    try {
        if ($all) {
            joma_exec(
                "UPDATE joma_ntf_subscriptions SET status='REVOKED', revoked_at=?
                  WHERE user_id=? AND status='ACTIVE'",
                'si', array($now, $user_id));
        } elseif ($endpoint !== '') {
            joma_exec(
                "UPDATE joma_ntf_subscriptions SET status='REVOKED', revoked_at=?
                  WHERE user_id=? AND endpoint_hash=? AND status='ACTIVE'",
                'sis', array($now, $user_id, hash('sha256', (string) $endpoint)));
        }
        return true;
    } catch (Throwable $e) { return false; }
}

/** اشتراک‌های فعال یک کاربر. */
function ntf_push_subs_of($user_id) {
    try {
        $rows = joma_query(
            "SELECT * FROM joma_ntf_subscriptions
              WHERE user_id = ? AND status = 'ACTIVE'
              ORDER BY COALESCE(last_seen_at, created_at) DESC",
            'i', array((int) $user_id));
        return is_array($rows) ? $rows : array();
    } catch (Throwable $e) { return array(); }
}

/** شمارش اشتراک فعال — برای صفحهٔ تنظیمات. */
function ntf_push_active_count($user_id) {
    try {
        $r = joma_query_one(
            "SELECT COUNT(*) AS c FROM joma_ntf_subscriptions
              WHERE user_id = ? AND status = 'ACTIVE'", 'i', array((int) $user_id));
        return $r ? (int) $r['c'] : 0;
    } catch (Throwable $e) { return 0; }
}

/** ثبت «مرده» پس از ۴۱۰/۴۰۴. */
function ntf_push_mark_gone($sub_id, $reason = 'gone') {
    try {
        joma_exec(
            "UPDATE joma_ntf_subscriptions
                SET status='REVOKED', revoked_at=?, fail_count=fail_count+1
              WHERE id=?",
            'si', array(ntf_now(), (int) $sub_id));
        @error_log('[JOMA NTF] subscription revoked: #' . (int) $sub_id . ' (' . $reason . ')');
    } catch (Throwable $e) {}
}

/** افزایش شمارندهٔ خطای موقت. */
function ntf_push_bump_fail($sub_id) {
    try {
        joma_exec(
            'UPDATE joma_ntf_subscriptions SET fail_count = fail_count + 1 WHERE id = ?',
            'i', array((int) $sub_id));
        // چند خطای پشت‌سرهم ⇒ مرده فرض می‌شود
        $max = (int) ntf_push_cfg('max_fail_count', 5);
        $r = joma_query_one(
            'SELECT fail_count FROM joma_ntf_subscriptions WHERE id = ?', 'i', array((int) $sub_id));
        if ($r && (int) $r['fail_count'] >= $max) {
            ntf_push_mark_gone($sub_id, 'too_many_failures');
        }
    } catch (Throwable $e) {}
}

/* ================================================================= */
/* نقطهٔ ورود worker — همان چیزی که notify_worker صدا می‌زند          */
/* ================================================================= */

/**
 * @param array $item ردیف joma_ntf_items
 * @return array ['state'=>'ok'|'retry'|'fail','delivered'=>int]
 *
 * معنی state (مطابق §۹.۱):
 *   · هیچ اشتراکی نبود        → ok با delivered=0  (کاربر Push را روشن نکرده؛
 *                                این خطا نیست، In-App کافی است)
 *   · همه رفتند               → ok
 *   · بعضی رفتند، بعضی خطا    → ok (PARTIAL در لایهٔ بالاتر)
 *   · هیچ‌کدام نرفت، خطا موقت  → retry
 *   · هیچ‌کدام نرفت، خطای قطعی → fail
 */
function ntf_push_send($item) {
    if (!ntf_push_ready()) {
        return array('state' => 'ok', 'delivered' => 0);
    }

    $user_id = isset($item['user_id']) ? (int) $item['user_id'] : 0;
    $subs = ntf_push_subs_of($user_id);
    if (empty($subs)) {
        return array('state' => 'ok', 'delivered' => 0);
    }

    // ساعات سکوت: اگر پیام در پنجرهٔ سکوت است، به Push نمی‌رود.
    // در-App ثبت شده و می‌ماند؛ صبح همان را می‌بیند.
    $priority = isset($item['priority']) ? (int) $item['priority'] : 0;
    if (ntf_in_quiet_hours($priority >= 5)) {
        @error_log('[JOMA NTF] push skipped (quiet hours) item=#' . (int) $item['id']);
        return array('state' => 'ok', 'delivered' => 0);
    }

    $msg = ntf_push_payload_for($item);

    $ok = 0; $gone = 0; $retry = 0; $fail = 0;
    $maxParallel = max(1, (int) ntf_push_cfg('max_parallel', 5));
    $pauseUs     = max(0, (int) ntf_push_cfg('pause_us', 50000));

    foreach ($subs as $i => $sub) {
        if ($i > 0 && $pauseUs > 0) usleep($pauseUs);

        $r = ntf_push_send_one($sub, $msg);
        $sid = (int) $sub['id'];

        switch ($r['result']) {
            case 'ok':
                $ok++;
                try {
                    joma_exec('UPDATE joma_ntf_subscriptions SET last_seen_at = ? WHERE id = ?',
                        'si', array(ntf_now(), $sid));
                } catch (Throwable $e) {}
                break;

            case 'gone':
                $gone++;
                ntf_push_mark_gone($sid, 'http_' . $r['http']);
                break;

            case 'retry':
                $retry++;
                ntf_push_bump_fail($sid);
                break;

            default:
                $fail++;
                break;
        }

        // ثبت نتیجه در لاگ تحویل (§۱۱.۵) — امضای موجود، بدون ستون اشتراک
        ntf_delivery_log(
            (int) $item['id'], $user_id, 'push',
            ($r['result'] === 'ok' ? 'OK' : ($r['result'] === 'gone' ? 'GONE' : 'FAILED')),
            (int) $r['http'], (string) $r['error'], 1, null
        );
    }

    if ($ok > 0) {
        return array('state' => 'ok', 'delivered' => $ok);
    }
    if ($retry > 0) {
        return array('state' => 'retry', 'delivered' => 0);
    }
    if ($gone > 0 && $fail === 0 && $retry === 0) {
        // همهٔ اشتراک‌ها مرده بودند ⇒ خطای دائمی نیست، فقط Push ممکن نیست
        return array('state' => 'ok', 'delivered' => 0);
    }
    return array('state' => 'fail', 'delivered' => 0);
}

/**
 * ساخت payload از یک ردیف اعلان.
 * متن کاتالوگ اولویت دارد (§۱۶.۲: متن ثابت، بدون دادهٔ حساس).
 */
function ntf_push_payload_for($item) {
    $kind = (string) $item['kind'];
    $safe = ntf_safe_outbound($kind);
    $text = isset($safe['body']) ? (string) $safe['body'] : '';

    $title = 'جوما';
    $body  = $text !== '' ? $text : ntf_clip((string) $item['body'], 180);

    // پیام شخصی مدیر: عنوان دلخواه مجاز است، ولی متن بدنه کوتاه می‌شود
    if (in_array($kind, array('message.companion', 'system.notice'), true)
        && trim((string) $item['title']) !== '') {
        $title = ntf_clip((string) $item['title'], 60);
    }

    /*
     * مقصد کلیک.
     *
     * پیام‌های hammasir فقط وقتی مسیر دارند که ماژول هم‌مسیر روی سایت
     * فعال باشد؛ وگرنه router کاربر را بی‌صدا به «خانه» می‌اندازد و
     * کلیک اعلان بی‌اثر می‌شود. پس:
     *   · برای پیام شخصی مدیر → مرکز اعلان (همیشه هست، پیام همان‌جا هست)
     *   · برای بقیه → مسیر کاتالوگ، اگر خالی بود مرکز اعلان
     */
    $url = (string) $item['url'];

    $isPanelMessage = (isset($item['source_type']) && (string) $item['source_type'] === 'admin');
    if ($isPanelMessage && ($url === '' || strpos($url, 'p=hammasir') !== false)) {
        $url = 'index.php?p=notifications';
    }
    if ($url === '') $url = 'index.php?p=notifications';

    /*
     * تصویر: آدرس مطلق لازم است.
     * ستون icon یا نام فایل است (img_xxx.jpg) یا خالی.
     * اگر سرور نتواند آدرس مطلق بسازد، تصویر حذف می‌شود ولی پیام
     * همیشه می‌رود — تصویر هرگز نباید باعث از دست رفتن پیام شود.
     */
    $image = '';
    $iconCol = isset($item['icon']) ? (string) $item['icon'] : '';
    if ($iconCol !== '' && function_exists('ntf_img_abs_url')) {
        try {
            $cand = ntf_img_abs_url($iconCol);
            if ($cand !== '' && strlen($cand) <= 500) $image = $cand;
        } catch (Throwable $e) { $image = ''; }
    }

    return array(
        'title' => $title,
        'body'  => $body,
        'url'   => $url,
        'image' => $image,
        'tag'   => 'ntf-' . (int) $item['id'],
        'id'    => (int) $item['id'],
        'icon'  => (string) ntf_push_cfg('icon', ''),
        'badge' => (string) ntf_push_cfg('badge', ''),
    );
}

/* ================================================================= */
/* ساخت جفت‌کلید VAPID (یک‌بار برای همیشه)                             */
/* ================================================================= */

/**
 * ساخت جفت‌کلید VAPID و برگرداندن آن به شکل base64url.
 *
 * @return array|false ['public'=>b64u(۶۵ بایت), 'private'=>b64u(۳۲ بایت), 'subject'=>...]
 *
 * نکته: اگر openssl_pkey_new روی هاست کار نکند (بعضی هاست‌ها به
 * openssl.cnf دسترسی ندارند)، از محاسبهٔ نقطه‌ای روی منحنی استفاده
 * می‌کنیم. هر دو مسیر خروجی یکسان می‌دهند.
 */
function ntf_push_generate_vapid_keys() {
    $d = '';

    // مسیر ۱: openssl
    if (function_exists('openssl_pkey_new')) {
        $k = @openssl_pkey_new(array(
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name'       => 'prime256v1',
        ));
        if ($k) {
            $det = @openssl_pkey_get_details($k);
            if ($det && isset($det['ec']['d'])) {
                $d = $det['ec']['d'];
                $d = str_pad($d, 32, "\x00", STR_PAD_LEFT);
            }
        }
    }

    // مسیر ۲: محاسبهٔ خالص PHP (بدون openssl_pkey_new)
    if (strlen($d) !== 32) {
        $d = ntf_push_random_scalar();
    }
    if (strlen($d) !== 32) return false;

    $d_b64u = ntf_b64u($d);
    $pub = ntf_vapid_public_point($d_b64u);
    if ($pub === false) return false;

    // موضوع VAPID — از دامنهٔ همین سایت ساخته می‌شود
    $host = '';
    if (!empty($_SERVER['HTTP_HOST'])) {
        $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) $_SERVER['HTTP_HOST']);
    }
    if ($host === '' && function_exists('joma_url')) {
        $h = @parse_url(joma_url('index.php'));
        if ($h && !empty($h['host'])) $host = $h['host'];
    }
    if ($host === '') $host = 'localhost';

    return array(
        'public'  => ntf_b64u($pub),
        'private' => $d_b64u,
        'subject' => $host,
    );
}

/**
 * یک عدد تصادفی معتبر روی منحنی P-256 (کمتر از n).
 * از random_bytes استفاده می‌کند؛ اگر آن نبود، fallback می‌سازد.
 */
function ntf_push_random_scalar() {
    // مرتبهٔ منحنی P-256
    $n = hex2bin('ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551');

    for ($try = 0; $try < 16; $try++) {
        try {
            $r = random_bytes(32);
        } catch (Throwable $e) {
            if (function_exists('openssl_random_pseudo_bytes')) {
                $r = openssl_random_pseudo_bytes(32);
            } else {
                return '';
            }
        }
        if (strlen($r) !== 32) return '';
        // باید در بازهٔ [1, n-1] باشد
        if (ntf_push_cmp($r, $n) < 0 && trim($r, "\x00") !== '') {
            return $r;
        }
    }
    return '';
}

/** مقایسهٔ دو رشتهٔ بایتی با طول برابر (big-endian). */
function ntf_push_cmp($a, $b) {
    $la = strlen($a); $lb = strlen($b);
    if ($la !== $lb) return $la < $lb ? -1 : 1;
    for ($i = 0; $i < $la; $i++) {
        $ca = ord($a[$i]); $cb = ord($b[$i]);
        if ($ca !== $cb) return $ca < $cb ? -1 : 1;
    }
    return 0;
}
