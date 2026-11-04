CREATE TABLE IF NOT EXISTS upload_receipts (
    id BIGSERIAL PRIMARY KEY,
    batch_id TEXT NOT NULL,
    library_id BIGINT NOT NULL REFERENCES libraries(id) ON DELETE CASCADE,
    user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    original_filename TEXT NOT NULL,
    stored_filename TEXT,
    relative_path TEXT NOT NULL,
    size_bytes BIGINT NOT NULL DEFAULT 0,
    sha256 TEXT,
    status TEXT NOT NULL DEFAULT 'stored'
        CHECK (status IN ('stored', 'indexed', 'pending', 'failed', 'skipped')),
    model_file_id BIGINT REFERENCES model_files(id) ON DELETE SET NULL,
    error_message TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    indexed_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS upload_receipts_library_path_status_idx
    ON upload_receipts (library_id, relative_path, status, created_at DESC);

CREATE INDEX IF NOT EXISTS upload_receipts_pending_idx
    ON upload_receipts (status, updated_at)
    WHERE status IN ('stored', 'pending');

INSERT INTO settings (key, value)
VALUES
    ('uploads.index_immediately', 'true'::jsonb),
    ('uploads.pending_receipt_retention_days', '14'::jsonb)
ON CONFLICT (key) DO NOTHING;
