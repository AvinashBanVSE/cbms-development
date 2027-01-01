<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE business_lifecycle_cascade_restorations (
    restore_operation_id uuid PRIMARY KEY,
    original_operation_id uuid NOT NULL,
    snapshot_id uuid NOT NULL,
    parent_organization_id uuid NOT NULL REFERENCES business_entities(id) ON DELETE RESTRICT,
    prior_state varchar(25) NOT NULL,
    prior_version bigint NOT NULL,
    applied_state varchar(25) NOT NULL CHECK (applied_state = 'Active'),
    applied_version bigint NOT NULL,
    actor_reference varchar(150) NOT NULL,
    reason varchar(500) NOT NULL,
    approval_reference varchar(150),
    effective_at timestamptz(6) NOT NULL,
    recorded_at timestamptz(6) NOT NULL,
    CONSTRAINT business_lifecycle_restoration_snapshot_fk
        FOREIGN KEY (original_operation_id, snapshot_id)
        REFERENCES business_lifecycle_cascade_snapshots(operation_id, snapshot_id) ON DELETE RESTRICT,
    CONSTRAINT business_lifecycle_restoration_history_fk
        FOREIGN KEY (restore_operation_id) REFERENCES business_lifecycle_history(operation_id)
        DEFERRABLE INITIALLY DEFERRED,
    CONSTRAINT business_lifecycle_restoration_shape CHECK (
        prior_state IN ('Suspended', 'Deactivated') AND prior_version > 0 AND
        applied_version = prior_version + 1 AND length(btrim(actor_reference)) > 0 AND
        length(btrim(reason)) > 0
    )
);

CREATE FUNCTION cbms_business_restoration_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Business lifecycle restoration evidence requires preservation';
    RETURN NULL;
END $$;
CREATE TRIGGER business_lifecycle_restoration_no_change
    BEFORE UPDATE OR DELETE ON business_lifecycle_cascade_restorations
    FOR EACH ROW EXECUTE FUNCTION cbms_business_restoration_immutable();
CREATE TRIGGER business_lifecycle_restoration_no_truncate
    BEFORE TRUNCATE ON business_lifecycle_cascade_restorations
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_business_restoration_immutable();
ALTER TABLE business_lifecycle_cascade_restorations ENABLE ROW LEVEL SECURITY;

CREATE OR REPLACE FUNCTION cbms_business_lifecycle() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    operation_snapshot_id uuid;
    restoration business_lifecycle_cascade_restorations%ROWTYPE;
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
    IF OLD.kind = 'organization' AND OLD.state IN ('Suspended', 'Deactivated') AND NEW.state = 'Active' THEN
        SELECT * INTO restoration FROM business_lifecycle_cascade_restorations
        WHERE restore_operation_id = NEW.lifecycle_operation_id;
        IF restoration.restore_operation_id IS NULL OR
           restoration.parent_organization_id <> OLD.id OR restoration.prior_state <> OLD.state OR
           restoration.prior_version <> OLD.version OR restoration.applied_version <> NEW.version OR
           restoration.applied_state <> NEW.state OR restoration.actor_reference <> NEW.lifecycle_actor OR
           restoration.reason <> NEW.lifecycle_reason OR
           restoration.approval_reference IS DISTINCT FROM NEW.lifecycle_approval_reference OR
           restoration.effective_at <> NEW.lifecycle_effective_at OR
           NEW.parent_causation_operation_id <> restoration.original_operation_id OR
           NOT EXISTS (SELECT 1 FROM business_lifecycle_cascade_snapshots snapshot
                       WHERE snapshot.operation_id = restoration.original_operation_id
                         AND snapshot.snapshot_id = restoration.snapshot_id
                         AND snapshot.parent_organization_id = OLD.id
                         AND snapshot.applied_state = OLD.state AND snapshot.applied_version = OLD.version)
        THEN
            RAISE EXCEPTION 'Parent restoration does not match exact immutable cascade evidence';
        END IF;
        IF EXISTS (
            SELECT 1 FROM business_entities child
            LEFT JOIN business_lifecycle_cascade_children evidence
              ON evidence.operation_id = restoration.original_operation_id AND evidence.business_id = child.id
            WHERE child.parent_organization_id = OLD.id AND
              (evidence.business_id IS NULL OR evidence.kind <> child.kind OR
               evidence.parent_organization_id <> OLD.id)
        ) OR EXISTS (
            SELECT 1 FROM business_lifecycle_cascade_children evidence
            LEFT JOIN business_entities child ON child.id = evidence.business_id
            WHERE evidence.operation_id = restoration.original_operation_id AND
              (child.id IS NULL OR child.parent_organization_id <> OLD.id OR child.kind <> evidence.kind)
        ) THEN
            RAISE EXCEPTION 'Parent restoration child set differs from exact cascade snapshot';
        END IF;
        operation_snapshot_id := restoration.snapshot_id;
    ELSIF OLD.kind = 'organization' AND EXISTS (
        SELECT 1 FROM business_entities WHERE parent_organization_id = OLD.id AND state <> 'Closed'
    ) THEN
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
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Business lifecycle restoration evidence is immutable preservation data.');
    }
};
