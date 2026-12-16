-- Apply to an independent FreeRADIUS PostgreSQL database after its vendor schema.
CREATE TABLE IF NOT EXISTS madn_managed_identities (
    username varchar(64) PRIMARY KEY,
    intent_id uuid NOT NULL UNIQUE,
    version integer NOT NULL CHECK (version > 0)
);
