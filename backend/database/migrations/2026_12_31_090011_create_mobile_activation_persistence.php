<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_mobile_activations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('instance_key', 150);
            $table->unsignedBigInteger('generation');
            $table->string('state', 10);
            $table->string('action', 20);
            $table->uuid('event_id');
            $table->uuid('operation_id');
            $table->uuid('prior_activation_id')->nullable();
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('effective_at', 6);
            $table->timestampTz('activated_at', 6);
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->foreign('user_id')->references('id')->on('user_masters')->restrictOnDelete();
            $table->foreign('prior_activation_id')->references('id')->on('user_mobile_activations')->restrictOnDelete();
            $table->index(['user_id', 'state', 'generation']);
        });
        DB::statement("ALTER TABLE user_mobile_activations ADD CONSTRAINT user_mobile_activation_shape CHECK (length(btrim(instance_key)) > 0 AND instance_key = btrim(instance_key) AND instance_key !~ '[[:cntrl:]]' AND generation > 0 AND state IN ('Active','Revoked') AND action IN ('Activated','Replaced','Revoked','AccountRevoked') AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0 AND ((state = 'Active' AND revoked_at IS NULL AND action IN ('Activated','Replaced')) OR (state = 'Revoked' AND revoked_at IS NOT NULL AND action IN ('Revoked','AccountRevoked'))) AND ((action = 'Replaced') = (prior_activation_id IS NOT NULL)))");
        DB::statement("CREATE UNIQUE INDEX user_mobile_activation_one_active_per_user ON user_mobile_activations (user_id) WHERE state = 'Active'");

        Schema::create('user_mobile_activation_history', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->uuid('operation_id');
            $table->uuid('activation_id');
            $table->uuid('prior_activation_id')->nullable();
            $table->uuid('user_id');
            $table->string('action', 20);
            $table->string('actor_reference', 150);
            $table->string('reason', 500);
            $table->timestampTz('effective_at', 6);
            $table->timestampTz('recorded_at', 6);
            $table->jsonb('snapshot');
            $table->foreign('activation_id')->references('id')->on('user_mobile_activations')->restrictOnDelete();
            $table->foreign('prior_activation_id')->references('id')->on('user_mobile_activations')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('user_masters')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE user_mobile_activation_history ADD CONSTRAINT user_mobile_activation_history_shape CHECK (action IN ('Activated','Replaced','Revoked','AccountRevoked') AND length(btrim(actor_reference)) > 0 AND length(btrim(reason)) > 0 AND jsonb_typeof(snapshot) = 'object')");

        DB::unprepared(<<<'SQL'
CREATE FUNCTION cbms_mobile_activation_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE current_generation bigint; account_state text;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Mobile activation history requires preservation';
    END IF;

    IF TG_OP = 'INSERT' THEN
        SELECT c.user_activation_generation, u.state INTO current_generation, account_state
            FROM credential_identities c JOIN user_masters u ON u.id = c.user_id
            WHERE c.user_id = NEW.user_id FOR UPDATE OF c, u;
        IF NEW.state <> 'Active' OR NEW.action NOT IN ('Activated','Replaced') OR
            ((NEW.action = 'Replaced') <> (NEW.prior_activation_id IS NOT NULL)) OR
            NEW.generation IS DISTINCT FROM current_generation OR account_state <> 'Active'
            OR NEW.revoked_at IS NOT NULL OR NEW.generation < 1 OR length(btrim(NEW.actor_reference)) = 0
            OR length(btrim(NEW.reason)) = 0 THEN
            RAISE EXCEPTION 'Mobile activation requires current eligible account generation';
        END IF;
        RETURN NEW;
    END IF;

    IF NEW.id IS DISTINCT FROM OLD.id OR NEW.user_id IS DISTINCT FROM OLD.user_id OR
        NEW.instance_key IS DISTINCT FROM OLD.instance_key OR NEW.generation IS DISTINCT FROM OLD.generation OR
        NEW.activated_at IS DISTINCT FROM OLD.activated_at OR OLD.state <> 'Active' OR NEW.state <> 'Revoked' OR
        NEW.revoked_at IS NULL OR NEW.event_id IS NULL OR NEW.event_id = OLD.event_id OR
        NEW.operation_id IS NULL OR NEW.action NOT IN ('Revoked','AccountRevoked') OR NEW.prior_activation_id IS NOT NULL OR
        length(btrim(NEW.actor_reference)) = 0 OR length(btrim(NEW.reason)) = 0 THEN
        RAISE EXCEPTION 'Mobile activation transition or identity is invalid';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER user_mobile_activation_guard BEFORE INSERT OR UPDATE OR DELETE ON user_mobile_activations
    FOR EACH ROW EXECUTE FUNCTION cbms_mobile_activation_guard();
CREATE FUNCTION cbms_mobile_activation_history_capture() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO user_mobile_activation_history (event_id, operation_id, activation_id, prior_activation_id,
        user_id, action, actor_reference, reason, effective_at, recorded_at, snapshot)
    VALUES (NEW.event_id, NEW.operation_id, NEW.id, NEW.prior_activation_id, NEW.user_id, NEW.action,
        NEW.actor_reference, NEW.reason, NEW.effective_at, clock_timestamp(),
        jsonb_build_object('instance_key', NEW.instance_key, 'generation', NEW.generation,
            'state', NEW.state, 'prior_activation_id', NEW.prior_activation_id));
    RETURN NULL;
END $$;
CREATE TRIGGER user_mobile_activation_history_capture AFTER INSERT OR UPDATE ON user_mobile_activations
    FOR EACH ROW EXECUTE FUNCTION cbms_mobile_activation_history_capture();
CREATE FUNCTION cbms_mobile_activation_no_truncate() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Mobile activation records require preservation';
END $$;
CREATE TRIGGER user_mobile_activation_no_truncate BEFORE TRUNCATE ON user_mobile_activations
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_mobile_activation_no_truncate();

CREATE FUNCTION cbms_mobile_activation_history_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Mobile activation history is append only through an activation transition';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER user_mobile_activation_history_immutable BEFORE INSERT OR UPDATE OR DELETE ON user_mobile_activation_history
    FOR EACH ROW EXECUTE FUNCTION cbms_mobile_activation_history_guard();
CREATE TRIGGER user_mobile_activation_history_no_truncate BEFORE TRUNCATE ON user_mobile_activation_history
    FOR EACH STATEMENT EXECUTE FUNCTION cbms_mobile_activation_history_guard();

CREATE FUNCTION cbms_user_mobile_activation_lifecycle_fence() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.lifecycle_operation_id IS NULL OR NEW.lifecycle_actor IS NULL OR NEW.lifecycle_reason IS NULL OR NEW.lifecycle_at IS NULL THEN
        RAISE EXCEPTION 'User lifecycle evidence is required to revoke Mobile activation';
    END IF;
    UPDATE user_mobile_activations SET state = 'Revoked', operation_id = NEW.lifecycle_operation_id,
        event_id = NEW.lifecycle_operation_id, action = 'AccountRevoked', prior_activation_id = NULL,
        actor_reference = NEW.lifecycle_actor, reason = NEW.lifecycle_reason, effective_at = NEW.lifecycle_at,
        revoked_at = NEW.lifecycle_at, updated_at = NEW.lifecycle_at
        WHERE user_id = NEW.id AND state = 'Active';
    RETURN NULL;
END $$;
CREATE TRIGGER user_mobile_activation_account_lifecycle_fence
    AFTER UPDATE OF state ON user_masters FOR EACH ROW
    WHEN (OLD.state IS DISTINCT FROM NEW.state AND NEW.state IN ('Suspended', 'Deactivated', 'Terminated'))
    EXECUTE FUNCTION cbms_user_mobile_activation_lifecycle_fence();
SQL);

        DB::statement('ALTER TABLE user_mobile_activations ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE user_mobile_activation_history ENABLE ROW LEVEL SECURITY');
    }

    public function down(): void
    {
        throw new RuntimeException('Mobile activation identity and history cannot be destructively rolled back.');
    }
};
