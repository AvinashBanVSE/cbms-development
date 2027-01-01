<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE business_lifecycle_cascade_snapshots (
    operation_id uuid PRIMARY KEY,
    snapshot_id uuid NOT NULL UNIQUE,
    parent_organization_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    prior_state varchar(25) NOT NULL,
    prior_version bigint NOT NULL,
    applied_state varchar(25) NOT NULL,
    applied_version bigint NOT NULL,
    actor_reference varchar(150) NOT NULL,
    reason varchar(500) NOT NULL,
    approval_reference varchar(150),
    effective_at timestamptz(6) NOT NULL,
    recorded_at timestamptz(6) NOT NULL,
    CONSTRAINT business_lifecycle_cascade_snapshot_operation_fk
        FOREIGN KEY (operation_id) REFERENCES business_lifecycle_history(operation_id)
        DEFERRABLE INITIALLY DEFERRED,
    CONSTRAINT business_lifecycle_cascade_snapshot_pair UNIQUE (operation_id, snapshot_id),
    CONSTRAINT business_lifecycle_cascade_snapshot_shape CHECK (
        prior_state IN ('Active', 'Suspended', 'Deactivated') AND
        applied_state IN ('Suspended', 'Deactivated') AND applied_state <> prior_state AND
        prior_version > 0 AND applied_version = prior_version + 1 AND
        length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0
    )
);

CREATE TABLE business_lifecycle_cascade_children (
    operation_id uuid NOT NULL REFERENCES business_lifecycle_cascade_snapshots(operation_id) ON DELETE RESTRICT,
    snapshot_id uuid NOT NULL,
    business_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    kind varchar(20) NOT NULL,
    parent_organization_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    prior_state varchar(25) NOT NULL,
    prior_version bigint NOT NULL,
    applied_state varchar(25) NOT NULL,
    applied_version bigint,
    applied_operation_id uuid,
    changed_by_operation boolean NOT NULL,
    PRIMARY KEY (operation_id, business_id),
    CONSTRAINT business_lifecycle_cascade_child_snapshot_fk
        FOREIGN KEY (operation_id, snapshot_id)
        REFERENCES business_lifecycle_cascade_snapshots(operation_id, snapshot_id) ON DELETE RESTRICT,
    CONSTRAINT business_lifecycle_cascade_child_kind CHECK (
        kind IN ('distributor', 'shop') AND
        prior_state IN ('Draft', 'Pending Verification', 'Active', 'Suspended', 'Deactivated', 'Closed') AND
        applied_state IN ('Draft', 'Pending Verification', 'Active', 'Suspended', 'Deactivated', 'Closed')
    ),
    CONSTRAINT business_lifecycle_cascade_child_version CHECK (
        prior_version > 0 AND
        ((changed_by_operation AND applied_version = prior_version + 1 AND applied_operation_id IS NOT NULL) OR
         (NOT changed_by_operation AND applied_version IS NULL AND applied_operation_id IS NULL AND applied_state = prior_state))
    ),
    CONSTRAINT business_lifecycle_cascade_child_event_fk
        FOREIGN KEY (applied_operation_id) REFERENCES business_lifecycle_history(operation_id)
        DEFERRABLE INITIALLY DEFERRED
);

