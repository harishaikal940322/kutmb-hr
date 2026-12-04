<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        if (DB::getDriverName()!=='mysql') throw new RuntimeException('Calendar pending EL requires MySQL.');
        $name='leave_requests_state_transition';
        $body=DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA',DB::getDatabaseName())->where('TRIGGER_NAME',$name)->value('ACTION_STATEMENT');
        $type="(OLD.leave_type = 'AL' AND OLD.status IN ('WAITING_UNIT_MANAGER_SUPPORT','WAITING_GENERAL_MANAGER_SUPPORT','WAITING_GENERAL_MANAGER_FINAL','WAITING_SECRETARY_FINAL')";
        $dates="AND NOT EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id = old_revision.id AND day_row.leave_date <= CURRENT_DATE())";
        if (!is_string($body)||substr_count($body,$type)!==2||substr_count($body,$dates)!==2) {
            throw new RuntimeException('Inspect installed calendar pending revision guards.');
        }
        Schema::create('leave_calendar_pending_el_evidence',function(Blueprint $t):void{
            $t->foreignId('case_id')->primary()->constrained('leave_calendar_pending_cases',indexName:'lcpe_case_fk')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users',indexName:'lcpe_actor_fk')->restrictOnDelete();
            $t->string('new_slots_hash',64);
            $t->json('findings');
            $t->timestamp('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE leave_calendar_pending_el_evidence ADD CONSTRAINT lcpe_nonempty CHECK (JSON_LENGTH(findings)>0)');
        DB::unprepared("CREATE TRIGGER lcpe_no_update BEFORE UPDATE ON leave_calendar_pending_el_evidence FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'EL reconciliation evidence immutable'");
        DB::unprepared("CREATE TRIGGER lcpe_no_delete BEFORE DELETE ON leave_calendar_pending_el_evidence FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'EL reconciliation evidence immutable'");
        $branch=<<<'SQL'
AND (
 (OLD.leave_type='AL' AND NOT EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id=old_revision.id AND day_row.leave_date<=CURRENT_DATE()))
 OR (OLD.leave_type='EL' AND c.new_units>0 AND released.leave_year=YEAR(CURRENT_DATE()) AND active.leave_year=released.leave_year
 AND EXISTS (SELECT 1 FROM leave_calendar_pending_el_evidence proof WHERE proof.case_id=c.id AND proof.actor_id=c.actor_id AND proof.new_slots_hash=c.new_slots_hash)
 AND NOT EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id=old_revision.id AND (day_row.leave_date>=CURRENT_DATE() OR YEAR(day_row.leave_date)<>YEAR(CURRENT_DATE())))
 AND NOT EXISTS (SELECT 1 FROM leave_request_days day_row WHERE day_row.revision_id=new_revision.id AND (day_row.leave_date>=CURRENT_DATE() OR YEAR(day_row.leave_date)<>YEAR(CURRENT_DATE())))
 )
)
SQL;
        $replacement=str_replace($type,str_replace("OLD.leave_type = 'AL'","OLD.leave_type IN ('AL','EL')",$type),$body);
        $replacement=str_replace($dates,$branch,$replacement);
        DB::unprepared('DROP TRIGGER '.$name);
        try { DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$replacement); }
        catch(\Throwable $e){DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);throw $e;}
    }
    public function down():void{throw new RuntimeException('Calendar EL reconciliation evidence is forward-only.');}
};
