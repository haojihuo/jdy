#!/usr/bin/env node
const fs = require("node:fs");
const path = require("node:path");

const root = process.cwd();
const servicesDir = path.join(root, "services");
const specsDir = path.join(root, "openapi", "specs");
const gatewayFile = path.join(specsDir, "gateway.v1.json");

function fail(msg) {
  process.stderr.write(`${msg}\n`);
  process.exit(1);
}

function args() {
  const set = new Set(process.argv.slice(2));
  return {
    write: set.has("--write"),
    check: set.has("--check"),
  };
}

function readJson(file) {
  try {
    return JSON.parse(fs.readFileSync(file, "utf8"));
  } catch (e) {
    fail(`Invalid JSON: ${file}\n${e.message}`);
  }
}

function supplementalSpecs(mainFile) {
  const dir = path.dirname(mainFile);
  const extras = [];
  if (path.basename(mainFile) !== "openapi.v1.json") return extras;
  for (const name of ["org.v1.json", "menu-perm.v1.json", "customers.v1.json", "contracts.v1.json", "weixin.v1.json"]) {
    const file = path.join(dir, name);
    if (fs.existsSync(file)) extras.push(file);
  }
  return extras;
}

function mergeSpecInto(target, source) {
  target.paths = target.paths || {};
  mergePaths(target.paths, source.paths, "(service supplement)");
  target.components = mergeComponents(target.components || {}, source.components);
  mergeTagGroups(target, source);
}

function loadServiceSpec(file) {
  const spec = readJson(file);
  for (const extra of supplementalSpecs(file)) {
    mergeSpecInto(spec, readJson(extra));
  }
  return spec;
}

function listInputs() {
  if (!fs.existsSync(servicesDir)) fail(`Missing dir: ${servicesDir}`);
  const files = [];
  for (const entry of fs.readdirSync(servicesDir)) {
    if (!entry.endsWith("-service")) continue;
    const specFile = path.join(servicesDir, entry, "openapi", "openapi.v1.json");
    if (fs.existsSync(specFile)) files.push(specFile);
  }
  files.sort();
  if (!files.length) fail("No service specs found at services/*-service/openapi/openapi.v1.json");
  return files;
}

function serviceName(file) {
  const parts = file.split(path.sep);
  const idx = parts.lastIndexOf("services");
  if (idx >= 0 && parts[idx + 1]) return parts[idx + 1];
  return path.basename(path.dirname(file));
}

function clone(x) {
  return JSON.parse(JSON.stringify(x));
}

function walk(node, fn) {
  if (!node || typeof node !== "object") return;
  if (Array.isArray(node)) {
    node.forEach((item) => walk(item, fn));
    return;
  }
  fn(node);
  Object.keys(node).forEach((k) => walk(node[k], fn));
}

function prefixComponents(spec, svc) {
  const out = clone(spec);
  const sections = [
    "schemas",
    "responses",
    "parameters",
    "requestBodies",
    "headers",
    "examples",
    "securitySchemes",
    "links",
    "callbacks",
  ];

  const map = {};
  out.components = out.components || {};
  for (const section of sections) {
    const bucket = out.components[section];
    if (!bucket || typeof bucket !== "object") continue;
    const next = {};
    for (const key of Object.keys(bucket)) {
      const newKey = `${svc}__${key}`;
      next[newKey] = bucket[key];
      map[`#/components/${section}/${key}`] = `#/components/${section}/${newKey}`;
    }
    out.components[section] = next;
  }

  walk(out, (obj) => {
    if (typeof obj.$ref === "string" && map[obj.$ref]) {
      obj.$ref = map[obj.$ref];
    }
  });
  return out;
}

/** Gateway-facing path: Apifox 等工具常只展示 paths，不拼接 servers，故统一为 /api/v1/... */
function normalizeGatewayPath(path) {
  if (path.startsWith("/api/")) return path;
  if (path.startsWith("/v1/")) return `/api${path}`;
  return path;
}

function mergePaths(target, source, svc) {
  const methods = new Set(["get", "post", "put", "patch", "delete", "options", "head", "trace"]);
  for (const p of Object.keys(source || {})) {
    const gatewayPath = normalizeGatewayPath(p);
    const item = source[p];
    if (!target[gatewayPath]) {
      target[gatewayPath] = item;
      continue;
    }
    for (const k of Object.keys(item)) {
      const mk = k.toLowerCase();
      if (methods.has(mk) && target[gatewayPath][mk]) {
        fail(`Path conflict: ${gatewayPath} ${mk.toUpperCase()} while merging ${svc}`);
      }
      if (target[gatewayPath][k] === undefined) target[gatewayPath][k] = item[k];
    }
  }
}

function mergeComponents(target, source) {
  if (!source) return target;
  for (const section of Object.keys(source)) {
    target[section] = target[section] || {};
    for (const key of Object.keys(source[section] || {})) {
      if (target[section][key]) fail(`Component conflict: components.${section}.${key}`);
      target[section][key] = source[section][key];
    }
  }
  return target;
}

