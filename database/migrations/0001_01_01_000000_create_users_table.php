<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Replaces Laravel's default users migration: Sabihub accounts have no password until the person opens their set-up link. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('employee_id')->nullable()->unique();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('job_title')->nullable();
            $t->string('role')->default('staff');          // admin, ceo, coo, cso, hod, staff, partner
            $t->string('status')->default('Active');       // Active, Suspended, Deactivated
            $t->string('password')->nullable();             // bcrypt hash; null until set
            $t->timestamp('password_set_at')->nullable();
            $t->string('setup_token_hash', 64)->nullable(); // sha256 of the one-time set-up token
            $t->timestamp('setup_token_expires_at')->nullable();
            $t->timestamp('reset_requested_at')->nullable();
            $t->foreignId('line_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('phone')->nullable();
            $t->string('location')->nullable();
            $t->unsignedTinyInteger('wfh_day')->nullable(); // 1 = Monday … 5 = Friday, set by HR
            $t->date('wfh_from')->nullable();
            $t->json('partner_access')->nullable();         // {"depts":[...], "feat":{...}} for partners
            $t->json('preferences')->nullable();            // settings, training progress, drafts
            $t->timestamp('last_login_at')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
