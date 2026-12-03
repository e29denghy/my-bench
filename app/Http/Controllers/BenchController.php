<?php

namespace App\Http\Controllers;

use App\Services\CodexSync;
use App\Services\WorkPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BenchController extends Controller
{
    public function index(Request $request): JsonResponse|Response
    {
        $version = null;
        if ($request->expectsJson()) {
            // Skip serializing project history on unchanged background polls.
            $stamp = [
                today()->toDateString(), DB::table('projects')->max('id'),
                DB::table('tasks')->selectRaw('count(*) as n, max(id) as last_id, sum(revision) as revisions, max(updated_at) as last_change')->first(),
                DB::table('notes')->max('id'), DB::table('events')->max('id'),
                Cache::many(['knowledge-last-sync', 'knowledge-error', 'codex-last-sync', 'codex-error']),
                (bool) config('services.planner.key'), DB::table('notification_settings')->where('id', 1)->value('enabled'),
            ];
            $version = hash('sha256', json_encode($stamp, JSON_THROW_ON_ERROR));
            if (in_array('"'.$version.'"', $request->getETags(), true)) {
                return response()->json(null, 304)->setEtag($version);
            }
        }
        $notes = DB::table('notes')->orderBy('id')->get()->map(function ($note) {
            $files = json_decode($note->files, true);
            $note->files = array_map(fn ($file, $index) => ['name' => $file['name'], 'url' => "/messages/{$note->id}/files/{$index}"], $files, array_keys($files));
            $note->draft = json_decode($note->draft ?? '[]', true);

            return $note;
        });
        $data = ['today' => today()->toDateString(), 'projects' => DB::table('projects')->orderBy('id')->get(),
            'tasks' => DB::table('tasks')->orderBy('id')->get(), 'events' => DB::table('events')->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get(),
            'notes' => $notes, 'syncAt' => Cache::get('codex-last-sync'), 'syncError' => Cache::get('codex-error'), 'hasModel' => (bool) config('services.planner.key')];

        $data['notificationsEnabled'] = (bool) DB::table('notification_settings')->where('id', 1)->value('enabled');
        $data['knowledgeSyncAt'] = Cache::get('knowledge-last-sync');
        $data['knowledgeError'] = Cache::get('knowledge-error');
        $data['knowledge'] = DB::table('knowledge_projects')->get()->map(function ($project) {
            $items = json_decode($project->followups, true, flags: JSON_THROW_ON_ERROR);

            return ['project_id' => $project->project_id, 'summary' => $project->summary, 'available' => (bool) $project->available,
                'count' => count($items), 'next' => $items[0] ?? null];
        });

        return $request->expectsJson() ? response()->json($data)->setEtag($version) : Inertia::render('Bench', ['bench' => $data]);
    }

    public function project(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100']);
        $id = DB::table('projects')->insertGetId([...$data, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['id' => $id], 201);
    }

    public function message(Request $request, WorkPlanner $planner): JsonResponse
    {
        $data = $request->validate(['body' => 'required_without:files|nullable|string|max:16000', 'project_id' => 'required|exists:projects,id', 'files' => 'nullable|array|max:5', 'files.*' => 'required|file|max:8192']);
        $files = [];
        try {
            foreach ($request->file('files', []) as $file) {
                $path = $file->store('bench-files', 'local');
                if (! $path) {
                    throw new \RuntimeException('保存附件失败');
                }
                $files[] = ['name' => mb_substr(basename($file->getClientOriginalName()), 0, 230), 'path' => $path, 'mime' => $file->getMimeType()];
            }
            [$reply,$draft] = $planner->plan($data['body'] ?? '', $files, (int) $data['project_id']);
            $id = DB::table('notes')->insertGetId(['project_id' => $data['project_id'], 'body' => $data['body'] ?? '', 'reply' => $reply, 'draft' => json_encode($draft), 'files' => json_encode($files), 'state' => $draft ? 'draft' : 'answered', 'created_at' => now(), 'updated_at' => now()]);
        } catch (Throwable $error) {
            foreach ($files as $file) {
                Storage::disk('local')->delete($file['path']);
            }
            report($error);

            return response()->json(['message' => '本次安排未保存，请检查附件和服务连接后重试。'], 503);
        }

        return response()->json(['id' => $id], 201);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['tasks' => 'required|array|min:1|max:12', 'tasks.*.title' => 'required|string|max:200', 'tasks.*.project_id' => 'required|exists:projects,id', 'tasks.*.scheduled' => 'nullable|date_format:Y-m-d', 'tasks.*.criteria' => 'nullable|string|max:2000']);
        DB::transaction(function () use ($data, $id) {
            $note = DB::table('notes')->where('id', $id)->lockForUpdate()->first();
            abort_unless($note, 404);
            if ($note->state === 'confirmed') {
                return;
            }
            abort_unless($note->state === 'draft', 409);
            foreach ($data['tasks'] as $task) {
                $values = collect($task)->only(['title', 'criteria', 'project_id', 'scheduled'])->all();
                $taskId = DB::table('tasks')->insertGetId([...$values, 'note_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                $this->event($task['project_id'], $taskId, '安排了「'.$task['title'].'」');
            }
            DB::table('notes')->where('id', $id)->update(['state' => 'confirmed', 'draft' => json_encode($data['tasks']), 'updated_at' => now()]);
        }, 3);

        return response()->json(['ok' => true]);
    }

    public function download(int $id, int $index): StreamedResponse
    {
        $files = json_decode(DB::table('notes')->where('id', $id)->value('files') ?? '[]', true);
        abort_unless(isset($files[$index]), 404);

        return Storage::disk('local')->download($files[$index]['path'], $files[$index]['name'], ['X-Content-Type-Options' => 'nosniff']);
    }

    public function change(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['revision' => 'required|integer|min:0', 'status' => 'required_without:scheduled|in:todo,doing,review,done', 'scheduled' => 'sometimes|required|date_format:Y-m-d']);
        DB::transaction(function () use ($id, $data) {
            $current = DB::table('tasks')->find($id);
            abort_unless($current, 404);
            $values = collect($data)->except('revision')->all();
            if (isset($values['status']) && $values['status'] !== $current->status) {
                $values['completed_at'] = $values['status'] === 'done' ? now() : null;
            }
            $rev = $current->revision + 1;
            $updated = DB::table('tasks')->where('id', $id)->where('revision', $data['revision'])->update([...$values, 'revision' => $rev, 'updated_at' => now()]);
            abort_unless($updated, 409, '任务已更新，请刷新后重试。');
            $labels = ['todo' => '待办', 'doing' => '进行中', 'blocked' => '执行受阻', 'review' => '待我确认', 'done' => '已完成'];
            $label = isset($values['status']) ? $labels[$values['status']] : '改期至 '.$values['scheduled'];
            $this->event($current->project_id, $id, $current->title.' · '.$label, json_encode(['status' => $current->status, 'scheduled' => $current->scheduled, 'completed_at' => $current->completed_at]), $rev);
        }, 3);

        return response()->json(['ok' => true]);
    }

    public function undo(Request $request, int $id): JsonResponse
    {
        $revision = $request->validate(['revision' => 'required|integer|min:1'])['revision'];
        DB::transaction(function () use ($id, $revision) {
            $event = DB::table('events')->where('task_id', $id)->where('revision', $revision)->whereNotNull('previous')->first();
            abort_unless($event, 409, '这项变更无法撤销。');
            $ok = DB::table('tasks')->where('id', $id)->where('revision', $revision)->update([...json_decode($event->previous, true), 'revision' => $revision + 1, 'updated_at' => now()]);
            abort_unless($ok, 409, '任务已有后续变更。');
            $this->event($event->project_id, $id, '撤销了「'.$event->label.'」');
        }, 3);

        return response()->json(['ok' => true]);
    }

    public function sync(CodexSync $sync): JsonResponse
    {
        try {
            return response()->json(['count' => $sync->run()]);
        } catch (Throwable $error) {
            report($error);

            return response()->json(['message' => '同步未完成。请检查 Codex CLI 登录和网络连接。'], 503);
        }
    }

    private function event(int $project, int $task, string $label, ?string $previous = null, ?int $revision = null): void
    {
        DB::table('events')->insert(['task_id' => $task, 'project_id' => $project, 'label' => mb_substr($label, 0, 250), 'previous' => $previous, 'revision' => $revision, 'created_at' => now(), 'updated_at' => now()]);
    }
}
