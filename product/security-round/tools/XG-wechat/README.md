# XG · 公众号替身 + S02-1 攻击脚本（给 R18 复测用）

RT1 在共享靶场 RG 没能复测 S02-1 整条路线，因为 RG 自带的假微信（`range/srv/stub.mjs`）对任何换码请求都只回同一个固定 openid `orange1`，走不完「扫码自检」，也没法让管理员的微信冒充成员。这里给一个**可编程**的假微信和一份端到端攻击脚本，没参与修复的人也能独立重跑。

本目录三样东西：

| 文件 | 作用 |
|---|---|
| `fake-weixin.mjs` | 可编程假微信。可以指定「这一次换码返回哪个微信身份」，所以能走完扫码自检、能让管理员的微信冒充成员 |
| `attack.mjs` | S02-1 整条攻击路线，端到端，只走 HTTP。退出码 0 = 全按预期 |
| `config.example.json` | attack.mjs 的配置样例 |

> 这套脚本在 XG 自己的隔离栈（users + company + 网关真起、真 MySQL）上跑通过：修好前【攻击 1~7】几条会 FAIL（漏洞重现），修好后全 PASS。下面是接到 RG/RG2 的办法，R18 复测照做即可。**别在 RG 上重置/换版本**，用自建企业，做完清理。

## 一、可编程假微信怎么用

```
node fake-weixin.mjs 26410      # 只听 127.0.0.1:26410
```

指定「这一次换码返回哪个微信身份」，两种办法：

1. **写在授权码里**：`<appid>.<身份名>.<随便一个序号>`，例如 `wxoa_a.boss.7` → 在应用 `wxoa_a` 下、微信身份叫 `boss`。
2. **排队**（覆盖授权码里写的）：`curl -XPOST 127.0.0.1:26410/__next -d '{"who":"boss"}'`，下一次换码不管码里写谁都返回 `boss`。一次排多个：`-d '[{"who":"a"},{"who":"b"}]`。

和真微信一致：同一个人（`who` 相同）在不同 `appid` 下 openid 不同、unionid 相同；一个授权码只能换一次；只能在签发它的 `appid` 上换；头一次见到某个 `appid` 会记住它的密钥，以后对不上报密钥错。

运维接口（都是本地调试用，不鉴权）：`GET /__calls` 看最近请求（不含密钥）、`POST /__reset` 清空、`POST /__error {"path":"stable_token","reply":{...}}` 让某接口报错。

## 二、接到靶场（RG2，别动 RG）

1. 起一份自己的靶场或用 RG2，挂占用牌，造一家自己的企业（见 range README）：
   ```
   RANGE_WHO=R18 ./range.sh -n RG2 lock s02复测
   RANGE_WHO=R18 ./range.sh -n RG2 newco           # 得到企业编号（例如 102）和目录 run/co/r18-1/
   ```
2. 在靶场机上起可编程假微信（放在自己的工作目录里跑，别用 root）：
   ```
   ssh 靶场机;  node /路径/fake-weixin.mjs 26410
   ```
3. 把这家靶场的微信接口指到它（`set` 影响全栈，所以要挂着牌、在 RG2 上做）：
   ```
   RANGE_WHO=R18 ./range.sh -n RG2 set users:WEIXIN_API_BASE_URL=http://127.0.0.1:26410/weixin
   RANGE_WHO=R18 ./range.sh -n RG2 set company:WEIXIN_API_BASE_URL=http://127.0.0.1:26410/weixin
   RANGE_WHO=R18 ./range.sh -n RG2 set users:WECHAT_OPEN_APP_SECRET=range            # 开放平台密钥，和 code 里给假微信的一致
   ```
   （sns 开放平台换码也走 `WEIXIN_API_BASE_URL`；假微信两种前缀都认。）
4. 用公众号配置向导把企业 A 的公众号走到「打开自动登录」。向导要走 appid/密钥校验 + 扫码自检；自检那一步换码时，先 `POST /__next {"who":"boss"}` 指定自检身份。appid 用例如 `wxoa_a`，第一次保存密钥时假微信会记住它。
5. 造一个「受害人」：在企业 A 里加一个成员，并让这个成员是另一家企业 B 的所有者（自建第二家企业时用同一个手机号/账号）。记下受害人的 `user_id`。

## 三、跑攻击脚本

```
cp config.example.json config.json    # 改 base、企业编号、受害人 user_id、管理员口令或 token、appid
node attack.mjs config.json
```

- 修好的版本：应 `attack: 7 过 0 败`，退出码 0。
- 有漏洞的版本（R16 / 没打 XG 补丁）：【攻击 1】拿到了登录，【攻击 2~7】里若干条也会 FAIL —— 这就是 S02-1 重现。

## 四、这条路线查的是什么（和规则对应）

| 步骤 | 规则 |
|---|---|
| 攻击 1 | 自动登录只认本人亲自确认过的绑定；管理员代绑只收通知，不能用来登录 |
| 攻击 2、5、6、7 | 自动登录的令牌不能做绑微信、改密、建企业、退出全部设备这类账号级操作 |
| 攻击 3、4 | 令牌限定在本企业，不能顺着受害人的开放平台微信进他别的企业 |

**不要自己宣布复测通过**：把输出和接法留给总控/R18 判。
