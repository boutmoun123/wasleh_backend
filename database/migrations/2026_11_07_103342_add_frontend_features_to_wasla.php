<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_seeker_profiles', function (Blueprint $table) {
            $table->json('portfolio')->nullable();
            $table->json('certificates')->nullable();
            $table->json('references')->nullable();
            $table->string('avatar_disk')->nullable();
            $table->string('avatar_path')->nullable();
        });
        Schema::create('job_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar');
            $table->string('name_en');
            $table->string('slug')->unique();
            $table->timestamps();
        });
        foreach ([
            ['تقنية المعلومات', 'Information Technology', 'information-technology'],
            ['التصميم والإبداع', 'Design and Creativity', 'design-creativity'],
            ['المبيعات والتسويق', 'Sales and Marketing', 'sales-marketing'],
            ['الموارد البشرية', 'Human Resources', 'human-resources'],
            ['القطاع المالي', 'Finance', 'finance'],
            ['الهندسة', 'Engineering', 'engineering'],
        ] as [$arabic, $english, $slug]) {
            DB::table('job_categories')->insert([
                'name_ar' => $arabic, 'name_en' => $english, 'slug' => $slug,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        Schema::table('job_posts', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->constrained('job_categories')->nullOnDelete();
        });
        Schema::create('saved_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_post_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'job_post_id']);
        });
        Schema::create('profile_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('job_seeker_profiles')->cascadeOnDelete();
            $table->foreignId('viewer_id')->constrained('users')->cascadeOnDelete();
            $table->date('viewed_on');
            $table->timestamps();
            $table->unique(['profile_id', 'viewer_id', 'viewed_on']);
        });
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('price_minor')->default(0);
            $table->string('currency', 3);
            $table->unsignedInteger('duration_days');
            $table->unsignedInteger('post_quota');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->string('status')->default('pending');
            $table->json('plan_snapshot');
            $table->unsignedInteger('remaining_posts')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('profile_views');
        Schema::dropIfExists('saved_jobs');
        Schema::table('job_posts', fn (Blueprint $table) => $table->dropConstrainedForeignId('category_id'));
        Schema::dropIfExists('job_categories');
        Schema::table('job_seeker_profiles', fn (Blueprint $table) => $table->dropColumn(['portfolio', 'certificates', 'references', 'avatar_disk', 'avatar_path']));
    }
};
