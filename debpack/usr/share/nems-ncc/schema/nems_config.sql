PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS os_types (
    uuid TEXT PRIMARY KEY,
    name TEXT UNIQUE NOT NULL
);

CREATE TABLE IF NOT EXISTS host_templates (
    uuid TEXT PRIMARY KEY,
    name TEXT UNIQUE NOT NULL,
    parent_template TEXT,
    properties_json TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS service_templates (
    uuid TEXT PRIMARY KEY,
    name TEXT UNIQUE NOT NULL,
    parent_template TEXT,
    is_advanced INTEGER DEFAULT 0,
    properties_json TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS host_groups (
    uuid TEXT PRIMARY KEY,
    name TEXT UNIQUE NOT NULL,
    alias TEXT NOT NULL,
    members TEXT
);

CREATE TABLE IF NOT EXISTS service_groups (
    uuid TEXT PRIMARY KEY,
    name TEXT UNIQUE NOT NULL,
    alias TEXT NOT NULL,
    members TEXT
);

CREATE TABLE IF NOT EXISTS timeperiods (
    uuid TEXT PRIMARY KEY,
    name TEXT UNIQUE NOT NULL,
    alias TEXT NOT NULL,
    definition_json TEXT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS check_commands (
    uuid TEXT PRIMARY KEY,
    command_name TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    category TEXT NOT NULL,
    vendor TEXT NULL,
    icon_key TEXT NOT NULL DEFAULT 'lucide:cpu',
    command_line TEXT NOT NULL,
    description TEXT NULL
);

CREATE TABLE IF NOT EXISTS command_arguments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    command_uuid TEXT NOT NULL,
    nagios_arg TEXT NOT NULL,
    label TEXT NOT NULL,
    default_value TEXT NULL,
    required INTEGER NOT NULL DEFAULT 1,
    FOREIGN KEY(command_uuid) REFERENCES check_commands(uuid) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS contacts (
    uuid TEXT PRIMARY KEY,
    username TEXT UNIQUE NOT NULL,
    alias TEXT NOT NULL,
    email TEXT,
    host_notification_period TEXT DEFAULT '24x7',
    service_notification_period TEXT DEFAULT '24x7',
    host_notification_options TEXT DEFAULT 'd,u,r',
    service_notification_options TEXT DEFAULT 'w,u,c,r',
    host_notification_command TEXT DEFAULT 'notify-host-by-email',
    service_notification_command TEXT DEFAULT 'notify-service-by-email',
    status TEXT DEFAULT 'ACTIVE',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS contact_groups (
    uuid TEXT PRIMARY KEY,
    name TEXT UNIQUE NOT NULL,
    alias TEXT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS contact_group_members (
    group_uuid TEXT NOT NULL,
    contact_uuid TEXT NOT NULL,
    PRIMARY KEY (group_uuid, contact_uuid),
    FOREIGN KEY (group_uuid) REFERENCES contact_groups(uuid) ON DELETE CASCADE,
    FOREIGN KEY (contact_uuid) REFERENCES contacts(uuid) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS hosts (
    uuid TEXT PRIMARY KEY,
    hostname TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    address TEXT NOT NULL,
    os_type TEXT NOT NULL DEFAULT 'Linux',
    template_name TEXT,
    icon_key TEXT NOT NULL DEFAULT 'simple-icons:linux',
    status TEXT NOT NULL DEFAULT 'ACTIVE',
    check_interval INTEGER,
    retry_interval INTEGER,
    max_check_attempts INTEGER,
    properties_json TEXT NOT NULL DEFAULT '{}',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS services (
    uuid TEXT PRIMARY KEY,
    host_uuid TEXT, 
    command_uuid TEXT NOT NULL,
    template_name TEXT,
    display_name TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ACTIVE',
    check_interval INTEGER,
    retry_interval INTEGER,
    max_check_attempts INTEGER,
    arg_values TEXT NOT NULL DEFAULT '{}',
    properties_json TEXT NOT NULL DEFAULT '{}',
    FOREIGN KEY(host_uuid) REFERENCES hosts(uuid) ON DELETE CASCADE,
    FOREIGN KEY(command_uuid) REFERENCES check_commands(uuid) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_uuid TEXT NOT NULL UNIQUE,
    token_hash TEXT NOT NULL,
    description TEXT NOT NULL,
    scope_read INTEGER NOT NULL DEFAULT 1,
    scope_config INTEGER NOT NULL DEFAULT 0,
    scope_ops INTEGER NOT NULL DEFAULT 0,
    scope_admin INTEGER NOT NULL DEFAULT 0,
    created_by TEXT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    expires_at DATETIME NULL
);

CREATE INDEX IF NOT EXISTS idx_hosts_status ON hosts(status);
CREATE INDEX IF NOT EXISTS idx_services_host ON services(host_uuid);
CREATE INDEX IF NOT EXISTS idx_api_keys_uuid ON api_keys(key_uuid);

-- transactional tracking for visual diffs, undo functionality, and per-host audit trails.
CREATE TABLE IF NOT EXISTS config_changelog (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type TEXT NOT NULL,
    entity_uuid TEXT NOT NULL,
    action TEXT NOT NULL,
    old_data TEXT,
    new_data TEXT,
    changed_by TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_changelog_status ON config_changelog(status);
CREATE INDEX IF NOT EXISTS idx_changelog_entity ON config_changelog(entity_type, entity_uuid);
