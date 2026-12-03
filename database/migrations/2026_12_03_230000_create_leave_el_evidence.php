<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_el_evidence_cases', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('request_id')->constrained('leave_requests')->restrictOnDelete();
            $t->foreignId('revision_id')->constrained('leave_request_revisions')->restrictOnDelete();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->uuid('operation_key')->unique();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('leave_el_documents', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('request_id')->constrained('leave_requests')->restrictOnDelete();
            $t->foreignId('revision_id')->constrained('leave_request_revisions')->restrictOnDelete();
            $t->foreignId('case_id')->nullable()->unique()->constrained('leave_el_evidence_cases')->restrictOnDelete();
            $t->string('scope_key', 40);
            $t->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $t->string('mime_type', 40);
            $t->unsignedInteger('size_bytes');
            $t->string('content_sha256', 64);
            $t->longText('encrypted_contents');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['revision_id','scope_key'], 'led_scope_once');
        });
        Schema::create('leave_el_evidence_closures', function (Blueprint $t): void {
            $t->foreignId('case_id')->primary()->constrained('leave_el_evidence_cases')->restrictOnDelete();
            $t->foreignId('closed_by')->constrained('users')->restrictOnDelete();
            $t->text('note');
            $t->timestamp('created_at')->useCurrent();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE leave_el_documents ADD CONSTRAINT led_valid CHECK (size_bytes BETWEEN 1 AND 2097152 AND mime_type IN ('application/pdf','image/jpeg','image/png'))");
            foreach (['leave_el_evidence_cases'=>'leec','leave_el_documents'=>'ledoc','leave_el_evidence_closures'=>'lecl'] as $table => $prefix) {
                DB::unprepared("CREATE TRIGGER {$prefix}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'EL evidence history is append-only'");
                DB::unprepared("CREATE TRIGGER {$prefix}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'EL evidence history is append-only'");
            }
        }
    }
    public function down(): void
    {
        throw new RuntimeException('EL evidence history is forward-only.');
    }
};
