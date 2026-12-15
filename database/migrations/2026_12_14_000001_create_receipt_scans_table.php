<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('receipt_scans', function (Blueprint $table) {
            $table->id();
            // One-way SHA-256 hash of normalized supplier + invoice number for duplicate detection without storing supplier PII.
            $table->string('receipt_hash', 64)->index();
            $table->string('doc_type', 30)->default('pembelian_supplier');
            $table->string('receipt_date', 30)->nullable();
            $table->unsignedInteger('items_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('receipt_scans');
    }
};
