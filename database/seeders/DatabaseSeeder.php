<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('projects')->exists()) {
            return;
        }
        DB::transaction(function () {
            $now = now();
            $project = DB::table('projects')->insertGetId(['name' => 'my-bench', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('tasks')->insert(['project_id' => $project, 'title' => '安排我的第一项工作', 'criteria' => '在安排助手里写下今天要做的事，确认安排卡。', 'scheduled' => today()->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('events')->insert(['project_id' => $project, 'label' => '创建了个人工作台', 'created_at' => $now, 'updated_at' => $now]);
        });
    }
}
