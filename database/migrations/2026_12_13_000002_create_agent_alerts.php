<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Avisos ao corretor (sino do painel). Um por atribuição de lead.
        Schema::create('agent_alerts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 30); // assigned | handoff
            $table->string('title', 160);
            $table->string('body', 300)->nullable();
            $table->json('channels')->nullable(); // o que foi enviado fora do painel
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'read_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('alert_email')->default(true);
            $table->boolean('alert_whatsapp')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_alerts');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['alert_email', 'alert_whatsapp']));
    }
};
