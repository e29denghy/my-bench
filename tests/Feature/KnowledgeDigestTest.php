<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KnowledgeDigestTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = Storage::fake('local')->path('knowledge');
        config(['services.knowledge.root' => $this->root]);
    }

    private function doc(string $path, string $body): void
    {
        $file = $this->root.'/'.$path;
        File::ensureDirectoryExists(dirname($file));
        File::put($file, $body);
    }

    public function test_sync_separates_priority_followups_from_historical_topics_and_survives_rescans(): void
    {
        $path = 'work-project/alpha/Projects/Alpha/TODO.md';
        $this->doc($path, "# Alpha\n## Doing\n- [P1] Check draft\n## Todo\n- [P0] Review brief\n## 2026-11-24 Launch\n### Todo\n- [ ] Historical check\n### Done\n- [x] Released build\n");
        $id = $this->postJson('/projects', ['name' => 'Alpha'])->json('id');
        $this->postJson('/knowledge/sync')->assertOk()->assertJsonPath('changed', 1);
        $this->artisan('bench:sync-local')->assertSuccessful();
        $this->getJson("/knowledge/projects/$id")->assertOk()->assertJsonCount(2, 'followups')
            ->assertJsonPath('followups.0.title', '[P0] Review brief')->assertJsonPath('followups.1.status', 'doing');
        $this->getJson('/knowledge/followups')->assertOk()->assertJsonCount(2)->assertJsonPath('0.project_id', $id);
        $this->getJson('/knowledge/digest?period=day&date=2026-11-24')->assertOk()->assertJsonCount(1, 'groups.0.topics')
            ->assertJsonPath('groups.0.themes.0.count', 1)
            ->assertJsonPath('groups.0.themes.0.example', 'Launch')
            ->assertJsonPath('groups.0.topics.0.topic', 'Launch')
            ->assertJsonPath('groups.0.topics.0.detail', "已完成 · Released build\n当时待办 · Historical check");
        $this->postJson('/knowledge/sync')->assertJsonPath('changed', 0);
        $this->doc($path, "# Alpha\n## Done\n- [x] Review brief\n");
        $this->postJson('/knowledge/sync')->assertJsonPath('changed', 1);
        $this->getJson("/knowledge/projects/$id")->assertJsonCount(0, 'followups');
        $this->assertDatabaseCount('projects', 1);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('knowledge_topics', 0);
    }

    public function test_periods_use_calendar_boundaries_and_status_verification_dates(): void
    {
        $this->doc('my-project/demo/当前状态.md', "---\nproject: Demo\n---\n# Demo\n核对日期为 2026-12-31。\n\n完成校对。");
        $this->doc('my-project/demo/TODO.md', "# Demo\n## 2027-01-01 交付\n- [x] 交付通过\n## 2027-01-04 回访\n- [ ] 预约回访\n");
        $this->postJson('/knowledge/sync')->assertOk();
        $this->getJson('/knowledge/digest?period=month&date=2026-12-31')->assertJsonPath('start', '2026-12-01')
            ->assertJsonPath('end', '2026-12-31')->assertJsonPath('next', '2027-01-01')->assertJsonPath('groups.0.count', 1)
            ->assertJsonPath('groups.0.topics.0.detail', '完成校对。');
        $this->getJson('/knowledge/digest?period=week&date=2027-01-01')->assertJsonPath('start', '2026-12-28')
            ->assertJsonPath('end', '2027-01-03')->assertJsonPath('previous', '2026-12-21')->assertJsonPath('groups.0.count', 2);
        $this->getJson('/knowledge/digest?period=day&date=2027-01-04')->assertJsonPath('groups.0.count', 1)->assertJsonPath('groups.0.topics.0.topic', '回访');
        $this->getJson('/knowledge/digest?period=day&date=2027-01-02')->assertJsonCount(0, 'groups');
        $this->getJson('/knowledge/digest?period=year&date=2026-02-30')->assertUnprocessable();
    }

    public function test_followup_dates_are_distinct_from_source_dates_and_survive_sync(): void
    {
        $path = 'my-project/demo/TODO.md';
        $this->doc($path, "# Demo\n## Doing\n- [P1][R20261127] Review copy\n");
        $this->postJson('/knowledge/sync')->assertOk();
        $item = $this->getJson('/knowledge/followups')->assertJsonPath('0.source_date', '2026-11-27')
            ->assertJsonPath('0.followup_date', null)->json('0');
        $url = "/knowledge/projects/{$item['project_id']}/followups/{$item['item_key']}";
        $this->patchJson($url, ['followup_date' => '2026-02-30'])->assertUnprocessable();
        $this->patchJson($url, ['followup_date' => '2026-12-07'])->assertOk();
        $this->doc($path, "# Demo\n\n## Doing\n- [P1][R20261127] Review copy\n");
        $this->postJson('/knowledge/sync')->assertOk();
        $this->getJson('/knowledge/followups')->assertJsonPath('0.followup_date', '2026-12-07');
        $this->patchJson($url, ['followup_date' => null])->assertOk();
        $this->getJson('/knowledge/followups')->assertJsonPath('0.followup_date', null);
    }

    public function test_unavailable_knowledge_root_preserves_last_good_snapshot_and_personal_work(): void
    {
        $this->doc('work-project/a/当前状态.md', "# A\n核对日期为 2026-12-01。\n\n结果已复核。");
        $this->postJson('/knowledge/sync')->assertOk();
        $project = DB::table('projects')->first();
        DB::table('tasks')->insert(['project_id' => $project->id, 'title' => 'Personal note', 'status' => 'doing']);
        config(['services.knowledge.root' => $this->root.'/absent']);
        $this->postJson('/knowledge/sync')->assertServiceUnavailable();
        $this->getJson('/')->assertOk()->assertJsonPath('knowledge.0.summary', '结果已复核。')->assertJsonPath('tasks.0.status', 'doing');
        $this->assertDatabaseCount('knowledge_topics', 1);
    }
}
