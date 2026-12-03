<?php

namespace App\Http\Controllers;

use App\Services\FollowupItems;
use App\Services\KnowledgeSync;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class KnowledgeController extends Controller
{
    public function sync(KnowledgeSync $sync): JsonResponse
    {
        try {
            return response()->json($sync->run());
        } catch (Throwable $error) {
            report($error);

            return response()->json(['message' => '同步未完成，请检查本地知识库路径或稍后重试。'], 503);
        }
    }

    public function digest(Request $request): JsonResponse
    {
        $data = $request->validate(['period' => 'required|in:day,week,month', 'date' => 'required|date_format:Y-m-d']);
        $anchor = CarbonImmutable::parse($data['date'], config('app.timezone'));
        [$start, $next] = match ($data['period']) {
            'month' => [$anchor->startOfMonth(), $anchor->startOfMonth()->addMonth()],
            'week' => [$anchor->startOfWeek(1), $anchor->startOfWeek(1)->addWeek()],
            'day' => [$anchor, $anchor->addDay()],
        };
        $previous = match ($data['period']) {
            'month' => $start->subMonth(), 'week' => $start->subWeek(), 'day' => $start->subDay(),
        };
        $topics = DB::table('knowledge_topics as t')->join('knowledge_projects as k', 't.knowledge_project_id', '=', 'k.id')->where('k.available', true);
        $latest = (clone $topics)->max('day');
        $entries = $topics->where('day', '>=', $start->toDateString())->where('day', '<', $next->toDateString())
            ->orderByDesc('day')->orderBy('t.id')->get(['k.project_id', 't.day', 't.topic', 't.detail', 'k.source', 't.file', 't.line']);
        $events = DB::table('events')->where('created_at', '>=', $start)->where('created_at', '<', $next)->orderByDesc('created_at')->get();
        foreach ($events as $event) {
            $entries->push((object) ['project_id' => $event->project_id, 'day' => substr($event->created_at, 0, 10), 'topic' => $event->label, 'detail' => '', 'source' => '工作台记录']);
        }
        $groups = $entries->sortByDesc('day')->groupBy('project_id')->map(function ($items, $id) {
            $themes = $items->groupBy(fn ($item): string => $this->theme($item->topic, $item->detail))
                ->map(fn ($records, $name): array => [
                    'name' => $name, 'count' => $records->count(),
                    'example' => $records->first()->topic === '项目状态' ? $records->first()->detail : $records->first()->topic,
                ])->sortByDesc('count')->values();

            return ['project_id' => $id, 'count' => $items->count(), 'themes' => $themes, 'topics' => $items->values()];
        })->values();

        $following = match ($data['period']) {
            'month' => $next->addMonth(), 'week' => $next->addWeek(), 'day' => $next->addDay(),
        };
        $work = collect();
        $tasks = DB::table('tasks')->get(['id', 'project_id', 'title', 'scheduled', 'status', 'completed_at', 'updated_at']);
        foreach ($tasks as $task) {
            $done = substr($task->completed_at ?? '', 0, 10);
            $date = $task->scheduled;
            $add = function (string $reason, string $when) use ($work, $task) {
                $work->push(['id' => $task->id.'-'.$reason, 'task_id' => $task->id, 'project_id' => $task->project_id,
                    'title' => $task->title, 'date' => $when, 'reason' => $reason]);
            };
            if ($done >= $start->toDateString() && $done < $next->toDateString()) {
                $add('本期完成', $done);
            }
            if ($task->status !== 'done' && $date >= $start->toDateString() && $date < $next->toDateString()) {
                $add('本期计划', $date);
            }
            if ($task->status !== 'done' && $date >= $next->toDateString() && $date < $following->toDateString()) {
                $add('下期安排', $date);
            }
            if (today()->betweenIncluded($start, $next->subDay()) && $task->status === 'blocked') {
                $since = DB::table('codex_dispatches')->where('task_id', $task->id)->where('state', 'failed')->latest('id')->value('updated_at');
                $date = substr($since ?? $task->updated_at, 0, 10);
                $add($date < $previous->toDateString() ? '跨两期仍受阻' : '当前受阻', $date);
            }
        }

        return response()->json(['work' => $work, 'start' => $start->toDateString(), 'end' => $next->subDay()->toDateString(),
            'previous' => $previous->toDateString(), 'next' => $next->toDateString(), 'latest' => $latest, 'groups' => $groups]);
    }

    private function theme(string $topic, string $detail): string
    {
        $text = $topic === '项目状态' ? $detail : $topic;

        return match (true) {
            (bool) preg_match('/租户|机构|客户|试用|订阅|订单|开票|合同|授权/u', $text) => '客户与交付',
            (bool) preg_match('/课程|绘本|课次|书目|课件|教学|保育|教研|题库|音频|教材|视频/u', $text) => '课程与内容',
            (bool) preg_match('/发布|上线|部署|上架|运维|备份|服务器|回滚/u', $text) => '发布与运维',
            (bool) preg_match('/核验|验收|校验|回归|测试|修复|故障|异常|安全/u', $text) => '质量与修复',
            (bool) preg_match('/接口|开发|联调|接入|前端|后端|功能|API|代码|工作流|模型/ui', $text) => '产品与开发',
            default => '其他进展',
        };
    }

    public function followups(FollowupItems $items): JsonResponse
    {
        return response()->json($items->all());
    }

    public function date(Request $request, int $id, string $key, FollowupItems $items): JsonResponse
    {
        $data = $request->validate(['followup_date' => 'present|nullable|date_format:Y-m-d',
            'remind_time' => 'nullable|date_format:H:i', 'waiting' => 'sometimes|boolean', 'handled' => 'sometimes|boolean']);
        if (! $data['followup_date']) {
            $data['remind_time'] = null;
            $data['waiting'] = false;
        }
        $items->save($id, $key, $data);

        return response()->json($data);
    }

    public function unmatched(FollowupItems $items): JsonResponse
    {
        $keys = $items->all()->mapWithKeys(fn ($item) => [$item['project_id'].':'.$item['item_key'] => true]);
        $rows = DB::table('followup_dates as f')->join('knowledge_projects as k', 'k.project_id', '=', 'f.project_id')
            ->where('k.available', true)->whereNotNull('source_title')->where(function ($q) {
                $q->whereNotNull('f.followup_date')->orWhereNotNull('f.task_id')->orWhere('f.handled', true);
            })->get(['f.project_id', 'f.item_key', 'f.source_title', 'f.followup_date'])
            ->reject(fn ($row) => $keys->has($row->project_id.':'.$row->item_key))->values();

        return response()->json($rows);
    }

    public function relink(Request $request, int $id, string $key, FollowupItems $items): JsonResponse
    {
        $old = $request->validate(['previous' => 'required|regex:/^[0-9a-f]{64}$/'])['previous'];
        DB::transaction(function () use ($items, $id, $key, $old) {
            $project = DB::table('knowledge_projects')->where('project_id', $id)->where('available', true)->lockForUpdate()->first();
            abort_unless($project, 404);
            $items->find($id, $key);
            $records = json_decode($project->followups, true);
            abort_if(collect($records)->contains(fn ($r) => FollowupItems::key($r) === $old), 409, '原事项已经恢复。');
            $stored = DB::table('followup_dates')->where('project_id', $id);
            abort_unless((clone $stored)->where('item_key', $old)->exists(), 404);
            abort_if((clone $stored)->where('item_key', $key)->exists(), 409, '所选事项已有本地记录，请另选。');
            foreach ($records as &$item) {
                if (FollowupItems::key($item) === $key) {
                    $item['item_key'] = $old;
                }
            }
            DB::table('knowledge_projects')->where('id', $project->id)->update(['followups' => json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }, 3);

        return response()->json(['ok' => true]);
    }

    public function arrange(Request $request, int $id, string $key, FollowupItems $items): JsonResponse
    {
        $data = $request->validate(['title' => 'required|string|max:200', 'scheduled' => 'nullable|date_format:Y-m-d',
            'criteria' => 'nullable|string|max:2000']);
        $task = DB::transaction(function () use ($id, $key, $items, $data) {
            $item = $items->find($id, $key);
            $items->save($id, $key, []);
            $row = DB::table('followup_dates')->where('project_id', $id)->where('item_key', $key)->lockForUpdate()->first();
            if ($row->task_id) {
                return $row->task_id;
            }
            $source = $item['priority'].' · '.$item['file'].' · 第 '.$item['line'].' 行';
            $note = DB::table('notes')->insertGetId(['project_id' => $id, 'body' => $item['title']."\n".$source,
                'files' => '[]', 'draft' => '[]', 'reply' => '已确认跟进安排', 'state' => 'confirmed',
                'created_at' => now(), 'updated_at' => now()]);
            $task = DB::table('tasks')->insertGetId([...$data, 'project_id' => $id, 'note_id' => $note,
                'created_at' => now(), 'updated_at' => now()]);
            $items->save($id, $key, ['task_id' => $task]);
            DB::table('events')->insert(['project_id' => $id, 'task_id' => $task, 'label' => mb_substr('安排了「'.$data['title'].'」', 0, 240),
                'created_at' => now(), 'updated_at' => now()]);

            return $task;
        }, 3);

        return response()->json(['task_id' => $task]);
    }

    public function project(int $id): JsonResponse
    {
        $row = DB::table('knowledge_projects')->where('project_id', $id)->first();
        abort_unless($row, 404);

        return response()->json(['source' => $row->source, 'available' => (bool) $row->available, 'summary' => $row->summary,
            'followups' => json_decode($row->followups, true, flags: JSON_THROW_ON_ERROR)]);
    }
}
