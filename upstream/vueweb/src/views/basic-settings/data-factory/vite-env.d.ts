/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_API_BASE_URL?: string;
  readonly VITE_DEV_API_ORIGIN?: string;
  readonly VITE_COMPANY_ID?: string;
  readonly VITE_DF_APP_ID?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
