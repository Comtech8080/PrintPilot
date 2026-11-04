INSERT INTO settings (key, value)
VALUES
    ('viewer.model_folder_default_source', '"3d"'::jsonb),
    ('previews.3mf_embedded_fallback', 'true'::jsonb)
ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = NOW();

UPDATE models m
SET
    generated_preview_status = 'pending',
    generated_preview_error = NULL,
    generated_preview_source_sha256 = NULL
WHERE m.missing_at IS NULL
  AND EXISTS (
      SELECT 1
      FROM model_files mf
      WHERE mf.model_id = m.id
        AND mf.missing_at IS NULL
        AND mf.extension = '3mf'
  )
  AND m.generated_preview_status IN ('failed', 'unsupported');

UPDATE libraries l
SET scan_requested_at = NOW()
WHERE l.scan_enabled = TRUE
  AND EXISTS (
      SELECT 1
      FROM models m
      JOIN model_files mf ON mf.model_id = m.id
      WHERE m.library_id = l.id
        AND m.missing_at IS NULL
        AND mf.missing_at IS NULL
        AND mf.extension = '3mf'
  );
