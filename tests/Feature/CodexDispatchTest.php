<?php

namespace Tests\Feature;

use App\Jobs\RunCodexTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CodexDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_directory_from_project_homepage_takes_precedence_and_can_be_changed(): void
    {
        $disk = Storage::fake('local');
        foreach (['repos/Example', 'repos/main repo', 'knowledge/my-project/Example'] as $dir) {
            $disk->makeDirectory($dir);
        }
        config(['services.knowledge.root' => $disk->path('knowledge'), 'services.codex.roots' => [$disk->path('repos')]]);
        $project = $this->postJson('/projects', ['name' => 'Example'])->json('id');
        $task = DB::table('tasks')->insertGetId(['project_id' => $project, 'title' => '检查目录']);
        DB::table('knowledge_projects')->insert(['project_id' => $project, 'source' => 'my-project/Example', 'fingerprint' => 'sample', 'summary' => '', 'followups' => '[]']);
        $url = "/tasks/$task/codex";
        $homepage = 'knowledge/my-project/Example/Example-首页.md';
        $path = $disk->path('repos/main repo');
        $other = $disk->path('repos/Example');
        $this->getJson($url)->assertJsonPath('workspace', $other);
        $disk->put($homepage, '| 集成版 | `'.$path.'` | 当前集成与线上发布来源 |');
        $this->getJson($url)->assertJsonPath('workspace', $path)->assertJsonPath('workspace_source', '项目知识库');
        $disk->put($homepage, '项目目录为 [本地仓库](file://'.str_replace(' ', '%20', $path).')。');
        $this->getJson($url)->assertJsonPath('workspace', $path);
        $this->postJson("$url/preview", ['workspace' => $other, 'revision' => 0])->assertOk()->assertJsonPath('workspace', $other);
        $disk->put($homepage, "项目目录：`$path`\n项目目录：`$other`");
        $this->getJson($url)->assertJsonPath('workspace', '');
        $disk->put($homepage, '项目目录：`/`');
        $this->getJson($url)->assertJsonPath('workspace', '');
    }

    public function test_model_rejection_is_reported_without_exposing_raw_output(): void
    {
        Queue::fake();
        $disk = Storage::fake('local');
        $disk->makeDirectory('repo');
        config(['services.codex.roots' => [$disk->path('')], 'services.codex.binary' => $disk->path('mock-cli'), 'services.codex.model' => 'requested-model']);
        $project = $this->postJson('/projects', ['name' => 'Example'])->json('id');
        $task = DB::table('tasks')->insertGetId(['project_id' => $project, 'title' => '模型检查']);
        $url = "/tasks/$task/codex";
        $draft = $this->postJson("$url/preview", ['workspace' => $disk->path('repo'), 'revision' => 0])->json('approval');
        $run = $this->postJson("$url/dispatch", ['approval' => $draft])->assertAccepted()->json('id');
        $disk->put('mock-cli', <<<'SH'
#!/bin/sh
while [ "$#" -gt 1 ]; do
  if [ "$1" = "--model" ] && [ "$2" = "requested-model" ]; then
    echo '{"type":"turn.failed","error":{"message":"model_not_found: private diagnostic"}}'
  fi
  shift
done
exit 1
SH);
        chmod($disk->path('mock-cli'), 0700);
        (new RunCodexTask($run))->handle();
        $response = $this->getJson($url)->assertJsonPath('runs.0.state', 'failed');
        $this->assertStringContainsString('本次 CLI 无法使用所选模型', DB::table('codex_dispatches')->where('id', $run)->value('result'));
        $response->assertJsonMissingPath('runs.0.result');
        $response->assertDontSee('private diagnostic');
    }

    public function test_queue_worker_records_failure_and_honours_later_user_edits(): void
    {
        $disk = Storage::fake('local');
        $disk->makeDirectory('repo');
        config(['services.codex.roots' => [$disk->path('')], 'services.codex.binary' => '/usr/bin/false']);
        $project = $this->postJson('/projects', ['name' => 'Demo'])->json('id');
        $task = DB::table('tasks')->insertGetId(['project_id' => $project, 'title' => '检查格式']);
        $url = "/tasks/$task/codex";
        $input = ['workspace' => $disk->path('repo'), 'revision' => 0];
        $approval = $this->postJson("$url/preview", $input)->assertOk()->json('approval');
        $this->postJson("$url/dispatch", ['approval' => $approval])->assertAccepted();
        $this->assertDatabaseHas('jobs', ['queue' => 'codex']);
        $this->patchJson("/tasks/$task", ['revision' => 1, 'status' => 'done'])->assertOk();
        $this->artisan('queue:work', ['connection' => 'codex', '--queue' => 'codex', '--once' => true, '--tries' => 1])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('codex_dispatches', ['state' => 'failed', 'instructions' => '']);
        $this->assertDatabaseHas('tasks', ['id' => $task, 'status' => 'done', 'revision' => 2]);
    }

    public function test_preview_keeps_supplementary_instructions_and_confirm_runs_exactly_once(): void
    {
        Queue::fake();
        $disk = Storage::fake('local');
        $disk->makeDirectory('repo');
        $path = $disk->path('repo');
        config(['services.codex.roots' => [$disk->path('')], 'services.codex.binary' => $disk->path('fixture')]);
        $project = $this->postJson('/projects', ['name' => 'Example'])->json('id');
        $task = DB::table('tasks')->insertGetId(['project_id' => $project, 'title' => '整理文档', 'criteria' => '目录正确']);
        $url = "/tasks/$task/codex";
        $this->postJson("$url/preview", ['workspace' => '/', 'revision' => 0])->assertUnprocessable();
        $this->postJson("$url/dispatch", ['approval' => 'bogus'])->assertUnprocessable();
        $extra = "先检查 README\n保留现有段落";
        $draft = $this->postJson("$url/preview", ['workspace' => $path, 'revision' => 0, 'instructions' => $extra])->assertOk()->json();
        $this->assertStringContainsString("补充任务安排说明：\n".$extra, $draft['prompt']);
        Queue::assertNothingPushed();
        foreach ([1, 2] as $_) {
            $this->postJson("$url/dispatch", ['approval' => $draft['approval']])->assertAccepted();
        }
        Queue::assertPushed(RunCodexTask::class, 1);
        $this->assertDatabaseCount('codex_dispatches', 1);

        // An isolated stand-in echoes the input through the same CLI result-file interface.
        $disk->put('fixture', <<<'SH'
#!/bin/sh
while [ "$#" -gt 0 ]; do
    if [ "$1" = "--output-last-message" ]; then
        shift
        cat > "$1"
    fi
    shift
done
echo '{"type":"thread.started","thread_id":"01abcdef-1234-4321-8943-123456789abc"}'
echo '{"type":"item.completed","item":{"type":"file_change","changes":[{"path":"README.md","kind":"update"}]}}'
echo '{"type":"item.completed","item":{"type":"command_execution","command":"fixture private arguments","exit_code":0}}'
SH);
        chmod($disk->path('fixture'), 0700);
        $id = DB::table('codex_dispatches')->value('id');
        (new RunCodexTask($id))->handle();
        $this->getJson($url)->assertJsonPath('runs.0.state', 'review')
            ->assertJsonPath('runs.0.thread_id', '01abcdef-1234-4321-8943-123456789abc')
            ->assertJsonMissingPath('runs.0.instructions')->assertJsonMissingPath('runs.0.prompt')
            ->assertJsonMissingPath('runs.0.evidence')->assertJsonMissingPath('runs.0.result');
        $stored = DB::table('codex_dispatches')->find($id);
        $this->assertSame($draft['prompt'], $stored->result);
        $this->assertSame($extra, $stored->instructions);
        $evidence = json_decode($stored->evidence, true);
        $this->assertSame('README.md', $evidence['files'][0]['path']);
        $this->assertSame(['exit_code' => 0], $evidence['checks'][0]);
        $this->assertDatabaseHas('tasks', ['id' => $task, 'title' => '整理文档', 'criteria' => '目录正确', 'status' => 'review']);
        Process::fake();
        $this->postJson('/tasks/'.($task + 1)."/codex/runs/$id/open")->assertNotFound();
        if (PHP_OS_FAMILY === 'Darwin') {
            $this->postJson("$url/runs/$id/open")->assertOk();
            Process::assertRan(fn ($process) => $process->command === ['/usr/bin/open', 'codex://threads/01abcdef-1234-4321-8943-123456789abc']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->getJson($url)->assertForbidden();
    }

    public function test_continuation_uses_the_original_chat_and_directory_and_only_sends_the_new_instruction(): void
    {
        Queue::fake();
        $disk = Storage::fake('local');
        $disk->makeDirectory('project');
        $path = $disk->path('project');
        config(['services.codex.roots' => [$disk->path('')], 'services.codex.binary' => $disk->path('fixture')]);
        $project = $this->postJson('/projects', ['name' => 'Demo'])->json('id');
        $task = DB::table('tasks')->insertGetId(['project_id' => $project, 'title' => '原任务']);
        $other = DB::table('tasks')->insertGetId(['project_id' => $project, 'title' => '另一任务']);
        $thread = '01abcdef-1234-4321-8943-123456789abc';
        $previous = DB::table('codex_dispatches')->insertGetId(['task_id' => $task, 'approval' => fake()->uuid(),
            'revision' => 0, 'workspace' => $path, 'thread_id' => $thread, 'state' => 'review', 'prompt' => '历史指令', 'instructions' => '旧要求', 'result' => '历史答复']);
        $url = "/tasks/$task/codex";
        $input = ['resume_run_id' => $previous, 'revision' => 0, 'instructions' => '只补充验收项'];
        $this->postJson("/tasks/$other/codex/preview", $input)->assertUnprocessable();
        $this->postJson("$url/preview", [...$input, 'instructions' => '  '])->assertUnprocessable();
        $draft = $this->postJson("$url/preview", [...$input, 'workspace' => '/'])->assertOk()
            ->assertJsonPath('workspace', $path)->assertJsonPath('prompt', $input['instructions'])->json();
        Queue::assertNothingPushed();
        $id = $this->postJson("$url/dispatch", ['approval' => $draft['approval']])->assertAccepted()->json('id');
        $this->postJson("$url/dispatch", ['approval' => $draft['approval']])->assertJsonPath('id', $id);
        Queue::assertPushed(RunCodexTask::class, 1);
        $disk->put('fixture', <<<'SH'
#!/bin/sh
printf '%s\n' "$@" > argv
cat > input
SH);
        chmod($disk->path('fixture'), 0700);
        (new RunCodexTask($id))->handle();
        $args = file($path.'/argv', FILE_IGNORE_NEW_LINES);
        $this->assertContains('resume', $args);
        $this->assertSame([$thread, '-'], array_slice($args, -2));
        $this->assertSame('workspace-write', $args[array_search('--sandbox', $args, true) + 1]);
        $this->assertSame($path, $args[array_search('--cd', $args, true) + 1]);
        $this->assertSame($input['instructions'], file_get_contents($path.'/input'));
        $this->getJson($url)->assertJsonCount(2, 'runs')->assertJsonPath('runs.0.resume_run_id', $previous)
            ->assertJsonPath('runs.0.thread_id', $thread)->assertJsonPath('runs.0.state', 'review')->assertDontSee('历史答复');
        $this->getJson('/codex/dispatches')->assertJsonCount(1, 'runs')->assertJsonPath('runs.0.id', $id)
            ->assertJsonPath('runs.0.task_id', $task)->assertJsonMissingPath('runs.0.prompt')
            ->assertJsonMissingPath('runs.0.result')->assertJsonMissingPath('runs.0.evidence');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->getJson('/codex/dispatches')->assertForbidden();
    }
}
