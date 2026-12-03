<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class RunCodexTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3660;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId) {}

    public function handle(): void
    {
        $rows = DB::table('codex_dispatches')->where('id', $this->runId);
        if (! (clone $rows)->where('state', 'queued')->update(['state' => 'running', 'updated_at' => now()])) {
            return;
        }
        $run = $rows->first();
        $workspace = realpath($run->workspace);
        if (! $workspace || $workspace !== $run->workspace || ! is_dir($workspace)) {
            $this->finish('failed', '所选执行目录已移动或不可用。');

            return;
        }
        $file = tempnam(storage_path('framework'), 'codex-result-');
        if ($file === false) {
            throw new RuntimeException('无法创建 Codex 结果文件。');
        }
        try {
            $model = config('services.codex.model');
            $continuing = $run->resume_run_id !== null;
            if ($continuing && ! Str::isUuid($run->thread_id ?? '')) {
                $this->finish('failed', '原会话不可用，请新开会话。');

                return;
            }
            $args = [config('services.codex.binary'), 'exec', '--sandbox', 'workspace-write', '--cd', $workspace];
            if ($continuing) {
                $args[] = 'resume';
            }
            $process = new Process([...$args, ...($model ? ['--model', $model] : []), '--skip-git-repo-check', '--json',
                '--output-last-message', $file, ...($continuing ? [$run->thread_id] : []), '-'], $workspace);
            $process->setInput($run->prompt);
            $process->setTimeout(3600);
            $process->start();
            $buffer = '';
            $thread = null;
            $failure = null;
            $evidence = ['files' => [], 'checks' => []];
            foreach ($process as $stream => $chunk) {
                if ($stream !== Process::OUT) {
                    continue;
                }
                $buffer .= $chunk;
                while (($end = strpos($buffer, "\n")) !== false) {
                    $event = json_decode(substr($buffer, 0, $end), true);
                    $buffer = substr($buffer, $end + 1);
                    if (! $thread && ($event['type'] ?? '') === 'thread.started' && Str::isUuid($event['thread_id'] ?? '')) {
                        $thread = $event['thread_id'];
                        if ($continuing && $thread !== $run->thread_id) {
                            $process->stop(1);
                            $this->finish('failed', 'Codex 未能接续指定的会话，请检查原会话后重试。');

                            return;
                        }
                        $rows->update(['thread_id' => $thread]);
                    }
                    if (($event['type'] ?? '') === 'turn.failed') {
                        $message = $event['error']['message'] ?? '';
                        $detail = is_string($message) ? json_decode($message, true) : null;
                        $code = $detail['error']['code'] ?? $event['error']['code'] ?? null;
                        $failure = match (true) {
                            $code === 'model_not_found' || str_contains((string) $message, 'model_not_found') || str_contains((string) $message, 'not supported when using Codex') => '本次 CLI 无法使用所选模型。请核对 CLI 版本与该版本可用的模型。',
                            $code === 'invalid_api_key' || str_contains((string) $message, '401 Unauthorized') => 'Codex 登录凭据无效，请在本机重新登录。',
                            str_contains((string) $message, '429') => 'Codex 服务目前限流，请稍后重试。',
                            default => null,
                        };
                    }
                    if (($event['type'] ?? '') === 'item.completed') {
                        $this->recordEvidence($event['item'] ?? [], $evidence);
                    }
                }
                if (strlen($buffer) > 1000000) {
                    $buffer = '';
                }
            }
            $rows->update(['evidence' => json_encode($evidence, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)]);
            $result = trim(file_get_contents($file, length: 128000) ?: '');
            if (! $process->isSuccessful()) {
                $this->finish('failed', 'Codex 退出码 '.($process->getExitCode() ?? '?').'。'.($failure ?? '可打开本次 Codex 会话查看具体错误。'));
            } else {
                $this->finish('review', $result === '' ? 'Codex 已结束，请复核执行目录中的结果。' : mb_scrub($result));
            }
        } finally {
            unlink($file);
        }
    }

    private function recordEvidence(array $item, array &$evidence): void
    {
        if (($item['type'] ?? '') === 'file_change') {
            foreach ($item['changes'] ?? [] as $change) {
                if (count($evidence['files']) < 60 && is_string($change['path'] ?? null)) {
                    $evidence['files'][] = ['path' => Str::limit($change['path'], 400), 'kind' => $change['kind'] ?? 'update'];
                }
            }
        }
        if (($item['type'] ?? '') !== 'command_execution' || ! is_int($item['exit_code'] ?? null) || count($evidence['checks']) >= 30) {
            return;
        }
        // Commands can contain private arguments. Only retain their exit status.
        $evidence['checks'][] = ['exit_code' => $item['exit_code']];
    }

    public function failed(?Throwable $error): void
    {
        $this->finish('failed', 'Codex 执行中断、超时或无法启动。请核对本次运行后再决定是否重新派发。');
    }

    private function finish(string $state, string $result): void
    {
        DB::transaction(function () use ($state, $result) {
            $row = DB::table('codex_dispatches')->where('id', $this->runId)->lockForUpdate()->first();
            if (! $row || ! in_array($row->state, ['running', 'queued'], true)) {
                return;
            }
            DB::table('codex_dispatches')->where('id', $row->id)->update(['state' => $state, 'result' => $result, 'updated_at' => now()]);
            $task = DB::table('tasks')->find($row->task_id);
            DB::table('tasks')->where('id', $task->id)->where('revision', $row->revision)
                ->update(['status' => $state === 'failed' ? 'blocked' : 'review', 'revision' => $row->revision + 1, 'updated_at' => now()]);
            $label = $state === 'review' ? 'Codex 结果待确认' : 'Codex 派发失败';
            DB::table('events')->insert(['task_id' => $task->id, 'project_id' => $task->project_id, 'label' => Str::limit($label.' · '.$task->title, 240), 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
    }
}
