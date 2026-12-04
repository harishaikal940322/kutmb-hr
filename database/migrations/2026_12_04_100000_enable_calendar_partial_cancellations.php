<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Calendar partial cancellation requires MySQL.');
        }
        $name = 'leave_request_partial_cancellations_state_transition';
        $body = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->where('TRIGGER_NAME', $name)->value('ACTION_STATEMENT');
        $anchor = "SELECT COUNT(*) INTO matching_unused_slots FROM leave_request_days WHERE revision_id = NEW.revision_id AND (leave_date > NEW.actual_return_date OR (leave_date = NEW.actual_return_date AND (NEW.actual_return_session = 'AM' OR session_code = 'PM')));";
        if (! is_string($body) || substr_count($body, $anchor) !== 1) {
            throw new RuntimeException('Inspect installed partial cancellation transition guard before extending calendar refunds.');
        }
        $replacement = <<<'SQL'
SELECT COUNT(*) INTO matching_unused_slots FROM leave_request_days AS d
WHERE d.revision_id = NEW.revision_id
AND (d.leave_date > NEW.actual_return_date OR (d.leave_date = NEW.actual_return_date AND (NEW.actual_return_session = 'AM' OR d.session_code = 'PM')))
AND NOT EXISTS (
    SELECT 1 FROM leave_calendar_approved_refund_slots AS f
    JOIN leave_calendar_approved_refunds AS c ON c.id = f.refund_id
    JOIN leave_active_slots AS s ON s.id = f.slot_id AND s.reservation_id = c.reservation_id
    JOIN leave_reservation_slot_allocations AS a ON a.id = f.allocation_id AND a.reservation_id = c.reservation_id
    WHERE c.request_id = NEW.request_id AND c.revision_id = NEW.revision_id
      AND s.status = 'RELEASED' AND s.leave_date = d.leave_date AND s.session_code = d.session_code
      AND a.leave_date = s.leave_date AND a.session_code = s.session_code AND a.units = 1
);
SQL;
        DB::unprepared('DROP TRIGGER '.$name);
        try {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_request_partial_cancellations FOR EACH ROW '.str_replace($anchor, $replacement, $body));
        } catch (\Throwable $e) {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_request_partial_cancellations FOR EACH ROW '.$body);
            throw $e;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar partial cancellation history is forward-only.');
    }
};
