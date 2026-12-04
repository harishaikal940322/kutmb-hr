<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Calendar pending support history requires MySQL.');
        }
        $name = 'leave_requests_state_transition';
        $body = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->where('TRIGGER_NAME', $name)->value('ACTION_STATEMENT');
        $step = 'OLD.current_step_order = 1 AND OLD.current_revision >= 1 AND OLD.attendance_review_required = 0';
        $actions = 'AND NOT EXISTS (SELECT 1 FROM leave_workflow_actions action WHERE action.revision_id = old_revision.id)';
        if (! is_string($body) || substr_count($body, $step) !== 2 || substr_count($body, $actions) !== 2) {
            throw new RuntimeException('Inspect installed calendar pending transition predicates before extending prior support.');
        }
        $history = <<<'SQL'
AND (SELECT COUNT(*) FROM leave_workflow_actions action WHERE action.revision_id = old_revision.id) = OLD.current_step_order - 1
AND NOT EXISTS (
    SELECT 1 FROM leave_workflow_actions action
    JOIN leave_approval_steps prior_step ON prior_step.id = action.approval_step_id AND prior_step.revision_id = action.revision_id
    WHERE action.revision_id = old_revision.id
      AND (prior_step.step_order >= OLD.current_step_order OR prior_step.is_final <> 0 OR action.action_code NOT IN ('SUPPORT','NOT_SUPPORT'))
)
AND EXISTS (
    SELECT 1 FROM leave_approval_steps current_step
    WHERE current_step.revision_id = old_revision.id AND current_step.step_order = OLD.current_step_order
      AND ((OLD.status = 'WAITING_UNIT_MANAGER_SUPPORT' AND current_step.stage_code = 'UNIT_MANAGER_SUPPORT')
        OR (OLD.status = 'WAITING_GENERAL_MANAGER_SUPPORT' AND current_step.stage_code = 'GENERAL_MANAGER_SUPPORT')
        OR (OLD.status = 'WAITING_GENERAL_MANAGER_FINAL' AND current_step.stage_code = 'GENERAL_MANAGER_FINAL')
        OR (OLD.status = 'WAITING_SECRETARY_FINAL' AND current_step.stage_code = 'SECRETARY_FINAL'))
)
SQL;
        $replacement = str_replace($step, 'OLD.current_step_order >= 1 AND OLD.current_revision >= 1 AND OLD.attendance_review_required = 0', $body);
        // Keep the new revision at step 1 and every existing lineage/account/approval guard.
        $replacement = str_replace($actions, $history, $replacement);
        DB::unprepared('DROP TRIGGER '.$name);
        try {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$replacement);
        } catch (\Throwable $e) {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);
            throw $e;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar pending reconciliation history is forward-only.');
    }
};
