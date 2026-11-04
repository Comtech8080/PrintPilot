INSERT INTO settings (key, value)
VALUES
    ('image_vector.enabled', 'true'::jsonb),
    ('image_vector.default_mode', '"silhouette"'::jsonb),
    ('image_vector.default_threshold', '55'::jsonb),
    ('image_vector.default_color_count', '6'::jsonb),
    ('image_vector.default_max_dimension', '2048'::jsonb)
ON CONFLICT (key) DO NOTHING;
