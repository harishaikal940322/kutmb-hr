<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        if(DB::getDriverName()!=='mysql')throw new RuntimeException('Calendar usage resolution requires MySQL.');
        $name='leave_active_slots_state_transition';
        $body=DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA',DB::getDatabaseName())->where('TRIGGER_NAME',$name)->value('ACTION_STATEMENT');
        $anchor='IF partial_cancellation_count = 1 THEN SET transition_valid = TRUE; END IF;';
        if(!is_string($body)||substr_count($body,$anchor)!==1)throw new RuntimeException('Inspect installed slot transition guard.');
        Schema::create('leave_calendar_usage_resolutions',function(Blueprint $t):void{
            $t->id();
            $t->foreignId('case_id')->unique('lcur_case_uq')->constrained('leave_calendar_review_cases',indexName:'lcur_case_fk')->restrictOnDelete();
            $t->foreignId('action_id')->unique('lcur_action_uq')->constrained('leave_calendar_review_actions',indexName:'lcur_action_fk')->restrictOnDelete();
            $t->foreignId('verification_action_id')->constrained('leave_calendar_review_actions',indexName:'lcur_verify_fk')->restrictOnDelete();
            $t->foreignId('refund_id')->nullable()->unique('lcur_refund_uq')->constrained('leave_calendar_approved_refunds',indexName:'lcur_refund_fk')->restrictOnDelete();
            $t->string('preview_token',64);$t->json('snapshot');$t->timestamp('created_at')->useCurrent();
        });
        DB::unprepared("CREATE TRIGGER lcur_no_update BEFORE UPDATE ON leave_calendar_usage_resolutions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar usage resolution immutable'");
        DB::unprepared("CREATE TRIGGER lcur_no_delete BEFORE DELETE ON leave_calendar_usage_resolutions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar usage resolution immutable'");
        DB::statement("ALTER TABLE leave_late_reconciliations DROP CHECK llr_amount_valid, ADD CONSTRAINT llr_amount_valid CHECK (source_kind IN ('RELEASE','ATTENDANCE','HR_ADJUSTMENT','CALENDAR_REFUND') AND eligible_units > 0 AND annual_before >= annual_pending + eligible_units AND tabung_before <= cap_units AND transfer_units + burn_units = eligible_units AND tabung_before + transfer_units <= cap_units AND transfer_units = LEAST(eligible_units, cap_units - tabung_before))");
        $branch=<<<'SQL'
IF EXISTS (
 SELECT 1 FROM leave_calendar_approved_refund_slots f
 JOIN leave_calendar_approved_refunds c ON c.id=f.refund_id
 JOIN leave_calendar_usage_resolutions res ON res.refund_id=c.id
 JOIN leave_calendar_review_cases rc ON rc.id=res.case_id AND rc.calendar_version_id=c.calendar_version_id AND rc.revision_id=c.revision_id AND rc.request_id=c.request_id
 JOIN leave_calendar_review_actions act ON act.id=res.action_id AND act.case_id=rc.id AND act.action='RESOLVE_USAGE' AND act.actor_id=c.actor_id
 JOIN leave_calendar_review_actions ver ON ver.id=res.verification_action_id AND ver.case_id=rc.id AND ver.action='VERIFY_USAGE'
 JOIN leave_calendar_usage_findings finding ON finding.action_id=ver.id AND finding.slot_id=f.slot_id AND finding.allocation_id=f.allocation_id AND finding.finding='NOT_USED'
 JOIN leave_calendar_supersessions sup ON sup.replacement_version_id=c.calendar_version_id
 JOIN leave_request_revisions rev ON rev.id=c.revision_id AND rev.reservation_id=c.reservation_id
 JOIN leave_requests req ON req.id=c.request_id AND req.id=rev.request_id AND req.current_revision=rev.revision
 JOIN leave_reservation_slot_allocations a ON a.id=f.allocation_id
 JOIN leave_ledger_entries credit ON credit.id=f.refund_entry_id AND credit.balance_operation_id=c.balance_operation_id
 JOIN leave_ledger_entries debit ON debit.id=credit.reverses_entry_id
 JOIN leave_reservation_events evt ON evt.reservation_id=c.reservation_id AND evt.event_code='COMMITTED' AND evt.balance_operation_id=debit.balance_operation_id
 JOIN leave_balance_operations op ON op.id=c.balance_operation_id AND op.actor_id=c.actor_id
 JOIN leave_calendar_days holiday ON holiday.calendar_version_id=c.calendar_version_id AND holiday.date=OLD.leave_date AND holiday.cancelled_at IS NULL AND holiday.cancelled_by IS NULL
 WHERE f.slot_id=OLD.id AND c.reservation_id=OLD.reservation_id AND a.reservation_id=OLD.reservation_id
 AND a.leave_date=OLD.leave_date AND a.session_code=OLD.session_code AND a.units=1
 AND finding.leave_date=OLD.leave_date AND finding.session_code=OLD.session_code
 AND req.employee_id=OLD.employee_id AND req.status='APPROVED' AND req.leave_type IN ('AL','EL') AND req.requester_user_id<>c.actor_id AND req.attendance_review_required=0
 AND act.observed_revision=rev.revision AND ver.observed_revision=rev.revision
 AND NOT EXISTS (SELECT 1 FROM leave_calendar_supersessions newer WHERE newer.source_version_id=c.calendar_version_id)
 AND NOT EXISTS (SELECT 1 FROM leave_calendar_days old_holiday WHERE old_holiday.calendar_version_id=sup.source_version_id AND old_holiday.date=OLD.leave_date AND old_holiday.cancelled_at IS NULL AND old_holiday.cancelled_by IS NULL)
 AND OLD.leave_date<CURRENT_DATE() AND op.employee_id=OLD.employee_id AND op.operation_type='CALENDAR_REFUND'
 AND credit.kind='approved_leave_calendar_refund' AND credit.actor_id=c.actor_id AND credit.signed_half_day_units>0
 AND debit.kind='approved_leave_use' AND debit.signed_half_day_units<0
 AND credit.annual_account_id <=> a.annual_account_id AND credit.tabung_account_id <=> a.tabung_account_id AND credit.source_year <=> a.source_year
 AND debit.annual_account_id <=> a.annual_account_id AND debit.tabung_account_id <=> a.tabung_account_id AND debit.source_year <=> a.source_year
) THEN SET transition_valid = TRUE; END IF;
SQL;
        DB::unprepared('DROP TRIGGER '.$name);
        try { DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_active_slots FOR EACH ROW '.str_replace($anchor,$anchor."\n".$branch,$body)); }
        catch(\Throwable $e){DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_active_slots FOR EACH ROW '.$body);throw $e;}
    }
    public function down():void{throw new RuntimeException('Calendar usage resolution history is forward-only.');}
};
