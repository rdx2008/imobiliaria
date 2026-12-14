<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 1.1: imóveis, fotos, histórico de preço, pessoas e consentimentos.
 * Toda tabela da imobiliária tem tenant_id e é lida pelo escopo global (BelongsToTenant).
 * Coordenadas ficam em latitude/longitude decimais; em produção viram geography(Point) no PostGIS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            // Sequência do código interno do imóvel (AP0001). Incrementada com lock.
            $table->unsignedInteger('property_seq')->default(0);
        });

        Schema::create('property_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('prefix', 4);
            $table->string('name', 80);
            $table->string('group', 20);
        });

        DB::table('property_types')->insert([
            ['code' => 'apartamento', 'prefix' => 'AP', 'name' => 'Apartamento', 'group' => 'residential'],
            ['code' => 'casa', 'prefix' => 'CA', 'name' => 'Casa', 'group' => 'residential'],
            ['code' => 'casa_condominio', 'prefix' => 'CC', 'name' => 'Casa em condomínio', 'group' => 'residential'],
            ['code' => 'cobertura', 'prefix' => 'CO', 'name' => 'Cobertura', 'group' => 'residential'],
            ['code' => 'kitnet', 'prefix' => 'KI', 'name' => 'Kitnet / Studio', 'group' => 'residential'],
            ['code' => 'terreno', 'prefix' => 'TE', 'name' => 'Terreno', 'group' => 'land'],
            ['code' => 'sala', 'prefix' => 'SA', 'name' => 'Sala comercial', 'group' => 'commercial'],
            ['code' => 'loja', 'prefix' => 'LO', 'name' => 'Loja', 'group' => 'commercial'],
            ['code' => 'galpao', 'prefix' => 'GA', 'name' => 'Galpão', 'group' => 'commercial'],
            ['code' => 'chacara', 'prefix' => 'CH', 'name' => 'Chácara / Sítio', 'group' => 'rural'],
        ]);

        Schema::create('people', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->json('kind');
            $table->string('name', 160);
            $table->string('email')->nullable();
            $table->string('phone', 20)->nullable();
            $table->text('document')->nullable();             // CPF/CNPJ criptografado (cast encrypted)
            $table->string('document_last4', 4)->nullable();  // só para exibição mascarada
            $table->date('birth_date')->nullable();
            $table->text('notes')->nullable();
            $table->string('source', 40)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'phone']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('person_consents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->string('purpose', 30);
            $table->string('channel', 30);
            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();
            $table->json('evidence');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'person_id', 'purpose']);
        });

        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 12);
            $table->string('title', 160);
            $table->string('slug', 200);
            $table->string('purpose', 12);
            $table->foreignId('type_id')->constrained('property_types');
            $table->string('status', 12)->default('draft');
            $table->unsignedBigInteger('sale_price_cents')->nullable();
            $table->unsignedBigInteger('rent_price_cents')->nullable();
            $table->unsignedBigInteger('condo_fee_cents')->nullable();
            $table->unsignedBigInteger('iptu_cents')->nullable();
            $table->decimal('area_total', 10, 2)->nullable();
            $table->decimal('area_useful', 10, 2)->nullable();
            $table->unsignedSmallInteger('bedrooms')->default(0);
            $table->unsignedSmallInteger('suites')->default(0);
            $table->unsignedSmallInteger('bathrooms')->default(0);
            $table->unsignedSmallInteger('parking')->default(0);
            $table->unsignedSmallInteger('floor')->nullable();
            $table->json('features')->nullable();
            $table->text('description')->nullable();
            $table->json('address');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('show_address_level', 12)->default('neighborhood');
            $table->foreignId('owner_person_id')->nullable()->constrained('people')->nullOnDelete();
            $table->foreignId('captured_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('exclusivity_until')->nullable();
            $table->string('keys_location', 120)->nullable();
            $table->decimal('commission_percent', 5, 2)->nullable();
            $table->boolean('published_on_site')->default(false);
            $table->boolean('highlight')->default(false);
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'slug']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'purpose', 'type_id']);
        });

        Schema::create('property_photos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('original_path')->nullable(); // apagado depois do processamento
            $table->string('path')->nullable();
            $table->string('thumb_path')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('caption', 160)->nullable();
            $table->boolean('is_cover')->default(false);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('status', 12)->default('pending'); // pending, ready, failed
            $table->timestamp('processed_at')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'position']);
        });

        Schema::create('property_price_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('field', 8);
            $table->unsignedBigInteger('old_cents')->nullable();
            $table->unsignedBigInteger('new_cents')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 200)->nullable();
            $table->timestamp('created_at');

            $table->index(['tenant_id', 'property_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_price_history');
        Schema::dropIfExists('property_photos');
        Schema::dropIfExists('properties');
        Schema::dropIfExists('person_consents');
        Schema::dropIfExists('people');
        Schema::dropIfExists('property_types');
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('property_seq'));
    }
};
