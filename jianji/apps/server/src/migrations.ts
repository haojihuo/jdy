export const MIGRATIONS: { version: number; sql: string }[] = [
  {
    version: 1,
    sql: `
CREATE TABLE tenants (
  id text PRIMARY KEY,
  name text NOT NULL,
  webhook_secret text NOT NULL,
  max_concurrency int NOT NULL DEFAULT 2,
  max_queued int NOT NULL DEFAULT 1000,
  rate_limit_per_min int NOT NULL DEFAULT 300,
  disabled boolean NOT NULL DEFAULT false,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE api_keys (
  id text PRIMARY KEY,
  tenant_id text NOT NULL REFERENCES tenants(id),
  key_hash text NOT NULL UNIQUE,
  prefix text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  revoked_at timestamptz
);

CREATE TABLE assets (
  id text PRIMARY KEY,
  tenant_id text NOT NULL REFERENCES tenants(id),
  kind text NOT NULL CHECK (kind IN ('image','video')),
  mime text NOT NULL,
  storage_key text NOT NULL,
  size_bytes bigint NOT NULL,
  sha256 text NOT NULL,
  width int,
  height int,
  duration double precision,
  original_name text,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX assets_tenant_idx ON assets(tenant_id, created_at DESC);

CREATE TABLE templates (
  id text PRIMARY KEY,
  tenant_id text NOT NULL REFERENCES tenants(id),
  name text NOT NULL,
  draft_doc jsonb NOT NULL,
  draft_rev int NOT NULL DEFAULT 1,
  latest_version int,
  sample_asset_id text REFERENCES assets(id),
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  deleted_at timestamptz
);
CREATE INDEX templates_tenant_idx ON templates(tenant_id, updated_at DESC) WHERE deleted_at IS NULL;

CREATE TABLE template_versions (
  template_id text NOT NULL REFERENCES templates(id),
  version int NOT NULL,
  doc jsonb NOT NULL,
  var_schema jsonb NOT NULL,
  engine_version int NOT NULL,
  published_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (template_id, version)
);

CREATE TABLE editor_links (
  id text PRIMARY KEY,
  template_id text NOT NULL REFERENCES templates(id),
  tenant_id text NOT NULL REFERENCES tenants(id),
  link_hash text NOT NULL UNIQUE,
  mode text NOT NULL DEFAULT 'edit' CHECK (mode IN ('edit','view')),
  expires_at timestamptz NOT NULL,
  revoked_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE editor_logins (
  session_hash text PRIMARY KEY,
  link_id text NOT NULL REFERENCES editor_links(id),
  template_id text NOT NULL,
  expires_at timestamptz NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE renders (
  id text PRIMARY KEY,
  tenant_id text NOT NULL REFERENCES tenants(id),
  template_id text NOT NULL REFERENCES templates(id),
  version int,
  preview boolean NOT NULL DEFAULT false,
  doc jsonb NOT NULL,
  input jsonb NOT NULL,
  input_hash text NOT NULL,
  request_hash text,
  idempotency_key text,
  status text NOT NULL CHECK (status IN ('queued','running','succeeded','failed','canceled')),
  priority int NOT NULL DEFAULT 0,
  progress real NOT NULL DEFAULT 0,
  attempts int NOT NULL DEFAULT 0,
  run_after timestamptz NOT NULL DEFAULT now(),
  worker_id text,
  heartbeat_at timestamptz,
  started_at timestamptz,
  finished_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  output_key text,
  output_size bigint,
  output_meta jsonb,
  output_expired boolean NOT NULL DEFAULT false,
  cached boolean NOT NULL DEFAULT false,
  delivery jsonb,
  warnings jsonb NOT NULL DEFAULT '[]',
  error_code text,
  error_message text,
  metadata jsonb,
  callback_url text
);
CREATE UNIQUE INDEX renders_idem_idx ON renders(tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL;
CREATE INDEX renders_queue_idx ON renders(priority DESC, created_at) WHERE status = 'queued';
CREATE INDEX renders_running_idx ON renders(tenant_id) WHERE status = 'running';
CREATE INDEX renders_tenant_idx ON renders(tenant_id, created_at DESC);
CREATE INDEX renders_cache_idx ON renders(input_hash) WHERE status = 'succeeded' AND output_expired = false;

CREATE TABLE webhook_deliveries (
  id text PRIMARY KEY,
  tenant_id text NOT NULL,
  render_id text NOT NULL,
  url text NOT NULL,
  event text NOT NULL,
  payload jsonb NOT NULL,
  status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','delivered','failed')),
  attempts int NOT NULL DEFAULT 0,
  next_attempt_at timestamptz NOT NULL DEFAULT now(),
  last_status int,
  last_error text,
  created_at timestamptz NOT NULL DEFAULT now(),
  delivered_at timestamptz
);
CREATE INDEX webhook_pending_idx ON webhook_deliveries(next_attempt_at) WHERE status = 'pending';
`,
  },
  {
    version: 2,
    sql: `
CREATE INDEX renders_tenant_started_idx ON renders(tenant_id, started_at DESC);
CREATE INDEX renders_queued_tenant_idx ON renders(tenant_id, priority DESC, created_at) WHERE status = 'queued';
`,
  },
  {
    version: 3,
    sql: `
ALTER TABLE assets DROP CONSTRAINT IF EXISTS assets_kind_check;
ALTER TABLE assets ADD CONSTRAINT assets_kind_check CHECK (kind IN ('image','video','audio'));
CREATE INDEX IF NOT EXISTS assets_tenant_kind_idx ON assets(tenant_id, kind, created_at DESC);
`,
  },
  {
    version: 4,
    sql: `
-- 编辑器发布后跳回调用方（return_url 白名单见 EDITOR_RETURN_ORIGINS）
ALTER TABLE editor_links ADD COLUMN IF NOT EXISTS return_url text;
`,
  },
];
