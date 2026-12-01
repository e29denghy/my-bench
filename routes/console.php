<?php

use App\Services\CodexSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('bench:sync', function (CodexSync $sync) {
    $this->info('已读取 '.$sync->run().' 项 Codex 工作。');
});
Schedule::command('bench:sync')->everyFiveMinutes()->withoutOverlapping();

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
