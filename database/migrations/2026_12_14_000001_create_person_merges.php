<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fusão de pessoas (S-26): guarda o necessário para desfazer em até 7 dias.
        Schema::create('person_merges', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('keeper_id')->constrained('people');
            $table->foreignId('merged_id')->constrained('people');
            $table->json('moved');        // ids movidos por tabela (sem dado pessoal)
            $table->text('snapshot')->nullable(); // campos alterados, criptografado; apagado ao desfazer
            $table->foreignId('merged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_merges');
    }
};
