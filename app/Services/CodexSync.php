<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CodexSync
{
    public function run(): int
    {
        $lock = Cache::lock('codex-sync-running', 300);
        if (! $lock->get()) {
            throw new RuntimeException('已有同步在进行。');
        }
        try {
            $cursor = null;
            $seen = [];
            $tasks = [];
            $start = microtime(true);
            do {
                $args = ['codex', 'cloud', 'list', '--json', '--limit', '20'];
                if ($cursor !== null) {
                    array_push($args, '--cursor', $cursor);
                }
                $result = Process::timeout(15)->run($args);
                if ($result->failed()) {
                    throw new RuntimeException('无法读取 Codex Cloud。请检查 CLI 登录状态及到 chatgpt.com 的网络连接。');
                }
                $page = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
                Validator::make($page, ['tasks' => 'present|array', 'tasks.*.id' => 'required|string', 'tasks.*.title' => 'required|string', 'tasks.*.status' => 'required|string', 'tasks.*.updated_at' => 'required|date', 'cursor' => 'nullable|string'])->validate();
                foreach ($page['tasks'] as $task) {
                    $tasks[$task['id']] = $task;
                }
                $cursor = $page['cursor'] ?? null;
                if ($cursor && (isset($seen[$cursor]) || microtime(true) - $start > 200)) {
                    throw new RuntimeException('分页读取未完成，请重试。');
                }
                $seen[$cursor ?? ''] = true;
            } while ($cursor);
            DB::transaction(function () use ($tasks) {
                foreach ($tasks as $task) {
                    $this->import($task);
                }
            });
            Cache::forever('codex-last-sync', now()->toIso8601String());
            Cache::forget('codex-error');

            return count($tasks);
        } catch (Throwable $error) {
            Cache::forever('codex-error', '上次同步失败，请检查 Codex 登录和网络连接。');
            throw $error;
        } finally {
            $lock->release();
        }
    }

    private function import(array $record): void
    {
        $env = $record['environment_id'] ?? 'unknown';
        $project = DB::table('projects')->where('codex_env', $env)->first();
        $now = now();
        $projectId = $project?->id ?? DB::table('projects')->insertGetId(['name' => Str::limit($record['environment_label'] ?? $env, 120, ''), 'codex_env' => $env, 'created_at' => $now, 'updated_at' => $now]);
        $prior = DB::table('tasks')->where('codex_id', $record['id'])->first();
        $changed = Carbon::parse($record['updated_at'])->utc()->toIso8601String();
        if ($prior && $prior->codex_updated >= $changed) {
            return;
        }
        $status = strtolower($record['status']);
        $state = match ($status) {
            'ready','applied','error','failed' => 'review',default => 'doing'
        };
        $title = Str::limit($record['title'], 200, '');
        $values = ['project_id' => $projectId, 'title' => $title, 'codex_status' => $status, 'codex_updated' => $changed, 'updated_at' => $now];
        if ($prior) {
            if ($prior->codex_status !== $status) {
                $values['status'] = $state;
                $values['completed_at'] = null;
            }
            DB::table('tasks')->where('id', $prior->id)->update([...$values, 'revision' => $prior->revision + 1]);
            $id = $prior->id;
        } else {
            $id = DB::table('tasks')->insertGetId([...$values, 'status' => $state, 'codex_id' => $record['id'], 'created_at' => $now]);
        }
        DB::table('events')->insert(['project_id' => $projectId, 'task_id' => $id, 'label' => Str::limit($title.' · Codex '.$status, 240, ''), 'source' => 'codex', 'created_at' => Carbon::parse($changed)->setTimezone(config('app.timezone')), 'updated_at' => $now]);
    }
}
