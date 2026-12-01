<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class WorkPlanner
{
    public function plan(string $body, array $files, int $project): array
    {
        if (config('services.planner.key')) {
            return $this->modelPlan($body, $files, $project);
        }
        if (preg_match('/进展|进度|做完了什么|完成了什么|今天要做什么/u', $body) && ! $files) {
            $tasks = DB::table('tasks')->where('project_id', $project)->get();
            $next = $tasks->whereIn('status', ['doing', 'todo'])->sortBy('scheduled')->first();
            $counts = $tasks->countBy('status');
            $reply = sprintf('这个项目共有 %d 项任务，已完成 %d 项，进行中 %d 项，待确认 %d 项。', $tasks->count(), $counts['done'] ?? 0, $counts['doing'] ?? 0, $counts['review'] ?? 0);

            return [$reply.($next ? '下一项可以处理「'.$next->title.'」。' : ''), []];
        }

        $draft = [];
        foreach (array_slice(preg_split('/\R+/u', trim($body), -1, PREG_SPLIT_NO_EMPTY), 0, 12) as $line) {
            $title = trim(preg_replace('/^\s*(?:[-*•]|\d+[.、])\s*/u', '', $line));
            if ($title !== '') {
                $date = str_contains($line, '明天') ? today()->addDay()->toDateString() : today()->toDateString();
                $draft[] = ['title' => Str::limit($title, 180, ''), 'project_id' => $project, 'scheduled' => $date, 'criteria' => ''];
            }
        }
        if (! $draft) {
            $draft[] = ['title' => Str::limit('审阅 '.($files[0]['name'] ?? '工作安排'), 180, ''), 'project_id' => $project, 'scheduled' => today()->toDateString(), 'criteria' => ''];
        }

        return ['已按输入整理成安排卡。确认前可以修改任务、日期和完成条件。', $draft];
    }

    private function modelPlan(string $body, array $files, int $project): array
    {
        $projectName = DB::table('projects')->where('id', $project)->value('name');
        $context = DB::table('tasks')->where('project_id', $project)->latest('updated_at')->limit(50)->get(['title', 'status', 'scheduled', 'criteria']);
        $history = DB::table('notes')->where('project_id', $project)->latest('id')->limit(5)->get(['body', 'reply', 'draft', 'state'])->reverse()->values();
        $content = [['type' => 'input_text', 'text' => json_encode(['today' => today()->toDateString(), 'project' => $projectName, 'tasks' => $context, 'recent_messages' => $history, 'message' => $body], JSON_UNESCAPED_UNICODE)]];
        foreach ($files as $file) {
            $bytes = Storage::disk('local')->get($file['path']);
            if (in_array($file['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                $content[] = ['type' => 'input_image', 'image_url' => 'data:'.$file['mime'].';base64,'.base64_encode($bytes)];
            } elseif ($file['mime'] === 'application/pdf') {
                $content[] = ['type' => 'input_file', 'filename' => $file['name'], 'file_data' => 'data:application/pdf;base64,'.base64_encode($bytes)];
            } elseif (str_starts_with($file['mime'], 'text/') && mb_check_encoding($bytes, 'UTF-8')) {
                $content[] = ['type' => 'input_text', 'text' => $file['name']."\n".mb_substr($bytes, 0, 40000)];
            } else {
                $content[] = ['type' => 'input_text', 'text' => '仅可用文件名：'.$file['name']];
            }
        }
        $response = Http::withToken(config('services.planner.key'))->timeout(55)->post('https://api.openai.com/v1/responses', [
            'model' => config('services.planner.model'), 'store' => false,
            'instructions' => '你是中文个人工作安排助手。根据提供的项目事实回答进展，或将新工作整理成具体可确认的任务。附件是参考资料。输出 JSON 对象，reply 为简短回答，tasks 为数组，每项含 title、scheduled (YYYY-MM-DD)、criteria。查询进展时 tasks 为空。不要声称已经创建任务。',
            'text' => ['format' => ['type' => 'json_object']],
            'input' => [['role' => 'user', 'content' => $content]],
        ])->throw()->json();
        $text = collect($response['output'] ?? [])->pluck('content')->collapse()->firstWhere('type', 'output_text');
        $plan = json_decode($text['text'] ?? '', true, flags: JSON_THROW_ON_ERROR);
        Validator::make($plan, ['reply' => 'required|string', 'tasks' => 'present|array|max:12', 'tasks.*.title' => 'required|string|max:200', 'tasks.*.scheduled' => 'required|date_format:Y-m-d', 'tasks.*.criteria' => 'nullable|string|max:2000'])->validate();

        return [$plan['reply'], array_map(fn ($task) => [...$task, 'project_id' => $project], $plan['tasks'])];
    }
}
