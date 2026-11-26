<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 14 – link tickets and ticket events to the journal entries that posted them. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['tickets', 'ticket_events'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('journal_entry_id')->nullable()->after('financially_posted_at')->constrained('journal_entries')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['tickets', 'ticket_events'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('journal_entry_id'));
        }
    }
};
