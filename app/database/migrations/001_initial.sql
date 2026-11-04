CREATE EXTENSION IF NOT EXISTS pgcrypto;

CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(64) PRIMARY KEY,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS users (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    email VARCHAR(320) NOT NULL,
    display_name VARCHAR(160) NOT NULL,
    password_hash TEXT NOT NULL,
    role VARCHAR(32) NOT NULL DEFAULT 'member' CHECK (role IN ('owner', 'admin', 'member', 'viewer')),
    active BOOLEAN NOT NULL DEFAULT TRUE,
    last_login_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE UNIQUE INDEX IF NOT EXISTS users_email_lower_unique ON users (LOWER(email));

CREATE TABLE IF NOT EXISTS settings (
    key VARCHAR(190) PRIMARY KEY,
    value JSONB NOT NULL DEFAULT '{}'::jsonb,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS libraries (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    name VARCHAR(190) NOT NULL,
    root_path TEXT NOT NULL,
    mode VARCHAR(32) NOT NULL DEFAULT 'read_only' CHECK (mode IN ('read_only', 'managed', 'imported')),
    scan_enabled BOOLEAN NOT NULL DEFAULT TRUE,
    scan_interval_minutes INTEGER NOT NULL DEFAULT 60 CHECK (scan_interval_minutes BETWEEN 5 AND 10080),
    last_scanned_at TIMESTAMPTZ,
    scan_requested_at TIMESTAMPTZ,
    external_source VARCHAR(64),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE UNIQUE INDEX IF NOT EXISTS libraries_root_path_unique ON libraries (root_path);

CREATE TABLE IF NOT EXISTS models (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    library_id BIGINT NOT NULL REFERENCES libraries(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    slug VARCHAR(255) NOT NULL,
    relative_path TEXT NOT NULL,
    description TEXT,
    notes TEXT,
    creator_name VARCHAR(255),
    license_identifier VARCHAR(255),
    source_url TEXT,
    preview_file_id BIGINT,
    external_source VARCHAR(64),
    external_id VARCHAR(255),
    external_metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
    imported_at TIMESTAMPTZ,
    missing_at TIMESTAMPTZ,
    last_seen_scan_id BIGINT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (library_id, relative_path)
);
CREATE INDEX IF NOT EXISTS models_name_idx ON models (LOWER(name));
CREATE INDEX IF NOT EXISTS models_external_idx ON models (external_source, external_id);

CREATE TABLE IF NOT EXISTS model_files (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    model_id BIGINT NOT NULL REFERENCES models(id) ON DELETE CASCADE,
    relative_path TEXT NOT NULL,
    filename VARCHAR(500) NOT NULL,
    extension VARCHAR(32),
    media_type VARCHAR(190),
    size_bytes BIGINT NOT NULL DEFAULT 0,
    sha256 CHAR(64),
    source_sha512 CHAR(128),
    modified_at TIMESTAMPTZ,
    is_preview BOOLEAN NOT NULL DEFAULT FALSE,
    is_primary BOOLEAN NOT NULL DEFAULT FALSE,
    external_source VARCHAR(64),
    external_id VARCHAR(255),
    external_metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
    missing_at TIMESTAMPTZ,
    last_seen_scan_id BIGINT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (model_id, relative_path)
);
CREATE INDEX IF NOT EXISTS model_files_sha256_idx ON model_files (sha256) WHERE sha256 IS NOT NULL;
CREATE INDEX IF NOT EXISTS model_files_extension_idx ON model_files (extension);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'models_preview_file_fk'
    ) THEN
        ALTER TABLE models
            ADD CONSTRAINT models_preview_file_fk
            FOREIGN KEY (preview_file_id) REFERENCES model_files(id) ON DELETE SET NULL;
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS tags (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(120) NOT NULL UNIQUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS model_tags (
    model_id BIGINT NOT NULL REFERENCES models(id) ON DELETE CASCADE,
    tag_id BIGINT NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
    PRIMARY KEY (model_id, tag_id)
);

CREATE TABLE IF NOT EXISTS collections (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    parent_id BIGINT REFERENCES collections(id) ON DELETE SET NULL,
    name VARCHAR(190) NOT NULL,
    description TEXT,
    external_source VARCHAR(64),
    external_id VARCHAR(255),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS collection_models (
    collection_id BIGINT NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
    model_id BIGINT NOT NULL REFERENCES models(id) ON DELETE CASCADE,
    PRIMARY KEY (collection_id, model_id)
);

CREATE TABLE IF NOT EXISTS scan_runs (
    id BIGSERIAL PRIMARY KEY,
    library_id BIGINT NOT NULL REFERENCES libraries(id) ON DELETE CASCADE,
    status VARCHAR(32) NOT NULL DEFAULT 'running' CHECK (status IN ('queued', 'running', 'completed', 'completed_with_warnings', 'failed')),
    files_seen INTEGER NOT NULL DEFAULT 0,
    models_seen INTEGER NOT NULL DEFAULT 0,
    files_added INTEGER NOT NULL DEFAULT 0,
    files_updated INTEGER NOT NULL DEFAULT 0,
    files_missing INTEGER NOT NULL DEFAULT 0,
    warnings JSONB NOT NULL DEFAULT '[]'::jsonb,
    error_message TEXT,
    started_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    completed_at TIMESTAMPTZ
);

CREATE TABLE IF NOT EXISTS import_runs (
    id BIGSERIAL PRIMARY KEY,
    source_type VARCHAR(64) NOT NULL,
    source_label VARCHAR(255),
    status VARCHAR(32) NOT NULL DEFAULT 'queued',
    summary JSONB NOT NULL DEFAULT '{}'::jsonb,
    error_message TEXT,
    started_at TIMESTAMPTZ,
    completed_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    action VARCHAR(190) NOT NULL,
    entity_type VARCHAR(64),
    entity_id BIGINT,
    details TEXT,
    metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
    ip_address INET,
    user_agent VARCHAR(500),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS audit_log_created_at_idx ON audit_log (created_at DESC);

CREATE OR REPLACE FUNCTION set_updated_at() RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DO $$
DECLARE
    table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY['users', 'libraries', 'models', 'model_files', 'collections'] LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_trigger WHERE tgname = table_name || '_set_updated_at'
        ) THEN
            EXECUTE format(
                'CREATE TRIGGER %I BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()',
                table_name || '_set_updated_at', table_name
            );
        END IF;
    END LOOP;
END $$;
