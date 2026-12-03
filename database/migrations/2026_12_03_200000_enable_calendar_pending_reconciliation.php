<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Calendar pending reconciliation requires the installed MySQL workflow guard.');
        }
        $body = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->where('TRIGGER_NAME', 'leave_requests_state_transition')->value('ACTION_STATEMENT');
        $identity = "(NEW.current_revision <> OLD.current_revision AND NOT (OLD.leave_type = 'AL' AND OLD.status = 'DRAFT' AND OLD.current_step_order IS NULL AND NEW.current_revision = OLD.current_revision + 1 AND NEW.current_step_order = 1 AND NEW.status IN ('WAITING_UNIT_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_SUPPORT', 'WAITING_GENERAL_MANAGER_FINAL', 'WAITING_SECRETARY_FINAL')))";
        $terminal = "IF transition_valid = FALSE THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The leave request workflow transition is invalid'; END IF;";
        if (! is_string($body) || substr_count($body, $identity) !== 1 || substr_count($body, $terminal) !== 1) {
            throw new RuntimeException('Inspect SHOW CREATE TRIGGER leave_requests_state_transition; expected guards not found.');
        }

        Schema::create('leave_calendar_pending_cases', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('calendar_version_id');
            $table->unsignedBigInteger('request_id');
            $table->unsignedBigInteger('old_revision_id');
            $table->unsignedBigInteger('old_reservation_id');
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('annual_account_id');
            $table->unsignedBigInteger('tabung_account_id');
            $table->string('new_slots_hash', 64);
            $table->unsignedInteger('new_units');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['calendar_version_id', 'request_id'], 'lcpc_once');
            $table->foreign('calendar_version_id', 'lcpc_calendar_fk')->references('replacement_version_id')->on('leave_calendar_supersessions')->restrictOnDelete();
            foreach (['request_id' => 'leave_requests', 'old_revision_id' => 'leave_request_revisions', 'old_reservation_id' => 'leave_reservations', 'actor_id' => 'users', 'annual_account_id' => 'leave_annual_accounts', 'tabung_account_id' => 'leave_tabung_accounts'] as $column => $target) {
                $table->foreign($column, 'lcpc_'.$column.'_fk')->references('id')->on($target)->restrictOnDelete();
            }
        });
        Schema::create('leave_calendar_pending_results', function (Blueprint $table): void {
            $table->unsignedBigInteger('case_id')->primary();
            $table->unsignedBigInteger('new_revision_id')->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign('case_id', 'lcpr_case_fk')->references('id')->on('leave_calendar_pending_cases')->restrictOnDelete();
            $table->foreign('new_revision_id', 'lcpr_revision_fk')->references('id')->on('leave_request_revisions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE leave_calendar_pending_cases ADD CONSTRAINT lcpc_units CHECK (new_units > 0)');
        foreach (['leave_calendar_pending_cases' => 'lcpc', 'leave_calendar_pending_results' => 'lcpr'] as $table => $prefix) {
            DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar reconciliation history is immutable'");
            DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar reconciliation history is immutable'");
        }

        $valid = <<<'SQL'
(OLD.leave_type = 'AL' AND OLD.status IN ('WAITING_UNIT_MANAGER_SUPPORT','WAITING_GENERAL_MANAGER_SUPPORT','WAITING_GENERAL_MANAGER_FINAL','WAITING_SECRETARY_FINAL')
 AND OLD.current_step_order = 1 AND OLD.current_revision = 1 AND OLD.attendance_review_required = 0
 AND NEW.current_revision = OLD.current_revision + 1 AND NEW.current_step_order = 1 AND NEW.attendance_review_required = OLD.attendance_review_required
 AND EXISTS (
 SELECT 1 FROM leave_calendar_pending_cases c
 JOIN leave_calendar_pending_results result ON result.case_id = c.id
 JOIN leave_calendar_supersessions supersession ON supersession.replacement_version_id = c.calendar_version_id AND supersession.activated_by = c.actor_id
 JOIN leave_request_revisions old_revision ON old_revision.id = c.old_revision_id AND old_revision.request_id = OLD.id AND old_revision.revision = OLD.current_revision
 JOIN leave_reservations released ON released.id = c.old_reservation_id AND released.id = old_revision.reservation_id AND released.status = 'RELEASED'
 JOIN leave_request_revisions new_revision ON new_revision.id = result.new_revision_id AND new_revision.request_id = OLD.id AND new_revision.revision = NEW.current_revision AND new_revision.created_by = c.actor_id AND new_revision.requested_units = c.new_units
 JOIN leave_reservations active ON active.id = new_revision.reservation_id AND active.request_key = OLD.request_key AND active.revision = NEW.current_revision AND active.status = 'ACTIVE' AND active.active_request_key = OLD.request_key AND active.created_by = c.actor_id AND active.requested_units = c.new_units
 JOIN leave_approval_steps step ON step.revision_id = new_revision.id AND step.step_order = 1
 JOIN approval_assignments assignment ON assignment.id = step.assignment_id AND assignment.user_id = step.assignee_user_id AND assignment.office_code = step.office_code AND assignment.effective_from <= CURRENT_DATE() AND (assignment.effective_to IS NULL OR assignment.effective_to >= CURRENT_DATE())
 WHERE c.request_id = OLD.id AND c.actor_id <> OLD.requester_user_id
 AND NOT EXISTS (SELECT 1 FROM leave_workflow_actions action WHERE action.revision_id = old_revision.id)
 AND NOT EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id = old_revision.id AND day_row.leave_date <= CURRENT_DATE())
 AND ((NEW.status = 'WAITING_UNIT_MANAGER_SUPPORT' AND step.stage_code = 'UNIT_MANAGER_SUPPORT') OR (NEW.status = 'WAITING_GENERAL_MANAGER_SUPPORT' AND step.stage_code = 'GENERAL_MANAGER_SUPPORT') OR (NEW.status = 'WAITING_GENERAL_MANAGER_FINAL' AND step.stage_code = 'GENERAL_MANAGER_FINAL') OR (NEW.status = 'WAITING_SECRETARY_FINAL' AND step.stage_code = 'SECRETARY_FINAL'))
 ))
SQL;
        $replacement = str_replace($identity, '(' . $identity . ' AND NOT '.$valid.')', $body);
        $replacement = str_replace($terminal, 'IF transition_valid = FALSE AND '.$valid." THEN SET transition_valid = TRUE; END IF;\n".$terminal, $replacement);
        DB::unprepared('DROP TRIGGER leave_requests_state_transition');
        try {
            DB::unprepared('CREATE TRIGGER leave_requests_state_transition BEFORE UPDATE ON leave_requests FOR EACH ROW '.$replacement);
        } catch (\Throwable $exception) {
            DB::unprepared('CREATE TRIGGER leave_requests_state_transition BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);
            throw $exception;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar pending reconciliation history is forward-only.');
    }
};
