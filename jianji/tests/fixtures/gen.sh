#!/usr/bin/env bash
# 生成测试素材（在 zhenyin 镜像里用 ffmpeg 生成，输出到 /opt/zhenyin/fixtures）
set -euo pipefail
OUT=/opt/zhenyin/fixtures
mkdir -p $OUT
chmod 777 $OUT
ff() { docker run --rm --user 0 --entrypoint ffmpeg -v $OUT:/out zhenyin:latest -hide_banner -loglevel error -y "$@"; }

[ -s $OUT/h720.mp4 ] || ff -f lavfi -i testsrc2=size=1280x720:rate=30 -f lavfi -i sine=frequency=440:sample_rate=44100 -t 10 -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -shortest /out/h720.mp4
[ -s $OUT/h720_20s.mp4 ] || ff -f lavfi -i testsrc2=size=1280x720:rate=25 -t 20 -c:v libx264 -preset veryfast -pix_fmt yuv420p /out/h720_20s.mp4
[ -s $OUT/black720.mp4 ] || ff -f lavfi -i color=c=black:size=1280x720:rate=25 -t 6 -c:v libx264 -preset veryfast -pix_fmt yuv420p /out/black720.mp4
# Playwright 自带的 Chromium 不含 H.264 解码器，编辑器预览测试用 VP8 黑底视频
[ -s $OUT/black720.webm ] || ff -f lavfi -i color=c=black:size=1280x720:rate=25 -t 6 -c:v libvpx -b:v 200k /out/black720.webm
[ -s $OUT/v720x1280.mp4 ] || ff -f lavfi -i testsrc2=size=720x1280:rate=30 -t 6 -c:v libx264 -preset veryfast -pix_fmt yuv420p /out/v720x1280.mp4
[ -s $OUT/h1080.mp4 ] || ff -f lavfi -i testsrc2=size=1920x1080:rate=30 -f lavfi -i sine=frequency=330 -t 30 -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -shortest /out/h1080.mp4
[ -s $OUT/webm.webm ] || ff -f lavfi -i testsrc2=size=640x360:rate=25 -t 4 -c:v libvpx -b:v 500k /out/webm.webm
# 手机竖拍：编码 1280x720，带 90° 旋转元数据，显示为 720x1280
[ -s $OUT/rotated.mp4 ] || ff -display_rotation 90 -i /out/h720.mp4 -t 4 -c copy /out/rotated.mp4 || ff -i /out/h720.mp4 -t 4 -c copy -metadata:s:v:0 rotate=90 /out/rotated.mp4
# 图片
[ -s $OUT/logo.png ] || ff -f lavfi -i color=c=0xff7a1a:size=400x400 -frames:v 1 /out/logo.png
[ -s $OUT/logo.jpg ] || ff -f lavfi -i testsrc2=size=600x300 -frames:v 1 /out/logo.jpg
[ -s $OUT/logo.webp ] || ff -f lavfi -i color=c=0x2b58dc:size=256x256 -frames:v 1 /out/logo.webp || true

# 满屏细节（生命游戏），用来验证打码确实抹掉细节
[ -s $OUT/detail720.mp4 ] || ff -f lavfi -i life=s=1280x720:mold=10:ratio=0.5:rate=25:death_color=#101010:life_color=#f0f0f0 -t 10 -c:v libx264 -preset veryfast -crf 20 -pix_fmt yuv420p /out/detail720.mp4
# 音频
[ -s $OUT/tone.mp3 ] || ff -f lavfi -i sine=frequency=660:sample_rate=44100 -t 4 -c:a libmp3lame -b:a 128k /out/tone.mp3
[ -s $OUT/tone.m4a ] || ff -f lavfi -i sine=frequency=520:sample_rate=48000 -t 3 -c:a aac -b:a 128k /out/tone.m4a
[ -s $OUT/tone.wav ] || ff -f lavfi -i sine=frequency=880:sample_rate=48000 -t 2 /out/tone.wav
# 超过 15 分钟时长上限（低码率，文件很小）
[ -s $OUT/long.mp3 ] || ff -f lavfi -i anullsrc=r=8000:cl=mono -t 960 -c:a libmp3lame -b:a 8k /out/long.mp3
# 前 5 秒无声、后 5 秒有“人声”（300Hz）的底片，用来验证自动压低
[ -s $OUT/voice_half.mp4 ] || ff -f lavfi -i testsrc2=size=1280x720:rate=25 -f lavfi -i "aevalsrc=if(gte(t\,5)\,0.1*sin(2*PI*300*t)\,0):s=48000:d=10" -t 10 -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -shortest /out/voice_half.mp4

# 恶意 / 非法文件
printf '#EXTM3U\n#EXTINF:10.0,\nhttp://127.0.0.1:5174/healthz\n#EXT-X-ENDLIST\n' > $OUT/hls_as.mp3
echo 'this is not audio' > $OUT/text_as.mp3
printf '#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n#EXTINF:10.0,\nfile:///etc/passwd\n#EXT-X-ENDLIST\n' > $OUT/hls_as.mp4
printf "ffconcat version 1.0\nfile '/etc/passwd'\n" > $OUT/concat_as.mp4
printf '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>' > $OUT/evil.svg
printf 'GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x00\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;' > $OUT/anim.gif
# PNG 炸弹：文件头声明 50000x50000
python3 - <<'PY' 2>/dev/null || printf '\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\xc3\x50\x00\x00\xc3\x50\x08\x06\x00\x00\x00' > $OUT/bomb.png
import struct, zlib
def chunk(t, d): return struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
raw = b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 50000, 50000, 8, 6, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(b'\x00' * 1024)) + chunk(b'IEND', b'')
open('/opt/zhenyin/fixtures/bomb.png', 'wb').write(raw)
PY
# 伪装成 mp4 的文本
echo 'this is not a video' > $OUT/text_as.mp4
chmod 644 $OUT/*
ls -la $OUT
