# -*- coding: utf-8 -*-
"""语音转文字（表单输入框的「语音输入」）在开发服务器上的接口核对，走网关、用登录成员的身份。

  python voice_test.py status      现在能不能用、本月用量（不花钱）
  python voice_test.py silence     发一段 2 秒的静音：没配腾讯云密钥时应回「没开通」；配了以后应回空文字、不计时
  python voice_test.py bad         发一段不是录音的内容、一段太短的录音：都应被拒，不计时
  python voice_test.py wav 文件    发一段真的录音（16 kHz 单声道 16 位的 WAV，60 秒以内）：识别出文字就按时长计时，**会记用量**

环境变量和 page_test.py 一样（JDY_BASE_URL、JDY_MOBILE、JDY_COMPANY_ID、JDY_BIND_IP、PYTHONIOENCODING）。
"""
import base64
import json
import struct
import sys
import uuid

from common import client, jdy, say

c = client()
BASE = "/ai-generator/speech"


def wav(seconds, rate=16000):
    """一段全是 0 的录音：浏览器那边发来的就是这个格式（44 字节的头 + 16 位小端的采样）。"""
    data = b"\x00\x00" * int(seconds * rate)
    head = b"RIFF" + struct.pack("<I", 36 + len(data)) + b"WAVEfmt " + struct.pack("<IHHIIHH", 16, 1, 1, rate, rate * 2, 2, 16)
    return head + b"data" + struct.pack("<I", len(data)) + data


def ask(method, path, body=None):
    """回 (状态码, 回包)。出错也回，不抛。"""
    try:
        return c.call(method, BASE + path, body, timeout=60)
    except jdy.ApiError as e:
        return e.status, getattr(e, "body", None) or {"message": e.message()}


def show(label, status, data):
    say(label, "→", status, json.dumps(data, ensure_ascii=False)[:600])


def status():
    show("status", *ask("GET", "/status"))


def send(label, raw, key=None):
    body = {"audio": base64.b64encode(raw).decode(), "key": key or uuid.uuid4().hex,
            "context": {"field_label": "接口核对"}}
    st, data = ask("POST", "/recognize", body)
    show(label, st, data)
    return st, data


def silence():
    status()
    send("silence 2s", wav(2))
    status()


def bad():
    send("not audio", b"this is not a wav file at all, just some text" * 20)
    send("too short 0.1s", wav(0.1))
    send("too long 70s", wav(70))
    status()


def real(path):
    with open(path, "rb") as fh:
        raw = fh.read()
    status()
    key = uuid.uuid4().hex
    send("first", raw, key)
    send("same key again (must be replayed, not billed twice)", raw, key)
    status()


if __name__ == "__main__":
    cmd = sys.argv[1] if len(sys.argv) > 1 else "status"
    if cmd == "status":
        status()
    elif cmd == "silence":
        silence()
    elif cmd == "bad":
        bad()
    elif cmd == "wav" and len(sys.argv) > 2:
        real(sys.argv[2])
    else:
        say(__doc__)
