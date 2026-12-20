# -*- coding: utf-8 -*-
"""调一下消息中心的接口，把状态码和原始回答打出来。

  python peek_msg.py <动作> [键=值 …]      例：python peek_msg.py companymessagedetail id=1
"""
import json
import sys

from common import client, say, write_json
from messages import crontab

c = client()
body = dict(a.split("=", 1) for a in sys.argv[2:])
status, data = crontab(c, sys.argv[1], body)
write_json("msg-%s.json" % sys.argv[1], data)
say(status, data[:3000] if isinstance(data, str) else json.dumps(data, ensure_ascii=False)[:3000])
