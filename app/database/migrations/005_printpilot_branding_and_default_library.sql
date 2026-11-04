-- Canonicalize paths and stored user-facing metadata for the PrintPilot rename.
UPDATE libraries l
SET root_path = '/srv/printpilot' || substring(l.root_path FROM length('/srv/printory') + 1),
    updated_at = NOW()
WHERE (l.root_path = '/srv/printory' OR l.root_path LIKE '/srv/printory/%')
  AND NOT EXISTS (
      SELECT 1
      FROM libraries existing
      WHERE existing.id <> l.id
        AND existing.root_path = '/srv/printpilot' || substring(l.root_path FROM length('/srv/printory') + 1)
  );

UPDATE libraries
SET name = 'Main Model Library', updated_at = NOW()
WHERE LOWER(name) = 'main model library';

INSERT INTO libraries (name, root_path, mode, scan_interval_minutes, scan_requested_at)
SELECT 'Main Model Library', '/srv/printpilot/models', 'managed', 60, NOW()
WHERE NOT EXISTS (SELECT 1 FROM libraries);

UPDATE package_uploads
SET original_name = replace(replace(original_name, 'printory', 'printpilot'), 'Printory', 'PrintPilot'),
    stored_path = replace(stored_path, '/var/lib/printory', '/var/lib/printpilot'),
    metadata = replace(replace(metadata::text, 'Printory', 'PrintPilot'), 'printory', 'printpilot')::jsonb,
    updated_at = NOW()
WHERE original_name ILIKE '%printory%'
   OR stored_path LIKE '/var/lib/printory/%'
   OR metadata::text ILIKE '%printory%';

UPDATE audit_log
SET details = replace(replace(COALESCE(details, ''), 'Printory', 'PrintPilot'), 'printory', 'printpilot'),
    metadata = replace(replace(metadata::text, 'Printory', 'PrintPilot'), 'printory', 'printpilot')::jsonb
WHERE COALESCE(details, '') ILIKE '%printory%'
   OR metadata::text ILIKE '%printory%';

UPDATE settings
SET value = replace(replace(value::text, 'Printory', 'PrintPilot'), 'printory', 'printpilot')::jsonb,
    updated_at = NOW()
WHERE value::text ILIKE '%printory%';
