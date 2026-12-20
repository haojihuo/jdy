# 津点云平台 · 宣传片（程序化生成）

- `jdy2-promo-1080p.mp4` — 成片，1920×1080，30fps，90 秒，H.264 + AAC
- `分镜脚本.md` — 卖点提炼与 11 个镜头的分镜
- `系列短片/` — 10 支不同类型的短片（15–60 秒，含 1 支竖屏），Logo / 二维码 / 结尾空白已留位；规格与时间点见 `系列短片/总表.md`
- `src/engine.js` — 动画引擎（工具函数、背景、各场景），主片与系列短片共用
- `src/index.html` — 主片时间线（Canvas 2D，`renderAt(t)` 纯函数）。浏览器直接打开即实时预览：空格暂停，←/→ 跳 5 秒，`?t=30` 从第 30 秒开始
- `src/capture.py` — 从本地原型（localhost:5174）截取表单设计器、审批流设计器的真实页面关键帧 → `src/shots/`
- `src/music.py` — numpy 合成的配乐与音效 → `build/music.wav`
- `src/render.py` — Playwright 无头 Chromium 逐帧截图 → ffmpeg 编码 → 合入配乐（主片 `video`，系列短片 `series 01 …`）
- `src/series.html` + `src/series.js` — 系列短片的 10 条时间线与预留位；`src/capture2.py`、`src/music_series.py` 为其截图与配乐

## 重新渲染

```bash
python3 -m venv .venv && .venv/bin/pip install playwright imageio-ffmpeg numpy && .venv/bin/python -m playwright install chromium
cd src
../.venv/bin/python capture.py                      # 需先启动 prototype/start.sh；shots/ 已有截图可跳过
../.venv/bin/python music.py
../.venv/bin/python render.py video --workers 6     # 约 3–5 分钟（M 系列 Mac）
../.venv/bin/python render.py stills 15 35 60       # 只出几张静帧检查
```

真实页面镜头来自本项目自己的前端原型截图；其余画面、配乐均为代码生成，无第三方图片、字体文件或音乐素材（字体用系统自带苹方）。片中业务数字为演示数据；按反馈不出现任何定价内容。
