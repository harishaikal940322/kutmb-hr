<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        if (DB::getDriverName()!=='mysql') throw new RuntimeException('Calendar same-day EL requires MySQL.');
        $name='leave_requests_state_transition';
        $body=DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA',DB::getDatabaseName())->where('TRIGGER_NAME',$name)->value('ACTION_STATEMENT');
        $anchor='day_row.leave_date>=CURRENT_DATE() OR YEAR(day_row.leave_date)<>YEAR(CURRENT_DATE())';
        if (!is_string($body)||substr_count($body,$anchor)!==4) throw new RuntimeException('Inspect installed EL-specific calendar date guards before enabling ended same-day sessions.');
        // Explicit Malaysia wall-clock time, independent of the SQL connection timezone.
        $today="DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR)";
        $clock="TIME(UTC_TIMESTAMP() + INTERVAL 8 HOUR)";
        $schedule="p.effective_from<=day_row.leave_date AND (p.effective_to IS NULL OR p.effective_to>=day_row.leave_date) AND p.schedule_simulated_at IS NOT NULL AND p.schedule_simulated_by IS NOT NULL AND p.cancelled_at IS NULL AND p.cancelled_by IS NULL";
        $replacement="day_row.leave_date>{$today} OR YEAR(day_row.leave_date)<>YEAR({$today}) OR (day_row.leave_date={$today} AND ((SELECT COUNT(*) FROM leave_policy_versions p WHERE {$schedule})<>1 OR NOT EXISTS (SELECT 1 FROM leave_policy_versions p WHERE {$schedule} AND p.work_start<p.session_boundary AND p.session_boundary<p.work_end AND ((day_row.session_code='AM' AND p.session_boundary<={$clock}) OR (day_row.session_code='PM' AND p.work_end<={$clock})))))";
        DB::unprepared('DROP TRIGGER '.$name);
        try {
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.str_replace($anchor,$replacement,$body));
        } catch(\Throwable $e){
            DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);
            throw $e;
        }
    }
    public function down():void{throw new RuntimeException('Calendar same-day EL guard is forward-only.');}
};
