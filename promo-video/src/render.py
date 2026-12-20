#!/usr/bin/env python3
"""逐帧渲染宣传片。

用法：
  python render.py stills 1 13 25 ...      # 渲染指定秒数的静帧到 ../build/stills/
  python render.py video [--workers 4]     # 渲染整片 → ../jdy2-promo-1080p.mp4（需先跑 music.py）
  python render.py series-stills 01 1 5 9  # 系列短片第 01 支的静帧 → ../build/series/stills/
  python render.py series 01 [--workers 6] # 系列短片第 01 支 → ../系列短片/<文件名>.mp4（需先跑 music_series.py）

依赖：pip install playwright imageio-ffmpeg numpy && python -m playwright install chromium
"""
import os
import subprocess
import sys
from multiprocessing import Process

import imageio_ffmpeg
from playwright.sync_api import sync_playwright

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
BUILD = os.path.join(ROOT, 'build')
URL = 'file://' + os.path.join(HERE, 'index.html') + '?render=1'
FPS = 30
FFMPEG = imageio_ffmpeg.get_ffmpeg_exe()


def open_page(p, url=URL, size=(1920, 1080)):
    browser = p.chromium.launch(args=['--force-color-profile=srgb', '--disable-gpu-vsync'])
    page = browser.new_page(viewport={'width': size[0], 'height': size[1]}, device_scale_factor=1)
    page.goto(url)
    page.evaluate('document.fonts.ready')
    page.evaluate('window.ASSETS_READY')
    page.evaluate('renderAt(0)')
    return browser, page


def stills(times):
    os.makedirs(os.path.join(BUILD, 'stills'), exist_ok=True)
    with sync_playwright() as p:
        browser, page = open_page(p)
        for t in times:
            page.evaluate(f'renderAt({float(t)})')
            out = os.path.join(BUILD, 'stills', f't{float(t):06.2f}.png')
            page.screenshot(path=out)
            print(out)
        browser.close()


def worker(k, start, end, url=URL, size=(1920, 1080), segdir=BUILD):
    seg = os.path.join(segdir, f'seg{k}.mp4')
    cmd = [FFMPEG, '-y', '-loglevel', 'error', '-f', 'image2pipe', '-framerate', str(FPS), '-c:v', 'png', '-i', '-',
           '-c:v', 'libx264', '-preset', 'slow', '-crf', '15', '-pix_fmt', 'yuv420p', seg]
    ff = subprocess.Popen(cmd, stdin=subprocess.PIPE)
    with sync_playwright() as p:
        browser, page = open_page(p, url, size)
        for i in range(start, end):
            page.evaluate(f'renderAt({i / FPS})')
            ff.stdin.write(page.screenshot(type='png'))
            if (i - start) % 150 == 0:
                print(f'[w{k}] frame {i}/{end}', flush=True)
        browser.close()
    ff.stdin.close()
    ff.wait()


def video(workers=4, duration=90, url=URL, size=(1920, 1080), segdir=BUILD, music=None, out=None):
    os.makedirs(segdir, exist_ok=True)
    total = int(round(duration * FPS))
    step = (total + workers - 1) // workers
    procs = []
    for k in range(workers):
        s, e = k * step, min(total, (k + 1) * step)
        pr = Process(target=worker, args=(k, s, e, url, size, segdir))
        pr.start()
        procs.append(pr)
    for pr in procs:
        pr.join()
        if pr.exitcode != 0:
            sys.exit('worker failed')
    lst = os.path.join(segdir, 'segs.txt')
    with open(lst, 'w') as f:
        for k in range(workers):
            f.write(f"file 'seg{k}.mp4'\n")
    music = music or os.path.join(BUILD, 'music.wav')
    out = out or os.path.join(ROOT, 'jdy2-promo-1080p.mp4')
    cmd = [FFMPEG, '-y', '-loglevel', 'error', '-f', 'concat', '-safe', '0', '-i', lst]
    if os.path.exists(music):
        cmd += ['-i', music, '-c:v', 'copy', '-c:a', 'aac', '-b:a', '256k', '-shortest']
    else:
        cmd += ['-c:v', 'copy']
    cmd += ['-movflags', '+faststart', out]
    subprocess.check_call(cmd)
    print(out)


SERIES_URL = 'file://' + os.path.join(HERE, 'series.html') + '?render=1&v='
SERIES_OUT = os.path.join(ROOT, '系列短片')


def series_meta(vid):
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page()
        page.goto(SERIES_URL + vid)
        meta = page.evaluate('window.META')
        browser.close()
    return meta


def series_stills(vid, times):
    m = series_meta(vid)
    d = os.path.join(BUILD, 'series', 'stills')
    os.makedirs(d, exist_ok=True)
    with sync_playwright() as p:
        browser, page = open_page(p, SERIES_URL + vid, (m['w'], m['h']))
        for t in times:
            page.evaluate(f'renderAt({float(t)})')
            out = os.path.join(d, f'v{vid}_t{float(t):06.2f}.png')
            page.screenshot(path=out)
            print(out)
        browser.close()


def series_video(vid, workers):
    m = series_meta(vid)
    segdir = os.path.join(BUILD, 'series', 'seg' + vid)
    os.makedirs(SERIES_OUT, exist_ok=True)
    video(workers, m['dur'], SERIES_URL + vid, (m['w'], m['h']), segdir,
          os.path.join(BUILD, 'series', f'music{vid}.wav'), os.path.join(SERIES_OUT, m['file'] + '.mp4'))


if __name__ == '__main__':
    w = 4
    if '--workers' in sys.argv:
        i = sys.argv.index('--workers')
        w = int(sys.argv[i + 1])
        del sys.argv[i:i + 2]
    if len(sys.argv) > 1 and sys.argv[1] == 'stills':
        stills(sys.argv[2:])
    elif len(sys.argv) > 2 and sys.argv[1] == 'series-stills':
        series_stills(sys.argv[2].zfill(2), sys.argv[3:])
    elif len(sys.argv) > 2 and sys.argv[1] == 'series':
        for v in sys.argv[2:]:
            series_video(v.zfill(2), w)
    else:
        video(w)
