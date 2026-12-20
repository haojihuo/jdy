import {
  api,
  ApiError,
  clearAuthIdentity,
  isLocalFrontend,
  isMockMode,
  resolveToken,
  setAuthIdentity
} from "./api.js";
import { config } from "./config.js";
import { fieldDisplayName, filterBindableFields, isSubformField, normalizeFieldDisplayPath } from "./field-bindable.js";
import { createHostBridge, installMemoryHost } from "./host-bridge.js?v=20260820-origin-fallback";
import { shouldRetryInitOnLateHostAuth } from "./host-auth-retry.js";
import { state } from "./state.js";
import { createQrInstancePager, QR_INSTANCE_BATCH_SIZE, QR_INSTANCE_PAGE_SIZE } from "./qr-instance-pager.js?v=20261026-filter-cache";

// === 工具函数 ===
const $ = id => document.getElementById(id);
const esc = v => String(v ?? "").replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
const DETAIL_CACHE_LIMIT = 50;

function asListPayload(data) {
  return {
    items: Array.isArray(data?.items) ? data.items : [],
    total: Number(data?.total) || 0
  };
}

const qrInstancePager = createQrInstancePager({
  fetchSummary: async (configId, { signal }) => asListPayload(await api.qrCodeInstances(configId, {
    page: 1,
    pageSize: 1
  }, signal)),
  fetchBatch: async (configId, batch, { signal }) => asListPayload(await api.qrCodeInstances(configId, {
    page: batch,
    pageSize: QR_INSTANCE_BATCH_SIZE
  }, signal)),
  onChange(snapshot) {
    if (String(state.detailConfig?.id) !== String(snapshot.configId)) return;
    state.detailQrCodePage = snapshot.page;
    state.qrInstanceItems = snapshot.pageItems;
    state.qrInstanceTotal = snapshot.totalKnown ? snapshot.total : null;
    state.qrInstanceLoading = snapshot.loading;
    state.qrInstanceError = snapshot.error;
    if ($("qrCodeInstanceMask")?.classList.contains("show")) renderQrCodeInstances();
  }
});

function putDetailCache(id, detail) {
  state.detailCache = state.detailCache || {};
  state.detailCacheOrder = state.detailCacheOrder || [];
  const key = String(id);
  const order = state.detailCacheOrder.filter(k => k !== key);
  order.push(key);
  state.detailCache[key] = detail;
  while (order.length > DETAIL_CACHE_LIMIT) {
    const evict = order.shift();
    delete state.detailCache[evict];
  }
  state.detailCacheOrder = order;
}

const labels = {
  entry: "入口码",
  field: "字段码",
  system_entry: "系统入口",
  create: "表单编辑",
  view: "查看",
  view_list: "查看",
  view_single: "查看",
  jump: "跳转",
  enabled: "启用",
  disabled: "停用",
  abnormal: "异常",
  form_disabled: "表单停用时失效",
  days: "30天",
  permanent: "永久有效",
  date: "指定截止日期"
};

/** 入口码「数据列表」临时关闭；恢复入口：改为 true，并去掉 index 里 list 按钮的 hidden。 */
const ENTRY_VIEW_LIST_VISIBLE = false;
const DEFAULT_ENTRY_VIEW_MODE = ENTRY_VIEW_LIST_VISIBLE ? "list" : "single";

// === Toast ===
let toastTimer;
function toast(message, type = "info") {
  const el = $("toast");
  if (!el) return;
  const kind = ["success", "error", "info"].includes(type) ? type : "info";
  el.textContent = message;
  el.className = `qr-toast show ${kind}`;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => {
    el.classList.remove("show");
  }, kind === "error" ? 2200 : 1800);
}

// === 弹窗控制 ===
function showMask(id, on = true) {
  const el = $(id);
  if (!el) return;
  if (el.contains(document.activeElement)) {
    document.activeElement.blur();
  }
  const wasOpen = el.classList.contains("show");
  if (id === "previewMask" && wasOpen && !on) {
    stopBatchPreviewPolling();
    state.fieldCodeIssueRequest?.abort();
    state.fieldCodeIssueRequest = null;
    state.batchPreviewRequest?.abort();
    state.batchPreviewRequest = null;
  }
  el.classList.toggle("show", on);
  if (on) {
    el.removeAttribute("aria-hidden");
    el.removeAttribute("inert");
  } else {
    el.setAttribute("aria-hidden", "true");
    el.setAttribute("inert", "");
  }
  if (id === "previewMask" && wasOpen && !on) {
    void loadStats();
  }
  if (id === "recordMask" && wasOpen && !on) {
    state.recordSelectAllToken += 1;
    state.recordSelectAllRequest?.abort();
    state.recordRequest?.abort();
  }
  if (id === "confirmMask" && wasOpen && !on) {
    state.actionBusy = false;
  }
  if (id === "editorMask" && wasOpen && !on) {
    editorLoadToken += 1;
    state.pickedSystemName = "";
    state.pickedFormName = "";
  }
  if (id === "configLogMask" && wasOpen && !on) {
    state.configLogLoadToken += 1;
    state.configLogRequest?.abort();
  }
  if (id === "scanLogMask" && wasOpen && !on) {
    state.scanLogRequest?.abort();
  }
  if ((id === "detailMask") && wasOpen && !on) {
    if ($("qrCodeInstanceMask")?.classList.contains("show")) showMask("qrCodeInstanceMask", false);
    qrInstancePager.clearAll();
  }
  if (id === "qrCodeInstanceMask" && wasOpen && !on) {
    qrInstancePager.close();
  }
}

const NO_FORM_HINT_TEXT = "当前系统下没有可用表单，请改用「系统入口」或「跳转」，或返回上一步更换系统。";

// === 下拉选项生成 ===
function option(item) {
  const code = item.code ? ` data-code="${esc(item.code)}"` : "";
  return `<option value="${esc(item.id)}"${code}>${esc(item.name)}</option>`;
}

function fieldName(item) {
  return fieldDisplayName(item) || String(item?.name || item?.label || item?.code || "").trim();
}

function isSubformDisplayField(item) {
  if (isSubformField(item)) return true;
  const path = normalizeFieldDisplayPath(item?.displayPath || item?.display_path || "");
  return path.includes(".");
}

function fieldOption(item, { selected = false, invalid = false, disabled = false } = {}) {
  const name = fieldName(item);
  const selectedAttr = selected ? " selected" : "";
  const disabledAttr = disabled && !selected ? " disabled" : "";
  const dataName = ` data-name="${esc(name)}"`;
  const dataCode = item?.code ? ` data-code="${esc(item.code)}"` : "";
  const dataSubform = ` data-subform="${isSubformDisplayField(item) ? "true" : "false"}"`;
  return `<option value="${esc(item?.id || "")}"${dataName}${dataCode}${dataSubform}${selectedAttr}${disabledAttr}>${invalid ? "[已失效] " : ""}${esc(name)}</option>`;
}

/** 主表字段在前；子表字段按子表名分组靠后，做成二级下拉。 */
function partitionFieldsForSelect(fields = []) {
  const main = [];
  const subByParent = new Map();
  for (const field of fields) {
    if (!isSubformDisplayField(field)) {
      main.push(field);
      continue;
    }
    const name = fieldName(field);
    const parent = String(field.parentName || field.parentFieldName || field.parentLabel || "").trim()
      || (name.includes(".") ? name.split(".")[0].trim() : "子表字段");
    if (!subByParent.has(parent)) subByParent.set(parent, []);
    subByParent.get(parent).push(field);
  }
  return { main, subByParent };
}

function isFieldOptionSelected(field, selectedId = "", selectedCode = "") {
  if (selectedId && String(field?.id) === String(selectedId)) return true;
  if (selectedCode && String(field?.code || "") === String(selectedCode)) return true;
  return false;
}

function buildFieldOptionsHtml(fields = [], { selectedId = "", selectedCode = "", includeEmpty = false, excludeKeys = null } = {}) {
  const used = excludeKeys instanceof Set ? excludeKeys : null;
  const optionOf = field => fieldOption(field, {
    selected: isFieldOptionSelected(field, selectedId, selectedCode),
    disabled: !!(used && isDisplayFieldKeyUsed(field, used))
  });
  const { main, subByParent } = partitionFieldsForSelect(fields);
  const parts = [];
  if (includeEmpty) parts.push('<option value="">请选择字段</option>');
  if (main.length) {
    parts.push(`<optgroup label="主表字段">${main.map(optionOf).join("")}</optgroup>`);
  }
  for (const [parent, list] of subByParent) {
    parts.push(`<optgroup label="${esc(parent)}">${list.map(optionOf).join("")}</optgroup>`);
  }
  // 无分组信息时退回平铺，避免空下拉
  if (!main.length && !subByParent.size && fields.length) {
    parts.push(fields.map(optionOf).join(""));
  }
  return parts.join("");
}

function displayFieldKey(id, code) {
  if (id) return `id:${String(id)}`;
  if (code) return `code:${String(code)}`;
  return "";
}

function isDisplayFieldKeyUsed(field, usedKeys) {
  if (!usedKeys || !field) return false;
  const byId = displayFieldKey(field.id, "");
  const byCode = displayFieldKey("", field.code);
  return (byId && usedKeys.has(byId)) || (byCode && usedKeys.has(byCode));
}

function usedDisplayFieldKeys(exceptRow = null) {
  const keys = new Set();
  document.querySelectorAll("#fieldRows .qr-field-row").forEach(row => {
    if (exceptRow && row === exceptRow) return;
    const sel = row.querySelector(".field-name");
    if (!sel?.value) return;
    keys.add(displayFieldKey(sel.value, ""));
    const code = sel.selectedOptions[0]?.dataset.code || "";
    if (code) keys.add(displayFieldKey("", code));
  });
  return keys;
}

function nextUnusedDisplayField() {
  const used = usedDisplayFieldKeys();
  return bindableFieldsOf($("editorFormSelect").value).find(f => !isDisplayFieldKeyUsed(f, used)) || null;
}

function updateAddFieldBtnState() {
  const btn = $("addFieldBtn");
  if (!btn) return;
  const next = nextUnusedDisplayField();
  const hasBindable = bindableFieldsOf($("editorFormSelect").value).length > 0;
  btn.disabled = !next;
  btn.title = !hasBindable
    ? "暂无可绑定字段"
    : (next ? "添加展示字段" : "可添加字段已全部加入，不能重复添加");
}

function refreshDisplayFieldSelects() {
  const allFields = bindableFieldsOf($("editorFormSelect").value);
  document.querySelectorAll("#fieldRows .qr-field-row").forEach(row => {
    const sel = row.querySelector(".field-name");
    if (!sel) return;
    const selectedId = sel.value || "";
    const selectedCode = sel.selectedOptions[0]?.dataset.code || "";
    const selectedName = sel.selectedOptions[0]?.dataset.name
      || sel.selectedOptions[0]?.textContent?.replace(/^\[已失效\]\s*/, "")
      || "";
    const matchedField = findFieldByStableId(allFields, selectedId);
    let html = buildFieldOptionsHtml(allFields, {
      selectedId: matchedField ? selectedId : "",
      excludeKeys: usedDisplayFieldKeys(row)
    });
    if (selectedId && !matchedField) {
      html = fieldOption({
        id: selectedId,
        code: selectedCode,
        name: selectedName,
        displayPath: selectedName
      }, { selected: true, invalid: true }) + html;
    }
    sel.innerHTML = html;
    if (matchedField && row.querySelector(".field-type")?.value === "字段名称") {
      const latestName = fieldName(matchedField);
      const valueInput = row.querySelector(".field-value");
      if (latestName && valueInput) valueInput.value = latestName;
    }
    sel.dataset.prevValue = sel.value || "";
  });
  updateAddFieldBtnState();
}

function realFormName(form) {
  return String(
    form?.name || form?.definitionTitle || form?.definition_title || form?.title || form?.formName || form?.label || form?.code || ""
  ).trim();
}

function formLabel(form) {
  return realFormName(form);
}

function normalizeForm(item) {
  if (!item || typeof item !== "object") return null;
  const id = String(item.id ?? item.columnId ?? item.column_id ?? "").trim();
  if (!id) return null;
  const name = realFormName(item) || `表单 ${id}`;
  return { ...item, id, name };
}

function setBehaviorFormsRetry(visible) {
  const btn = $("retryBehaviorFormsBtn");
  if (btn) btn.hidden = !visible;
}

function bindableFieldsOf(formId) {
  return filterBindableFields(state.formFieldsCache[formId] || []);
}

function purposeLabel(item) {
  return labels[item?.purpose] || "-";
}

function viewModeLabel(item) {
  if (item?.purpose === "view_single") return "单条数据";
  if (item?.purpose === "view_list") return "数据列表";
  return "";
}

function isConfigExpired(item) {
  if (!item) return false;
  if (item.expired === true) return true;
  // date / days 后端都会落 expiresAt；扫码侧按该时间判定，管理端需一致
  if (!item.expiresAt) return false;
  return String(item.expiresAt).slice(0, 10) < todayLocal();
}

function expiryDisplay(item) {
  const base = labels[item?.expiryPolicy] || "-";
  if (item?.expiresAt && (item.expiryPolicy === "date" || item.expiryPolicy === "days")) {
    return `${base}（至 ${String(item.expiresAt).slice(0, 10)}${isConfigExpired(item) ? "，已过期" : ""}）`;
  }
  return base;
}

function scanResultClass(result) {
  if (result === "成功") return "enabled";
  if (result === "无权限" || result === "需登录") return "warn";
  if (result === "二维码已过期" || result === "表单已停用" || result === "配置已停用") return "muted";
  return "abnormal";
}

function statusTagClass(item) {
  if (item?.status === "enabled" && isConfigExpired(item)) return "muted";
  if (item?.status === "enabled") return "enabled";
  if (item?.status === "abnormal") return "abnormal";
  return "";
}

function statusLabel(item) {
  if (item?.status === "enabled" && isConfigExpired(item)) return "已过期";
  return labels[item?.status] || item?.status || "-";
}

function qrCodeRecordLabel(code) {
  return code?.recordLabel || code?.sourceRecordId || "入口二维码";
}

function qrCodeStatusLabel(code, config) {
  if (code?.status === "invalid") return "异常";
  if (config?.status === "abnormal") return "配置异常";
  if (config?.status === "disabled") return "配置已停用";
  if (isConfigExpired(config)) return "已过期";
  return code?.status === "active" ? "正常" : (code?.status || "-");
}

function qrCodeStatusClass(code, config) {
  if (code?.status === "invalid" || config?.status === "abnormal") return "abnormal";
  if (config?.status === "disabled" || isConfigExpired(config)) return "muted";
  return "enabled";
}

function recordLabel(record) {
  if (!record) return "";
  if (record.name != null && String(record.name).trim()) return String(record.name).trim();
  if (record.recordLabel != null && String(record.recordLabel).trim()) return String(record.recordLabel).trim();
  const key = Object.keys(record).find(k => !["id", "_canView", "name", "recordLabel"].includes(k)
    && record[k] != null && String(record[k]).trim() !== "");
  return key ? String(record[key]) : (record.id != null ? String(record.id) : "");
}

function normalizeRecord(record) {
  return { ...record, id: String(record.id), name: recordLabel(record) || String(record.id) };
}

function isAssocCell(value) {
  return value && typeof value === "object" && !Array.isArray(value) && value.__type === "assoc";
}

