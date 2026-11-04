ALTER TABLE users ADD COLUMN IF NOT EXISTS is_open_access BOOLEAN NOT NULL DEFAULT FALSE;
CREATE UNIQUE INDEX IF NOT EXISTS users_one_open_access ON users (is_open_access) WHERE is_open_access;
ALTER TABLE users ADD CONSTRAINT users_open_access_no_login
    CHECK (NOT is_open_access OR (active = FALSE AND role = 'admin' AND password_hash = '!'));

-- A dedicated actor keeps audit records and user foreign keys valid without
-- impersonating an owner's account or creating a reusable login session.
INSERT INTO users (email, display_name, password_hash, role, active, is_open_access)
SELECT 'open-access-' || gen_random_uuid()::text || '@printpilot.invalid',
       'Open access administrator', '!', 'admin', FALSE, TRUE
WHERE NOT EXISTS (SELECT 1 FROM users WHERE is_open_access);
