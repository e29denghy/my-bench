# my-bench

基于 Laravel、Inertia、Vue 3 和 SQLite 的单用户个人工作台。今日工作台汇总到期和进行中的任务、等待确认的结果及今天完成的工作，点击数字即可查看对应任务。任务清单支持按名称搜索，可以单独查看未来排期、未排期的未完成任务，以及所有已完成任务。用安排助手粘贴文字、截图或上传文件，在安排卡中确认任务、项目、计划日期和完成条件。任务详情可以改期、切换状态、查看原始附件，操作后可撤销。

## 本地启动

需要 PHP 8.4、Composer 2、Node.js 22.13+ 和 SQLite 扩展。在项目目录运行：

```sh
composer run setup
php artisan serve --host=127.0.0.1 --port=3000
```

开发期间可以单独运行 `npm run dev`。PHP 测试使用临时内存数据库，运行 `php artisan test`。工作台采用 `Asia/Shanghai` 时区，可以用 `APP_TIMEZONE` 调整。首版面向个人本机使用，开发服务绑定回环地址。

## macOS 桌面应用

本机从「应用程序」或桌面的「我的工作台」打开。应用使用系统 WebKit、现有项目目录和 SQLite，支持附件选择、下载、复制粘贴和 ⌘R 刷新。关闭窗口后，登录服务继续运行。Web 服务的 LaunchAgent 为 `com.my-bench.web`，本地同步使用独立的 `com.my-bench.knowledge-sync`。

在项目目录修改 Vue 页面后，执行 `npm run build` 并刷新窗口即可看到更新。重建桌面外壳时，用 `resources/macos/build.sh <已存在的空暂存目录>` 生成应用包和 Web 服务 plist。应用包安装在 `~/Applications`，服务配置安装在 `~/Library/LaunchAgents`。配置中的工作目录指向本仓库，搬移项目后需要重新生成并加载配置。

## 安排助手

本地整理模式可按行创建可编辑的安排卡、识别“明天”及查询当前项目进度。附件保存在 Laravel 私有磁盘中，可通过任务的来源查看。单条消息最多 5 个文件，每个 8 MiB。PHP 配置应设置 `upload_max_filesize=8M`、`post_max_size=44M` 或更高。

如需模型规划，可在本地环境中配置 `OPENAI_API_KEY` 和可选的 `OPENAI_MODEL`。启用时当前项目的近期对话、任务和本次消息会发送给 OpenAI Responses API。支持读取 PNG、JPEG、WEBP、GIF、PDF 和 UTF-8 文本，其余附件提供文件名。模型生成的任务都需要确认。

## 本地项目同步与简报

侧栏「项目简报」支持日、周、月切换、选择日期和翻期。周从周一开始，日期采用工作台时区。进展较多的项目优先显示记录最多的三个工作类别和代表事项，展开可查看本期记录、来源文件及行号。「当前跟进」每页显示 10 项，可搜索、筛选项目与状态，点击表头切换排序。来源日期旁注明依据；跟进日期可直接设置或清空，保存在本机数据库。进入项目后可从跟进项直接预览安排，确认后写入个人任务；再次安排会打开已关联任务。

默认读取 `~/knowledge` 下的 `work-project` 和 `my-project`。支持项目目录及其 `Projects/<项目>` 下的 `TODO.md`、`当前状态.md` 和 `*-当前状态.md`。可用 `BENCH_KNOWLEDGE_ROOT` 指定知识库根目录。日期来自标题、条目开头或状态页的核对日期及更新时间。带日期的历史章节按主题归档，当前清单按优先级展示。工作台操作记录也按发生日期进入简报。

手动同步使用页面的「立即同步本地项目」或 `php artisan bench:sync-local`。本机通过用户 LaunchAgent `com.my-bench.knowledge-sync` 在登录时执行，此后每 3600 秒运行一次；合盖休眠期间暂停，唤醒后由系统调度。其他环境可单独运行 `php artisan schedule:work`，Laravel 已登记每小时同步。两种定时方式选用一种。页面打开时每 20 秒刷新。

## 需要我处理与 Mac 提醒

打开「需要我处理」看约定跟进、执行异常、待验收和少量高优先级候选。清单支持搜索、筛选、排序和分页，点「稍后」可指定再次提醒的时间。「当前跟进 → 提醒」可选择日期、具体时间和等待回复。来源改动有明确的 Markdown 块 ID 时仍能关联原事项，优先级变更也会尝试唯一匹配。

在 Mac 应用的「需要我处理 → 桌面提醒设置」启用并允许系统通知。默认工作日 09:00 汇总，21:00 至次日 08:00 静音，时间可调。独立的 `com.my-bench.reminders` 登录服务每分钟仅检查工作台数据库，通知只显示数量，点开回到工作台。仅有未定期候选时保持静默。应用关闭后仍可投递，Mac 休眠或退出登录后在恢复时检查仍有效的提醒。

## 派发已安排的任务

「任务清单」中的任务以独立页面打开，可查看完成条件、安排来源以及修改状态和日期。侧栏的「Codex 派发」提供最近派发和可派发任务两个列表。选定任务后可填写补充说明，预览并确认派发。已有会话可以点「继续派发」补充下一步要求，沿用原来的会话和目录；点「新开会话」可重新选择目录并使用任务的完整指令。

工作台优先使用项目知识库登记的本地目录，可点「更改」指定本次执行目录。默认范围为 `~/Projects`、`~/Code`、`~/Documents` 的子目录。后台使用本机已登录的 Codex CLI，以 `workspace-write` 权限执行。在 Mac 上优先选用 ChatGPT 桌面端附带的 CLI，否则使用系统路径中的 `codex`。可在本地环境通过 `BENCH_CODEX_ROOTS`、`BENCH_CODEX_BIN`、`BENCH_CODEX_MODEL` 分别覆盖目录范围、执行程序和模型。变更配置后执行 `php artisan queue:restart`。

确认后在派发页查看执行状态。历史列表只读取派发元数据；指令、回复及工具输出可通过「在 Codex 桌面端打开」查看。桌面安装由 `com.my-bench.codex-worker` 登录服务执行。手动开发环境可运行 `php artisan queue:work codex --queue=codex --tries=1 --timeout=3660`。

## Codex Cloud

在安装并登录 Codex CLI 的机器上，可在侧栏展开「Codex Cloud」手动同步，或执行 `php artisan bench:sync`。云端任务按环境分组、按任务 ID 去重。