/** 业务数据单元格可读文本（搜索/纯文本用）；选择数据结构化对象取 title。 */
function formatRecordCell(value) {
  if (value == null || value === "") return "";
  if (typeof value === "object") {
    if (isAssocCell(value)) return String(value.title || "关联数据");
    if (Array.isArray(value)) {
      const parts = value.map(formatRecordCell).filter(Boolean);
      return parts.length ? parts.join("、") : "关联数据";
    }
    const preferredKeys = [
      "displaySnapshot", "display_snapshot", "displaySnippet", "display_snippet",
      "showValue", "show_value", "dataLabel", "data_label", "summary",
      "path", "name", "label", "title", "text", "displayName", "display_name", "fullPath", "value"
    ];
    for (const key of preferredKeys) {
      if (value[key] != null && String(value[key]).trim()) return formatRecordCell(value[key]);
    }
    const snapshotText = joinSnapshotMapValues(value);
    if (snapshotText) return snapshotText;
    const scanned = [];
    for (const [key, raw] of Object.entries(value)) {
      if (!raw || /^(mongoInstanceId|mongo_instance_id|indexId|index_id|definitionId|definition_id|instanceId|id|__type|entries)$/i.test(key)) {
        continue;
      }
      if (!/(display|snapshot|title|label|name|show|summary|text|path)/i.test(key)) continue;
      const text = formatRecordCell(raw);
      if (text && !looksLikeInternalId(text)) scanned.push(text);
    }
    if (scanned.length) return scanned.join("、");
    const indexId = value.indexId ?? value.index_id ?? value.recordIndex;
    if (indexId != null && String(indexId).trim()) return `关联数据 #${String(indexId).trim()}`;
    return "关联数据";
  }
  const text = String(value);
  if (/^\{[a-zA-Z_][\w]*=/.test(text) && /(mongoInstanceId|indexId|definitionId)=/.test(text)) {
    const named = text.match(/(?:^|\{\s*|,\s*)(?:displaySnapshot|display_snapshot|name|label|title|path|displayName|showValue)=([^,}]+)/);
    if (named) return named[1].trim();
    const indexId = text.match(/(?:^|\{\s*|,\s*)(?:indexId|index_id)=([^,}]+)/);
    if (indexId) return `关联数据 #${indexId[1].trim()}`;
    return "关联数据";
  }
  return text;
}

/** 表格单元格 HTML：选择数据做成可点标签，详情进弹窗。 */
function renderRecordCellHtml(value, recordId, fieldKey) {
  if (Array.isArray(value) && value.some(isAssocCell)) {
    return value.map((item, idx) => {
      if (isAssocCell(item)) return renderAssocTagHtml(item, recordId, fieldKey, idx);
      const text = formatRecordCell(item);
      return text ? esc(text) : "";
    }).filter(Boolean).join(" ");
  }
  if (isAssocCell(value)) return renderAssocTagHtml(value, recordId, fieldKey, 0);
  return esc(formatRecordCell(value));
}

function renderAssocTagHtml(assoc, recordId, fieldKey, index) {
  const entries = Array.isArray(assoc?.entries) ? assoc.entries : [];
  const title = String(entries[0]?.value || assoc?.title || "关联数据");
  const short = title.length > 14 ? `${title.slice(0, 14)}…` : title;
  return `<button type="button" class="qr-assoc-tag" data-assoc-record="${esc(String(recordId))}" data-assoc-field="${esc(String(fieldKey))}" data-assoc-index="${esc(String(index))}" title="${esc(String(assoc?.title || title))}"><span class="qr-assoc-icon" aria-hidden="true"></span><span class="qr-assoc-text">${esc(short)}</span></button>`;
}

function findRecordById(recordId) {
  const id = String(recordId);
  return state.recordItems.find(x => String(x.id) === id)
    || state.recordAllItems?.find(x => String(x.id) === id)
    || state.selectedRecords.find(x => String(x.id) === id)
    || null;
}

function openAssocPopup(recordId, fieldKey, index = 0) {
  const record = findRecordById(recordId);
  if (!record) return;
  let value = record[fieldKey];
  if (Array.isArray(value)) value = value[Number(index) || 0];
  if (!isAssocCell(value)) return;
  const entries = Array.isArray(value.entries) ? value.entries : [];
  const popupTitle = entries[0]?.label || formatRecordCell(value) || "关联数据";
  const titleEl = $("assocPopupTitle");
  const bodyEl = $("assocPopupBody");
  if (titleEl) titleEl.textContent = popupTitle;
  if (bodyEl) {
    bodyEl.innerHTML = entries.length
      ? entries.map(row => `<div class="qr-assoc-row"><span class="qr-assoc-label">${esc(row.label || "")}</span><span class="qr-assoc-value">${esc(row.value || "")}</span></div>`).join("")
      : `<div class="qr-assoc-row"><span class="qr-assoc-label">名称</span><span class="qr-assoc-value">${esc(formatRecordCell(value))}</span></div>`;
  }
  showMask("assocMask", true);
}

/** displaySnapshot 常见形态：{ "产品属性": "产品属性-样例3", "产品类型": "产品类型-样例3" } */
function joinSnapshotMapValues(map) {
  if (!map || typeof map !== "object" || Array.isArray(map)) return "";
  const idKeys = ["mongoInstanceId", "mongo_instance_id", "indexId", "index_id", "definitionId", "definition_id", "instanceId", "id"];
  if (idKeys.some(key => map[key] != null)) return "";
  const parts = [];
  for (const raw of Object.values(map)) {
    if (raw == null) continue;
    if (typeof raw === "object") {
      const nested = formatRecordCell(raw);
      if (nested && !looksLikeInternalId(nested)) parts.push(nested);
      continue;
    }
    const text = String(raw).trim();
    if (text && !looksLikeInternalId(text)) parts.push(text);
  }
  return parts.join("、");
}

function looksLikeInternalId(text) {
  const value = String(text || "").trim();
  if (!value) return true;
  if (/^\d{1,18}$/.test(value)) return true;
  return /^[a-f0-9]{16,}$/i.test(value);
}

function getQrImageSrc(el) {
  const canvas = el?.querySelector?.("canvas");
  if (canvas) return canvas.toDataURL("image/png");
  const img = el?.querySelector?.("img");
  return img?.src || "";
}

// 列表筛选用已配置系统（本地库，快）；Cube 全量系统只在打开选择器时再拉。
async function loadConfiguredSystemFilter() {
  const configuredSystems = asListPayload(await api.configuredSystems());
  const select = $("systemFilter");
  const seen = new Set();
  const items = configuredSystems.items.filter(item => {
    const id = String(item?.id ?? "");
    if (!id || seen.has(id)) return false;
    seen.add(id);
    return true;
  });
  if (select) {
    select.innerHTML = '<option value="">全部系统</option>' + items.map(option).join("");
  }
  return items;
}

async function loadSystems() {
  if (state.systemsInflight) return state.systemsInflight;
  const run = (async () => {
    const allSystems = asListPayload(await api.systems());
    state.systems = allSystems.items;
    return state.systems;
  })().finally(() => {
    state.systemsInflight = null;
  });
  state.systemsInflight = run;
  return run;
}

// === 加载表单列表 ===
async function loadForms(systemId, target) {
  const select = $(target);
  if (!select) return [];
  select.disabled = !systemId;
  select.innerHTML = '<option value="">请选择表单</option>';
  if (!systemId) return [];
  const r = asListPayload(await api.configuredForms(systemId));
  select.innerHTML += r.items.map(option).join("");
  return r.items;
}

function setSourceFieldRetry(visible) {
  const btn = $("retrySourceFieldBtn");
  if (btn) btn.hidden = !visible;
}

function pickerActiveLabel(listId) {
  return document.querySelector(`#${listId} .qr-picker-item.active`)?.textContent?.replace(/（已停用）\s*$/, "").trim() || "";
}

// === 加载表单字段（用于字段码来源和展示字段） ===
/** 入口码选表单不需要字段列表；仅字段码场景才拉字段。 */
function needsFormFields() {
  return $("generationMode")?.value === "field";
}

async function loadFields(formId, systemId, { force = false, silent = false, definitionId } = {}) {
  if (!formId || !$("sourceField")) return;
  const sid = systemId || $("editorSystem")?.value;
  const defId = definitionId
    || selectedForm()?.definitionId
    || state.formsBySystem?.[sid]?.find(x => String(x.id) === String(formId))?.definitionId
    || "";
  const cacheKey = sid ? `${sid}:${formId}:${defId || ""}` : `${formId}:${defId || ""}`;
  state.fieldsInflight ||= {};
  if (!force && state.fieldsInflight[cacheKey]) return state.fieldsInflight[cacheKey];
  const run = (async () => {
    let items = (!force && state.formFieldsCache[formId]) || null;
    if (!items) {
      $("sourceField").disabled = true;
      setSourceFieldRetry(false);
      $("sourceField").innerHTML = '<option value="">正在加载字段…</option>';
      try {
        const r = await api.fields(formId, sid, defId);
        items = Array.isArray(r?.items) ? r.items : [];
        state.formFieldsCache[formId] = items;
        if (sid) state.recordFieldsCache[`${sid}:${formId}`] = items;
      } catch (e) {
        if (force) {
          delete state.formFieldsCache[formId];
          if (sid) delete state.recordFieldsCache[`${sid}:${formId}`];
        }
        $("sourceField").disabled = false;
        setSourceFieldRetry(true);
        $("sourceField").innerHTML = '<option value="">字段加载失败，请重试</option>';
        if (!silent) toast(e.message || "加载字段失败，请稍后重试", "error");
        state.fields = [];
        return;
      }
    }
    $("sourceField").disabled = false;
    setSourceFieldRetry(false);
    state.fields = filterBindableFields(items);
    $("sourceField").innerHTML = state.fields.length
      ? buildFieldOptionsHtml(state.fields, { includeEmpty: true })
      : '<option value="">该表单暂无可用字段</option>';
  })().finally(() => {
    delete state.fieldsInflight[cacheKey];
  });
  state.fieldsInflight[cacheKey] = run;
  return run;
}

// === 系统/表单级联选择 ===
function selectedSystem() {
  return state.systems.find(x => x.id === $("editorSystem").value) || null;
}

function selectedForm() {
  const formId = $("editorFormSelect").value;
  const forms = state.formsBySystem?.[$("editorSystem").value] || [];
  return forms.find(x => x.id === formId) || null;
}

function updateSystemFormDisplay() {
  const isField = $("generationMode").value === "field";
  const systemId = $("editorSystem")?.value;
  const formId = $("editorFormSelect")?.value;
  const sysName = systemId ? (selectedSystem()?.name || state.pickedSystemName || "") : "";
  const formName = formId ? (selectedForm()?.name || state.pickedFormName || "") : "";
  if (isField) {
    $("systemFormDisplay").textContent = sysName && formName ? `${sysName} / ${formName}` : "请选择系统与表单";
  } else {
    $("systemFormDisplay").textContent = sysName || "请选择系统";
  }
}

async function ensurePickerForms(systemId) {
  state.formsBySystem ||= {};
  state.formsBySystemInflight ||= {};
  if (!systemId) return [];
  if (state.formsBySystem[systemId]) return state.formsBySystem[systemId];
  if (state.formsBySystemInflight[systemId]) return state.formsBySystemInflight[systemId];
  const pending = api.forms(systemId).then(r => {
    const items = asListPayload(r).items.map(normalizeForm).filter(Boolean);
    state.formsBySystem[systemId] = items;
    return items;
  }).catch(err => {
    delete state.formsBySystem[systemId];
    throw err;
  }).finally(() => {
    delete state.formsBySystemInflight[systemId];
  });
  state.formsBySystemInflight[systemId] = pending;
  return pending;
}

function prefetchPickerForms(systemId) {
  if (!systemId) return;
  void ensurePickerForms(systemId).catch(() => {});
}

function pickerFailHtml(title, message, retryKind, systemId) {
  const retryAttr = retryKind
    ? ` data-picker-retry="${esc(retryKind)}"${systemId ? ` data-system-id="${esc(systemId)}"` : ""}`
    : "";
  const retry = retryKind
    ? `<button type="button" class="qr-btn qr-soft qr-btn-sm"${retryAttr}>重新加载</button>`
    : "";
  return `<div class="qr-picker-empty"><strong>${esc(title)}</strong><span>${esc(message)}</span>${retry}</div>`;
}

let pickerFormsToken = 0;

function prefetchFields(formId, systemId) {
  if (!formId || !needsFormFields()) return;
  void loadFields(formId, systemId, { silent: true }).catch(() => {});
}

function paintPickerSystems(currentSystemId) {
  $("pickerSystemList").innerHTML = state.systems.map(s => {
    const label = s.status === "disabled" ? `${s.name}（已停用）` : s.name;
    return `<div class="qr-picker-item ${s.id === currentSystemId ? "active" : ""} ${s.status === "disabled" ? "is-disabled" : ""}" data-system-id="${esc(s.id)}">${esc(label)}</div>`;
  }).join("");
}

async function renderPickerForms(systemId) {
  const token = ++pickerFormsToken;
  const forms = await ensurePickerForms(systemId);
  if (token !== pickerFormsToken) return;
  const isField = $("generationMode").value === "field";
  const currentFormId = $("editorFormSelect").value;
  if (!forms.length) {
    $("pickerFormList").innerHTML = isField
      ? `<div class="qr-picker-empty"><strong>该系统暂无表单</strong><span>字段码必须关联表单，请更换系统；或改用入口码的「系统入口 / 跳转」。</span></div>`
      : `<div class="qr-picker-empty"><strong>该系统暂无表单</strong><span>仍可使用「系统入口」或「跳转」；「表单编辑 / 查看数据」将不可用。</span></div>`;
    return;
  }
  $("pickerFormList").innerHTML = forms.map(f => {
    const name = formLabel(f);
    const label = f.status === "disabled" ? `${name}（已停用）` : name;
    return `<div class="qr-picker-item ${f.id === currentFormId ? "active" : ""} ${f.status === "disabled" ? "is-disabled" : ""}" data-form-id="${esc(f.id)}">${esc(label)}</div>`;
  }).join("");
}

async function loadPickerFormsPanel(systemId) {
  if (!systemId) {
    $("pickerFormList").innerHTML = `<div class="qr-picker-empty"><strong>请选择系统</strong></div>`;
    return;
  }
  $("pickerFormList").innerHTML = '<div class="qr-picker-loading">正在加载…</div>';
  try {
    await renderPickerForms(systemId);
  } catch (err) {
    $("pickerFormList").innerHTML = pickerFailHtml(
      "表单加载失败",
      err?.message || "请稍后重试",
      "forms",
      systemId
    );
  }
}

async function renderSystemFormPicker() {
  const isField = $("generationMode").value === "field";
  if (!state.systems?.length) {
    await loadSystems();
  }
  const currentSystemId = $("editorSystem").value || state.systems[0]?.id || "";
  $("editorSystem").value = currentSystemId;
  if (!state.systems.length) {
    $("pickerSystemList").innerHTML = pickerFailHtml("暂无系统", "请确认当前账号有系统访问权限后重试", "systems");
    $("pickerFormList").innerHTML = "";
    return;
  }
  paintPickerSystems(currentSystemId);
  if (isField) {
    await loadPickerFormsPanel(currentSystemId);
  } else {
    $("pickerFormList").innerHTML = "";
    prefetchPickerForms(currentSystemId);
  }
}

async function applySystemFormSelection(systemId, formId) {
  $("editorSystem").value = systemId || "";
  const isField = $("generationMode").value === "field";
  if (!isField && !formId) {
    $("editorFormSelect").value = "";
    state.fields = [];
    if ($("sourceField")) $("sourceField").innerHTML = "";
    state.configSelectedRecords = [];
    resetFieldRows();
    updateSystemFormDisplay();
    await updateMode();
    prefetchPickerForms(systemId);
    return;
  }
  $("editorFormSelect").value = formId || "";
  updateSystemFormDisplay();
  await updateMode();
  if ($("editorFormSelect").value && needsFormFields()) void loadFields($("editorFormSelect").value, systemId);
}

const PURPOSE_FILTER_OPTIONS = [
  { value: "", label: "全部用途" },
  { value: "system_entry", label: "系统入口" },
  { value: "create", label: "表单编辑" },
  { value: "view", label: "查看" },
  { value: "jump", label: "跳转" }
];

/** 字段码固定为查看，用途筛选项随生成方式收口，避免交叉筛出空列表。 */
function syncPurposeFilter() {
  const purpose = $("purposeFilter");
  if (!purpose) return;
  if ($("generationModeFilter")?.value === "field") {
    purpose.innerHTML = '<option value="">查看</option>';
    purpose.value = "";
    purpose.disabled = true;
    purpose.title = "字段码固定用于查看数据详情";
    return;
  }
  const current = purpose.disabled ? "" : purpose.value;
  purpose.disabled = false;
  purpose.title = "";
  purpose.innerHTML = PURPOSE_FILTER_OPTIONS.map(item =>
    `<option value="${item.value}">${item.label}</option>`).join("");
  purpose.value = PURPOSE_FILTER_OPTIONS.some(item => item.value === current) ? current : "";
}

// === 筛选参数构建 ===
function query() {
  const f = new FormData($("filterForm"));
  return { ...Object.fromEntries(f), page: state.page, pageSize: state.pageSize };
}

// === 加载统计 ===
async function loadStats() {
  const token = ++state.statsToken;
  try {
    const x = await api.stats();
    if (token !== state.statsToken) return;
    if ($("statTotal")) $("statTotal").textContent = x?.total ?? 0;
    if ($("statEnabled")) $("statEnabled").textContent = x?.enabled ?? 0;
    if ($("statSuccessScans")) $("statSuccessScans").textContent = x?.successScanCount ?? x?.scanCount ?? 0;
    if ($("statAbnormalScans")) $("statAbnormalScans").textContent = x?.abnormalScanCount ?? x?.failedScanCount ?? 0;
    if ($("statTotalScans")) $("statTotalScans").textContent = x?.totalScanCount ?? x?.scanCount ?? 0;
  } catch (e) {
    if (e.name === "AbortError" || token !== state.statsToken) return;
    console.warn("[QRStudio] loadStats failed:", e.message || e);
  }
}

// === 加载配置列表 ===
async function loadList() {
  state.request?.abort();
  state.request = new AbortController();
  // 列表刷新时取消上一页的依赖复检，避免旧结果写回新页。
  state.revalidateRequest?.abort();
  state.revalidateRequest = null;
  state.revalidating = false;
  const rows = $("configRows");
  if (rows) rows.innerHTML = '<tr><td class="qr-empty" colspan="11">正在加载...</td></tr>';
  try {
    const r = asListPayload(await api.list(query(), state.request.signal));
    state.items = r.items;
    state.total = r.total;
    renderRows();
    updatePageSummary();
    schedulePageRevalidate(state.items);
  } catch (e) {
    if (e.name === "AbortError") return;
    if (rows) rows.innerHTML = `<tr><td class="qr-empty" colspan="11">${esc(e.message)}，请重试</td></tr>`;
  }
}

/**
 * 本地列表加载成功后，异步复检当前页配置依赖。
 * 不阻塞首屏；CUBE 慢或失败时只提示检查中/检查失败，不把失败显示成已删除。
 */
function schedulePageRevalidate(items) {
  const ids = (items || [])
    .map(item => String(item?.id ?? "").trim())
    .filter(Boolean);
  if (!ids.length) return;

  state.revalidateRequest?.abort();
  const controller = new AbortController();
  state.revalidateRequest = controller;
  const token = ++state.revalidateToken;
  state.revalidating = true;
  updatePageSummary();

  void (async () => {
    try {
      const result = asListPayload(await api.revalidate(ids, controller.signal));
      if (token !== state.revalidateToken) return;
      const merged = mergePageRevalidateResults(state.items, result.items || []);
      state.items = merged.items;
      renderRows();
      if (merged.needReloadForEnabledFilter) {
        await loadList();
        return;
      }
    } catch (e) {
      if (e.name === "AbortError" || token !== state.revalidateToken) return;
      console.warn("[QRStudio] revalidate failed:", e.message || e);
      toast(e.message || "依赖检查暂时失败，已保留本地状态", "error");
    } finally {
      if (token === state.revalidateToken) {
        state.revalidating = false;
        updatePageSummary();
      }
    }
  })();
}

/**
 * 合并列表页依赖复检结果。
 * @returns {{ items: object[], needReloadForEnabledFilter: boolean }}
 */
function mergeRevalidateResults(currentItems, revalidateItems, statusFilter = "") {
  const byId = new Map();
  for (const item of revalidateItems || []) {
    if (item?.id != null) byId.set(String(item.id), item);
  }
  let needReloadForEnabledFilter = false;
  const filter = String(statusFilter || "").trim();
  const items = (currentItems || []).map(item => {
    const patch = byId.get(String(item.id));
    if (!patch) return item;
    const next = {
      ...item,
      status: patch.status ?? item.status,
      version: patch.version ?? item.version,
      abnormalReason: patch.abnormalReason ?? item.abnormalReason
    };
    if (filter === "enabled" && item.status === "enabled" && next.status === "abnormal") {
      needReloadForEnabledFilter = true;
    }
    return next;
  });
  return { items, needReloadForEnabledFilter };
}

/**
 * 按 id 合并复检结果中的 status / version / abnormalReason。
 * 若当前筛选是「启用」且有配置变成 abnormal，返回 needReloadForEnabledFilter。
 */
function mergePageRevalidateResults(currentItems, revalidateItems) {
  const statusFilter = String(new FormData($("filterForm")).get("status") || "").trim();
  return mergeRevalidateResults(currentItems, revalidateItems, statusFilter);
}

function updatePageSummary() {
  if (!$("pageSummary")) return;
  const checking = state.revalidating ? " · 依赖检查中…" : "";
  $("pageSummary").textContent = `共 ${state.total} 条${checking}`;
}

// === 渲染列表行 ===
function renderRows() {
  const text = x => labels[x] || "-";
  const can = p => state.permissions.has(p);
  const rows = $("configRows");
  if (!rows) return;
  rows.innerHTML = state.items.length ? state.items.map(x => {
    const id = esc(x.id);
    const actions = [];
    actions.push(`<button class="qr-link" data-action="detail" data-id="${id}">详情</button>`);
    actions.push(`<button class="qr-link" data-action="preview" data-id="${id}">预览</button>`);
    actions.push(`<button class="qr-link" data-action="scanLog" data-id="${id}">扫码记录</button>`);
    actions.push(`<button class="qr-link" data-action="configLog" data-id="${id}">配置记录</button>`);
    if (can("edit")) actions.push(`<button class="qr-link" data-action="edit" data-id="${id}">编辑</button>`);
    if (x.status !== "abnormal") {
      actions.push(`<button class="qr-link" data-action="status" data-id="${id}">${x.status === "enabled" ? "停用" : "启用"}</button>`);
    }
    if (can("delete")) actions.push(`<button class="qr-link danger" data-action="delete" data-id="${id}">删除</button>`);
    return `<tr>
      <td><div class="qr-name" title="${esc(x.name)}">${esc(x.name)}</div></td>
      <td>${esc(x.systemName)}</td>
      <td>${x.purpose === "system_entry" || x.purpose === "jump" ? '<span class="cell-sub">系统级</span>' : esc(x.formName || "-")}</td>
      <td>${text(x.generationMode)}</td>
      <td>${purposeLabel(x)}</td>
      <td>${esc(x.createdAt)}</td>
      <td class="qr-cell-center">${esc(x.successScanCount ?? x.scanCount ?? 0)}</td>
      <td class="qr-cell-center">${esc(x.abnormalScanCount ?? 0)}</td>
      <td class="qr-cell-center">${esc(x.totalScanCount ?? x.scanCount ?? 0)}</td>
      <td class="qr-cell-center"><span class="qr-tag ${statusTagClass(x)}">${esc(statusLabel(x))}</span></td>
      <td><div class="qr-actions">${actions.join("")}</div></td>
    </tr>`;
  }).join("") : '<tr><td class="qr-empty" colspan="11">暂无符合条件的配置</td></tr>';
  const pages = Math.max(1, Math.ceil(state.total / state.pageSize));
  state.page = Math.min(state.page, pages);
  updatePageSummary();
  let pageHtml = "";
  if (pages <= 7) {
    for (let i = 1; i <= pages; i++) {
      pageHtml += `<button class="qr-page-num${i === state.page ? ' active' : ''}" data-page="${i}">${i}</button>`;
    }
  } else {
    pageHtml += `<button class="qr-page-num${state.page === 1 ? ' active' : ''}" data-page="1">1</button>`;
    if (state.page > 3) pageHtml += `<span class="qr-page-ellipsis">...</span>`;
    const start = Math.max(2, state.page - 1);
    const end = Math.min(pages - 1, state.page + 1);
    for (let i = start; i <= end; i++) {
      pageHtml += `<button class="qr-page-num${i === state.page ? ' active' : ''}" data-page="${i}">${i}</button>`;
    }
    if (state.page < pages - 2) pageHtml += `<span class="qr-page-ellipsis">...</span>`;
    pageHtml += `<button class="qr-page-num${state.page === pages ? ' active' : ''}" data-page="${pages}">${pages}</button>`;
  }
  if ($("pageNumbers")) $("pageNumbers").innerHTML = pageHtml;
  if ($("prevPage")) $("prevPage").disabled = state.page <= 1;
  if ($("nextPage")) $("nextPage").disabled = state.page >= pages;
}

// === 步骤导航（支持 active/done 两种状态） ===
function setStep(n) {
  state.step = n;
  document.querySelectorAll("[data-panel]").forEach(x => x.classList.toggle("active", Number(x.dataset.panel) === n));
  document.querySelectorAll("[data-step]").forEach(x => {
    const s = Number(x.dataset.step);
    x.classList.toggle("active", s === n);
    x.classList.toggle("done", s < n);
  });
  $("prevStep").disabled = n === 1;
  $("nextStep").hidden = n === 3;
  $("saveButton").hidden = n !== 3;
  setFormError("");
  // 进入高级设置时，如果字段码展示字段为空则自动加载表单字段
  if (n === 3 && $("generationMode").value === "field" && $("fieldRows").children.length === 0) {
    resetFieldRows();
  }
}

// === 扫码行为选择 ===
function syncPurposeHidden(value) {
  let hidden = $("editorForm").querySelector('input[name="purpose"]');
  if (!hidden) { hidden = document.createElement("input"); hidden.type = "hidden"; hidden.name = "purpose"; $("editorForm").appendChild(hidden); }
  hidden.value = value;
}

function syncViewModeHidden(value) {
  let hidden = $("editorForm").querySelector('input[name="viewMode"]');
  if (!hidden) { hidden = document.createElement("input"); hidden.type = "hidden"; hidden.name = "viewMode"; $("editorForm").appendChild(hidden); }
  hidden.value = value;
}

async function updateBehavior(selected = "system_entry", options = {}) {
  let value = selected || "system_entry";
  const needsForm = value === "create" || value === "view";
  document.querySelectorAll("#entryBehaviorSection [data-purpose]").forEach(btn => {
    btn.classList.toggle("active", btn.dataset.purpose === value);
  });
  placeBehaviorExtras(value);
  syncPurposeHidden(value);
  if (value !== "view") syncViewModeHidden(DEFAULT_ENTRY_VIEW_MODE);
  if (!needsForm) {
    $("editorFormSelect").value = "";
    if ($("noFormHint")) {
      $("noFormHint").hidden = true;
      $("noFormHint").textContent = NO_FORM_HINT_TEXT;
    }
    return;
  }
  if (!$("editorSystem").value) {
    fillFormSelect($("behaviorFormSelect"), []);
    return;
  }
  const forms = await loadBehaviorForms($("editorSystem").value);
  if (forms && !forms.length && !options.silent) {
    toast("当前系统暂无表单，无法使用表单编辑或查看数据，请改用系统入口/跳转，或先更换系统", "error");
    value = "system_entry";
    document.querySelectorAll("#entryBehaviorSection [data-purpose]").forEach(btn => {
      btn.classList.toggle("active", btn.dataset.purpose === value);
    });
    placeBehaviorExtras(value);
    syncPurposeHidden(value);
    $("editorFormSelect").value = "";
  }
}

function placeBehaviorExtras(value) {
  const form = $("behaviorFormSection");
  const viewMode = $("viewModeSection");
  const createNest = $("createSubPanel");
  const viewNest = $("viewSubPanel");
  const jumpNest = $("jumpSubPanel");
  const hint = $("purposeHint");
  if (!form || !createNest || !viewNest || !jumpNest) return;

  createNest.hidden = value !== "create";
  viewNest.hidden = value !== "view";
  jumpNest.hidden = value !== "jump";

  if (value === "create") {
    createNest.insertBefore(form, hint);
    form.hidden = false;
  } else if (value === "view") {
    viewNest.insertBefore(form, viewMode);
    form.hidden = false;
  } else {
    // park shared form block outside nests
    $("entryBehaviorSection").insertAdjacentElement("afterend", form);
    form.hidden = true;
  }
}

function todayLocal() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
}

