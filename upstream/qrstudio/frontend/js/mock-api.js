/**
 * 前端本地 Mock：不打真实后端。
 * 在 config.local.js 设 useMock: true 启用；改回 false（或不写）即连真实 API。
 */

const now = () => new Date().toISOString().slice(0, 19).replace("T", " ");

const MOCK_SYSTEM = { id: "sys-demo", name: "演示系统" };
const MOCK_FORM = {
  id: "form-demo",
  name: "产品档案",
  definitionId: "def-demo",
  status: "enabled"
};

const MOCK_FIELDS = [
  { id: "f-select1", code: "select_1", name: "下拉框1", controlType: "select", qrSupported: true, status: "enabled" },
  { id: "f-product-code", code: "product_code", name: "产品编码", controlType: "text", qrSupported: true, status: "enabled" },
  { id: "f-product-mark", code: "product_mark", name: "产品编码标识号", controlType: "text", qrSupported: true, status: "enabled" },
  { id: "f-spec", code: "spec_model", name: "规格型号", controlType: "text", qrSupported: true, status: "enabled" },
  { id: "f-product-name", code: "product_name", name: "产品名称", controlType: "text", qrSupported: true, status: "enabled" },
  { id: "f-cost", code: "cost_price", name: "成本单价.元", controlType: "number", qrSupported: true, status: "enabled", displayPath: "成本单价.元" },
  { id: "f-divider", code: "", name: "分隔线", controlType: "divider", qrSupported: false, status: "disabled" }
];

function clone(value) {
  return JSON.parse(JSON.stringify(value));
}

function page(items, query = {}) {
  const pageNum = Math.max(1, Number(query.page) || 1);
  const pageSize = Math.max(1, Number(query.pageSize) || 10);
  let list = items.slice();
  const keyword = String(query.keyword || "").trim();
  if (keyword) {
    list = list.filter(item => String(item.name || "").includes(keyword));
  }
  if (query.status) {
    list = list.filter(item => item.status === query.status);
  }
  if (query.generationMode) {
    list = list.filter(item => item.generationMode === query.generationMode);
  }
  if (query.systemId) {
    list = list.filter(item => String(item.systemId) === String(query.systemId));
  }
  if (query.formId) {
    list = list.filter(item => String(item.formId) === String(query.formId));
  }
  const start = (pageNum - 1) * pageSize;
  return {
    items: list.slice(start, start + pageSize).map(clone),
    total: list.length,
    page: pageNum,
    pageSize
  };
}

function seedConfig() {
  return {
    id: "1",
    name: "产品字段码（Mock）",
    systemId: MOCK_SYSTEM.id,
    systemName: MOCK_SYSTEM.name,
    formId: MOCK_FORM.id,
    formName: MOCK_FORM.name,
    generationMode: "field",
    purpose: "view_list",
    sourceFieldId: "f-product-code",
    sourceFieldCode: "product_code",
    sourceFieldName: "产品编码",
    status: "enabled",
    version: 1,
    createdAt: now(),
    updatedAt: now(),
    successScanCount: 3,
    abnormalScanCount: 0,
    totalScanCount: 3,
    scanCount: 3,
    expiryPolicy: "form_disabled",
    expiresAt: null,
    jumpUrl: "",
    displayFields: [
      { label: "下拉框1", type: "field_name", value: "下拉框1", sourceFieldId: "f-select1", sourceFieldCode: "select_1", sourceFieldName: "下拉框1" },
      { label: "产品编码", type: "field_name", value: "产品编码", sourceFieldId: "f-product-code", sourceFieldCode: "product_code", sourceFieldName: "产品编码" },
      { label: "产品编码标识号", type: "field_name", value: "产品编码标识号", sourceFieldId: "f-product-mark", sourceFieldCode: "product_mark", sourceFieldName: "产品编码标识号" },
      { label: "规格型号", type: "field_name", value: "规格型号", sourceFieldId: "f-spec", sourceFieldCode: "spec_model", sourceFieldName: "规格型号" },
      { label: "产品名称", type: "field_name", value: "产品名称", sourceFieldId: "f-product-name", sourceFieldCode: "product_name", sourceFieldName: "产品名称" },
      { label: "成本单价.元", type: "field_name", value: "成本单价.元", sourceFieldId: "f-cost", sourceFieldCode: "cost_price", sourceFieldName: "成本单价.元" }
    ],
    qrCodes: [],
    targetRecords: []
  };
}

let configs = [seedConfig()];
let nextId = 2;

function findConfig(id) {
  return configs.find(item => String(item.id) === String(id));
}

function listItem(config) {
  const {
    displayFields,
    qrCodes,
    targetRecords,
    ...rest
  } = config;
  return clone(rest);
}

function delay(ms = 80) {
  return new Promise(resolve => setTimeout(resolve, ms));
}

