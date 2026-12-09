<?php

use App\Models\Project;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('qa_rules')->insert([
            ['id' => 'ux.visible-link-destination', 'sector' => 'ux', 'severity' => 'medium', 'scope' => 'browser', 'mode' => 'automated',
                'title' => 'Open the destination of an ordinary page link', 'check' => 'Follow a sampled same-site link and check that its destination loads and renders visible content.',
                'remediation' => 'Correct the link destination or restore the expected page.'],
            ['id' => 'backend.page-http-response', 'sector' => 'backend', 'severity' => 'high', 'scope' => 'browser', 'mode' => 'automated',
                'title' => 'Return a successful response for an ordinary page', 'check' => 'Check the starting page and sampled same-site destinations for a successful document HTTP status.',
                'remediation' => 'Inspect the handler and application logs for the recorded document status.'],
        ]);

        Schema::table('projects', function (Blueprint $table): void {
            $table->string('slug', 120)->nullable();
            $table->unsignedBigInteger('run_sequence')->default(0);
            $table->json('run_preferences')->nullable();
            $table->unsignedBigInteger('run_preferences_version')->default(0);
        });
        Schema::table('qa_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('number')->nullable();
            $table->uuid('request_id')->nullable()->unique();
            $table->uuid('diagnostic_id')->nullable()->unique();
        });

        DB::table('projects')->select('id', 'name')->chunkById(100, function ($projects): void {
            foreach ($projects as $project) {
                DB::transaction(function () use ($project): void {
                    $sequence = 0;
                    DB::table('qa_runs')->where('project_id', $project->id)->select('id')->chunkById(200, function ($runs) use (&$sequence): void {
                        foreach ($runs as $run) {
                            DB::table('qa_runs')->where('id', $run->id)->update(['number' => ++$sequence, 'diagnostic_id' => (string) Str::uuid()]);
                        }
                    });
                    DB::table('projects')->where('id', $project->id)->update([
                        'slug' => Project::slugStem($project->name).'-'.$project->id,
                        'run_sequence' => $sequence,
                    ]);
                });
            }
        });

        Schema::create('repair_candidates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('qa_run_id')->constrained()->cascadeOnDelete();
            $table->string('digest', 64);
            $table->string('source_sha', 40);
            $table->json('files');
            $table->json('finding_ids');
            $table->json('verification');
            $table->timestamps();
            $table->unique(['qa_run_id', 'digest']);
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->string('slug', 120)->nullable(false)->change();
            $table->unique('slug');
        });
        Schema::table('qa_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('number')->nullable(false)->change();
            $table->unique(['project_id', 'number']);
        });
    }

    public function down(): void
    {
        DB::table('qa_rules')->whereIn('id', ['ux.visible-link-destination', 'backend.page-http-response'])->delete();
        Schema::dropIfExists('repair_candidates');
        Schema::table('qa_runs', function (Blueprint $table): void {
            $table->dropUnique(['project_id', 'number']);
            $table->dropUnique(['request_id']);
            $table->dropUnique(['diagnostic_id']);
            $table->dropColumn(['number', 'request_id', 'diagnostic_id']);
        });
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropUnique(['slug']);
            $table->dropColumn(['slug', 'run_sequence', 'run_preferences', 'run_preferences_version']);
        });
    }
};
