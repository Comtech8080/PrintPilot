INSERT INTO settings (key, value)
VALUES
    ('php.upload_max_filesize_mb', '256'::jsonb),
    ('php.post_max_size_mb', '272'::jsonb),
    ('php.memory_limit_mb', '512'::jsonb),
    ('php.max_execution_time', '120'::jsonb),
    ('php.max_input_time', '120'::jsonb),
    ('php.max_file_uploads', '50'::jsonb)
ON CONFLICT (key) DO NOTHING;

-- Align legacy application defaults with the server profile without overwriting
-- explicit custom values.
UPDATE settings SET value = '256'::jsonb, updated_at = NOW()
WHERE key = 'uploads.model_max_mb' AND value = '512'::jsonb;

UPDATE settings SET value = '256'::jsonb, updated_at = NOW()
WHERE key = 'uploads.package_max_mb' AND value = '2048'::jsonb;

-- Re-index standalone documents so PDF metadata and preview behavior are refreshed.
UPDATE libraries SET scan_requested_at = NOW() WHERE scan_enabled = TRUE;
