<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment requests, their documents, and one approval route for every claim:
 * line manager → Finance review → COO → Finance payment → paid.
 * Existing claims (staff and COO Office) become ordinary expense claims. Paid and rejected claims keep their result.
 * Claims still in progress restart at the line manager, with their receipts and history kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_claims', function (Blueprint $t) {
            $t->json('route')->nullable();               // e.g. ["mgr","fin1","coo","fin2"]; stage 1 = first entry, stage after the last = paid
            $t->date('due_date')->nullable();            // payment requests only, from here down
            $t->string('invoice_no')->nullable();
            $t->string('bank')->nullable();
            $t->string('account_no')->nullable();
        });
        Schema::table('approvals', function (Blueprint $t) {
            $t->string('label')->nullable();             // what the history shows, e.g. "Approved by COO"
        });
        Schema::create('claim_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('expense_claim_id')->constrained()->cascadeOnDelete();
            $t->string('slot');                          // inv | agr | sup
            $t->string('path');
            $t->string('name');
            $t->unsignedBigInteger('size')->default(0);
            $t->timestamps();
        });

        $full = json_encode(['mgr', 'fin1', 'coo', 'fin2']);
        foreach (DB::table('expense_claims')->orderBy('id')->get() as $c) {
            $new = ['kind' => 'exp', 'route' => $full];
            if (! $c->department_id) {
                $new['department_id'] = DB::table('department_user')->where('user_id', $c->user_id)->orderBy('position')->value('department_id');
            }
            if ($c->rejected_stage !== null) {           // show the rejection at the matching step of the new route
                $at = $c->kind === 'coo'
                    ? ([1 => 1, 2 => 3, 3 => 3, 4 => 4, 5 => 4][(int) $c->rejected_stage] ?? 1)
                    : ((int) $c->rejected_stage >= 2 ? 4 : (['Finance' => 2, 'COO' => 3][$c->route_to] ?? 1));
                $new += ['stage' => $at, 'rejected_stage' => $at, 'status' => 'Rejected'];
            } elseif ($c->status === 'Paid') {
                $new += ['stage' => 5];
            } else {
                $new += ['stage' => 1, 'status' => 'With line manager'];
            }
            DB::table('expense_claims')->where('id', $c->id)->update($new);
        }
        DB::table('approvals')->where('approvable_type', 'App\\Models\\ExpenseClaim')->where('action', 'approved')->update(['label' => 'Approved (earlier route)']);
        DB::table('approvals')->where('approvable_type', 'App\\Models\\ExpenseClaim')->where('action', 'rejected')->update(['label' => 'Rejected (earlier route)']);
    }

    // The earlier routes can't be rebuilt from this data. To go back, restore the database backup taken before the update.
    public function down(): void
    {
        Schema::dropIfExists('claim_documents');
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn('label'));
        Schema::table('expense_claims', fn (Blueprint $t) => $t->dropColumn(['route', 'due_date', 'invoice_no', 'bank', 'account_no']));
    }
};
