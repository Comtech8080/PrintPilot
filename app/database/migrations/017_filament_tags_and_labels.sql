ALTER TABLE filament_spools ADD COLUMN IF NOT EXISTS purchased_from VARCHAR(255);
ALTER TABLE filament_spools ADD COLUMN IF NOT EXISTS purchase_date DATE;
ALTER TABLE filament_spools ADD COLUMN IF NOT EXISTS spool_weight_g NUMERIC(10,2);
ALTER TABLE filament_spools ADD COLUMN IF NOT EXISTS diameter_mm NUMERIC(5,2) DEFAULT 1.75;
ALTER TABLE filament_spools ADD COLUMN IF NOT EXISTS notes TEXT;
ALTER TABLE filament_spools ADD COLUMN IF NOT EXISTS tag_token UUID;

UPDATE filament_spools SET tag_token = gen_random_uuid() WHERE tag_token IS NULL;
ALTER TABLE filament_spools ALTER COLUMN tag_token SET DEFAULT gen_random_uuid();
ALTER TABLE filament_spools ALTER COLUMN tag_token SET NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS filament_spools_tag_token_unique ON filament_spools(tag_token);

CREATE TABLE IF NOT EXISTS filament_spool_tags (
    id BIGSERIAL PRIMARY KEY,
    spool_id BIGINT NOT NULL REFERENCES filament_spools(id) ON DELETE CASCADE,
    tag_kind VARCHAR(16) NOT NULL CHECK (tag_kind IN ('nfc','qr')),
    hardware_serial VARCHAR(255),
    status VARCHAR(24) NOT NULL DEFAULT 'active' CHECK (status IN ('active','unassigned','erased')),
    scan_count BIGINT NOT NULL DEFAULT 0,
    last_scanned_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (spool_id, tag_kind)
);

CREATE INDEX IF NOT EXISTS filament_spool_tags_serial_idx
    ON filament_spool_tags(hardware_serial)
    WHERE hardware_serial IS NOT NULL;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'filament_spool_tags_set_updated_at') THEN
        CREATE TRIGGER filament_spool_tags_set_updated_at
            BEFORE UPDATE ON filament_spool_tags
            FOR EACH ROW EXECUTE FUNCTION set_updated_at();
    END IF;
END $$;
