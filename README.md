# my-bench

基于 Laravel、Inertia、Vue 3 和 SQLite 的单用户个人工作台。首页汇总到期和进行中的任务、等待确认的结果及今天完成的工作。用安排助手粘贴文字、截图或上传文件，在安排卡中确认任务、项目、计划日期和完成条件。任务详情可以改期、切换状态、查看原始附件，操作后可撤销。

## 本地启动

需要 PHP 8.4、Composer 2、Node.js 22.13+ 和 SQLite 扩展。在项目目录运行：

```sh
composer run setup
php artisan serve --host=127.0.0.1 --port=3000
```

开发期间可以单独运行 `npm run dev`。PHP 测试使用临时内存数据库，运行 `php artisan test`。工作台采用 `Asia/Shanghai` 时区，可以用 `APP_TIMEZONE` 调整。首版面向个人本机使用，开发服务绑定回环地址。

## 安排助手

本地整理模式可按行创建可编辑的安排卡、识别“明天”及查询当前项目进度。附件保存在 Laravel 私有磁盘中，可通过任务的来源查看。单条消息最多 5 个文件，每个 8 MiB。PHP 配置应设置 `upload_max_filesize=8M`、`post_max_size=44M` 或更高。

如需模型规划，可在本地环境中配置 `OPENAI_API_KEY` 和可选的 `OPENAI_MODEL`。启用时当前项目的近期对话、任务和本次消息会发送给 OpenAI Responses API。支持读取 PNG、JPEG、WEBP、GIF、PDF 和 UTF-8 文本，其余附件提供文件名。模型生成的任务都需要确认。

## Codex 项目同步

在运行工作台的机器上安装并登录支持 Cloud 的 Codex CLI。先运行 `codex cloud list --json --limit 1` 检查当前账号的可见范围。在页面点击“同步项目进展”或运行 `php artisan bench:sync`。需要定时刷新时，单独运行 `php artisan schedule:work`，每五分钟同步一次。已打开页面每 20 秒刷新工作台数据。

同步分页读取当前账号可见的 Cloud 任务，以环境 ID 分组，按任务 ID 去重。就绪和失败的运行都需要人确认，任务详情保留源状态。只有所有分页成功才提交导入。工作记录保留来源和时间。此版本的数据来源是 Codex Cloud 任务清单。
