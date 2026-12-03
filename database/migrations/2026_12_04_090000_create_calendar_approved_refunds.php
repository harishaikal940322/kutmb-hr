<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        if(DB::getDriverName()!=='mysql')throw new RuntimeException('Calendar approved refund requires MySQL.');
        $body=DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA',DB::getDatabaseName())->where('TRIGGER_NAME','leave_active_slots_state_transition')->value('ACTION_STATEMENT');
        $anchor='IF partial_cancellation_count = 1 THEN SET transition_valid = TRUE; END IF;';
        if(!is_string($body)||substr_count($body,$anchor)!==1)throw new RuntimeException('Inspect installed slot transition guard before extending calendar refunds.');
        Schema::create('leave_calendar_approved_refunds',function(Blueprint $t):void{
            $t->id();
            $t->foreignId('calendar_version_id')->constrained('leave_calendar_versions',indexName:'lcar_version_fk')->restrictOnDelete();
            $t->foreignId('request_id')->constrained('leave_requests',indexName:'lcar_request_fk')->restrictOnDelete();
            $t->foreignId('revision_id')->constrained('leave_request_revisions',indexName:'lcar_revision_fk')->restrictOnDelete();
            $t->foreignId('reservation_id')->constrained('leave_reservations',indexName:'lcar_reservation_fk')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users',indexName:'lcar_actor_fk')->restrictOnDelete();
            $t->foreignId('balance_operation_id')->unique('lcar_op_uq')->constrained('leave_balance_operations',indexName:'lcar_op_fk')->restrictOnDelete();
            $t->unsignedInteger('annual_units');$t->unsignedInteger('tabung_units');$t->unsignedInteger('burn_units');$t->timestamp('created_at')->useCurrent();
            $t->unique(['calendar_version_id','revision_id'],'lcar_version_revision_uq');
        });
        Schema::create('leave_calendar_approved_refund_slots',function(Blueprint $t):void{
            $t->id();$t->foreignId('refund_id')->constrained('leave_calendar_approved_refunds',indexName:'lcars_refund_fk')->restrictOnDelete();
            $t->foreignId('slot_id')->unique('lcars_slot_uq')->constrained('leave_active_slots',indexName:'lcars_slot_fk')->restrictOnDelete();
            $t->foreignId('allocation_id')->unique('lcars_alloc_uq')->constrained('leave_reservation_slot_allocations',indexName:'lcars_alloc_fk')->restrictOnDelete();
            $t->foreignId('refund_entry_id')->constrained('leave_ledger_entries',indexName:'lcars_entry_fk')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('leave_calendar_approved_notices',function(Blueprint $t):void{
            $t->id();$t->foreignId('refund_id')->constrained('leave_calendar_approved_refunds',indexName:'lcan_a_refund_fk')->restrictOnDelete();
            $t->foreignId('recipient_id')->constrained('users',indexName:'lcan_a_recipient_fk')->restrictOnDelete();
            $t->string('event',32);$t->string('request_reference',120);$t->text('message');
            $t->dateTime('created_at');$t->dateTime('read_at')->nullable();$t->unique(['refund_id','recipient_id','event'],'lcan_a_once');$t->index(['recipient_id','read_at'],'lcan_a_unread');
        });
        foreach(['leave_calendar_approved_refunds'=>'lcar','leave_calendar_approved_refund_slots'=>'lcars'] as $table=>$prefix){
            DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar refund evidence is immutable'");
            DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Calendar refund evidence is immutable'");
        }
        $extension=<<<'SQL'
IF EXISTS (
 SELECT 1 FROM leave_calendar_approved_refund_slots f
 JOIN leave_calendar_approved_refunds c ON c.id=f.refund_id
 JOIN leave_calendar_supersessions supersession ON supersession.replacement_version_id=c.calendar_version_id AND supersession.activated_by=c.actor_id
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
 AND req.employee_id=OLD.employee_id AND req.status='APPROVED' AND req.leave_type='AL' AND req.requester_user_id<>c.actor_id
 AND NOT EXISTS (SELECT 1 FROM leave_calendar_days old_holiday WHERE old_holiday.calendar_version_id=supersession.source_version_id AND old_holiday.date=OLD.leave_date AND old_holiday.cancelled_at IS NULL AND old_holiday.cancelled_by IS NULL)
 AND OLD.leave_date>CURRENT_DATE() AND op.employee_id=OLD.employee_id AND op.operation_type='CALENDAR_REFUND'
 AND credit.kind='approved_leave_calendar_refund' AND credit.actor_id=c.actor_id AND credit.signed_half_day_units>0
 AND debit.kind='approved_leave_use' AND debit.signed_half_day_units<0
 AND credit.annual_account_id <=> a.annual_account_id AND credit.tabung_account_id <=> a.tabung_account_id AND credit.source_year <=> a.source_year
 AND debit.annual_account_id <=> a.annual_account_id AND debit.tabung_account_id <=> a.tabung_account_id AND debit.source_year <=> a.source_year
) THEN SET transition_valid = TRUE; END IF;
SQL;
        DB::unprepared('DROP TRIGGER leave_active_slots_state_transition');
        try { DB::unprepared('CREATE TRIGGER leave_active_slots_state_transition BEFORE UPDATE ON leave_active_slots FOR EACH ROW '.str_replace($anchor,$anchor."\n".$extension,$body)); }
        catch(\Throwable $e){DB::unprepared('CREATE TRIGGER leave_active_slots_state_transition BEFORE UPDATE ON leave_active_slots FOR EACH ROW '.$body);throw $e;}
    }
    public function down():void{throw new RuntimeException('Calendar approved refund history is forward-only.');}
};
