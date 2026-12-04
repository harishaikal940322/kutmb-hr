<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('leave_el_absence_confirmations',function(Blueprint $t):void{
            $t->id();
            $t->foreignId('revision_id')->constrained('leave_request_revisions')->restrictOnDelete();
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->uuid('operation_key')->unique();
            $t->char('slots_hash',64);
            $t->json('findings');
            $t->string('evidence_reference',255);
            $t->timestamp('created_at')->useCurrent();
        });
        if(DB::getDriverName()==='mysql'){
            DB::statement('ALTER TABLE leave_el_absence_confirmations ADD CONSTRAINT leac_findings CHECK (JSON_LENGTH(findings)>0)');
            DB::unprepared("CREATE TRIGGER leac_no_update BEFORE UPDATE ON leave_el_absence_confirmations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'EL absence confirmation immutable'");
            DB::unprepared("CREATE TRIGGER leac_no_delete BEFORE DELETE ON leave_el_absence_confirmations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'EL absence confirmation immutable'");
        }
    }
    public function down():void{throw new RuntimeException('EL absence history is forward-only.');}
};
