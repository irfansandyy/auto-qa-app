<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_qa_memories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('qa_run_id')->nullable()->constrained('qa_runs')->nullOnDelete();
            $table->string('commit_sha', 64)->nullable();
            $table->string('kind', 20);
            $table->string('scope_key', 191);
            $table->string('title', 200);
            $table->string('url', 2000)->nullable();
            $table->string('sector', 40)->nullable();
            $table->string('finding_signature', 191)->nullable();
            $table->string('outcome', 24);
            $table->text('diagnosis_summary')->nullable();
            $table->string('repair_status', 32)->nullable();
            $table->string('pr_url', 500)->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'scope_key']);
            $table->index(['project_id', 'commit_sha', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_qa_memories');
    }
};
