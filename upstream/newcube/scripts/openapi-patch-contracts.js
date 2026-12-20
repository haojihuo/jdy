#!/usr/bin/env node
/**
 * Patch gateway.v1.json with company-service contracts.v1.json (prefix company-service__).
 * Prefer full: node scripts/openapi-aggregate.js --write
 * Use this when only contracts need merging into an existing gateway snapshot.
 */
const fs = require("node:fs");
const path = require("node:path");

const root = path.join(__dirname, "..");
const gatewayFile = path.join(root, "openapi", "specs", "gateway.v1.json");
const contractsFile = path.join(
  root,
  "services",
  "company-service",
  "openapi",
  "contracts.v1.json"
);
const customersFile = path.join(
  root,
  "services",
  "company-service",
  "openapi",
  "customers.v1.json"
);

function walk(node, fn) {
  if (!node || typeof node !== "object") return;
  if (Array.isArray(node)) {
    node.forEach((item) => walk(item, fn));
    return;
  }
  fn(node);
  Object.keys(node).forEach((k) => walk(node[k], fn));
}

function prefixContracts(spec) {
  const svc = "company-service";
  const out = JSON.parse(JSON.stringify(spec));
  const map = {};
  out.components = out.components || {};
  for (const section of ["schemas", "parameters", "responses"]) {
    const bucket = out.components[section];
    if (!bucket) continue;
    const next = {};
    for (const key of Object.keys(bucket)) {
      const newKey = `${svc}__${key}`;
      next[newKey] = bucket[key];
      map[`#/components/${section}/${key}`] = `#/components/${section}/${newKey}`;
    }
    out.components[section] = next;
  }
  // Shared refs already in gateway under company-service__*
    for (const shared of [
    "HeaderAuthorizationBearer",
    "Unauthorized",
    "ValidationFailed",
    "CompanyNotFound",
    "NotImplementedRemote",
    "ServiceUnavailable",
  ]) {
    map[`#/components/parameters/${shared}`] = `#/components/parameters/${svc}__${shared}`;
    map[`#/components/responses/${shared}`] = `#/components/responses/${svc}__${shared}`;
  }
  walk(out, (obj) => {
    if (typeof obj.$ref === "string" && map[obj.$ref]) obj.$ref = map[obj.$ref];
  });
  return out;
}

function main() {
  const gateway = JSON.parse(fs.readFileSync(gatewayFile, "utf8"));
  const contracts = prefixContracts(JSON.parse(fs.readFileSync(contractsFile, "utf8")));

  gateway.paths = gateway.paths || {};
  for (const [p, item] of Object.entries(contracts.paths || {})) {
    gateway.paths[p] = item;
  }

  gateway.components = gateway.components || {};
  for (const section of Object.keys(contracts.components || {})) {
    gateway.components[section] = gateway.components[section] || {};
    for (const [key, val] of Object.entries(contracts.components[section])) {
      gateway.components[section][key] = val;
    }
  }

  // Sync key customer schemas from customers.v1.json (change-plan + list status fields).
  if (fs.existsSync(customersFile)) {
    const customers = JSON.parse(fs.readFileSync(customersFile, "utf8"));
    const schemas = customers.components?.schemas || {};
    const map = {
      PlatformCustomerChangePlanRequest: "company-service__PlatformCustomerChangePlanRequest",
      PlatformCustomerChangePlanResponse: "company-service__PlatformCustomerChangePlanResponse",
      PlatformCustomerListItem: "company-service__PlatformCustomerListItem",
      PlatformCustomerFollower: "company-service__PlatformCustomerFollower",
      PlatformCustomerFollowUpRequest: "company-service__PlatformCustomerFollowUpRequest",
      PlatformCustomerFollowUp: "company-service__PlatformCustomerFollowUp",
    };
    for (const [src, dst] of Object.entries(map)) {
      if (schemas[src]) {
        gateway.components.schemas = gateway.components.schemas || {};
        const cloned = JSON.parse(JSON.stringify(schemas[src]));
        // leave nested $refs as-is if already absolute company-service; customers file uses local refs
        walk(cloned, (obj) => {
          if (typeof obj.$ref === "string" && obj.$ref.startsWith("#/components/schemas/")) {
            const name = obj.$ref.split("/").pop();
            obj.$ref = `#/components/schemas/company-service__${name}`;
          }
        });
        gateway.components.schemas[dst] = cloned;
      }
    }

    const changePlanPath = gateway.paths["/api/v1/platform/customers/{companyId}/change-plan"];
    const srcDesc =
      customers.paths?.["/api/v1/platform/customers/{companyId}/change-plan"]?.post?.description;
    if (changePlanPath?.post && srcDesc) {
      changePlanPath.post.description = srcDesc;
    }

    const followUpPathKey = "/api/v1/platform/customers/{companyId}/follow-up";
    const srcFollowUp = customers.paths?.[followUpPathKey];
    if (srcFollowUp) {
      const cloned = JSON.parse(JSON.stringify(srcFollowUp));
      walk(cloned, (obj) => {
        if (typeof obj.$ref === "string" && obj.$ref.startsWith("#/components/")) {
          const parts = obj.$ref.split("/");
          const section = parts[2];
          const name = parts[3];
          if (section && name) {
            obj.$ref = `#/components/${section}/company-service__${name}`;
          }
        }
      });
      gateway.paths[followUpPathKey] = cloned;
    }
  }

  gateway["x-tagGroups"] = gateway["x-tagGroups"] || [];
  if (!gateway["x-tagGroups"].some((g) => g.name === "????")) {
    const idx = gateway["x-tagGroups"].findIndex((g) => g.name === "????");
    const group = { name: "????", tags: ["????"] };
    if (idx >= 0) gateway["x-tagGroups"].splice(idx + 1, 0, group);
    else gateway["x-tagGroups"].push(group);
  }

  if (gateway.info?.description && !gateway.info.description.includes("????")) {
    gateway.info.description = gateway.info.description.replace(
      "????????? Tab ??????",
      "????????? Tab ?????????????????????? CRUD?"
    );
  }

  fs.writeFileSync(gatewayFile, `${JSON.stringify(gateway, null, 2)}\n`, "utf8");
  process.stdout.write(`Patched ${path.relative(root, gatewayFile)} with contracts paths.\n`);
}

main();