function isValidJumpUrl(value) {
  try {
    const url = new URL(String(value || "").trim());
    return (url.protocol === "http:" || url.protocol === "https:") && !!url.host;
  } catch {
    return false;
  }
}

function setJumpUrlVisible(on) {
  const nest = $("jumpSubPanel");
  if (nest) nest.hidden = !on;
  $("jumpUrlWrap")?.classList.toggle("show", !!on);
}

function fillFormSelect(selectEl, forms, selectedId = "") {
  selectEl.disabled = false;
  setBehaviorFormsRetry(false);
  selectEl.innerHTML = `<option value="">请选择表单</option>${forms.map(f => {
    const disabled = f.status === "disabled";
    const name = formLabel(f);
    const label = disabled ? `${name}（已停用）` : name;
    return `<option value="${esc(f.id)}" ${f.id === selectedId ? "selected" : ""}>${esc(label)}</option>`;
  }).join("")}`;
}

let behaviorFormsToken = 0;

async function loadBehaviorForms(systemId) {
  const select = $("behaviorFormSelect");
  const hint = $("noFormHint");
  if (!select) return [];
  const token = ++behaviorFormsToken;
  select.disabled = true;
  setBehaviorFormsRetry(false);
  select.innerHTML = '<option value="">正在加载表单…</option>';
  if (hint) {
    hint.hidden = true;
    hint.textContent = NO_FORM_HINT_TEXT;
  }
  try {
    const forms = await ensurePickerForms(systemId);
    if (token !== behaviorFormsToken) return forms;
    const current = $("editorFormSelect").value;
    fillFormSelect(select, forms, current);
    if (hint) hint.hidden = forms.length > 0;
    if (current && forms.some(f => f.id === current)) {
      select.value = current;
      if (needsFormFields()) await loadFields(current, systemId);
    } else {
      $("editorFormSelect").value = "";
    }
    return forms;
  } catch (e) {
    if (token !== behaviorFormsToken) return null;
    select.disabled = false;
    select.innerHTML = '<option value="">表单列表加载失败</option>';
    setBehaviorFormsRetry(true);
    if (hint) {
      hint.hidden = false;
      hint.textContent = e.message || "表单列表加载失败，请点击重新加载。";
    }
    toast(e.message || "加载表单失败，请稍后重试", "error");
    return null;
  }
}

async function updateViewMode(selected = DEFAULT_ENTRY_VIEW_MODE, options = {}) {
  let mode = selected || DEFAULT_ENTRY_VIEW_MODE;
  if (!ENTRY_VIEW_LIST_VISIBLE && mode === "list" && !options.allowHiddenList) {
    mode = "single";
  }
  document.querySelectorAll("#viewModeSection .qr-behavior").forEach(btn => {
    btn.classList.toggle("active", btn.dataset.viewMode === mode);
  });
  syncViewModeHidden(mode);
  if (mode === "single" && !options.silent) {
    if (!$("editorFormSelect").value) {
      syncViewModeHidden(DEFAULT_ENTRY_VIEW_MODE);
      document.querySelectorAll("#viewModeSection .qr-behavior").forEach(btn => {
        btn.classList.toggle("active", btn.dataset.viewMode === DEFAULT_ENTRY_VIEW_MODE);
      });
      toast("请先选择系统和表单", "error");
      return;
    }
    await openRecordChoices({
      id: "config-target-records",
      name: "选择单条数据",
      systemId: $("editorSystem").value,
      formId: $("editorFormSelect").value,
      formName: selectedForm()?.name || "",
      systemName: selectedSystem()?.name || "",
      definitionId: selectedForm()?.definitionId || ""
    }, { multi: true, mode: "bind" });
  }
}

// === 生成方式切换 ===
function updateMode(selectedPurpose) {
  const isField = $("generationMode").value === "field";
  $("sourceFieldWrap").style.display = isField ? "" : "none";
  $("sourceField").required = isField;
  $("entryBehaviorSection").style.display = isField ? "none" : "";
  const fieldHelpBtn = $("fieldBehaviorHelpBtn");
  const fieldHelpPop = $("fieldBehaviorHelpPop");
  if (fieldHelpBtn) fieldHelpBtn.style.display = isField ? "" : "none";
  if (fieldHelpPop && !isField) {
    fieldHelpPop.hidden = true;
    fieldHelpBtn?.setAttribute("aria-expanded", "false");
  }
  $("displayFieldsSection").style.display = isField ? "" : "none";
  $("encodingHelp").textContent = isField
    ? "字段码按业务记录生成，仅用于表单打印模板，不在本页预览。"
    : "入口码不需要编码字段，扫码后跳转到系统、表单、数据或外部链接。";
  updateSystemFormDisplay();
  if (isField) {
    syncPurposeHidden("view");
    placeBehaviorExtras("system_entry");
    setJumpUrlVisible(false);
    return;
  }
  return updateBehavior(selectedPurpose || $("editorForm").querySelector('input[name="purpose"]')?.value || "system_entry");
}

function clearSystemFormSelection() {
  $("editorSystem").value = "";
  $("editorFormSelect").value = "";
  $("sourceField").value = "";
  state.pickedSystemName = "";
  state.pickedFormName = "";
  resetFieldRows();
  state.targetRecords = [];
  state.configSelectedRecords = [];
  $("behaviorFormSelect").innerHTML = "";
  $("behaviorFormSection").hidden = true;
  placeBehaviorExtras("system_entry");
  setFormError("");
  updateSystemFormDisplay();
}

function handleGenerationModeChange() {
  clearSystemFormSelection();
  updateMode();
}

// === 失效规则 ===
function updateExpiry() {
  const on = $("expiryPolicy").value === "date";
  const input = $("expiresAtInput");
  input.classList.toggle("show", on);
  // 隐藏日期不参与原生表单校验，加载期间也不能提前启用。
  input.disabled = !on || $("editorLoading")?.hidden === false;
  if (on) input.min = todayLocal();
  else input.classList.remove("qr-invalid");
}

// === 步骤校验 ===
function setFormError(message = "") {
  const el = $("formError");
  if (!el) return;
  el.textContent = message || "";
  el.classList.toggle("show", !!String(message || "").trim());
}

function clearStepValidation() {
  $("editorForm").querySelectorAll(".qr-invalid").forEach(el => el.classList.remove("qr-invalid"));
  setFormError("");
}

function markInvalid(element) {
  if (element) element.classList.add("qr-invalid");
}

function validateStep({ notify = false } = {}) {
  const e = $("editorForm").elements;
  let message = "";
  clearStepValidation();
  const name = e.name.value.trim();
  if (state.step === 1 && !name) {
    message = "请先填写配置名称";
    markInvalid(e.name);
  } else if (state.step === 1 && name.length > 80) {
    message = "配置名称不能超过 80 个字符";
    markInvalid(e.name);
  } else if (state.step === 1 && !e.systemId.value) {
    message = "请先选择关联系统";
    markInvalid($("openSystemFormPicker"));
  } else if (state.step === 1 && e.generationMode.value === "field" && !e.formId.value) {
    message = "字段码必须选择关联表单";
    markInvalid($("openSystemFormPicker"));
  } else if (state.step === 2 && e.generationMode.value === "field" && !e.sourceFieldId.value) {
    message = "字段码必须选择编码值来源字段";
  } else if (state.step === 2 && e.generationMode.value === "entry" && (e.purpose.value === "create" || e.purpose.value === "view") && !e.formId.value) {
    message = "请选择关联表单";
    markInvalid($("behaviorFormSelect"));
  } else if (state.step === 2 && e.generationMode.value === "entry" && e.purpose.value === "jump" && !isValidJumpUrl(e.jumpUrl.value)) {
    message = "跳转链接必须使用完整的 http:// 或 https:// 地址";
    markInvalid(e.jumpUrl);
  } else if (state.step === 2 && e.generationMode.value === "entry" && e.purpose.value === "view" && e.viewMode.value === "single" && state.configSelectedRecords.length === 0) {
    message = "请选择至少一条业务数据";
  } else if (state.step === 3 && e.generationMode.value === "field" && (message = displayFieldRowError())) {
    // 字段码展示行必须绑定来源字段，历史固定值不能原样保存
  } else if (state.step === 3 && e.expiryPolicy.value === "date" && !e.expiresAt.value) {
    message = "请选择截止日期";
    markInvalid(e.expiresAt);
  } else if (state.step === 3 && e.expiryPolicy.value === "date" && e.expiresAt.value && e.expiresAt.value < todayLocal()) {
    message = "截止日期不能早于今天";
    markInvalid(e.expiresAt);
  }
  setFormError(message);
  if (message && notify) toast(message, "error");
  return !message;
}

function validateAllSteps({ notify = false } = {}) {
  const original = state.step;
  for (const step of [1, 2, 3]) {
    state.step = step;
    if (!validateStep({ notify: false })) {
      const message = $("formError").textContent;
      setStep(step);
      // 切换步骤会清空错误，恢复本次校验提示后再显示 Toast。
      setFormError(message);
      if (notify && message) toast(message, "error");
      return false;
    }
  }
  state.step = original;
  setFormError("");
  return true;
}

function navigateToStep(targetStep) {
  if (targetStep === state.step) return;
  if (targetStep < state.step) {
    setStep(targetStep);
    return;
  }
  if (!validateStep({ notify: true })) return;
  if (targetStep > state.step + 1) {
    const message = `请先完成第 ${state.step + 1} 步配置`;
    setFormError(message);
    toast(message, "error");
    return;
  }
  setStep(targetStep);
}

// === 展示字段行管理 ===
function resolveDisplayNameMode(item) {
  const type = item?.type;
  if (type === "custom" || type === "自定义名称") return "custom";
  if (type === "field_name" || type === "字段名称") return "field_name";
  if (type === "field" || type === "表单字段") {
    const label = String(item?.label || item?.value || "").trim();
    const source = String(item?.sourceFieldName || "").trim();
    if (!source && label) return "custom";
    return label === source ? "field_name" : "custom";
  }
  if (type === "fixed" || type === "固定值") return "legacy-fixed";
  if (!type) return "field_name";
  return "legacy-other";
}

function displayFieldRowError() {
  const rows = document.querySelectorAll("#fieldRows .qr-field-row");
  for (const row of rows) {
    if (row.dataset.legacyType && !row.querySelector(".field-name").value) {
      return "历史固定值展示项不能直接保存，请改为绑定表单字段";
    }
    if (!row.querySelector(".field-name").value) {
      return "展示字段必须绑定来源字段";
    }
    if (row.querySelector(".field-type").value === "自定义名称" && !row.querySelector(".field-value").value.trim()) {
      return "请填写自定义名称";
    }
  }
  return "";
}

function findFieldByStableId(fields, fieldId) {
  const id = String(fieldId || "").trim();
  if (!id) return null;
  return (fields || []).find(field => String(field?.id) === id) || null;
}

function createFieldRow(item, index) {
  const row = document.createElement("div");
  row.className = "qr-field-row";
  const allFields = bindableFieldsOf($("editorFormSelect").value);
  const nameMode = resolveDisplayNameMode(item);
  const isLegacyFixed = nameMode === "legacy-fixed";
  const savedSourceName = String(item?.sourceFieldName || "").trim();
  const savedLabel = String(item?.label || item?.value || "").trim();
  const selectedFieldId = String(item?.sourceFieldId || "").trim();
  const matchedField = findFieldByStableId(allFields, selectedFieldId);
  const selectedFieldCode = String(item?.sourceFieldCode || matchedField?.code || "").trim();
  const latestName = matchedField ? fieldName(matchedField) : "";
  const isCustomName = nameMode === "custom";
  const initType = isCustomName ? "自定义名称" : "字段名称";
  const initVal = isCustomName || isLegacyFixed
    ? (savedLabel || latestName || savedSourceName)
    : (latestName || savedSourceName);
  let fieldOptions = buildFieldOptionsHtml(allFields, {
    selectedId: matchedField ? selectedFieldId : "",
    excludeKeys: usedDisplayFieldKeys()
  });
  if (!matchedField && (selectedFieldId || savedSourceName || savedLabel)) {
    const fallbackName = savedSourceName || savedLabel || "原字段";
    fieldOptions = fieldOption({
      id: selectedFieldId,
      code: selectedFieldCode,
      name: fallbackName,
      displayPath: fallbackName
    }, { selected: true, invalid: true }) + fieldOptions;
  }
  row.innerHTML = `<select class="field-name" title="选择表单字段">${fieldOptions}</select>
    <select class="field-type" title="显示名称方式">
      <option value="字段名称" ${initType === "字段名称" ? "selected" : ""}>字段名称</option>
      <option value="自定义名称" ${initType === "自定义名称" ? "selected" : ""}>自定义名称</option>
    </select>
    <input class="field-value" value="${esc(initVal)}" placeholder="${initType === "自定义名称" ? "输入显示名称" : ""}" ${initType === "字段名称" ? "readonly" : ""} />
    <button class="remove" type="button" title="删除">\u00d7</button>`;
  if (isLegacyFixed || nameMode === "legacy-other") row.dataset.legacyType = item?.type || "fixed";
  const fieldSelect = row.querySelector(".field-name");
  fieldSelect.dataset.prevValue = fieldSelect.value || "";
  // 换表单字段：禁止与其它行重复；字段名称模式下同步右侧
  fieldSelect.onchange = function () {
    const nextId = this.value || "";
    const nextCode = this.selectedOptions[0]?.dataset.code || "";
    if (nextId && isDisplayFieldKeyUsed({ id: nextId, code: nextCode }, usedDisplayFieldKeys(row))) {
      toast("该字段已在展示列表中，不能重复添加", "error");
      this.value = this.dataset.prevValue || "";
      return;
    }
    this.dataset.prevValue = this.value || "";
    if (this.value) delete row.dataset.legacyType;
    if (row.querySelector(".field-type").value === "字段名称") {
      row.querySelector(".field-value").value = this.selectedOptions[0]?.dataset.name
        || this.selectedOptions[0]?.textContent?.replace(/^\[已失效\]\s*/, "")
        || "";
    }
    refreshDisplayFieldSelects();
  };
  // 切换显示方式
  row.querySelector(".field-type").onchange = function () {
    const valInput = row.querySelector(".field-value");
    if (this.value === "字段名称") {
      valInput.value = row.querySelector(".field-name").selectedOptions[0]?.dataset.name
        || row.querySelector(".field-name").selectedOptions[0]?.textContent?.replace(/^\[已失效\]\s*/, "")
        || "";
      valInput.readOnly = true;
      valInput.placeholder = "";
    } else {
      if (!valInput.value.trim()) {
        valInput.value = row.querySelector(".field-name").selectedOptions[0]?.dataset.name
          || row.querySelector(".field-name").selectedOptions[0]?.textContent?.replace(/^\[已失效\]\s*/, "")
          || "";
      }
      valInput.readOnly = false;
      valInput.placeholder = "输入显示名称";
      valInput.focus();
      valInput.select();
    }
  };
  // 删除：字段码至少保留一个展示字段
  row.querySelector(".remove").onclick = function () {
    const rows = document.querySelectorAll("#fieldRows .qr-field-row");
    if (rows.length <= 1) {
      toast("至少添加一个字段", "error");
      return;
    }
    row.remove();
    refreshDisplayFieldSelects();
  };
  // 展示字段顺序暂不支持配置端拖拽调整（手机端亦未做排序能力）
  return row;
}

