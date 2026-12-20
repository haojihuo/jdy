#!/usr/bin/env python3
"""系列短片配乐：每支片按自己的剪辑点合成一条配乐（无采样、无版权素材）。

用法：python music_series.py 01 02 ...（不带参数 = 全部 10 支）→ ../build/series/musicXX.wav
结构：开场铺垫（长音 + 心跳）→ 第一个剪辑点起律动（底鼓/踩镲/贝斯/铺底/琶音），每个剪辑点一记打击 + 嗖声
→ 二维码段收成轻铺底 → 结尾空白段只留长尾和弦淡出。120 BPM，剪辑点都在半拍网格上。
"""
import os
import sys
import wave

import numpy as np

from render import series_meta

SR = 44100
BEAT = .5
HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(os.path.dirname(HERE), 'build', 'series')

PROGS = [
    [[57, 60, 64], [53, 57, 60], [48, 52, 55], [55, 59, 62]],   # Am F C G
    [[53, 57, 60], [55, 59, 62], [52, 55, 59], [57, 60, 64]],   # F G Em Am
    [[48, 52, 55], [55, 59, 62], [57, 60, 64], [53, 57, 60]],   # C G Am F
    [[57, 60, 64], [55, 59, 62], [53, 57, 60], [55, 59, 62]],   # Am G F G
]
STYLE = {  # 移调, 和弦走向, 能量
    '01': (0, 0, 1.0), '02': (2, 1, .95), '03': (-3, 2, .85), '04': (5, 2, .9), '05': (-2, 3, .95),
    '06': (3, 0, 1.0), '07': (-5, 1, .95), '08': (0, 3, .9), '09': (7, 0, 1.1), '10': (-1, 1, 1.0),
}


def tt(d):
    return np.arange(int(d * SR)) / SR


def midi(n):
    return 440.0 * 2 ** ((n - 69) / 12)


def lowpass(x, cutoff):
    X = np.fft.rfft(x); f = np.fft.rfftfreq(len(x), 1 / SR)
    return np.fft.irfft(X / np.sqrt(1 + (f / cutoff) ** 4), len(x))


def highpass(x, cutoff):
    X = np.fft.rfft(x); f = np.fft.rfftfreq(len(x), 1 / SR)
    return np.fft.irfft(X / np.sqrt(1 + (cutoff / np.maximum(f, 1)) ** 4), len(x))


