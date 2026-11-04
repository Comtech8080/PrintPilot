INSERT INTO settings (key, value)
VALUES
    ('file_manager.default_sort', '"name"'::jsonb),
    ('file_manager.default_direction', '"asc"'::jsonb),
    ('file_manager.show_owner', 'true'::jsonb),
    ('file_manager.show_permissions', 'true'::jsonb)
ON CONFLICT (key) DO NOTHING;

UPDATE settings
SET value = '"details"'::jsonb,
    updated_at = NOW()
WHERE key = 'file_manager.default_view'
  AND value = '"list"'::jsonb;
