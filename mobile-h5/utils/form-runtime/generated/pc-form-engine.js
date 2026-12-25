/**
 * 自动生成，不要手改。来源：电脑端 vueweb 源码；生成方法见 cli/gen-pc-engine.mjs。
 */
/* eslint-disable */
const jdyHasOwn = (target, key) => Object.prototype.hasOwnProperty.call(target, key)
var __create = Object.create;
var __defProp = Object.defineProperty;
var __getOwnPropDesc = Object.getOwnPropertyDescriptor;
var __getOwnPropNames = Object.getOwnPropertyNames;
var __getProtoOf = Object.getPrototypeOf;
var __hasOwnProp = Object.prototype.hasOwnProperty;
var __defNormalProp = (obj, key, value) => key in obj ? __defProp(obj, key, { enumerable: true, configurable: true, writable: true, value }) : obj[key] = value;
var __commonJS = (cb, mod) => function __require() {
  return mod || (0, cb[__getOwnPropNames(cb)[0]])((mod = { exports: {} }).exports, mod), mod.exports;
};
var __copyProps = (to, from, except, desc) => {
  if (from && typeof from === "object" || typeof from === "function") {
    for (let key of __getOwnPropNames(from))
      if (!__hasOwnProp.call(to, key) && key !== except)
        __defProp(to, key, { get: () => from[key], enumerable: !(desc = __getOwnPropDesc(from, key)) || desc.enumerable });
  }
  return to;
};
var __toESM = (mod, isNodeMode, target) => (target = mod != null ? __create(__getProtoOf(mod)) : {}, __copyProps(
  // If the importer is in node compatibility mode or this is not an ESM
  // file that has been converted to a CommonJS file using a Babel-
  // compatible transform (i.e. "__esModule" has not been set), then set
  // "default" to the CommonJS "module.exports" for node compatibility.
  isNodeMode || !mod || !mod.__esModule ? __defProp(target, "default", { value: mod, enumerable: true }) : target,
  mod
));
var __publicField = (obj, key, value) => __defNormalProp(obj, typeof key !== "symbol" ? key + "" : key, value);

// ../../../../opt/jdy2/vueweb/node_modules/.pnpm/dayjs@1.11.18/node_modules/dayjs/dayjs.min.js
var require_dayjs_min = __commonJS({
  "../../../../opt/jdy2/vueweb/node_modules/.pnpm/dayjs@1.11.18/node_modules/dayjs/dayjs.min.js"(exports, module) {
    !(function(t, e) {
      "object" == typeof exports && "undefined" != typeof module ? module.exports = e() : "function" == typeof define && define.amd ? define(e) : (t = "undefined" != typeof globalThis ? globalThis : t || self).dayjs = e();
    })(exports, (function() {
      "use strict";
      var t = 1e3, e = 6e4, n = 36e5, r = "millisecond", i = "second", s = "minute", u = "hour", a = "day", o = "week", c = "month", f = "quarter", h = "year", d = "date", l = "Invalid Date", $ = /^(\d{4})[-/]?(\d{1,2})?[-/]?(\d{0,2})[Tt\s]*(\d{1,2})?:?(\d{1,2})?:?(\d{1,2})?[.:]?(\d+)?$/, y = /\[([^\]]+)]|Y{1,4}|M{1,4}|D{1,2}|d{1,4}|H{1,2}|h{1,2}|a|A|m{1,2}|s{1,2}|Z{1,2}|SSS/g, M = { name: "en", weekdays: "Sunday_Monday_Tuesday_Wednesday_Thursday_Friday_Saturday".split("_"), months: "January_February_March_April_May_June_July_August_September_October_November_December".split("_"), ordinal: function(t2) {
        var e2 = ["th", "st", "nd", "rd"], n2 = t2 % 100;
        return "[" + t2 + (e2[(n2 - 20) % 10] || e2[n2] || e2[0]) + "]";
      } }, m = function(t2, e2, n2) {
        var r2 = String(t2);
        return !r2 || r2.length >= e2 ? t2 : "" + Array(e2 + 1 - r2.length).join(n2) + t2;
      }, v = { s: m, z: function(t2) {
        var e2 = -t2.utcOffset(), n2 = Math.abs(e2), r2 = Math.floor(n2 / 60), i2 = n2 % 60;
        return (e2 <= 0 ? "+" : "-") + m(r2, 2, "0") + ":" + m(i2, 2, "0");
      }, m: function t2(e2, n2) {
        if (e2.date() < n2.date()) return -t2(n2, e2);
        var r2 = 12 * (n2.year() - e2.year()) + (n2.month() - e2.month()), i2 = e2.clone().add(r2, c), s2 = n2 - i2 < 0, u2 = e2.clone().add(r2 + (s2 ? -1 : 1), c);
        return +(-(r2 + (n2 - i2) / (s2 ? i2 - u2 : u2 - i2)) || 0);
      }, a: function(t2) {
        return t2 < 0 ? Math.ceil(t2) || 0 : Math.floor(t2);
      }, p: function(t2) {
        return { M: c, y: h, w: o, d: a, D: d, h: u, m: s, s: i, ms: r, Q: f }[t2] || String(t2 || "").toLowerCase().replace(/s$/, "");
      }, u: function(t2) {
        return void 0 === t2;
      } }, g = "en", D = {};
      D[g] = M;
      var p = "$isDayjsObject", S = function(t2) {
        return t2 instanceof _ || !(!t2 || !t2[p]);
      }, w = function t2(e2, n2, r2) {
        var i2;
        if (!e2) return g;
        if ("string" == typeof e2) {
          var s2 = e2.toLowerCase();
          D[s2] && (i2 = s2), n2 && (D[s2] = n2, i2 = s2);
          var u2 = e2.split("-");
          if (!i2 && u2.length > 1) return t2(u2[0]);
        } else {
          var a2 = e2.name;
          D[a2] = e2, i2 = a2;
        }
        return !r2 && i2 && (g = i2), i2 || !r2 && g;
      }, O = function(t2, e2) {
        if (S(t2)) return t2.clone();
        var n2 = "object" == typeof e2 ? e2 : {};
        return n2.date = t2, n2.args = arguments, new _(n2);
      }, b = v;
      b.l = w, b.i = S, b.w = function(t2, e2) {
        return O(t2, { locale: e2.$L, utc: e2.$u, x: e2.$x, $offset: e2.$offset });
      };
      var _ = (function() {
        function M2(t2) {
          this.$L = w(t2.locale, null, true), this.parse(t2), this.$x = this.$x || t2.x || {}, this[p] = true;
        }
        var m2 = M2.prototype;
        return m2.parse = function(t2) {
          this.$d = (function(t3) {
            var e2 = t3.date, n2 = t3.utc;
            if (null === e2) return /* @__PURE__ */ new Date(NaN);
            if (b.u(e2)) return /* @__PURE__ */ new Date();
            if (e2 instanceof Date) return new Date(e2);
            if ("string" == typeof e2 && !/Z$/i.test(e2)) {
              var r2 = e2.match($);
              if (r2) {
                var i2 = r2[2] - 1 || 0, s2 = (r2[7] || "0").substring(0, 3);
                return n2 ? new Date(Date.UTC(r2[1], i2, r2[3] || 1, r2[4] || 0, r2[5] || 0, r2[6] || 0, s2)) : new Date(r2[1], i2, r2[3] || 1, r2[4] || 0, r2[5] || 0, r2[6] || 0, s2);
              }
            }
            return new Date(e2);
          })(t2), this.init();
        }, m2.init = function() {
          var t2 = this.$d;
          this.$y = t2.getFullYear(), this.$M = t2.getMonth(), this.$D = t2.getDate(), this.$W = t2.getDay(), this.$H = t2.getHours(), this.$m = t2.getMinutes(), this.$s = t2.getSeconds(), this.$ms = t2.getMilliseconds();
        }, m2.$utils = function() {
          return b;
        }, m2.isValid = function() {
          return !(this.$d.toString() === l);
        }, m2.isSame = function(t2, e2) {
          var n2 = O(t2);
          return this.startOf(e2) <= n2 && n2 <= this.endOf(e2);
        }, m2.isAfter = function(t2, e2) {
          return O(t2) < this.startOf(e2);
        }, m2.isBefore = function(t2, e2) {
          return this.endOf(e2) < O(t2);
        }, m2.$g = function(t2, e2, n2) {
          return b.u(t2) ? this[e2] : this.set(n2, t2);
        }, m2.unix = function() {
          return Math.floor(this.valueOf() / 1e3);
        }, m2.valueOf = function() {
          return this.$d.getTime();
        }, m2.startOf = function(t2, e2) {
          var n2 = this, r2 = !!b.u(e2) || e2, f2 = b.p(t2), l2 = function(t3, e3) {
            var i2 = b.w(n2.$u ? Date.UTC(n2.$y, e3, t3) : new Date(n2.$y, e3, t3), n2);
            return r2 ? i2 : i2.endOf(a);
          }, $2 = function(t3, e3) {
            return b.w(n2.toDate()[t3].apply(n2.toDate("s"), (r2 ? [0, 0, 0, 0] : [23, 59, 59, 999]).slice(e3)), n2);
          }, y2 = this.$W, M3 = this.$M, m3 = this.$D, v2 = "set" + (this.$u ? "UTC" : "");
          switch (f2) {
            case h:
              return r2 ? l2(1, 0) : l2(31, 11);
            case c:
              return r2 ? l2(1, M3) : l2(0, M3 + 1);
            case o:
              var g2 = this.$locale().weekStart || 0, D2 = (y2 < g2 ? y2 + 7 : y2) - g2;
              return l2(r2 ? m3 - D2 : m3 + (6 - D2), M3);
            case a:
            case d:
              return $2(v2 + "Hours", 0);
            case u:
              return $2(v2 + "Minutes", 1);
            case s:
              return $2(v2 + "Seconds", 2);
            case i:
              return $2(v2 + "Milliseconds", 3);
            default:
              return this.clone();
          }
        }, m2.endOf = function(t2) {
          return this.startOf(t2, false);
        }, m2.$set = function(t2, e2) {
          var n2, o2 = b.p(t2), f2 = "set" + (this.$u ? "UTC" : ""), l2 = (n2 = {}, n2[a] = f2 + "Date", n2[d] = f2 + "Date", n2[c] = f2 + "Month", n2[h] = f2 + "FullYear", n2[u] = f2 + "Hours", n2[s] = f2 + "Minutes", n2[i] = f2 + "Seconds", n2[r] = f2 + "Milliseconds", n2)[o2], $2 = o2 === a ? this.$D + (e2 - this.$W) : e2;
          if (o2 === c || o2 === h) {
            var y2 = this.clone().set(d, 1);
            y2.$d[l2]($2), y2.init(), this.$d = y2.set(d, Math.min(this.$D, y2.daysInMonth())).$d;
          } else l2 && this.$d[l2]($2);
          return this.init(), this;
        }, m2.set = function(t2, e2) {
          return this.clone().$set(t2, e2);
        }, m2.get = function(t2) {
          return this[b.p(t2)]();
        }, m2.add = function(r2, f2) {
          var d2, l2 = this;
          r2 = Number(r2);
          var $2 = b.p(f2), y2 = function(t2) {
            var e2 = O(l2);
            return b.w(e2.date(e2.date() + Math.round(t2 * r2)), l2);
          };
          if ($2 === c) return this.set(c, this.$M + r2);
          if ($2 === h) return this.set(h, this.$y + r2);
          if ($2 === a) return y2(1);
          if ($2 === o) return y2(7);
          var M3 = (d2 = {}, d2[s] = e, d2[u] = n, d2[i] = t, d2)[$2] || 1, m3 = this.$d.getTime() + r2 * M3;
          return b.w(m3, this);
        }, m2.subtract = function(t2, e2) {
          return this.add(-1 * t2, e2);
        }, m2.format = function(t2) {
          var e2 = this, n2 = this.$locale();
          if (!this.isValid()) return n2.invalidDate || l;
          var r2 = t2 || "YYYY-MM-DDTHH:mm:ssZ", i2 = b.z(this), s2 = this.$H, u2 = this.$m, a2 = this.$M, o2 = n2.weekdays, c2 = n2.months, f2 = n2.meridiem, h2 = function(t3, n3, i3, s3) {
            return t3 && (t3[n3] || t3(e2, r2)) || i3[n3].slice(0, s3);
          }, d2 = function(t3) {
            return b.s(s2 % 12 || 12, t3, "0");
          }, $2 = f2 || function(t3, e3, n3) {
            var r3 = t3 < 12 ? "AM" : "PM";
            return n3 ? r3.toLowerCase() : r3;
          };
          return r2.replace(y, (function(t3, r3) {
            return r3 || (function(t4) {
              switch (t4) {
                case "YY":
                  return String(e2.$y).slice(-2);
                case "YYYY":
                  return b.s(e2.$y, 4, "0");
                case "M":
                  return a2 + 1;
                case "MM":
                  return b.s(a2 + 1, 2, "0");
                case "MMM":
                  return h2(n2.monthsShort, a2, c2, 3);
                case "MMMM":
                  return h2(c2, a2);
                case "D":
                  return e2.$D;
                case "DD":
                  return b.s(e2.$D, 2, "0");
                case "d":
                  return String(e2.$W);
                case "dd":
                  return h2(n2.weekdaysMin, e2.$W, o2, 2);
                case "ddd":
                  return h2(n2.weekdaysShort, e2.$W, o2, 3);
                case "dddd":
                  return o2[e2.$W];
                case "H":
                  return String(s2);
                case "HH":
                  return b.s(s2, 2, "0");
                case "h":
                  return d2(1);
                case "hh":
                  return d2(2);
                case "a":
                  return $2(s2, u2, true);
                case "A":
                  return $2(s2, u2, false);
                case "m":
                  return String(u2);
                case "mm":
                  return b.s(u2, 2, "0");
                case "s":
                  return String(e2.$s);
                case "ss":
                  return b.s(e2.$s, 2, "0");
                case "SSS":
                  return b.s(e2.$ms, 3, "0");
                case "Z":
                  return i2;
              }
              return null;
            })(t3) || i2.replace(":", "");
          }));
        }, m2.utcOffset = function() {
          return 15 * -Math.round(this.$d.getTimezoneOffset() / 15);
        }, m2.diff = function(r2, d2, l2) {
          var $2, y2 = this, M3 = b.p(d2), m3 = O(r2), v2 = (m3.utcOffset() - this.utcOffset()) * e, g2 = this - m3, D2 = function() {
            return b.m(y2, m3);
          };
          switch (M3) {
            case h:
              $2 = D2() / 12;
              break;
            case c:
              $2 = D2();
              break;
            case f:
              $2 = D2() / 3;
              break;
            case o:
              $2 = (g2 - v2) / 6048e5;
              break;
            case a:
              $2 = (g2 - v2) / 864e5;
              break;
            case u:
              $2 = g2 / n;
              break;
            case s:
              $2 = g2 / e;
              break;
            case i:
              $2 = g2 / t;
              break;
            default:
              $2 = g2;
          }
          return l2 ? $2 : b.a($2);
        }, m2.daysInMonth = function() {
          return this.endOf(c).$D;
        }, m2.$locale = function() {
          return D[this.$L];
        }, m2.locale = function(t2, e2) {
          if (!t2) return this.$L;
          var n2 = this.clone(), r2 = w(t2, e2, true);
          return r2 && (n2.$L = r2), n2;
        }, m2.clone = function() {
          return b.w(this.$d, this);
        }, m2.toDate = function() {
          return new Date(this.valueOf());
        }, m2.toJSON = function() {
          return this.isValid() ? this.toISOString() : null;
        }, m2.toISOString = function() {
          return this.$d.toISOString();
        }, m2.toString = function() {
          return this.$d.toUTCString();
        }, M2;
      })(), k = _.prototype;
      return O.prototype = k, [["$ms", r], ["$s", i], ["$m", s], ["$H", u], ["$W", a], ["$M", c], ["$y", h], ["$D", d]].forEach((function(t2) {
        k[t2[1]] = function(e2) {
          return this.$g(e2, t2[0], t2[1]);
        };
      })), O.extend = function(t2, e2) {
        return t2.$i || (t2(e2, _, O), t2.$i = true), O;
      }, O.locale = w, O.isDayjs = S, O.unix = function(t2) {
        return O(1e3 * t2);
      }, O.en = D[g], O.Ls = D, O.p = {}, O;
    }));
  }
});

// src/views/basic-settings/data-factory/utils/formulaNumericParse.ts
function parseNumericish(value) {
  if (value == null) return 0;
  if (typeof value === "boolean") return value ? 1 : 0;
  if (typeof value === "number") return Number.isFinite(value) ? value : 0;
  let s = String(value).trim();
  if (s === "") return 0;
  const percentMatch = /^(-?[\d.,]+)\s*[%％]$/.exec(s);
  if (percentMatch) {
    const n2 = Number(percentMatch[1].replace(/,/g, ""));
    return Number.isFinite(n2) ? n2 / 100 : 0;
  }
  s = s.replace(/,/g, "");
  const n = Number(s);
  return Number.isFinite(n) ? n : 0;
}