function resetFieldRows() {
  const c = $("fieldRows");
  if (!c) return;
  c.innerHTML = "";
  const formId = $("editorFormSelect").value;
  const fields = formId ? bindableFieldsOf(formId) : [];
  fields.forEach((f, i) => c.appendChild(createFieldRow({
    label: fieldName(f),
    type: "field_name",
    value: fieldName(f),
    sourceFieldId: f.id,
    sourceFieldCode: f.code || null,
    sourceFieldName: fieldName(f)
  }, i)));
  refreshDisplayFieldSelects();
}

function getFieldRowsData() {
  return Array.from(document.querySelectorAll("#fieldRows .qr-field-row")).map(row => {
    const fieldSelect = row.querySelector(".field-name");
    const selectedOption = fieldSelect.selectedOptions[0];
    const formFieldName = selectedOption?.dataset.name || selectedOption?.textContent?.replace(/^\[已失效\]\s*/, "") || "";
    const fieldCode = selectedOption?.dataset.code || "";
    const fieldId = fieldSelect.value || "";
    const customName = row.querySelector(".field-type").value === "自定义名称";
    const customLabel = (row.querySelector(".field-value").value || "").trim();
    if (!fieldId) {
      return {
        label: customLabel,
        type: row.dataset.legacyType || "",
        value: customLabel,
        sourceFieldId: null,
        sourceFieldCode: null,
        sourceFieldName: null
      };
    }
    return {
      label: customName ? customLabel : formFieldName,
      type: customName ? "custom" : "field_name",
      value: customName ? customLabel : formFieldName,
      sourceFieldId: fieldId,
      sourceFieldCode: fieldCode || null,
      sourceFieldName: formFieldName || null
    };
  }).filter(item => item.label);
}

let editorLoadToken = 0;

/** 编辑弹窗先展示，避免详情接口慢时页面没有任何反馈。 */
function setEditorLoading(loading, message = "正在加载配置详情…") {
  const indicator = $("editorLoading");
  if (indicator) {
    indicator.hidden = !loading;
    indicator.textContent = loading ? message : "";
  }
  $("editorForm")?.querySelectorAll("input,select,textarea,button:not([data-close])").forEach(control => {
    control.disabled = loading;
  });
  updateExpiry();
}

/** 用列表已有字段先填充编辑窗口；完整详情和依赖数据随后异步补齐。 */
function renderEditor(item = null) {
  state.editing = item;
  state.sameNameConfirmationKey = null;
  $("editorTitle").textContent = item ? "编辑二维码配置" : "新建二维码配置";
  $("editorForm").reset();
  state.pickedSystemName = item?.systemName || "";
  state.pickedFormName = item?.formName || "";
  const e = $("editorForm").elements;
  e.name.value = item?.name || "";
  e.systemId.value = item?.systemId || "";
  e.formId.value = item?.formId || "";
  e.generationMode.value = item?.generationMode || "entry";
  e.sourceFieldId.value = item?.sourceFieldId || "";
  e.jumpUrl.value = item?.jumpUrl || "";
  e.expiryPolicy.value = item?.expiryPolicy || "form_disabled";
  e.expiresAt.value = item?.expiresAt?.slice(0, 10) || "";
  state.configSelectedRecords = (item?.targetRecords || []).map(normalizeRecord);
  updateSystemFormDisplay();
  // 详情接口返回前，先用列表中的名称回显系统/表单，避免弹窗出现空白。
  if (item?.systemName && (!selectedSystem() || (item.generationMode === "field" && !selectedForm()))) {
    $("systemFormDisplay").textContent = item.generationMode === "field" && item.formName
      ? `${item.systemName} / ${item.formName}`
      : item.systemName;
  }
  resetFieldRows();
  if (item?.displayFields?.length > 0) {
    const c = $("fieldRows");
    c.innerHTML = "";
    item.displayFields.forEach((f, i) => c.appendChild(createFieldRow(f, i)));
    refreshDisplayFieldSelects();
  }
  const entryPurpose = item?.purpose === "view_list" || item?.purpose === "view_single" ? "view" : (item?.purpose || "system_entry");
  updateViewMode(
    item?.purpose === "view_single" ? "single" : (item?.purpose === "view_list" ? "list" : DEFAULT_ENTRY_VIEW_MODE),
    { silent: true, allowHiddenList: true }
  );
  updateExpiry();
  const banner = $("abnormalBanner");
  if (banner) {
    if (item?.status === "abnormal") {
      banner.hidden = false;
      banner.textContent = `当前配置异常：${item.abnormalReason || "配置依赖项不可用"}。请修正相关配置后保存。`;
    } else {
      banner.hidden = true;
      banner.textContent = "";
    }
  }
  // 异常配置打开到步骤2
  setStep(item?.status === "abnormal" ? 2 : 1);
  $("expiresAtInput").classList.toggle("show", e.expiryPolicy.value === "date");
  return entryPurpose;
}

/** 编辑时只把完整详情加载放在弹窗内部，不阻塞用户看到弹窗。 */
async function openEditor(item = null) {
  const token = ++editorLoadToken;
  renderEditor(item);
  showMask("editorMask");
  setEditorLoading(!!item, item ? "正在加载配置详情…" : "");
  if (!item) {
    try {
      await updateMode("system_entry");
    } catch (e) {
      setFormError(e.message || "初始化编辑窗口失败");
    } finally {
      if (token === editorLoadToken) setEditorLoading(false);
    }
    return;
  }
  try {
    const detail = await fetchConfigDetail(item.id);
    if (token !== editorLoadToken) return;
    setEditorLoading(true, "正在加载关联系统数据…");
    const missingSystem = detail?.status === "abnormal"
      && detail?.abnormalReason === "系统不存在";
    if (detail?.systemId && !missingSystem) await ensurePickerForms(detail.systemId);
    if (detail?.formId && !missingSystem && (detail.generationMode === "field" || needsFormFields())) {
      await loadFields(detail.formId, detail.systemId, { force: true });
    }
    if (token !== editorLoadToken) return;
    const entryPurpose = renderEditor(detail);
    if (missingSystem) {
      setFormError("关联系统已删除，请重新选择系统后保存");
      if (token === editorLoadToken) setEditorLoading(false);
      return;
    }
    // 依赖数据已缓存，补齐扫码行为和展示字段，不再重复发请求。
    await updateMode(entryPurpose);
    if (detail?.sourceFieldId && !findFieldByStableId(state.fields, detail.sourceFieldId)) {
      $("sourceField").insertAdjacentHTML("beforeend", fieldOption({
        id: detail.sourceFieldId,
        code: detail.sourceFieldCode || "",
        name: detail.sourceFieldName || "原来源字段",
        displayPath: detail.sourceFieldName || ""
      }, { invalid: true }));
    }
    $("editorForm").elements.sourceFieldId.value = detail.sourceFieldId || "";
    if (detail?.sourceFieldCode && !detail?.sourceFieldId) {
      const matched = state.fields.find(x => x.code === detail.sourceFieldCode);
      if (matched) $("editorForm").elements.sourceFieldId.value = matched.id;
    }
    if (token === editorLoadToken) setEditorLoading(false);
  } catch (e) {
    if (token !== editorLoadToken) return;
    // 详情不完整时禁止继续保存，避免把列表快照误当成完整配置覆盖回后端。
    setEditorLoading(true, "配置详情加载失败，请关闭后重试");
    setFormError(e.message || "加载配置详情失败，请关闭后重试");
    toast(e.message || "加载配置详情失败", "error");
  }
}

// === 保存配置 ===
async function save(event) {
  event.preventDefault();
  if (state.saving) return;
  if (!validateAllSteps({ notify: true })) return;
  const data = Object.fromEntries(new FormData(event.currentTarget));
  data.name = String(data.name || "").trim();
  if (data.generationMode === "entry" && data.purpose === "view") {
    data.purpose = data.viewMode === "single" ? "view_single" : "view_list";
  }
  const system = selectedSystem();
  const form = selectedForm();
  const sourceFieldOption = $("sourceField").selectedOptions[0];
  data.systemName = system?.name || state.editing?.systemName || "";
  data.formName = data.formId ? (form?.name || state.editing?.formName || "") : null;
  data.sourceFieldId = data.generationMode === "field" ? data.sourceFieldId : null;
  data.sourceFieldCode = data.generationMode === "field"
    ? (sourceFieldOption?.dataset?.code || state.fields.find(x => x.id === data.sourceFieldId)?.code || state.editing?.sourceFieldCode || null)
    : null;
  data.sourceFieldName = data.sourceFieldId
    ? (sourceFieldOption?.dataset?.name || sourceFieldOption?.textContent?.replace(/^\[已失效\]\s*/, "").replace(/\s*\([^)]*\)\s*$/, "") || state.editing?.sourceFieldName || "")
    : null;
  if (data.generationMode === "field" && data.sourceFieldId && !data.sourceFieldCode) {
    setFormError("所选编码字段缺少稳定字段码，请重新选择可绑定字段");
    toast("所选编码字段缺少稳定字段码", "error");
    return;
  }
  data.jumpUrl = data.purpose === "jump" ? data.jumpUrl : "";
  data.expiresAt = data.expiryPolicy === "date" ? data.expiresAt : null;
  data.displayFields = data.generationMode === "field" ? getFieldRowsData() : [];
  data.targetRecords = data.purpose === "view_single" ? state.configSelectedRecords.map(normalizeRecord) : [];
  delete data.viewMode;
  state.saving = true;
  const saveBtn = $("saveButton");
  const saveLabel = saveBtn?.textContent;
  if (saveBtn) {
    saveBtn.disabled = true;
    saveBtn.textContent = "保存中…";
  }
  setEditorLoading(true, "正在保存配置…");
  try {
    const validation = await api.validate({ ...data, excludeConfigId: state.editing?.id || null });
    if (validation.duplicate) {
      const duplicate = validation.duplicate;
      const message = `已存在相同二维码配置“${duplicate.name}”（${labels[duplicate.status] || duplicate.status}），请勿重复创建`;
      setFormError(message);
      toast(message, "error");
      return;
    }
    if (validation.errors?.length) {
      const message = validation.errors[0].message;
      setFormError(message);
      toast(message, "error");
      return;
    }
    if (validation.sameName) {
      const confirmationKey = JSON.stringify(data);
      if (state.sameNameConfirmationKey !== confirmationKey) {
        state.sameNameConfirmationKey = confirmationKey;
        const message = `配置名称“${validation.sameName.name}”已存在；如确认仍要使用该名称，请再次点击保存配置`;
        setFormError(message);
        toast("配置名称已存在，请确认后再次保存", "error");
        return;
      }
    }
    state.sameNameConfirmationKey = null;
    const editing = state.editing;
    const saved = editing
      ? await api.update(editing.id, data, editing.version)
      : await api.create(data);
    invalidateDetailCache(editing?.id);
    if (saved?.id) putDetailCache(saved.id, saved);
    showMask("editorMask", false);
    toast(editing ? "配置已更新" : "配置已创建", "success");
    await Promise.all([loadList(), loadStats()]);
  } catch (e) {
    const message = e.code === "DUPLICATE_CONFIG"
      ? e.message
      : (e.status === 409 ? "配置已被他人修改，请关闭后重新打开" : e.message);
    setFormError(message);
    toast(message, "error");
  } finally {
    state.saving = false;
    setEditorLoading(false);
    if (saveBtn) {
      saveBtn.disabled = false;
      if (saveLabel) saveBtn.textContent = saveLabel;
    }
  }
}

// === 通用确认弹窗 ===
let confirmAction;
function ask(title, text, action, btnText = "确认", danger = false) {
  const titleEl = $("confirmTitle");
  const textEl = $("confirmText");
  const btn = $("confirmButton");
  if (titleEl) titleEl.textContent = title;
  if (textEl) textEl.textContent = text;
  if (btn) {
    btn.textContent = btnText;
    btn.className = danger ? "qr-btn qr-danger" : "qr-btn qr-primary";
  }
  const icon = document.querySelector(".qr-confirm-icon");
  if (icon) {
    icon.className = "qr-confirm-icon" + (danger ? " danger" : "");
    icon.innerHTML = danger
      ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5"/><circle cx="12" cy="16" r="1" fill="currentColor" stroke="none"/></svg>'
      : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.7 2.2c-.8.4-1.2.9-1.2 1.8"/><circle cx="12" cy="16.5" r="1" fill="currentColor" stroke="none"/></svg>';
  }
  confirmAction = action;
  showMask("confirmMask");
}

// === 二维码预览 ===
// 批量预览只限制当前页渲染数量；绑定业务数据不设固定数量上限。
const BATCH_PREVIEW_PAGE_SIZE = 20;
const BATCH_PREVIEW_POLL_MS = 2500;

function stopBatchPreviewPolling() {
  if (state.batchPreviewPollTimer) {
    clearTimeout(state.batchPreviewPollTimer);
    state.batchPreviewPollTimer = null;
  }
}

function invalidateDetailCache(id) {
  if (!state.detailCache) state.detailCache = {};
  if (id == null) {
    state.detailCache = {};
    state.detailCacheOrder = [];
  } else {
    const key = String(id);
    delete state.detailCache[key];
    state.detailCacheOrder = (state.detailCacheOrder || []).filter(k => k !== key);
  }
}

async function fetchConfigDetail(id, { force = false } = {}) {
  const key = String(id);
  if (!force && state.detailCache?.[key]) {
    putDetailCache(key, state.detailCache[key]);
    return state.detailCache[key];
  }
  const detail = await api.detail(id);
  putDetailCache(key, detail);
  return detail;
}

function previewCaptionHtml(item, { recordId } = {}) {
  const extra = recordId
    ? `<div class="qr-preview-extra">关联数据：${esc(recordId)}</div>`
    : "";
  return `<div class="qr-preview-caption">
    <div class="qr-preview-caption-line">
      <b>${esc(purposeLabel(item))}</b><span>· ${esc(labels[item.generationMode] || "-")}</span>
    </div>
    ${extra}
  </div>`;
}

function previewBatchBarHtml(item, count) {
  return `<div class="qr-preview-batch-bar">
    <div class="qr-preview-batch-meta">
      <span><b>${esc(purposeLabel(item))}</b> · ${esc(labels[item.generationMode] || "-")}</span>
      <span>共 <b>${count}</b> 条</span>
      <span id="batchPreviewProgress" class="qr-preview-progress">正在加载…</span>
    </div>
    <label class="qr-check qr-preview-check"><input type="checkbox" id="batchSelectAll" checked> 全选</label>
  </div>
  <div class="qr-preview-pagination" id="batchPreviewPagination"></div>`;
}

/** 由 apiBaseUrl 推导扫码公网前缀，供 shortCode → url */
function publicScanBase() {
  return String(config.apiBaseUrl || "").replace(/\/?api\/v1\/?$/, "");
}

function urlFromShortCode(shortCode) {
  const code = String(shortCode || "").trim();
  if (!code) return "";
  const base = publicScanBase();
  return base ? `${base}/q/${code}` : "";
}

function pickPreviewUrl(...candidates) {
  for (const item of candidates) {
    if (!item) continue;
    if (typeof item === "string") {
      const text = item.trim();
      if (text) return text;
      continue;
    }
    const direct = item.url || item.payload;
    if (direct) return direct;
    const fromCode = urlFromShortCode(item.shortCode);
    if (fromCode) return fromCode;
  }
  return "";
}

function localPreviewUrl(item, recordId) {
  if (!item) return "";
  if (recordId) {
    const fromTargets = (item.targetRecords || []).find(x => String(x.id) === String(recordId));
    const fromCodes = (item.qrCodes || []).find(x => String(x.sourceRecordId || "") === String(recordId));
    return pickPreviewUrl(fromTargets, fromCodes);
  }
  return pickPreviewUrl(item, item.qrCodes?.[0]);
}

function localPreviewCode(item, recordId) {
  if (!item || !Array.isArray(item.qrCodes)) return null;
  if (recordId) {
    return item.qrCodes.find(x => String(x?.sourceRecordId || "") === String(recordId)) || null;
  }
  return item.qrCodes[0] || null;
}

function isInvalidQrCode(code) {
  return !!code?.status && String(code.status).toLowerCase() !== "active";
}

function qrInvalidReason(code) {
  const reason = String(code?.invalidReason || code?.invalid_reason || "").trim();
  const labels = {
    RECORD_DELETED: "业务数据已删除",
    CONFIG_DELETED: "二维码配置已删除",
    SOURCE_DELETED: "关联系统或表单已删除",
    CONFIG_UPDATED: "配置已更新，原二维码已失效"
  };
  return labels[reason] || reason || "二维码已失效";
}

function updateBatchCardMeta(index, record, code) {
  const card = document.querySelector(`.qr-batch-item[data-index="${index}"]`);
  if (!card) return;
  const title = card.querySelector(".qr-batch-title");
  const status = card.querySelector("[data-batch-status]");
  const label = recordLabel(record) || String(record?.id || index + 1);
  const invalid = isInvalidQrCode(code);
  if (title) {
    title.innerHTML = `${esc(label)}${invalid ? '<span class="qr-batch-invalid-label">（异常）</span>' : ""}`;
  }
  if (status) {
    status.textContent = invalid ? qrInvalidReason(code) : "";
    status.className = `qr-batch-status${invalid ? " abnormal" : ""}`;
  }
}

function renderSinglePreviewCode(url) {
  $("qrCode").innerHTML = "";
  new QRCode($("qrCode"), {
    text: url,
    width: 200,
    height: 200,
    colorDark: "#111",
    colorLight: "#fff",
    correctLevel: QRCode.CorrectLevel.M
  });
}

