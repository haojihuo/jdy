# -*- coding: utf-8 -*-
"""画几张示意图当演示数据的「现场照片 / 整改后照片」（不是实拍，图上标了「示意图」）。

    python demo_photos.py        生成到 demo/ 目录
"""
import os

from PIL import Image, ImageDraw, ImageFont

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, "demo")
W, H = 960, 720


def _font(size):
    for name in ("msyh.ttc", "simhei.ttf", "simsun.ttc"):
        path = os.path.join(os.environ.get("WINDIR", r"C:\Windows"), "Fonts", name)
        if os.path.exists(path):
            return ImageFont.truetype(path, size)
    return ImageFont.load_default()


def _base(wall, floor):
    im = Image.new("RGB", (W, H), wall)
    d = ImageDraw.Draw(im)
    d.rectangle([0, 500, W, H], fill=floor)
    d.line([0, 500, W, 500], fill="#6b7280", width=3)
    return im, d


def _finish(im, d, caption, ok):
    color = "#15803d" if ok else "#b91c1c"
    d.rectangle([0, 0, W, 64], fill=color)
    d.text((24, 12), caption, font=_font(32), fill="white")
    d.text((W - 150, 18), "示意图", font=_font(26), fill="#f3f4f6")
    d.text((24, H - 46), "2026-12  隐患随手拍 · 演示数据", font=_font(22), fill="#374151")
    return im


def _carton(d, x, y, w=120, h=90):
    d.rectangle([x, y, x + w, y + h], fill="#c8a165", outline="#7c5a2a", width=3)
    d.line([x, y + h // 2, x + w, y + h // 2], fill="#7c5a2a", width=2)
    d.line([x + w // 2, y, x + w // 2, y + h], fill="#7c5a2a", width=2)


def power_box(ok):
    im, d = _base("#e5e7eb", "#9ca3af")
    d.rectangle([330, 150, 630, 470], fill="#d1d5db", outline="#374151", width=5)        # 箱体
    if ok:
        d.rectangle([340, 160, 620, 460], fill="#f3f4f6", outline="#374151", width=3)    # 箱门关上
        d.ellipse([585, 295, 610, 320], fill="#f59e0b", outline="#92400e", width=3)       # 挂锁
        d.polygon([(480, 210), (430, 300), (530, 300)], fill="#facc15", outline="#111827")
        d.polygon([(488, 232), (468, 268), (482, 268), (472, 294), (496, 258), (482, 258)], fill="#111827")  # 闪电
        d.text((408, 340), "当心触电", font=_font(34), fill="#b91c1c")
        d.rectangle([250, 500, 710, 512], fill="#facc15")                                 # 地面警戒线
        d.text((330, 530), "箱前 1.2 m 禁止堆物", font=_font(30), fill="#111827")
    else:
        for i in range(4):                                                               # 箱内开关
            d.rectangle([360 + i * 62, 200, 405 + i * 62, 290], fill="#111827")
            d.rectangle([360 + i * 62, 330, 405 + i * 62, 420], fill="#1f2937")
        d.polygon([(630, 150), (790, 110), (790, 500), (630, 470)], fill="#f3f4f6", outline="#374151")  # 敞开的门
        _carton(d, 300, 420)
        _carton(d, 430, 430)
        _carton(d, 360, 335, 130, 90)
        d.text((60, 560), "箱门敞开 · 箱下堆放纸箱", font=_font(30), fill="#7f1d1d")
    return _finish(im, d, "配电箱 · 整改后" if ok else "配电箱 · 整改前", ok)


def fire_exit(ok):
    im, d = _base("#f1f5f9", "#cbd5e1")
    d.rectangle([380, 130, 580, 500], fill="#16a34a", outline="#14532d", width=5)        # 安全出口门
    d.rectangle([400, 80, 560, 122], fill="#15803d")
    d.text((412, 84), "安全出口", font=_font(30), fill="white")
    d.ellipse([545, 310, 565, 330], fill="#e5e7eb")
    if ok:
        d.polygon([(300, H), (380, 500), (580, 500), (660, H)], outline="#facc15", width=8)
        d.text((330, 600), "通道畅通 · 已划线", font=_font(32), fill="#14532d")
    else:
        for x, y in ((300, 410), (430, 410), (560, 410), (360, 320), (500, 320), (430, 230)):
            _carton(d, x, y)
        d.rectangle([640, 330, 700, 500], fill="#64748b", outline="#1e293b", width=3)    # 手推车
        d.text((60, 560), "疏散通道被货物堵塞", font=_font(30), fill="#7f1d1d")
    return _finish(im, d, "消防通道 · 整改后" if ok else "消防通道 · 整改前", ok)


def gas_cylinder(ok):
    im, d = _base("#e7e5e4", "#a8a29e")

    def bottle(x, tilt, color):
        if tilt:
            d.polygon([(x, 500), (x + 60, 500), (x + 190, 230), (x + 130, 215)], fill=color, outline="#1c1917")
        else:
            d.rounded_rectangle([x, 200, x + 80, 500], radius=30, fill=color, outline="#1c1917", width=4)
            d.rectangle([x + 28, 170, x + 52, 205], fill="#44403c")

    if ok:
        d.rectangle([250, 180, 720, 196], fill="#57534e")                                 # 固定支架
        for i, color in enumerate(("#2563eb", "#2563eb", "#e5e7eb", "#e5e7eb")):
            bottle(280 + i * 110, False, color)
        d.line([260, 330, 720, 330], fill="#111827", width=7)                             # 防倾倒链
        d.text((300, 540), "分区存放 · 防倾倒链已装", font=_font(30), fill="#14532d")
    else:
        bottle(300, False, "#2563eb")
        bottle(420, True, "#2563eb")
        bottle(560, False, "#e5e7eb")
        d.text((60, 560), "气瓶未固定 · 氧气乙炔混放", font=_font(30), fill="#7f1d1d")
    return _finish(im, d, "气瓶存放 · 整改后" if ok else "气瓶存放 · 整改前", ok)


SCENES = {"power": power_box, "exit": fire_exit, "cylinder": gas_cylinder}


def main():
    os.makedirs(OUT, exist_ok=True)
    for key, fn in SCENES.items():
        for ok in (False, True):
            path = os.path.join(OUT, "%s-%s.jpg" % (key, "after" if ok else "before"))
            fn(ok).save(path, "JPEG", quality=85)
            print(path, os.path.getsize(path))


if __name__ == "__main__":
    main()
