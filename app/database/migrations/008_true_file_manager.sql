DELETE FROM settings
WHERE key LIKE 'file_manager.bookmark%';

INSERT INTO settings (key, value)
VALUES
    ('file_manager.preview_pane_default', 'true'::jsonb),
    ('file_manager.single_click_preview', 'true'::jsonb),
    ('file_manager.double_click_open', 'true'::jsonb)
ON CONFLICT (key) DO NOTHING;
