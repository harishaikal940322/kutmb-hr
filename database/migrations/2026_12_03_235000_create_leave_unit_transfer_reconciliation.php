<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Unit transfer migration requires MySQL workflow triggers.');
        }
        $trigger = DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
            ->where('TRIGGER_NAME', 'leave_workflow_actions_assignment_before_insert')->value('ACTION_STATEMENT');
        $anchor = 'FROM leave_approval_steps WHERE id = NEW.approval_step_id AND revision_id = NEW.revision_id';
        if (! is_string($trigger) || substr_count($trigger, $anchor) !== 1) {
            throw new RuntimeException('Inspect the installed workflow assignment trigger before migrating.');
        }
        Schema::create('leave_unit_transfer_confirmations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $t->foreignId('old_assignment_id')->constrained('employee_assignments')->restrictOnDelete();
            $t->foreignId('new_assignment_id')->unique()->constrained('employee_assignments')->restrictOnDelete();
            $t->date('effective_on');
            $t->string('reference', 120);
            $t->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $t->dateTime('created_at');
        });
        Schema::create('leave_unit_support_reassignments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('transfer_id')->constrained('leave_unit_transfer_confirmations')->restrictOnDelete();
            $t->foreignId('approval_step_id')->constrained('leave_approval_steps')->restrictOnDelete();
            $t->foreignId('previous_assignment_id')->constrained('approval_assignments')->restrictOnDelete();
            $t->foreignId('assignment_id')->constrained('approval_assignments')->restrictOnDelete();
            $t->foreignId('assignee_user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('unit_id')->constrained('organization_units')->restrictOnDelete();
            $t->dateTime('created_at');
            $t->unique(['transfer_id', 'approval_step_id'], 'lusr_once');
        });
        Schema::create('leave_unit_transfer_notices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('reassignment_id')->unique()->constrained('leave_unit_support_reassignments')->restrictOnDelete();
            $t->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $t->string('event', 32);
            $t->string('request_reference', 120);
            $t->text('message');
            $t->dateTime('created_at');
            $t->dateTime('read_at')->nullable();
            $t->index(['recipient_id', 'read_at'], 'lutn_unread');
        });
        foreach (['leave_unit_transfer_confirmations', 'leave_unit_support_reassignments'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $verb) {
                DB::unprepared("CREATE TRIGGER {$table}_no_".strtolower($verb)." BEFORE {$verb} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Transfer history is append-only'");
            }
        }
        DB::statement(<<<'SQL'
CREATE VIEW leave_effective_approval_steps AS
SELECT s.id, s.revision_id, s.step_order, s.stage_code, s.office_code,
COALESCE(r.assignment_id, s.assignment_id) AS assignment_id,
COALESCE(r.assignee_user_id, s.assignee_user_id) AS assignee_user_id,
COALESCE(r.unit_id, s.unit_id) AS unit_id, s.is_final, s.created_at
FROM leave_approval_steps s
LEFT JOIN leave_unit_support_reassignments r ON r.id = (
    SELECT MAX(x.id) FROM leave_unit_support_reassignments x WHERE x.approval_step_id = s.id
)
SQL);
        $prefix = 'CREATE TRIGGER leave_workflow_actions_assignment_before_insert BEFORE INSERT ON leave_workflow_actions FOR EACH ROW ';
        DB::unprepared('DROP TRIGGER leave_workflow_actions_assignment_before_insert');
        try {
            DB::unprepared($prefix.str_replace($anchor, str_replace('leave_approval_steps', 'leave_effective_approval_steps', $anchor), $trigger));
        } catch (Throwable $e) {
            DB::unprepared($prefix.$trigger);
            throw $e;
        }
    }
    public function down(): void
    {
        throw new RuntimeException('Confirmed transfers and support history are forward-only.');
    }
};
