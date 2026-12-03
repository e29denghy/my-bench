<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FollowupItems
{
    public static function key(array $item): string
    {
        return $item['item_key'] ?? hash('sha256', $item['title']);
    }

    /** Follow explicit block IDs and unambiguous priority-only edits across syncs. */
    public static function reconcile(array $current, array $previous): array
    {
        $anchor = static function (array $item): string {
            if (preg_match('/\s\^([a-zA-Z0-9_-]+)$/u', $item['title'], $matches)) {
                return $item['file'].'#^'.$matches[1];
            }

            return $item['file'].'|'.trim(preg_replace('/^\[P[0-3]\]\s*/i', '', $item['title']));
        };
        $exact = collect($previous)->keyBy('title');
        $old = collect($previous)->groupBy($anchor);
        $counts = collect($current)->countBy($anchor);
        foreach ($current as &$item) {
            $group = $old->get($anchor($item));
            $match = $exact->get($item['title']) ?? ($group?->count() === 1 && $counts[$anchor($item)] === 1 ? $group->first() : null);
            $item['item_key'] = self::key($match ?? $item);
        }

        return $current;
    }

    public function all(): Collection
    {
        $dates = DB::table('followup_dates as f')->leftJoin('tasks as t', 't.id', '=', 'f.task_id')
            ->get(['f.*', 't.status as task_status'])->keyBy(fn ($f) => $f->project_id.':'.$f->item_key);

        return DB::table('knowledge_projects')->where('available', true)->get(['project_id', 'source', 'followups'])
            ->flatMap(function ($project) use ($dates) {
                return array_map(function ($item) use ($project, $dates) {
                    $key = self::key($item);
                    $stored = $dates->get($project->project_id.':'.$key);

                    return [...$item, 'project_id' => $project->project_id, 'source' => $project->source,
                        'item_key' => $key, 'task_id' => $stored?->task_id, 'task_status' => $stored?->task_status,
                        'followup_date' => $stored?->followup_date, 'remind_time' => $stored?->remind_time,
                        'waiting' => (bool) $stored?->waiting, 'handled' => (bool) $stored?->handled];
                }, json_decode($project->followups, true, flags: JSON_THROW_ON_ERROR));
            })->sortBy([['priority', 'asc'], ['status', 'asc'], ['project_id', 'asc']])->values();
    }

    public function find(int $project, string $key): array
    {
        $items = DB::table('knowledge_projects')->where('project_id', $project)->where('available', true)->value('followups');
        $item = collect(json_decode($items ?? '[]', true))->first(fn ($item) => self::key($item) === $key);
        abort_unless($item, 409, '来源事项已更新，请刷新清单。');

        return $item;
    }

    public function save(int $project, string $key, array $values): void
    {
        $item = $this->find($project, $key);
        DB::table('followup_dates')->upsert([['project_id' => $project, 'item_key' => $key,
            'source_title' => $item['title'], ...$values]], ['project_id', 'item_key'], ['source_title', ...array_keys($values)]);
    }
}
