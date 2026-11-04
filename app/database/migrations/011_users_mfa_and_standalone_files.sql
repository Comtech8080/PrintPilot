ALTER TABLE users
    ADD COLUMN IF NOT EXISTS permissions JSONB NOT NULL DEFAULT '{}'::jsonb,
    ADD COLUMN IF NOT EXISTS mfa_enabled BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS mfa_secret TEXT,
    ADD COLUMN IF NOT EXISTS mfa_enrolled_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS mfa_recovery_codes JSONB NOT NULL DEFAULT '[]'::jsonb,
    ADD COLUMN IF NOT EXISTS password_changed_at TIMESTAMPTZ;

CREATE INDEX IF NOT EXISTS users_active_role_idx ON users (active, role);

INSERT INTO settings (key, value)
VALUES
    ('authentication.login_required', 'true'::jsonb),
    ('authentication.anonymous_role', '"viewer"'::jsonb),
    ('authentication.mfa_policy', '"optional"'::jsonb)
ON CONFLICT (key) DO NOTHING;

-- Reprocess library contents so files stored directly in categories can be
-- catalogued as terminal File Manager items by the upgraded scanner.
UPDATE libraries SET scan_requested_at = NOW() WHERE scan_enabled = TRUE;
