<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AttentionList
{
    public function __construct(private readonly FollowupItems $followups) {}

    public function rows(): Collection
    {
        $today = today()->toDateString();
        $minute = now()->format('Y-m-d H:i');
        $decisions = DB::table('attention_decisions')->get()->keyBy('event_key');
        $runs = DB::table('codex_dispatches')->orderByDesc('id')->get(['id', 'task_id', 'state', 'notify_result'])->unique('task_id')->keyBy('task_id');
        $rows = collect();
        $scheduledTasks = [];
        foreach ($this->followups->all() as $item) {
            if ($item['handled'] || $item['task_status'] === 'done') {
                continue;
            }
            $date = $item['followup_date'];
            if ($date && $date.' '.($item['remind_time'] ?: '00:00') > $minute) {
                continue;
            }
            if (! $date && ($item['task_id'] || ! in_array($item['priority'], ['P0', 'P1'], true))) {
                continue;
            }
            $kind = ! $date ? 'suggestion' : ($item['waiting'] ? 'waiting' : 'followup');
            $key = implode(':', ['f', $item['project_id'], $item['item_key'], $kind, $date, $item['remind_time']]);
            $rows->push([...$item, 'id' => $key, 'kind' => $kind, 'date' => $date,
                'reason' => match ($kind) {
                    'suggestion' => $item['priority'].' · 尚未约定日期','waiting' => '到点复查对方回复', default => $date < $today ? '跟进已到期' : '今天约定跟进'
                },
                'rank' => $kind === 'suggestion' ? 5 : 1, 'instant' => (bool) $item['remind_time']]);
            if ($item['task_id']) {
                $scheduledTasks[$item['task_id']] = $date;
            }
        }
        foreach (DB::table('tasks')->where('status', '!=', 'done')->get() as $task) {
            $run = $runs->get($task->id);
            $kind = match ($task->status) {
                'blocked' => 'blocked', 'review' => 'review',
                default => $task->scheduled && $task->scheduled <= $today && ! isset($scheduledTasks[$task->id]) ? 'task' : null,
            };
            if (! $kind) {
                continue;
            }
            $version = in_array($kind, ['blocked', 'review']) ? ($run?->id ?? $task->revision) : $task->scheduled;
            $rows->push(['id' => "t:{$task->id}:{$kind}:{$version}", 'kind' => $kind,
                'task_id' => $task->id, 'run_id' => $run?->id, 'project_id' => $task->project_id, 'title' => $task->title,
                'date' => $task->scheduled, 'reason' => match ($kind) {
                    'blocked' => '执行失败，需要处理','review' => '有结果待验收', default => '已到计划日期'
                },
                'rank' => match ($kind) {
                    'blocked' => 0,'review' => 2,default => 3
                },
                'instant' => $kind === 'blocked' || ($kind === 'review' && (bool) $run?->notify_result)]);
        }

        return $rows->map(function ($row) use ($decisions, $minute) {
            $decision = $decisions->get($row['id']);
            if ($decision?->dismissed || ($decision?->snoozed_until && substr($decision->snoozed_until, 0, 16) > $minute)) {
                return null;
            }
            $row['delivery_key'] = $row['id'].($decision?->snoozed_until ? ':'.$decision->snoozed_until : '');
            if ($decision?->snoozed_until) {
                $row['instant'] = true;
                $row['reason'] = '稍后提醒已到时间';
                $row['rank'] = 1;
            }

            return $row;
        })->filter()->sortBy([['rank', 'asc'], ['date', 'asc'], ['priority', 'asc'], ['id', 'asc']])->values();
    }

    public function pending(): array
    {
        $prefs = DB::table('notification_settings')->first();
        $time = now()->format('H:i');
        $quiet = $prefs->quiet_start > $prefs->quiet_end
            ? ($time >= $prefs->quiet_start || $time < $prefs->quiet_end)
            : ($time >= $prefs->quiet_start && $time < $prefs->quiet_end);
        if (! $prefs->enabled || $quiet) {
            return [];
        }
        $rows = $this->rows();
        $instant = $rows->where('instant', true);
        $daily = 'digest:'.today()->toDateString();
        $keys = $instant->pluck('delivery_key')->push($daily);
        $sent = DB::table('notification_receipts')->whereIn('event_key', $keys)->pluck('event_key')->flip();
        $fresh = $instant->reject(fn ($row) => $sent->has($row['delivery_key']))->values();
        $ordinary = $rows->where('instant', false)->where('kind', '!=', 'suggestion');
        $digest = now()->isWeekday() && $time >= $prefs->digest_at && ! $sent->has($daily) && $ordinary->isNotEmpty();
        $sendKeys = $fresh->pluck('delivery_key')->all();
        if ($digest) {
            $sendKeys[] = $daily;
        }
        if (! $sendKeys) {
            return [];
        }
        $count = $fresh->count() + ($digest ? $ordinary->count() : 0);
        $single = ! $digest && $fresh->count() === 1 ? $fresh->first() : null;
        $target = $single ? (! isset($single['item_key']) && $single['task_id'] ? 'tasks/'.$single['task_id'] : 'attention/'.rawurlencode($single['id'])) : 'attention';

        return ['keys' => $sendKeys, 'identifier' => hash('sha256', implode('|', $sendKeys)),
            'body' => $count.' 项工作需要你查看', 'target' => $target];
    }
}