// src/views/basic-settings/data-factory/utils/pinyinInitialLite.ts
var ENTRIES = [
  ["阿", "A"],
  ["啊", "A"],
  ["埃", "A"],
  ["爱", "A"],
  ["安", "A"],
  ["按", "A"],
  ["八", "B"],
  ["白", "B"],
  ["百", "B"],
  ["班", "B"],
  ["办", "B"],
  ["包", "B"],
  ["保", "B"],
  ["报", "B"],
  ["北", "B"],
  ["本", "B"],
  ["比", "B"],
  ["必", "B"],
  ["边", "B"],
  ["变", "B"],
  ["标", "B"],
  ["表", "B"],
  ["别", "B"],
  ["部", "B"],
  ["财", "C"],
  ["参", "C"],
  ["仓", "C"],
  ["操", "C"],
  ["层", "C"],
  ["差", "C"],
  ["产", "C"],
  ["长", "C"],
  ["常", "C"],
  ["场", "C"],
  ["车", "C"],
  ["成", "C"],
  ["城", "C"],
  ["程", "C"],
  ["持", "C"],
  ["充", "C"],
  ["出", "C"],
  ["处", "C"],
  ["传", "C"],
  ["创", "C"],
  ["次", "C"],
  ["从", "C"],
  ["存", "C"],
  ["错", "C"],
  ["大", "D"],
  ["代", "D"],
  ["单", "D"],
  ["担", "D"],
  ["当", "D"],
  ["党", "D"],
  ["到", "D"],
  ["道", "D"],
  ["得", "D"],
  ["的", "D"],
  ["等", "D"],
  ["低", "D"],
  ["地", "D"],
  ["第", "D"],
  ["点", "D"],
  ["电", "D"],
  ["店", "D"],
  ["定", "D"],
  ["东", "D"],
  ["动", "D"],
  ["度", "D"],
  ["断", "D"],
  ["对", "D"],
  ["多", "D"],
  ["额", "E"],
  ["恶", "E"],
  ["二", "E"],
  ["发", "F"],
  ["法", "F"],
  ["反", "F"],
  ["方", "F"],
  ["房", "F"],
  ["放", "F"],
  ["非", "F"],
  ["费", "F"],
  ["分", "F"],
  ["风", "F"],
  ["服", "F"],
  ["府", "F"],
  ["付", "F"],
  ["负", "F"],
  ["附", "F"],
  ["复", "F"],
  ["该", "G"],
  ["改", "G"],
  ["干", "G"],
  ["高", "G"],
  ["告", "G"],
  ["个", "G"],
  ["各", "G"],
  ["给", "G"],
  ["根", "G"],
  ["更", "G"],
  ["工", "G"],
  ["公", "G"],
  ["功", "G"],
  ["共", "G"],
  ["构", "G"],
  ["古", "G"],
  ["固", "G"],
  ["故", "G"],
  ["关", "G"],
  ["管", "G"],
  ["光", "G"],
  ["广", "G"],
  ["规", "G"],
  ["国", "G"],
  ["果", "G"],
  ["过", "G"],
  ["海", "H"],
  ["含", "H"],
  ["函", "H"],
  ["行", "H"],
  ["好", "H"],
  ["号", "H"],
  ["合", "H"],
  ["和", "H"],
  ["河", "H"],
  ["黑", "H"],
  ["很", "H"],
  ["红", "H"],
  ["后", "H"],
  ["候", "H"],
  ["呼", "H"],
  ["护", "H"],
  ["花", "H"],
  ["华", "H"],
  ["化", "H"],
  ["划", "H"],
  ["回", "H"],
  ["会", "H"],
  ["汇", "H"],
  ["活", "H"],
  ["火", "H"],
  ["货", "H"],
  ["获", "H"],
  ["机", "J"],
  ["及", "J"],
  ["级", "J"],
  ["即", "J"],
  ["集", "J"],
  ["几", "J"],
  ["计", "J"],
  ["记", "J"],
  ["技", "J"],
  ["际", "J"],
  ["加", "J"],
  ["家", "J"],
  ["价", "J"],
  ["间", "J"],
  ["建", "J"],
  ["将", "J"],
  ["交", "J"],
  ["角", "J"],
  ["叫", "J"],
  ["教", "J"],
  ["接", "J"],
  ["节", "J"],
  ["结", "J"],
  ["解", "J"],
  ["今", "J"],
  ["金", "J"],
  ["进", "J"],
  ["近", "J"],
  ["经", "J"],
  ["精", "J"],
  ["九", "J"],
  ["就", "J"],
  ["局", "J"],
  ["举", "J"],
  ["句", "J"],
  ["具", "J"],
  ["据", "J"],
  ["决", "J"],
  ["绝", "J"],
  ["均", "J"],
  ["卡", "K"],
  ["开", "K"],
  ["看", "K"],
  ["考", "K"],
  ["科", "K"],
  ["可", "K"],
  ["克", "K"],
  ["客", "K"],
  ["课", "K"],
  ["空", "K"],
  ["口", "K"],
  ["快", "K"],
  ["宽", "K"],
  ["况", "K"],
  ["困", "K"],
  ["扩", "K"],
  ["拉", "L"],
  ["来", "L"],
  ["蓝", "L"],
  ["劳", "L"],
  ["老", "L"],
  ["类", "L"],
  ["冷", "L"],
  ["离", "L"],
  ["理", "L"],
  ["力", "L"],
  ["历", "L"],
  ["立", "L"],
  ["利", "L"],
  ["例", "L"],
  ["连", "L"],
  ["联", "L"],
  ["两", "L"],
  ["量", "L"],
  ["列", "L"],
  ["林", "L"],
  ["临", "L"],
  ["零", "L"],
  ["领", "L"],
  ["流", "L"],
  ["六", "L"],
  ["龙", "L"],
  ["路", "L"],
  ["录", "L"],
  ["旅", "L"],
  ["绿", "L"],
  ["论", "L"],
  ["落", "L"],
  ["马", "M"],
  ["买", "M"],
  ["卖", "M"],
  ["满", "M"],
  ["毛", "M"],
  ["么", "M"],
  ["没", "M"],
  ["每", "M"],
  ["美", "M"],
  ["门", "M"],
  ["面", "M"],
  ["民", "M"],
  ["名", "M"],
  ["明", "M"],
  ["命", "M"],
  ["模", "M"],
  ["末", "M"],
  ["母", "M"],
  ["目", "M"],
  ["拿", "N"],
  ["那", "N"],
  ["内", "N"],
  ["能", "N"],
  ["你", "N"],
  ["年", "N"],
  ["念", "N"],
  ["农", "N"],
  ["女", "N"],
  ["欧", "O"],
  ["排", "P"],
  ["派", "P"],
  ["判", "P"],
  ["配", "P"],
  ["批", "P"],
  ["皮", "P"],
  ["片", "P"],
  ["票", "P"],
  ["品", "P"],
  ["平", "P"],
  ["评", "P"],
  ["破", "P"],
  ["普", "P"],
  ["七", "Q"],
  ["期", "Q"],
  ["齐", "Q"],
  ["其", "Q"],
  ["奇", "Q"],
  ["起", "Q"],
  ["气", "Q"],
  ["千", "Q"],
  ["前", "Q"],
  ["钱", "Q"],
  ["强", "Q"],
  ["切", "Q"],
  ["且", "Q"],
  ["亲", "Q"],
  ["清", "Q"],
  ["情", "Q"],
  ["请", "Q"],
  ["求", "Q"],
  ["区", "Q"],
  ["取", "Q"],
  ["去", "Q"],
  ["全", "Q"],
  ["权", "Q"],
  ["确", "Q"],
  ["然", "R"],
  ["让", "R"],
  ["人", "R"],
  ["认", "R"],
  ["任", "R"],
  ["日", "R"],
  ["容", "R"],
  ["如", "R"],
  ["入", "R"],
  ["三", "S"],
  ["色", "S"],
  ["山", "S"],
  ["商", "S"],
  ["上", "S"],
  ["少", "S"],
  ["设", "S"],
  ["社", "S"],
  ["身", "S"],
  ["深", "S"],
  ["神", "S"],
  ["生", "S"],
  ["声", "S"],
  ["省", "S"],
  ["失", "S"],
  ["十", "S"],
  ["时", "S"],
  ["实", "S"],
  ["使", "S"],
  ["世", "S"],
  ["事", "S"],
  ["是", "S"],
  ["手", "S"],
  ["首", "S"],
  ["受", "S"],
  ["书", "S"],
  ["数", "S"],
  ["双", "S"],
  ["水", "S"],
  ["说", "S"],
  ["司", "S"],
  ["四", "S"],
  ["送", "S"],
  ["算", "S"],
  ["随", "S"],
  ["他", "T"],
  ["它", "T"],
  ["她", "T"],
  ["台", "T"],
  ["太", "T"],
  ["态", "T"],
  ["谈", "T"],
  ["特", "T"],
  ["提", "T"],
  ["题", "T"],
  ["体", "T"],
  ["天", "T"],
  ["条", "T"],
  ["铁", "T"],
  ["听", "T"],
  ["通", "T"],
  ["同", "T"],
  ["统", "T"],
  ["头", "T"],
  ["投", "T"],
  ["图", "T"],
  ["土", "T"],
  ["团", "T"],
  ["推", "T"],
  ["退", "T"],
  ["外", "W"],
  ["完", "W"],
  ["万", "W"],
  ["网", "W"],
  ["往", "W"],
  ["望", "W"],
  ["危", "W"],
  ["为", "W"],
  ["维", "W"],
  ["委", "W"],
  ["卫", "W"],
  ["未", "W"],
  ["位", "W"],
  ["文", "W"],
  ["问", "W"],
  ["我", "W"],
  ["无", "W"],
  ["五", "W"],
  ["物", "W"],
  ["务", "W"],
  ["系", "X"],
  ["下", "X"],
  ["先", "X"],
  ["现", "X"],
  ["线", "X"],
  ["限", "X"],
  ["相", "X"],
  ["项", "X"],
  ["消", "X"],
  ["小", "X"],
  ["校", "X"],
  ["协", "X"],
  ["写", "X"],
  ["新", "X"],
  ["信", "X"],
  ["形", "X"],
  ["型", "X"],
  ["修", "X"],
  ["须", "X"],
  ["需", "X"],
  ["许", "X"],
  ["序", "X"],
  ["续", "X"],
  ["宣", "X"],
  ["学", "X"],
  ["血", "X"],
  ["寻", "X"],
  ["训", "X"],
  ["压", "Y"],
  ["牙", "Y"],
  ["亚", "Y"],
  ["烟", "Y"],
  ["严", "Y"],
  ["言", "Y"],
  ["研", "Y"],
  ["验", "Y"],
  ["阳", "Y"],
  ["样", "Y"],
  ["要", "Y"],
  ["业", "Y"],
  ["一", "Y"],
  ["医", "Y"],
  ["依", "Y"],
  ["已", "Y"],
  ["以", "Y"],
  ["艺", "Y"],
  ["易", "Y"],
  ["益", "Y"],
  ["意", "Y"],
  ["因", "Y"],
  ["银", "Y"],
  ["引", "Y"],
  ["应", "Y"],
  ["英", "Y"],
  ["营", "Y"],
  ["影", "Y"],
  ["用", "Y"],
  ["优", "Y"],
  ["由", "Y"],
  ["游", "Y"],
  ["有", "Y"],
  ["又", "Y"],
  ["于", "Y"],
  ["余", "Y"],
  ["鱼", "Y"],
  ["语", "Y"],
  ["育", "Y"],
  ["元", "Y"],
  ["原", "Y"],
  ["圆", "Y"],
  ["远", "Y"],
  ["院", "Y"],
  ["月", "Y"],
  ["云", "Y"],
  ["运", "Y"],
  ["再", "Z"],
  ["在", "Z"],
  ["早", "Z"],
  ["造", "Z"],
  ["则", "Z"],
  ["责", "Z"],
  ["怎", "Z"],
  ["增", "Z"],
  ["展", "Z"],
  ["站", "Z"],
  ["张", "Z"],
  ["章", "Z"],
  ["掌", "Z"],
  ["招", "Z"],
  ["找", "Z"],
  ["照", "Z"],
  ["者", "Z"],
  ["这", "Z"],
  ["真", "Z"],
  ["阵", "Z"],
  ["振", "Z"],
  ["镇", "Z"],
  ["争", "Z"],
  ["整", "Z"],
  ["正", "Z"],
  ["政", "Z"],
  ["之", "Z"],
  ["支", "Z"],
  ["知", "Z"],
  ["直", "Z"],
  ["值", "Z"],
  ["职", "Z"],
  ["只", "Z"],
  ["指", "Z"],
  ["至", "Z"],
  ["制", "Z"],
  ["治", "Z"],
  ["中", "Z"],
  ["终", "Z"],
  ["种", "Z"],
  ["重", "Z"],
  ["周", "Z"],
  ["主", "Z"],
  ["住", "Z"],
  ["注", "Z"],
  ["专", "Z"],
  ["转", "Z"],
  ["装", "Z"],
  ["状", "Z"],
  ["准", "Z"],
  ["子", "Z"],
  ["自", "Z"],
  ["字", "Z"],
  ["总", "Z"],
  ["走", "Z"],
  ["租", "Z"],
  ["组", "Z"],
  ["最", "Z"],
  ["作", "Z"],
  ["做", "Z"]
];
var MAP = Object.freeze(Object.fromEntries(ENTRIES));
function pinyinHeadCharLite(s) {
  let out = "";
  for (const ch of s) {
    if (/[A-Za-z]/.test(ch)) {
      out += ch.toUpperCase();
      continue;
    }
    const h = MAP[ch];
    if (h) out += h;
  }
  return out;
}