/** Apifox / Redocly：x-tagGroups 将 tag 归入目录（如「系统应用」下含「表单设计器」） */
function mergeTagGroups(target, source) {
  const groups = source && source["x-tagGroups"];
  if (!Array.isArray(groups)) return;
  target["x-tagGroups"] = target["x-tagGroups"] || [];
  for (const g of groups) {
    if (!g || typeof g.name !== "string") continue;
    let existing = target["x-tagGroups"].find((x) => x.name === g.name);
    if (!existing) {
      target["x-tagGroups"].push({ name: g.name, tags: [...(g.tags || [])] });
      continue;
    }
    const tagSet = new Set([...(existing.tags || []), ...(g.tags || [])]);
    existing.tags = [...tagSet];
  }
}

/** 网关侧固定目录顺序；与各服务 spec 中的 x-tagGroups 合并 */
function applyGatewayTagGroups(out) {
  const defaults = [
    { name: "认证", tags: ["认证"] },
    { name: "内部组织", tags: ["内部组织"] },
    {
      name: "菜单权限",
      tags: ["企业菜单启用", "管理员权限", "系统访问成员", "员工菜单授权", "套餐额度"],
    },
    { name: "客户管理", tags: ["客户管理"] },
    { name: "合同管理", tags: ["合同管理"] },
    { name: "系统应用", tags: ["系统应用", "表单设计器", "审批流", "审批执行"] },
    { name: "数据工厂", tags: ["数据工厂"] },
    { name: "OSS文件管理", tags: ["OSS文件管理"] },
    { name: "服务间调用", tags: ["服务间调用"] },
  ];
  for (const g of defaults) {
    mergeTagGroups(out, { "x-tagGroups": [g] });
  }
  const systemApp = out["x-tagGroups"]?.find((x) => x.name === "系统应用");
  if (systemApp && Array.isArray(systemApp.tags)) {
    const preferred = ["系统应用", "表单设计器", "审批流", "审批执行"];
    const have = new Set(systemApp.tags);
    systemApp.tags = preferred.filter((t) => have.has(t)).concat(systemApp.tags.filter((t) => !preferred.includes(t)));
  }
  const menuPerm = out["x-tagGroups"]?.find((x) => x.name === "菜单权限");
  if (menuPerm && Array.isArray(menuPerm.tags)) {
    const preferred = ["企业菜单启用", "管理员权限", "系统访问成员", "员工菜单授权", "套餐额度"];
    const have = new Set(menuPerm.tags);
    menuPerm.tags = preferred.filter((t) => have.has(t)).concat(menuPerm.tags.filter((t) => !preferred.includes(t)));
  }
}

function buildGateway() {
  const out = {
    openapi: "3.0.3",
    info: {
      title: "Gateway API",
      version: "1.0.0",
      description:
        "Aggregated OpenAPI spec for gateway-facing APIs. Apifox 目录见 x-tagGroups：「认证」含登录注册改密；「内部组织」含部门/成员/导入导出；「菜单权限」含企业菜单启用/管理员权限/系统访问成员/员工菜单授权/套餐额度；「客户管理」含客户 Tab 汇总与列表；「合同管理」含合同清单与企业合同 CRUD；「系统应用」含栏目/应用 CRUD、「表单设计器」以及「审批流 / 审批执行」；「数据工厂」含卡片额度预检与保存/复制。企业订阅写拦截：当 GET /api/v1/companies/me/subscription 返回 readonly=true（status 为 expired/frozen）时，网关中间件 subscription.write.guard 对租户写请求返回 403，body.code=SUBSCRIPTION_EXPIRED（见 components.responses.SubscriptionExpired）。放行：GET/HEAD/OPTIONS、/api/v1/auth/*、/api/v1/platform/*、本订阅查询接口；平台公司豁免。",
    },
    servers: [{ url: "/", "description": "网关根路径；接口 paths 已含 /api 前缀，便于 Apifox 等工具直接展示完整路径" }],
    paths: {},
    components: {},
  };

  for (const file of listInputs()) {
    const svc = serviceName(file);
    const spec = loadServiceSpec(file);
    if (!spec.openapi || typeof spec.paths !== "object") fail(`Invalid spec shape: ${file}`);
    mergeTagGroups(out, spec);
    const normalized = prefixComponents(spec, svc);
    mergePaths(out.paths, normalized.paths, svc);
    out.components = mergeComponents(out.components, normalized.components);
  }

  applyGatewayTagGroups(out);
  return out;
}

function stable(v) {
  return `${JSON.stringify(v, null, 2)}\n`;
}

function main() {
  const a = args();
  if (!a.write && !a.check) {
    process.stdout.write("Usage: node scripts/openapi-aggregate.js --write|--check\n");
    process.exit(0);
  }
  const out = stable(buildGateway());

  if (a.write) {
    fs.mkdirSync(specsDir, { recursive: true });
    fs.writeFileSync(gatewayFile, out, "utf8");
    process.stdout.write(`Wrote ${path.relative(root, gatewayFile)}\n`);
    return;
  }

  if (!fs.existsSync(gatewayFile)) fail(`Missing ${path.relative(root, gatewayFile)}; run with --write first.`);
  const now = fs.readFileSync(gatewayFile, "utf8");
  if (now !== out) fail(`Out of date: ${path.relative(root, gatewayFile)}. Run --write.`);
  process.stdout.write("OK\n");
}

main();

