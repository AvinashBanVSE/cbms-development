<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE business_mappings (
    id uuid PRIMARY KEY,
    distributor_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    shop_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    initiator_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    recipient_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    state varchar(20) NOT NULL,
    expires_at timestamptz(6) NOT NULL,
    version bigint NOT NULL,
    lifecycle_operation_id uuid NOT NULL,
    lifecycle_actor varchar(150) NOT NULL,
    lifecycle_reason varchar(500) NOT NULL,
    lifecycle_effective_at timestamptz(6) NOT NULL,
    created_at timestamptz(6) NOT NULL,
    updated_at timestamptz(6) NOT NULL,
    CONSTRAINT e08d_business_mapping_shape CHECK (
        distributor_id <> shop_id AND initiator_id <> recipient_id AND
        (initiator_id = distributor_id AND recipient_id = shop_id OR
         initiator_id = shop_id AND recipient_id = distributor_id) AND
        state IN ('Pending', 'Active', 'Rejected', 'Withdrawn', 'Expired', 'Deactivated', 'Terminated') AND
        version > 0 AND length(btrim(lifecycle_actor)) > 0 AND length(btrim(lifecycle_reason)) > 0
    )
);
CREATE UNIQUE INDEX e08d_business_mapping_live_pair_unique
    ON business_mappings (distributor_id, shop_id)
    WHERE state IN ('Pending', 'Active', 'Deactivated');
CREATE INDEX e08d_business_mapping_recipient_pending_expiry
    ON business_mappings (recipient_id, expires_at)
    WHERE state = 'Pending';

