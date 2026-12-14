<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained();
            $table->foreignId('property_id')->constrained();
            $table->foreignId('proposal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 6);
            $table->unsignedBigInteger('amount_cents');
            $table->decimal('commission_percent', 5, 2)->nullable();
            $table->unsignedBigInteger('commission_total_cents')->default(0);
            $table->string('status', 10)->default('open'); // open | signed | paid | cancelled
            $table->timestamp('closed_at');
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamps();

            $table->unique('proposal_id');
            $table->index(['tenant_id', 'status', 'closed_at']);
        });

        Schema::create('commission_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('role', 12); // captador | vendedor | gestor | parceiro | imobiliaria
            $table->string('label', 80)->nullable(); // nome do parceiro externo
            $table->decimal('percent', 5, 2);
            $table->unsignedBigInteger('amount_cents');
            $table->timestamps();

            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_splits');
        Schema::dropIfExists('deals');
    }
};
