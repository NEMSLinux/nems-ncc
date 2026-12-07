PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
    module TEXT NOT NULL,          -- 'configurator', 'reporter', 'auth', 'mesh'
    username TEXT NOT NULL,        -- Operating user or API key description
    user_role TEXT NOT NULL,       -- 'superadmin', 'admin', 'operator', 'api_key'
    client_ip TEXT NOT NULL,       -- IPv4/IPv6 address
    action_type TEXT NOT NULL,     -- 'CREATE', 'UPDATE', 'DELETE', 'MAINTENANCE_SCHEDULED', 'RESTORE'
    target_object TEXT NULL,       -- e.g., 'Host: Backup Server'
    target_uuid TEXT NULL,         -- UUID associated with target object
    status TEXT NOT NULL,          -- 'SUCCESS', 'WARNING', 'FAILED'
    details TEXT NULL              -- Human-readable message or JSON diff
);

CREATE INDEX IF NOT EXISTS idx_audit_timestamp ON audit_logs(timestamp);
CREATE INDEX IF NOT EXISTS idx_audit_module ON audit_logs(module);
CREATE INDEX IF NOT EXISTS idx_audit_username ON audit_logs(username);
