CREATE TABLE IF NOT EXISTS trash_items (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    library_id BIGINT NOT NULL REFERENCES libraries(id) ON DELETE CASCADE,
    item_type VARCHAR(32) NOT NULL CHECK (item_type IN ('model','category','file')),
    model_id BIGINT REFERENCES models(id) ON DELETE SET NULL,
    category_id BIGINT REFERENCES categories(id) ON DELETE SET NULL,
    model_file_id BIGINT REFERENCES model_files(id) ON DELETE SET NULL,
    original_relative_path TEXT NOT NULL,
    trash_path TEXT NOT NULL DEFAULT '',
    original_name VARCHAR(500) NOT NULL,
    metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
    status VARCHAR(24) NOT NULL DEFAULT 'active' CHECK (status IN ('active','restored','purged','failed')),
    deleted_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    deleted_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    restored_at TIMESTAMPTZ,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS trash_items_status_deleted_idx ON trash_items (status, deleted_at DESC);
CREATE INDEX IF NOT EXISTS trash_items_library_idx ON trash_items (library_id, status);

INSERT INTO settings (key, value)
VALUES
    ('libraries.default_type', '"managed"'::jsonb),
    ('libraries.default_scan_interval_minutes', '60'::jsonb),
    ('uploads.model_max_mb', '512'::jsonb),
    ('uploads.package_max_mb', '2048'::jsonb),
    ('file_manager.default_view', '"list"'::jsonb),
    ('file_manager.confirm_moves', 'true'::jsonb),
    ('viewer.auto_rotate', 'false'::jsonb),
    ('previews.generate_automatically', 'true'::jsonb),
    ('trash.retention_days', '30'::jsonb)
ON CONFLICT (key) DO NOTHING;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'trash_items_set_updated_at') THEN
        CREATE TRIGGER trash_items_set_updated_at
        BEFORE UPDATE ON trash_items
        FOR EACH ROW EXECUTE FUNCTION set_updated_at();
    END IF;
END $$;
