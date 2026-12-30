<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The people each request was sent to. Older requests stay empty and keep going to the usual people. */
return new class extends Migration
{
    private const TABLES = ['expense_claims', 'leave_requests', 'tickets', 'equipment_requests', 'finance_enquiries', 'inventory_requests'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $t) { $t->json('sent_to')->nullable(); });
        }
        Schema::table('inventory_requests', function (Blueprint $t) { $t->string('note')->nullable(); });   // reason when rejected
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $t) { $t->dropColumn('sent_to'); });
        }
        Schema::table('inventory_requests', function (Blueprint $t) { $t->dropColumn('note'); });
    }
};
