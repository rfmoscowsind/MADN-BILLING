-- Versioned non-authoritative mirror for local DHCP/static circuit policies.
-- It is not a MAC-only RADIUS authentication policy.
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
CREATE TABLE madn_managed_circuits (
    intent_id uuid PRIMARY KEY,
    organization_id bigint NOT NULL,
    nas_id uuid NOT NULL,
    version integer NOT NULL CHECK (version>0),
    access_mode text NOT NULL CHECK (access_mode IN ('ipoe_fixed','static_fixed')),
    circuit_id varchar(120) NOT NULL,
    mac_address macaddr NOT NULL,
    ip_address inet NOT NULL CHECK (family(ip_address)=4 AND masklen(ip_address)=32),
    desired_state text NOT NULL CHECK (desired_state IN ('disabled','enabled','restricted')),
    authentication text NOT NULL CHECK (authentication='non_authoritative_reject'),
    updated_at timestamptz NOT NULL
);
COMMIT;
