ALTER TABLE model_files
    ADD COLUMN IF NOT EXISTS source_file_id BIGINT REFERENCES model_files(id) ON DELETE SET NULL;

ALTER TABLE model_files
    ADD COLUMN IF NOT EXISTS conversion_metadata JSONB NOT NULL DEFAULT '{}'::jsonb;

CREATE INDEX IF NOT EXISTS model_files_source_file_idx
    ON model_files (source_file_id)
    WHERE source_file_id IS NOT NULL;

INSERT INTO settings (key, value)
VALUES
    ('svg.preview_enabled', 'true'::jsonb),
    ('svg.conversion_enabled', 'true'::jsonb),
    ('svg.default_extrusion_height_mm', '3'::jsonb),
    ('svg.default_curve_resolution', '96'::jsonb)
ON CONFLICT (key) DO NOTHING;
