<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 1.4: WhatsApp (números, conversas, mensagens, templates) e IA de atendimento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_numbers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // phone_number_id é único no mundo: um número da Meta pertence a uma só imobiliária.
            $table->string('phone_number_id', 32)->unique();
            $table->string('waba_id', 32)->nullable();
            $table->string('display_phone', 20);
            $table->text('access_token')->nullable();          // cast encrypted (S-37)
            $table->string('webhook_verify_token', 64);
            $table->boolean('is_default')->default(false);
            $table->string('status', 16)->default('active');
            $table->timestamps();
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_number_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('contact_phone', 20);
            $table->string('status', 16)->default('waiting_agent'); // ai, waiting_agent, with_agent, closed
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('window_expires_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamps();

            $table->unique(['whatsapp_number_id', 'contact_phone']);
            $table->index(['tenant_id', 'status', 'last_message_at']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 3);                     // in, out
            $table->string('sender_type', 8);                   // contact, user, ai, system
            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 16)->default('text');
            $table->text('body')->nullable();
            $table->string('template_name', 64)->nullable();
            $table->string('external_id', 128)->nullable();      // wamid
            $table->string('status', 12)->default('queued');     // received, queued, sent, delivered, read, failed
            $table->json('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            // Idempotência do webhook (S-36): o mesmo wamid nunca entra duas vezes.
            $table->unique(['tenant_id', 'external_id']);
            $table->index(['conversation_id', 'id']);
        });

        Schema::create('message_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('language', 8)->default('pt_BR');
            $table->string('category', 16)->default('utility');
            $table->text('body');
            $table->unsignedTinyInteger('variables')->default(0);
            $table->string('approval_status', 12)->default('pending'); // pending, approved, rejected
            $table->timestamps();

            $table->unique(['tenant_id', 'name', 'language']);
        });

        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('persona_name', 40)->default('Lia');
            $table->string('tone', 16)->default('friendly');
            $table->boolean('may_schedule_visits')->default(true);
            $table->boolean('may_quote_prices')->default(true);
            $table->json('forbidden_topics')->nullable();
            $table->json('handoff_keywords')->nullable();
            $table->unsignedTinyInteger('max_turns')->default(12);
            $table->unsignedInteger('monthly_quota')->default(300);
            $table->string('greeting', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('ai_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12)->default('active');    // active, handed_off, completed, aborted
            $table->unsignedSmallInteger('turns')->default(0);
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->json('tool_calls')->nullable();              // mascarado (S-50)
            $table->json('qualification')->nullable();
            $table->json('shown_codes')->nullable();             // códigos devolvidos pelas ferramentas (S-47)
            $table->boolean('suspicious')->default(false);
            $table->text('summary')->nullable();
            $table->string('handoff_reason', 32)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'started_at']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->text('ai_summary')->nullable();
            $table->boolean('ai_handled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['ai_summary', 'ai_handled']);
        });

        Schema::dropIfExists('ai_sessions');
        Schema::dropIfExists('ai_settings');
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('whatsapp_numbers');
    }
};
