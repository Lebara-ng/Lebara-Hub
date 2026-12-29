<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();                 // ceo, coo, cso, cpbi, cx, bss, cb, sd, bmc, pmo, hr, pi, fin, comp, adm
            $t->string('name');
            $t->string('nav')->nullable();
            $t->string('icon')->default('building');
            $t->string('grp')->default('dept');           // lead | dept
            $t->string('head_title')->nullable();
            $t->json('categories');
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('department_user', function (Blueprint $t) {
            $t->foreignId('department_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('position')->default(0); // first = primary department
            $t->primary(['department_id', 'user_id']);
        });

        // Documents are links only (SharePoint / OneDrive); nothing is uploaded
        Schema::create('document_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('department_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('url', 2048);
            $t->string('category');
            $t->string('level')->default('dept');        // dept | hod | named
            $t->json('people')->nullable();              // emails or names for "named"
            $t->string('type')->default('doc');          // doc | report | policy
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('news_posts', function (Blueprint $t) {
            $t->id();
            $t->string('category');                      // Company, C-Suite, IT, HR or a department name
            $t->string('title');
            $t->text('body')->nullable();
            $t->string('icon')->default('news');
            $t->string('tone')->default('sky');          // pink | sky | neutral
            $t->timestamp('published_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->dateTime('starts_at')->nullable();
            $t->string('when_text')->nullable();
            $t->string('location')->nullable();
            $t->string('host')->nullable();
            $t->text('description')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('event_rsvps', function (Blueprint $t) {
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
            $t->primary(['event_id', 'user_id']);
        });

        Schema::create('month_tags', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');            // 0 = January … 11 = December (same as the page)
            $t->string('tag');
            $t->string('note')->nullable();
            $t->timestamps();
            $t->unique(['year', 'month']);
        });

        Schema::create('guides', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('chip');
            $t->string('title');
            $t->string('summary')->nullable();
            $t->string('icon')->default('book');
            $t->json('steps');
            $t->unsignedInteger('position')->default(0);
            $t->boolean('published')->default(true);
            $t->timestamps();
        });

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('chip');
            $t->string('title');
            $t->string('summary')->nullable();
            $t->string('icon')->default('box');
            $t->text('body')->nullable();
            $t->unsignedInteger('position')->default(0);
            $t->boolean('published')->default(true);
            $t->timestamps();
        });

        Schema::create('approvals', function (Blueprint $t) {  // audit trail for every approve / reject
            $t->id();
            $t->morphs('approvable');
            $t->unsignedTinyInteger('stage');
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action');                        // approved | rejected | returned
            $t->text('comment')->nullable();
            $t->timestamps();
        });

        Schema::create('leave_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('type');
            $t->date('start_date');
            $t->date('end_date');
            $t->unsignedSmallInteger('days');
            $t->text('reason')->nullable();
            $t->unsignedTinyInteger('stage')->default(1); // 1 line manager → 2 COO → 3 HR → 4 recorded
            $t->string('status')->default('With line manager');
            $t->unsignedTinyInteger('rejected_stage')->nullable();
            $t->timestamps();
        });

        Schema::create('expense_claims', function (Blueprint $t) {
            $t->id();
            $t->string('ref')->nullable()->unique();
            $t->string('kind')->default('staff');        // staff | coo
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('route_to')->nullable();          // staff claims: Finance | HR | COO
            $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $t->string('category')->nullable();          // COO claims
            $t->string('budget_line')->nullable();
            $t->string('pay_to')->nullable();
            $t->string('vendor')->nullable();
            $t->string('po')->nullable();
            $t->text('justification')->nullable();
            $t->decimal('total', 14, 2)->default(0);
            $t->unsignedTinyInteger('stage')->default(1);
            $t->string('status');
            $t->unsignedTinyInteger('rejected_stage')->nullable();
            $t->timestamps();
        });

        Schema::create('expense_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('expense_claim_id')->constrained()->cascadeOnDelete();
            $t->date('spent_on')->nullable();
            $t->string('category');
            $t->string('description')->nullable();
            $t->decimal('amount', 14, 2);
            $t->string('receipt_path')->nullable();
            $t->string('receipt_name')->nullable();
            $t->timestamps();
        });

        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->string('ref')->nullable()->unique();     // IT-0001
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('subject');
            $t->string('category');
            $t->string('priority')->default('Medium');
            $t->text('description')->nullable();
            $t->string('assignee')->nullable();
            $t->string('status')->default('open');       // open | prog | wait | esc | done
            $t->string('attachment_path')->nullable();
            $t->string('attachment_name')->nullable();
            $t->timestamp('first_response_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('pause_started_at')->nullable();
            $t->double('paused_minutes')->default(0);
            $t->timestamp('escalation_notified_at')->nullable();
            $t->timestamps();
        });

        Schema::create('equipment_requests', function (Blueprint $t) {
            $t->id();
            $t->string('ref')->nullable()->unique();     // HR-EQ-0001
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('item');
            $t->text('reason');
            $t->date('needed_by')->nullable();
            $t->string('status')->default('With HR');
            $t->timestamps();
        });

        Schema::create('finance_enquiries', function (Blueprint $t) {
            $t->id();
            $t->string('ref')->nullable()->unique();     // FE-0001
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('topic');
            $t->string('reference')->nullable();
            $t->string('subject');
            $t->text('details')->nullable();
            $t->string('status')->default('Sent to Finance');
            $t->text('reply')->nullable();
            $t->timestamps();
        });

        Schema::create('attendances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('date');
            $t->dateTime('clock_in');
            $t->dateTime('clock_out')->nullable();
            $t->string('mode')->default('Office');      // Office | WFH | Trip
            $t->boolean('late')->default(false);
            $t->string('ip', 45)->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'date']);
        });

        Schema::create('trips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('from_date');
            $t->date('to_date');
            $t->string('note')->nullable();
            $t->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('tracker_submissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('date');
            $t->string('department_name')->nullable();
            $t->json('rows');
            $t->text('next_plan')->nullable();
            $t->text('blockers')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name')->nullable();
            $t->string('mgr_status')->default('Pending'); // Pending | Approved | Returned
            $t->text('mgr_note')->nullable();
            $t->foreignId('mgr_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('mgr_at')->nullable();
            $t->timestamps();
        });

        Schema::create('tracker_comments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tracker_submission_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->text('body');
            $t->timestamps();
        });

        Schema::create('inventory_items', function (Blueprint $t) {
            $t->id();
            $t->string('code')->nullable()->unique();    // INV-0001
            $t->string('item');
            $t->string('category')->default('Other');
            $t->string('location')->nullable();
            $t->integer('qty')->default(0);
            $t->integer('reorder')->default(0);
            $t->timestamps();
        });

        Schema::create('inventory_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inventory_item_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('text');
            $t->timestamps();
        });

        Schema::create('inventory_requests', function (Blueprint $t) {
            $t->id();
            $t->string('ref')->nullable()->unique();     // IR-0001
            $t->foreignId('inventory_item_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('qty');
            $t->string('reason')->nullable();
            $t->string('status')->default('Awaiting Finance');
            $t->timestamps();
        });

        Schema::create('hub_notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->string('body')->nullable();
            $t->string('href')->nullable();
            $t->string('kind')->default('info');         // info | approve | hr
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'read_at']);
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->json('value')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['settings', 'hub_notifications', 'inventory_requests', 'inventory_movements', 'inventory_items', 'tracker_comments',
                  'tracker_submissions', 'trips', 'attendances', 'finance_enquiries', 'equipment_requests', 'tickets', 'expense_lines',
                  'expense_claims', 'leave_requests', 'approvals', 'products', 'guides', 'month_tags', 'event_rsvps', 'events',
                  'news_posts', 'document_links', 'department_user', 'departments'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
