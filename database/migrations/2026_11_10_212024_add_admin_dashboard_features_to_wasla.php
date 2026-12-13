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
        Schema::table('users', function (Blueprint $table): void {
            $table->string('admin_role', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
        });
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('registration_number', 100)->nullable();
            $table->text('verification_note')->nullable();
            $table->timestamp('frozen_at')->nullable();
            $table->text('freeze_reason')->nullable();
            $table->foreignId('frozen_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('job_posts', function (Blueprint $table): void {
            $table->timestamp('moderated_at')->nullable();
            $table->text('moderation_reason')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('quota_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('company_name');
            $table->string('actor_name');
            $table->unsignedInteger('amount');
            $table->unsignedInteger('balance_after');
            $table->string('note', 1000)->nullable();
            $table->timestamps();
        });
        Schema::create('admin_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->string('action', 100);
            $table->text('text');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        Schema::create('site_visits', function (Blueprint $table): void {
            $table->id();
            $table->date('visited_on')->index();
            $table->string('visitor_hash', 64);
            $table->timestamps();
            $table->unique(['visitor_hash', 'visited_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('site_visits');
        Schema::dropIfExists('admin_activities');
        Schema::dropIfExists('quota_adjustments');
        Schema::table('job_posts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('moderated_by');
            $table->dropColumn(['moderated_at', 'moderation_reason']);
        });
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('frozen_by');
            $table->dropColumn(['registration_number', 'verification_note', 'frozen_at', 'freeze_reason']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['admin_role', 'is_active', 'last_login_at']);
        });
    }
};