/**
 * 字段码单条预览返回数据选择弹窗。
 *
 * 这里不能调用 openRecordChoices()，否则会重新查询津点云业务数据；
 * 返回时只恢复已经保留在 state 和 DOM 中的选择结果。
 */
function returnToRecordChoices() {
  const previewMask = $("previewMask");
  const recordMask = $("recordMask");
  if (!previewMask || !recordMask || !state.recordConfig) return;

  state.fieldCodeIssueRequest?.abort();
  state.fieldCodeIssueRequest = null;
  // 统一走弹窗开关方法：关闭时会恢复焦点与 inert 状态，避免弹窗可见但无法点击。
  showMask("previewMask", false);
  showMask("recordMask", true);
}

/** 缓存字段码首次签发结果，当前页面再次预览同一条数据不再请求后端。 */
function cacheFieldCodePreview(item, recordId, result) {
  if (!item || !recordId) return;
  const code = { ...result, sourceRecordId: String(recordId) };
  const codes = Array.isArray(item.qrCodes) ? item.qrCodes : [];
  const index = codes.findIndex(x => String(x?.sourceRecordId || "") === String(recordId));
  if (index >= 0) codes[index] = { ...codes[index], ...code };
  else codes.push(code);
  item.qrCodes = codes;
}

function slotHasQr(slot) {
  return !!(slot?.querySelector("canvas") || slot?.querySelector("img"));
}

function paintBatchSlot(i, result) {
  const slot = $(`batchQr${i}`);
  if (!slot) return !!(result?.payload || result?.url);
  const url = result?.payload || result?.url;
  if (!url) {
    if (slotHasQr(slot)) return true;
    const loading = result?.errorCode === "QR_LOADING"
      || /加载中/.test(String(result?.errorMessage || ""));
    const message = result?.errorMessage || (loading ? "二维码加载中" : "加载失败");
    slot.innerHTML = loading
      ? `<span class="qr-batch-loading">${esc(message)}</span>`
      : `<span class="qr-batch-error" title="${esc(message)}">失败</span>`;
    return false;
  }
  if (slotHasQr(slot)) return true;
  slot.innerHTML = "";
  new QRCode(slot, {
    text: url,
    width: 92,
    height: 92,
    colorDark: "#111",
    colorLight: "#fff",
    correctLevel: QRCode.CorrectLevel.M
  });
  return true;
}

async function showPreview(item, recordId) {
  stopBatchPreviewPolling();
  state.batchPreviewRequest?.abort();
  state.batchPreviewRequest = null;
  state.preview = item;
  state.batchPreviewRecords = [];
  state.batchPreviewPage = 1;
  state.batchPreviewSelectedIds = new Set();
  state.batchPreviewUrlByRecordId = {};
  state.batchPreviewMetaByRecordId = {};
  $("qrPreviewTitle").textContent = `${item.name} / 二维码预览`;
  $("previewInfo").innerHTML = previewCaptionHtml(item, { recordId });
  $("previewBackButton").hidden = !(item?.generationMode === "field" && recordId && state.recordConfig);
  const localUrl = localPreviewUrl(item, recordId);
  showMask("previewMask");
  if (localUrl) {
    renderSinglePreviewCode(localUrl);
    return;
  }
  if (item?.generationMode === "field" && recordId) {
    state.fieldCodeIssueRequest?.abort();
    const controller = new AbortController();
    state.fieldCodeIssueRequest = controller;
    $("qrCode").innerHTML = '<div class="qr-preview-loading">加载中…</div>';
    try {
      const result = await api.issueFieldCode(item.id, recordId, controller.signal);
      if (state.preview !== item || controller.signal.aborted) return;
      const url = pickPreviewUrl(result);
      if (!url) throw new Error("二维码生成失败");
      cacheFieldCodePreview(item, recordId, result);
      renderSinglePreviewCode(url);
    } catch (e) {
      if (e.name === "AbortError") return;
      $("qrCode").innerHTML = `<div class="qr-preview-loading">${esc(e.message || "二维码生成失败")}</div>`;
      toast(e.message || "二维码生成失败", "error");
    } finally {
      if (state.fieldCodeIssueRequest === controller) state.fieldCodeIssueRequest = null;
    }
    return;
  }
  $("qrCode").innerHTML = '<div class="qr-preview-loading">二维码加载中</div>';
}

function updateBatchPreviewPagination() {
  const records = state.batchPreviewRecords || [];
  const pageSize = state.batchPreviewPageSize || BATCH_PREVIEW_PAGE_SIZE;
  const pageCount = Math.max(1, Math.ceil(records.length / pageSize));
  state.batchPreviewPage = Math.min(Math.max(1, state.batchPreviewPage || 1), pageCount);
  const pager = $("batchPreviewPagination");
  if (!pager) return;
  pager.innerHTML = `<span>第 ${state.batchPreviewPage}/${pageCount} 页</span>
    <button type="button" class="qr-btn qr-soft" data-batch-preview-page="prev" ${state.batchPreviewPage <= 1 ? "disabled" : ""}>上一页</button>
    <button type="button" class="qr-btn qr-soft" data-batch-preview-page="next" ${state.batchPreviewPage >= pageCount ? "disabled" : ""}>下一页</button>`;
  pager.querySelectorAll("[data-batch-preview-page]").forEach(button => {
    button.onclick = () => {
      const nextPage = button.dataset.batchPreviewPage === "next"
        ? state.batchPreviewPage + 1
        : state.batchPreviewPage - 1;
      if (nextPage < 1 || nextPage > pageCount) return;
      state.batchPreviewPage = nextPage;
      renderBatchPreviewPage();
    };
  });
}

function updateBatchPreviewSelectionUI() {
  const records = state.batchPreviewRecords || [];
  const pageSize = state.batchPreviewPageSize || BATCH_PREVIEW_PAGE_SIZE;
  const pageStart = (state.batchPreviewPage - 1) * pageSize;
  const pageRecords = records.slice(pageStart, pageStart + pageSize);
  const selectedIds = state.batchPreviewSelectedIds || new Set();
  document.querySelectorAll(".batch-check").forEach((checkbox, index) => {
    const record = pageRecords[index];
    checkbox.checked = !!record && selectedIds.has(String(record.id));
  });
  const selectedOnPage = pageRecords.filter(record => selectedIds.has(String(record.id))).length;
  const selectAll = $("batchSelectAll");
  if (selectAll) {
    selectAll.checked = records.length > 0 && selectedIds.size === records.length;
    selectAll.indeterminate = selectedIds.size > 0 && selectedIds.size < records.length;
  }
  const progress = $("batchPreviewProgress");
  if (progress) {
    const loaded = Object.keys(state.batchPreviewUrlByRecordId || {}).length;
    progress.textContent = `已加载 ${loaded}/${records.length} 条二维码`;
  }
}

function renderBatchPreviewPage() {
  const item = state.preview;
  const records = state.batchPreviewRecords || [];
  const pageSize = state.batchPreviewPageSize || BATCH_PREVIEW_PAGE_SIZE;
  const pageCount = Math.max(1, Math.ceil(records.length / pageSize));
  state.batchPreviewPage = Math.min(Math.max(1, state.batchPreviewPage || 1), pageCount);
  const pageStart = (state.batchPreviewPage - 1) * pageSize;
  const pageRecords = records.slice(pageStart, pageStart + pageSize);

  $("qrCode").innerHTML = `<div class="qr-batch-grid">${pageRecords.map((record, pageIndex) => {
    const index = pageStart + pageIndex;
    const label = recordLabel(record) || String(record.id || index + 1);
    return `
    <article class="qr-batch-item" data-index="${index}" data-record-id="${esc(record.id)}">
      <label class="qr-batch-check"><input type="checkbox" class="batch-check"> 选择</label>
      <div class="qr-batch-code" id="batchQr${index}"><span class="qr-batch-loading">加载中</span></div>
      <div class="qr-batch-title" title="${esc(label)}">${esc(label)}</div>
      <div class="qr-batch-status" data-batch-status></div>
    </article>`;
  }).join("")}</div>`;

  pageRecords.forEach((record, pageIndex) => {
    const index = pageStart + pageIndex;
    const code = state.batchPreviewMetaByRecordId?.[String(record.id)]
      || localPreviewCode(item, record.id);
    updateBatchCardMeta(index, record, code);
    const url = state.batchPreviewUrlByRecordId?.[String(record.id)]
      || pickPreviewUrl(record, localPreviewUrl(item, record.id));
    if (url) {
      state.batchPreviewUrlByRecordId[String(record.id)] = url;
      paintBatchSlot(index, { payload: url });
    } else {
      paintBatchSlot(index, { errorMessage: "二维码加载中" });
    }
  });

  $("qrCode").querySelectorAll(".batch-check").forEach((checkbox, index) => {
    checkbox.onchange = () => {
      const record = pageRecords[index];
      if (!record) return;
      const id = String(record.id);
      if (checkbox.checked) state.batchPreviewSelectedIds.add(id);
      else state.batchPreviewSelectedIds.delete(id);
      updateBatchPreviewSelectionUI();
    };
  });
  updateBatchPreviewSelectionUI();
  updateBatchPreviewPagination();
  stopBatchPreviewPolling();
  void loadBatchPreviewPageCodes(item, state.batchPreviewPage, pageRecords);
}

function pageStillMissingCodes(item, pageRecords) {
  return pageRecords.some(record => {
    const recordId = String(record.id);
    return !state.batchPreviewUrlByRecordId?.[recordId]
      && !pickPreviewUrl(record, localPreviewUrl(item, record.id));
  });
}

function scheduleBatchPreviewPoll(item, page, pageRecords) {
  stopBatchPreviewPolling();
  if (!item || item.generationMode === "field") return;
  if (!$("previewMask")?.classList.contains("show")) return;
  if (state.preview?.id !== item.id || state.batchPreviewPage !== page) return;
  if (!pageStillMissingCodes(item, pageRecords)) return;
  state.batchPreviewPollTimer = setTimeout(() => {
    state.batchPreviewPollTimer = null;
    if (!$("previewMask")?.classList.contains("show")) return;
    if (state.preview?.id !== item.id || state.batchPreviewPage !== page) return;
    void loadBatchPreviewPageCodes(item, page, pageRecords, { poll: true });
  }, BATCH_PREVIEW_POLL_MS);
}

/**
 * 仅查询当前预览页的本地短码。
 * 入口码「查看单条」已生成的立即绘制；未就绪的保持加载中，并隔几秒再查当前页。
 */
async function loadBatchPreviewPageCodes(item, page, pageRecords, { poll = false } = {}) {
  const missingRecords = pageRecords.filter(record => {
    const recordId = String(record.id);
    return !state.batchPreviewUrlByRecordId?.[recordId]
      && !pickPreviewUrl(record, localPreviewUrl(item, record.id));
  });
  if (!missingRecords.length) {
    stopBatchPreviewPolling();
    return;
  }

  state.batchPreviewRequest?.abort();
  const controller = new AbortController();
  state.batchPreviewRequest = controller;
  try {
    const result = await api.previewBatch(
      item.id,
      missingRecords.map(record => String(record.id)),
      controller.signal
    );
    if (state.batchPreviewRequest !== controller
      || state.preview?.id !== item.id
      || state.batchPreviewPage !== page) {
      return;
    }
    (result?.items || []).forEach(preview => {
      const recordId = String(preview?.recordId || "");
      const url = pickPreviewUrl(preview);
      if (recordId) {
        state.batchPreviewMetaByRecordId[recordId] = preview;
        if (url) state.batchPreviewUrlByRecordId[recordId] = url;
      }
    });
    pageRecords.forEach((record, pageIndex) => {
      const recordId = String(record.id);
      const code = state.batchPreviewMetaByRecordId?.[recordId]
        || localPreviewCode(item, recordId);
      const url = state.batchPreviewUrlByRecordId[recordId]
        || pickPreviewUrl(record, localPreviewUrl(item, record.id));
      const index = (page - 1) * (state.batchPreviewPageSize || BATCH_PREVIEW_PAGE_SIZE) + pageIndex;
      updateBatchCardMeta(index, record, code);
      paintBatchSlot(index, url ? { payload: url } : { errorMessage: "二维码加载中" });
    });
    updateBatchPreviewSelectionUI();
    scheduleBatchPreviewPoll(item, page, pageRecords);
  } catch (e) {
    if (e.name === "AbortError") return;
    if (!poll) toast(e.message || "二维码加载失败", "error");
    scheduleBatchPreviewPoll(item, page, pageRecords);
  } finally {
    if (state.batchPreviewRequest === controller) state.batchPreviewRequest = null;
  }
}

async function showBatchPreview(item, records) {
  stopBatchPreviewPolling();
  state.batchPreviewRequest?.abort();
  state.batchPreviewRequest = null;
  const normalized = records.map(normalizeRecord);
  state.preview = item;
  state.batchPreviewRecords = normalized;
  state.batchPreviewPage = 1;
  state.batchPreviewPageSize = BATCH_PREVIEW_PAGE_SIZE;
  state.batchPreviewSelectedIds = new Set(normalized.map(record => String(record.id)));
  state.batchPreviewUrlByRecordId = {};
  state.batchPreviewMetaByRecordId = {};
  // 显式设置，避免沿用上一次单条预览的「返回」按钮状态
  $("previewBackButton").hidden = !(item && state.recordConfig);
  $("qrPreviewTitle").textContent = `${item.name} / 批量预览`;
  $("previewInfo").innerHTML = previewBatchBarHtml(item, normalized.length);
  $("batchSelectAll").onchange = e => {
    normalized.forEach(record => {
      const id = String(record.id);
      if (e.target.checked) state.batchPreviewSelectedIds.add(id);
      else state.batchPreviewSelectedIds.delete(id);
    });
    updateBatchPreviewSelectionUI();
  };
  showMask("previewMask");
  renderBatchPreviewPage();
}

// === 打印 ===
const PRINT_PAINT_DELAY_MS = 400;

function waitMs(ms) {
  return new Promise(resolve => setTimeout(resolve, ms));
}

function waitForPrintImage(img) {
  const loaded = img.complete
    ? Promise.resolve()
    : new Promise(resolve => {
      img.addEventListener("load", resolve, { once: true });
      img.addEventListener("error", resolve, { once: true });
    });
  return loaded.then(() => {
    if (typeof img.decode !== "function") return;
    return img.decode().catch(() => {});
  });
}

function waitForPrintImages(doc) {
  return Promise.all(Array.from(doc.images || []).map(waitForPrintImage));
}

function waitAnimationFrames(win, frames = 2) {
  return new Promise(resolve => {
    const raf = typeof win?.requestAnimationFrame === "function"
      ? win.requestAnimationFrame.bind(win)
      : requestAnimationFrame;
    const step = left => {
      if (left <= 0) {
        resolve();
        return;
      }
      raf(() => step(left - 1));
    };
    step(frames);
  });
}

async function waitForPrintDocumentReady(printWin) {
  const doc = printWin.document;
  await waitForPrintImages(doc);
  if (doc.fonts?.ready) {
    try { await doc.fonts.ready; } catch {}
  }
  await Promise.race([waitAnimationFrames(printWin, 2), waitMs(2000)]);
  await waitMs(PRINT_PAINT_DELAY_MS);
}

function createQrImageSrc(url, size = 200) {
  if (!url || typeof QRCode === "undefined") return "";
  const staging = document.createElement("div");
  staging.style.cssText = "position:fixed;left:-10000px;top:-10000px;width:0;height:0;overflow:hidden";
  document.body.appendChild(staging);
  try {
    new QRCode(staging, {
      text: url,
      width: size,
      height: size,
      colorDark: "#111",
      colorLight: "#fff",
      correctLevel: QRCode.CorrectLevel.M
    });
    return getQrImageSrc(staging);
  } finally {
    staging.remove();
  }
}

function collectBatchOutputItems() {
  const records = state.batchPreviewRecords || [];
  const selectedIds = state.batchPreviewSelectedIds || new Set();
  const missing = [];
  const items = records
    .filter(record => selectedIds.has(String(record.id)))
    .map(record => {
      const id = String(record.id);
      const rendered = document.querySelector(`.qr-batch-item[data-record-id="${CSS.escape(id)}"]`);
      const url = state.batchPreviewUrlByRecordId?.[id]
        || pickPreviewUrl(record, localPreviewUrl(state.preview, id));
      const src = getQrImageSrc(rendered) || createQrImageSrc(url);
      if (!src) missing.push(record);
      return {
        src,
        label: recordLabel(record) || id,
        sub: state.preview.formName || ""
      };
    });
  return { items, missing };
}

async function printQr() {
  if (!state.preview) return;
  const batchMode = (state.batchPreviewRecords || []).length > 0;
  const { items: printItems, missing } = batchMode
    ? collectBatchOutputItems()
    : { items: [{ src: getQrImageSrc($("qrCode")), label: state.preview.name, sub: purposeLabel(state.preview) }], missing: [] };
  if (missing.length) return toast(`有 ${missing.length} 条二维码加载中，暂时无法打印`, "error");
  if (!printItems.length || !printItems[0].src) return toast("暂无可打印的二维码", "error");
  const printWin = window.open("", "_blank");
  if (!printWin) return toast("浏览器拦截了打印窗口，请允许弹窗后重试", "error");
  printWin.document.write(`<!DOCTYPE html><html><head><title>打印 - ${esc(state.preview.name)}</title><style>@page{size:A4;margin:14mm}body{margin:0;font-family:sans-serif;color:#111}.page{height:calc(297mm - 28mm);display:flex;flex-direction:column;align-items:center;justify-content:center;page-break-after:always}.page:last-child{page-break-after:auto}img{width:68mm;height:68mm;object-fit:contain}.label{text-align:center;margin-top:12px;font-size:16px;font-weight:700}.sub{font-size:12px;color:#777;margin-top:5px}</style></head><body>${printItems.map(x => `<section class="page"><img src="${x.src}" /><div class="label">${esc(x.label)}</div><div class="sub">${esc(x.sub)}</div></section>`).join("")}</body></html>`);
  printWin.document.close();
  try { printWin.focus(); } catch {}
  await waitForPrintDocumentReady(printWin);
  const closeLater = () => { try { if (!printWin.closed) printWin.close(); } catch {} };
  printWin.addEventListener("afterprint", closeLater, { once: true });
  printWin.focus();
  try {
    printWin.print();
  } catch {
    return;
  }
  setTimeout(closeLater, 60000);
}

// === 业务数据选择 ===
const RECORD_PAGE_SIZE = 100;
/** 一键全选翻页熔断，避免大表无限打上游。100 页 × 100 条 = 最多约 1 万条。 */
const MAX_SELECT_ALL_PAGES = 100;

function buildRecordColumns(records = [], fields = []) {
  const recordKeys = [];
  const seenKeys = new Set();
  for (const record of records) {
    for (const key of Object.keys(record || {})) {
      if (key === "id" || seenKeys.has(key)) continue;
      seenKeys.add(key);
      recordKeys.push(key);
    }
  }

  const columns = [];
  const mappedKeys = new Set();
  for (const field of fields) {
    const candidateKeys = [field?.code, field?.id]
      .map(value => String(value ?? "").trim())
      .filter(Boolean);
    const key = candidateKeys.find(candidate => seenKeys.has(candidate));
    if (!key || mappedKeys.has(key)) continue;
    columns.push({
      key,
      label: fieldName(field) || key,
      aliases: candidateKeys
    });
    mappedKeys.add(key);
  }

  for (const key of recordKeys) {
    if (!mappedKeys.has(key)) columns.push({ key, label: key, aliases: [key] });
  }
  return columns;
}

