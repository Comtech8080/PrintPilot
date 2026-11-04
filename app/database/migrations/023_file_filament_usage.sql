CREATE TABLE IF NOT EXISTS file_filament_usage (
    model_file_id BIGINT PRIMARY KEY REFERENCES model_files(id) ON DELETE CASCADE,
    grams NUMERIC(12,3) NOT NULL CHECK (grams >= 0 AND grams <= 1000000),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
