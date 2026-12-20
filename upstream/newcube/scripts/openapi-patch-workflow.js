#!/usr/bin/env node
/**
 * 把 workflow-service Layer 1 合入 gateway.v1.json（加前缀 workflow-service__）。
 * 全量聚合 scripts/openapi-aggregate.js --write 因其它服务组件冲突暂不可用时用本脚本。
 */
const fs = require("node:fs");
const path = require("node:path");

const root = path.join(__dirname, "..");
const gatewayFile = path.join(root, "openapi", "specs", "gateway.v1.json");
const specFile = path.join(root, "services", "workflow-service", "openapi", "openapi.v1.json");

function walk(node, fn) {
  if (!node || typeof node !== "object") return;
  if (Array.isArray(node)) {
    node.forEach((item) => walk(item, fn));
    return;
  }
  fn(node);
  Object.keys(node).forEach((k) => walk(node[k], fn));
}

function prefixSpec(spec) {
  const svc = "workflow-service";
  const out = JSON.parse(JSON.stringify(spec));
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
    if (typeof obj.$ref === "string" && map[obj.$ref]) obj.$ref = map[obj.$ref];
  });
  return out;
}

function isWorkflowPath(p) {
  return p.startsWith("/api/v1/approval-flows") || p.startsWith("/api/v1/approval-runtime");
}

function main() {
  const gateway = JSON.parse(fs.readFileSync(gatewayFile, "utf8"));
  const spec = prefixSpec(JSON.parse(fs.readFileSync(specFile, "utf8")));

  gateway.paths = gateway.paths || {};
  for (const p of Object.keys(gateway.paths)) {
    if (isWorkflowPath(p)) delete gateway.paths[p];
  }
  for (const [p, item] of Object.entries(spec.paths || {})) {
    gateway.paths[p] = item;
  }

  for (const section of Object.keys(gateway.components || {})) {
    const bucket = gateway.components[section];
    if (!bucket || typeof bucket !== "object") continue;
    for (const key of Object.keys(bucket)) {
      if (key.startsWith("workflow-service__")) delete bucket[key];
    }
  }

  gateway.components = gateway.components || {};
  for (const section of Object.keys(spec.components || {})) {
    if (section === "securitySchemes") continue;
    gateway.components[section] = gateway.components[section] || {};
    for (const [key, val] of Object.entries(spec.components[section])) {
      gateway.components[section][key] = val;
    }
  }

  gateway["x-tagGroups"] = gateway["x-tagGroups"] || [];
  let systemApp = gateway["x-tagGroups"].find((g) => g.name === "系统应用");
  if (!systemApp) {
    systemApp = { name: "系统应用", tags: [] };
    gateway["x-tagGroups"].push(systemApp);
  }
  const tags = new Set(systemApp.tags || []);
  tags.add("审批流");
  tags.add("审批执行");
  const preferred = ["系统应用", "表单设计器", "审批流", "审批执行"];
  systemApp.tags = preferred.filter((t) => tags.has(t)).concat([...tags].filter((t) => !preferred.includes(t)));

  if (gateway.info?.description && !gateway.info.description.includes("审批执行")) {
    gateway.info.description = gateway.info.description.replace(
      "与「表单设计器」子目录",
      "、「表单设计器」以及「审批流 / 审批执行」",
    );
  }

  fs.writeFileSync(gatewayFile, `${JSON.stringify(gateway, null, 2)}\n`, "utf8");
  process.stdout.write(`Patched ${path.relative(root, gatewayFile)} with workflow-service approval APIs.\n`);
}

main();
