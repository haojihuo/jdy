#!/usr/bin/env python3
"""程序合成 90 秒宣传片配乐（无任何采样/版权素材）。输出 ../build/music.wav

120 BPM，每拍 0.5s、每小节 2s；和弦走向 Am - F - C - G。
段落与画面对齐：0–12 铺垫 / 12 重击品牌 / 20–74 律动 / 74–80 每拍打击 / 80 落版重击、长尾淡出。
"""
import os
import wave

import numpy as np

SR = 44100
DUR = 90.0
N = int(SR * DUR)
BEAT = 0.5
rng = np.random.default_rng(7)

L = np.zeros(N)
R = np.zeros(N)
SEND_L = np.zeros(N)  # 混响发送
SEND_R = np.zeros(N)


def add(t0, sig, gain=1.0, pan=0.0, send=0.0):
    i0 = int(t0 * SR)
    if i0 >= N:
        return
    sig = sig[: N - i0]
    gl, gr = np.cos((pan + 1) * np.pi / 4), np.sin((pan + 1) * np.pi / 4)
    L[i0:i0 + len(sig)] += sig * gain * gl * 1.414
    R[i0:i0 + len(sig)] += sig * gain * gr * 1.414
    if send:
        SEND_L[i0:i0 + len(sig)] += sig * gain * send * gl
        SEND_R[i0:i0 + len(sig)] += sig * gain * send * gr


def tt(d):
    return np.arange(int(d * SR)) / SR


def midi(n):
    return 440.0 * 2 ** ((n - 69) / 12)


def lowpass(x, cutoff):
    """一阶低通（FFT 频域实现，避免逐样本循环）。"""
    X = np.fft.rfft(x)
    f = np.fft.rfftfreq(len(x), 1 / SR)
    X /= np.sqrt(1 + (f / cutoff) ** 4)
    return np.fft.irfft(X, len(x))


def highpass(x, cutoff):
    X = np.fft.rfft(x)
    f = np.fft.rfftfreq(len(x), 1 / SR)
    X *= 1 / np.sqrt(1 + (cutoff / np.maximum(f, 1)) ** 4)
    return np.fft.irfft(X, len(x))


# ---------------- 乐器 ----------------
def kick(gain=1.0, d=0.45):
    t = tt(d)
    f = 45 + 110 * np.exp(-t * 28)
    ph = 2 * np.pi * np.cumsum(f) / SR
    s = np.sin(ph) * np.exp(-t * 7)
    s[: int(.004 * SR)] += rng.normal(0, .5, int(.004 * SR))
    return np.tanh(s * 1.6) * gain


def snare(d=0.25):
    t = tt(d)
    n = highpass(rng.normal(0, 1, len(t)), 900) * np.exp(-t * 18)
    tone = np.sin(2 * np.pi * 190 * t) * np.exp(-t * 25)
    return n * .55 + tone * .5


def hat(d=0.06, open_=False):
    t = tt(d if not open_ else .25)
    n = highpass(rng.normal(0, 1, len(t)), 7000)
    return n * np.exp(-t * (60 if not open_ else 14))


def impact(d=4.0, big=1.0):
    t = tt(d)
    f = 30 + 70 * np.exp(-t * 6)
    boom = np.sin(2 * np.pi * np.cumsum(f) / SR) * np.exp(-t * (1.2 / big))
    noise = lowpass(rng.normal(0, 1, len(t)), 2500) * np.exp(-t * 3.5)
    crack = highpass(rng.normal(0, 1, len(t)), 3000) * np.exp(-t * 30)
    return np.tanh((boom * 1.4 + noise * .5 + crack * .35) * 1.3)


def riser(d=2.0, f0=200, f1=2400):
    t = tt(d)
    p = t / d
    n = rng.normal(0, 1, len(t))
    n = highpass(n, 400) * (p ** 2.2)
    f = f0 * (f1 / f0) ** p
    tone = np.sin(2 * np.pi * np.cumsum(f) / SR) * p ** 2 * .25
    return (n * .35 + tone)


