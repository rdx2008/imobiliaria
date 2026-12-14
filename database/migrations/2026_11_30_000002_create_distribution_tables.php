<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 1.3: roleta de leads com regras, SLA e histórico de atribuições.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_users', function (Blueprint $table) {
            $table->unsignedTinyInteger('lead_weight')->default(1);
        });

        Schema::create('lead_distribution_rules', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->json('conditions')->nullable();
            $table->string('strategy', 16);
            $table->json('target_user_ids')->nullable();
            $table->unsignedSmallInteger('sla_minutes')->default(15);
            $table->json('schedule')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'is_active', 'priority']);
        });

        Schema::create('lead_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('rule_id')->nullable()->constrained('lead_distribution_rules')->nullOnDelete();
            $table->timestamp('assigned_at');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 12)->nullable();

            $table->index(['tenant_id', 'user_id', 'assigned_at']);
            $table->index(['tenant_id', 'lead_id']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedTinyInteger('sla_breaches')->default(0);
            $table->foreignId('rule_id')->nullable()->constrained('lead_distribution_rules')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rule_id');
            $table->dropColumn('sla_breaches');
        });
        Schema::dropIfExists('lead_assignments');
        Schema::dropIfExists('lead_distribution_rules');
        Schema::table('tenant_users', fn (Blueprint $table) => $table->dropColumn('lead_weight'));
    }
};
