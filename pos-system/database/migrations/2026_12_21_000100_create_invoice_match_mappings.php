<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('invoice_match_mappings')) {
            Schema::create('invoice_match_mappings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('source_code', 64)->nullable();
                $table->string('source_code_normalized', 64)->nullable();
                $table->string('source_name', 200)->nullable();
                $table->string('source_name_normalized', 200)->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
                $table->index(['branch_id', 'supplier_id', 'is_active'], 'invoice_match_supplier_scope');
                $table->index(['source_code_normalized'], 'invoice_match_code');
                $table->index(['source_name_normalized'], 'invoice_match_name');
                $table->unique(['branch_id', 'supplier_id', 'source_code_normalized'], 'invoice_match_unique_code');
                $table->unique(['branch_id', 'supplier_id', 'source_name_normalized'], 'invoice_match_unique_name');
            });
        }

        if (! Schema::hasTable('invoice_match_mapping_audit')) {
            Schema::create('invoice_match_mapping_audit', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mapping_id')->constrained('invoice_match_mappings')->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 32);
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->string('reason', 255)->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_match_mapping_audit');
        Schema::dropIfExists('invoice_match_mappings');
    }
};