def whoosh(d=0.6):
    t = tt(d)
    env = np.sin(np.pi * t / d) ** 2
    return lowpass(rng.normal(0, 1, len(t)), 1800) * env


def pad_note(freq, d, bright=6):
    t = tt(d)
    s = np.zeros(len(t))
    for det in (-0.12, 0, 0.11):
        f = freq * 2 ** (det / 12)
        for h in range(1, bright + 1):
            s += np.sin(2 * np.pi * f * h * t + h * det * 10) / h ** 1.6
    a = np.minimum(1, t / 0.35) * np.minimum(1, (d - t) / 0.4)
    return s * a / 3


def pluck(freq, d=0.35):
    t = tt(d)
    s = sum(np.sin(2 * np.pi * freq * h * t) * np.exp(-t * (6 + h * 4)) / h for h in range(1, 6))
    return s * np.minimum(1, t / .003)


def bass_note(freq, d):
    t = tt(d)
    s = np.sin(2 * np.pi * freq * t) + .35 * np.sin(2 * np.pi * freq * 2 * t) + .15 * np.sin(2 * np.pi * freq * 3 * t)
    env = np.minimum(1, t / .01) * np.exp(-t * 3)
    return s * env


# 和弦（MIDI）：Am F C G
CHORDS = [[57, 60, 64], [53, 57, 60], [48, 52, 55], [55, 59, 62]]
ROOTS = [45, 41, 48, 43]


def bar_index(t):
    return int(round(t / 2.0)) % 4


# ---------------- 编排 ----------------
# 0–12 低频长音
t = tt(12.5)
drone = (np.sin(2 * np.pi * 55 * t) + .5 * np.sin(2 * np.pi * 82.4 * t) + .3 * np.sin(2 * np.pi * 110 * t * 1.003))
drone *= np.minimum(1, t / 3) * np.minimum(1, (12.5 - t) / .5)
add(0, drone, .32, send=.3)
# 心跳 0–11
for b in np.arange(1.0, 11.5, 2.0):
    add(b, kick(.6, .35)); add(b + .28, kick(.4, .3))
# 痛点段不和谐脉冲 6–12
for b in np.arange(6, 12, .25):
    tb = tt(.22)
    s = (np.sin(2 * np.pi * midi(46) * tb) + np.sin(2 * np.pi * midi(47) * tb)) * np.exp(-tb * 12)
    add(b, s, .16 + .1 * (b - 6) / 6, pan=-.3 if int(b * 4) % 2 else .3)
add(8.0, riser(4.0, 150, 3000), .55, send=.3)

# 重击点
for tm, g in [(12, 1.0), (20, .55), (30, .5), (38, .5), (50, .6), (56, .6), (66, .6), (80, 1.0)]:
    add(tm, impact(5 if g == 1 else 3, 1.6 if g == 1 else 1), g, send=.5)
add(41.2, impact(2.0), .35, send=.4)

# 12–20 铺底（弦乐感）
for bt in np.arange(12, 20, 2.0):
    ch = CHORDS[bar_index(bt)]
    for i, n in enumerate(ch):
        add(bt, pad_note(midi(n), 2.15, 5), .07, pan=(i - 1) * .5, send=.6)
    add(bt, pad_note(midi(ROOTS[bar_index(bt)] - 12), 2.15, 3), .08, send=.2)
add(18.0, riser(2.0, 300, 4000), .45, send=.3)

