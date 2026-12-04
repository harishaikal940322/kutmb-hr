<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Calendar zero-session cancellation requires MySQL.');
        }
        $name = 'leave_requests_state_transition';
        $body = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->where('TRIGGER_NAME', $name)->value('ACTION_STATEMENT');
        $anchor = "IF transition_valid = FALSE THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The leave request workflow transition is invalid'; END IF;";
        if (! is_string($body) || substr_count($body, $anchor) !== 1) {
            throw new RuntimeException('Inspect installed request transition trigger before enabling zero-session cancellation.');
        }
        $branch = <<<'SQL'
IF transition_valid = FALSE AND OLD.leave_type = 'AL'
AND OLD.status IN ('WAITING_UNIT_MANAGER_SUPPORT','WAITING_GENERAL_MANAGER_SUPPORT','WAITING_GENERAL_MANAGER_FINAL','WAITING_SECRETARY_FINAL')
AND OLD.current_step_order >= 1 AND OLD.attendance_review_required = 0
AND NEW.status = 'CANCELLED' AND NEW.current_step_order IS NULL AND NEW.current_revision = OLD.current_revision
AND NEW.attendance_review_required = OLD.attendance_review_required
AND EXISTS (
    SELECT 1 FROM leave_calendar_pending_cases c
    JOIN leave_calendar_supersessions s ON s.replacement_version_id = c.calendar_version_id AND s.activated_by = c.actor_id
    JOIN leave_request_revisions r ON r.id = c.old_revision_id AND r.request_id = OLD.id AND r.revision = OLD.current_revision
    JOIN leave_reservations b ON b.id = c.old_reservation_id AND b.id = r.reservation_id
    JOIN leave_reservation_events e ON e.reservation_id = b.id AND e.event_code = 'RELEASED'
    JOIN leave_balance_operations o ON o.id = e.balance_operation_id AND o.actor_id = c.actor_id
    WHERE c.request_id = OLD.id AND c.actor_id <> OLD.requester_user_id
      AND c.new_units = 0 AND c.new_slots_hash = SHA2('[]',256)
      AND b.status = 'RELEASED' AND b.active_request_key IS NULL AND b.employee_id = OLD.employee_id
      AND b.annual_account_id = c.annual_account_id AND b.tabung_account_id = c.tabung_account_id
      AND o.operation_type = 'RELEASE' AND o.operation_key = CONCAT('calendar:',c.id,':release')
      AND NOT EXISTS (SELECT 1 FROM leave_reservations hold_row WHERE hold_row.active_request_key = OLD.request_key)
      AND NOT EXISTS (SELECT 1 FROM leave_calendar_pending_results result WHERE result.case_id = c.id)
      AND (SELECT COUNT(*) FROM leave_request_days d WHERE d.revision_id = r.id) = b.requested_units
      AND b.requested_units > 0
      AND NOT EXISTS (
          SELECT 1 FROM leave_request_days d WHERE d.revision_id = r.id
          AND (d.leave_date <= CURRENT_DATE() OR NOT EXISTS (
              SELECT 1 FROM leave_calendar_days h WHERE h.calendar_version_id = c.calendar_version_id
              AND h.date = d.leave_date AND h.cancelled_at IS NULL AND h.cancelled_by IS NULL
          ))
      )
      AND (SELECT COUNT(*) FROM leave_workflow_actions a WHERE a.revision_id = r.id) = OLD.current_step_order - 1
      AND NOT EXISTS (
          SELECT 1 FROM leave_workflow_actions a JOIN leave_approval_steps st ON st.id = a.approval_step_id AND st.revision_id = a.revision_id
          WHERE a.revision_id = r.id AND (st.step_order >= OLD.current_step_order OR st.is_final <> 0 OR a.action_code NOT IN ('SUPPORT','NOT_SUPPORT'))
      )
) THEN SET transition_valid = TRUE; END IF;
SQL;
        // The column is unsigned; zero is reserved for the explicit terminal path above.
        $constraint = DB::table('information_schema.TABLE_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'leave_calendar_pending_cases')->where('CONSTRAINT_NAME', 'lcpc_units')->exists();
        if ($constraint) DB::statement('ALTER TABLE leave_calendar_pending_cases DROP CHECK lcpc_units');
        DB::unprepared('DROP TRIGGER '.$name);
        try {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.str_replace($anchor, $branch."\n".$anchor, $body));
        } catch (\Throwable $e) {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);
            throw $e;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar zero-session cancellation history is forward-only.');
    }
};
