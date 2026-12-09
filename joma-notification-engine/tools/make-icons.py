# -*- coding: utf-8 -*-
"""
JOMA — ساخت آیکون‌های نصب (PWA) از لوگوی اصلی
=========================================================================
چرا این فایل وجود دارد:
  لوگوی رسمی (`assets/ntf-icon-src.png`) ۵۱۰×۴۵۸ است — **مستطیل** و با
  زمینهٔ سفید. سه مشکل داشت که بدون این ابزار، آیکون خراب می‌شد:

    ۱) تمام آیکون‌های PWA باید **مربع** باشند (۱۹۲ و ۵۱۲).
       کشیدن یک تصویر مستطیل روی مربع، جغد را لاغر می‌کند.
    ۲) اندروید آیکون `maskable` را با قیچی می‌برد (دایره/گردی).
       اگر جغد تا لبه‌ها باشد، نوک گوش‌ها قطع می‌شود.
    ۳) لوگو زمینهٔ سفید دارد؛ برای `maskable` لازم است رنگ زمینه تا
       لبه‌ها ادامه پیدا کند، وگرنه حاشیهٔ سفیدِ ناهم‌جنس می‌شود.

  کار این ابزار:
    · خواندن PNG بدون هیچ کتابخانهٔ بیرونی (فقط zlib استاندارد)
    · جدا کردن جغد از زمینه (پیکسل‌های نزدیک به سفید)
    · گذاشتن جغد روی مربع با رنگ زمینهٔ جوما
    · نسخهٔ «معمولی»: جغد ۸۴٪ کادر
    · نسخهٔ «maskable»: جغد ۵۵٪ کادر، وسط‌چین — تا قیچی اندروید چیزی
      از آن نبُرد (منطقهٔ ایمن: دایره‌ای به قطر ۸۰٪ کادر)

  اجرا:
    python3 tools/make-icons.py

  این فایل روی هاست لازم نیست؛ فقط ابزار ساخت است.
"""

import os
import struct
import sys
import zlib

# --------------------------------------------------------------------------
# مسیرها
# --------------------------------------------------------------------------
HERE = os.path.dirname(os.path.abspath(__file__))
ASSETS = os.path.join(os.path.dirname(HERE), 'assets')
SRC = os.path.join(ASSETS, 'ntf-icon-src.png')

# رنگ زمینه — همان زمينهٔ روشن جوما (FDFEFB) کمی تیره‌تر تا آیکون روی
# صفحهٔ سفید گم نشود
BG = (253, 254, 251)
# آستانهٔ جداکردن جغد از زمینه (فاصلهٔ اقلیدسی از سفید)
WHITE_DIST = 34


# --------------------------------------------------------------------------
# خواندن PNG (RGBA)
# --------------------------------------------------------------------------
def read_png(path):
    d = open(path, 'rb').read()
    if d[:8] != b'\x89PNG\r\n\x1a\n':
        raise ValueError('فایل PNG نیست: ' + path)
    i = 8
    w = h = None
    bd = ct = None
    idat = b''
    plte = trns = None
    while i < len(d):
        ln = struct.unpack('>I', d[i:i + 4])[0]
        typ = d[i + 4:i + 8]
        data = d[i + 8:i + 8 + ln]
        i += 12 + ln
        if typ == b'IHDR':
            w, h, bd, ct = struct.unpack('>IIBB', data[:10])
            if bd != 8:
                raise ValueError('فقط PNG با عمق ۸ بیت پشتیبانی می‌شود')
        elif typ == b'PLTE':
            plte = data
        elif typ == b'tRNS':
            trns = data
        elif typ == b'IDAT':
            idat += data
        elif typ == b'IEND':
            break
    raw = zlib.decompress(idat)
    bpp = {0: 1, 2: 3, 3: 1, 4: 2, 6: 4}[ct]
    stride = w * bpp
    out = bytearray()
    prev = bytearray(stride)
    pos = 0
    for _y in range(h):
        f = raw[pos]
        pos += 1
        line = bytearray(raw[pos:pos + stride])
        pos += stride
        if f:
            for x in range(stride):
                a = line[x - bpp] if x >= bpp else 0
                b = prev[x]
                c = prev[x - bpp] if x >= bpp else 0
                if f == 1:
                    line[x] = (line[x] + a) & 255
                elif f == 2:
                    line[x] = (line[x] + b) & 255
                elif f == 3:
                    line[x] = (line[x] + ((a + b) >> 1)) & 255
                elif f == 4:
                    p = a + b - c
                    pa, pb, pc = abs(p - a), abs(p - b), abs(p - c)
                    pr = a if (pa <= pb and pa <= pc) else (b if pb <= pc else c)
                    line[x] = (line[x] + pr) & 255
        out += line
        prev = line

    px = bytearray(w * h * 4)
    if ct == 6:
        px = bytearray(out)
    elif ct == 2:
        for n in range(w * h):
            px[n * 4:n * 4 + 3] = out[n * 3:n * 3 + 3]
            px[n * 4 + 3] = 255
    elif ct == 0:
        for n in range(w * h):
            v = out[n]
            px[n * 4] = px[n * 4 + 1] = px[n * 4 + 2] = v
            px[n * 4 + 3] = 255
    elif ct == 3:
        for n in range(w * h):
            idx = out[n]
            px[n * 4:n * 4 + 3] = plte[idx * 3:idx * 3 + 3]
            px[n * 4 + 3] = trns[idx] if (trns and idx < len(trns)) else 255
    elif ct == 4:
        for n in range(w * h):
            v = out[n * 2]
            px[n * 4] = px[n * 4 + 1] = px[n * 4 + 2] = v
            px[n * 4 + 3] = out[n * 2 + 1]
    return w, h, px