CREATE TABLE business_lifecycle_cascade_mappings (
    operation_id uuid NOT NULL REFERENCES business_lifecycle_cascade_snapshots(operation_id) ON DELETE RESTRICT,
    snapshot_id uuid NOT NULL,
    mapping_id uuid NOT NULL REFERENCES business_mappings(id) ON DELETE RESTRICT,
    distributor_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    shop_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    prior_state varchar(20) NOT NULL,
    prior_version bigint NOT NULL,
    expires_at timestamptz(6) NOT NULL,
    applied_state varchar(20) NOT NULL,
    applied_version bigint,
    applied_operation_id uuid,
    changed_by_operation boolean NOT NULL,
    PRIMARY KEY (operation_id, mapping_id),
    CONSTRAINT business_lifecycle_cascade_mapping_snapshot_fk
        FOREIGN KEY (operation_id, snapshot_id)
        REFERENCES business_lifecycle_cascade_snapshots(operation_id, snapshot_id) ON DELETE RESTRICT,
    CONSTRAINT business_lifecycle_cascade_mapping_state CHECK (
        prior_state IN ('Pending', 'Active', 'Rejected', 'Withdrawn', 'Expired', 'Deactivated', 'Terminated') AND
        applied_state IN ('Pending', 'Active', 'Rejected', 'Withdrawn', 'Expired', 'Deactivated', 'Terminated')
    ),
    CONSTRAINT business_lifecycle_cascade_mapping_version CHECK (
        prior_version > 0 AND
        ((changed_by_operation AND prior_state = 'Active' AND applied_state = 'Deactivated' AND
          applied_version = prior_version + 1 AND applied_operation_id IS NOT NULL) OR
         (NOT changed_by_operation AND applied_version IS NULL AND applied_operation_id IS NULL AND applied_state = prior_state))
    ),
    CONSTRAINT business_lifecycle_cascade_mapping_event_fk
        FOREIGN KEY (applied_operation_id) REFERENCES business_mapping_history(operation_id)
        DEFERRABLE INITIALLY DEFERRED
);

ALTER TABLE business_lifecycle_history ADD COLUMN snapshot_id uuid;
ALTER TABLE business_lifecycle_history ADD CONSTRAINT business_lifecycle_history_snapshot_fk
    FOREIGN KEY (snapshot_id) REFERENCES business_lifecycle_cascade_snapshots(snapshot_id)
    DEFERRABLE INITIALLY DEFERRED;

CREATE FUNCTION cbms_business_cascade_snapshot_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Business lifecycle snapshots require preservation';
    RETURN NULL;
END $$;
CREATE TRIGGER business_lifecycle_cascade_snapshot_no_change
    BEFORE UPDATE OR DELETE ON business_lifecycle_cascade_snapshots
    FOR EACH ROW EXECUTE FUNCTION cbms_business_cascade_snapshot_immutable();
CREATE TRIGGER business_lifecycle_cascade_snapshot_no_truncate
    BEFORE TRUNCATE ON business_lifecycle_cascade_snapshots
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_business_cascade_snapshot_immutable();
CREATE TRIGGER business_lifecycle_cascade_child_no_change
    BEFORE UPDATE OR DELETE ON business_lifecycle_cascade_children
    FOR EACH ROW EXECUTE FUNCTION cbms_business_cascade_snapshot_immutable();
CREATE TRIGGER business_lifecycle_cascade_child_no_truncate
    BEFORE TRUNCATE ON business_lifecycle_cascade_children
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_business_cascade_snapshot_immutable();
CREATE TRIGGER business_lifecycle_cascade_mapping_no_change
    BEFORE UPDATE OR DELETE ON business_lifecycle_cascade_mappings
    FOR EACH ROW EXECUTE FUNCTION cbms_business_cascade_snapshot_immutable();
CREATE TRIGGER business_lifecycle_cascade_mapping_no_truncate
    BEFORE TRUNCATE ON business_lifecycle_cascade_mappings
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_business_cascade_snapshot_immutable();

