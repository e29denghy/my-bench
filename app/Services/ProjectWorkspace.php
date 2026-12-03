<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProjectWorkspace
{
    public function resolve(string $input): ?string
    {
        $path = str_starts_with($input, '~/') ? getenv('HOME').substr($input, 1) : $input;
        $resolved = str_starts_with($path, '/') ? realpath($path) : false;
        if (! $resolved || ! is_dir($resolved)) {
            return null;
        }
        foreach (config('services.codex.roots') as $root) {
            $root = trim($root);
            if ($root !== '' && ($parent = realpath($root)) && str_starts_with($resolved, rtrim($parent, '/').'/')) {
                return $resolved;
            }
        }

        return null;
    }

    public function validate(string $input): string
    {
        return $this->resolve($input) ?? throw ValidationException::withMessages(['workspace' => '请选择有效的项目目录。可用范围：'.implode('、', config('services.codex.roots'))]);
    }

    public function forProject(int $id): array
    {
        $project = DB::table('projects')->find($id);
        $source = DB::table('knowledge_projects')->where('project_id', $id)->where('available', true)->value('source');
        $root = realpath(config('services.knowledge.root'));
        $folder = $source && $root ? realpath($root.'/'.$source) : false;
        $paths = [];
        if ($folder && str_starts_with($folder, $root.'/')) {
            foreach (glob($folder.'/*首页.md') ?: [] as $file) {
                if (is_link($file) || ! is_file($file) || ! is_readable($file)) {
                    continue;
                }
                foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    if (preg_match('/^\s*(?:[-*]\s*)?(?:项目目录|本地仓库|项目根目录|工作目录)(?:为|是|[：:])\s*(?:\[[^\]]*\]\(file:\/\/(\/[^)]+)\)|\x60([^\x60]+)\x60)/u', $line, $match)) {
                        $paths[] = isset($match[2]) && $match[2] !== '' ? $match[2] : rawurldecode($match[1]);
                    } elseif (preg_match('/^\s*\|[^|]+\|\s*\x60([^\x60]+)\x60\s*\|\s*当前集成与线上发布来源\s*\|/u', $line, $match)) {
                        $paths[] = $match[1];
                    }
                }
            }
        }
        if ($paths) {
            $paths = array_unique($paths);
            $path = count($paths) === 1 ? $this->resolve(reset($paths)) : null;

            return ['workspace' => $path ?? '', 'workspace_source' => $path ? '项目知识库' : '登记目录不可用或存在多个目录，请选择本次执行目录'];
        }
        $candidates = [];
        if ($project->name === 'my-bench' && ($path = $this->resolve(base_path()))) {
            return ['workspace' => $path, 'workspace_source' => '工作台项目目录'];
        }
        if (basename($project->name) === $project->name && ! in_array($project->name, ['.', '..'], true)) {
            foreach (config('services.codex.roots') as $parent) {
                if (($path = $this->resolve(rtrim($parent, '/').'/'.$project->name))) {
                    $candidates[$path] = true;
                }
            }
        }
        if (count($candidates) === 1) {
            return ['workspace' => array_key_first($candidates), 'workspace_source' => '同名本地项目'];
        }
        $previous = DB::table('codex_dispatches as d')->join('tasks as t', 't.id', '=', 'd.task_id')->where('t.project_id', $id)->latest('d.id')->value('workspace');
        $path = $previous ? $this->resolve($previous) : null;

        return ['workspace' => $path ?? '', 'workspace_source' => $path ? '上次确认的项目目录' : '请先指定本次执行目录'];
    }
}