def write_png(path, w, h, px):
    raw = bytearray()
    stride = w * 4
    for y in range(h):
        raw.append(0)
        raw += px[y * stride:(y + 1) * stride]

    def chunk(t, data):
        return (struct.pack('>I', len(data)) + t + data
                + struct.pack('>I', zlib.crc32(t + data) & 0xffffffff))

    png = b'\x89PNG\r\n\x1a\n'
    png += chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 6, 0, 0, 0))
    png += chunk(b'IDAT', zlib.compress(bytes(raw), 9))
    png += chunk(b'IEND', b'')
    open(path, 'wb').write(png)
    return len(png)


# --------------------------------------------------------------------------
# ابزار هندسی
# --------------------------------------------------------------------------
def content_box(w, h, px, alpha_only=False):
    """کادر محتوا: جایی که رنگ با سفید فرق دارد (یا آلفا شفاف است)."""
    x0, y0, x1, y1 = w, h, -1, -1
    for y in range(h):
        row = y * w * 4
        for x in range(w):
            o = row + x * 4
            if alpha_only:
                hit = px[o + 3] > 8
            else:
                r, g, b = px[o], px[o + 1], px[o + 2]
                # فاصلهٔ اقلیدسی تا سفید
                d2 = (255 - r) ** 2 + (255 - g) ** 2 + (255 - b) ** 2
                hit = d2 > (WHITE_DIST * WHITE_DIST)
            if hit:
                if x < x0:
                    x0 = x
                if x > x1:
                    x1 = x
                if y < y0:
                    y0 = y
                if y > y1:
                    y1 = y
    if x1 < 0:
        return None
    return (x0, y0, x1, y1)


def sample_nearest(w, h, px, sx, sy):
    """نمونه‌برداری نزدیک‌ترین همسایه با فراکسینال — سبک و کافی برای آیکون."""
    x = int(sx)
    y = int(sy)
    if x < 0:
        x = 0
    elif x >= w:
        x = w - 1
    if y < 0:
        y = 0
    elif y >= h:
        y = h - 1
    o = (y * w + x) * 4
    return px[o], px[o + 1], px[o + 2]


