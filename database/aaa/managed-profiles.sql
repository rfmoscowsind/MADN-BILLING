-- Apply separately to the dedicated AAA projection database, never core.
BEGIN;
DO $$ BEGIN
    IF current_database() NOT IN ('madn_aaa','madn_aaa_test') THEN
        RAISE EXCEPTION 'Dedicated MADN AAA database required';
    END IF;
END $$;
CREATE TABLE madn_managed_profiles (
    groupname varchar(100) PRIMARY KEY,
    organization_id bigint NOT NULL,
    mapping_id uuid NOT NULL,
    version integer NOT NULL CHECK (version>0),
    adopted boolean NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);
COMMIT;
