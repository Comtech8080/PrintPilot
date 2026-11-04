CREATE TABLE IF NOT EXISTS model_file_metadata (
    model_file_id BIGINT PRIMARY KEY REFERENCES model_files(id) ON DELETE CASCADE,
    display_title VARCHAR(255),
    description TEXT,
    creator_name VARCHAR(255),
    source_url TEXT,
    license_identifier VARCHAR(255),
    tags TEXT,
    project_name VARCHAR(255),
    notes TEXT,
    favorite BOOLEAN NOT NULL DEFAULT FALSE,
    status VARCHAR(32) NOT NULL DEFAULT 'ready' CHECK (status IN ('ready','needs_review','test_printed','approved','archived')),
    material VARCHAR(120),
    nozzle_size_mm NUMERIC(6,2),
    layer_height_mm NUMERIC(6,3),
    infill_percent NUMERIC(6,2) CHECK (infill_percent IS NULL OR (infill_percent >= 0 AND infill_percent <= 100)),
    supports BOOLEAN,
    orientation VARCHAR(255),
    preferred_printer_id BIGINT REFERENCES printers(id) ON DELETE SET NULL,
    print_profile_notes TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'model_file_metadata_set_updated_at') THEN
        CREATE TRIGGER model_file_metadata_set_updated_at
            BEFORE UPDATE ON model_file_metadata
            FOR EACH ROW EXECUTE FUNCTION set_updated_at();
    END IF;
END $$;