// src/views/basic-settings/data-factory/utils/cleanNodePreview.ts
function rowGet(row, field) {
  const f = field.trim();
  if (f === "") return null;
  if (jdyHasOwn(row, f)) return row[f];
  for (const k of Object.keys(row)) {
    if (String(k) === f) return row[k];
  }
  return null;
}
function isPlainTextLiteral(expr) {
  const t = expr.trim();
  if (t === "") return false;
  if (t[0] === "'" || t[0] === '"') return true;
  if (/\[[^\]]+\]/.test(t)) return false;
  if (/[A-Za-z_\u4E00-\u9FFF][\w\u4E00-\u9FFF]*\s*\(/u.test(t)) return false;
  if (/^[\d.+\-*\/()\s]+$/.test(t)) return false;
  return true;
}
function numberToken(f) {
  if (!Number.isFinite(f)) return "0";
  const s = f.toFixed(12).replace(/\.?0+$/, "");
  return s === "" || s === "-" ? "0" : s;
}
function parseAddSub(s, i) {
  let v = parseMulDiv(s, i);
  while (i.pos < s.length) {
    const op = s[i.pos];
    if (op !== "+" && op !== "-") break;
    i.pos++;
    const r = parseMulDiv(s, i);
    v = op === "+" ? v + r : v - r;
  }
  return v;
}
function parseMulDiv(s, i) {
  let v = parseUnary(s, i);
  while (i.pos < s.length) {
    const op = s[i.pos];
    if (op !== "*" && op !== "/") break;
    i.pos++;
    const r = parseUnary(s, i);
    v = op === "*" ? v * r : r !== 0 ? v / r : 0;
  }
  return v;
}
function parseUnary(s, i) {
  if (i.pos < s.length && s[i.pos] === "-") {
    i.pos++;
    return -parseUnary(s, i);
  }
  if (i.pos < s.length && s[i.pos] === "+") {
    i.pos++;
    return parseUnary(s, i);
  }
  return parsePrimary(s, i);
}
function parsePrimary(s, i) {
  if (i.pos >= s.length) return 0;
  if (s[i.pos] === "(") {
    i.pos++;
    const v = parseAddSub(s, i);
    if (i.pos < s.length && s[i.pos] === ")") i.pos++;
    return v;
  }
  const start = i.pos;
  while (i.pos < s.length && /[0-9.]/.test(s[i.pos])) i.pos++;
  if (start === i.pos) return 0;
  return Number(s.slice(start, i.pos)) || 0;
}
function evalNumeric(expr, row) {
  let e = expr.trim().replace(
    /\[\s*([^\]]+?)\s*\]/g,
    (_, name) => numberToken(toNumberish(rowGet(row, name.trim())))
  );
  e = e.replace(/\s+/g, "");
  if (e === "" || !/^[0-9+\-*\/().]+$/.test(e)) return 0;
  const i = { pos: 0 };
  const v = parseAddSub(e, i);
  return i.pos < e.length ? 0 : v;
}
function evalNumericArg(expr, row) {
  return /[A-Za-z_]\w*\(/.test(expr.replace(/\[[^\]]*\]/g, "")) ? evaluateNumericExpr(expr, row) : evalNumeric(expr, row);
}
function scanFormula(s) {
  const found = { call: false, compare: false, ampersand: false };
  let depth = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (c === "'" || c === '"') {
      for (i++; i < s.length && !(s[i] === c && s[i - 1] !== "\\"); i++) ;
    } else if (c === "[") {
      const close = s.indexOf("]", i);
      if (close > 0) i = close;
    } else if (c === "(") {
      if (depth === 0 && i > 0 && /\w/.test(s[i - 1])) found.call = true;
      depth++;
    } else if (c === ")") depth = Math.max(0, depth - 1);
    else if (c === "&") found.ampersand = true;
    else if (depth === 0 && (c === ">" || c === "<" || c === "=")) found.compare = true;
  }
  return found;
}
function isCallComparison(t) {
  if (![">", "<", "="].some((op) => findTopLevelOp(t, op) !== null)) return false;
  const found = scanFormula(t);
  return found.call && found.compare;
}
var leading = null;
function continuesAfterCall(t, row) {
  if (!/^[A-Za-z_]\w*\(/.test(t)) return false;
  if (isCallComparison(t)) return true;
  const follows = (ops) => {
    const at = findLastTopLevelBinaryChar(t, ops);
    return at !== null && at < t.length - 1;
  };
  if (!follows("+-") && !follows("*/")) return false;
  let depth = 0;
  let end = t.indexOf("(");
  for (; end < t.length; end++) {
    if (t[end] === "(") depth++;
    else if (t[end] === ")" && --depth === 0) break;
  }
  const text = t.slice(0, end + 1);
  const value = evaluateFormulaAtomic(text, row);
  if (typeof value === "string" && value.trim() !== "" && !isNumberText(value)) return false;
  leading = { text, row, value };
  return true;
}
function isNumberText(value) {
  const s = value.trim().replace(/,/g, "");
  return Number.isFinite(Number(s.replace(/\s*[%％]$/, "") || "x"));
}
function balancedInner(expr, funcName) {
  const start = expr.toUpperCase().indexOf(funcName.toUpperCase());
  if (start < 0) return "";
  const open = start + funcName.length;
  if (open >= expr.length || expr[open] !== "(") return "";
  let depth = 0;
  for (let i = open; i < expr.length; i++) {
    const c = expr[i];
    if (c === "(") depth++;
    else if (c === ")") {
      depth--;
      if (depth === 0) return expr.slice(open + 1, i);
    }
  }
  return "";
}
function splitTopLevelComma(inner) {
  const parts = [];
  let buf = "";
  let depth = 0;
  let inQuote = null;
  for (let i = 0; i < inner.length; i++) {
    const ch = inner[i];
    if (inQuote) {
      buf += ch;
      if (ch === inQuote && (i === 0 || inner[i - 1] !== "\\")) inQuote = null;
      continue;
    }
    if ((ch === "'" || ch === '"') && (i === 0 || inner[i - 1] !== "\\")) {
      inQuote = ch;
      buf += ch;
      continue;
    }
    if (ch === "(") {
      depth++;
      buf += ch;
      continue;
    }
    if (ch === ")") {
      depth = Math.max(0, depth - 1);
      buf += ch;
      continue;
    }
    if (ch === "," && depth === 0) {
      parts.push(buf);
      buf = "";
      continue;
    }
    buf += ch;
  }
  if (buf !== "") parts.push(buf);
  return parts;
}
function stripQuotes(t) {
  const q = t[0];
  if ((q === "'" || q === '"') && t.length >= 2 && t.endsWith(q)) return t.slice(1, -1);
  return t;
}
function findTopLevelOp(s, op) {
  let depth = 0;
  let inQuote = null;
  for (let i = 0; i <= s.length - op.length; i++) {
    const ch = s[i];
    if (inQuote) {
      if (ch === inQuote && (i === 0 || s[i - 1] !== "\\")) inQuote = null;
      continue;
    }
    if (ch === "'" || ch === '"') {
      inQuote = ch;
      continue;
    }
    if (ch === "(") {
      depth++;
      continue;
    }
    if (ch === ")") {
      depth = Math.max(0, depth - 1);
      continue;
    }
    if (depth === 0 && s.slice(i, i + op.length) === op) return i;
  }
  return null;
}
function looseEq(a, b) {
  if (a == null && b == null) return true;
  if (a == null || b == null) return false;
  if (typeof a === "number" && typeof b === "number") return Math.abs(a - b) < 1e-9;
  if (typeof a === "number" && !Number.isNaN(Number(b))) return Math.abs(a - Number(b)) < 1e-9;
  return String(a).trim() === String(b).trim();
}
function cmpNumPair(a, b) {
  const fa = typeof a === "number" ? a : Number(String(a).trim());
  const fb = typeof b === "number" ? b : Number(String(b).trim());
  if (Number.isFinite(fa) && Number.isFinite(fb)) {
    if (fa < fb) return -1;
    if (fa > fb) return 1;
    return 0;
  }
  return String(a).localeCompare(String(b));
}
function operandValue(expr, row) {
  const e = expr.trim();
  if (e === "") return null;
  if (/^\[[^\]]+\]$/.test(e)) return rowGet(row, e.slice(1, -1).trim());
  if (isFinite(Number(e)) && e !== "") return Number(e);
  if (e[0] === "'" || e[0] === '"') return stripQuotes(e);
  return evaluateWithArithmetic(e, row);
}
function isTruthy(v) {
  if (v == null) return false;
  if (typeof v === "boolean") return v;
  if (typeof v === "number") return Math.abs(v) > 1e-12;
  if (typeof v === "string") {
    const s = v.trim();
    return s !== "" && s.toLowerCase() !== "false" && s !== "0";
  }
  return true;
}
function evalConditionOrNumeric(cond, row) {
  const c = cond.trim();
  for (const op of [">=", "<=", "!=", "<>", "==", "=", ">", "<"]) {
    const pos = findTopLevelOp(c, op);
    if (pos != null) {
      const l = c.slice(0, pos).trim();
      const r = c.slice(pos + op.length).trim();
      const lv = operandValue(l, row);
      const rv = operandValue(r, row);
      let o = op;
      if (op === "<>") o = "!=";
      else if (op === "==") o = "=";
      switch (o) {
        case "=":
          return looseEq(lv, rv);
        case "!=":
          return !looseEq(lv, rv);
        case ">":
          return cmpNumPair(lv, rv) > 0;
        case ">=":
          return cmpNumPair(lv, rv) >= 0;
        case "<":
          return cmpNumPair(lv, rv) < 0;
        case "<=":
          return cmpNumPair(lv, rv) <= 0;
        default:
          return false;
      }
    }
  }
  return isTruthy(evaluateWithArithmetic(c, row));
}
function evalIfs(expr, row) {
  const inner = balancedInner(expr, "IFS");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2 || parts.length % 2 !== 0) return null;
  for (let i = 0; i + 1 < parts.length; i += 2) {
    if (evalConditionOrNumeric(parts[i].trim(), row)) return evalGeneric(parts[i + 1].trim(), row);
  }
  return null;
}
function evalAnd(expr, row) {
  const inner = balancedInner(expr, "AND");
  const parts = splitTopLevelComma(inner);
  if (parts.length === 0) return false;
  for (const p of parts) {
    if (!evalConditionOrNumeric(p.trim(), row)) return false;
  }
  return true;
}
function evalOr(expr, row) {
  const inner = balancedInner(expr, "OR");
  const parts = splitTopLevelComma(inner);
  for (const p of parts) {
    if (evalConditionOrNumeric(p.trim(), row)) return true;
  }
  return false;
}
function evalXor(expr, row) {
  const inner = balancedInner(expr, "XOR");
  const parts = splitTopLevelComma(inner);
  let n = 0;
  for (const p of parts) {
    if (evalConditionOrNumeric(p.trim(), row)) n++;
  }
  return n % 2 === 1;
}
function evalNot(expr, row) {
  const inner = balancedInner(expr, "NOT");
  return !evalConditionOrNumeric(inner.trim(), row);
}
function isLogicEmptyValue(v) {
  if (v === null || v === void 0) return true;
  if (Array.isArray(v)) return v.length === 0;
  if (typeof v === "number") return Number.isNaN(v);
  if (typeof v === "string") return v.trim() === "";
  return false;
}
function evalHasEmptyText(expr, row) {
  const inner = balancedInner(expr, "HASEMPTYTEXT").trim();
  if (!inner) return false;
  const v = evalGeneric(inner, row);
  let arr = null;
  if (Array.isArray(v)) arr = v;
  else if (typeof v === "string") {
    try {
      const j = JSON.parse(v);
      if (Array.isArray(j)) arr = j;
    } catch (e) {
      return false;
    }
  }
  if (!arr) return false;
  return arr.some((x) => String(x != null ? x : "").trim() === "");
}
function evalTimeCompare(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "TIMECOMPARE"));
  const a = parseToDate(evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row));
  const b = parseToDate(evalStringy(((_b = parts[1]) != null ? _b : "").trim(), row));
  if (!a || !b) return false;
  return a.getTime() > b.getTime();
}
function evalNumberCompare(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "NUMBERCOMPARE"));
  const a = evalNumericArg(((_a = parts[0]) != null ? _a : "0").trim(), row);
  const b = evalNumericArg(((_b = parts[1]) != null ? _b : "0").trim(), row);
  return a > b;
}
function evalBinaryLogicCompare(expr, row, fn, op) {
  const parts = splitTopLevelComma(balancedInner(expr, fn));
  if (parts.length < 2) return false;
  const l = evalGeneric(parts[0].trim(), row);
  const r = evalGeneric(parts[1].trim(), row);
  const c = cmpNumPair(l, r);
  switch (op) {
    case "eq":
      return looseEq(l, r);
    case "ne":
      return !looseEq(l, r);
    case "gt":
      return c > 0;
    case "ge":
      return c >= 0;
    case "lt":
      return c < 0;
    default:
      return false;
  }
}
function evalLogicLeading(expr, row) {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("IFS(")) return evalIfs(t, row);
  if (up.startsWith("IF(")) return evalIf(t, row);
  if (up.startsWith("HASEMPTYTEXT(")) return evalHasEmptyText(t, row);
  if (up.startsWith("NUMBERCOMPARE(")) return evalNumberCompare(t, row);
  if (up.startsWith("TIMECOMPARE(")) return evalTimeCompare(t, row);
  if (up.startsWith("ISEMPTY(")) {
    const inner = balancedInner(t, "ISEMPTY").trim();
    return isLogicEmptyValue(evalLeadingCall(inner, row));
  }
  if (up.startsWith("ISNULL(")) {
    const inner = balancedInner(t, "ISNULL").trim();
    const v = evalLeadingCall(inner, row);
    return v === null || v === void 0;
  }
  if (up.startsWith("GE(")) return evalBinaryLogicCompare(t, row, "GE", "ge");
  if (up.startsWith("GT(")) return evalBinaryLogicCompare(t, row, "GT", "gt");
  if (up.startsWith("LT(")) return evalBinaryLogicCompare(t, row, "LT", "lt");
  if (up.startsWith("NE(")) return evalBinaryLogicCompare(t, row, "NE", "ne");
  if (up.startsWith("EQ(")) return evalBinaryLogicCompare(t, row, "EQ", "eq");
  if (up.startsWith("AND(")) return evalAnd(t, row);
  if (up.startsWith("OR(")) return evalOr(t, row);
  if (up.startsWith("XOR(")) return evalXor(t, row);
  if (up.startsWith("NOT(")) return evalNot(t, row);
  if (up.startsWith("TRUE(")) return true;
  if (up.startsWith("FALSE(")) return false;
  return null;
}
function evalSplitJson(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "SPLIT");
  const parts = splitTopLevelComma(inner);
  const text = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  const delim = evalStringy(((_b = parts[1]) != null ? _b : ",").trim(), row);
  const arr = delim === "" ? [text] : text.split(delim);
  return JSON.stringify(arr);
}
function evalArrayGetCell(expr, row) {
  var _a, _b, _c;
  const inner = balancedInner(expr, "ARRAYGET");
  const parts = splitTopLevelComma(inner);
  const raw = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  const idx = Math.max(1, Math.round(evalNumericArg(((_b = parts[1]) != null ? _b : "1").trim(), row)));
  try {
    const j = JSON.parse(raw);
    if (Array.isArray(j)) {
      const i = idx - 1;
      return j[i] == null ? "" : String(j[i]);
    }
  } catch (e) {
  }
  const arr = raw.split(",");
  return ((_c = arr[idx - 1]) != null ? _c : "").trim();
}
function evalMidExpr(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "MID");
  const parts = splitTopLevelComma(inner);
  const s = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  let start = Math.round(evalNumericArg(((_b = parts[1]) != null ? _b : "1").trim(), row));
  const lenPart = parts[2];
  if (start > 0) start -= 1;
  if (start < 0) start = 0;
  if (lenPart === void 0) return s.slice(start);
  const len = Math.max(0, Math.round(evalNumericArg(lenPart.trim(), row)));
  return s.slice(start, start + len);
}
function evalLeftExpr(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "LEFT"));
  const s = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  const n = Math.max(0, Math.round(evalNumericArg(((_b = parts[1]) != null ? _b : "0").trim(), row)));
  const seg = Array.from(s);
  return seg.slice(0, n).join("");
}
function evalRightExpr(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "RIGHT"));
  const s = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  const n = Math.max(0, Math.round(evalNumericArg(((_b = parts[1]) != null ? _b : "0").trim(), row)));
  const seg = Array.from(s);
  return seg.slice(Math.max(0, seg.length - n)).join("");
}
function evalReplaceExpr(expr, row) {
  var _a, _b, _c, _d;
  const parts = splitTopLevelComma(balancedInner(expr, "REPLACE"));
  const s = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  const start1 = Math.max(1, Math.round(evalNumericArg(((_b = parts[1]) != null ? _b : "1").trim(), row)));
  const n = Math.max(0, Math.round(evalNumericArg(((_c = parts[2]) != null ? _c : "0").trim(), row)));
  const newText = evalStringy(((_d = parts[3]) != null ? _d : "").trim(), row);
  const seg = Array.from(s);
  const i0 = start1 - 1;
  return [...seg.slice(0, i0), ...Array.from(newText), ...seg.slice(i0 + n)].join("");
}
function evalReptExpr(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "REPT"));
  const s = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  let n = Math.floor(evalNumericArg(((_b = parts[1]) != null ? _b : "0").trim(), row));
  n = Math.max(0, Math.min(2e3, n));
  return s.repeat(n);
}
function evalRmbFormatExpr(expr, row) {
  const n = evalNumericArg(balancedInner(expr, "RMBFORMAT"), row);
  try {
    return new Intl.NumberFormat("zh-CN", {
      style: "currency",
      currency: "CNY",
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    }).format(n);
  } catch (e) {
    return `¥${Number.isFinite(n) ? n.toFixed(2) : "0.00"}`;
  }
}
function evalSearchExpr(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "SEARCH"));
  const find = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  const within = evalStringy(((_b = parts[1]) != null ? _b : "").trim(), row);
  const start1 = parts[2] !== void 0 ? Math.max(1, Math.round(evalNumericArg(parts[2].trim(), row))) : 1;
  const start0 = start1 - 1;
  const idx = within.toLowerCase().indexOf(find.toLowerCase(), start0);
  return idx < 0 ? 0 : idx + 1;
}
function evalTextFormat(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "TEXT");
  const parts = splitTopLevelComma(inner);
  const raw = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  if (parts.length < 2) return raw;
  const fmt = stripQuotes(((_b = parts[1]) != null ? _b : "").trim());
  const n = Number(String(raw).replace(/,/g, "").trim());
  if (fmt === "0" || fmt === "0.") return Number.isFinite(n) ? String(Math.round(n)) : raw;
  if (fmt === "0.00" || fmt === "0.0") return Number.isFinite(n) ? n.toFixed(2) : raw;
  if (fmt.includes("%")) return Number.isFinite(n) ? `${(n * 100).toFixed(0)}%` : raw;
  return raw;
}
function evalTrimExpr(expr, row) {
  return evalStringy(balancedInner(expr, "TRIM").trim(), row).replace(/^\s+|\s+$/g, "");
}
function evalUuidExpr() {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (c) => {
    const r = Math.random() * 16 | 0;
    const v = c === "x" ? r : r & 3 | 8;
    return v.toString(16);
  });
}
function evalValueExpr(expr, row) {
  const inner = balancedInner(expr, "VALUE");
  const s = evalStringy(inner.trim(), row).replace(/,/g, "").trim();
  const n = Number(s);
  return Number.isFinite(n) ? n : 0;
}
function pad2(n) {
  return String(n).padStart(2, "0");
}
function formatYmd(d) {
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
}
function formatYmdHms(d) {
  return `${formatYmd(d)} ${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
}
function dateFromText(text) {
  var _a, _b;
  const ts = Date.parse(text);
  if (Number.isNaN(ts)) return null;
  const d = new Date(ts);
  const m = /^(\d{4})-(\d{2})(?:-(\d{2}))?$/.exec(text);
  if (m && d.getDate() !== Number((_a = m[3]) != null ? _a : 1)) {
    return new Date(Number(m[1]), Number(m[2]) - 1, Number((_b = m[3]) != null ? _b : 1));
  }
  return d;
}
function parseToDate(raw) {
  const s = String(raw != null ? raw : "").trim();
  if (!s) return null;
  if (/^\d{4}\/\d{1,2}\/\d{1,2}/.test(s)) {
    const d = dateFromText(s.replace(/\//g, "-"));
    if (d) return d;
  }
  if (/^-?\d+(\.\d+)?$/.test(s)) {
    const n = Number(s);
    if (!Number.isFinite(n)) return null;
    const a = Math.abs(n);
    if (a >= 1e12) return new Date(Math.round(n));
    if (a >= 1e9 && a < 1e12) return new Date(Math.round(n * 1e3));
    return null;
  }
  const normalized = s.includes("T") ? s : s.replace(/^(\d{4}-\d{2}-\d{2})\s+/, "$1T");
  return dateFromText(normalized);
}
var FormulaInputError = class extends Error {
};
var inputIssues = null;
function collectFormulaInputIssues(run) {
  const outer = inputIssues;
  const issues = [];
  inputIssues = issues;
  try {
    run();
  } finally {
    inputIssues = outer;
  }
  return [...new Set(issues)];
}
function blankOnInputError(run) {
  try {
    return run();
  } catch (error) {
    if (!(error instanceof FormulaInputError)) throw error;
    inputIssues == null ? void 0 : inputIssues.push(error.message);
    return "";
  }
}
var CALENDAR_TEXT = /^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[T\s]+(\d{1,2}):(\d{1,2})(?::(\d{1,2})(?:\.\d+)?)?)?$/;
var ZONED_TEXT = /^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,9})?)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/;
function daysInMonth(y, m) {
  return new Date(Date.UTC(y, m, 0)).getUTCDate();
}
function readCalendarDate(expr, row) {
  var _a, _b, _c;
  const s = evalStringy(expr.trim(), row).trim();
  if (!s) return null;
  const bad = new FormulaInputError(`日期「${s.slice(0, 30)}」不对`);
  const m = CALENDAR_TEXT.exec(s);
  if (m) {
    const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];
    const [h, i, sec] = [Number((_a = m[4]) != null ? _a : 0), Number((_b = m[5]) != null ? _b : 0), Number((_c = m[6]) != null ? _c : 0)];
    if (y < 1e3 || mo < 1 || mo > 12 || d < 1 || d > daysInMonth(y, mo)) throw bad;
    if (h > 23 || i > 59 || sec > 59) throw bad;
    const time = m[4] === void 0 ? "" : `${pad2(h)}:${pad2(i)}:${pad2(sec)}`;
    return { y, m: mo, d, time };
  }
  if (ZONED_TEXT.test(s)) {
    if (Number(s.slice(8, 10)) > daysInMonth(Number(s.slice(0, 4)), Number(s.slice(5, 7))))
      throw bad;
  } else if (!/^-?\d+(\.\d+)?$/.test(s)) {
    throw bad;
  }
  const at = parseToDate(s);
  if (!at || !(at.getFullYear() >= 1e3 && at.getFullYear() <= 9999)) throw bad;
  return {
    y: at.getFullYear(),
    m: at.getMonth() + 1,
    d: at.getDate(),
    time: `${pad2(at.getHours())}:${pad2(at.getMinutes())}:${pad2(at.getSeconds())}`
  };
}
function evalAmount(expr, row) {
  var _a, _b;
  const t = stripOuterParentheses(expr.trim());
  if (!t) return null;
  const add = findLastTopLevelBinaryChar(t, "+-");
  if (add !== null && t.slice(0, add).trim() && t.slice(add + 1).trim()) {
    const l = evalAmount(t.slice(0, add), row);
    const r = evalAmount(t.slice(add + 1), row);
    if (l === null && r === null) return null;
    return t[add] === "+" ? (l != null ? l : 0) + (r != null ? r : 0) : (l != null ? l : 0) - (r != null ? r : 0);
  }
  if ((t[0] === "-" || t[0] === "+") && t.length > 1) {
    const v2 = evalAmount(t.slice(1), row);
    return v2 !== null && t[0] === "-" ? -v2 : v2;
  }
  const mul = findLastTopLevelBinaryChar(t, "*/");
  if (mul !== null && t.slice(0, mul).trim() && t.slice(mul + 1).trim()) {
    const l = evalAmount(t.slice(0, mul), row);
    const r = evalAmount(t.slice(mul + 1), row);
    if (l === null || r === null) return null;
    if (t[mul] === "*") return l * r;
    if (r === 0) throw new FormulaInputError("除数是 0");
    return l / r;
  }
  const up = t.toUpperCase();
  if (up.startsWith("IFS(")) {
    const parts = splitTopLevelComma(balancedInner(t, "IFS"));
    for (let i = 0; i + 1 < parts.length; i += 2) {
      if (evalConditionOrNumeric(parts[i].trim(), row)) return evalAmount(parts[i + 1], row);
    }
    return null;
  }
  if (up.startsWith("IF(")) {
    const parts = splitTopLevelComma(balancedInner(t, "IF"));
    return evalAmount(
      (_b = evalConditionOrNumeric(((_a = parts[0]) != null ? _a : "").trim(), row) ? parts[1] : parts[2]) != null ? _b : "",
      row
    );
  }
  const v = evalGeneric(t, row);
  if (isLogicEmptyValue(v)) return null;
  const s = String(v).replace(/,/g, "").trim();
  const n = typeof v === "number" ? v : Number(s);
  if (!Number.isFinite(n) || typeof v !== "number" && !/^[+-]?(\d+(\.\d*)?|\.\d+)$/.test(s)) {
    throw new FormulaInputError(`「${String(v).slice(0, 30)}」不是数字`);
  }
  return n;
}
function evalEdateExpr(expr, row) {
  return blankOnInputError(() => {
    var _a, _b;
    const parts = splitTopLevelComma(balancedInner(expr, "EDATE"));
    const from = readCalendarDate((_a = parts[0]) != null ? _a : "", row);
    const amount = evalAmount((_b = parts[1]) != null ? _b : "", row);
    if (!from || amount === null) return "";
    const months = amount < 0 ? Math.ceil(amount - 1e-9) : Math.floor(amount + 1e-9);
    const total = from.y * 12 + from.m - 1 + months;
    const y = Math.floor(total / 12);
    if (!(y >= 1e3 && y <= 9999)) throw new FormulaInputError("推算结果超出范围");
    const m = total - y * 12 + 1;
    const date = `${y}-${pad2(m)}-${pad2(Math.min(from.d, daysInMonth(y, m)))}`;
    return from.time ? `${date} ${from.time}` : date;
  });
}
function fullMonths(a, b) {
  const key = (x) => x.y * 1e4 + x.m * 100 + x.d;
  if (key(a) > key(b)) return -fullMonths(b, a);
  const n = (b.y - a.y) * 12 + b.m - a.m;
  return b.d < Math.min(a.d, daysInMonth(b.y, b.m)) ? n - 1 : n;
}
function evalDatedifExpr(expr, row) {
  return blankOnInputError(() => {
    var _a, _b, _c;
    const parts = splitTopLevelComma(balancedInner(expr, "DATEDIF"));
    const unit = evalStringy(((_a = parts[2]) != null ? _a : "").trim(), row).trim().toUpperCase();
    if (unit !== "D" && unit !== "M" && unit !== "Y") {
      throw new FormulaInputError('DATEDIF 的单位要写 "D"、"M" 或 "Y"');
    }
    const a = readCalendarDate((_b = parts[0]) != null ? _b : "", row);
    const b = readCalendarDate((_c = parts[1]) != null ? _c : "", row);
    if (!a || !b) return "";
    if (unit === "D") {
      return Math.round((Date.UTC(b.y, b.m - 1, b.d) - Date.UTC(a.y, a.m - 1, a.d)) / 864e5);
    }
    const months = fullMonths(a, b);
    return (unit === "Y" ? Math.trunc(months / 12) : months) || 0;
  });
}
function calendarDiffDays(a, b) {
  const ua = Date.UTC(a.getFullYear(), a.getMonth(), a.getDate());
  const ub = Date.UTC(b.getFullYear(), b.getMonth(), b.getDate());
  return Math.round((ua - ub) / 864e5);
}
function capDay360(d) {
  return d === 31 ? 30 : d;
}
function excelDays360US(d1, d2) {
  const y1 = d1.getFullYear();
  const m1 = d1.getMonth() + 1;
  let day1 = d1.getDate();
  const y2 = d2.getFullYear();
  const m2 = d2.getMonth() + 1;
  let day2 = d2.getDate();
  day1 = capDay360(day1);
  if (day2 === 31) {
    if (day1 === 30 || day1 === 31) day2 = 30;
  } else {
    day2 = capDay360(day2);
  }
  return (y2 - y1) * 360 + (m2 - m1) * 30 + (day2 - day1);
}
function isoWeekNumber(d) {
  const t = new Date(d.getFullYear(), d.getMonth(), d.getDate());
  const dayNr = (t.getDay() + 6) % 7;
  t.setDate(t.getDate() - dayNr + 3);
  const firstThursday = t.getTime();
  t.setMonth(0, 1);
  if (t.getDay() !== 4) {
    t.setMonth(0, 1 + (4 - t.getDay() + 7) % 7);
  }
  return 1 + Math.ceil((firstThursday - t.getTime()) / 6048e5);
}
function simpleWeekNumber(d) {
  const jan1 = new Date(d.getFullYear(), 0, 1);
  const diff = calendarDiffDays(d, jan1);
  const janDow = jan1.getDay();
  return Math.floor((diff + janDow) / 7) + 1;
}
function dateKeyLocal(d) {
  return d.getFullYear() * 1e4 + (d.getMonth() + 1) * 100 + d.getDate();
}
function parseHolidaySet(third, row) {
  const s = evalStringy(third.trim(), row).trim();
  const set = /* @__PURE__ */ new Set();
  if (!s) return set;
  try {
    const j = JSON.parse(s);
    if (Array.isArray(j)) {
      for (const x of j) {
        const dd = parseToDate(String(x != null ? x : ""));
        if (dd) set.add(dateKeyLocal(dd));
      }
      return set;
    }
  } catch (e) {
  }
  for (const part of s.split(/[,;|]/)) {
    const dd = parseToDate(part.trim());
    if (dd) set.add(dateKeyLocal(dd));
  }
  return set;
}
function isWeekend(d) {
  const w = d.getDay();
  return w === 0 || w === 6;
}
function isWorkdayDate(d, holidays) {
  return !isWeekend(d) && !holidays.has(dateKeyLocal(d));
}
function addCalendarDays(d, delta) {
  const x = new Date(
    d.getFullYear(),
    d.getMonth(),
    d.getDate() + delta,
    d.getHours(),
    d.getMinutes(),
    d.getSeconds(),
    d.getMilliseconds()
  );
  return x;
}
function evalNetworkDaysExpr(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "NETWORKDAYS"));
  const d1 = parseToDate(evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row));
  const d2 = parseToDate(evalStringy(((_b = parts[1]) != null ? _b : "").trim(), row));
  if (!d1 || !d2) return 0;
  const holidays = parts[2] !== void 0 ? parseHolidaySet(parts[2], row) : /* @__PURE__ */ new Set();
  const loD = new Date(d1.getFullYear(), d1.getMonth(), d1.getDate());
  const hiD = new Date(d2.getFullYear(), d2.getMonth(), d2.getDate());
  const [lo, hi] = loD <= hiD ? [loD, hiD] : [hiD, loD];
  let n = 0;
  for (let cur = new Date(lo); cur <= hi; cur = addCalendarDays(cur, 1)) {
    if (isWorkdayDate(cur, holidays)) n++;
  }
  return n;
}
function evalWorkdayExpr(expr, row) {
  var _a, _b;
  const parts = splitTopLevelComma(balancedInner(expr, "WORKDAY"));
  const start = parseToDate(evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row));
  const num = Math.round(evalNumericArg(((_b = parts[1]) != null ? _b : "0").trim(), row));
  if (!start) return "";
  const holidays = parts[2] !== void 0 ? parseHolidaySet(parts[2], row) : /* @__PURE__ */ new Set();
  let cur = new Date(
    start.getFullYear(),
    start.getMonth(),
    start.getDate(),
    start.getHours(),
    start.getMinutes(),
    start.getSeconds()
  );
  let remain = Math.abs(num);
  const step = num >= 0 ? 1 : -1;
  if (remain === 0) return formatYmdHms(cur);
  while (remain > 0) {
    cur = addCalendarDays(cur, step);
    if (isWorkdayDate(new Date(cur.getFullYear(), cur.getMonth(), cur.getDate()), holidays))
      remain--;
  }
  return formatYmdHms(cur);
}
function cascadeIntervalDays(expr, row, fn) {
  var _a, _b, _c, _d, _e, _f;
  const inner = balancedInner(expr, fn);
  const parts = splitTopLevelComma(inner);
  let d1 = null;
  let d2 = null;
  if (parts.length >= 2) {
    d1 = parseToDate(evalStringy(parts[0].trim(), row));
    d2 = parseToDate(evalStringy(parts[1].trim(), row));
  } else if (parts.length === 1) {
    const raw = evalStringy(parts[0].trim(), row).trim();
    try {
      const o = JSON.parse(raw);
      const s0 = (_c = (_b = (_a = o.start) != null ? _a : o.startDate) != null ? _b : o.begin) != null ? _c : o.Start;
      const e0 = (_f = (_e = (_d = o.end) != null ? _d : o.endDate) != null ? _e : o.finish) != null ? _f : o.End;
      d1 = parseToDate(String(s0 != null ? s0 : ""));
      d2 = parseToDate(String(e0 != null ? e0 : ""));
    } catch (e) {
    }
  }
  if (!d1 || !d2) return 0;
  return Math.abs(calendarDiffDays(d1, d2));
}
function truncTimeUnit(n) {
  const truncated = Math.trunc(n);
  return truncated === 0 ? 0 : truncated;
}
function evalTimeDiffUnit(expr, row, fn, unitMs) {
  const inner = balancedInner(expr, fn).trim();
  const idx = findLastTopLevelBinaryChar(inner, "-");
  if (idx != null) {
    const d1 = parseToDate(evalStringy(inner.slice(0, idx).trim(), row));
    const d2 = parseToDate(evalStringy(inner.slice(idx + 1).trim(), row));
    if (d1 && d2) return truncTimeUnit((d1.getTime() - d2.getTime()) / unitMs);
  }
  const n = evalNumeric(inner, row);
  return Number.isFinite(n) ? truncTimeUnit(n) : 0;
}
function tryEvalDate(expr, row) {
  var _a, _b, _c, _d, _e, _f, _g, _h, _i, _j, _k;
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("CASCADEDATEINTERVALV2("))
    return cascadeIntervalDays(t, row, "CASCADEDATEINTERVALV2");
  if (up.startsWith("CASCADEDATEINTERVAL("))
    return cascadeIntervalDays(t, row, "CASCADEDATEINTERVAL");
  if (up.startsWith("DATE_FORMAT(")) {
    const inner = balancedInner(t, "DATE_FORMAT");
    const parts = splitTopLevelComma(inner);
    const raw = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
    const fmt = stripQuotes(((_b = parts[1]) != null ? _b : "").trim());
    const d = parseToDate(raw);
    if (!d) return "";
    const map = {
      "%Y": "Y",
      "%m": "m",
      "%d": "d",
      "%H": "H",
      "%i": "M",
      "%s": "S"
    };
    let phpFmt = fmt;
    for (const [k, v] of Object.entries(map)) phpFmt = phpFmt.split(k).join(v);
    return phpFmt.replace(/Y/g, () => String(d.getFullYear())).replace(/m/g, () => pad2(d.getMonth() + 1)).replace(/d/g, () => pad2(d.getDate())).replace(/H/g, () => pad2(d.getHours())).replace(/M/g, () => pad2(d.getMinutes())).replace(/S/g, () => pad2(d.getSeconds()));
  }
  if (up.startsWith("EDATE(")) return evalEdateExpr(t, row);
  if (up.startsWith("DATEDIF(")) return evalDatedifExpr(t, row);
  if (up.startsWith("DATEDELTA(")) {
    const parts = splitTopLevelComma(balancedInner(t, "DATEDELTA"));
    const d = parseToDate(evalStringy(((_c = parts[0]) != null ? _c : "").trim(), row));
    if (!d) return "";
    const delta = Math.round(evalNumericArg(((_d = parts[1]) != null ? _d : "0").trim(), row));
    const nd = new Date(d.getTime() + delta * 864e5);
    const byDay = addCalendarDays(d, delta);
    return formatYmdHms(formatYmd(nd) === formatYmd(byDay) ? nd : byDay);
  }
  if (up.startsWith("DAYBEGIN(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "DAYBEGIN").trim(), row));
    if (!d) return 0;
    const z = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0, 0);
    return Math.floor(z.getTime() / 1e3);
  }
  if (up.startsWith("DAYEND(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "DAYEND").trim(), row));
    if (!d) return 0;
    const z = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59, 0);
    return Math.floor(z.getTime() / 1e3);
  }
  if (up.startsWith("DAYS360(")) {
    const parts = splitTopLevelComma(balancedInner(t, "DAYS360"));
    const a = parseToDate(evalStringy(((_e = parts[0]) != null ? _e : "").trim(), row));
    const b = parseToDate(evalStringy(((_f = parts[1]) != null ? _f : "").trim(), row));
    if (!a || !b) return 0;
    return excelDays360US(a, b);
  }
  if (up.startsWith("NETWORKDAYS(")) return evalNetworkDaysExpr(t, row);
  if (up.startsWith("ISOWEEKNUM(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "ISOWEEKNUM").trim(), row));
    return d ? isoWeekNumber(d) : 0;
  }
  if (up.startsWith("YEARBEGIN(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "YEARBEGIN").trim(), row));
    return d ? `${d.getFullYear()}-01-01` : "";
  }
  if (up.startsWith("YEAREND(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "YEAREND").trim(), row));
    return d ? `${d.getFullYear()}-12-31` : "";
  }
  if (up.startsWith("TIMESTAMP(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "TIMESTAMP").trim(), row));
    if (!d) return 0;
    return Math.floor(d.getTime() / 1e3);
  }
  if (up.startsWith("TIMED(")) return evalTimeDiffUnit(t, row, "TIMED", 864e5);
  if (up.startsWith("TIMEH(")) return evalTimeDiffUnit(t, row, "TIMEH", 36e5);
  if (up.startsWith("TIMEM(")) return evalTimeDiffUnit(t, row, "TIMEM", 6e4);
  if (up.startsWith("TIMES(")) return evalTimeDiffUnit(t, row, "TIMES", 1e3);
  if (up.startsWith("SYSTIME(") || up.startsWith("NOW(") || up.startsWith("TODAY(")) {
    const fn = up.startsWith("SYSTIME(") ? "SYSTIME" : up.startsWith("TODAY(") ? "TODAY" : "NOW";
    balancedInner(t, fn);
    return formatYmdHms(/* @__PURE__ */ new Date());
  }
  if (up.startsWith("WORKDAY(")) return evalWorkdayExpr(t, row);
  if (up.startsWith("WEEKNUM(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "WEEKNUM").trim(), row));
    return d ? simpleWeekNumber(d) : 0;
  }
  if (up.startsWith("MINUTE(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "MINUTE").trim(), row));
    return d ? d.getMinutes() : 0;
  }
  if (up.startsWith("SECOND(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "SECOND").trim(), row));
    return d ? d.getSeconds() : 0;
  }
  if (up.startsWith("DATE(")) {
    const inner = balancedInner(t, "DATE").trim();
    const d = parseToDate(evalStringy(inner, row));
    return d ? formatYmd(d) : "";
  }
  if (up.startsWith("DAYS(")) {
    const parts = splitTopLevelComma(balancedInner(t, "DAYS"));
    const a = parseToDate(evalStringy(((_g = parts[0]) != null ? _g : "").trim(), row));
    const b = parseToDate(evalStringy(((_h = parts[1]) != null ? _h : "").trim(), row));
    if (!a || !b) return 0;
    return calendarDiffDays(a, b);
  }
  if (up.startsWith("TIME(")) {
    const parts = splitTopLevelComma(balancedInner(t, "TIME"));
    const h = Math.floor(evalNumericArg(((_i = parts[0]) != null ? _i : "0").trim(), row));
    const m = Math.floor(evalNumericArg(((_j = parts[1]) != null ? _j : "0").trim(), row));
    const s = Math.floor(evalNumericArg(((_k = parts[2]) != null ? _k : "0").trim(), row));
    const sec = h * 3600 + m * 60 + s;
    return sec / 86400;
  }
  if (up.startsWith("HOUR(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "HOUR").trim(), row));
    return d ? d.getHours() : 0;
  }
  if (up.startsWith("MONTH(")) return extractDatePart(balancedInner(t, "MONTH"), row, "Month");
  if (up.startsWith("YEAR(")) return extractDatePart(balancedInner(t, "YEAR"), row, "FullYear");
  if (up.startsWith("DAY(")) return extractDatePart(balancedInner(t, "DAY"), row, "Date");
  return null;
}
function tryEvalText(expr, row) {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("CONCATENATE(")) {
    const inner = balancedInner(t, "CONCATENATE");
    return splitTopLevelComma(inner).map((p) => evalStringy(p.trim(), row)).join("");
  }
  if (up.startsWith("ARRAYGET(")) return evalArrayGetCell(t, row);
  if (up.startsWith("PINYINHEADCHAR("))
    return pinyinHeadCharLite(evalStringy(balancedInner(t, "PINYINHEADCHAR").trim(), row));
  if (up.startsWith("REPLACE(")) return evalReplaceExpr(t, row);
  if (up.startsWith("REPT(")) return evalReptExpr(t, row);
  if (up.startsWith("RMBFORMAT(")) return evalRmbFormatExpr(t, row);
  if (up.startsWith("SEARCH(")) return evalSearchExpr(t, row);
  if (up.startsWith("SPLIT(")) return evalSplitJson(t, row);
  if (up.startsWith("MID(")) return evalMidExpr(t, row);
  if (up.startsWith("LEFT(")) return evalLeftExpr(t, row);
  if (up.startsWith("RIGHT(")) return evalRightExpr(t, row);
  if (up.startsWith("TEXT(")) return evalTextFormat(t, row);
  if (up.startsWith("TRIM(")) return evalTrimExpr(t, row);
  if (up.startsWith("UUID(")) return evalUuidExpr();
  if (up.startsWith("UPPER("))
    return evalStringy(balancedInner(t, "UPPER").trim(), row).toUpperCase();
  if (up.startsWith("LOWER("))
    return evalStringy(balancedInner(t, "LOWER").trim(), row).toLowerCase();
  if (up.startsWith("LENGTH(") || up.startsWith("LEN(")) {
    const fn = up.startsWith("LENGTH(") ? "LENGTH" : "LEN";
    const s = evalStringy(balancedInner(t, fn).trim(), row);
    return Array.from(s).length;
  }
  if (up.startsWith("VALUE(")) return evalValueExpr(t, row);
  return null;
}
function evalStringy(expr, row) {
  const t = expr.trim();
  if (!t) return "";
  if (continuesAfterCall(t, row)) return String(evaluateWithArithmetic(t, row));
  const up = t.toUpperCase();
  if (up.startsWith("CONCAT(")) {
    const inner = balancedInner(t, "CONCAT");
    return splitTopLevelComma(inner).map((p) => evalStringy(p.trim(), row)).join("");
  }
  {
    const lg = evalLogicLeading(t, row);
    if (lg !== null) {
      if (typeof lg === "boolean") return lg ? "true" : "false";
      return String(lg);
    }
  }
  {
    const tx = tryEvalText(t, row);
    if (tx !== null) {
      if (typeof tx === "boolean") return tx ? "true" : "false";
      return String(tx);
    }
  }
  {
    const dt = tryEvalDate(t, row);
    if (dt !== null) {
      if (typeof dt === "boolean") return dt ? "true" : "false";
      return String(dt);
    }
  }
  {
    const mv = evalMathVariadicCall(t, row);
    if (mv !== null) return String(mv);
  }
  if (t[0] === "'" || t[0] === '"') return stripQuotes(t);
  if (up.startsWith("SUBSTRING(")) {
    return evalSubstringExpr(t, row);
  }
  if (/^\[[^\]]+\]$/.test(t)) {
    const v = rowGet(row, t.slice(1, -1).trim());
    return v == null ? "" : String(v);
  }
  if (isFinite(Number(t)) && t.trim() !== "") return String(t);
  return String(evaluateWithArithmetic(t, row));
}
function evalRound(expr, row) {
  var _a;
  const inner = balancedInner(expr, "ROUND");
  const parts = splitTopLevelComma(inner);
  const operand = ((_a = parts[0]) != null ? _a : "0").trim();
  const ref = /^\[([^\]]+)\]$/.exec(stripOuterParentheses(operand));
  const x = ref ? toNumberish(rowGet(row, ref[1].trim())) : evaluateNumericExpr(operand, row);
  const n = parts[1] !== void 0 ? Math.max(0, Math.min(20, Math.round(evaluateNumericExpr(parts[1].trim(), row)))) : 0;
  if (!Number.isFinite(n)) return NaN;
  if (!Number.isFinite(x) || n === 0 || x === 0) return Math.round(x);
  const [mantissa, exponent = "0"] = Math.abs(x).toString().split("e");
  const [integer, fraction = ""] = mantissa.split(".");
  const discardedPlaces = fraction.length - Number(exponent) - n;
  if (discardedPlaces <= 0) return x;
  if (typeof BigInt === "undefined") return Math.round(x * Math.pow(10, n)) / Math.pow(10, n);
  const coefficient = BigInt(integer + fraction);
  const divisor = /* @__PURE__ */ BigInt("1" + "0".repeat(discardedPlaces));
  const twiceRemainder = coefficient % divisor * /* @__PURE__ */ BigInt("2");
  const increase = twiceRemainder > divisor || twiceRemainder === divisor && x > 0;
  const rounded = coefficient / divisor + (increase ? /* @__PURE__ */ BigInt("1") : /* @__PURE__ */ BigInt("0"));
  return Number(`${x < 0 ? "-" : ""}${rounded}e-${n}`);
}
function excelMod(n, d) {
  if (!Number.isFinite(n) || !Number.isFinite(d) || d === 0) return 0;
  return n - d * Math.floor(n / d);
}
function evalNumericVarargs(inner, row) {
  if (!inner.trim()) return [];
  return splitTopLevelComma(inner).map((p) => evaluateNumericExpr(p.trim(), row));
}
function isCountableForCount(v) {
  if (typeof v === "number") return Number.isFinite(v);
  const s = String(v != null ? v : "").trim();
  if (s === "") return false;
  return Number.isFinite(Number(s));
}
function criteriaMatch(cell, criteriaDisplay, row) {
  const c = criteriaDisplay.trim();
  if (c === "") return false;
  const ops = [">=", "<=", "<>", "!=", "=", ">", "<"];
  for (const op of ops) {
    if (c.startsWith(op)) {
      const rhsRaw = c.slice(op.length).trim();
      const rv = operandValue(rhsRaw, row);
      const o = op === "<>" ? "!=" : op;
      switch (o) {
        case "=":
          return looseEq(cell, rv);
        case "!=":
          return !looseEq(cell, rv);
        case ">":
          return cmpNumPair(cell, rv) > 0;
        case ">=":
          return cmpNumPair(cell, rv) >= 0;
        case "<":
          return cmpNumPair(cell, rv) < 0;
        case "<=":
          return cmpNumPair(cell, rv) <= 0;
        default:
          return false;
      }
    }
  }
  return looseEq(cell, operandValue(c, row));
}
function evalSum(inner, row) {
  return evalNumericVarargs(inner, row).reduce((a, b) => a + b, 0);
}
function evalAverage(inner, row) {
  const xs = evalNumericVarargs(inner, row);
  if (xs.length === 0) return 0;
  return xs.reduce((a, b) => a + b, 0) / xs.length;
}
function evalProduct(inner, row) {
  const xs = evalNumericVarargs(inner, row);
  if (xs.length === 0) return 0;
  return xs.reduce((a, b) => a * b, 1);
}
function evalMaxMin(inner, row, pickMax) {
  const xs = evalNumericVarargs(inner, row).filter((x) => Number.isFinite(x));
  if (xs.length === 0) return 0;
  return pickMax ? Math.max(...xs) : Math.min(...xs);
}
function evalCount(inner, row) {
  let n = 0;
  for (const p of splitTopLevelComma(inner)) {
    if (isCountableForCount(operandValue(p.trim(), row))) n++;
  }
  return n;
}
function evalCountIf(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "COUNTIF");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2) return 0;
  const cell = operandValue(((_a = parts[0]) != null ? _a : "").trim(), row);
  const crit = evalStringy(((_b = parts[1]) != null ? _b : "").trim(), row);
  return criteriaMatch(cell, crit, row) ? 1 : 0;
}
function evalSumIf(expr, row) {
  var _a, _b, _c;
  const inner = balancedInner(expr, "SUMIF");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 3) return 0;
  const testVal = operandValue(((_a = parts[0]) != null ? _a : "").trim(), row);
  const crit = evalStringy(((_b = parts[1]) != null ? _b : "").trim(), row);
  if (!criteriaMatch(testVal, crit, row)) return 0;
  return evaluateNumericExpr(((_c = parts[2]) != null ? _c : "0").trim(), row);
}
function evalLargeSmall(inner, row, largest) {
  var _a;
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2) return 0;
  const k = Math.max(1, Math.round(evaluateNumericExpr(parts[parts.length - 1].trim(), row)));
  const vals = parts.slice(0, -1).map((p) => evaluateNumericExpr(p.trim(), row)).filter((x) => Number.isFinite(x));
  if (k < 1 || k > vals.length) return 0;
  const sorted = [...vals].sort((a, b) => largest ? b - a : a - b);
  return (_a = sorted[k - 1]) != null ? _a : 0;
}
function evalCeiling(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "CEILING");
  const parts = splitTopLevelComma(inner);
  const x = evalNumericArg(((_a = parts[0]) != null ? _a : "0").trim(), row);
  if (parts.length < 2) return Math.ceil(x);
  const sig = evalNumericArg(((_b = parts[1]) != null ? _b : "1").trim(), row);
  if (!Number.isFinite(sig) || sig === 0) return Math.ceil(x);
  const m = Math.abs(sig);
  const ax = Math.abs(x);
  const rounded = Math.ceil(ax / m) * m;
  return x < 0 ? -rounded : rounded;
}
function evalFixed(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "FIXED");
  const parts = splitTopLevelComma(inner);
  const x = evalNumericArg(((_a = parts[0]) != null ? _a : "0").trim(), row);
  const dec = Math.max(0, Math.min(20, Math.round(evalNumericArg(((_b = parts[1]) != null ? _b : "2").trim(), row))));
  if (!Number.isFinite(x)) return Number(0).toFixed(dec);
  return x.toFixed(dec);
}
function evalLog(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "LOG");
  const parts = splitTopLevelComma(inner);
  const x = evalNumericArg(((_a = parts[0]) != null ? _a : "0").trim(), row);
  if (x <= 0 || !Number.isFinite(x)) return 0;
  if (parts.length < 2) return Math.log10(x);
  const base = evalNumericArg(((_b = parts[1]) != null ? _b : "10").trim(), row);
  if (base <= 0 || base === 1 || !Number.isFinite(base)) return 0;
  return Math.log(x) / Math.log(base);
}
function evalMathVariadicCall(expr, row) {
  var _a, _b, _c, _d;
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("SUMIF(")) return evalSumIf(t, row);
  if (up.startsWith("COUNTIF(")) return evalCountIf(t, row);
  if (up.startsWith("SUM(")) return evalSum(balancedInner(t, "SUM"), row);
  if (up.startsWith("AVERAGE(")) return evalAverage(balancedInner(t, "AVERAGE"), row);
  if (up.startsWith("PRODUCT(")) return evalProduct(balancedInner(t, "PRODUCT"), row);
  if (up.startsWith("MAX(")) return evalMaxMin(balancedInner(t, "MAX"), row, true);
  if (up.startsWith("MIN(") && !up.startsWith("MINUTE("))
    return evalMaxMin(balancedInner(t, "MIN"), row, false);
  if (up.startsWith("COUNT(")) return evalCount(balancedInner(t, "COUNT"), row);
  if (up.startsWith("MOD(")) {
    const parts = splitTopLevelComma(balancedInner(t, "MOD"));
    return excelMod(
      evalNumericArg(((_a = parts[0]) != null ? _a : "0").trim(), row),
      evalNumericArg(((_b = parts[1]) != null ? _b : "1").trim(), row)
    );
  }
  if (up.startsWith("POWER(")) {
    const parts = splitTopLevelComma(balancedInner(t, "POWER"));
    return evalNumericArg(((_c = parts[0]) != null ? _c : "0").trim(), row) ** evalNumericArg(((_d = parts[1]) != null ? _d : "1").trim(), row);
  }
  if (up.startsWith("SQRT(")) {
    const x = evalNumericArg(balancedInner(t, "SQRT"), row);
    return x < 0 || !Number.isFinite(x) ? 0 : Math.sqrt(x);
  }
  if (up.startsWith("LOG(")) return evalLog(t, row);
  if (up.startsWith("INT(")) return Math.floor(evalNumericArg(balancedInner(t, "INT"), row));
  if (up.startsWith("CEILING(")) return evalCeiling(t, row);
  if (up.startsWith("LARGE(")) return evalLargeSmall(balancedInner(t, "LARGE"), row, true);
  if (up.startsWith("SMALL(")) return evalLargeSmall(balancedInner(t, "SMALL"), row, false);
  if (up.startsWith("RAND(")) return Math.random();
  if (up.startsWith("RADIANS("))
    return evalNumericArg(balancedInner(t, "RADIANS"), row) * Math.PI / 180;
  if (up.startsWith("COS(")) return Math.cos(evalNumericArg(balancedInner(t, "COS"), row));
  if (up.startsWith("SIN(")) return Math.sin(evalNumericArg(balancedInner(t, "SIN"), row));
  if (up.startsWith("COT(")) {
    const x = evalNumericArg(balancedInner(t, "COT"), row);
    const tan = Math.tan(x);
    return !Number.isFinite(tan) || tan === 0 ? 0 : 1 / tan;
  }
  if (up.startsWith("FIXED(")) return evalFixed(t, row);
  return null;
}
function evalGeneric(expr, row) {
  const t = expr.trim();
  return continuesAfterCall(t, row) ? evaluateWithArithmetic(t, row) : evalLeadingCall(t, row);
}
function evalLeadingCall(t, row) {
  if (!t) return null;
  const up = t.toUpperCase();
  if (up.startsWith("CONCAT(")) return evalStringy(t, row);
  if (up.startsWith("ROUND(")) return evalRound(t, row);
  {
    const lg = evalLogicLeading(t, row);
    if (lg !== null) return lg;
  }
  {
    const tx = tryEvalText(t, row);
    if (tx !== null) return tx;
  }
  {
    const dt = tryEvalDate(t, row);
    if (dt !== null) return dt;
  }
  const mv = evalMathVariadicCall(t, row);
  if (mv !== null) return mv;
  if (t[0] === "'" || t[0] === '"') return stripQuotes(t);
  if (/^\[[^\]]+\]$/.test(t)) return rowGet(row, t.slice(1, -1).trim());
  if (/\[[^\]]+\]/.test(t) || /^[\d.+\-*\/()\s]+$/.test(t)) return evaluateWithArithmetic(t, row);
  return evalStringy(t, row);
}
function evalIf(expr, row) {
  const inner = balancedInner(expr, "IF");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 3) return null;
  const ok = evalConditionOrNumeric(parts[0].trim(), row);
  return ok ? evalGeneric(parts[1].trim(), row) : evalGeneric(parts[2].trim(), row);
}
function extractDatePart(inner, row, part) {
  const raw = evalStringy(inner.trim(), row);
  const d = parseToDate(raw);
  if (!d) return null;
  if (part === "FullYear") return d.getFullYear();
  if (part === "Month") return d.getMonth() + 1;
  return d.getDate();
}
function stripOuterParentheses(s) {
  let t = s.trim();
  while (t.length > 0 && t[0] === "(" && isWholeStringBalancedParens(t)) {
    t = t.slice(1, -1).trim();
  }
  return t;
}
function isWholeStringBalancedParens(s) {
  if (!s.startsWith("(")) return false;
  let depth = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (c === "(") depth++;
    else if (c === ")") {
      depth--;
      if (depth === 0) return i === s.length - 1;
    }
  }
  return false;
}
function isBinaryMinusAt(s, i) {
  if (s[i] !== "-") return false;
  let j = i - 1;
  while (j >= 0 && /\s/.test(s[j])) j--;
  if (j < 0) return false;
  const prev = s[j];
  return !"(,+-*/".includes(prev);
}
function isBinaryPlusAt(s, i) {
  if (s[i] !== "+") return false;
  let j = i - 1;
  while (j >= 0 && /\s/.test(s[j])) j--;
  if (j < 0) return false;
  const prev = s[j];
  return !"(,+-*/".includes(prev);
}
function findLastTopLevelBinaryChar(s, ops) {
  let depth = 0;
  let inQuote = null;
  for (let i = s.length - 1; i >= 0; i--) {
    const ch = s[i];
    if (inQuote !== null) {
      if (ch === inQuote && (i === 0 || s[i - 1] !== "\\")) inQuote = null;
      continue;
    }
    if (ch === "'" || ch === '"') {
      inQuote = ch;
      continue;
    }
    if (ch === ")") depth++;
    else if (ch === "(") depth = Math.max(0, depth - 1);
    else if (depth === 0 && ops.includes(ch)) {
      if (ch === "-" && !isBinaryMinusAt(s, i)) continue;
      if (ch === "+" && !isBinaryPlusAt(s, i)) continue;
      return i;
    }
  }
  return null;
}
function toNumberish(v) {
  return parseNumericish(v);
}
function evaluateWithArithmetic(expr, row) {
  expr = stripOuterParentheses(expr.trim());
  if (!expr) return null;
  const t = expr.trim();
  if (isCallComparison(t)) return evalConditionOrNumeric(t, row);
  if (t.startsWith("-") && t.length > 1 && findLastTopLevelBinaryChar(t, "+-") === null) {
    return -toNumberish(evaluateWithArithmetic(t.slice(1).trim(), row));
  }
  if (t.startsWith("+") && findLastTopLevelBinaryChar(t, "+-") === null) {
    return evaluateWithArithmetic(t.slice(1).trim(), row);
  }
  let idx = findLastTopLevelBinaryChar(expr, "+-");
  if (idx != null) {
    const lhs = expr.slice(0, idx).trim();
    const rhs = expr.slice(idx + 1).trim();
    const op = expr[idx];
    if (lhs && rhs) {
      const lv = evaluateWithArithmetic(lhs, row);
      const rv = evaluateWithArithmetic(rhs, row);
      return op === "+" ? toNumberish(lv) + toNumberish(rv) : toNumberish(lv) - toNumberish(rv);
    }
  }
  idx = findLastTopLevelBinaryChar(expr, "*/");
  if (idx != null) {
    const lhs = expr.slice(0, idx).trim();
    const rhs = expr.slice(idx + 1).trim();
    const op = expr[idx];
    if (lhs && rhs) {
      const lv = toNumberish(evaluateWithArithmetic(lhs, row));
      const rv = toNumberish(evaluateWithArithmetic(rhs, row));
      return op === "*" ? lv * rv : rv === 0 ? 0 : lv / rv;
    }
  }
  return evaluateFormulaAtomic(expr, row);
}
function evaluateNumericExpr(e, row) {
  return toNumberish(evaluateWithArithmetic(e.trim(), row));
}
function evaluateFormulaAtomic(expr, row) {
  const known = leading;
  leading = null;
  if (known && known.text === expr && known.row === row) return known.value;
  const up = expr.toUpperCase();
  if (up.startsWith("CONCAT(")) return evalStringy(expr, row);
  {
    const lg = evalLogicLeading(expr, row);
    if (lg !== null) return lg;
  }
  if (up.startsWith("ROUND(")) return evalRound(expr, row);
  {
    const tx = tryEvalText(expr, row);
    if (tx !== null) return tx;
  }
  {
    const dt = tryEvalDate(expr, row);
    if (dt !== null) return dt;
  }
  {
    const mv = evalMathVariadicCall(expr, row);
    if (mv !== null) return mv;
  }
  if (up.startsWith("ABS(")) return Math.abs(evaluateNumericExpr(balancedInner(expr, "ABS"), row));
  if (up.startsWith("CEIL("))
    return Math.ceil(evaluateNumericExpr(balancedInner(expr, "CEIL"), row));
  if (up.startsWith("FLOOR("))
    return Math.floor(evaluateNumericExpr(balancedInner(expr, "FLOOR"), row));
  if (up.startsWith("SUBSTRING(")) return evalSubstringExpr(expr, row);
  return evalNumeric(expr, row);
}
function evaluateFormula(expression, row, opts) {
  var _a;
  const expr = expression.trim();
  if (!expr) return null;
  const rt = ((_a = opts == null ? void 0 : opts.resultType) != null ? _a : "").toLowerCase();
  if ((rt === "string" || rt === "text") && isPlainTextLiteral(expr)) {
    if (expr[0] === "'" || expr[0] === '"') return stripQuotes(expr);
    return expr;
  }
  if (expr.includes("&") && !isPlainTextLiteral(expr) && scanFormula(expr).ampersand) {
    inputIssues == null ? void 0 : inputIssues.push("公式里不支持用 & 连接文字，请改用 CONCAT。");
    return "";
  }
  return evaluateWithArithmetic(expr, row);
}
function evalSubstringExpr(expr, row) {
  var _a, _b;
  const inner = balancedInner(expr, "SUBSTRING");
  const parts = splitTopLevelComma(inner);
  const s = evalStringy(((_a = parts[0]) != null ? _a : "").trim(), row);
  let start = Math.round(evaluateNumericExpr(((_b = parts[1]) != null ? _b : "1").trim(), row));
  const lenPart = parts[2];
  if (start > 0) start -= 1;
  if (start < 0) start = 0;
  if (lenPart === void 0) return s.slice(start);
  const len = Math.max(0, Math.round(evaluateNumericExpr(lenPart.trim(), row)));
  return s.slice(start, start + len);
}

// src/features/formula-editor/utils/formula-atoms.ts
function hasUnbalancedBrackets(label) {
  let depth = 0;
  for (const char of label) {
    if (char === "[") depth += 1;
    if (char === "]") {
      depth -= 1;
      if (depth < 0) return true;
    }
  }
  return depth !== 0;
}
function formatBracketFormulaRef(label) {
  return `[${hasUnbalancedBrackets(label) ? JSON.stringify(label) : label}]`;
}
function atomKind(open) {
  if (open === "[") return "bracket";
  if (open === "{") return "brace";
  if (open === '"' || open === "'") return "string";
  return void 0;
}
function closeChar(kind, open) {
  if (kind === "bracket") return "]";
  if (kind === "brace") return "}";
  return open;
}
function readQuotedBracketLabel(input) {
  var _a, _b;
  const { text, index, quotedRef } = input;
  quotedRef.lastIndex = index;
  const match = quotedRef.exec(text);
  if (!match || !hasUnbalancedBrackets((_a = match[1]) != null ? _a : "")) return void 0;
  try {
    const label = JSON.parse((_b = match[1]) != null ? _b : "");
    if (formatBracketFormulaRef(label) !== match[0]) return void 0;
    return label;
  } catch (e) {
    return void 0;
  }
}
function scanPlainAtom(input) {
  const { text, start, kind, open } = input;
  const close = closeChar(kind, open);
  let depth = 1;
  let end = start + 1;
  while (end < text.length && depth > 0) {
    const ch = text[end];
    const hitsLineBreak = kind !== "string" && (ch === "\n" || ch === "\r");
    if (hitsLineBreak) break;
    if (kind === "string" && ch === "\\") {
      end += 1;
    } else if (ch === close) {
      depth -= 1;
    } else if (kind === "bracket" && ch === "[") {
      depth += 1;
    }
    end += 1;
  }
  return { kind, start, end: Math.min(end, text.length), closed: depth === 0 };
}
function scanFormulaAtoms(text) {
  var _a;
  const atoms = [];
  const quotedRef = /\[("(?:[^"\\\r\n]|\\.)*")\]/gy;
  for (let i = 0; i < text.length; i += 1) {
    const open = (_a = text[i]) != null ? _a : "";
    const kind = atomKind(open);
    if (kind === "bracket" && text[i + 1] === '"') {
      const label = readQuotedBracketLabel({ text, index: i, quotedRef });
      const atom = label ? {
        kind,
        start: i,
        end: quotedRef.lastIndex,
        closed: true,
        quotedLabel: label
      } : scanPlainAtom({ text, start: i, kind, open });
      atoms.push(atom);
      i = atom.end - 1;
    } else if (kind) {
      const atom = scanPlainAtom({ text, start: i, kind, open });
      atoms.push(atom);
      i = atom.end - 1;
    }
  }
  return atoms;
}
function scanFormulaReferences(text) {
  return scanFormulaAtoms(text).filter((atom) => atom.kind !== "string" && atom.closed && atom.end > atom.start + 2).map((atom) => {
    var _a;
    return {
      ...atom,
      label: ((_a = atom.quotedLabel) != null ? _a : text.slice(atom.start + 1, atom.end - 1)).trim()
    };
  });
}
function rewriteFormulaReferences(text, replace) {
  let result = "";
  let offset = 0;
  for (const ref of scanFormulaReferences(text)) {
    result += text.slice(offset, ref.start) + replace(ref, text.slice(ref.start, ref.end));
    offset = ref.end;
  }
  return result + text.slice(offset);
}

// src/features/formula-editor/runtime/formula-dependencies.ts
function parseFormulaDependencyLabels(formulaText) {
  const s = String(formulaText != null ? formulaText : "");
  const out = [];
  let i = 0;
  while (i < s.length) {
    const open = s.indexOf("{", i);
    if (open < 0) break;
    const close = s.indexOf("}", open + 1);
    if (close < 0) break;
    const inner = s.slice(open + 1, close).trim();
    if (inner) out.push(inner);
    i = close + 1;
  }
  return out;
}
function orderFieldDependencies(graph) {
  const ordered = [];
  const blocked = /* @__PURE__ */ new Set();
  const visiting = [];
  const done = /* @__PURE__ */ new Set();
  let cycle = [];
  function visit(id) {
    var _a;
    const index = visiting.indexOf(id);
    if (index >= 0) {
      if (!cycle.length) cycle = [...visiting.slice(index), id];
      return false;
    }
    if (done.has(id)) return !blocked.has(id);
    visiting.push(id);
    let safe = true;
    for (const dependency of (_a = graph.get(id)) != null ? _a : []) if (!visit(dependency)) safe = false;
    visiting.pop();
    done.add(id);
    if (safe) ordered.push(id);
    else blocked.add(id);
    return safe;
  }
  for (const id of graph.keys()) visit(id);
  return { ordered, blocked, cycle };
}

// src/views/form-designer/utils/date-display.ts
var import_dayjs = __toESM(require_dayjs_min(), 1);
var DATE_TYPE_SELECT_OPTIONS = [
  { label: "年-月", value: "YYYY-MM" },
  { label: "年-月-日", value: "YYYY-MM-DD" },
  { label: "年-月-日 时:分", value: "YYYY-MM-DD HH:mm" },
  { label: "年-月-日 时:分:秒", value: "YYYY-MM-DD HH:mm:ss" }
];
var ALLOWED_FORMATS = new Set(DATE_TYPE_SELECT_OPTIONS.map((o) => o.value));
function normalizeDateTypeFormat(format) {
  const v = String(format || "").trim();
  return ALLOWED_FORMATS.has(v) ? v : "YYYY-MM-DD";
}
function formatCurrentTimeByFieldFormat(format, now = /* @__PURE__ */ new Date()) {
  return (0, import_dayjs.default)(now).format(normalizeDateTypeFormat(format));
}

// src/views/form-designer/utils/relation-attribute-utils.ts
function choiceOptionStoredValue(option) {
  var _a, _b;
  return String((_a = option.value) != null ? _a : "").trim() || String((_b = option.label) != null ? _b : "").trim();
}
function listChoiceOptionStoredValues(options) {
  if (!Array.isArray(options)) return [];
  const values = [];
  const seen = /* @__PURE__ */ new Set();
  for (const option of options) {
    if (option && typeof option === "object") {
      const value = choiceOptionStoredValue(option);
      if (value && !seen.has(value)) {
        seen.add(value);
        values.push(value);
      }
    }
  }
  return values;
}

// src/views/form-designer/utils/default-value-utils.ts
function parseDefaultValueMode(raw) {
  const mode = String(raw != null ? raw : "none");
  if (mode === "custom" || mode === "linkage" || mode === "formula") return mode;
  return "none";
}
function readString(item, ...keys) {
  for (const key of keys) {
    const value = item[key];
    if (value !== void 0 && value !== null && value !== "") {
      return String(value);
    }
  }
  return "";
}
function parseDefaultLinkageConfig(raw) {
  var _a, _b, _c, _d, _e, _f, _g, _h;
  if (!raw || typeof raw !== "object") return null;
  const item = raw;
  const sourceSystemId = Number((_b = (_a = item.sourceSystemId) != null ? _a : item.source_system_id) != null ? _b : 0);
  const sourceColumnId = Number((_d = (_c = item.sourceColumnId) != null ? _c : item.source_column_id) != null ? _d : 0);
  if (sourceSystemId <= 0 || sourceColumnId <= 0) return null;
  const filtersRaw = item.filters;
  const filters = Array.isArray(filtersRaw) ? filtersRaw : [];
  return {
    sourceFormName: readString(item, "sourceFormName", "source_form_name"),
    sourceSystemId,
    sourceColumnId,
    sourceDefinitionId: Number((_f = (_e = item.sourceDefinitionId) != null ? _e : item.source_definition_id) != null ? _f : 0) || null,
    filterMatchMode: String((_h = (_g = item.filterMatchMode) != null ? _g : item.filter_match_mode) != null ? _h : "all") === "any" ? "any" : "all",
    filters,
    sourceFieldId: readString(item, "sourceFieldId", "source_field_id"),
    sourceDisplayPath: readString(item, "sourceDisplayPath", "source_display_path")
  };
}
function isDefaultLinkageConfigured(config) {
  if (!config) return false;
  if (config.sourceSystemId <= 0 || config.sourceColumnId <= 0) return false;
  if (!config.sourceFieldId && !config.sourceDisplayPath) return false;
  return true;
}
function normalizeDefaultFormulaFieldRefs(formulaText) {
  return rewriteFormulaReferences(
    String(formulaText != null ? formulaText : ""),
    (ref, raw) => ref.kind === "brace" ? formatBracketFormulaRef(ref.label) : raw
  );
}
function readDefaultFormulaText(specialSettings) {
  var _a, _b;
  const settings = specialSettings != null ? specialSettings : {};
  const current = String((_a = settings.defaultFormulaText) != null ? _a : "").trim();
  return normalizeDefaultFormulaFieldRefs(current || String((_b = settings.formulaText) != null ? _b : "").trim());
}
function hasConfiguredCustomDefault(value) {
  if (value === void 0 || value === null) return false;
  if (Array.isArray(value)) return value.length > 0;
  return String(value) !== "";
}
function readDefaultMode(specialSettings) {
  const settings = specialSettings != null ? specialSettings : {};
  const explicit = parseDefaultValueMode(settings.defaultMode);
  const hasFormula = readDefaultFormulaText(settings) !== "";
  const hasLinkage = isDefaultLinkageConfigured(parseDefaultLinkageConfig(settings.defaultLinkage));
  const hasCustom = hasConfiguredCustomDefault(settings.defaultValue);
  if (explicit === "formula" && hasFormula) return "formula";
  if (explicit === "linkage" && hasLinkage) return "linkage";
  if (explicit === "custom" && hasCustom) return "custom";
  if (hasFormula) return "formula";
  if (hasLinkage) return "linkage";
  if (hasCustom) return "custom";
  return explicit;
}
var MEMBER_FIELD_TYPES = /* @__PURE__ */ new Set(["member_picker", "member_multi"]);
var DEPARTMENT_FIELD_TYPES = /* @__PURE__ */ new Set(["department_picker", "department_multi"]);
function hasConfiguredFieldDefault(field) {
  var _a, _b, _c, _d;
  const settings = (_a = field.specialSettings) != null ? _a : {};
  const type = String((_b = field.type) != null ? _b : "");
  if (String((_c = settings.formulaText) != null ? _c : "").trim() !== "") return false;
  if (MEMBER_FIELD_TYPES.has(type) && settings.defaultCurrentAccount === true) return true;
  if (DEPARTMENT_FIELD_TYPES.has(type) && settings.defaultCurrentDepartment === true) return true;
  const explicit = String((_d = settings.defaultMode) != null ? _d : "none");
  const dynamicMode = explicit === "linkage" || explicit === "formula";
  if (type === "date_time" && settings.defaultCurrentTime === true && !dynamicMode) return true;
  if (readDefaultMode(settings) === "formula") return true;
  if (explicit === "linkage") {
    return isDefaultLinkageConfigured(parseDefaultLinkageConfig(settings.defaultLinkage));
  }
  if (explicit === "custom") return hasConfiguredCustomDefault(settings.defaultValue);
  return false;
}
var CHOICE_DEFAULT_FIELD_TYPES = /* @__PURE__ */ new Set(["radio", "checkbox", "select", "multi_select"]);
function isChoiceDefaultFieldType(type) {
  return CHOICE_DEFAULT_FIELD_TYPES.has(String(type || ""));
}
function isMultiChoiceDefaultFieldType(type) {
  return type === "checkbox" || type === "multi_select";
}
function coerceDefaultValueByFieldType(raw, fieldType) {
  const type = String(fieldType || "");
  if (type === "checkbox" || type === "multi_select") {
    if (Array.isArray(raw)) return raw.map(String);
    const text = String(raw != null ? raw : "").trim();
    if (!text) return [];
    return text.split(/[,，]/).map((s) => s.trim()).filter(Boolean);
  }
  if (type === "number") {
    if (raw === "" || raw === null || raw === void 0) return "";
    return typeof raw === "string" || typeof raw === "number" ? raw : "";
  }
  if (type === "date_range") {
    return Array.isArray(raw) ? raw : [];
  }
  if (raw === null || raw === void 0) return "";
  return raw;
}
function hasNonEmptyCustomDefaultValue(value) {
  if (value === void 0 || value === null) return false;
  if (typeof value === "string") return value.trim() !== "";
  if (Array.isArray(value)) return value.length > 0;
  return true;
}
function hasEffectiveModelValueForCustomDefault(value) {
  if (value === void 0) return false;
  if (value === null) return false;
  if (typeof value === "string") return value.trim() !== "";
  if (Array.isArray(value)) return value.length > 0;
  if (typeof value === "number") return Number.isFinite(value);
  if (typeof value === "boolean") return true;
  if (typeof value === "object") return true;
  return true;
}
function resolveDefaultCurrentTimeFromField(field, now = /* @__PURE__ */ new Date()) {
  var _a, _b, _c;
  if (field.type !== "date_time") return void 0;
  if (!((_a = field.specialSettings) == null ? void 0 : _a.defaultCurrentTime)) return void 0;
  const mode = String((_b = field.specialSettings.defaultMode) != null ? _b : "none");
  if (mode === "linkage" || mode === "formula") return void 0;
  return formatCurrentTimeByFieldFormat(String((_c = field.specialSettings.format) != null ? _c : ""), now);
}
function readChoiceDefaultTokens(fieldType, raw) {
  if (!isChoiceDefaultFieldType(fieldType)) return [];
  const coerced = coerceDefaultValueByFieldType(raw, fieldType);
  if (Array.isArray(coerced)) {
    return coerced.map((item) => String(item).trim()).filter(Boolean);
  }
  const text = String(coerced != null ? coerced : "").trim();
  return text ? [text] : [];
}
function sanitizeChoiceCustomDefault(fieldType, options, raw) {
  var _a;
  if (!isChoiceDefaultFieldType(fieldType)) return raw;
  const valid = new Set(listChoiceOptionStoredValues(options));
  const kept = readChoiceDefaultTokens(fieldType, raw).filter((token) => valid.has(token));
  if (isMultiChoiceDefaultFieldType(fieldType)) return kept;
  return (_a = kept[0]) != null ? _a : "";
}
function resolveCustomDefaultValue(fieldType, specialSettings) {
  const settings = specialSettings != null ? specialSettings : {};
  if (settings.defaultValue === void 0) return void 0;
  if (isChoiceDefaultFieldType(fieldType)) {
    return sanitizeChoiceCustomDefault(fieldType, settings.options, settings.defaultValue);
  }
  return coerceDefaultValueByFieldType(settings.defaultValue, fieldType);
}
function applyStaticDefaultToRecord(field, target) {
  var _a, _b;
  if (hasEffectiveModelValueForCustomDefault(target[field.id])) return;
  const currentTime = resolveDefaultCurrentTimeFromField(field);
  if (currentTime !== void 0) {
    target[field.id] = currentTime;
    return;
  }
  const mode = String((_b = (_a = field.specialSettings) == null ? void 0 : _a.defaultMode) != null ? _b : "none");
  if (mode !== "custom") return;
  const customVal = resolveCustomDefaultValue(field.type, field.specialSettings);
  if (customVal !== void 0 && hasNonEmptyCustomDefaultValue(customVal)) {
    target[field.id] = customVal;
  }
}

// src/views/form-designer/utils/field-dependencies.ts
function buildFieldDependencyGraph(fields, override) {
  const entries = [];
  function walk(list, owner) {
    var _a;
    for (const field of list) {
      entries.push({ field, owner });
      walk((_a = field.children) != null ? _a : [], field.type === "subform" ? field : owner);
    }
  }
  walk(fields, null);
  const graph = /* @__PURE__ */ new Map();
  for (const { field, owner } of entries) {
    let text = readDefaultMode(field.specialSettings) === "formula" ? readDefaultFormulaText(field.specialSettings) : "";
    if ((override == null ? void 0 : override.id) === field.id) text = override.text;
    const refs = scanFormulaReferences(text);
    const dependencies = /* @__PURE__ */ new Set();
    for (const { label: ref } of refs) {
      const candidates = owner ? [
        ...entries.filter((entry) => {
          var _a;
          return ((_a = entry.owner) == null ? void 0 : _a.id) === owner.id;
        }),
        ...entries.filter((entry) => {
          var _a;
          return ((_a = entry.owner) == null ? void 0 : _a.id) !== owner.id;
        })
      ] : entries;
      const match = candidates.find((candidate) => {
        const label = String(candidate.field.label || candidate.field.id).trim();
        if (owner && candidate.owner && candidate.owner.id !== owner.id) return false;
        if (!candidate.owner) return ref === label || ref === candidate.field.id;
        const prefix = String(candidate.owner.label || "").trim();
        return ref === `${prefix}-${label}` || ref === `${prefix}.${label}` || candidate.owner.id === (owner == null ? void 0 : owner.id) && (ref === label || ref === candidate.field.id);
      });
      if (match) dependencies.add(match.field.id);
    }
    graph.set(field.id, [...dependencies]);
  }
  return graph;
}

// src/views/form-designer/utils/formula-syntax.ts
function formulaSyntaxError(formulaText) {
  const text = String(formulaText != null ? formulaText : "");
  if (!text.trim()) return "";
  let paren = 0;
  const atoms = new Map(scanFormulaAtoms(text).map((atom) => [atom.start, atom]));
  for (let i = 0; i < text.length; i += 1) {
    const ch = text[i];
    const atom = atoms.get(i);
    if (atom) {
      if (!atom.closed && atom.kind === "string") return "公式不完整：引号未闭合。";
      if (!atom.closed && atom.kind === "bracket") return "公式不完整：字段引用的中括号未闭合。";
      i = atom.end - 1;
    } else if (ch === "]") {
      return "公式不完整：存在多余的右中括号。";
    } else if (ch === "(") {
      paren += 1;
    } else if (ch === ")") {
      if (paren === 0) return "公式不完整：存在多余的右括号。";
      paren -= 1;
    }
  }
  if (paren > 0) return "公式不完整：括号未闭合。";
  return "";
}
var SUPPORTED_FORMULA_FUNCTIONS = new Set(
  "SUM AVERAGE PRODUCT MAX MIN COUNT COUNTIF SUMIF LARGE SMALL MOD POWER SQRT LOG INT CEILING CEIL FLOOR ABS ROUND FIXED RAND RADIANS SIN COS COT IF IFS AND OR XOR NOT TRUE FALSE ISEMPTY ISNULL HASEMPTYTEXT NUMBERCOMPARE TIMECOMPARE GE GT LT NE EQ CONCAT CONCATENATE ARRAYGET PINYINHEADCHAR REPLACE REPT RMBFORMAT SEARCH SPLIT MID LEFT RIGHT TEXT TRIM UUID UPPER LOWER LENGTH LEN VALUE SUBSTRING DATE DATE_FORMAT DATEDELTA EDATE DATEDIF DAYBEGIN DAYEND DAYS DAYS360 NETWORKDAYS WORKDAY ISOWEEKNUM WEEKNUM YEARBEGIN YEAREND TIMESTAMP TIMED TIMEH TIMEM TIMES TIME HOUR MINUTE SECOND YEAR MONTH DAY CASCADEDATEINTERVAL CASCADEDATEINTERVALV2 NOW TODAY SYSTIME".split(" ")
);

// src/views/form-designer/utils/default-value-formula-runtime.ts
function safeFormulaOrder(targets, context) {
  const { ordered } = orderFieldDependencies(buildFieldDependencyGraph(context));
  const byId = new Map(targets.map((field) => [field.id, field]));
  return ordered.flatMap((id) => {
    const field = byId.get(id);
    return field ? [field] : [];
  });
}
var FORMULA_FIELD_TYPES = /* @__PURE__ */ new Set([
  "input_text",
  "textarea",
  "number",
  "radio",
  "checkbox",
  "select",
  "multi_select",
  "date_time"
]);
function walkFormulaContextFields(fields, excludeFieldId, out) {
  var _a;
  for (const field of fields) {
    if (field.id === excludeFieldId) {
    } else if (field.type === "divider" || field.type === "query") {
    } else if (field.type === "subform" || field.type === "tabs") {
      if ((_a = field.children) == null ? void 0 : _a.length) walkFormulaContextFields(field.children, excludeFieldId, out);
    } else if (FORMULA_FIELD_TYPES.has(field.type)) {
      out.push(field);
    }
  }
}
function listDefaultFormulaContextFields(allFields, excludeFieldId) {
  const out = [];
  walkFormulaContextFields(allFields, excludeFieldId, out);
  return out;
}
function buildSubformColumnRefLabel(subformLabel, columnLabel) {
  const subform = String(subformLabel || "").trim();
  const column = String(columnLabel || "").trim();
  if (!subform || !column) return column;
  return `${subform}-${column}`;
}
function buildLegacySubformColumnRefLabel(subformLabel, columnLabel) {
  const subform = String(subformLabel || "").trim();
  const column = String(columnLabel || "").trim();
  if (!subform || !column) return column;
  return `${subform}.${column}`;
}
function buildDefaultFormulaEvalRow(input) {
  var _a, _b;
  const row = { ...input.model };
  const ctxFields = listDefaultFormulaContextFields(input.schemaFields, input.excludeFieldId);
  for (const field of ctxFields) {
    const label = String(field.label || field.id).trim();
    if (label) {
      const key = field.id;
      const fromModel = input.model[key];
      if (fromModel !== void 0) {
        row[label] = fromModel;
        row[key] = fromModel;
      }
    }
  }
  for (const dialogField of input.dialogFields) {
    const key = String((_a = dialogField.key) != null ? _a : "");
    const label = String((_b = dialogField.label) != null ? _b : key).trim();
    if (key && label) {
      const val = input.model[key];
      if (val !== void 0) {
        row[label] = val;
        row[key] = val;
      }
    }
  }
  return row;
}
function normalizeFormulaNumberNoise(value) {
  if (typeof value === "number" && Number.isFinite(value) && !Number.isInteger(value)) {
    return Number(value.toFixed(10));
  }
  return value;
}
var FORMULA_REF_UNSAFE_CHAR_PATTERN = /[+\-*/,()'"[\]]/;
function maskUnsafeFormulaFieldRefs(formulaText, evalRow) {
  const text = String(formulaText != null ? formulaText : "");
  const tokenByLabel = /* @__PURE__ */ new Map();
  let seq = 0;
  const masked = rewriteFormulaReferences(text, ({ kind, label }, whole) => {
    if (kind !== "bracket" || !FORMULA_REF_UNSAFE_CHAR_PATTERN.test(label)) return whole;
    const existing = tokenByLabel.get(label);
    if (existing) return `[${existing}]`;
    let token = `__DVFREF${seq}__`;
    while (jdyHasOwn(evalRow, token)) {
      seq += 1;
      token = `__DVFREF${seq}__`;
    }
    seq += 1;
    tokenByLabel.set(label, token);
    return `[${token}]`;
  });
  if (tokenByLabel.size === 0) return { formulaText: text, evalRow };
  const nextRow = { ...evalRow };
  for (const [label, token] of tokenByLabel) nextRow[token] = evalRow[label];
  return { formulaText: masked, evalRow: nextRow };
}
function evaluateDefaultFormulaWithEvalRow(input) {
  var _a;
  const rawFormula = String((_a = input.formulaText) != null ? _a : "").trim();
  if (!rawFormula) return void 0;
  if (formulaSyntaxError(rawFormula)) return void 0;
  const masked = maskUnsafeFormulaFieldRefs(
    normalizeDefaultFormulaFieldRefs(rawFormula),
    input.evalRow
  );
  try {
    const result = evaluateFormula(masked.formulaText, masked.evalRow, {
      resultType: input.targetFieldType === "number" ? "number" : "string"
    });
    if (result === null || result === void 0) return void 0;
    return coerceDefaultValueByFieldType(
      normalizeFormulaNumberNoise(result),
      input.targetFieldType
    );
  } catch (e) {
    return void 0;
  }
}
var SUBFORM_AGGREGATE_CALL_PATTERN = /\b(SUM|AVERAGE|PRODUCT|MAX|MIN|COUNT|LARGE|SMALL)\s*\(([^()]*)\)/gi;
function collectSubformColumnValues(fields, model) {
  const columnValues = /* @__PURE__ */ new Map();
  const register = (key, values) => {
    if (key && !columnValues.has(key)) columnValues.set(key, values);
  };
  const walk = (list) => {
    var _a, _b;
    for (const field of list) {
      if (field.type === "subform") {
        const rawRows = model[field.id];
        const rows = Array.isArray(rawRows) ? rawRows : [];
        for (const column of (_a = field.children) != null ? _a : []) {
          const values = rows.map(
            (row) => row && typeof row === "object" ? row[column.id] : void 0
          );
          const columnLabel = String(column.label || "").trim();
          register(buildSubformColumnRefLabel(field.label, columnLabel), values);
          register(buildLegacySubformColumnRefLabel(field.label, columnLabel), values);
          register(columnLabel, values);
          register(column.id, values);
        }
      } else if (field.type === "tabs" && ((_b = field.children) == null ? void 0 : _b.length)) {
        walk(field.children);
      }
    }
  };
  walk(fields);
  return columnValues;
}
function toFormulaNumericLiterals(values) {
  const literals = [];
  for (const value of values) {
    if (!isEmptyFormulaOperand(value)) {
      const num = Number(value);
      if (Number.isFinite(num)) literals.push(String(num));
    }
  }
  return literals;
}
function expandSubformAggregateRefs(input) {
  if (!input.columnValues.size) return input.formulaText;
  const text = input.formulaText;
  const syntax = text.split("");
  for (const { start, end } of scanFormulaAtoms(text)) syntax.fill("~", start, end);
  let result = "";
  let offset = 0;
  for (const match of syntax.join("").matchAll(SUBFORM_AGGREGATE_CALL_PATTERN)) {
    const [call, fnName, argSyntax] = match;
    const end = match.index + call.length;
    const args = [];
    let expanded = false;
    const argStart = end - 1 - argSyntax.length;
    for (const arg of splitFormulaArgs(text.slice(argStart, end - 1))) {
      const ref = standaloneBracketRef(arg);
      const values = ref ? input.columnValues.get(ref) : void 0;
      if (values && !jdyHasOwn(input.evalRow, ref)) {
        args.push(...toFormulaNumericLiterals(values));
        expanded = true;
      } else if (arg) {
        args.push(arg);
      }
    }
    if (expanded) {
      result += `${text.slice(offset, match.index)}${fnName}(${args.join(",")})`;
      offset = end;
    }
  }
  return result + text.slice(offset);
}
function standaloneBracketRef(text) {
  const [ref] = scanFormulaReferences(text);
  return (ref == null ? void 0 : ref.kind) === "bracket" && ref.start === 0 && ref.end === text.length ? ref.label : "";
}
function indexSumIfColumns(fields, model) {
  const byLabel = /* @__PURE__ */ new Map();
  const register = (key, binding) => {
    if (key && !byLabel.has(key)) byLabel.set(key, binding);
  };
  const walk = (list) => {
    var _a, _b;
    for (const field of list) {
      if (field.type === "subform") {
        const rawRows = model[field.id];
        const rows = Array.isArray(rawRows) ? rawRows.map(
          (row) => row && typeof row === "object" ? row : {}
        ) : [];
        const subformLabel = String(field.label || "").trim();
        const group = {
          subformLabel,
          columns: (_a = field.children) != null ? _a : [],
          rows
        };
        for (const column of group.columns) {
          const columnLabel = String(column.label || "").trim();
          const binding = { group, columnId: column.id };
          register(buildSubformColumnRefLabel(subformLabel, columnLabel), binding);
          register(buildLegacySubformColumnRefLabel(subformLabel, columnLabel), binding);
          register(columnLabel, binding);
          register(column.id, binding);
        }
      } else if (field.type === "tabs" && ((_b = field.children) == null ? void 0 : _b.length)) {
        walk(field.children);
      }
    }
  };
  walk(fields);
  return byLabel;
}
function matchingParen(text, open) {
  var _a;
  let depth = 0;
  const atoms = new Map(
    scanFormulaAtoms(text.slice(open)).map((atom) => [open + atom.start, open + atom.end])
  );
  for (let i = open; i < text.length; i += 1) {
    const ch = (_a = text[i]) != null ? _a : "";
    const end = atoms.get(i);
    if (end !== void 0) {
      i = end - 1;
    } else if (ch === "(") {
      depth += 1;
    } else if (ch === ")") {
      depth -= 1;
      if (depth === 0) return i;
    }
  }
  return -1;
}
function splitFormulaArgs(inner) {
  var _a;
  const parts = [];
  let buf = "";
  let depth = 0;
  const atoms = new Map(scanFormulaAtoms(inner).map((atom) => [atom.start, atom.end]));
  for (let i = 0; i < inner.length; i += 1) {
    const ch = (_a = inner[i]) != null ? _a : "";
    const end = atoms.get(i);
    if (end !== void 0) {
      buf += inner.slice(i, end);
      i = end - 1;
    } else if (ch === "(") {
      depth += 1;
      buf += ch;
    } else if (ch === ")") {
      depth -= 1;
      buf += ch;
    } else if (ch === "," && depth === 0) {
      parts.push(buf.trim());
      buf = "";
    } else {
      buf += ch;
    }
  }
  if (buf.trim() || parts.length > 0) parts.push(buf.trim());
  return parts;
}
function isSumIfCallAt(text, index) {
  var _a;
  if (text.slice(index, index + 5).toUpperCase() !== "SUMIF") return false;
  const prev = index > 0 ? (_a = text[index - 1]) != null ? _a : "" : "";
  if (prev && /[A-Za-z0-9_]/.test(prev)) return false;
  return /^\s*\(/.test(text.slice(index + 5));
}
function formulaNumberLiteral(value) {
  if (!Number.isFinite(value)) return "(0)";
  const normalized = Number.isInteger(value) ? value : Number(value.toFixed(10));
  return `(${String(normalized)})`;
}
function scalarSumIfOnRow(input) {
  const rowEval = { ...input.evalRow };
  for (const column of input.group.columns) {
    const columnLabel = String(column.label || "").trim();
    const value = input.row[column.id];
    rowEval[column.id] = value;
    if (columnLabel) {
      rowEval[columnLabel] = value;
      rowEval[buildSubformColumnRefLabel(input.group.subformLabel, columnLabel)] = value;
      rowEval[buildLegacySubformColumnRefLabel(input.group.subformLabel, columnLabel)] = value;
    }
  }
  const masked = maskUnsafeFormulaFieldRefs(input.call, rowEval);
  const result = evaluateFormula(masked.formulaText, masked.evalRow, { resultType: "number" });
  const num = typeof result === "number" ? result : Number(result);
  return Number.isFinite(num) ? num : 0;
}
function reduceSumIfCall(input) {
  var _a;
  const args = splitFormulaArgs(input.inner);
  if (args.length < 3) return input.call;
  const ref = standaloneBracketRef((_a = args[0]) != null ? _a : "");
  if (!ref || jdyHasOwn(input.evalRow, ref)) return input.call;
  const binding = input.bindings.get(ref);
  if (!binding) return input.call;
  let total = 0;
  for (const row of binding.group.rows) {
    if (!isEmptyFormulaOperand(row[binding.columnId])) {
      total += scalarSumIfOnRow({
        call: input.call,
        group: binding.group,
        row,
        evalRow: input.evalRow
      });
    }
  }
  return formulaNumberLiteral(total);
}
function expandSumIfSubformCalls(input) {
  var _a;
  const bindings = indexSumIfColumns(input.schemaFields, input.model);
  if (!bindings.size) return input.formulaText;
  const text = input.formulaText;
  let out = "";
  const atoms = new Map(scanFormulaAtoms(text).map((atom) => [atom.start, atom.end]));
  for (let i = 0; i < text.length; i += 1) {
    const ch = (_a = text[i]) != null ? _a : "";
    const end = atoms.get(i);
    if (end !== void 0) {
      out += text.slice(i, end);
      i = end - 1;
    } else if (isSumIfCallAt(text, i)) {
      const open = text.indexOf("(", i);
      const close = open >= 0 ? matchingParen(text, open) : -1;
      if (close < 0) {
        out += text.slice(i);
        break;
      }
      out += reduceSumIfCall({
        call: text.slice(i, close + 1),
        inner: text.slice(open + 1, close),
        bindings,
        evalRow: input.evalRow
      });
      i = close;
    } else {
      out += ch;
    }
  }
  return out;
}
function resolveDefaultFormulaValue(input) {
  var _a;
  const evalRow = buildDefaultFormulaEvalRow({
    model: input.model,
    dialogFields: input.dialogFields,
    schemaFields: input.schemaFields,
    excludeFieldId: input.excludeFieldId
  });
  const formulaText = normalizeDefaultFormulaFieldRefs(String((_a = input.formulaText) != null ? _a : ""));
  return evaluateDefaultFormulaWithEvalRow({
    formulaText: expandSubformAggregateRefs({
      formulaText: expandSumIfSubformCalls({
        formulaText,
        evalRow,
        schemaFields: input.schemaFields,
        model: input.model
      }),
      evalRow,
      columnValues: collectSubformColumnValues(input.schemaFields, input.model)
    }),
    targetFieldType: input.targetFieldType,
    evalRow
  });
}
function walkSubformDefaultFormulaTargets(fields, out) {
  var _a, _b;
  for (const field of fields) {
    if (field.type === "subform") {
      const columns = ((_a = field.children) != null ? _a : []).filter(
        (child) => readDefaultMode(child.specialSettings) === "formula" && readDefaultFormulaText(child.specialSettings) !== ""
      );
      if (columns.length) out.push({ subform: field, columns });
    } else if (field.type === "tabs" && ((_b = field.children) == null ? void 0 : _b.length)) {
      walkSubformDefaultFormulaTargets(field.children, out);
    }
  }
}
function registerSubformRowColumnValue(input) {
  input.evalRow[input.column.id] = input.value;
  const label = String(input.column.label || input.column.id).trim();
  if (!label) return;
  input.evalRow[label] = input.value;
  const refLabel = buildSubformColumnRefLabel(input.subformLabel, label);
  if (refLabel !== label) input.evalRow[refLabel] = input.value;
  const legacyRefLabel = buildLegacySubformColumnRefLabel(input.subformLabel, label);
  if (legacyRefLabel !== label && legacyRefLabel !== refLabel) {
    input.evalRow[legacyRefLabel] = input.value;
  }
}
function buildSubformRowFormulaEvalRow(input) {
  const evalRow = { ...input.rootEvalRow };
  for (const column of input.columns) {
    const value = column.id === input.targetColumnId ? void 0 : input.row[column.id];
    if (value !== void 0) {
      registerSubformRowColumnValue({
        evalRow,
        column,
        value,
        subformLabel: input.subformLabel
      });
    }
  }
  return evalRow;
}
function applyDefaultFormulasToSubformRows(fields, model, options) {
  var _a, _b, _c;
  const targets = [];
  walkSubformDefaultFormulaTargets(fields, targets);
  const { blocked } = orderFieldDependencies(buildFieldDependencyGraph(fields));
  for (const target of targets) {
    const rows = model[target.subform.id];
    if (Array.isArray(rows)) {
      const columns = (_a = target.subform.children) != null ? _a : [];
      const rootEvalRow = buildDefaultFormulaEvalRow({
        model,
        dialogFields: [],
        schemaFields: fields,
        excludeFieldId: target.subform.id
      });
      for (const row of rows) {
        if (row && typeof row === "object" && ((_c = (_b = options == null ? void 0 : options.includeRow) == null ? void 0 : _b.call(options, row)) != null ? _c : true)) {
          applyDefaultFormulasToSubformRow({
            row,
            columns,
            targetColumns: target.columns.filter((column) => !blocked.has(column.id)),
            rootEvalRow,
            subformLabel: String(target.subform.label || "").trim(),
            recalculate: Boolean(options == null ? void 0 : options.recalculate)
          });
        }
      }
    }
  }
}
function isEmptyFormulaOperand(value) {
  if (value === null || value === void 0) return true;
  if (Array.isArray(value)) return value.length === 0;
  if (typeof value === "string") return value.trim() === "";
  if (typeof value === "number") return Number.isNaN(value);
  return false;
}
function hasComputableFormulaOperand(formulaText, evalRow) {
  const refs = scanFormulaReferences(formulaText).map(({ label }) => label).filter(Boolean);
  if (!refs.length) return true;
  return refs.some((ref) => !isEmptyFormulaOperand(evalRow[ref]));
}
function applyDefaultFormulasToSubformRow(input) {
  for (const column of safeFormulaOrder(input.targetColumns, [
    {
      id: "__subform__",
      label: input.subformLabel,
      type: "subform",
      children: input.columns
    }
  ])) {
    const shouldSkip = !input.recalculate && hasEffectiveModelValueForCustomDefault(input.row[column.id]);
    if (!shouldSkip) {
      const formulaText = readDefaultFormulaText(column.specialSettings);
      const evalRow = buildSubformRowFormulaEvalRow({
        rootEvalRow: input.rootEvalRow,
        columns: input.columns,
        row: input.row,
        targetColumnId: column.id,
        subformLabel: input.subformLabel
      });
      if (formulaSyntaxError(formulaText)) {
        if (input.recalculate) input.row[column.id] = "";
      } else if (hasComputableFormulaOperand(formulaText, evalRow)) {
        const value = evaluateDefaultFormulaWithEvalRow({
          formulaText,
          targetFieldType: column.type,
          evalRow
        });
        if (value !== void 0) {
          input.row[column.id] = value;
        }
      } else if (input.recalculate && !isEmptyFormulaOperand(input.row[column.id])) {
        input.row[column.id] = "";
      }
    }
  }
}
var DATE_INPUT_FUNCTIONS = /\b(EDATE|DATEDIF)\s*\(/i;
function listDefaultFormulaInputIssues(fields, model) {
  const out = [];
  const isTarget = (field) => readDefaultMode(field.specialSettings) === "formula" && DATE_INPUT_FUNCTIONS.test(readDefaultFormulaText(field.specialSettings));
  const add = (label, run) => {
    for (const issue of collectFormulaInputIssues(run)) out.push(`${label}：${issue}`);
  };
  const targets = [];
  walkSchemaDefaultFormulaFields(fields, targets);
  for (const field of targets.filter(isTarget)) {
    add(
      String(field.label || field.id),
      () => resolveDefaultFormulaValue({
        formulaText: readDefaultFormulaText(field.specialSettings),
        targetFieldType: field.type,
        model,
        dialogFields: [],
        schemaFields: fields,
        excludeFieldId: field.id
      })
    );
  }
  const subforms = [];
  walkSubformDefaultFormulaTargets(fields, subforms);
  for (const { subform, columns } of subforms) {
    const rows = model[subform.id];
    if (Array.isArray(rows) && columns.some(isTarget)) {
      rows.forEach((row, index) => {
        if (!row || typeof row !== "object") return;
        add(
          `${subform.label}第 ${index + 1} 行`,
          () => applyDefaultFormulasToSubformRows(
            fields,
            { ...model, [subform.id]: [{ ...row }] },
            { recalculate: true }
          )
        );
      });
    }
  }
  return out;
}
function walkSchemaDefaultFormulaFields(fields, out) {
  var _a;
  for (const field of fields) {
    if (field.type === "divider" || field.type === "query" || field.type === "subform") {
    } else if (field.type === "tabs") {
      if ((_a = field.children) == null ? void 0 : _a.length) walkSchemaDefaultFormulaFields(field.children, out);
    } else if (readDefaultMode(field.specialSettings) === "formula") {
      out.push(field);
    }
  }
}
function applyDefaultFormulasToRuntimeModel(fields, model, options) {
  applyDefaultFormulasToSubformRows(fields, model, options);
  const targets = [];
  walkSchemaDefaultFormulaFields(fields, targets);
  for (const field of safeFormulaOrder(targets, fields)) {
    const shouldSkip = !(options == null ? void 0 : options.recalculate) && hasEffectiveModelValueForCustomDefault(model[field.id]);
    const formulaText = readDefaultFormulaText(field.specialSettings);
    if (!shouldSkip && formulaText && formulaSyntaxError(formulaText)) {
      if (options == null ? void 0 : options.recalculate) model[field.id] = "";
    } else if (!shouldSkip && formulaText) {
      const value = resolveDefaultFormulaValue({
        formulaText,
        targetFieldType: field.type,
        model,
        dialogFields: [],
        schemaFields: fields,
        excludeFieldId: field.id
      });
      if (value !== void 0) {
        model[field.id] = value;
      }
    }
  }
  applyDefaultFormulasToSubformRows(fields, model, options);
}

// src/features/formula-editor/runtime/formula-evaluator.ts
var ALLOWED_FUNCS = /* @__PURE__ */ new Set(["LEN", "CONCAT", "ROUND", "IF"]);
var COMPARE_OPS = /* @__PURE__ */ new Set([">", "<", ">=", "<=", "==", "!="]);
function isEmptyModelValue(v) {
  if (v === null || v === void 0) return true;
  if (typeof v === "string") return v.trim() === "";
  return false;
}
function fieldValueToLiteral(value) {
  if (isEmptyModelValue(value)) return null;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);
  if (typeof value === "boolean") return value ? "true" : "false";
  return JSON.stringify(String(value));
}
function buildLabelToModelKeyMap(fields, opts) {
  const m = /* @__PURE__ */ new Map();
  for (const f of fields) {
    if (!(opts == null ? void 0 : opts.excludeKey) || f.key !== opts.excludeKey) {
      const label = String(f.label || "").trim();
      if (label && !m.has(label)) {
        m.set(label, f.key);
      }
    }
  }
  return m;
}
function substituteFieldRefs(raw, model, labelToModelKey) {
  let expr = "";
  let i = 0;
  while (i < raw.length) {
    const open = raw.indexOf("{", i);
    if (open < 0) {
      expr += raw.slice(i);
      break;
    }
    expr += raw.slice(i, open);
    const close = raw.indexOf("}", open + 1);
    if (close < 0) return { ok: false, error: "UNBALANCED_BRACE" };
    const inner = raw.slice(open + 1, close).trim();
    const key = labelToModelKey.get(inner);
    if (!key) return { ok: false, error: `UNKNOWN_FIELD:${inner}` };
    const literal = fieldValueToLiteral(model[key]);
    if (literal === null) return { ok: false, nullResult: true };
    expr += literal;
    i = close + 1;
  }
  const compact = expr.trim();
  if (!compact) return { ok: false, error: "EMPTY_EXPR" };
  if (compact.includes("{") || compact.includes("}")) {
    return { ok: false, error: "RESIDUAL_BRACE" };
  }
  return { ok: true, expr: compact };
}
function tokenizeExpression(expr) {
  const tokens = [];
  let i = 0;
  while (i < expr.length) {
    const ch = expr[i];
    if (/\s/.test(ch)) {
      i += 1;
      continue;
    }
    if (ch === "(") {
      tokens.push({ type: "lparen" });
      i += 1;
      continue;
    }
    if (ch === ")") {
      tokens.push({ type: "rparen" });
      i += 1;
      continue;
    }
    if (ch === ",") {
      tokens.push({ type: "comma" });
      i += 1;
      continue;
    }
    if (ch === '"') {
      i += 1;
      let value = "";
      while (i < expr.length) {
        const cur = expr[i];
        if (cur === "\\" && i + 1 < expr.length) {
          value += expr[i + 1];
          i += 2;
          continue;
        }
        if (cur === '"') {
          i += 1;
          break;
        }
        value += cur;
        i += 1;
      }
      tokens.push({ type: "string", value });
      continue;
    }
    const two = expr.slice(i, i + 2);
    if (COMPARE_OPS.has(two)) {
      tokens.push({ type: "op", value: two });
      i += 2;
      continue;
    }
    if ("+-*/><".includes(ch)) {
      tokens.push({ type: "op", value: ch });
      i += 1;
      continue;
    }
    if (/[0-9.]/.test(ch)) {
      let j = i;
      while (j < expr.length && /[0-9.]/.test(expr[j])) j += 1;
      const num = Number(expr.slice(i, j));
      if (!Number.isFinite(num)) throw new Error("INVALID_NUMBER");
      tokens.push({ type: "number", value: num });
      i = j;
      continue;
    }
    if (/[A-Za-z_]/.test(ch)) {
      let j = i;
      while (j < expr.length && /[A-Za-z0-9_]/.test(expr[j])) j += 1;
      const name = expr.slice(i, j);
      if (!ALLOWED_FUNCS.has(name)) throw new Error(`UNKNOWN_IDENT:${name}`);
      tokens.push({ type: "ident", name });
      i = j;
      continue;
    }
    throw new Error(`UNEXPECTED_CHAR:${ch}`);
  }
  return tokens;
}
function asNumber(value) {
  if (typeof value === "number") {
    if (!Number.isFinite(value)) throw new Error("NOT_A_NUMBER");
    return value;
  }
  if (typeof value === "boolean") return value ? 1 : 0;
  const n = Number(value);
  if (!Number.isFinite(n)) throw new Error("NOT_A_NUMBER");
  return n;
}
function asBoolean(value) {
  if (typeof value === "boolean") return value;
  if (typeof value === "number") return value !== 0 && Number.isFinite(value);
  return String(value).length > 0;
}
function compareValues(op, left, right) {
  const bothNumbers = (typeof left === "number" || typeof left === "string" && left.trim() !== "") && (typeof right === "number" || typeof right === "string" && right.trim() !== "");
  if (bothNumbers) {
    const ln = asNumber(left);
    const rn = asNumber(right);
    switch (op) {
      case ">":
        return ln > rn;
      case "<":
        return ln < rn;
      case ">=":
        return ln >= rn;
      case "<=":
        return ln <= rn;
      case "==":
        return ln === rn;
      case "!=":
        return ln !== rn;
      default:
        throw new Error("INVALID_COMPARE_OP");
    }
  }
  const ls = String(left);
  const rs = String(right);
  switch (op) {
    case "==":
      return ls === rs;
    case "!=":
      return ls !== rs;
    default:
      throw new Error("INVALID_COMPARE_TYPE");
  }
}
function roundValue(value, digits) {
  const d = Math.max(0, Math.min(20, Math.trunc(asNumber(digits))));
  const factor = 10 ** d;
  return Math.round(value * factor) / factor;
}
function callFormulaFunction(name, args) {
  switch (name) {
    case "LEN":
      if (args.length !== 1) throw new Error("LEN_ARG_COUNT");
      return String(args[0]).length;
    case "CONCAT":
      return args.map((item) => String(item)).join("");
    case "ROUND":
      if (args.length !== 2) throw new Error("ROUND_ARG_COUNT");
      return roundValue(asNumber(args[0]), asNumber(args[1]));
    case "IF":
      if (args.length !== 3) throw new Error("IF_ARG_COUNT");
      return asBoolean(args[0]) ? args[1] : args[2];
    default:
      throw new Error(`UNKNOWN_FUNC:${name}`);
  }
}
var FormulaExprParser = class {
  constructor(tokens) {
    this.tokens = tokens;
    __publicField(this, "pos", 0);
  }
  parseExpression() {
    const value = this.parseComparison();
    if (this.peek()) throw new Error("TRAILING_TOKENS");
    return value;
  }
  peek() {
    return this.tokens[this.pos];
  }
  consume() {
    const token = this.tokens[this.pos];
    if (!token) throw new Error("UNEXPECTED_EOF");
    this.pos += 1;
    return token;
  }
  parseComparison() {
    let left = this.parseAdditive();
    while (true) {
      const token = this.peek();
      if ((token == null ? void 0 : token.type) === "op" && COMPARE_OPS.has(token.value)) {
        this.consume();
        const right = this.parseAdditive();
        left = compareValues(token.value, left, right);
      } else {
        break;
      }
    }
    return left;
  }
  parseAdditive() {
    let left = this.parseMultiplicative();
    while (true) {
      const token = this.peek();
      if ((token == null ? void 0 : token.type) === "op" && (token.value === "+" || token.value === "-")) {
        this.consume();
        const right = this.parseMultiplicative();
        const ln = asNumber(left);
        const rn = asNumber(right);
        left = token.value === "+" ? ln + rn : ln - rn;
      } else {
        break;
      }
    }
    return left;
  }
  parseMultiplicative() {
    let left = this.parseUnary();
    while (true) {
      const token = this.peek();
      if ((token == null ? void 0 : token.type) === "op" && (token.value === "*" || token.value === "/")) {
        this.consume();
        const right = this.parseUnary();
        const ln = asNumber(left);
        const rn = asNumber(right);
        left = token.value === "*" ? ln * rn : ln / rn;
      } else {
        break;
      }
    }
    return left;
  }
  parseUnary() {
    const token = this.peek();
    if ((token == null ? void 0 : token.type) === "op" && (token.value === "+" || token.value === "-")) {
      this.consume();
      const value = asNumber(this.parseUnary());
      return token.value === "-" ? -value : value;
    }
    return this.parsePrimary();
  }
  parsePrimary() {
    var _a, _b, _c;
    const token = this.peek();
    if (!token) throw new Error("UNEXPECTED_EOF");
    if (token.type === "number") {
      this.consume();
      return token.value;
    }
    if (token.type === "string") {
      this.consume();
      return token.value;
    }
    if (token.type === "ident") {
      const name = token.name;
      this.consume();
      if (((_a = this.peek()) == null ? void 0 : _a.type) !== "lparen") throw new Error("EXPECTED_CALL");
      this.consume();
      const args = this.parseArgumentList();
      if (((_b = this.peek()) == null ? void 0 : _b.type) !== "rparen") throw new Error("UNBALANCED_PAREN");
      this.consume();
      return callFormulaFunction(name, args);
    }
    if (token.type === "lparen") {
      this.consume();
      const value = this.parseComparison();
      if (((_c = this.peek()) == null ? void 0 : _c.type) !== "rparen") throw new Error("UNBALANCED_PAREN");
      this.consume();
      return value;
    }
    throw new Error("UNEXPECTED_TOKEN");
  }
  parseArgumentList() {
    var _a, _b;
    const args = [];
    if (((_a = this.peek()) == null ? void 0 : _a.type) === "rparen") return args;
    args.push(this.parseComparison());
    while (((_b = this.peek()) == null ? void 0 : _b.type) === "comma") {
      this.consume();
      args.push(this.parseComparison());
    }
    return args;
  }
};
function normalizeFormulaResult(value) {
  if (typeof value === "boolean") return value ? 1 : 0;
  if (typeof value === "number") {
    return Number.isFinite(value) ? value : null;
  }
  return String(value);
}
function evaluateSubstitutedExpression(expr) {
  try {
    const tokens = tokenizeExpression(expr);
    const parser = new FormulaExprParser(tokens);
    const raw = parser.parseExpression();
    const value = normalizeFormulaResult(raw);
    if (value === null) return { ok: false, value: null, error: "NON_FINITE_RESULT" };
    return { ok: true, value };
  } catch (error) {
    const message = error instanceof Error ? error.message : "EVAL_ERROR";
    return { ok: false, value: null, error: message };
  }
}
function evaluateFormula2(formulaText, model, labelToModelKey) {
  const raw = String(formulaText != null ? formulaText : "").trim();
  if (!raw) return { ok: false, value: null, error: "EMPTY_FORMULA" };
  const deps = parseFormulaDependencyLabels(raw);
  for (const label of deps) {
    const key = labelToModelKey.get(label.trim());
    if (!key) {
      return { ok: false, value: null, error: `UNKNOWN_FIELD:${label}` };
    }
    if (isEmptyModelValue(model[key])) {
      return { ok: true, value: null };
    }
  }
  const substituted = substituteFieldRefs(raw, model, labelToModelKey);
  if (!substituted.ok) {
    if ("nullResult" in substituted && substituted.nullResult) {
      return { ok: true, value: null };
    }
    return { ok: false, value: null, error: substituted.error };
  }
  return evaluateSubstitutedExpression(substituted.expr);
}

// src/features/formula-editor/runtime/formula-field.ts
function isFormulaField(specialSettings) {
  const raw = specialSettings == null ? void 0 : specialSettings.formulaText;
  const t = typeof raw === "string" ? raw.trim() : "";
  return t.length > 0;
}

// src/features/formula-editor/runtime/apply-formulas-model.ts
var MAX_PASSES = 8;
function sameModelCell(a, b) {
  if (Object.is(a, b)) return true;
  if ((a === "" || a === null || a === void 0) && (b === "" || b === null || b === void 0)) {
    return true;
  }
  if (typeof a === "number" && typeof b === "number" && Number.isFinite(a) && Number.isFinite(b)) {
    return a === b;
  }
  if (typeof a === "string" && typeof b === "string") {
    return a === b;
  }
  return false;
}
function normalizeComputedValue(field, value, numberEmptyValue) {
  if (value === null) {
    return String(field.type || "") === "number" ? numberEmptyValue : "";
  }
  if (String(field.type || "") === "number") {
    if (typeof value === "number") return value;
    const n = Number(value);
    return Number.isFinite(n) ? n : numberEmptyValue;
  }
  return typeof value === "string" ? value : String(value);
}
function collectFormulaRoundPatches(fields, working, options) {
  var _a, _b;
  const round = {};
  const { numberEmptyValue, blocked } = options;
  for (const field of fields.filter((item) => !blocked.has(item.key))) {
    const formulaText = isFormulaField(field.specialSettings) ? String((_b = (_a = field.specialSettings) == null ? void 0 : _a.formulaText) != null ? _b : "").trim() : "";
    if (formulaText) {
      const labelMap = buildLabelToModelKeyMap(fields, { excludeKey: field.key });
      const res = evaluateFormula2(formulaText, working, labelMap);
      if (res.ok) {
        const nextVal = normalizeComputedValue(field, res.value, numberEmptyValue);
        const cur = working[field.key];
        if (!sameModelCell(cur, nextVal)) {
          round[field.key] = nextVal;
        }
      } else {
        console.warn("[formula-runtime]", field.key, res.error || "EVAL_FAILED");
      }
    }
  }
  return round;
}
function computeFormulaUpdatesForFlatModel(model, fields, options) {
  var _a, _b, _c;
  const graph = /* @__PURE__ */ new Map();
  const labels = buildLabelToModelKeyMap(fields);
  for (const field of fields) {
    const text = isFormulaField(field.specialSettings) ? String((_b = (_a = field.specialSettings) == null ? void 0 : _a.formulaText) != null ? _b : "") : "";
    graph.set(
      field.key,
      parseFormulaDependencyLabels(text).flatMap((label) => {
        const key = labels.get(label);
        return key ? [key] : [];
      })
    );
  }
  const { blocked } = orderFieldDependencies(graph);
  const numberEmptyValue = (_c = options == null ? void 0 : options.numberEmptyValue) != null ? _c : "";
  const working = { ...model };
  const finalPatch = {};
  let stopPasses = false;
  for (let pass = 0; pass < MAX_PASSES && !stopPasses; pass += 1) {
    const round = collectFormulaRoundPatches(fields, working, { numberEmptyValue, blocked });
    if (!Object.keys(round).length) {
      stopPasses = true;
    } else {
      Object.assign(working, round);
      Object.assign(finalPatch, round);
    }
  }
  return finalPatch;
}
export {
  applyDefaultFormulasToRuntimeModel,
  applyDefaultFormulasToSubformRows,
  applyStaticDefaultToRecord,
  computeFormulaUpdatesForFlatModel,
  formulaSyntaxError,
  hasConfiguredFieldDefault,
  listDefaultFormulaInputIssues,
  orderFieldDependencies,
  readDefaultFormulaText,
  readDefaultMode,
  resolveDefaultFormulaValue,
  scanFormulaReferences
};
