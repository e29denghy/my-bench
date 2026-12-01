<?php

namespace Tests\Feature;

use App\Services\CodexSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkbenchTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_attachment_confirmation_and_undo(): void
    {
        Storage::fake('local');
        $pid = $this->postJson('/projects', ['name' => '测试项目'])->assertCreated()->json('id');
        $note = $this->post('/messages', ['project_id' => $pid, 'body' => '明天核对原稿', 'files' => [UploadedFile::fake()->createWithContent('notes.txt', '原始依据')]], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->assertDatabaseCount('tasks', 0);
        $page = $this->getJson('/')->assertOk()->json();
        $draft = $page['notes'][0]['draft'];
        $this->assertSame(today()->addDay()->toDateString(), $draft[0]['scheduled']);
        $this->get($page['notes'][0]['files'][0]['url'])->assertDownload('notes.txt');
        $draft[0]['title'] = '核对原稿';
        foreach ([1, 2] as $_) {
            $this->postJson("/messages/$note/confirm", ['tasks' => $draft])->assertOk();
        }
        $this->assertDatabaseCount('tasks', 1);
        $task = DB::table('tasks')->first();
        $this->patchJson("/tasks/$task->id", ['status' => 'doing', 'revision' => 0])->assertOk();
        $this->patchJson("/tasks/$task->id", ['status' => 'done', 'revision' => 0])->assertConflict();
        $this->patchJson("/tasks/$task->id", ['status' => 'done', 'revision' => 1])->assertOk();
        $this->postJson("/tasks/$task->id/undo", ['revision' => 2])->assertOk();
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'doing', 'completed_at' => null]);
        $this->postJson("/tasks/$task->id/undo", ['revision' => 2])->assertConflict();
    }

    public function test_sync_is_paginated_idempotent_and_preserves_local_acceptance(): void
    {
        $row = ['id' => 't1', 'title' => '变更已就绪', 'environment_id' => 'e1', 'environment_label' => 'Project', 'status' => 'Ready', 'updated_at' => now()->toIso8601String()];
        Process::fake(function ($process) use ($row) {
            $next = in_array('--cursor', $process->command, true);

            return Process::result(json_encode(['tasks' => [$next ? [...$row, 'id' => 't2'] : $row], 'cursor' => $next ? null : 'page2']));
        });
        $sync = app(CodexSync::class);
        $this->assertSame(2, $sync->run());
        $this->assertDatabaseHas('tasks', ['codex_id' => 't1', 'status' => 'review']);
        $id = DB::table('tasks')->where('codex_id', 't1')->value('id');
        $this->patchJson("/tasks/$id", ['status' => 'done', 'revision' => 0])->assertOk();
        $sync->run();
        $this->assertDatabaseCount('projects', 1);
        $this->assertDatabaseCount('tasks', 2);
        $this->assertDatabaseCount('events', 3);
        $this->assertDatabaseHas('tasks', ['id' => $id, 'status' => 'done']);
    }

    public function test_failed_second_page_leaves_no_partial_import(): void
    {
        Process::fake(function ($process) {
            if (in_array('--cursor', $process->command, true)) {
                return Process::result(exitCode: 1);
            }

            return Process::result(json_encode(['tasks' => [['id' => 't', 'title' => 'Task', 'status' => 'Pending', 'updated_at' => now()->toIso8601String()]], 'cursor' => 'next']));
        });
        $this->postJson('/sync')->assertServiceUnavailable();
        $this->assertDatabaseCount('tasks', 0);
        $this->assertNotNull($this->getJson('/')->json('syncError'));
    }

    public function test_model_plan_remains_a_draft(): void
    {
        config(['services.planner.key' => 'testing']);
        Http::fake(['api.openai.com/*' => Http::response(['output' => [['content' => [['type' => 'output_text', 'text' => json_encode(['reply' => '已整理', 'tasks' => [['title' => '评审', 'scheduled' => today()->toDateString(), 'criteria' => '签字']]])]]]]])]);
        $id = $this->postJson('/projects', ['name' => '项目'])->json('id');
        $this->postJson('/messages', ['body' => '安排评审', 'project_id' => $id])->assertCreated();
        $this->assertSame('评审', $this->getJson('/')->json('notes.0.draft.0.title'));
        $this->assertDatabaseCount('tasks', 0);
    }
}
