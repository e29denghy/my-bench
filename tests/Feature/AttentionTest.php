<?php

namespace Tests\Feature;

use App\Jobs\RunCodexTask;
use App\Services\AttentionList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttentionTest extends TestCase
{
    use RefreshDatabase;

    private string $doc;

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 09:10'));
        $root = Storage::fake('local')->path('knowledge');
        config(['services.knowledge.root' => $root]);
        $this->doc = $root.'/my-project/Demo/TODO.md';
        File::ensureDirectoryExists(dirname($this->doc));
        $this->project = $this->postJson('/projects', ['name' => 'Demo'])->json('id');
    }

    private function syncItem(string $title): array
    {
        File::put($this->doc, "# Demo\n## Todo\n- ".$title."\n");
        $this->artisan('bench:sync-local')->assertSuccessful();

        return $this->getJson('/knowledge/followups')->assertOk()->json('0');
    }

    private function url(array $item): string
    {
        return "/knowledge/projects/{$item['project_id']}/followups/{$item['item_key']}";
    }

    public function test_followup_overlays_survive_rename_and_create_only_one_confirmed_task(): void
    {
        $item = $this->syncItem('[P1] Check draft ^review');
        $url = $this->url($item);
        $this->patchJson($url, ['followup_date' => '2026-12-04', 'remind_time' => '15:00'])->assertOk();
        $renamed = $this->syncItem('[P0] Read final copy ^review');
        $this->assertSame($item['item_key'], $renamed['item_key']);
        $this->assertSame('2026-12-04', $renamed['followup_date']);
        $this->getJson('/attention')->assertJsonCount(0, 'rows');
        $payload = ['title' => 'Read final copy', 'scheduled' => '2026-12-07', 'criteria' => 'All sections checked'];
        $id = $this->postJson($url.'/arrange', $payload)->assertOk()->json('task_id');
        $this->postJson($url.'/arrange', $payload)->assertOk()->assertJsonPath('task_id', $id);
        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseHas('tasks', ['id' => $id, 'scheduled' => '2026-12-07']);
        $changed = $this->syncItem('A completely different title');
        $this->getJson('/knowledge/followups/unmatched')->assertOk()->assertJsonPath('0.item_key', $item['item_key']);
        $this->postJson($this->url($changed).'/relink', ['previous' => $item['item_key']])->assertOk();
        $this->getJson('/knowledge/followups')->assertJsonPath('0.task_id', $id)->assertJsonPath('0.remind_time', '15:00');
        $this->patchJson('/tasks/'.$id, ['status' => 'done', 'revision' => 0])->assertOk();
        $this->travelTo(Carbon::parse('2026-12-08 12:00'));
        $this->getJson('/attention')->assertJsonCount(0, 'rows');
    }

    public function test_suggestions_are_quiet_and_timed_reminders_respect_snoozing_and_rescheduling(): void
    {
        $item = $this->syncItem('[P0] Review');
        DB::table('notification_settings')->update(['enabled' => true]);
        $list = app(AttentionList::class);
        $this->assertSame([], $list->pending());
        $this->getJson('/attention')->assertJsonPath('rows.0.kind', 'suggestion');
        $url = $this->url($item);
        $this->patchJson($url, ['followup_date' => '2026-12-01', 'remind_time' => '09:15', 'waiting' => true])->assertOk();
        $this->assertSame([], $list->pending());
        $this->travelTo(Carbon::parse('2026-12-01 09:16'));
        $id = $this->getJson('/attention')->assertJsonPath('rows.0.kind', 'waiting')->json('rows.0.id');
        $this->assertCount(1, $list->pending()['keys']);
        $this->postJson('/attention/decide', ['id' => $id, 'action' => 'snooze', 'until' => '2026-12-01T10:30'])->assertOk();
        $this->assertSame([], $list->pending());
        $this->travelTo(Carbon::parse('2026-12-01 10:31'));
        $this->assertCount(1, $list->pending()['keys']);
        $this->patchJson($url, ['followup_date' => '2026-12-04', 'remind_time' => '15:00'])->assertOk();
        $this->assertSame([], $list->pending());
        $this->postJson('/attention/decide', ['id' => $id, 'action' => 'dismiss'])->assertConflict();
    }

    public function test_notification_delivery_is_quiet_at_night_merges_missed_items_and_deduplicates(): void
    {
        DB::table('notification_settings')->update(['enabled' => true]);
        foreach (['blocked', 'review', 'todo'] as $status) {
            DB::table('tasks')->insert(['project_id' => $this->project, 'title' => $status, 'status' => $status, 'scheduled' => '2026-12-01']);
        }
        $list = app(AttentionList::class);
        $this->travelTo(Carbon::parse('2026-12-01 23:30'));
        $this->assertSame([], $list->pending());
        $this->travelTo(Carbon::parse('2026-12-02 09:00'));
        $batch = $list->pending();
        $this->assertSame('3 项工作需要你查看', $batch['body']);
        $this->assertSame('attention', $batch['target']);
        Process::fake(fn () => Process::result());
        $this->artisan('bench:notify')->assertSuccessful();
        $this->artisan('bench:notify')->assertSuccessful();
        $this->assertDatabaseCount('notification_receipts', 2);
        Process::assertRanTimes(fn ($p) => in_array('--notify', $p->command, true), 1);
        $this->assertSame([], $list->pending());
        $this->travelTo(Carbon::parse('2026-12-05 12:00'));
        $this->assertSame([], $list->pending());
    }

    public function test_denied_notification_stays_pending_and_unchanged_workbench_returns_no_payload(): void
    {
        DB::table('tasks')->insert(['title' => 'Example', 'project_id' => $this->project, 'status' => 'blocked']);
        $this->assertSame([], app(AttentionList::class)->pending());
        $this->patchJson('/attention/settings', ['enabled' => true, 'digest_at' => '09:00', 'quiet_start' => '21:00', 'quiet_end' => '08:00'])->assertOk();
        Process::fake(fn () => Process::result(exitCode: 77));
        $this->artisan('bench:notify')->assertSuccessful();
        $this->assertDatabaseCount('notification_receipts', 0);
        $this->assertNotEmpty(app(AttentionList::class)->pending());
        $etag = $this->getJson('/')->assertOk()->headers->get('ETag');
        $this->withHeader('If-None-Match', $etag)->getJson('/')->assertStatus(304);
        $this->postJson('/projects', ['name' => 'Another'])->assertCreated();
        $this->withHeader('If-None-Match', $etag)->getJson('/')->assertOk();
    }

    public function test_worker_failure_and_success_generate_different_actions(): void
    {
        DB::table('notification_settings')->update(['enabled' => true]);
        $task = DB::table('tasks')->insertGetId(['project_id' => $this->project, 'title' => 'Review', 'status' => 'doing', 'revision' => 1]);
        $run = DB::table('codex_dispatches')->insertGetId(['task_id' => $task, 'approval' => (string) Str::uuid(), 'revision' => 1,
            'workspace' => '/nonexistent-bench-fixture', 'instructions' => '', 'prompt' => 'test', 'state' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        (new RunCodexTask($run))->handle();
        $this->getJson('/attention')->assertJsonPath('rows.0.kind', 'blocked')->assertJsonPath('rows.0.run_id', $run);
        $this->assertDatabaseHas('tasks', ['id' => $task, 'status' => 'blocked']);
        $this->getJson('/knowledge/digest?period=month&date=2026-12-01')->assertJsonPath('work.0.reason', '当前受阻');
        DB::table('codex_dispatches')->where('id', $run)->update(['state' => 'review', 'notify_result' => true]);
        DB::table('tasks')->where('id', $task)->update(['status' => 'review']);
        $this->getJson('/attention')->assertJsonPath('rows.0.kind', 'review')->assertJsonPath('rows.0.instant', true);
        $this->assertSame('tasks/'.$task, app(AttentionList::class)->pending()['target']);
    }
}
