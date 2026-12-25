<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['seeker_experiences', 'seeker_educations', 'seeker_skills', 'seeker_languages', 'seeker_certificates', 'seeker_portfolios', 'seeker_references'];

    public function up(): void
    {
        Schema::table('job_seeker_profiles', function (Blueprint $table): void {
            $table->timestamp('sections_migrated_at')->nullable();
        });
        foreach (self::TABLES as $name) {
            Schema::create($name, function (Blueprint $table) use ($name): void {
                $table->id();
                $table->foreignId('profile_id')->constrained('job_seeker_profiles')->cascadeOnDelete();
                $table->string('entry_id', 100);
                $table->unsignedInteger('sort_order');
                $table->unique(['profile_id', 'entry_id']);
                $table->index(['profile_id', 'sort_order', 'id']);
                $table->timestamps(6);
                switch ($name) {
                    case 'seeker_experiences':
                        $table->string('title_ar')->nullable();
                        $table->string('title_en')->nullable();
                        $table->string('company_ar')->nullable();
                        $table->string('company_en')->nullable();
                        $table->date('from')->nullable();
                        $table->date('to')->nullable();
                        $table->boolean('is_current')->nullable();
                        $table->text('desc_ar')->nullable();
                        $table->text('desc_en')->nullable();
                        $table->string('title')->nullable();
                        $table->string('company')->nullable();
                        $table->text('description')->nullable();
                        $table->string('start_date', 10)->nullable();
                        $table->string('end_date', 10)->nullable();
                        $table->double('years')->nullable();
                        $table->json('achievements')->nullable();
                        break;
                    case 'seeker_educations':
                        $table->string('degree_ar')->nullable();
                        $table->string('degree_en')->nullable();
                        $table->string('inst_ar')->nullable();
                        $table->string('inst_en')->nullable();
                        $table->string('major_ar')->nullable();
                        $table->string('major_en')->nullable();
                        $table->unsignedSmallInteger('from')->nullable();
                        $table->unsignedSmallInteger('to')->nullable();
                        $table->boolean('is_current')->nullable();
                        $table->string('degree')->nullable();
                        $table->string('institution')->nullable();
                        $table->string('field')->nullable();
                        $table->unsignedSmallInteger('year')->nullable();
                        break;
                    case 'seeker_skills':
                        $table->string('name', 100)->nullable()->index();
                        $table->string('level', 100)->nullable();
                        break;
                    case 'seeker_languages':
                        $table->string('name', 100)->nullable();
                        $table->string('level', 100)->nullable();
                        break;
                    case 'seeker_certificates':
                        $table->string('title')->nullable();
                        $table->string('issuer')->nullable();
                        $table->date('date')->nullable();
                        $table->string('url', 2048)->nullable();
                        $table->json('files')->nullable();
                        break;
                    case 'seeker_portfolios':
                        $table->string('title')->nullable();
                        $table->string('url', 2048)->nullable();
                        $table->text('description')->nullable();
                        $table->json('files')->nullable();
                        break;
                    case 'seeker_references':
                        $table->string('name')->nullable();
                        $table->string('position')->nullable();
                        $table->string('company')->nullable();
                        $table->string('phone', 30)->nullable();
                        $table->string('email')->nullable();
                        break;

                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (DB::table($name)->exists()) {
                throw new LogicException('Refusing to drop populated profile sections.');
            }
        }
        foreach (self::TABLES as $name) {
            Schema::drop($name);
        }
        Schema::table('job_seeker_profiles', function (Blueprint $table): void {
            $table->dropColumn('sections_migrated_at');
        });
    }
};
