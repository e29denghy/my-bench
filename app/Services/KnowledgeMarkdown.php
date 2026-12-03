<?php

namespace App\Services;

use Illuminate\Support\Str;

class KnowledgeMarkdown
{
    /** @param array<string,string> $files */
    public function parse(string $directory, array $files): array
    {
        $name = basename($directory);
        $topics = [];
        $samples = [];
        $followups = [];
        $summary = '';

        foreach ($files as $file => $content) {
            $isTodo = $file === 'TODO.md';
            $front = '';
            if (preg_match('/\A---\R(.*?)\R---\s*$/ms', $content, $m)) {
                $front = $m[1];
            }
            if (preg_match('/^project:\s*([^\r\n]+)/m', $front, $m)) {
                $name = trim($m[1], " \t\"'");
            }
            $documentDate = null;
            if (preg_match('/^(?:核对日期为|核验日期[：: ]+)\s*([^\r\n]+)/mu', $content, $m)
                || preg_match('/^updated:\s*([^\r\n]+)/m', $front, $m)) {
                $documentDate = $this->date($m[1]);
            }
            $headings = [];
            $fence = null;
            foreach (preg_split('/\R/u', $content) as $offset => $raw) {
                $line = trim($raw);
                if (preg_match('/^(?:```|~~~)/', $line, $m)) {
                    if ($fence === null || $fence === $m[0]) {
                        $fence = $fence === null ? $m[0] : null;
                    }

                    continue;
                }
                if ($fence !== null || $line === '') {
                    continue;
                }
                if (preg_match('/^(#{1,6})\s+(.+)/u', $line, $m)) {
                    $level = strlen($m[1]);
                    $headings = array_filter($headings, fn (int $k): bool => $k < $level, ARRAY_FILTER_USE_KEY);
                    $headings[$level] = trim($m[2]);

                    continue;
                }
                if ($headings === [] || preg_match('/^(?:\[\[|\||---|核对日期|核验日期|本页由|record_id:|实现、测试、部署)/u', $line)) {
                    continue;
                }

                $datedHeading = null;
                $section = '';
                $status = null;
                foreach ($headings as $heading) {
                    if ($this->date($heading) !== null) {
                        $datedHeading = $heading;
                    }
                    $section = $heading;
                    $status = match (strtolower($heading)) {
                        'todo', 'todos', '待办', '待处理' => 'todo',
                        'doing', 'in progress', '进行中' => 'doing',
                        'done', 'completed', '已完成', '已完成（本次）' => 'done',
                        default => $status,
                    };
                }
                if ($isTodo) {
                    if (! preg_match('/^[-*]\s+(?:\[([ xX])\]\s*)?(.+)$/u', $raw, $m)) {
                        continue;
                    }
                    $status = match (strtolower($m[1])) {
                        'x' => 'done', ' ' => $status === 'doing' ? 'doing' : 'todo', default => $status,
                    };
                    if ($status === null) {
                        continue;
                    }
                    $line = $m[2];
                }
                $detail = $this->plain($line);
                if ($detail === '' || preg_match('/^(?:无|暂无|none|nothing)[。. ]*$/iu', $detail)) {
                    continue;
                }
                $hasPriority = preg_match('/^\[?(P[0-3])\b/i', $detail, $m) || preg_match('/^\[?(P[0-3])\b/i', $section, $m);
                $priority = $hasPriority ? strtoupper($m[1]) : 'P2';
                if (! $isTodo && $summary === '') {
                    $summary = $detail;
                }
                $day = $this->date($datedHeading ?? '');
                if (! $day && preg_match('/^(?:\[P\d\]\s*)?\[?(20\d\d[-年].{3,8})/u', $detail, $m)) {
                    $day = $this->date($m[1]);
                }
                if ($isTodo && $datedHeading === null && in_array($status, ['todo', 'doing'], true)) {
                    $referenceDate = null;
                    if (preg_match('/^(?:\[[^\]]+\])*?\[R(20\d{2})(\d{2})(\d{2})\]/u', $detail, $reference)) {
                        $referenceDate = $this->date("$reference[1]-$reference[2]-$reference[3]");
                    }
                    $followups[$detail] = ['title' => $detail, 'source_date' => $day ?? $referenceDate ?? $documentDate,
                        'date_basis' => $day ? '条目日期' : ($referenceDate ? '记录编号日期' : ($documentDate ? '文档日期' : null)), 'status' => $status, 'priority' => $priority, 'file' => $file, 'line' => $offset + 1];
                }
                $day ??= $isTodo ? null : $documentDate;
                if ($day === null) {
                    continue;
                }
                $topic = $datedHeading ? preg_replace('/20\d{2}(?:-\d{1,2}-\d{1,2}|年\d{1,2}月\d{1,2}日)/u', '', $datedHeading) : '';
                $topic = preg_replace('/^[\s·｜|:：-]+|[\s·｜|:：-]+$/u', '', $topic);
                if ($topic === '' || preg_match('/^(?:added|updated|更新|\d{1,2}:\d{2}.*)$/iu', $topic)) {
                    $topic = $isTodo ? Str::limit($detail, 64) : '项目状态';
                }
                $key = $day.'|'.$topic;
                if ($isTodo) {
                    $samples[$key][$status] ??= Str::limit($detail, 120);
                }
                $topics[$key] ??= ['day' => $day, 'topic' => Str::limit($this->plain($topic), 180), 'detail' => Str::limit($detail, 260), 'file' => $file, 'line' => $offset + 1];
            }
        }
        foreach ($samples as $key => $states) {
            $parts = [];
            foreach (['done' => '已完成', 'doing' => '当时进行中', 'todo' => '当时待办'] as $state => $label) {
                if (isset($states[$state])) {
                    $parts[] = $label.' · '.$states[$state];
                }
            }
            $topics[$key]['detail'] = implode("\n", $parts);
        }
        $topics = array_values($topics);
        usort($topics, fn ($a, $b) => strcmp($b['day'], $a['day']));
        $followups = array_values($followups);
        usort($followups, fn ($a, $b) => [$a['priority'], $a['status']] <=> [$b['priority'], $b['status']]);

        return ['name' => $name, 'summary' => $topics[0]['detail'] ?? Str::limit($summary, 260), 'topics' => $topics, 'followups' => $followups];
    }

    private function date(string $text): ?string
    {
        if (preg_match('/(20\d{2})[-年](\d{1,2})[-月](\d{1,2})(?!\d)/u', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }

        return null;
    }

    private function plain(string $text): string
    {
        $text = preg_replace('/\[\[([^\]|]+)\|([^\]]+)\]\]/u', '$2', $text);
        $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/u', '$1', $text);

        return trim(str_replace(['**', '`'], '', preg_replace('/^[-*]\s+/u', '', $text)));
    }
}
