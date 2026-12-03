<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('employee_exit_retrospective_evidence',function(Blueprint $t): void {
            $t->foreignId('case_id')->primary()->constrained('employee_exit_cases')->restrictOnDelete();
            $t->text('reason');
            $t->timestamp('created_at')->useCurrent();
        });
        if(DB::getDriverName()==='mysql'){
            DB::unprepared("CREATE TRIGGER eere_no_update BEFORE UPDATE ON employee_exit_retrospective_evidence FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit evidence is append-only'");
            DB::unprepared("CREATE TRIGGER eere_no_delete BEFORE DELETE ON employee_exit_retrospective_evidence FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit evidence is append-only'");
        }
    }
    public function down(): void { throw new RuntimeException('Exit history is forward-only.'); }
};
