<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

class KnowledgeSync
{
    public function __construct(private readonly KnowledgeMarkdown $markdown) {}

    public function run(): array
    {
        try {
            return Cache::lock('knowledge-sync', 600)->block(2, fn (): array => $this->scan());
        } catch (LockTimeoutException $error) {
            throw new RuntimeException('本地同步正在运行。', previous: $error);
        } catch (Throwable $error) {
            Cache::forever('knowledge-error', '同步失败，请检查知识库路径和读取权限。');
            throw $error;
        }
    }

    private function scan(): array
    {
        $root = realpath(config('services.knowledge.root'));
        if (! $root || ! is_dir($root)) {
            throw new RuntimeException('找不到本地项目知识库。');
        }
        $documents = [];
        foreach (['work-project', 'my-project'] as $scope) {
            $folder = $root.'/'.$scope;
            if (! is_dir($folder)) {
                if (DB::table('knowledge_projects')->where('source', 'like', $scope.'/%')->exists()) {
                    throw new RuntimeException('原有项目知识库目录不可用。');
                }

                continue;
            }
            foreach (File::directories($folder) as $dir) {
                $dirs = [$dir];
                if (is_dir($dir.'/Projects') && ! is_link($dir.'/Projects')) {
                    array_push($dirs, ...File::directories($dir.'/Projects'));
                }
                foreach ($dirs as $path) {
                    if (realpath($path) !== $path) {
                        continue;
                    }
                    $source = substr($path, strlen($root) + 1);
                    foreach (File::files($path) as $file) {
                        $name = $file->getFilename();
                        if (! $file->isLink() && ($name === 'TODO.md' || $name === '当前状态.md' || str_ends_with($name, '-当前状态.md'))) {
                            $documents[$source][$name] = File::get($file->getPathname());
                        }
                    }
                }
            }
        }
        if ($documents === []) {
            throw new RuntimeException('未发现 TODO.md 或当前状态文件。');
        }

        $changed = DB::transaction(function () use ($documents): int {
            $changed = 0;
            foreach ($documents as $source => $files) {
                ksort($files);
                $fingerprint = hash('sha256', 'digest-v5:'.serialize($files));
                $prior = DB::table('knowledge_projects')->where('source', $source)->first();
                if ($prior && $prior->fingerprint === $fingerprint && $prior->available) {
                    continue;
                }
                $digest = $this->markdown->parse($source, $files);
                if ($prior) {
                    foreach (json_decode($prior->followups, true) as $old) {
                        DB::table('followup_dates')->where('project_id', $prior->project_id)
                            ->where('item_key', FollowupItems::key($old))->whereNull('source_title')->update(['source_title' => $old['title']]);
                    }
                }
                $digest['followups'] = FollowupItems::reconcile($digest['followups'], json_decode($prior->followups ?? '[]', true));
                $values = ['source' => $source, 'available' => true, 'fingerprint' => $fingerprint,
                    'summary' => $digest['summary'], 'followups' => json_encode($digest['followups'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
                if ($prior) {
                    $id = $prior->id;
                    DB::table('knowledge_projects')->where('id', $id)->update($values);
                    DB::table('knowledge_topics')->where('knowledge_project_id', $id)->delete();
                } else {
                    $matches = DB::table('projects')->where('name', $digest['name'])->whereNull('codex_env')
                        ->whereNotIn('id', DB::table('knowledge_projects')->select('project_id'))->pluck('id');
                    $projectId = $matches->count() === 1 ? $matches->first() : DB::table('projects')->insertGetId([
                        'name' => $digest['name'], 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $id = DB::table('knowledge_projects')->insertGetId([...$values, 'project_id' => $projectId]);
                }
                foreach (array_chunk($digest['topics'], 100) as $batch) {
                    DB::table('knowledge_topics')->insert(array_map(fn (array $topic): array => [...$topic, 'knowledge_project_id' => $id], $batch));
                }
                $changed++;
            }
            $changed += DB::table('knowledge_projects')->where('available', true)->whereNotIn('source', array_keys($documents))->update(['available' => false]);

            return $changed;
        }, 3);
        Cache::forever('knowledge-last-sync', now()->toIso8601String());
        Cache::forget('knowledge-error');

        return ['projects' => count($documents), 'changed' => $changed];
    }
}
