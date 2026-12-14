<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('mode', 20);
            $table->string('period', 7);
            $table->string('original_name');
            $table->char('checksum', 64);
            $table->unsignedInteger('row_count')->default(0);
            $table->decimal('total_quantity', 15, 2)->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique('checksum');
        });

        Schema::table('usage_logs', function (Blueprint $table) {
            $table->foreignId('usage_import_batch_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->unsignedInteger('import_row_number')->nullable()->after('usage_import_batch_id');
            $table->unique(['usage_import_batch_id', 'import_row_number']);
        });
    }

    public function down(): void
    {
        Schema::table('usage_logs', function (Blueprint $table) {
            $table->dropForeign(['usage_import_batch_id']);
            $table->dropUnique(['usage_import_batch_id', 'import_row_number']);
            $table->dropColumn(['usage_import_batch_id', 'import_row_number']);
        });

        Schema::dropIfExists('usage_import_batches');
    }
};
