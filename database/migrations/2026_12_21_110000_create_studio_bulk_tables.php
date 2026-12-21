<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Creación en lote: un lote parte de un diseño y una tabla, y cada fila de la tabla da un diseño y, si se pide, un borrador. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_bulk_runs', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignId('design_id')->nullable()->constrained('studio_designs')->nullOnDelete();
            $table->unsignedInteger('design_revision');
            $table->foreignId('folder_id')->nullable()->constrained('studio_design_folders')->nullOnDelete();
            $table->string('name');
            $table->string('request_key', 120);
            $table->char('request_hash', 64);
            $table->string('status', 20)->default('pending');
            // El documento se congela aquí: la revisión de origen se puede podar o fundir con un autoguardado mientras el lote avanza.
            $table->json('document');
            $table->json('kit_reference')->nullable();
            $table->json('columns');
            $table->json('mapping');
            $table->json('publication')->nullable();
            $table->json('export')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'request_key']);
            $table->index(['brand_id', 'id']);
            $table->index(['status', 'updated_at']);
        });
        Schema::create('studio_bulk_items', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('run_id')->constrained('studio_bulk_runs')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->json('values');
            $table->string('status', 20)->default('pending');
            $table->string('error', 1000)->nullable();
            $table->foreignId('design_id')->nullable()->constrained('studio_designs')->nullOnDelete();
            $table->foreignId('export_id')->nullable()->constrained('studio_design_exports')->nullOnDelete();
            $table->foreignId('post_id')->nullable()->constrained('posts')->nullOnDelete();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'position']);
            $table->index(['run_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_bulk_items');
        Schema::dropIfExists('studio_bulk_runs');
    }
};
