<?php

use App\Services\AttentionList;
use App\Services\CodexSync;
use App\Services\KnowledgeSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schedule;

Artisan::command('bench:sync', function (CodexSync $sync) {
    $this->info('已读取 '.$sync->run().' 项 Codex 工作。');
});
Artisan::command('bench:sync-local', function (KnowledgeSync $sync) {
    $result = $sync->run();
    $this->info("读取 {$result['projects']} 个本地项目，更新 {$result['changed']} 个项目。");
})->purpose('按项目归纳本地 Markdown 知识库');
Schedule::command('bench:sync-local')->hourly()->withoutOverlapping();

Artisan::command('bench:notify {--preview}', function (AttentionList $list) {
    if ($this->option('preview')) {
        $this->line(json_encode($list->pending(), JSON_UNESCAPED_UNICODE));

        return 0;
    }

    return Cache::lock('bench-notification-delivery', 55)->get(function () use ($list) {
        $batch = $list->pending();
        if (! $batch) {
            return 0;
        }
        $binary = config('services.reminders.binary');
        $result = Process::timeout(15)->run([$binary, '--notify', $batch['identifier'], $batch['body'], $batch['target']]);
        if (! $result->successful()) {
            return $result->exitCode() === 77 ? 0 : 1;
        }
        DB::table('notification_receipts')->insertOrIgnore(array_map(fn ($key) => ['event_key' => $key, 'sent_at' => now()], $batch['keys']));

        return 0;
    }) ?: 0;
})->purpose('检查已约定的提醒并投递到本机通知中心');

Artisan::command('bench:prepare', function () {
    if (! app()->environment('local') || config('database.default') !== 'sqlite') {
        $this->error('此命令用于本地 SQLite 开发环境。');

        return 1;
    }
    if (! config('app.key') && $this->call('key:generate') !== 0) {
        return 1;
    }
    $database = config('database.connections.sqlite.database');
    if (! is_file($database) && ! touch($database)) {
        return 1;
    }

    return $this->call('migrate', ['--seed' => true, '--no-interaction' => true]);
})->purpose('准备本地工作台的应用密钥、数据表及初始项目');
