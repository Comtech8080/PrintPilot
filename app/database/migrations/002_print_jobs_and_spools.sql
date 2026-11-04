CREATE TABLE IF NOT EXISTS printers (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    name VARCHAR(190) NOT NULL,
    manufacturer VARCHAR(190),
    model VARCHAR(190),
    connection_type VARCHAR(64) NOT NULL DEFAULT 'manual',
    endpoint_url TEXT,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS filament_spools (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    name VARCHAR(190) NOT NULL,
    manufacturer VARCHAR(190),
    material VARCHAR(64),
    colour VARCHAR(120),
    initial_weight_g NUMERIC(10,2),
    remaining_weight_g NUMERIC(10,2),
    purchase_cost NUMERIC(12,2),
    currency CHAR(3) DEFAULT 'CAD',
    storage_location VARCHAR(255),
    active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS print_jobs (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    model_id BIGINT REFERENCES models(id) ON DELETE SET NULL,
    model_file_id BIGINT REFERENCES model_files(id) ON DELETE SET NULL,
    printer_id BIGINT REFERENCES printers(id) ON DELETE SET NULL,
    filament_spool_id BIGINT REFERENCES filament_spools(id) ON DELETE SET NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'planned' CHECK (status IN ('planned', 'queued', 'printing', 'completed', 'failed', 'cancelled')),
    quantity INTEGER NOT NULL DEFAULT 1 CHECK (quantity > 0),
    estimated_minutes INTEGER,
    actual_minutes INTEGER,
    estimated_material_g NUMERIC(10,2),
    actual_material_g NUMERIC(10,2),
    failure_reason TEXT,
    notes TEXT,
    started_at TIMESTAMPTZ,
    completed_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

DO $$
DECLARE
    table_name TEXT;
BEGIN
    FOREACH table_name IN ARRAY ARRAY['printers', 'filament_spools', 'print_jobs'] LOOP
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
