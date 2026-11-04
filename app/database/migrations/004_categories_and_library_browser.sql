CREATE TABLE IF NOT EXISTS categories (
    id BIGSERIAL PRIMARY KEY,
    uuid UUID NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    library_id BIGINT NOT NULL REFERENCES libraries(id) ON DELETE CASCADE,
    parent_id BIGINT REFERENCES categories(id) ON DELETE CASCADE,
    name VARCHAR(255) NOT NULL,
    relative_path TEXT NOT NULL,
    description TEXT,
    missing_at TIMESTAMPTZ,
    last_seen_scan_id BIGINT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (library_id, relative_path)
);
CREATE INDEX IF NOT EXISTS categories_library_parent_idx ON categories (library_id, parent_id) WHERE missing_at IS NULL;
CREATE INDEX IF NOT EXISTS categories_library_path_idx ON categories (library_id, relative_path);

ALTER TABLE models ADD COLUMN IF NOT EXISTS category_id BIGINT REFERENCES categories(id) ON DELETE SET NULL;
CREATE INDEX IF NOT EXISTS models_category_idx ON models (category_id) WHERE missing_at IS NULL;

-- Populate physical categories from existing nested model paths. The final path segment is the model folder.
WITH model_parts AS (
    SELECT
        m.library_id,
        string_to_array(m.relative_path, '/') AS parts
    FROM models m
    WHERE m.relative_path NOT LIKE '@root/%'
      AND m.relative_path LIKE '%/%'
), category_paths AS (
    SELECT DISTINCT
        library_id,
        array_to_string(parts[1:depth], '/') AS relative_path
    FROM model_parts
    CROSS JOIN LATERAL generate_series(1, array_length(parts, 1) - 1) AS gs(depth)
)
INSERT INTO categories (library_id, name, relative_path)
SELECT
    library_id,
    regexp_replace(relative_path, '^.*/', ''),
    relative_path
FROM category_paths
WHERE relative_path <> ''
ON CONFLICT (library_id, relative_path) DO NOTHING;

UPDATE categories child
SET parent_id = parent.id
FROM categories parent
WHERE child.library_id = parent.library_id
  AND child.relative_path LIKE '%/%'
  AND parent.relative_path = regexp_replace(child.relative_path, '/[^/]+$', '');

UPDATE models m
SET category_id = c.id
FROM categories c
WHERE m.library_id = c.library_id
  AND m.relative_path NOT LIKE '@root/%'
  AND m.relative_path LIKE '%/%'
  AND c.relative_path = regexp_replace(m.relative_path, '/[^/]+$', '');

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'categories_set_updated_at') THEN
        CREATE TRIGGER categories_set_updated_at
        BEFORE UPDATE ON categories
        FOR EACH ROW EXECUTE FUNCTION set_updated_at();
    END IF;
END $$;
