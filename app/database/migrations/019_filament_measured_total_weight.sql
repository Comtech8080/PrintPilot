ALTER TABLE filament_spools
    ADD COLUMN IF NOT EXISTS measured_total_weight_g NUMERIC(10,2);
