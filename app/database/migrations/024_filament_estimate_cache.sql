CREATE TABLE IF NOT EXISTS filament_estimate_cache (
    model_file_id BIGINT PRIMARY KEY REFERENCES model_files(id) ON DELETE CASCADE,
    fingerprint TEXT NOT NULL,
    estimate JSONB NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
