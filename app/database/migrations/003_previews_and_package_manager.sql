ALTER TABLE models ADD COLUMN IF NOT EXISTS generated_preview_status VARCHAR(32) NOT NULL DEFAULT 'pending';
ALTER TABLE models ADD COLUMN IF NOT EXISTS generated_preview_error TEXT;
ALTER TABLE models ADD COLUMN IF NOT EXISTS generated_preview_source_sha256 CHAR(64);
ALTER TABLE models ADD COLUMN IF NOT EXISTS generated_preview_updated_at TIMESTAMPTZ;
ALTER TABLE models ADD COLUMN IF NOT EXISTS geometry_stats JSONB NOT NULL DEFAULT '{}'::jsonb;

CREATE TABLE IF NOT EXISTS package_uploads (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    original_name VARCHAR(500) NOT NULL,
    stored_path TEXT NOT NULL,
    package_version VARCHAR(64),
    status VARCHAR(32) NOT NULL DEFAULT 'uploaded' CHECK (status IN ('uploaded','validating','validated','queued','installing','installed','failed','rejected')),
    size_bytes BIGINT NOT NULL DEFAULT 0,
    sha256 CHAR(64),
    metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
    error_message TEXT,
    uploaded_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    uploaded_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    validated_at TIMESTAMPTZ,
    installed_at TIMESTAMPTZ,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS package_uploads_status_idx ON package_uploads (status, uploaded_at DESC);
CREATE INDEX IF NOT EXISTS package_uploads_version_idx ON package_uploads (package_version);

UPDATE libraries SET scan_requested_at = NOW() WHERE scan_enabled = TRUE;
