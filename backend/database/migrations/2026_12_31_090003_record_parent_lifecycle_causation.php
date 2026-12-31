<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE business_entities
    ADD COLUMN parent_causation_operation_id uuid NULL;
ALTER TABLE business_lifecycle_history
    ADD COLUMN parent_causation_operation_id uuid NULL;
ALTER TABLE business_entities
    ADD CONSTRAINT business_entity_parent_causation_fk
    FOREIGN KEY (parent_causation_operation_id) REFERENCES business_lifecycle_history(operation_id)
    DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE business_lifecycle_history
    ADD CONSTRAINT business_history_parent_causation_fk
    FOREIGN KEY (parent_causation_operation_id) REFERENCES business_lifecycle_history(operation_id)
    DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE business_mappings
    ADD COLUMN parent_causation_operation_id uuid NULL;
ALTER TABLE business_mapping_history
    ADD COLUMN parent_causation_operation_id uuid NULL;
ALTER TABLE business_mappings
    ADD CONSTRAINT business_mapping_parent_causation_fk
    FOREIGN KEY (parent_causation_operation_id) REFERENCES business_lifecycle_history(operation_id)
    DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE business_mapping_history
    ADD CONSTRAINT business_mapping_history_parent_causation_fk
    FOREIGN KEY (parent_causation_operation_id) REFERENCES business_lifecycle_history(operation_id)
    DEFERRABLE INITIALLY DEFERRED;

CREATE OR REPLACE FUNCTION cbms_business_lifecycle() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.state = OLD.state THEN
        IF NEW.version <> OLD.version OR NEW.lifecycle_operation_id IS DISTINCT FROM OLD.lifecycle_operation_id OR
           NEW.parent_causation_operation_id IS DISTINCT FROM OLD.parent_causation_operation_id THEN
            RAISE EXCEPTION 'Lifecycle version must track a transition';
        END IF;
        RETURN NEW;
    END IF;
    IF NEW.version <> OLD.version + 1 OR NEW.lifecycle_operation_id IS NULL OR
       length(btrim(coalesce(NEW.lifecycle_actor, ''))) = 0 OR
       length(btrim(coalesce(NEW.lifecycle_reason, ''))) = 0 OR NEW.lifecycle_effective_at IS NULL OR NOT (
        (OLD.state = 'Draft' AND NEW.state IN ('Pending Verification', 'Active', 'Closed')) OR
        (OLD.state = 'Pending Verification' AND NEW.state IN ('Active', 'Closed')) OR
        (OLD.state = 'Active' AND NEW.state IN ('Suspended', 'Deactivated', 'Closed')) OR
        (OLD.state = 'Suspended' AND NEW.state IN ('Active', 'Deactivated', 'Closed')) OR
        (OLD.state = 'Deactivated' AND NEW.state IN ('Active', 'Closed'))
    ) THEN
        RAISE EXCEPTION 'Invalid business lifecycle transition';
    END IF;
    IF OLD.kind = 'organization' AND EXISTS (
        SELECT 1 FROM business_entities WHERE parent_organization_id = OLD.id AND state <> 'Closed'
    ) THEN
        RAISE EXCEPTION 'Parent lifecycle requires coordinated child operation';
    END IF;
    INSERT INTO business_lifecycle_history (
        operation_id, business_id, prior_state, next_state, version, actor_reference, reason,
        approval_reference, effective_at, recorded_at, parent_causation_operation_id
    ) VALUES (
        NEW.lifecycle_operation_id, NEW.id, OLD.state, NEW.state, NEW.version, NEW.lifecycle_actor,
        NEW.lifecycle_reason, NEW.lifecycle_approval_reference, NEW.lifecycle_effective_at,
        clock_timestamp(), NEW.parent_causation_operation_id
    );
    RETURN NEW;
END $$;