def make(vid):
    m = series_meta(vid)
    dur, qr, blank, cuts = m['dur'], m['qr'], m['blank'], m['cuts']
    tr, pi, energy0 = STYLE[vid]
    CH = [[n + tr for n in c] for c in PROGS[pi]]
    ROOTS = [c[0] - 12 for c in CH]
    rng = np.random.default_rng(int(vid))
    N = int(SR * dur)
    L, R, SL, SRr = (np.zeros(N) for _ in range(4))

    def add(t0, sig, gain=1.0, pan=0.0, send=0.0):
        i0 = int(t0 * SR)
        if i0 >= N or i0 < 0:
            return
        sig = sig[: N - i0]
        gl, gr = np.cos((pan + 1) * np.pi / 4), np.sin((pan + 1) * np.pi / 4)
        L[i0:i0 + len(sig)] += sig * gain * gl * 1.414; R[i0:i0 + len(sig)] += sig * gain * gr * 1.414
        if send:
            SL[i0:i0 + len(sig)] += sig * gain * send * gl; SRr[i0:i0 + len(sig)] += sig * gain * send * gr

    def kick(g=1.0, d=.45):
        t = tt(d); f = 45 + 110 * np.exp(-t * 28)
        s = np.sin(2 * np.pi * np.cumsum(f) / SR) * np.exp(-t * 7)
        s[: int(.004 * SR)] += rng.normal(0, .5, int(.004 * SR))
        return np.tanh(s * 1.6) * g

    def snare(d=.25):
        t = tt(d)
        return highpass(rng.normal(0, 1, len(t)), 900) * np.exp(-t * 18) * .55 + np.sin(2 * np.pi * 190 * t) * np.exp(-t * 25) * .5

    def hat(open_=False):
        t = tt(.25 if open_ else .06)
        return highpass(rng.normal(0, 1, len(t)), 7000) * np.exp(-t * (14 if open_ else 60))

    def impact(d=3.0, big=1.0):
        t = tt(d); f = 30 + 70 * np.exp(-t * 6)
        boom = np.sin(2 * np.pi * np.cumsum(f) / SR) * np.exp(-t * (1.2 / big))
        noise = lowpass(rng.normal(0, 1, len(t)), 2500) * np.exp(-t * 3.5)
        crack = highpass(rng.normal(0, 1, len(t)), 3000) * np.exp(-t * 30)
        return np.tanh((boom * 1.4 + noise * .5 + crack * .35) * 1.3)

    def riser(d=2.0, f0=200, f1=2400):
        t = tt(d); p = t / d
        n = highpass(rng.normal(0, 1, len(t)), 400) * p ** 2.2
        return n * .35 + np.sin(2 * np.pi * np.cumsum(f0 * (f1 / f0) ** p) / SR) * p ** 2 * .25

    def whoosh(d=.6):
        t = tt(d)
        return lowpass(rng.normal(0, 1, len(t)), 1800) * np.sin(np.pi * t / d) ** 2

    def pad(freq, d, bright=5):
        t = tt(d); s = np.zeros(len(t))
        for det in (-.12, 0, .11):
            f = freq * 2 ** (det / 12)
            for h in range(1, bright + 1):
                s += np.sin(2 * np.pi * f * h * t + h * det * 10) / h ** 1.6
        return s * np.minimum(1, t / .35) * np.minimum(1, (d - t) / .4) / 3

    def pluck(freq, d=.35):
        t = tt(d)
        return sum(np.sin(2 * np.pi * freq * h * t) * np.exp(-t * (6 + h * 4)) / h for h in range(1, 6)) * np.minimum(1, t / .003)

    def bass(freq, d):
        t = tt(d)
        s = np.sin(2 * np.pi * freq * t) + .35 * np.sin(4 * np.pi * freq * t) + .15 * np.sin(6 * np.pi * freq * t)
        return s * np.minimum(1, t / .01) * np.exp(-t * 3)

    bar = lambda t: int(round(t / 2.0)) % 4
    c1 = cuts[0]
    # 开场：长音 + 心跳 + 冲向第一个剪辑点的 riser
    t = tt(c1 + .5)
    drone = np.sin(2 * np.pi * midi(ROOTS[0] - 12) * t) + .5 * np.sin(2 * np.pi * midi(ROOTS[0] - 5) * t)
    add(0, drone * np.minimum(1, t / 1.2) * np.minimum(1, (c1 + .5 - t) / .4), .3, send=.3)
    for b in np.arange(.5, c1 - .4, 1.0):
        add(b, kick(.55, .35)); add(b + .25, kick(.35, .3))
    add(max(0, c1 - 1.8), riser(min(1.8, c1), 250, 3500), .5, send=.3)
    # 律动段
    for bt in np.arange(np.floor(c1 / 2) * 2, qr, 2.0):
        ch = CH[bar(bt)]
        e = energy0 * (1.0 if bt > (c1 + qr) / 2 else .85)
        for i, n in enumerate(ch):
            add(max(bt, c1), pad(midi(n), 2.1, 4), .05 * e, pan=(i - 1) * .6, send=.6)
        for k in range(4):
            tb = bt + k * BEAT
            if tb < c1 or tb >= qr - .25:
                continue
            add(tb, kick(.95), .8 * e)
            if k in (1, 3) and tb >= c1 + 2:
                add(tb, snare(), .4 * e, pan=.05, send=.25)
            add(tb + .25, hat(open_=(k == 3)), .12, pan=.35); add(tb, hat(), .07, pan=-.3)
        for q in range(8):
            tb = bt + q * .25
            if tb < c1 or tb >= qr - .25:
                continue
            add(tb, bass(midi(ROOTS[bar(bt)] - 12 + (12 if q % 4 == 3 else 0)), .24), .4 * e)
        seq = ch + [ch[0] + 12, ch[1] + 12, ch[2] + 12, ch[1] + 12, ch[0] + 12]
        for s16 in range(16):
            tb = bt + s16 * .125
            if tb < c1 + 1 or tb >= qr:
                continue
            add(tb, pluck(midi(seq[s16 % len(seq)] + 12)), .08 * e, pan=.5 if s16 % 2 else -.5, send=.45)
    # 剪辑点：打击 + 嗖声
    for i, c in enumerate(cuts):
        if c >= blank:
            continue
        big = i == 0
        add(c, impact(4 if big else 2.5, 1.5 if big else 1), .85 if big else .45, send=.5)
        add(c - .45, whoosh(.6), .2, pan=-.2, send=.3)
    # 二维码段：轻铺底 + 慢琶音
    for bt in np.arange(np.floor(qr * 2) / 2, blank, 2.0):
        ch = CH[bar(bt)]
        for i, n in enumerate(ch):
            add(bt, pad(midi(n + 12), 2.15, 4), .06, pan=(i - 1) * .5, send=.7)
        for k in range(4):
            tb = bt + k * BEAT
            if tb < blank - .3:
                add(tb, pluck(midi(ch[k % 3] + 24), .6), .07, pan=.4 if k % 2 else -.4, send=.6)
        if bt + 1 < blank:
            add(bt, kick(.5, .4), .45)
    # 结尾空白段：长尾和弦淡出
    tail = dur - blank + .5
    for i, n in enumerate([CH[0][0] - 12] + CH[0] + [CH[0][0] + 12]):
        add(blank - .5, pad(midi(n), tail, 5) * np.exp(-tt(tail) * .6), .07, pan=(i - 2) * .25, send=.8)
    add(blank - .5, pluck(midi(CH[0][2] + 24), 2.5), .12, send=.8)
    # 混响
    ir_t = tt(2.4); ir = lowpass(rng.normal(0, 1, len(ir_t)) * np.exp(-ir_t * 2.6), 5000); ir /= np.sqrt(np.sum(ir ** 2))
    M = N + len(ir)
    for snd, dry in ((SL, L), (SRr, R)):
        dry += np.fft.irfft(np.fft.rfft(snd, M) * np.fft.rfft(ir, M), M)[:N] * .9
    mix = np.stack([L, R], axis=1)
    mix /= np.max(np.abs(mix)) + 1e-9
    mix = np.tanh(mix * 1.8) / np.tanh(1.8)
    fade = np.ones(N); fi = int(.05 * SR); fade[:fi] = np.linspace(0, 1, fi)
    fo0 = int((dur - 1.6) * SR); fade[fo0:] = np.linspace(1, 0, N - fo0) ** 2
    mix *= fade[:, None]; mix *= .89 / np.max(np.abs(mix))
    os.makedirs(OUT, exist_ok=True)
    out = os.path.join(OUT, f'music{vid}.wav')
    with wave.open(out, 'wb') as w:
        w.setnchannels(2); w.setsampwidth(2); w.setframerate(SR); w.writeframes((mix * 32767).astype('<i2').tobytes())
    print(out, m['file'], dur)


if __name__ == '__main__':
    for v in (sys.argv[1:] or [f'{i:02d}' for i in range(1, 11)]):
        make(v.zfill(2))
