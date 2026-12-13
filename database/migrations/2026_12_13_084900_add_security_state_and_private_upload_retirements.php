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
            $table->unsignedBigInteger('session_version')->default(0);
            $table->text('otp_delivery_value')->nullable();
            $table->boolean('registration_password_confirm')->default(false);
        });
        Schema::table('password_reset_tokens', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('otp_delivery_value')->nullable();
        });
        Schema::table('company_documents', function (Blueprint $table): void {
            $table->timestamp('retirement_eligible_at')->nullable()->index();
            $table->timestamp('file_retired_at')->nullable();
        });
        Schema::table('job_seeker_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('cv_size')->nullable();
            $table->unsignedBigInteger('avatar_size')->nullable();
        });
        Schema::create('private_upload_retirements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('disk');
            $table->string('path');
            $table->unsignedBigInteger('size');
            $table->timestamp('purge_after')->index();
            $table->timestamp('purged_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new LogicException('This migration retains security state. Use a forward migration.');
    }
};
