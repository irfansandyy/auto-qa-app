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
        Schema::create('repository_access_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('repository', 255);
            $table->unsignedBigInteger('installation_id')->nullable();
            $table->boolean('can_read')->default(false);
            $table->boolean('can_write')->default(false);
            $table->json('app_permissions')->nullable();
            $table->json('missing_permissions')->nullable();
            $table->json('pending_permissions')->nullable();
            $table->boolean('pending_permissions_update')->default(false);
            $table->string('installation_url', 500)->nullable();
            $table->string('source', 32)->default('github');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'repository']);
            $table->index(['user_id', 'source']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('repository_access_grants');
    }
};
