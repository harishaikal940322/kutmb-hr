<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_policy_versions', function (Blueprint $table): void {
            $table->timestamp('entitlement_confirmed_at')->nullable();
            $table->foreignId('entitlement_confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('entitlement_confirmation_reference', 120)->nullable();
        });
        Schema::table('leave_entitlement_rule_drafts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('min_service_years')->nullable();
            $table->unsignedSmallInteger('max_service_years')->nullable();
            $table->boolean('min_inclusive')->nullable();
            $table->boolean('max_inclusive')->nullable();
        });
        Schema::table('leave_entitlement_draft_history', function (Blueprint $table): void {
            $table->json('previous_service_band')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leave_entitlement_draft_history', function (Blueprint $table): void {
            $table->dropColumn('previous_service_band');
        });
        Schema::table('leave_entitlement_rule_drafts', function (Blueprint $table): void {
            $table->dropColumn(['min_service_years', 'max_service_years', 'min_inclusive', 'max_inclusive']);
        });
        Schema::table('leave_policy_versions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('entitlement_confirmed_by');
            $table->dropColumn(['entitlement_confirmed_at', 'entitlement_confirmation_reference']);
        });
    }
};
