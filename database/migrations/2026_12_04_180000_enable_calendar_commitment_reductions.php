<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void{
        if(DB::getDriverName()!=='mysql')throw new RuntimeException('Calendar commitment reduction requires MySQL.');
        $name='leave_active_slots_state_transition';
        $body=DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA',DB::getDatabaseName())->where('TRIGGER_NAME',$name)->value('ACTION_STATEMENT');
        $anchor='IF partial_cancellation_count = 1 THEN SET transition_valid = TRUE; END IF;';
        if(!is_string($body)||substr_count($body,$anchor)!==1)throw new RuntimeException('Inspect installed slot transition guard.');
        Schema::create('leave_calendar_commitment_reductions',function(Blueprint $t):void{
            $t->id();
            foreach(['calendar_version_id'=>'leave_calendar_versions','request_id'=>'leave_requests','revision_id'=>'leave_request_revisions',
                'reservation_id'=>'leave_reservations','commitment_id'=>'leave_annual_commitments','balance_operation_id'=>'leave_balance_operations','actor_id'=>'users'] as $field=>$target){
                $t->foreignId($field)->constrained($target,indexName:'lccr_'.$field.'_fk')->restrictOnDelete();
            }
            $t->unsignedInteger('before_units');$t->unsignedInteger('reduced_units');$t->unsignedInteger('after_units');$t->timestamp('created_at')->useCurrent();
            $t->unique(['calendar_version_id','revision_id'],'lccr_once');$t->unique('balance_operation_id','lccr_op_uq');
        });
        Schema::create('leave_calendar_commitment_reduction_slots',function(Blueprint $t):void{
            $t->id();$t->foreignId('reduction_id')->constrained('leave_calendar_commitment_reductions',indexName:'lccrs_reduction_fk')->restrictOnDelete();
            $t->foreignId('slot_id')->unique('lccrs_slot_uq')->constrained('leave_active_slots',indexName:'lccrs_slot_fk')->restrictOnDelete();
            $t->foreignId('allocation_id')->unique('lccrs_allocation_uq')->constrained('leave_reservation_slot_allocations',indexName:'lccrs_allocation_fk')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE leave_calendar_commitment_reductions ADD CONSTRAINT lccr_units CHECK (reduced_units > 0 AND before_units = reduced_units + after_units)');
        foreach(['leave_calendar_commitment_reductions'=>'lccr','leave_calendar_commitment_reduction_slots'=>'lccrs'] as $table=>$prefix){
            DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar commitment evidence immutable'");
            DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar commitment evidence immutable'");
        }
        $branch=<<<'SQL'
IF EXISTS (
 SELECT 1 FROM leave_calendar_commitment_reduction_slots f
 JOIN leave_calendar_commitment_reductions c ON c.id=f.reduction_id
 JOIN leave_annual_commitments cm ON cm.id=c.commitment_id AND cm.reservation_id=c.reservation_id AND cm.status='COMMITTED'
 JOIN leave_annual_accounts annual ON annual.id=cm.annual_account_id AND annual.employee_id=OLD.employee_id AND annual.leave_year=YEAR(CURRENT_DATE())+1
 JOIN leave_calendar_supersessions sup ON sup.replacement_version_id=c.calendar_version_id AND sup.activated_by=c.actor_id
 JOIN leave_request_revisions rev ON rev.id=c.revision_id AND rev.reservation_id=c.reservation_id
 JOIN leave_requests req ON req.id=c.request_id AND req.id=rev.request_id AND req.current_revision=rev.revision
 JOIN leave_reservation_slot_allocations a ON a.id=f.allocation_id AND a.reservation_id=c.reservation_id
 JOIN leave_balance_operations op ON op.id=c.balance_operation_id AND op.actor_id=c.actor_id AND op.employee_id=OLD.employee_id
 JOIN leave_calendar_days holiday ON holiday.calendar_version_id=c.calendar_version_id AND holiday.date=OLD.leave_date AND holiday.cancelled_at IS NULL AND holiday.cancelled_by IS NULL
 WHERE f.slot_id=OLD.id AND c.reservation_id=OLD.reservation_id AND a.annual_account_id=cm.annual_account_id
 AND a.leave_date=OLD.leave_date AND a.session_code=OLD.session_code AND a.units=1 AND a.allocation_bucket='ANNUAL'
 AND req.employee_id=OLD.employee_id AND req.status='APPROVED' AND req.leave_type='AL' AND req.requester_user_id<>c.actor_id AND req.attendance_review_required=0
 AND YEAR(OLD.leave_date)=annual.leave_year AND OLD.leave_date>CURRENT_DATE() AND op.operation_type='CALENDAR_COMMITMENT'
 AND NOT EXISTS (SELECT 1 FROM leave_ledger_entries ledger WHERE ledger.annual_account_id=annual.id OR ledger.balance_operation_id=op.id)
 AND NOT EXISTS (SELECT 1 FROM leave_calendar_days old_holiday WHERE old_holiday.calendar_version_id=sup.source_version_id AND old_holiday.date=OLD.leave_date AND old_holiday.cancelled_at IS NULL AND old_holiday.cancelled_by IS NULL)
) THEN SET transition_valid=TRUE; END IF;
SQL;
        DB::unprepared('DROP TRIGGER '.$name);
        try{DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_active_slots FOR EACH ROW '.str_replace($anchor,$anchor."\n".$branch,$body));}
        catch(\Throwable $e){DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_active_slots FOR EACH ROW '.$body);throw $e;}
    }
    public function down():void{throw new RuntimeException('Calendar commitment reduction history is forward-only.');}
};
