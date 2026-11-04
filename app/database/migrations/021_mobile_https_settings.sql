INSERT INTO settings (key, value)
VALUES
    ('mobile_https.enabled', 'true'::jsonb),
    ('mobile_https.upstream_port', '80'::jsonb)
ON CONFLICT (key) DO NOTHING;