export const mockApi = {
  async bootstrap() {
    await delay();
    return { userId: 1, companyId: 1, username: "mock-user", companyName: "Mock 公司" };
  },
  async me() {
    return this.bootstrap();
  },
  async logout() {
    await delay(30);
    return null;
  },
  async context() {
    await delay();
    return { source: "mock", systemId: "", formId: "" };
  },
  async permissions() {
    await delay();
    return { permissionCodes: ["create", "edit", "delete", "enable", "view"] };
  },
  async systems() {
    await delay();
    return { items: [clone(MOCK_SYSTEM)], total: 1 };
  },
  async forms() {
    await delay();
    return { items: [clone(MOCK_FORM)], total: 1 };
  },
  async configuredSystems() {
    return this.systems();
  },
  async configuredForms() {
    return this.forms();
  },
  async fields() {
    await delay();
    return { items: clone(MOCK_FIELDS), total: MOCK_FIELDS.length };
  },
  async fieldsWithMeta(formId, systemId, definitionId) {
    return this.fields(formId, systemId, definitionId);
  },
  async records() {
    await delay();
    return {
      items: [
        {
          id: "rec-1",
          product_code: "P-1001",
          product_name: "演示产品 A",
          spec_model: "M-01",
          select_1: "选项一",
          product_mark: "MARK-1",
          cost_price: "12.5"
        },
        {
          id: "rec-2",
          product_code: "P-1002",
          product_name: "演示产品 B",
          spec_model: "M-02",
          select_1: "选项二",
          product_mark: "MARK-2",
          cost_price: "28"
        }
      ],
      total: 2
    };
  },
  async list(query) {
    await delay();
    return page(configs.map(listItem), query);
  },
  async revalidate(ids) {
    await delay();
    const idSet = new Set((ids || []).map(String));
    return {
      items: configs.filter(item => idSet.has(String(item.id))).map(item => ({
        id: item.id,
        status: item.status,
        version: item.version,
        abnormalReason: item.abnormalReason || null
      })),
      total: idSet.size
    };
  },
  async stats() {
    await delay();
    const enabled = configs.filter(item => item.status === "enabled").length;
    const success = configs.reduce((sum, item) => sum + (item.successScanCount || 0), 0);
    const abnormal = configs.reduce((sum, item) => sum + (item.abnormalScanCount || 0), 0);
    return {
      total: configs.length,
      enabled,
      successScanCount: success,
      abnormalScanCount: abnormal,
      totalScanCount: success + abnormal
    };
  },
  async validate() {
    await delay();
    return { duplicate: null, errors: [], sameName: null };
  },
  async detail(id) {
    await delay();
    const item = findConfig(id);
    if (!item) {
      const err = new Error("配置不存在");
      err.status = 404;
      err.code = "NOT_FOUND";
      throw err;
    }
    return clone(item);
  },
  async create(body) {
    await delay(120);
    const item = {
      ...clone(body || {}),
      id: String(nextId++),
      systemName: body?.systemName || MOCK_SYSTEM.name,
      formName: body?.formName || MOCK_FORM.name,
      status: "disabled",
      version: 1,
      createdAt: now(),
      updatedAt: now(),
      successScanCount: 0,
      abnormalScanCount: 0,
      totalScanCount: 0,
      scanCount: 0,
      displayFields: Array.isArray(body?.displayFields) ? clone(body.displayFields) : [],
      qrCodes: [],
      targetRecords: []
    };
    if (!item.systemId) item.systemId = MOCK_SYSTEM.id;
    if (!item.formId) item.formId = MOCK_FORM.id;
    configs.unshift(item);
    return clone(item);
  },
  async update(id, body) {
    await delay(120);
    const item = findConfig(id);
    if (!item) {
      const err = new Error("配置不存在");
      err.status = 404;
      throw err;
    }
    Object.assign(item, clone(body || {}), {
      id: item.id,
      version: (item.version || 1) + 1,
      updatedAt: now(),
      systemName: body?.systemName || item.systemName,
      formName: body?.formName || item.formName,
      displayFields: Array.isArray(body?.displayFields) ? clone(body.displayFields) : item.displayFields
    });
    return clone(item);
  },
  async remove(id) {
    await delay();
    configs = configs.filter(item => String(item.id) !== String(id));
    return null;
  },
  async enable(id, on) {
    await delay();
    const item = findConfig(id);
    if (!item) {
      const err = new Error("配置不存在");
      err.status = 404;
      throw err;
    }
    item.status = on ? "enabled" : "disabled";
    item.version = (item.version || 1) + 1;
    item.updatedAt = now();
    return clone(item);
  },
  async preview(id) {
    await delay();
    const item = await this.detail(id);
    return {
      ...item,
      previewUrl: "https://example.com/q/mock-preview",
      shortCode: "mock-preview"
    };
  },
  async issueFieldCode() {
    await delay();
    return { shortCode: "mock-code", url: "https://example.com/q/mock-code" };
  },
  async issueFieldCodes(_id, recordIds = []) {
    await delay();
    return {
      items: (recordIds || []).map((recordId, index) => ({
        recordId,
        shortCode: `mock-${index + 1}`,
        url: `https://example.com/q/mock-${index + 1}`
      }))
    };
  },
  async previewBatch(id, recordIds = []) {
    return this.issueFieldCodes(id, recordIds);
  },
  async qrCodeInstances(id, query = {}) {
    await delay();
    const item = findConfig(id);
    return page(Array.isArray(item?.qrCodes) ? item.qrCodes : [], query);
  },
  async scanLogs() {
    await delay();
    return {
      items: [
        {
          id: "scan-1",
          user: "匿名用户",
          time: now(),
          result: "成功",
          device: "微信浏览器",
          ip: "192.168.1.88",
          note: ""
        }
      ],
      total: 1
    };
  },
  async configLogs() {
    await delay();
    return {
      items: [
        { id: "log-1", action: "create", operatorName: "mock-user", createdAt: now(), detail: "Mock 创建配置" }
      ],
      total: 1
    };
  }
};
