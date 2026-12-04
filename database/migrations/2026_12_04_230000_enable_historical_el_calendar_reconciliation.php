<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        if (DB::getDriverName()!=='mysql') throw new RuntimeException('Calendar historical EL requires MySQL.');
        $name='leave_requests_state_transition';
        $body=DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA',DB::getDatabaseName())->where('TRIGGER_NAME',$name)->value('ACTION_STATEMENT');
        $year='AND released.leave_year=YEAR(CURRENT_DATE()) AND active.leave_year=released.leave_year';
        $dates='YEAR(day_row.leave_date)<>YEAR(DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR))';
        if(!is_string($body)||substr_count($body,$year)!==2||substr_count($body,$dates)!==4)
            throw new RuntimeException('Inspect installed same-day EL calendar guards before extending historical sources.');
        $guard=<<<'SQL'
AND active.leave_year=released.leave_year AND (
 released.leave_year=YEAR(DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR))
 OR (released.leave_year<YEAR(DATE(UTC_TIMESTAMP() + INTERVAL 8 HOUR))
 AND active.annual_account_id=released.annual_account_id AND active.tabung_account_id=released.tabung_account_id
 AND active.annual_units=active.requested_units AND released.annual_units=released.requested_units
 AND active.tabung_units=0 AND released.tabung_units=0 AND active.requested_units<released.requested_units
 AND NOT EXISTS (SELECT 1 FROM leave_request_days nd WHERE nd.revision_id=new_revision.id
   AND NOT EXISTS (SELECT 1 FROM leave_request_days od WHERE od.revision_id=old_revision.id AND od.leave_date=nd.leave_date AND od.session_code=nd.session_code))
 ))
SQL;
        $replacement=str_replace([$year,$dates],[$guard,'YEAR(day_row.leave_date)<>released.leave_year'],$body);
        DB::unprepared('DROP TRIGGER '.$name);
        try{DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$replacement);}
        catch(\Throwable $e){DB::unprepared('CREATE TRIGGER '.$name.' BEFORE UPDATE ON leave_requests FOR EACH ROW '.$body);throw $e;}
    }
    public function down():void{throw new RuntimeException('Calendar historical EL guard is forward-only.');}
};
