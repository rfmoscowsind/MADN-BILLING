-- Apply separately to the dedicated AAA projection database, never core.
BEGIN;
DO $$ BEGIN
    IF current_database() NOT IN ('madn_aaa','madn_aaa_test','madn_aaa_staging','madn_v2_restore_aaa') THEN
        RAISE EXCEPTION 'Dedicated MADN AAA database required';
    END IF;
    IF EXISTS (
        SELECT 1 FROM unnest(ARRAY['radcheck','radreply','radgroupcheck','radgroupreply','radusergroup','madn_managed_identities']) required(name)
        WHERE NOT EXISTS (SELECT 1 FROM information_schema.tables t
            WHERE t.table_schema='public' AND t.table_name=required.name AND t.table_type='BASE TABLE')
    ) OR EXISTS (
        SELECT 1 FROM unnest(ARRAY['organizations','users','customers','subscriptions','invoices','payments']) core(name)
        WHERE to_regclass('public.'||core.name) IS NOT NULL
    ) THEN
        RAISE EXCEPTION 'Verified vendor AAA and identity schema without core tables required';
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
