<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_documents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('type', 12); // matricula | iptu | planta | laudo | outro
            $table->string('title', 120);
            $table->string('path');      // arquivo cifrado em disco privado
            $table->string('mime', 30);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);  // do conteúdo original, para conferir integridade
            $table->date('expires_at')->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'property_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_documents');
    }
};
