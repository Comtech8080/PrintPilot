ALTER TABLE filament_spools
    ADD COLUMN IF NOT EXISTS initial_total_weight_g NUMERIC(10,2);

UPDATE filament_spools
SET measured_total_weight_g = remaining_weight_g + spool_weight_g
WHERE measured_total_weight_g IS NULL
  AND remaining_weight_g IS NOT NULL
  AND spool_weight_g IS NOT NULL;