/**
 * 字段码只展示配置中选定的业务字段；没有配置展示字段时保留全字段兼容行为，避免旧配置无法选择数据。
 */
function buildRecordDisplayColumns(item, records = [], fields = []) {
  const columns = buildRecordColumns(records, fields);
  if (item?.generationMode !== "field" || !Array.isArray(item.displayFields) || !item.displayFields.length) {
    return columns;
  }
  const configuredRefs = new Set();
  item.displayFields.forEach(field => {
    if (!field || field.type === "fixed" || field.type === "固定值") return;
    [field.fieldId, field.sourceFieldId, field.sourceFieldName, field.label, field.value]
      .map(value => String(value ?? "").trim())
      .filter(Boolean)
      .forEach(value => configuredRefs.add(value));
  });
  if (!configuredRefs.size) return columns;
  const filtered = columns.filter(column => [column.key, column.label, ...(column.aliases || [])]
    .some(value => configuredRefs.has(String(value ?? "").trim())));
  return filtered.length ? filtered : columns;
}

/** 根据当前配置的展示列填充搜索字段，避免搜索隐藏字段。 */
function renderRecordSearchFields(columns) {
  const select = $("recordSearchField");
  if (!select) return;
  const current = state.recordSearchField;
  const options = columns.map(column => `<option value="${esc(column.key)}">${esc(column.label)}</option>`).join("");
  select.innerHTML = `<option value="">全部展示字段</option>${options}`;
  if (columns.some(column => String(column.key) === String(current))) {
    select.value = current;
  } else {
    state.recordSearchField = "";
    select.value = "";
  }
}

function buildRecordsQuery(item, extras = {}) {
  const formMeta = (state.formsBySystem[item.systemId] || []).find(x => String(x.id) === String(item.formId));
  return {
    systemId: item.systemId,
    definitionId: formMeta?.definitionId || item.definitionId,
    keyword: $("recordKeyword").value.trim(),
    searchField: state.recordSearchField || "",
    page: state.recordPage,
    pageSize: RECORD_PAGE_SIZE,
    ...extras
  };
}

async function loadRecordFields(item) {
  const cacheKey = `${item.systemId}:${item.formId}`;
  if (Object.prototype.hasOwnProperty.call(state.recordFieldsCache, cacheKey)) {
    return state.recordFieldsCache[cacheKey];
  }
  if (state.formFieldsCache[item.formId]) {
    state.recordFieldsCache[cacheKey] = state.formFieldsCache[item.formId];
    return state.recordFieldsCache[cacheKey];
  }
  const formMeta = (state.formsBySystem[item.systemId] || []).find(x => String(x.id) === String(item.formId));
  try {
    const result = await api.fieldsWithMeta(
      item.formId,
      item.systemId,
      formMeta?.definitionId || item.definitionId
    );
    const items = result.items || [];
    state.recordFieldsCache[cacheKey] = items;
    state.formFieldsCache[item.formId] = items;
    return items;
  } catch (e) {
    console.warn("[QRStudio] loadRecordFields", e);
    state.recordFieldsCache[cacheKey] = [];
    return [];
  }
}

/**
 * 对已经完整加载到弹窗的数据做本地筛选。
 * 小数据集不再因为切换搜索字段或输入关键词重复请求津点云。
 */
function filterLoadedRecordChoices() {
  if (!Array.isArray(state.recordAllItems)) return false;
  const keyword = ($("recordKeyword")?.value || "").trim().toLowerCase();
  const field = state.recordSearchField || "";
  const columns = state.recordDisplayColumns || [];
  const matches = state.recordAllItems.filter(record => {
    if (!keyword) return true;
    const values = field
      ? [record[field]]
      : (columns.length ? columns.map(column => record[column.key]) : Object.values(record));
    return values.some(value => formatRecordCell(value).toLowerCase().includes(keyword));
  });
  state.recordItems = matches;
  state.recordTotal = matches.length;
  state.recordPage = 1;

  const rows = $("recordRows");
  if (rows) {
    rows.querySelector(".record-local-empty")?.remove();
    rows.querySelectorAll("tr[data-record-id]").forEach(row => {
      row.hidden = !matches.some(record => String(record.id) === String(row.dataset.recordId));
    });
    if (!matches.length) {
      const columnsCount = (columns.length || 1) + 1 + (state.recordMulti ? 1 : 0);
      rows.insertAdjacentHTML("beforeend", `<tr class="record-local-empty"><td class="qr-empty" colspan="${columnsCount}">暂无可选数据</td></tr>`);
    }
  }
  refreshRecordSelectionUI();
  return true;
}

function clearBoundRecordsForFormChange() {
  state.recordBindToken += 1;
  state.configSelectedRecords = [];
  state.selectedRecords = [];
  state.selectedRecordId = null;
  state.recordItems = [];
  state.recordAllItems = null;
  state.recordTotal = 0;
  state.recordAllTotal = 0;
  state.preview = null;
  state.batchPreviewRecords = [];
  state.batchPreviewUrlByRecordId = {};
  state.batchPreviewMetaByRecordId = {};
  state.batchPreviewSelectedIds = new Set();
  state.batchPreviewRequest?.abort();
  if (state.batchPreviewPollTimer) {
    clearTimeout(state.batchPreviewPollTimer);
    state.batchPreviewPollTimer = null;
  }
  if (needsFormFields()) {
    if ($("sourceField")) $("sourceField").value = "";
    resetFieldRows();
  }
  state.recordRequest?.abort();
  state.recordSelectAllRequest?.abort();
}

async function loadRecordChoices() {
  const item = state.recordConfig;
  if (!item) return false;
  const bindToken = state.recordBindToken;
  const formId = String(item.formId || "");
  state.recordSelectAllToken += 1;
  state.recordSelectAllRequest?.abort();
  state.recordRequest?.abort();
  state.recordRequest = new AbortController();
  const signal = state.recordRequest.signal;
  const rowsEl = $("recordRows");
  if (rowsEl && rowsEl.children.length) {
    rowsEl.innerHTML = '<tr><td class="qr-empty" colspan="8">正在加载…</td></tr>';
  }
  try {
    if (item?.systemId) await ensurePickerForms(item.systemId);
    if (signal.aborted) return false;
    const query = buildRecordsQuery(item);
    const [raw, fields] = await Promise.all([
      api.records(item.formId, query, signal),
      loadRecordFields(item)
    ]);
    if (signal.aborted || bindToken !== state.recordBindToken || String($("editorFormSelect")?.value || "") !== formId) {
      return false;
    }
    const r = asListPayload(raw);
    state.recordItems = r.items;
    state.recordTotal = r.total;
    state.recordAllTotal = r.total;
    state.recordAllItems = !query.keyword && Number(r.total || 0) <= r.items.length ? [...r.items] : null;
    const loadedColumns = buildRecordDisplayColumns(item, r.items, fields);
    // 搜索结果为空时仍保留上一次的表头和字段下拉，避免用户看不到可搜索字段。
    const columns = loadedColumns.length ? loadedColumns : state.recordDisplayColumns;
    if (loadedColumns.length) state.recordDisplayColumns = loadedColumns;
    renderRecordSearchFields(columns);
    const inputType = state.recordMulti ? "checkbox" : "radio";
    const maxPage = Math.max(1, Math.ceil((r.total || 0) / RECORD_PAGE_SIZE));
    if (state.recordPage > maxPage) state.recordPage = maxPage;
    const head = $("recordHead");
    const rows = $("recordRows");
    const summary = $("recordSummary");
    if (head) {
      head.innerHTML = `<tr><th style="width:46px">${state.recordMulti ? '<input type="checkbox" id="recordHeaderCheck" title="全选本页" aria-label="全选本页">' : ""}</th>${columns.map(column => `<th>${esc(column.label)}</th>`).join("")}${state.recordMulti ? '<th style="width:52px;text-align:center">QR</th>' : ""}</tr>`;
    }
    if (rows) {
      rows.innerHTML = r.items.length ? r.items.map(x => {
        const selected = state.recordMulti
          ? state.selectedRecords.some(v => String(v.id) === String(x.id))
          : String(state.selectedRecordId || "") === String(x.id);
        const noPerm = x._canView === false;
        const cells = columns.map((column, idx) => {
          const html = renderRecordCellHtml(x[column.key], x.id, column.key);
          if (idx === 0 && noPerm) {
            return `<td>${html} <span class="qr-tag warn" title="预览/扫码将因无权限失败">无权限</span></td>`;
          }
          return `<td>${html}</td>`;
        }).join("");
        return `<tr style="cursor:pointer" class="${noPerm ? "is-no-perm" : ""}" data-record-id="${esc(x.id)}"><td style="text-align:center"><input type="${inputType}" name="recordChoice" value="${esc(x.id)}" ${selected ? "checked" : ""}></td>${cells}${state.recordMulti ? `<td class="qr-row-icon-cell"><span class="qr-row-icon ${selected ? "show" : ""}" title="该数据已生成二维码"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.4"/><rect x="14" y="3" width="7" height="7" rx="1.4"/><rect x="3" y="14" width="7" height="7" rx="1.4"/><rect x="14" y="14" width="3" height="3" rx=".8"/><path d="M21 14v7h-7M18 18h3"/></svg></span></td>` : ""}</tr>`;
      }).join("") : `<tr><td class="qr-empty" colspan="${columns.length + 1 + (state.recordMulti ? 1 : 0)}">暂无可选数据</td></tr>`;
    }
    if (summary) {
      summary.innerHTML = `<span id="recordSummaryText">${state.recordMulti ? `共 ${r.total} 条，已选 ${state.selectedRecords.length} 条` : `共 ${r.total} 条`} · 第 ${state.recordPage}/${maxPage} 页</span>
      <button type="button" class="qr-btn qr-soft" id="recordPrevBtn" ${state.recordPage <= 1 ? "disabled" : ""}>上一页</button>
      <button type="button" class="qr-btn qr-soft" id="recordNextBtn" ${state.recordPage >= maxPage ? "disabled" : ""}>下一页</button>`;
    }
    const prev = $("recordPrevBtn");
    const next = $("recordNextBtn");
    if (prev) prev.onclick = () => { if (state.recordPage > 1) { state.recordPage -= 1; loadRecordChoices(); } };
    if (next) next.onclick = () => { if (state.recordPage < maxPage) { state.recordPage += 1; loadRecordChoices(); } };
    const selectAllBtn = $("recordSelectAllBtn");
    if (selectAllBtn) {
      selectAllBtn.style.display = state.recordMulti ? "" : "none";
      selectAllBtn.textContent = (r.total || 0) > (r.items?.length || 0) ? "全选全部数据" : "一键全选";
    }
    refreshRecordSelectionUI();
    return true;
  } catch (e) {
    if (e.name === "AbortError") return false;
    if (rowsEl) rowsEl.innerHTML = `<tr><td class="qr-empty" colspan="8">${esc(e.message || "加载失败")}</td></tr>`;
    toast(e.message || "加载业务数据失败");
    return false;
  }
}

function refreshRecordSelectionUI() {
  document.querySelectorAll("#recordRows tr[data-record-id]").forEach(row => {
    const id = String(row.dataset.recordId);
    const selected = state.recordMulti
      ? state.selectedRecords.some(v => String(v.id) === id)
      : String(state.selectedRecordId || "") === id;
    const input = row.querySelector('input[name="recordChoice"]');
    if (input) input.checked = selected;
    row.querySelector(".qr-row-icon")?.classList.toggle("show", selected);
  });
  const header = $("recordHeaderCheck");
  if (header && state.recordMulti) {
    const pageIds = state.recordItems.map(x => String(x.id));
    const selectedCount = pageIds.filter(id => state.selectedRecords.some(v => String(v.id) === id)).length;
    header.checked = pageIds.length > 0 && selectedCount === pageIds.length;
    header.indeterminate = selectedCount > 0 && selectedCount < pageIds.length;
  }
  const text = $("recordSummaryText");
  if (!text) return;
  const maxPage = Math.max(1, Math.ceil((state.recordTotal || 0) / RECORD_PAGE_SIZE));
  text.textContent = state.recordMulti
    ? `共 ${state.recordTotal} 条，已选 ${state.selectedRecords.length} 条 · 第 ${state.recordPage}/${maxPage} 页`
    : `共 ${state.recordTotal} 条 · 第 ${state.recordPage}/${maxPage} 页`;
}

function toggleSelectCurrentPage(checked) {
  const pageIds = new Set(state.recordItems.map(x => String(x.id)));
  if (checked) {
    state.recordItems.forEach(record => {
      if (!state.selectedRecords.some(x => String(x.id) === String(record.id))) {
        state.selectedRecords.push(normalizeRecord(record));
      }
    });
  } else {
    state.selectedRecords = state.selectedRecords.filter(x => !pageIds.has(String(x.id)));
  }
  refreshRecordSelectionUI();
}

function selectAllLoadedRecordsLocally() {
  const all = state.recordItems.map(normalizeRecord);
  state.selectedRecords = all;
  refreshRecordSelectionUI();
  toast(`已全选 ${state.selectedRecords.length} 条业务数据`, "success");
}

async function openRecordChoices(item, options = {}) {
  state.recordConfig = item;
  state.recordPage = 1;
  state.recordMulti = !!options.multi;
  state.recordConfirmMode = options.mode || "preview";
  state.selectedRecordId = null;
  state.selectedRecords = state.recordMulti && state.recordConfirmMode === "bind" ? [...state.configSelectedRecords] : [];
  $("recordTitle").textContent = `选择业务数据 - ${item.name}`;
  $("recordSelectInfo").innerHTML = `所属表单：<b>${esc(item.formName)}</b>${item.sourceFieldName ? `，编码字段：<b>${esc(item.sourceFieldName)}</b>` : ""}${
    state.recordMulti
      ? "，可多选数据并生成独立二维码"
      : ""
  }`;
  $("recordConfirm").textContent = state.recordMulti ? "确定选择" : "确定并预览";
  $("recordSelectAllBtn").style.display = state.recordMulti ? "" : "none";
  $("recordKeyword").value = "";
  state.recordSearchField = "";
  state.recordDisplayColumns = [];
  state.recordItems = [];
  state.recordTotal = 0;
  state.recordAllItems = null;
  state.recordAllTotal = 0;
  $("recordSearchField").value = "";
  $("recordHead").innerHTML = "";
  $("recordRows").innerHTML = '<tr><td class="qr-empty" colspan="8">正在加载…</td></tr>';
  $("recordSummary").innerHTML = '<span id="recordSummaryText">加载中…</span>';
  showMask("recordMask");
  await loadRecordChoices();
}

// === 扫码记录弹窗 ===
function openScanLog(item) {
  state.scanLogConfig = item;
  state.scanLogPage = 1;
  $("scanLogTitle").textContent = `${item.name} / 扫码记录`;
  $("scanKeyword").value = "";
  $("scanResult").value = "";
  $("scanDate").value = "";
  $("scanLogRows").innerHTML = '<tr><td class="qr-table-empty" colspan="6">正在加载扫码记录…</td></tr>';
  $("scanLogSummary").textContent = "加载中…";
  $("scanLogPageNumber").textContent = "- / -";
  showMask("scanLogMask");
  void loadScanLogs();
}

async function loadScanLogs() {
  const item = state.scanLogConfig;
  if (!item) return;
  state.scanLogRequest?.abort();
  state.scanLogRequest = new AbortController();
  const q = {
    keyword: $("scanKeyword").value.trim(),
    result: $("scanResult").value,
    date: $("scanDate").value,
    page: state.scanLogPage,
    pageSize: 5
  };
  try {
    const r = asListPayload(await api.scanLogs(item.id, q, state.scanLogRequest.signal));
    state.scanLogItems = r.items;
    state.scanLogTotal = r.total;
    const pages = Math.max(1, Math.ceil(r.total / 5));
    state.scanLogPage = Math.min(state.scanLogPage, pages);
    const rows = $("scanLogRows");
    if (rows) {
      rows.innerHTML = r.items.length ? r.items.map(s => `<tr><td>${esc(s.user)}</td><td>${esc(s.time)}</td><td><span class="qr-tag ${scanResultClass(s.result)}">${esc(s.result)}</span></td><td>${esc(s.device)}</td><td>${esc(s.ip || "-")}</td><td>${esc(s.note)}</td></tr>`).join("") : '<tr><td class="qr-table-empty" colspan="6">暂无扫码记录</td></tr>';
    }
    if ($("scanLogSummary")) $("scanLogSummary").textContent = `共 ${r.total} 条`;
    if ($("scanLogPageNumber")) $("scanLogPageNumber").textContent = `${state.scanLogPage} / ${pages}`;
    if ($("scanLogPrev")) $("scanLogPrev").disabled = state.scanLogPage <= 1;
    if ($("scanLogNext")) $("scanLogNext").disabled = state.scanLogPage >= pages;
  } catch (e) {
    if (e.name === "AbortError") return;
    const rows = $("scanLogRows");
    if (rows) rows.innerHTML = `<tr><td class="qr-table-empty" colspan="6">${esc(e.message || "加载失败")}</td></tr>`;
  }
}

// === 配置记录弹窗 ===
async function openConfigLog(item) {
  const token = ++state.configLogLoadToken;
  state.configLogRequest?.abort();
  const request = new AbortController();
  state.configLogRequest = request;
  state.configLogConfig = item;
  state.configLogPage = 1;
  $("configLogTitle").textContent = `${item.name} - 配置记录`;
  $("configLogRows").innerHTML = '<tr><td class="qr-table-empty" colspan="4">正在加载配置记录…</td></tr>';
  $("configLogSummary").textContent = "加载中…";
  $("configLogPageNumber").textContent = "- / -";
  $("configLogPrev").disabled = true;
  $("configLogNext").disabled = true;
  showMask("configLogMask");
  try {
    const r = asListPayload(await api.configLogs(item.id, request.signal));
    if (request.signal.aborted || token !== state.configLogLoadToken || String(state.configLogConfig?.id) !== String(item.id)) return;
    state.configLogItems = r.items || [];
    renderConfigLogs();
  } catch (e) {
    if (e.name === "AbortError") return;
    if (token !== state.configLogLoadToken || String(state.configLogConfig?.id) !== String(item.id)) return;
    $("configLogRows").innerHTML = `<tr><td class="qr-table-empty" colspan="4">${esc(e.message || "加载配置记录失败，请重试")}</td></tr>`;
    $("configLogSummary").textContent = "加载失败";
    $("configLogPageNumber").textContent = "- / -";
  } finally {
    if (state.configLogRequest === request) state.configLogRequest = null;
  }
}

function renderConfigLogs() {
  const size = state.configLogPageSize || 5;
  const all = state.configLogItems || [];
  const total = all.length;
  const pages = Math.max(1, Math.ceil(total / size));
  state.configLogPage = Math.min(Math.max(1, state.configLogPage || 1), pages);
  const start = (state.configLogPage - 1) * size;
  const pageItems = all.slice(start, start + size);
  $("configLogRows").innerHTML = pageItems.length
    ? pageItems.map(l => `<tr><td>${esc(l.time)}</td><td><span class="qr-tag blue">${esc(l.action)}</span></td><td>${esc(l.operator)}</td><td class="qr-sub">${esc(l.desc)}</td></tr>`).join("")
    : '<tr><td class="qr-table-empty" colspan="4">暂无配置记录</td></tr>';
  $("configLogSummary").textContent = `共 ${total} 条`;
  $("configLogPageNumber").textContent = `${state.configLogPage} / ${pages}`;
  $("configLogPrev").disabled = state.configLogPage <= 1;
  $("configLogNext").disabled = state.configLogPage >= pages;
}

