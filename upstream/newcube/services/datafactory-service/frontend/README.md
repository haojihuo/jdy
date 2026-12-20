# Frozen (deprecated)

This folder is a leftover standalone Vite SPA. It is **not** the product UI.

## Rules

- Do **not** add features, fix bugs, or sync with vueweb in this directory.
- Do **not** use `npm run dev` / `npm run build` as the official workflow.
- **Product UI:** `vueweb/src/views/basic-settings/data-factory` (cloud platform: Basic settings → Data factory).
- **API:** still this Laravel service, proxied by `backend` at `/api/v1/data-factory/*`. Unrelated to this folder.
- Standalone `http://<host>:9110/data-factory/` is historical only. **Stop rebuilding it.**
- After nobody uses that URL, delete this directory and the nginx `location ^~ /data-factory/` block.

**Exception:** security fixes only, with an explicit reason.

## Old workflow (do not follow)

`npm install` → `npm run dev` (Vite :5173, `/api` proxied to 9110) or `npm run build` into `../public/data-factory`.
