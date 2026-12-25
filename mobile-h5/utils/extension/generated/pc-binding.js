/**
 * 自动生成，不要手改。来源：电脑端 views/ai-tools/shared/binding.ts；生成方法见 cli/gen-pc-extension.mjs。
 */
/* eslint-disable */
const jdyHasOwn = (target, key) => Object.prototype.hasOwnProperty.call(target, key)
var __create = Object.create;
var __defProp = Object.defineProperty;
var __getOwnPropDesc = Object.getOwnPropertyDescriptor;
var __getOwnPropNames = Object.getOwnPropertyNames;
var __getProtoOf = Object.getPrototypeOf;
var __hasOwnProp = Object.prototype.hasOwnProperty;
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

// node_modules/.pnpm/dayjs@1.11.18/node_modules/dayjs/dayjs.min.js
var require_dayjs_min = __commonJS({
  "node_modules/.pnpm/dayjs@1.11.18/node_modules/dayjs/dayjs.min.js"(exports, module) {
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
function normalizeRadioOption(option, index) {
  var _a, _b;
  const o = option;
  const labelRaw = String((_a = o.label) != null ? _a : "").trim();
  const label = labelRaw || `选项${index + 1}`;
  const valueRaw = String((_b = o.value) != null ? _b : "").trim();
  const value = valueRaw || label;
  return { label, value };
}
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

// src/views/form-designer/modules/runtime/utils/options.ts
function getRuntimeOptions(field) {
  var _a;
  const raw = (_a = field.specialSettings) == null ? void 0 : _a.options;
  if (!Array.isArray(raw) || !raw.length) return [];
  return raw.map((item, index) => normalizeRadioOption(item, index));
}

// src/views/form-designer/utils/default-value-utils.ts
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

// src/views/form-designer/utils/subform-row-identity.ts
import { toRaw } from "vue";
var newRows = /* @__PURE__ */ new WeakSet();
function markNewSubformRow(row) {
  newRows.add(toRaw(row));
  return row;
}

// src/views/form-designer/modules/runtime/utils/subform.ts
function resolveSubformCellDefaultValue(type) {
  if (type === "date_range") return [];
  if (type === "checkbox" || type === "multi_select") return [];
  if (type === "number") return "";
  if (type === "attachment" || type === "image_upload") return [];
  if (type === "select_data") return null;
  return "";
}
function initSubformCellDefault(field, target) {
  target[field.id] = resolveSubformCellDefaultValue(field.type);
}
function createSubformRow(children) {
  const row = {};
  for (const child of children) {
    initSubformCellDefault(child, row);
    applyStaticDefaultToRecord(child, row);
  }
  return markNewSubformRow(row);
}

// src/views/ai-tools/shared/binding.ts
import { fetchMemberPickerData } from "@/utils/extension/directory.js";
var AI_BINDINGS_KEY = "aiBindings";
var TRIGGERS = ["button", "auto_on_upload", "on_blur", "before_submit"];
var CONFIRMS = ["preview", "direct", "notify"];
function createAiBindingId() {
  return `aib_${Date.now().toString(36)}${Math.random().toString(36).slice(2, 7)}`;
}
function readAiBindings(field) {
  var _a;
  const raw = (_a = field == null ? void 0 : field.specialSettings) == null ? void 0 : _a[AI_BINDINGS_KEY];
  if (!Array.isArray(raw)) return [];
  const out = [];
  for (const item of raw) {
    if (!item || typeof item !== "object") continue;
    const b = item;
    const toolId = Number(b.toolId);
    if (!Number.isFinite(toolId) || toolId <= 0) continue;
    out.push({
      id: String(b.id || createAiBindingId()),
      toolId,
      toolVersion: typeof b.toolVersion === "number" && b.toolVersion > 0 ? b.toolVersion : null,
      toolName: typeof b.toolName === "string" ? b.toolName : void 0,
      label: typeof b.label === "string" ? b.label : void 0,
      trigger: TRIGGERS.includes(b.trigger) ? b.trigger : "button",
      confirm: CONFIRMS.includes(b.confirm) ? b.confirm : "preview",
      inputs: b.inputs && typeof b.inputs === "object" ? b.inputs : {},
      outputs: Array.isArray(b.outputs) ? b.outputs.filter((o) => o && typeof o.targetFieldId === "string" && typeof o.paramKey === "string") : [],
      extraRules: typeof b.extraRules === "string" && b.extraRules.trim() ? b.extraRules : void 0
    });
  }
  return out;
}
function fieldCanReceiveParam(field, paramType) {
  const t = field.type;
  const textish = ["input_text", "textarea", "rich_text"];
  switch (paramType) {
    case "text":
      return textish.includes(t) || t === "radio" || t === "select";
    case "long_text":
      return textish.includes(t);
    case "number":
      return t === "number" || textish.includes(t);
    case "date":
    case "datetime":
      return t === "date_time" || textish.includes(t);
    case "boolean":
      return textish.includes(t) || (t === "radio" || t === "select") && getRuntimeOptions(field).length === 2;
    case "enum":
      return t === "radio" || t === "select" || textish.includes(t);
    case "multi_enum":
      return t === "checkbox" || t === "multi_select" || textish.includes(t);
    case "member":
      return textish.includes(t) || t === "member_picker" || t === "member_multi";
    case "department":
      return textish.includes(t) || t === "department_picker" || t === "department_multi";
    case "record":
      return textish.includes(t) || t === "select_data";
    case "table":
      return t === "subform";
    default:
      return false;
  }
}
function fieldOutputParamSpec(field, key) {
  const base = { key, label: field.label || field.id, target_field_id: field.id, description: String(field.description || "") };
  switch (field.type) {
    case "input_text":
    case "serial_number":
      return { ...base, type: "text" };
    case "textarea":
    case "rich_text":
      return { ...base, type: "long_text" };
    case "number":
      return { ...base, type: "number" };
    case "date_time":
      return { ...base, type: isDateOnly(field) ? "date" : "datetime" };
    case "radio":
    case "select":
      return { ...base, type: "enum", enum: getRuntimeOptions(field).map((o) => o.label) };
    case "checkbox":
    case "multi_select":
      return { ...base, type: "multi_enum", enum: getRuntimeOptions(field).map((o) => o.label) };
    case "member_picker":
    case "member_multi":
      return { ...base, type: "member" };
    case "department_picker":
    case "department_multi":
      return { ...base, type: "department" };
    case "subform": {
      const item = [];
      (field.children || []).forEach((child, i) => {
        if (child.visible === false) return;
        const spec = fieldOutputParamSpec(child, `c${i + 1}`);
        if (spec && spec.type !== "table") item.push(spec);
      });
      return item.length ? { ...base, type: "table", item } : null;
    }
    default:
      return null;
  }
}
function isDateOnly(field) {
  var _a, _b;
  const fmt = normalizeDateTypeFormat(String((_b = (_a = field.specialSettings) == null ? void 0 : _a.format) != null ? _b : ""));
  return fmt === "YYYY-MM-DD" || fmt === "YYYY-MM";
}
function flattenFields(fields) {
  const out = [];
  const walk = (list) => {
    var _a;
    for (const f of list) {
      out.push(f);
      if ((_a = f.children) == null ? void 0 : _a.length) walk(f.children);
    }
  };
  walk(fields);
  return out;
}
function findField(fields, id) {
  return flattenFields(fields).find((f) => f.id === id);
}
function ownerSubformId(fields, id) {
  var _a, _b;
  for (const f of fields) {
    if (f.type === "subform" && ((_a = f.children) == null ? void 0 : _a.some((c) => c.id === id))) return f.id;
    if (f.type === "tabs" && ((_b = f.children) == null ? void 0 : _b.length)) {
      const inner = ownerSubformId(f.children, id);
      if (inner) return inner;
    }
  }
  return null;
}
function buildDynamicOutputs(binding, definition, fields) {
  var _a, _b;
  const out = [];
  for (const o of binding.outputs) {
    const target = findField(fields, o.targetFieldId);
    if (!target) continue;
    if (definition.dynamic_outputs) {
      const spec = fieldOutputParamSpec(target, o.paramKey);
      if (spec) out.push(spec);
    } else {
      const spec = definition.outputs.find((p) => p.key === o.paramKey);
      if (!spec) continue;
      if (spec.type === "table" && target.type === "subform") {
        const map = (_a = o.columns) != null ? _a : matchTableColumns(spec, target);
        out.push({ ...spec, target_field_id: target.id, item: ((_b = spec.item) != null ? _b : []).map((col) => ({ ...col, target_field_id: map[col.key] || void 0 })) });
      } else {
        out.push({ ...spec, target_field_id: target.id });
      }
    }
  }
  return out;
}
function tableColumnCandidates(col, subform) {
  return (subform.children || []).filter((c) => c.visible !== false && fieldCanReceiveParam(c, col.type));
}
function matchTableColumns(spec, subform) {
  var _a;
  const map = {};
  const used = /* @__PURE__ */ new Set();
  for (const col of (_a = spec.item) != null ? _a : []) {
    const hit = tableColumnCandidates(col, subform).find((c) => !used.has(c.id) && fold(c.label || "") === fold(col.label));
    if (hit) {
      map[col.key] = hit.id;
      used.add(hit.id);
    }
  }
  return map;
}
function promptInputSpecs(binding, definition) {
  return definition.inputs.filter((spec) => {
    var _a;
    return ((_a = binding.inputs[spec.key]) == null ? void 0 : _a.source) === "prompt";
  });
}
function contextValue(key, ctx) {
  var _a;
  const given = (_a = ctx.context) == null ? void 0 : _a[key];
  if (given !== void 0) return given;
  const d = /* @__PURE__ */ new Date();
  const pad = (n) => String(n).padStart(2, "0");
  const date = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  if (key === "today") return date;
  if (key === "now") return `${date} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
  return "";
}
function sourceValue(cfg, spec, ctx) {
  var _a, _b;
  if (!cfg || cfg.source === "self") return ctx.selfValue;
  switch (cfg.source) {
    case "const":
      return (_a = cfg.value) != null ? _a : "";
    case "record":
      return recordSnapshot(ctx.rootModel, flattenFields(ctx.fields));
    case "context":
      return contextValue(cfg.value, ctx);
    case "prompt":
      return (_b = ctx.promptValues) == null ? void 0 : _b[spec.key];
    case "field":
      if (!cfg.fieldId) return void 0;
      return cfg.fieldId in ctx.currentModel ? ctx.currentModel[cfg.fieldId] : ctx.rootModel[cfg.fieldId];
    default:
      return void 0;
  }
}
function collectInputs(binding, definition, ctx) {
  const inputs = {};
  const missing = [];
  const flat = flattenFields(ctx.fields);
  for (const spec of definition.inputs) {
    let value = sourceValue(binding.inputs[spec.key], spec, ctx);
    if (spec.type === "json" && (value === void 0 || value === null || value === "")) {
      value = recordSnapshot(ctx.rootModel, flat);
    }
    if (spec.type === "image" || spec.type === "images" || spec.type === "file") {
      value = uploadedOnly(value);
    }
    if (isEmptyValue(value)) {
      if (spec.required) missing.push(spec.label);
      continue;
    }
    inputs[spec.key] = value;
  }
  return { inputs, missing };
}
function uploadedOnly(value) {
  const isReady = (x) => {
    if (!x) return false;
    if (typeof x === "string") return !x.startsWith("blob:");
    if (typeof x === "object") {
      const item = x;
      if (item.status === "uploading" || item.status === "fail" || item.status === "error") return false;
      const addr = [item.url, item.src, item.path].find((a) => typeof a === "string" && a !== "");
      return addr !== void 0 && !addr.startsWith("blob:");
    }
    return false;
  };
  if (Array.isArray(value)) return value.filter(isReady);
  return isReady(value) ? value : void 0;
}
function recordSnapshot(model, flat) {
  const labels = {};
  const snap = {};
  for (const f of flat) {
    if (!(f.id in model)) continue;
    if (f.type === "divider" || f.type === "tabs" || f.type === "query") continue;
    labels[f.id] = f.label || f.id;
    const v = model[f.id];
    if (f.type === "image_upload" || f.type === "attachment") {
      snap[f.id] = Array.isArray(v) ? v.map((x) => {
        var _a;
        return x && typeof x === "object" ? String((_a = x.name) != null ? _a : "") : String(x);
      }) : v;
    } else if (f.type === "rich_text" && typeof v === "string") {
      snap[f.id] = v.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim();
    } else {
      snap[f.id] = v;
    }
  }
  snap.__labels = labels;
  return snap;
}
function isEmptyValue(v) {
  if (v === void 0 || v === null) return true;
  if (typeof v === "string") return v.trim() === "";
  if (Array.isArray(v)) return v.length === 0;
  if (typeof v === "object") return Object.keys(v).length === 0;
  return false;
}
var directory = { members: [], departments: [], loadedAt: 0 };
var directoryLoading = null;
function needsDirectory(binding, fields) {
  return binding.outputs.some((o) => {
    var _a;
    const t = (_a = findField(fields, o.targetFieldId)) == null ? void 0 : _a.type;
    return t === "member_picker" || t === "member_multi" || t === "department_picker" || t === "department_multi";
  });
}
async function ensureDirectory() {
  if (Date.now() - directory.loadedAt < 5 * 60 * 1e3) return;
  if (!directoryLoading) {
    directoryLoading = fetchMemberPickerData().then((data) => {
      if (!data.members.length && !data.orgTree.length) return;
      directory.members = data.members.map((m) => ({ id: m.id, name: m.name, department: m.department || void 0, jobNo: m.jobNo || void 0 }));
      const deps = [];
      const walk = (nodes) => {
        for (const n of nodes) {
          deps.push({ id: n.id, name: n.name });
          if (Array.isArray(n.children) && n.children.length) walk(n.children);
        }
      };
      walk(data.orgTree);
      directory.departments = deps;
      directory.loadedAt = Date.now();
    }).finally(() => {
      directoryLoading = null;
    });
  }
  await directoryLoading;
}
function convertOutputForField(raw, spec, target) {
  var _a, _b, _c, _d, _e, _f, _g;
  if (raw === null || raw === void 0 || typeof raw === "string" && raw.trim() === "" || Array.isArray(raw) && raw.length === 0) {
    return { value: null, display: "—" };
  }
  const t = target.type;
  const textish = t === "input_text" || t === "textarea" || t === "rich_text";
  switch (spec.type) {
    case "table": {
      if (t !== "subform" || !Array.isArray(raw)) return { value: null, display: `${Array.isArray(raw) ? raw.length : 0} 行`, blocked: "只能写入明细表" };
      const children = (target.children || []).filter((c) => c.visible !== false);
      const mapped = (spec.item || []).map((col) => ({ col, child: children.find((c) => c.id === col.target_field_id) })).filter((m) => Boolean(m.child)).sort((a, b) => children.indexOf(a.child) - children.indexOf(b.child));
      const detail = { columns: mapped.map((m) => ({ key: m.col.key, label: m.child.label || m.col.label })), rows: [] };
      const rows = [];
      raw.forEach((r, index) => {
        if (!r || typeof r !== "object") return;
        const row = createSubformRow(children);
        const cells = [];
        for (const { col, child } of mapped) {
          const conv = convertCell(r[col.key], col, child);
          if (conv.value !== null && conv.value !== void 0) row[child.id] = conv.value;
          cells.push({ text: conv.display, blocked: conv.blocked });
        }
        rows.push(row);
        detail.rows.push({ index, cells });
      });
      return { value: rows, display: `${rows.length} 行`, table: detail };
    }
    case "number": {
      const n = typeof raw === "number" ? raw : Number(String(raw).replace(/[,，\s]/g, ""));
      if (!Number.isFinite(n)) return { value: null, display: String(raw), blocked: "不是数字" };
      if (t === "number") {
        const percent = ((_a = target.specialSettings) == null ? void 0 : _a.numberFormat) === "percent";
        return { value: percent ? n / 100 : n, display: String(raw) };
      }
      return textish ? { value: String(n), display: String(n) } : { value: null, display: String(n), blocked: "目标字段不能存数字" };
    }
    case "date":
    case "datetime": {
      const s = String(raw);
      if (t === "date_time") {
        const fmt = normalizeDateTypeFormat(String((_c = (_b = target.specialSettings) == null ? void 0 : _b.format) != null ? _c : ""));
        return { value: formatDateFor(s, fmt), display: s };
      }
      return textish ? { value: s, display: s } : { value: null, display: s, blocked: "目标字段不能存日期" };
    }
    case "boolean": {
      const yes = raw === true || raw === "true" || raw === 1;
      const text = yes ? "是" : "否";
      if (t === "radio" || t === "select") {
        const opts = getRuntimeOptions(target);
        const hit = opts.find((o) => (yes ? /^(是|有|合格|对|true|yes)$/i : /^(否|无|不合格|错|false|no)$/i).test(o.label));
        return hit ? { value: hit.value, display: hit.label } : { value: null, display: text, blocked: "选项里没有对应的是 / 否" };
      }
      return textish ? { value: text, display: text } : { value: null, display: text, blocked: "目标字段类型不匹配" };
    }
    case "enum": {
      const s = Array.isArray(raw) ? String((_d = raw[0]) != null ? _d : "") : String(raw);
      if (t === "radio" || t === "select") {
        const opts = getRuntimeOptions(target);
        const hit = (_e = opts.find((o) => o.label === s || o.value === s)) != null ? _e : opts.find((o) => fold(o.label) === fold(s));
        return hit ? { value: hit.value, display: hit.label } : { value: null, display: s, blocked: "不在选项内" };
      }
      return textish ? { value: s, display: s } : { value: null, display: s, blocked: "目标字段类型不匹配" };
    }
    case "multi_enum": {
      const list = Array.isArray(raw) ? raw.map(String) : String(raw).split(/[,，、;；\n]+/).filter(Boolean);
      if (t === "checkbox" || t === "multi_select") {
        const opts = getRuntimeOptions(target);
        const values = list.map((s) => {
          var _a2, _b2;
          return (_b2 = (_a2 = opts.find((o) => o.label === s || o.value === s)) != null ? _a2 : opts.find((o) => fold(o.label) === fold(s))) == null ? void 0 : _b2.value;
        }).filter((v) => Boolean(v));
        return values.length ? { value: values, display: list.join("、") } : { value: null, display: list.join("、"), blocked: "不在选项内" };
      }
      return textish ? { value: list.join("、"), display: list.join("、") } : { value: null, display: list.join("、"), blocked: "目标字段类型不匹配" };
    }
    case "member":
    case "department": {
      const names = namesOf(raw);
      const s = names.join("、");
      if (textish) return { value: s, display: s };
      if (spec.type === "member" && (t === "member_picker" || t === "member_multi")) {
        return matchDirectory(names, {
          multi: t === "member_multi",
          kind: "成员",
          find: (n) => directory.members.filter((m) => m.name === n || m.jobNo && m.jobNo === n)
        });
      }
      if (spec.type === "department" && (t === "department_picker" || t === "department_multi")) {
        return matchDirectory(names, { multi: t === "department_multi", kind: "部门", find: (n) => directory.departments.filter((d) => d.name === n) });
      }
      return { value: null, display: s, blocked: "成员 / 部门请手动选择" };
    }
    case "record": {
      const shaped = asSelectDataValue(raw);
      if (shaped) {
        const title2 = selectDataTitle(shaped);
        if (textish) return { value: title2, display: title2 };
        if (t === "select_data") return { value: shaped, display: title2 };
      }
      const title = typeof raw === "string" ? raw.trim() : namesOf(raw).join("、");
      if (textish) return { value: title, display: title || "—" };
      if (t === "select_data") {
        return { value: null, display: title || "—", blocked: title ? `找不到关联记录「${title}」，请手动选择` : "关联记录请手动选择" };
      }
      return { value: null, display: title || "—", blocked: "目标字段不能存关联记录" };
    }
    default: {
      const s = typeof raw === "string" ? raw : Array.isArray(raw) ? raw.map(String).join("、") : JSON.stringify(raw);
      if (textish) return { value: t === "rich_text" ? s.replace(/\n/g, "<br>") : s, display: s };
      if (t === "radio" || t === "select") {
        const hit = getRuntimeOptions(target).find((o) => o.label === s || o.value === s);
        return hit ? { value: hit.value, display: hit.label } : { value: null, display: s, blocked: "不在选项内" };
      }
      if (t === "number") {
        const n = Number(s.replace(/[^\d.-]/g, ""));
        return Number.isFinite(n) ? { value: n, display: s } : { value: null, display: s, blocked: "不是数字" };
      }
      if (t === "date_time") {
        return { value: formatDateFor(s, normalizeDateTypeFormat(String((_g = (_f = target.specialSettings) == null ? void 0 : _f.format) != null ? _g : ""))), display: s };
      }
      return { value: null, display: s, blocked: "目标字段类型不匹配" };
    }
  }
}
function nameOfItem(x) {
  var _a;
  if (x && typeof x === "object") return String((_a = x.name) != null ? _a : "");
  return String(x != null ? x : "");
}
function asSelectDataValue(raw) {
  var _a, _b, _c, _d, _e, _f;
  if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
  const o = raw;
  const mongo = String((_b = (_a = o.mongoInstanceId) != null ? _a : o.mongo_instance_id) != null ? _b : "").trim();
  const def = Number((_d = (_c = o.definitionId) != null ? _c : o.definition_id) != null ? _d : 0);
  if (!mongo || !Number.isFinite(def) || def <= 0) return null;
  const snap = (_e = o.displaySnapshot) != null ? _e : o.display_snapshot;
  return {
    mongoInstanceId: mongo,
    definitionId: def,
    displaySnapshot: snap && typeof snap === "object" && !Array.isArray(snap) ? snap : {},
    ...typeof o.indexId === "number" || typeof o.index_id === "number" ? { indexId: Number((_f = o.indexId) != null ? _f : o.index_id) } : {}
  };
}
function selectDataTitle(v) {
  const snap = v.displaySnapshot;
  for (const key of Object.keys(snap)) {
    const val = snap[key];
    if (val === null || val === void 0 || val === "") continue;
    if (typeof val === "string" || typeof val === "number") return String(val);
  }
  return v.mongoInstanceId;
}
function namesOf(raw) {
  const list = Array.isArray(raw) ? raw : String(raw).split(/[,，、;；\n]+/);
  return list.map(nameOfItem).map((s) => s.trim()).filter(Boolean);
}
function matchDirectory(names, opts) {
  const { multi, kind, find } = opts;
  const display = names.join("、");
  if (!directory.loadedAt) return { value: null, display, blocked: `通讯录还没加载，${kind}请手动选择` };
  const refs = [];
  const problems = [];
  for (const n of names) {
    const hits = find(n);
    if (hits.length === 1) refs.push(hits[0]);
    else if (hits.length === 0) problems.push(`找不到${kind}「${n}」`);
    else problems.push(`同名${kind}「${n}」有 ${hits.length} 个`);
  }
  if (!refs.length) return { value: null, display, blocked: `${problems.join("；")}，请手动选择` };
  const picked = multi ? refs : refs.slice(0, 1);
  const value = picked.map((r) => ({ id: r.id, name: r.name, ...r.department ? { department: r.department } : {}, ...r.jobNo ? { jobNo: r.jobNo } : {} }));
  const shown = picked.map((r) => r.name).join("、") + (problems.length ? `（${problems.join("；")}）` : "");
  return { value: multi ? value : value[0], display: shown };
}
function formatDateFor(s, fmt) {
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/);
  if (!m) return s;
  const [, y, mo, d, h = "00", mi = "00", se = "00"] = m;
  if (fmt === "YYYY-MM") return `${y}-${mo}`;
  if (fmt === "YYYY-MM-DD") return `${y}-${mo}-${d}`;
  if (fmt === "YYYY-MM-DD HH:mm") return `${y}-${mo}-${d} ${h}:${mi}`;
  return `${y}-${mo}-${d} ${h}:${mi}:${se}`;
}
function fold(s) {
  return s.replace(/[\s\p{P}]/gu, "").toLowerCase();
}
function convertCell(raw, col, child) {
  const s = typeof raw === "string" ? raw.trim() : "";
  if (col.type !== "text" || !s || child.type !== "radio" && child.type !== "select") return convertOutputForField(raw, col, child);
  const hit = matchOption(getRuntimeOptions(child), s);
  if (!hit) return { value: null, display: s, blocked: "不在选项内" };
  return { value: hit.value, display: hit.label === s ? s : `${hit.label}（识别结果：${s}）` };
}
function matchOption(opts, s) {
  const same = (piece) => {
    var _a;
    return (_a = opts.find((o) => o.label === piece || o.value === piece)) != null ? _a : opts.find((o) => fold(o.label) === fold(piece));
  };
  const exact = same(s);
  if (exact) return exact;
  const pieces = s.split(/[,，、;；\n]+/).map((p) => p.trim()).filter(Boolean);
  if (pieces.length > 1) {
    for (const piece of pieces) {
      const hit = same(piece);
      if (hit) return hit;
    }
  }
  const text = fold(s);
  const inside = opts.filter((o) => fold(o.label) !== "" && text.includes(fold(o.label)));
  return inside.length === 1 ? inside[0] : void 0;
}
function filledSubformRows(subform, value) {
  if (!Array.isArray(value)) return [];
  const children = (subform.children || []).filter((c) => c.visible !== false);
  const blank = createSubformRow(children);
  const same = (a, b) => JSON.stringify(a != null ? a : null) === JSON.stringify(b != null ? b : null);
  return value.filter((row) => row && typeof row === "object" && children.some((c) => !same(row[c.id], blank[c.id])));
}
function mergeByMode(existing, incoming, mode) {
  if (mode === "fill_empty" && !isEmptyValue(existing)) return { value: existing, skipped: true };
  if (mode === "append" && !isEmptyValue(existing)) {
    if (Array.isArray(existing) && Array.isArray(incoming)) return { value: [...existing, ...incoming], skipped: false };
    if (typeof existing === "string" && typeof incoming === "string") return { value: `${existing}
${incoming}`, skipped: false };
  }
  return { value: incoming, skipped: false };
}
function displayValue(v) {
  if (v === null || v === void 0 || v === "") return "—";
  if (Array.isArray(v)) {
    if (!v.length) return "—";
    if (v.every((x) => x && typeof x === "object")) return `${v.length} 项`;
    return v.map(String).join("、");
  }
  if (typeof v === "object") return JSON.stringify(v);
  const s = String(v);
  return s.length > 60 ? `${s.slice(0, 57)}…` : s;
}
export {
  buildDynamicOutputs,
  collectInputs,
  convertOutputForField,
  displayValue,
  ensureDirectory,
  filledSubformRows,
  findField,
  isEmptyValue,
  mergeByMode,
  needsDirectory,
  ownerSubformId,
  promptInputSpecs,
  readAiBindings
};
