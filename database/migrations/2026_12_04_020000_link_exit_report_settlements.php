<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('employee_exit_report_settlements', function (Blueprint $t): void {
            $t->foreignId('report_id')->primary()->constrained('employee_exit_final_reports')->restrictOnDelete();
            $t->foreignId('settlement_id')->unique()->constrained('leave_exit_settlements')->restrictOnDelete();
            $t->foreignId('linked_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER eers_no_update BEFORE UPDATE ON employee_exit_report_settlements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit report settlement linkage is append-only'");
            DB::unprepared("CREATE TRIGGER eers_no_delete BEFORE DELETE ON employee_exit_report_settlements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exit report settlement linkage is append-only'");
        }
    }
    public function down(): void { throw new RuntimeException('Exit settlement linkage is forward-only.'); }
};
