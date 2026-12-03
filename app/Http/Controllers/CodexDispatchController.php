<?php

namespace App\Http\Controllers;

use App\Jobs\RunCodexTask;
use App\Services\ProjectWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class CodexDispatchController extends Controller
{
    public function __construct(private readonly ProjectWorkspace $workspaces) {}

    public function index(): JsonResponse
    {
        $latest = DB::table('codex_dispatches')->selectRaw('max(id)')->groupBy('task_id');

        return response()->json(['runs' => DB::table('codex_dispatches')->whereIn('id', $latest)->latest('id')
            ->select(['id', 'task_id', 'state', 'created_at'])->selectRaw('thread_id is not null as has_session')->get()]);
    }

    public function history(int $id): JsonResponse
    {
        $task = DB::table('tasks')->find($id);
        abort_unless($task, 404);

        return response()->json(['runs' => DB::table('codex_dispatches')->where('task_id', $id)->latest('id')
            ->get(['id', 'state', 'workspace', 'resume_run_id', 'thread_id', 'notify_result', 'created_at']),
            ...$this->workspaces->forProject($task->project_id)]);
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $input = $request->validate(['workspace' => 'required_without:resume_run_id|nullable|string|max:2048', 'resume_run_id' => 'nullable|integer|min:1',
            'instructions' => 'required_with:resume_run_id|nullable|string|max:8000', 'notify_result' => 'sometimes|boolean', 'revision' => 'required|integer|min:0']);
        $task = DB::table('tasks')->find($id);
        abort_unless($task, 404);
        abort_if($task->revision !== (int) $input['revision'] || $task->status === 'done', 409, '任务已变更或完成，请刷新。');
        $parent = null;
        if (isset($input['resume_run_id'])) {
            $parent = DB::table('codex_dispatches')->where('task_id', $id)->where('id', $input['resume_run_id'])->first(['id', 'state', 'thread_id', 'workspace']);
            abort_unless($parent && in_array($parent->state, ['review', 'failed'], true) && Str::isUuid($parent->thread_id ?? ''), 422, '这次派发没有可继续的会话。');
        }
        $path = $this->workspaces->validate($parent->workspace ?? $input['workspace']);
        abort_if($parent && $path !== $parent->workspace, 422, '原会话的目录已变更，请选择新开会话。');
        $project = DB::table('projects')->where('id', $task->project_id)->value('name');
        $extra = trim($input['instructions'] ?? '');
        $prompt = "项目：{$project}\n任务：{$task->title}";
        if ($task->scheduled) {
            $prompt .= "\n计划日期：{$task->scheduled}";
        }
        if ($task->criteria) {
            $prompt .= "\n完成条件：{$task->criteria}";
        }
        if ($extra !== '') {
            $prompt .= "\n\n补充任务安排说明：\n".$extra;
        }
        $draft = ['task_id' => $id, 'revision' => $task->revision, 'workspace' => $path, 'notify_result' => (bool) ($input['notify_result'] ?? false),
            'resume_run_id' => $parent?->id, 'thread_id' => $parent?->thread_id, 'instructions' => $extra, 'prompt' => $parent ? $extra : $prompt];
        $approval = (string) Str::uuid();
        Cache::put('codex-draft-'.$approval, $draft, now()->addMinutes(30));

        return response()->json(['approval' => $approval, 'prompt' => $draft['prompt'], 'workspace' => $path]);
    }

    public function dispatch(Request $request, int $id): JsonResponse
    {
        $approval = $request->validate(['approval' => 'required|uuid'])['approval'];
        $run = DB::transaction(function () use ($id, $approval): int {
            $task = DB::table('tasks')->where('id', $id)->lockForUpdate()->first();
            abort_unless($task, 404);
            $prior = DB::table('codex_dispatches')->where('approval', $approval)->where('task_id', $id)->value('id');
            if ($prior) {
                return $prior;
            }
            $draft = Cache::get('codex-draft-'.$approval);
            abort_unless($draft && $draft['task_id'] === $id, 422, '预览已失效，请重新预览。');
            abort_if($draft['revision'] !== $task->revision || $task->status === 'done', 409, '任务已变化，请重新预览。');
            abort_if(DB::table('codex_dispatches')->where('task_id', $id)->whereIn('state', ['queued', 'running'])->exists(), 409, '此任务已有派发正在执行。');
            abort_if($this->workspaces->validate($draft['workspace']) !== $draft['workspace'], 422, '执行目录已变化。');
            $run = DB::table('codex_dispatches')->insertGetId([...$draft, 'approval' => $approval, 'state' => 'queued',
                'revision' => $task->revision + 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('tasks')->where('id', $id)->update(['status' => 'doing', 'revision' => $task->revision + 1, 'updated_at' => now()]);
            DB::table('events')->insert(['project_id' => $task->project_id, 'task_id' => $id, 'label' => Str::limit('已派发到 Codex · '.$task->title, 240), 'created_at' => now(), 'updated_at' => now()]);
            RunCodexTask::dispatch($run)->onConnection('codex')->onQueue('codex');

            return $run;
        }, 3);

        return response()->json(['id' => $run], 202);
    }

    public function openChat(int $id, int $run): JsonResponse
    {
        $thread = DB::table('codex_dispatches')->where('id', $run)->where('task_id', $id)->value('thread_id');
        abort_unless(is_string($thread) && Str::isUuid($thread), 404);
        abort_unless(PHP_OS_FAMILY === 'Darwin', 422, '请使用会话 ID 在本机 Codex 打开。');
        $result = Process::timeout(5)->run(['/usr/bin/open', 'codex://threads/'.$thread]);
        abort_unless($result->successful(), 503, '无法打开桌面端，请确认已安装 Codex。');

        return response()->json(['ok' => true]);
    }
}