# 20–74 律动段
for bt in np.arange(20, 74, 2.0):
    bi = bar_index(bt)
    ch = CHORDS[bi]
    energy = 1.0 if bt >= 50 else .8
    # 铺底
    for i, n in enumerate(ch):
        add(bt, pad_note(midi(n + 12 if bt >= 50 else n), 2.1, 4), .05 * energy, pan=(i - 1) * .6, send=.6)
    for k in range(4):
        tb = bt + k * BEAT
        drop = (72.5 <= tb < 74) or (37.5 <= tb < 38)
        if drop:
            continue
        add(tb, kick(.95), .85 * energy)
        if tb >= 30 and k in (1, 3):
            add(tb, snare(), .45 * energy, pan=.05, send=.25)
        for h in range(2):
            add(tb + h * .25, hat(open_=(h == 1 and k == 3)), .14 if h else .09, pan=.35)
        if tb >= 50:
            add(tb + .125, hat(), .06, pan=-.35)
            add(tb + .375, hat(), .06, pan=-.35)
    # 贝斯：八分音符
    for e in range(8):
        tb = bt + e * .25
        if (72.5 <= tb < 74):
            continue
        n = ROOTS[bi] - 12 + (12 if e % 4 == 3 else 0)
        add(tb, bass_note(midi(n), .24), .42 * energy)
    # 琶音 30 秒起
    if bt >= 30:
        seq = ch + [ch[0] + 12, ch[1] + 12, ch[2] + 12, ch[1] + 12, ch[0] + 12]
        for s16 in range(16):
            tb = bt + s16 * .125
            if (72.5 <= tb < 74):
                continue
            n = seq[s16 % len(seq)] + 12
            add(tb, pluck(midi(n)), .09 * energy, pan=.5 if s16 % 2 else -.5, send=.45)
    # 50 秒起主旋律（长音）
    if bt >= 50:
        top = ch[2] + 24
        add(bt, pad_note(midi(top), 1.9, 3), .045, send=.7)

# 场景切换 whoosh
for cut in [6, 20, 30, 38, 50, 56, 61, 66]:
    add(cut - .45, whoosh(.6), .22, pan=-.2, send=.3)
add(72.0, riser(2.0, 250, 5000), .6, send=.3)

# 74–80 每拍打击
for k in range(8):
    tb = 74 + k * .5
    add(tb, impact(.9), .55, send=.35)
    add(tb, kick(1.0), .7)
    ch = CHORDS[k // 2 % 4]
    for i, n in enumerate(ch):
        add(tb, pluck(midi(n + 12), .45), .12, pan=(i - 1) * .5, send=.5)
for tb in np.arange(78, 80, .25):
    add(tb, snare(.18), .2 + .25 * (tb - 78) / 2, send=.2)
add(78.0, riser(2.0, 300, 6000), .6, send=.3)

# 80–90 落版
for i, n in enumerate([45, 57, 60, 64, 69, 76]):
    add(80, pad_note(midi(n), 10.0, 5) * np.exp(-tt(10.0) * .25), .07, pan=(i - 2.5) * .25, send=.8)
add(82.8, pluck(midi(81), 2.0), .18, send=.8)
add(83.3, pluck(midi(84), 2.0), .14, send=.8)
add(83.8, pluck(midi(88), 2.5), .12, send=.8)

# ---------------- 混响（FFT 卷积） ----------------
ir_t = tt(2.6)
ir = rng.normal(0, 1, len(ir_t)) * np.exp(-ir_t * 2.4)
ir = lowpass(ir, 5000)
ir /= np.sqrt(np.sum(ir ** 2))
M = N + len(ir)
for send, dry in ((SEND_L, L), (SEND_R, R)):
    wet = np.fft.irfft(np.fft.rfft(send, M) * np.fft.rfft(ir * (1 + .05 * rng.normal(0, 1, len(ir))), M), M)[:N]
    dry += wet * .9

# ---------------- 母带 ----------------
mix = np.stack([L, R], axis=1)
mix /= np.max(np.abs(mix)) + 1e-9
mix = np.tanh(mix * 1.8) / np.tanh(1.8)
fade = np.ones(N)
fi = int(.05 * SR); fade[:fi] = np.linspace(0, 1, fi)
fo0 = int(87.5 * SR); fade[fo0:] = np.linspace(1, 0, N - fo0) ** 2
mix *= fade[:, None]
mix *= .89 / np.max(np.abs(mix))
pcm = (mix * 32767).astype('<i2')

out = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'build', 'music.wav')
os.makedirs(os.path.dirname(out), exist_ok=True)
with wave.open(out, 'wb') as w:
    w.setnchannels(2); w.setsampwidth(2); w.setframerate(SR)
    w.writeframes(pcm.tobytes())
print(out)
