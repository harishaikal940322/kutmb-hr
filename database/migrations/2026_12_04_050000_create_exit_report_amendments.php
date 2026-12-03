<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('employee_exit_report_amendments',function(Blueprint $t): void {
            $t->foreignId('report_id')->primary()->constrained('employee_exit_final_reports')->restrictOnDelete();
            $t->foreignId('previous_report_id')->constrained('employee_exit_final_reports')->restrictOnDelete();
            $t->text('reason'); $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('employee_exit_report_amendment_confirmations',function(Blueprint $t): void {
            $t->id();
            $t->foreignId('report_id')->unique('eerac_report_uq')->constrained('employee_exit_final_reports', indexName: 'eerac_report_fk')->restrictOnDelete();
            $t->foreignId('case_id')->constrained('employee_exit_cases', indexName: 'eerac_case_fk')->restrictOnDelete();
            $t->foreignId('previous_report_id')->unique('eerac_previous_uq')->constrained('employee_exit_final_reports', indexName: 'eerac_previous_fk')->restrictOnDelete();
            $t->foreignId('confirmed_by')->constrained('users', indexName: 'eerac_actor_fk')->restrictOnDelete();
            $t->string('reference',120); $t->timestamp('created_at')->useCurrent();
        });
        if(DB::getDriverName()==='mysql') foreach(['employee_exit_report_amendments'=>'eera','employee_exit_report_amendment_confirmations'=>'eerac'] as $table=>$prefix) {
            DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit report amendment history is append-only'");
            DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit report amendment history is append-only'");
        }
    }
    public function down(): void { throw new RuntimeException('Exit report amendment history is forward-only.'); }
};
