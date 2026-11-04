CREATE TABLE IF NOT EXISTS filament_empty_spool_presets (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    weight_g NUMERIC(10,2) NOT NULL CHECK (weight_g >= 0),
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    sort_order INTEGER NOT NULL DEFAULT 100,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS filament_empty_spool_presets_enabled_sort_idx
    ON filament_empty_spool_presets (enabled, sort_order, name);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'filament_empty_spool_presets_set_updated_at') THEN
        CREATE TRIGGER filament_empty_spool_presets_set_updated_at
            BEFORE UPDATE ON filament_empty_spool_presets
            FOR EACH ROW EXECUTE FUNCTION set_updated_at();
    END IF;
END $$;
