<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('followup_dates', function (Blueprint $table) {
            $table->string('remind_time', 5)->nullable();
            $table->text('source_title')->nullable();
            $table->foreignId('task_id')->nullable()->constrained();
            $table->boolean('handled')->default(false);
            $table->boolean('waiting')->default(false);
        });
        Schema::table('codex_dispatches', function (Blueprint $t) {
            $t->boolean('notify_result')->default(false);
            $t->json('evidence')->nullable();
        });
        Schema::create('attention_decisions', function (Blueprint $t) {
            $t->string('event_key')->primary();
            $t->dateTime('snoozed_until')->nullable();
            $t->boolean('dismissed')->default(false);
        });
        Schema::create('notification_receipts', function (Blueprint $t) {
            $t->string('event_key')->primary();
            $t->timestamp('sent_at');
        });
        Schema::create('notification_settings', function (Blueprint $t) {
            $t->id();
            $t->boolean('enabled')->default(false);
            $t->string('digest_at', 5)->default('09:00');
            $t->string('quiet_start', 5)->default('21:00');
            $t->string('quiet_end', 5)->default('08:00');
        });
        DB::table('notification_settings')->insert(['id' => 1]);
        // Older workers marked failed runs for review. Respect subsequent personal edits.
        DB::table('tasks')->where('status', 'review')->whereExists(function ($q) {
            $q->from('codex_dispatches as d')->whereColumn('d.task_id', 'tasks.id')
                ->where('d.state', 'failed')->whereRaw('tasks.revision = d.revision + 1')
                ->whereNotExists(fn ($later) => $later->from('codex_dispatches as newer')
                    ->whereColumn('newer.task_id', 'd.task_id')->whereColumn('newer.id', '>', 'd.id'));
        })->update(['status' => 'blocked']);
    }

    public function down(): void
    {
        DB::table('tasks')->where('status', 'blocked')->update(['status' => 'review']);
        Schema::dropIfExists('notification_settings');
        Schema::dropIfExists('notification_receipts');
        Schema::dropIfExists('attention_decisions');
        Schema::table('codex_dispatches', fn (Blueprint $t) => $t->dropColumn(['notify_result', 'evidence']));
        Schema::table('followup_dates', function (Blueprint $t) {
            $t->dropConstrainedForeignId('task_id');
            $t->dropColumn(['remind_time', 'source_title', 'handled', 'waiting']);
        });
    }
};