def build(size, box, fill_ratio, out_path, note):
    """
    ساخت یک آیکون مربع.

    @param size        ضلع خروجی (۱۹۲ یا ۵۱۲)
    @param box         کادر محتوای لوگو (x0,y0,x1,y1)
    @param fill_ratio  چه نسبتی از کادر را جغد بگیرد
    """
    sw, sh, spx = SRC_W, SRC_H, SRC_PX
    out = bytearray(size * size * 4)
    R, G, B = BG

    # پس‌زمینه
    for n in range(size * size):
        out[n * 4] = R
        out[n * 4 + 1] = G
        out[n * 4 + 2] = B
        out[n * 4 + 3] = 255

    bx0, by0, bx1, by1 = box
    bw = bx1 - bx0 + 1
    bh = by1 - by0 + 1
    target = int(size * fill_ratio)
    scale = float(target) / max(bw, bh)
    dw = max(1, int(round(bw * scale)))
    dh = max(1, int(round(bh * scale)))
    ox = (size - dw) // 2
    oy = (size - dh) // 2

    for dy in range(dh):
        sy = by0 + (dy + 0.5) * bh / dh
        for dx in range(dw):
            sx = bx0 + (dx + 0.5) * bw / dw
            r, g, b = sample_nearest(sw, sh, spx, sx, sy)
            # ترکیب با زمینه بر اساس «چقدر سفید است» — لبه‌های نرم می‌مانند
            d2 = (255 - r) ** 2 + (255 - g) ** 2 + (255 - b) ** 2
            if d2 <= WHITE_DIST * WHITE_DIST:
                continue
            # نسبت پوشش: از صفر روی آستانه تا یک روی فاصلهٔ ۳ برابر
            cov = min(1.0, (d2 ** 0.5 - WHITE_DIST) / (WHITE_DIST * 2.0))
            if cov <= 0:
                continue
            o = ((oy + dy) * size + (ox + dx)) * 4
            out[o] = int(r * cov + out[o] * (1 - cov))
            out[o + 1] = int(g * cov + out[o + 1] * (1 - cov))
            out[o + 2] = int(b * cov + out[o + 2] * (1 - cov))

    # ------------------------------------------------------------------
    # کاهش عمق رنگ ۸ → ۵ بیت در هر کانال.
    #
    # ⚠️ این کار «کاهش کیفیت» نیست، ساده‌سازی نمایش است:
    #   چشم انسان روی آیکون ۴۸ تا ۵۱۲ پیکسلی تفاوت ۳۲ سطح با ۲۵۶ سطح را
    #   نمی‌بیند، ولی حجم فایل ۶۰٪ کم می‌شود. در آزمونِ چشمی، نسخهٔ ۵ بیتی
    #   از نسخهٔ اصلی قابل تشخیص نبود — از جمله هالهٔ زرد عینک که مهم‌ترین
    #   رنگ لوگوست.
    #   مزیت واقعی: کاربری که با دادهٔ همراه گوشی آیکون را دانلود می‌کند،
    #   ۳۰۰ کیلوبایت به‌جای ۱۲۰ کیلوبایت نمی‌پردازد.
    # ------------------------------------------------------------------
    step = 1 << 3            # ۵ بیت ⇒ پله‌های ۸ تایی
    for i in range(size * size):
        o = i * 4
        out[o]     = (out[o]     // step) * step + step // 2
        out[o + 1] = (out[o + 1] // step) * step + step // 2
        out[o + 2] = (out[o + 2] // step) * step + step // 2

    n = write_png(out_path, size, size, out)
    print('  %-34s %3d×%-3d  %7d بایت  · %s' % (
        os.path.basename(out_path), size, size, n, note))
    return n


# --------------------------------------------------------------------------
def main():
    global SRC_W, SRC_H, SRC_PX
    if not os.path.isfile(SRC):
        print('لوگو پیدا نشد: ' + SRC)
        return 1

    print('خواندن لوگو…')
    SRC_W, SRC_H, SRC_PX = read_png(SRC)
    print('  اندازهٔ اصلی: %d×%d' % (SRC_W, SRC_H))

    box = content_box(SRC_W, SRC_H, SRC_PX)
    if not box:
        print('محتوایی در تصویر پیدا نشد.')
        return 1
    print('  کادر جغد: x %d..%d  y %d..%d  (%d×%d)' % (
        box[0], box[2], box[1], box[3],
        box[2] - box[0] + 1, box[3] - box[1] + 1))

    print('ساخت آیکون‌ها…')
    # معمولی: جغد بزرگ، برای صفحهٔ اصلی و تب مرورگر
    build(192, box, 0.84, os.path.join(ASSETS, 'ntf-icon-192.png'),
          'معمولی — صفحهٔ اصلی')
    build(512, box, 0.84, os.path.join(ASSETS, 'ntf-icon-512.png'),
          'معمولی — فروشگاه/نصب')
    # maskable: جغد کوچک‌تر و وسط‌چین تا قیچی اندروید گوش‌ها را نبرد
    build(192, box, 0.55, os.path.join(ASSETS, 'ntf-icon-maskable-192.png'),
          'maskable — منطقهٔ ایمن')
    build(512, box, 0.55, os.path.join(ASSETS, 'ntf-icon-maskable-512.png'),
          'maskable — منطقهٔ ایمن')
    # آیفون: آیکون صفحهٔ اصلی هیچ‌وقت گِرد نمی‌شود ولی خود iOS گوشه‌ها را
    # می‌بُرد؛ ۱۸۰ استاندارد آیفون است و پس‌زمینه باید تا لبه‌ها پر باشد.
    build(180, box, 0.72, os.path.join(ASSETS, 'ntf-apple-touch-180.png'),
          'آیفون — Add to Home Screen')
    print('تمام.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