CREATE FUNCTION cbms_business_lifecycle_snapshot_complete(
    target_operation uuid, target_parent uuid, prior_state_value text, applied_state_value text,
    prior_version_value bigint, applied_version_value bigint
) RETURNS boolean LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM business_lifecycle_cascade_snapshots snapshot
        WHERE snapshot.operation_id = target_operation
          AND snapshot.parent_organization_id = target_parent
          AND snapshot.prior_state = prior_state_value
          AND snapshot.applied_state = applied_state_value
          AND snapshot.prior_version = prior_version_value
          AND snapshot.applied_version = applied_version_value
    ) THEN
        RETURN false;
    END IF;

    IF EXISTS (
        SELECT 1 FROM business_entities child
        LEFT JOIN business_lifecycle_cascade_children snapshot_child
          ON snapshot_child.operation_id = target_operation AND snapshot_child.business_id = child.id
        WHERE child.parent_organization_id = target_parent
          AND (snapshot_child.business_id IS NULL OR child.kind <> snapshot_child.kind OR
            snapshot_child.parent_organization_id <> target_parent OR
            (applied_state_value = 'Suspended' AND
              (snapshot_child.applied_state <> CASE WHEN snapshot_child.prior_state = 'Active' THEN 'Suspended' ELSE snapshot_child.prior_state END OR
               snapshot_child.changed_by_operation <> (snapshot_child.prior_state = 'Active'))) OR
            (applied_state_value = 'Deactivated' AND
              (snapshot_child.applied_state <> CASE WHEN snapshot_child.prior_state IN ('Deactivated', 'Closed') THEN snapshot_child.prior_state ELSE 'Deactivated' END OR
               snapshot_child.changed_by_operation <> (snapshot_child.prior_state NOT IN ('Deactivated', 'Closed')))) OR
            child.state <> snapshot_child.applied_state OR
            child.version <> CASE WHEN snapshot_child.changed_by_operation THEN snapshot_child.applied_version ELSE snapshot_child.prior_version END OR
            (snapshot_child.changed_by_operation AND
              (child.lifecycle_operation_id <> snapshot_child.applied_operation_id OR
               child.parent_causation_operation_id <> target_operation OR NOT EXISTS (
                 SELECT 1 FROM business_lifecycle_cascade_snapshots evidence
                 WHERE evidence.operation_id = target_operation
                   AND evidence.actor_reference = child.lifecycle_actor
                   AND evidence.reason = child.lifecycle_reason
                   AND evidence.approval_reference IS NOT DISTINCT FROM child.lifecycle_approval_reference
                   AND evidence.effective_at = child.lifecycle_effective_at
               )))
    ) OR EXISTS (
        SELECT 1 FROM business_lifecycle_cascade_children snapshot_child
        LEFT JOIN business_entities child ON child.id = snapshot_child.business_id
        WHERE snapshot_child.operation_id = target_operation
          AND (child.id IS NULL OR child.parent_organization_id <> target_parent OR child.kind <> snapshot_child.kind)
    ) THEN
        RETURN false;
    END IF;

    IF EXISTS (
        SELECT 1 FROM business_mappings mapping
        WHERE (EXISTS (SELECT 1 FROM business_lifecycle_cascade_children child
                       WHERE child.operation_id = target_operation AND child.business_id = mapping.distributor_id) OR
               EXISTS (SELECT 1 FROM business_lifecycle_cascade_children child
                       WHERE child.operation_id = target_operation AND child.business_id = mapping.shop_id))
          AND NOT EXISTS (SELECT 1 FROM business_lifecycle_cascade_mappings snapshot_mapping
                          WHERE snapshot_mapping.operation_id = target_operation AND snapshot_mapping.mapping_id = mapping.id)
    ) OR EXISTS (
        SELECT 1 FROM business_lifecycle_cascade_mappings snapshot_mapping
        LEFT JOIN business_mappings mapping ON mapping.id = snapshot_mapping.mapping_id
        WHERE snapshot_mapping.operation_id = target_operation
          AND (mapping.id IS NULL OR mapping.distributor_id <> snapshot_mapping.distributor_id OR
               mapping.shop_id <> snapshot_mapping.shop_id OR mapping.expires_at <> snapshot_mapping.expires_at OR
               mapping.state <> CASE WHEN snapshot_mapping.changed_by_operation THEN snapshot_mapping.applied_state ELSE snapshot_mapping.prior_state END OR
               mapping.version <> CASE WHEN snapshot_mapping.changed_by_operation THEN snapshot_mapping.applied_version ELSE snapshot_mapping.prior_version END OR
               (snapshot_mapping.changed_by_operation AND
                 (mapping.lifecycle_operation_id <> snapshot_mapping.applied_operation_id OR
                  mapping.parent_causation_operation_id <> target_operation OR NOT EXISTS (
                    SELECT 1 FROM business_lifecycle_cascade_snapshots evidence
                    WHERE evidence.operation_id = target_operation
                      AND evidence.actor_reference = mapping.lifecycle_actor
                      AND evidence.reason = mapping.lifecycle_reason
                      AND evidence.effective_at = mapping.lifecycle_effective_at
                  ))) OR
               (snapshot_mapping.prior_state = 'Active' AND
                 snapshot_mapping.changed_by_operation <> (EXISTS (
                    SELECT 1 FROM business_lifecycle_cascade_children changed_child
                    WHERE changed_child.operation_id = target_operation AND changed_child.changed_by_operation AND
                      changed_child.business_id IN (mapping.distributor_id, mapping.shop_id)
                 ))))
    ) THEN
        RETURN false;
    END IF;

    RETURN true;
END $$;

CREATE OR REPLACE FUNCTION cbms_business_lifecycle() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE operation_snapshot_id uuid;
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

    operation_snapshot_id := CASE
        WHEN NEW.parent_causation_operation_id IS NOT NULL THEN
            (SELECT snapshot_id FROM business_lifecycle_cascade_snapshots WHERE operation_id = NEW.parent_causation_operation_id)
        ELSE
            (SELECT snapshot_id FROM business_lifecycle_cascade_snapshots WHERE operation_id = NEW.lifecycle_operation_id)
    END;
    IF OLD.kind = 'organization' AND NEW.state IN ('Suspended', 'Deactivated') AND
       NOT cbms_business_lifecycle_snapshot_complete(
           NEW.lifecycle_operation_id, OLD.id, OLD.state, NEW.state, OLD.version, NEW.version
       ) THEN
        RAISE EXCEPTION 'Parent lifecycle cascade snapshot is incomplete or stale';
    END IF;
    IF OLD.kind = 'organization' AND NEW.state IN ('Suspended', 'Deactivated') AND NOT EXISTS (
        SELECT 1 FROM business_lifecycle_cascade_snapshots snapshot
        WHERE snapshot.operation_id = NEW.lifecycle_operation_id
          AND snapshot.actor_reference = NEW.lifecycle_actor
          AND snapshot.reason = NEW.lifecycle_reason
          AND snapshot.approval_reference IS NOT DISTINCT FROM NEW.lifecycle_approval_reference
          AND snapshot.effective_at = NEW.lifecycle_effective_at
    ) THEN
        RAISE EXCEPTION 'Parent lifecycle evidence does not match its immutable snapshot';
    END IF;
    IF OLD.kind = 'organization' AND NEW.state NOT IN ('Suspended', 'Deactivated') AND
       EXISTS (SELECT 1 FROM business_entities WHERE parent_organization_id = OLD.id AND state <> 'Closed') THEN
        RAISE EXCEPTION 'Parent lifecycle requires individually Closed children or exact restoration';
    END IF;

    INSERT INTO business_lifecycle_history (
        operation_id, business_id, prior_state, next_state, version, actor_reference, reason,
        approval_reference, effective_at, recorded_at, parent_causation_operation_id, snapshot_id
    ) VALUES (
        NEW.lifecycle_operation_id, NEW.id, OLD.state, NEW.state, NEW.version, NEW.lifecycle_actor,
        NEW.lifecycle_reason, NEW.lifecycle_approval_reference, NEW.lifecycle_effective_at,
        clock_timestamp(), NEW.parent_causation_operation_id, operation_snapshot_id
    );
    RETURN NEW;
END $$;

ALTER TABLE business_lifecycle_cascade_snapshots ENABLE ROW LEVEL SECURITY;
ALTER TABLE business_lifecycle_cascade_children ENABLE ROW LEVEL SECURITY;
ALTER TABLE business_lifecycle_cascade_mappings ENABLE ROW LEVEL SECURITY;
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Business lifecycle snapshots are immutable preservation evidence.');
    }
};
