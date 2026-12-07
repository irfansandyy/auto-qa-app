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
        Schema::table('qa_runs', function (Blueprint $table): void {
            $table->text('target_credentials')->nullable();
            $table->boolean('allow_test_writes')->default(false);
            $table->string('review_depth', 12)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('qa_runs', function (Blueprint $table): void {
            $table->dropColumn(['target_credentials', 'allow_test_writes', 'review_depth']);
        });
    }
};