// === 配置详情 ===
async function loadDetailQrCodeSummary(config) {
  state.detailQrCodeItems = [];
  state.detailQrCodeTotal = 0;
  state.detailQrCodePage = 1;
  state.detailQrCodeError = "";
  state.qrInstanceItems = [];
  state.qrInstanceTotal = null;
  state.qrInstanceLoading = false;
  state.qrInstanceError = "";
  const summary = await qrInstancePager.loadSummary(config.id);
  if (!summary || summary.ignored || String(state.detailConfig?.id) !== String(config.id)) return false;
  state.detailQrCodeTotal = summary.total;
  state.detailQrCodeItems = summary.single ? [summary.single] : [];
  state.detailQrCodeError = summary.error || "";
  return true;
}

function renderDetail() {
  const x = state.detailConfig;
  if (!x) return;
  const viewMode = viewModeLabel(x);
  const formDisplay = x.purpose === "system_entry" || x.purpose === "jump"
    ? '<span class="cell-sub">系统级</span>'
    : esc(x.formName || "-");
  const statusTag = `<span class="qr-tag ${statusTagClass(x)}">${esc(statusLabel(x))}</span>`;
  const singleQrCode = !state.detailQrCodeError
    && state.detailQrCodeTotal === 1
    && state.detailQrCodeItems.length === 1
    ? state.detailQrCodeItems[0]
    : null;
  const detailRows = [
    ["配置名称", esc(x.name)],
    ["所属系统", esc(x.systemName)],
    ["所属表单", formDisplay],
    ["生成方式", esc(labels[x.generationMode] || "-")],
    ["编码类型", "二维码"],
    ["编码值来源字段", esc(x.sourceFieldName || "-")],
    ["用途", esc(purposeLabel(x))],
    viewMode ? ["查看方式", esc(viewMode)] : null,
    x.purpose === "view_single" ? ["绑定数据", `已绑定 ${(x.targetRecords || []).length} 条数据`] : null,
    x.jumpUrl ? ["跳转链接", `<span class="qr-detail-link">${esc(x.jumpUrl)}</span>`] : null,
    ["生成人", esc(x.creatorName || "-")],
    ["创建时间", esc(x.createdAt || "-")],
    ["成功扫码", String(x.successScanCount ?? x.scanCount ?? 0)],
    ["异常扫码", String(x.abnormalScanCount ?? 0)],
    ["扫码总次数", String(x.totalScanCount ?? x.scanCount ?? 0)],
    singleQrCode?.invalidReason ? ["二维码异常原因", esc(singleQrCode.invalidReason)] : null,
    ["状态", statusTag],
    ["失效规则", esc(expiryDisplay(x))],
    ...(x.status === "abnormal" ? [["异常原因", esc(x.abnormalReason || "配置依赖项不可用")]] : []),
    ...(x.status === "disabled" ? [["停用说明", "配置已停用，扫码用户将看到不可用提示"]] : []),
    ...(isConfigExpired(x) ? [["过期说明", "已过有效期，扫码不可用；请修改失效规则后保存"]] : [])
  ].filter(Boolean);
  const total = state.detailQrCodeTotal || 0;
  const showQrCodeInstances = !state.detailQrCodeError && total > 1;
  const countText = state.detailQrCodeError
    ? "二维码实例数量加载失败，可稍后重试"
    : `共 ${total} 个二维码，每个二维码单独统计`;
  $("detailBody").innerHTML = `<div class="qr-detail">${detailRows.map(([k, v]) => `<article><span>${k}</span><strong>${v}</strong></article>`).join("")}</div>
    ${showQrCodeInstances || state.detailQrCodeError ? `<section class="qr-detail-instance-entry"><div><h3>二维码实例</h3><p>${esc(countText)}</p></div>${showQrCodeInstances ? '<button class="qr-btn qr-primary" type="button" data-open-qr-code-instances>查看二维码实例</button>' : ''}</section>` : ""}`;
}

function renderQrCodeInstances() {
  const config = state.detailConfig;
  if (!config) return;
  const codes = state.qrInstanceItems || [];
  const totalKnown = Number.isFinite(state.qrInstanceTotal);
  const total = totalKnown ? state.qrInstanceTotal : 0;
  const pageSize = QR_INSTANCE_PAGE_SIZE;
  const pages = Math.max(1, Math.ceil(total / pageSize));
  const codeRows = state.qrInstanceLoading
    ? '<tr><td class="qr-table-empty" colspan="6">正在加载二维码实例…</td></tr>'
    : state.qrInstanceError
    ? `<tr><td class="qr-table-empty" colspan="6">${esc(state.qrInstanceError)}</td></tr>`
    : (codes.length
      ? codes.map(code => {
        const reason = code.invalidReason ? `<small class="qr-detail-code-reason">${esc(code.invalidReason)}</small>` : "";
        return `<tr>
          <td><div class="qr-detail-code-name"><span>${esc(qrCodeRecordLabel(code))}</span>${reason}</div></td>
          <td><span class="qr-tag ${qrCodeStatusClass(code, config)}">${esc(qrCodeStatusLabel(code, config))}</span></td>
          <td>${esc(code.successScanCount ?? 0)}</td>
          <td>${esc(code.abnormalScanCount ?? 0)}</td>
          <td>${esc(code.totalScanCount ?? 0)}</td>
          <td>${esc(code.lastScannedAt || "-")}</td>
        </tr>`;
      }).join("")
      : '<tr><td class="qr-table-empty" colspan="6">尚未生成二维码实例</td></tr>');
  const pager = totalKnown && total > pageSize ? `<div class="qr-pager"><span>共 ${total} 个二维码</span><div><button class="qr-page-btn" type="button" data-qr-code-page="prev" ${state.detailQrCodePage <= 1 ? "disabled" : ""}>‹</button><span>${state.detailQrCodePage} / ${pages}</span><button class="qr-page-btn" type="button" data-qr-code-page="next" ${state.detailQrCodePage >= pages ? "disabled" : ""}>›</button></div></div>` : "";
  $("qrCodeInstanceBody").innerHTML = `<section class="qr-code-instances"><div class="qr-code-instances-head"><h3>二维码实例</h3><span>每个二维码单独统计</span></div>
      <div class="qr-table-wrap"><table><thead><tr><th>关联数据</th><th>二维码状态</th><th>成功扫码</th><th>异常扫码</th><th>扫码总次数</th><th>最后扫码</th></tr></thead><tbody>${codeRows}</tbody></table></div>${pager}
    </section>`;
}

async function openQrCodeInstances() {
  const config = state.detailConfig;
  if (!config || state.detailQrCodeError || !(state.detailQrCodeTotal > 1)) return;
  state.detailQrCodePage = 1;
  state.qrInstanceItems = [];
  state.qrInstanceTotal = null;
  state.qrInstanceLoading = true;
  state.qrInstanceError = "";
  $("qrCodeInstanceTitle").textContent = `${config.name} / 二维码实例`;
  $("qrCodeInstanceBody").innerHTML = '<div class="qr-detail-loading">正在加载二维码实例…</div>';
  showMask("qrCodeInstanceMask");
  await qrInstancePager.open(config.id);
}

async function showDetail(item) {
  if ($("qrCodeInstanceMask")?.classList.contains("show")) showMask("qrCodeInstanceMask", false);
  $("detailBody").innerHTML = '<div class="qr-detail-loading">正在加载详情…</div>';
  showMask("detailMask");
  try {
    const x = await fetchConfigDetail(item.id, { force: true });
    if (!$("detailMask")?.classList.contains("show")) return;
    state.detailConfig = x;
    const ready = await loadDetailQrCodeSummary(x);
    if (!ready || String(state.detailConfig?.id) !== String(x.id)) return;
    renderDetail();
  } catch (e) {
    $("detailBody").innerHTML = `<div class="qr-detail-loading">${esc(e.message || "加载失败")}</div>`;
    toast(e.message || "加载详情失败", "error");
  }
}

// === 操作分发 ===
async function handleAction(action, item) {
  const isMutationAction = action === "status" || action === "delete";
  if (!item || (isMutationAction && state.actionBusy)) return;
  if (isMutationAction) state.actionBusy = true;
  let holdBusyForConfirm = false;
  try {
    if (action === "detail") return await showDetail(item);
    if (action === "edit") {
      return await openEditor(item);
    }
    if (action === "preview") {
      // 列表接口只返回轻量配置；查看单条数据的绑定记录需从详情接口获取。
      const fullItem = item.purpose === "view_single"
        ? await fetchConfigDetail(item.id, { force: true })
        : item;
      if (fullItem.generationMode === "field") {
        toast("字段码仅用于打印模板，请在表单打印时使用");
        return;
      }
      const records = Array.isArray(fullItem.targetRecords) ? fullItem.targetRecords : [];
      if (records.length) {
        return await showBatchPreview(fullItem, records);
      }
      if (fullItem.purpose === "view_single") {
        // 兼容已生成单个短码但目标数据快照为空的旧配置。
        if (localPreviewUrl(fullItem)) {
          return await showPreview(fullItem);
        }
        toast("当前配置没有已绑定的业务数据", "error");
        return;
      }
      return await showPreview(fullItem);
    }
    if (action === "scanLog") return await openScanLog(item);
    if (action === "configLog") return await openConfigLog(item);
    if (action === "status") {
      holdBusyForConfirm = true;
      return ask(
        item.status === "enabled" ? "停用配置" : "启用配置",
        `确定${item.status === "enabled" ? "停用" : "启用"}"${item.name}"吗？`,
        async () => {
          await api.enable(item.id, item.status !== "enabled", item.version);
          invalidateDetailCache(item.id);
        }
      );
    }
    if (action === "delete") {
      holdBusyForConfirm = true;
      return ask(
        "删除配置",
        `确定要删除"${item.name}"吗？删除后无法恢复。`,
        async () => {
          await api.remove(item.id, item.version);
          invalidateDetailCache(item.id);
        },
        "确认删除",
        true
      );
    }
  } catch (e) {
    toast(e.message || "操作失败", "error");
  } finally {
    if (isMutationAction && !holdBusyForConfirm) state.actionBusy = false;
  }
}