CREATE OR REPLACE FUNCTION cbms_e08d_mapping_transition_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.state <> 'Pending' OR NEW.version <> 1 OR NEW.expires_at <= NEW.lifecycle_effective_at OR
           NEW.lifecycle_operation_id IS NULL OR NEW.parent_causation_operation_id IS NOT NULL OR
           length(btrim(NEW.lifecycle_actor)) = 0 OR length(btrim(NEW.lifecycle_reason)) = 0 OR
           NOT cbms_e08d_mapping_endpoint_guard(NEW.distributor_id, 'distributor') OR
           NOT cbms_e08d_mapping_endpoint_guard(NEW.shop_id, 'shop') THEN
            RAISE EXCEPTION 'Mapping request identity or initial lifecycle is invalid';
        END IF;
        INSERT INTO business_mapping_history (operation_id, mapping_id, prior_state, next_state, version,
            actor_reference, reason, effective_at, recorded_at, snapshot, parent_causation_operation_id)
        VALUES (NEW.lifecycle_operation_id, NEW.id, NULL, NEW.state, NEW.version,
            NEW.lifecycle_actor, NEW.lifecycle_reason, NEW.lifecycle_effective_at, clock_timestamp(),
            jsonb_build_object('distributor_id', NEW.distributor_id, 'shop_id', NEW.shop_id,
                'initiator_id', NEW.initiator_id, 'recipient_id', NEW.recipient_id,
                'expires_at', NEW.expires_at, 'state', NEW.state, 'version', NEW.version,
                'parent_causation_operation_id', NEW.parent_causation_operation_id),
            NEW.parent_causation_operation_id);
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
    IF NEW.parent_causation_operation_id IS NOT NULL AND NOT (
        (OLD.state = 'Active' AND NEW.state = 'Deactivated') OR
        (OLD.state = 'Deactivated' AND NEW.state = 'Active')
    ) THEN
        RAISE EXCEPTION 'Parent causation is unavailable for this mapping transition';
    END IF;

    INSERT INTO business_mapping_history (operation_id, mapping_id, prior_state, next_state, version,
        actor_reference, reason, effective_at, recorded_at, snapshot, parent_causation_operation_id)
    VALUES (NEW.lifecycle_operation_id, NEW.id, OLD.state, NEW.state, NEW.version,
        NEW.lifecycle_actor, NEW.lifecycle_reason, NEW.lifecycle_effective_at, clock_timestamp(),
        jsonb_build_object('distributor_id', NEW.distributor_id, 'shop_id', NEW.shop_id,
            'initiator_id', NEW.initiator_id, 'recipient_id', NEW.recipient_id,
            'expires_at', NEW.expires_at, 'state', NEW.state, 'version', NEW.version,
            'parent_causation_operation_id', NEW.parent_causation_operation_id),
        NEW.parent_causation_operation_id);
    RETURN NEW;
END $$;

CREATE FUNCTION cbms_parent_causation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.parent_causation_operation_id IS NULL THEN
        RETURN NULL;
    END IF;

    IF TG_TABLE_NAME = 'business_entities' THEN
        IF NEW.parent_organization_id IS NULL OR NOT EXISTS (
            SELECT 1 FROM business_lifecycle_history parent_event
            WHERE parent_event.operation_id = NEW.parent_causation_operation_id
              AND parent_event.business_id = NEW.parent_organization_id
              AND parent_event.next_state IN ('Active', 'Suspended', 'Deactivated')
        ) THEN
            RAISE EXCEPTION 'Business lifecycle causation does not identify its exact Parent operation';
        END IF;
        RETURN NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM business_lifecycle_history parent_event
        JOIN business_entities endpoint
          ON endpoint.id IN (NEW.distributor_id, NEW.shop_id)
         AND endpoint.parent_organization_id = parent_event.business_id
         AND endpoint.parent_causation_operation_id = NEW.parent_causation_operation_id
        WHERE parent_event.operation_id = NEW.parent_causation_operation_id
          AND parent_event.next_state IN ('Active', 'Suspended', 'Deactivated')
    ) THEN
        RAISE EXCEPTION 'Mapping causation does not identify an exact Parent operation for a changed endpoint';
    END IF;
    RETURN NULL;
END $$;

CREATE CONSTRAINT TRIGGER business_entity_parent_causation_exact
    AFTER INSERT OR UPDATE ON business_entities DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION cbms_parent_causation_guard();
CREATE CONSTRAINT TRIGGER business_mapping_parent_causation_exact
    AFTER INSERT OR UPDATE ON business_mappings DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION cbms_parent_causation_guard();

ALTER TABLE business_entities ENABLE ROW LEVEL SECURITY;
ALTER TABLE business_lifecycle_history ENABLE ROW LEVEL SECURITY;
ALTER TABLE business_mappings ENABLE ROW LEVEL SECURITY;
ALTER TABLE business_mapping_history ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Lifecycle causation is part of immutable business history and cannot be removed.');
    }
};