CREATE TABLE business_mapping_history (
    operation_id uuid PRIMARY KEY,
    mapping_id uuid NOT NULL,
    prior_state varchar(20),
    next_state varchar(20) NOT NULL,
    version bigint NOT NULL,
    actor_reference varchar(150) NOT NULL,
    reason varchar(500) NOT NULL,
    effective_at timestamptz(6) NOT NULL,
    recorded_at timestamptz(6) NOT NULL,
    snapshot jsonb NOT NULL,
    CONSTRAINT e08d_business_mapping_history_mapping_fk FOREIGN KEY (mapping_id)
        REFERENCES business_mappings(id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED,
    CONSTRAINT e08d_business_mapping_history_revision UNIQUE (mapping_id, version),
    CONSTRAINT e08d_business_mapping_history_shape CHECK (
        (prior_state IS NULL OR prior_state IN ('Pending', 'Active', 'Rejected', 'Withdrawn', 'Expired', 'Deactivated', 'Terminated')) AND
        next_state IN ('Pending', 'Active', 'Rejected', 'Withdrawn', 'Expired', 'Deactivated', 'Terminated') AND
        version > 0 AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0 AND
        jsonb_typeof(snapshot) = 'object'
    )
);

CREATE FUNCTION cbms_e08d_mapping_endpoint_guard(target_id uuid, expected_kind text) RETURNS boolean LANGUAGE plpgsql AS $$
DECLARE actual_kind text;
BEGIN
    SELECT kind INTO actual_kind FROM business_entities WHERE id = target_id FOR SHARE;
    RETURN actual_kind IS NOT DISTINCT FROM expected_kind;
END $$;

CREATE FUNCTION cbms_e08d_mapping_transition_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'Pending' OR NEW.version <> 1 OR NEW.expires_at <= NEW.lifecycle_effective_at OR
           NEW.lifecycle_operation_id IS NULL OR length(btrim(NEW.lifecycle_actor)) = 0 OR
           length(btrim(NEW.lifecycle_reason)) = 0 OR
           NOT cbms_e08d_mapping_endpoint_guard(NEW.distributor_id, 'distributor') OR
           NOT cbms_e08d_mapping_endpoint_guard(NEW.shop_id, 'shop') THEN
            RAISE EXCEPTION 'Mapping request identity or initial lifecycle is invalid';
        END IF;
        INSERT INTO business_mapping_history (operation_id, mapping_id, prior_state, next_state, version,
            actor_reference, reason, effective_at, recorded_at, snapshot)
        VALUES (NEW.lifecycle_operation_id, NEW.id, NULL, NEW.state, NEW.version,
            NEW.lifecycle_actor, NEW.lifecycle_reason, NEW.lifecycle_effective_at, clock_timestamp(),
            jsonb_build_object('distributor_id', NEW.distributor_id, 'shop_id', NEW.shop_id,
                'initiator_id', NEW.initiator_id, 'recipient_id', NEW.recipient_id,
                'expires_at', NEW.expires_at, 'state', NEW.state, 'version', NEW.version));
        RETURN NEW;
    END IF;

    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Mapping identity and history require preservation';
    END IF;

    IF ROW(NEW.id, NEW.distributor_id, NEW.shop_id, NEW.initiator_id, NEW.recipient_id, NEW.expires_at, NEW.created_at)
       IS DISTINCT FROM ROW(OLD.id, OLD.distributor_id, OLD.shop_id, OLD.initiator_id, OLD.recipient_id, OLD.expires_at, OLD.created_at)
       OR NEW.state = OLD.state OR NEW.version <> OLD.version + 1 OR
       NEW.lifecycle_operation_id IS NULL OR NEW.lifecycle_operation_id = OLD.lifecycle_operation_id OR
       length(btrim(NEW.lifecycle_actor)) = 0 OR length(btrim(NEW.lifecycle_reason)) = 0 THEN
        RAISE EXCEPTION 'Mapping transition evidence or immutable identity is invalid';
    END IF;

    IF NOT (
        (OLD.state = 'Pending' AND NEW.state IN ('Active', 'Rejected', 'Withdrawn', 'Expired')) OR
        (OLD.state = 'Active' AND NEW.state IN ('Deactivated', 'Terminated')) OR
        (OLD.state = 'Deactivated' AND NEW.state IN ('Active', 'Terminated'))
    ) THEN
        RAISE EXCEPTION 'Mapping lifecycle transition is unavailable';
    END IF;

    PERFORM id FROM business_entities
        WHERE id IN (NEW.distributor_id, NEW.shop_id)
        ORDER BY id FOR SHARE;

    IF OLD.state = 'Pending' AND NEW.state IN ('Active', 'Rejected', 'Withdrawn') AND
       NEW.lifecycle_effective_at >= OLD.expires_at THEN
        RAISE EXCEPTION 'Expired Mapping Request cannot be decided';
    END IF;
    IF OLD.state = 'Pending' AND NEW.state = 'Expired' AND NEW.lifecycle_effective_at < OLD.expires_at THEN
        RAISE EXCEPTION 'Mapping Request cannot expire before its fixed deadline';
    END IF;
    IF NEW.state = 'Active' AND (
        NOT EXISTS (SELECT 1 FROM business_entities WHERE id = NEW.distributor_id AND state = 'Active') OR
        NOT EXISTS (SELECT 1 FROM business_entities WHERE id = NEW.shop_id AND state = 'Active')
    ) THEN
        RAISE EXCEPTION 'Mapping activation requires both exact endpoints to be Active';
    END IF;
    IF NEW.state = 'Deactivated' AND OLD.state = 'Active' AND
       EXISTS (SELECT 1 FROM business_entities WHERE id = NEW.distributor_id AND state = 'Active') AND
       EXISTS (SELECT 1 FROM business_entities WHERE id = NEW.shop_id AND state = 'Active') THEN
        RAISE EXCEPTION 'Mapping deactivation requires an inactive endpoint';
    END IF;

    INSERT INTO business_mapping_history (operation_id, mapping_id, prior_state, next_state, version,
        actor_reference, reason, effective_at, recorded_at, snapshot)
    VALUES (NEW.lifecycle_operation_id, NEW.id, OLD.state, NEW.state, NEW.version,
        NEW.lifecycle_actor, NEW.lifecycle_reason, NEW.lifecycle_effective_at, clock_timestamp(),
        jsonb_build_object('distributor_id', NEW.distributor_id, 'shop_id', NEW.shop_id,
            'initiator_id', NEW.initiator_id, 'recipient_id', NEW.recipient_id,
            'expires_at', NEW.expires_at, 'state', NEW.state, 'version', NEW.version));
    RETURN NEW;
END $$;
CREATE TRIGGER e08d_business_mapping_lifecycle
    BEFORE INSERT OR UPDATE OR DELETE ON business_mappings
    FOR EACH ROW EXECUTE FUNCTION cbms_e08d_mapping_transition_guard();
CREATE FUNCTION cbms_e08d_mapping_no_truncate() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Mapping identity and history require preservation';
    RETURN NULL;
END $$;
CREATE TRIGGER e08d_business_mapping_no_truncate
    BEFORE TRUNCATE ON business_mappings
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_e08d_mapping_no_truncate();

CREATE FUNCTION cbms_e08d_mapping_history_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Mapping History is append only through a lifecycle transition';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER e08d_business_mapping_history_immutable
    BEFORE INSERT OR UPDATE OR DELETE ON business_mapping_history
    FOR EACH ROW EXECUTE FUNCTION cbms_e08d_mapping_history_guard();
CREATE TRIGGER e08d_business_mapping_history_no_truncate
    BEFORE TRUNCATE ON business_mapping_history
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_e08d_mapping_history_guard();

ALTER TABLE business_mappings ENABLE ROW LEVEL SECURITY;
ALTER TABLE business_mapping_history ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Business Mapping identity and history cannot be destructively rolled back.');
    }
};