// === 事件绑定 ===
function bind() {
  let timer, recordTimer, scanTimer;
  // 筛选
  $("filterForm").addEventListener("submit", event => {
    event.preventDefault();
    clearTimeout(timer);
    state.page = 1;
    loadList();
  });
  $("filterForm").addEventListener("input", e => {
    if (e.target.name === "generationMode") syncPurposeFilter();
    clearTimeout(timer);
    state.page = 1;
    timer = setTimeout(loadList, e.target.name === "keyword" ? 300 : 0);
  });
  $("filterForm").addEventListener("reset", () => setTimeout(() => {
    state.page = 1;
    invalidateDetailCache();
    $("formFilter").disabled = true;
    $("formFilter").innerHTML = '<option value="">请先选择系统</option>';
    syncPurposeFilter();
    // 重置筛选后同时刷新列表和顶部统计，避免两处数据显示不一致。
    void Promise.all([loadList(), loadStats()]);
  }, 0));
  $("systemFilter").addEventListener("change", async e => {
    await loadForms(e.target.value, "formFilter");
    $("formFilter").firstElementChild.textContent = "全部表单";
  });
  // 编辑弹窗
  $("generationMode").addEventListener("change", handleGenerationModeChange);
  $("expiryPolicy").addEventListener("change", updateExpiry);
  // 系统/表单选择：先弹窗，再异步加载（避免点击无响应）
  $("openSystemFormPicker").onclick = async () => {
    const isField = $("generationMode").value === "field";
    const pickerBody = document.querySelector("#systemFormPickerMask .qr-picker-body");
    if (isField) {
      $("systemFormPickerTitle").textContent = "选择系统和表单";
      $("pickerFormTitle").textContent = "选择表单";
      pickerBody.classList.remove("single-col");
    } else {
      $("systemFormPickerTitle").textContent = "选择系统";
      $("pickerFormTitle").textContent = "选择表单";
      pickerBody.classList.add("single-col");
    }
    if (state.systems?.length) {
      paintPickerSystems($("editorSystem").value || state.systems[0]?.id || "");
    } else {
      $("pickerSystemList").innerHTML = '<div class="qr-picker-loading">正在加载系统…</div>';
    }
    $("pickerFormList").innerHTML = isField
      ? '<div class="qr-picker-loading">正在加载…</div>'
      : "";
    showMask("systemFormPickerMask");
    try {
      await renderSystemFormPicker();
    } catch (e) {
      $("pickerSystemList").innerHTML = pickerFailHtml("系统加载失败", e.message || "请稍后重试", "systems");
      if (isField) {
        $("pickerFormList").innerHTML = pickerFailHtml("表单加载失败", "请先成功加载系统", "systems");
      }
    }
  };
  $("systemFormPickerMask").addEventListener("click", e => {
    const retry = e.target.closest("[data-picker-retry]");
    if (!retry) return;
    e.preventDefault();
    e.stopPropagation();
    const kind = retry.dataset.pickerRetry;
    if (kind === "systems") {
      state.systems = [];
      $("pickerSystemList").innerHTML = '<div class="qr-picker-loading">正在加载系统…</div>';
      void renderSystemFormPicker().catch(err => {
        $("pickerSystemList").innerHTML = pickerFailHtml("系统加载失败", err.message || "请稍后重试", "systems");
      });
      return;
    }
    if (kind === "forms") {
      const systemId = retry.dataset.systemId || $("editorSystem").value;
      void loadPickerFormsPanel(systemId);
    }
  });
  $("pickerSystemList").addEventListener("click", async e => {
    if (e.target.closest("[data-picker-retry]")) return;
    const item = e.target.closest("[data-system-id]");
    if (!item) return;
    document.querySelectorAll("#pickerSystemList .qr-picker-item").forEach(x => x.classList.toggle("active", x === item));
    $("editorSystem").value = item.dataset.systemId;
    $("editorFormSelect").value = "";
    if ($("generationMode").value !== "field") {
      prefetchPickerForms(item.dataset.systemId);
      return;
    }
    await loadPickerFormsPanel(item.dataset.systemId);
  });
  $("pickerFormList").addEventListener("click", e => {
    const item = e.target.closest("[data-form-id]");
    if (!item) return;
    document.querySelectorAll("#pickerFormList .qr-picker-item").forEach(x => x.classList.toggle("active", x === item));
    $("editorFormSelect").value = item.dataset.formId;
    prefetchFields(item.dataset.formId, $("editorSystem").value);
  });
  $("confirmSystemFormPicker").onclick = () => {
    const isField = $("generationMode").value === "field";
    const systemId = $("editorSystem").value;
    if (!systemId) return toast("请选择系统", "error");
    const formId = isField ? $("editorFormSelect").value : "";
    if (isField) {
      const cached = state.formsBySystem?.[systemId];
      if (Array.isArray(cached) && !cached.length) {
        return toast("该系统暂无表单，字段码不可用，请更换系统或改用入口码（系统入口/跳转）", "error");
      }
      if (!formId) return toast("请选择表单", "error");
    }
    if (!isField) $("editorFormSelect").value = "";
    state.pickedSystemName = pickerActiveLabel("pickerSystemList");
    state.pickedFormName = isField ? pickerActiveLabel("pickerFormList") : "";
    showMask("systemFormPickerMask", false);
    updateSystemFormDisplay();
    void applySystemFormSelection(systemId, isField ? formId : "").catch(e => {
      toast(e.message || "加载失败，请稍后重试", "error");
    });
  };
  // 扫码行为点击
  $("entryBehaviorSection").addEventListener("click", e => {
    const b = e.target.closest("[data-purpose]");
    if (b) void updateBehavior(b.dataset.purpose).catch(err => toast(err.message || "操作失败", "error"));
  });
  // 第二步表单选择
  $("retrySourceFieldBtn")?.addEventListener("click", () => {
    const formId = $("editorFormSelect").value;
    if (formId) void loadFields(formId, $("editorSystem").value, { force: true });
  });
  $("retryBehaviorFormsBtn")?.addEventListener("click", () => {
    if ($("editorSystem").value) void loadBehaviorForms($("editorSystem").value);
  });
  $("behaviorFormSelect").addEventListener("change", async e => {
    const nextFormId = String(e.target.value || "");
    const previousFormId = String($("editorFormSelect").value || "");
    if (nextFormId === previousFormId) return;
    const hadRecords = state.configSelectedRecords.length > 0;
    $("editorFormSelect").value = nextFormId;
    clearBoundRecordsForFormChange();
    if (hadRecords) {
      const message = "表单已更换，请重新选择业务数据";
      setFormError(message);
      toast(message, "error");
    }
    if (nextFormId && needsFormFields()) await loadFields(nextFormId);
  });
  $("viewModeSection").addEventListener("click", e => {
    const b = e.target.closest("[data-view-mode]");
    if (b) updateViewMode(b.dataset.viewMode);
  });
  // 添加展示字段（不允许重复已有字段）
  $("addFieldBtn").addEventListener("click", () => {
    const f = nextUnusedDisplayField();
    if (!f) {
      toast(bindableFieldsOf($("editorFormSelect").value).length
        ? "可添加字段已全部加入，不能重复添加"
        : "暂无可绑定字段", "error");
      updateAddFieldBtnState();
      return;
    }
    const displayName = fieldName(f);
    $("fieldRows").appendChild(createFieldRow({
      label: displayName,
      type: "field_name",
      value: displayName,
      sourceFieldId: f.id,
      sourceFieldCode: f.code || null,
      sourceFieldName: displayName
    }, $("fieldRows").children.length));
    refreshDisplayFieldSelects();
  });
  // 说明 ?（展示字段 / 字段码查看）
  document.querySelectorAll(".qr-tip-btn[data-tip-pop]").forEach(btn => {
    btn.addEventListener("click", e => {
      e.preventDefault();
      e.stopPropagation();
      const pop = $(btn.dataset.tipPop);
      if (!pop) return;
      const open = pop.hidden;
      document.querySelectorAll(".qr-tip-pop").forEach(el => {
        el.hidden = true;
      });
      document.querySelectorAll(".qr-tip-btn[data-tip-pop]").forEach(el => {
        el.setAttribute("aria-expanded", "false");
      });
      if (open) {
        pop.hidden = false;
        btn.setAttribute("aria-expanded", "true");
      }
    });
  });
  document.addEventListener("click", e => {
    if (e.target.closest(".qr-tip-btn[data-tip-pop], .qr-tip-pop")) return;
    document.querySelectorAll(".qr-tip-pop").forEach(el => {
      el.hidden = true;
    });
    document.querySelectorAll(".qr-tip-btn[data-tip-pop]").forEach(el => {
      el.setAttribute("aria-expanded", "false");
    });
  });
  // 新建按钮
  $("createButton").onclick = () => openEditor();
  // 步骤导航
  $("nextStep").onclick = () => navigateToStep(state.step + 1);
  $("prevStep").onclick = () => setStep(state.step - 1);
  // 步骤点击
  document.querySelectorAll(".qr-step-dot").forEach(d => {
    d.addEventListener("click", () => navigateToStep(Number(d.dataset.step)));
  });
  // 保存
  $("editorForm").addEventListener("submit", save);
  // 列表操作
  $("configRows").addEventListener("click", e => {
    const b = e.target.closest("[data-action]");
    if (b) handleAction(b.dataset.action, state.items.find(x => x.id === b.dataset.id));
  });
  // 分页
  $("prevPage").onclick = () => { state.page--; loadList(); };
  $("nextPage").onclick = () => { state.page++; loadList(); };
  $("pageNumbers").onclick = e => {
    const btn = e.target.closest("[data-page]");
    if (btn) { state.page = Number(btn.dataset.page); loadList(); }
  };
  $("pageSize").onchange = e => { state.pageSize = Number(e.target.value); state.page = 1; loadList(); };
  // 业务数据选择
  $("recordHead").addEventListener("click", e => {
    const header = e.target.closest("#recordHeaderCheck");
    if (!header || !state.recordMulti) return;
    e.stopPropagation();
    toggleSelectCurrentPage(header.checked);
  });
  $("recordRows").addEventListener("click", e => {
    const assocBtn = e.target.closest(".qr-assoc-tag");
    if (assocBtn) {
      e.preventDefault();
      e.stopPropagation();
      openAssocPopup(assocBtn.dataset.assocRecord, assocBtn.dataset.assocField, assocBtn.dataset.assocIndex);
      return;
    }
    const row = e.target.closest("tr");
    if (!row?.dataset.recordId) return;
    const input = row.querySelector('input[name="recordChoice"]');
    if (!input) return;
    if (state.recordMulti) {
      if (e.target !== input) input.checked = !input.checked;
      const record = state.recordItems.find(x => String(x.id) === String(input.value));
      if (input.checked && record && !state.selectedRecords.some(x => String(x.id) === String(record.id))) {
        state.selectedRecords.push(normalizeRecord(record));
      }
      if (!input.checked) state.selectedRecords = state.selectedRecords.filter(x => String(x.id) !== String(input.value));
      refreshRecordSelectionUI();
    } else {
      input.checked = true;
      state.selectedRecordId = input.value;
      refreshRecordSelectionUI();
    }
  });
  $("recordKeyword").addEventListener("input", () => {
    clearTimeout(recordTimer);
    if (Array.isArray(state.recordAllItems)) {
      filterLoadedRecordChoices();
      return;
    }
    state.recordPage = 1;
    recordTimer = setTimeout(loadRecordChoices, 300);
  });
  $("recordSearchField").addEventListener("change", e => {
    state.recordSearchField = e.target.value || "";
    state.recordPage = 1;
    // 搜索字段只改变本地匹配规则，不应该单独触发津点云查询。
    if (Array.isArray(state.recordAllItems)) filterLoadedRecordChoices();
  });
  $("recordSelectAllBtn").onclick = async () => {
    if (!state.recordMulti || !state.recordConfig) return;
    // 当前结果已全部在本页时，本地全选，不再打查询接口
    if ((state.recordItems?.length || 0) >= (state.recordTotal || 0)) {
      selectAllLoadedRecordsLocally();
      return;
    }
    const btn = $("recordSelectAllBtn");
    if (btn.disabled) return;
    const prevText = btn.textContent;
    const token = ++state.recordSelectAllToken;
    const configKey = `${state.recordConfig.systemId || ""}:${state.recordConfig.formId || ""}:${state.recordConfig.id || ""}`;
    state.recordSelectAllRequest?.abort();
    state.recordSelectAllRequest = new AbortController();
    const signal = state.recordSelectAllRequest.signal;
    btn.disabled = true;
    btn.textContent = "全选中…";
    try {
      const item = state.recordConfig;
      if (item?.systemId) await ensurePickerForms(item.systemId);
      if (token !== state.recordSelectAllToken || signal.aborted) return;
      const selected = [];
      let page = 1;
      let total = Infinity;
      let stoppedByPageGuard = false;
      while (selected.length < total) {
        if (token !== state.recordSelectAllToken || signal.aborted) return;
        btn.textContent = total === Infinity ? `全选中… ${selected.length}` : `全选中… ${selected.length}/${total}`;
        const r = await api.records(item.formId, buildRecordsQuery(item, { page, pageSize: RECORD_PAGE_SIZE }), signal);
        if (token !== state.recordSelectAllToken) return;
        total = Number(r.total) || 0;
        selected.push(...(r.items || []).map(normalizeRecord));
        if (!r.items?.length) break;
        page += 1;
        if (page > MAX_SELECT_ALL_PAGES) {
          stoppedByPageGuard = true;
          break;
        }
      }
      const stillSame = `${state.recordConfig?.systemId || ""}:${state.recordConfig?.formId || ""}:${state.recordConfig?.id || ""}` === configKey;
      if (token !== state.recordSelectAllToken || !stillSame || !$("recordMask")?.classList.contains("show")) return;
      if (String(state.recordConfig?.formId || "") !== String($("editorFormSelect")?.value || "")) return;
      state.selectedRecords = selected;
      refreshRecordSelectionUI();
      if (stoppedByPageGuard) {
        toast("业务数据过多，已停止全选，请缩小筛选范围");
      } else {
        toast(`已全选 ${state.selectedRecords.length} 条业务数据`, "success");
      }
    } catch (e) {
      if (e.name === "AbortError" || token !== state.recordSelectAllToken) return;
      toast(e.message || "全选失败", "error");
    } finally {
      if (token === state.recordSelectAllToken) {
        btn.disabled = false;
        btn.textContent = prevText;
      }
    }
  };
  $("recordConfirm").onclick = async () => {
    try {
      if (state.recordMulti) {
        if (state.selectedRecords.length === 0) return toast("请至少选择一条业务数据", "error");
        showMask("recordMask", false);
        if (state.recordConfirmMode === "bind") {
          if (String(state.recordConfig?.formId || "") !== String($("editorFormSelect")?.value || "")) {
            toast("表单已更换，请重新选择业务数据", "error");
            return;
          }
          state.configSelectedRecords = state.selectedRecords.map(normalizeRecord);
          toast(`已选择 ${state.configSelectedRecords.length} 条业务数据`, "success");
          setStep(3);
          return;
        }
        return await showBatchPreview(state.recordConfig, state.selectedRecords);
      }
      if (!state.selectedRecordId) return toast("请选择一条业务数据", "error");
      showMask("recordMask", false);
      await showPreview(state.recordConfig, state.selectedRecordId);
    } catch (e) {
      toast(e.message || "预览失败", "error");
    }
  };
  // 扫码记录弹窗
  $("scanKeyword").addEventListener("input", () => {
    clearTimeout(scanTimer);
    state.scanLogPage = 1;
    scanTimer = setTimeout(loadScanLogs, 300);
  });
  $("scanResult").addEventListener("change", () => { state.scanLogPage = 1; loadScanLogs(); });
  $("scanDate").addEventListener("change", () => { state.scanLogPage = 1; loadScanLogs(); });
  $("resetScan").onclick = () => {
    clearTimeout(scanTimer);
    $("scanKeyword").value = "";
    $("scanResult").value = "";
    $("scanDate").value = "";
    state.scanLogPage = 1;
    loadScanLogs();
  };
  $("scanLogPrev").onclick = () => { state.scanLogPage--; loadScanLogs(); };
  $("scanLogNext").onclick = () => { state.scanLogPage++; loadScanLogs(); };
  $("configLogPrev").onclick = () => { state.configLogPage--; renderConfigLogs(); };
  $("configLogNext").onclick = () => { state.configLogPage++; renderConfigLogs(); };
  $("detailBody").addEventListener("click", e => {
    if (e.target.closest("[data-open-qr-code-instances]")) void openQrCodeInstances();
  });
  $("qrCodeInstanceBody").addEventListener("click", e => {
    const pageButton = e.target.closest("[data-qr-code-page]");
    if (!pageButton || !state.detailConfig) return;
    const total = Number.isFinite(state.qrInstanceTotal) ? state.qrInstanceTotal : 0;
    const pages = Math.max(1, Math.ceil(total / QR_INSTANCE_PAGE_SIZE));
    const nextPage = pageButton.dataset.qrCodePage === "next"
      ? state.detailQrCodePage + 1
      : state.detailQrCodePage - 1;
    if (nextPage < 1 || nextPage > pages) return;
    void qrInstancePager.goTo(nextPage);
  });
  // 预览弹窗
  $("downloadButton").onclick = async () => {
    const btn = $("downloadButton");
    if (btn.disabled) return;
    const prevText = btn.textContent;
    btn.disabled = true;
    try {
      if ((state.batchPreviewRecords || []).length) {
        if (!window.JSZip) return toast("批量下载依赖未加载", "error");
        btn.textContent = "打包中…";
        const { items: batchItems, missing } = collectBatchOutputItems();
        if (missing.length) return toast(`有 ${missing.length} 条二维码加载中，暂时无法下载`, "error");
        if (!batchItems.length) return toast("暂无可下载的二维码", "error");
        const zip = new JSZip();
        batchItems.forEach((item, i) => {
          const base64 = item.src.split(",")[1] || "";
          const label = (item.label || `二维码-${i + 1}`).replace(/[\\/:*?"<>|]+/g, "-").slice(0, 60);
          if (base64) zip.file(`${label}.png`, base64, { base64: true });
        });
        const blob = await zip.generateAsync({ type: "blob" });
        const url = URL.createObjectURL(blob);
        const a = document.createElement("a");
        a.href = url;
        a.download = `${state.preview.name}-二维码.zip`;
        a.click();
        URL.revokeObjectURL(url);
        return toast(`已打包下载 ${batchItems.length} 个二维码`, "success");
      }
      const canvas = $("qrCode").querySelector("canvas");
      if (!canvas) return toast("暂无可下载的二维码", "error");
      const a = document.createElement("a");
      a.href = canvas.toDataURL("image/png");
      a.download = `${state.preview.name}.png`;
      a.click();
      toast(`"${state.preview.name}"已下载`, "success");
    } catch (e) {
      toast(e.message || "下载失败", "error");
    } finally {
      btn.disabled = false;
      btn.textContent = prevText;
    }
  };
  $("printButton").onclick = () => { printQr().catch(e => toast(e.message || "打印失败", "error")); };
  $("previewBackButton").onclick = returnToRecordChoices;
  // 确认弹窗
  $("confirmButton").onclick = async () => {
    const btn = $("confirmButton");
    if (btn.disabled) return;
    const prevText = btn.textContent;
    btn.disabled = true;
    btn.textContent = "处理中…";
    try {
      const title = $("confirmTitle").textContent || "";
      await confirmAction?.();
      showMask("confirmMask", false);
      const successText = title.includes("删除")
        ? "已删除"
        : (title.includes("停用") ? "已停用" : (title.includes("启用") ? "已启用" : "操作成功"));
      toast(successText, "success");
      await Promise.all([loadList(), loadStats()]);
    } catch (e) {
      toast(e.status === 409 ? "数据已变化，请刷新后重试" : e.message, "error");
    } finally {
      btn.disabled = false;
      btn.textContent = prevText;
    }
  };
  // 通用关闭
  document.addEventListener("click", e => {
    const b = e.target.closest("[data-close]");
    if (b) showMask(b.dataset.close, false);
  });
  // 点击遮罩关闭
  ["editorMask", "confirmMask", "previewMask", "detailMask", "qrCodeInstanceMask", "scanLogMask", "configLogMask", "recordMask", "assocMask", "systemFormPickerMask"].forEach(id => {
    $(id)?.addEventListener("click", e => { if (e.target === $(id)) showMask(id, false); });
  });
}

// === 初始化 ===
/** @type {ReturnType<typeof createHostBridge> | null} */
let hostBridge = null;
/** 防止重复 init / 重复 bootstrap */
let initPromise = null;
let ensureEnteredPromise = null;
let listenersBound = false;
/** 迟到 HOST_AUTH 仅自动重试一次，避免死循环 */
let hostAuthRetryUsed = false;
/** 首次 waitForHostAuth 已超时；晚到的 Token 才允许重新 init */
let hostAuthWaitTimedOut = false;

function showGateMessage(message) {
  state.gated = true;
  state.permissions = new Set();
  $("createButton").hidden = true;
  $("configRows").innerHTML = `<tr><td class="qr-empty" colspan="11">${esc(message)}</td></tr>`;
  $("pageSummary").textContent = "共 0 条";
}

function applyHostAuth(auth) {
  if (!auth?.token) return;
  setAuthIdentity({
    token: auth.token,
    companyId: auth.companyId,
    userId: auth.userId
  });
  installMemoryHost(auth);
}

function clearHostAuthMemory() {
  clearAuthIdentity();
  if (window.QRStudioHost && !window.QRStudioHost.__external) {
    try {
      delete window.QRStudioHost;
    } catch {
      window.QRStudioHost = undefined;
    }
  }
}

/**
 * iframe 内先等宿主 postMessage；顶层页不等待。
 */
async function waitHostAuthIfNeeded() {
  const inIframe = typeof window !== "undefined" && window.parent && window.parent !== window;
  if (!inIframe) return { source: "top-level" };

  if (!hostBridge) {
    hostBridge = createHostBridge({
      allowedOrigins: config.hostAllowedOrigins || [],
      allowDevHostOrigins: config.allowDevHostOrigins !== false,
      onAuth: auth => {
        applyHostAuth(auth);
        // 已进门：只同步内存 Token，不重走 bootstrap
        if (state.authUser && !state.gated) return;
        // 首次握手期间 authUser 尚未建立，不得因此重入；仅超时后的拦截页才用晚到 Token 再进一次门
        if (!shouldRetryInitOnLateHostAuth({
          gated: state.gated,
          hostAuthTimedOut: hostAuthWaitTimedOut,
          retryUsed: hostAuthRetryUsed
        })) {
          return;
        }
        hostAuthRetryUsed = true;
        const pending = initPromise;
        const restart = () => {
          initPromise = null;
          ensureEnteredPromise = null;
          init();
        };
        if (pending) {
          Promise.resolve(pending).finally(restart);
        } else {
          restart();
        }
      },
      onClear: () => {
        clearHostAuthMemory();
        showGateMessage("宿主登录已失效，请从津点云重新进入二维码页面");
      },
      onResume: () => {
        // 页签切回：Token 已在内存，只刷新列表/统计
        if (!state.authUser || state.gated) return;
        void Promise.all([loadList(), loadStats()]).catch(e => {
          console.warn("[QRStudio] resume refresh failed:", e.message || e);
        });
      }
    });
    hostBridge.start();
  }

  const waitMs = Number(config.hostAuthWaitMs);
  const result = await hostBridge.waitForHostAuth(Number.isFinite(waitMs) ? waitMs : 8000);
  if (result?.source === "timeout") hostAuthWaitTimedOut = true;
  return result;
}

/**
 * 进门：先 bootstrap，校验津点云 Token 与入口权限。
 * @returns {Promise<boolean>} false 表示已拦截，勿进业务区
 */
async function ensureEntered() {
  if (ensureEnteredPromise) return ensureEnteredPromise;
  ensureEnteredPromise = (async () => {
    state.gated = false;
    state.authUser = null;

    // 保留已由 postMessage 写入的内存身份；勿在此处 clear 掉宿主 Token
    const token = await resolveToken();
    const local = isLocalFrontend();
    if (!token && !local) {
      showGateMessage("请从津点云进入二维码页面");
      return false;
    }

    try {
      const user = await api.bootstrap();
      state.authUser = user;
      setAuthIdentity({
        token,
        companyId: user?.companyId,
        userId: user?.userId
      });
      return true;
    } catch (e) {
      if (e instanceof ApiError || e?.code) {
        if (e.code === "AUTH_DISABLED") {
          if (token) setAuthIdentity({ token });
          return true;
        }
        if (e.code === "NO_QR_PERMISSION") {
          showGateMessage(e.message || "当前账号无二维码访问权限");
          return false;
        }
        if (e.code === "MISSING_HOST_TOKEN" || e.status === 401) {
          showGateMessage(
            local
              ? "缺少登录 Token。请从津点云进入，或在 config.local.js 配置 localBearerToken / 后端 local-bearer-token"
              : "请从津点云进入二维码页面"
          );
          return false;
        }
        if (e.status === 403) {
          showGateMessage(e.message || "当前账号无二维码访问权限");
          return false;
        }
        if (e.status === 502 || e.code === "CUBE_UPSTREAM_ERROR") {
          showGateMessage(e.message || "无法校验津点云登录，请确认网关可用后重试");
          return false;
        }
      }
      throw e;
    }
  })();
  try {
    return await ensureEnteredPromise;
  } finally {
    // 失败允许重试 init 时重新 bootstrap
    if (!state.authUser && state.gated) {
      ensureEnteredPromise = null;
    }
  }
}

function destroyApp() {
  state.request?.abort();
  state.revalidateRequest?.abort();
  state.revalidateRequest = null;
  state.revalidating = false;
  state.revalidateToken += 1;
  state.recordRequest?.abort();
  state.recordSelectAllRequest?.abort();
  state.scanLogRequest?.abort();
  state.configLogRequest?.abort();
  qrInstancePager.clearAll();
  state.recordSelectAllToken += 1;
  state.statsToken += 1;
  hostBridge?.stop();
  hostBridge = null;
  initPromise = null;
  ensureEnteredPromise = null;
  listenersBound = false;
  hostAuthRetryUsed = false;
  hostAuthWaitTimedOut = false;
  clearHostAuthMemory();
}

async function init(host = {}) {
  if (initPromise) return initPromise;
  initPromise = (async () => {
    try {
      const params = Object.fromEntries(new URLSearchParams(location.search));
      const hostWait = await waitHostAuthIfNeeded();
      if (hostWait?.source === "host" && hostWait.data) {
        applyHostAuth(hostWait.data);
      }

      const entered = await ensureEntered();
      if (!entered) {
        window.QRStudio = { init, destroy: destroyApp };
        return;
      }

      const mockBanner = $("mockBanner");
      if (mockBanner) mockBanner.hidden = !isMockMode();

      const [context, permission] = await Promise.all([
        api.context({ ...params, ...host }),
        api.permissions()
      ]);
      state.context = { ...context, ...host };
      state.permissions = new Set(permission.permissionCodes || []);
      const configuredSystems = await loadConfiguredSystemFilter();
      void loadSystems().catch(e => {
        console.warn("[QRStudio] cube systems prefetch failed:", e.message || e);
      });
      $("createButton").hidden = !state.permissions.has("create");
      if (!listenersBound) {
        bind();
        listenersBound = true;
      }
      const systemId = host.systemId || params.systemId;
      const formId = host.formId || params.formId;
      if (systemId && configuredSystems.some(x => String(x.id) === String(systemId))) {
        $("systemFilter").value = systemId;
        await loadForms(systemId, "formFilter");
        $("formFilter").firstElementChild.textContent = "全部表单";
        if (formId) $("formFilter").value = formId;
      }
      await Promise.all([loadList(), loadStats()]);
      window.QRStudio = { init, destroy: destroyApp };
    } catch (e) {
      $("createButton").hidden = true;
      const hint = e?.code === "TIMEOUT"
        ? "初始化失败：登录校验超时（津点云响应较慢），请稍后重试"
        : `初始化失败：${esc(e.message)}`;
      $("configRows").innerHTML = `<tr><td class="qr-empty" colspan="9">${hint}</td></tr>`;
      initPromise = null;
      ensureEnteredPromise = null;
    }
  })();
  return initPromise;
}
init(window.QRStudioHost || {});
