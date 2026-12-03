<?php

namespace App\Http\Controllers;

use App\Services\AttentionList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttentionController extends Controller
{
    public function index(AttentionList $list): JsonResponse
    {
        return response()->json(['rows' => $list->rows(), 'settings' => DB::table('notification_settings')->find(1)]);
    }

    public function decide(Request $request, AttentionList $list): JsonResponse
    {
        $data = $request->validate(['id' => 'required|string|max:180', 'action' => 'required|in:snooze,dismiss',
            'until' => 'required_if:action,snooze|nullable|date_format:Y-m-d\TH:i|after:now']);
        abort_unless($list->rows()->contains('id', $data['id']), 409, '事项已发生变化，请刷新。');
        DB::table('attention_decisions')->upsert([['event_key' => $data['id'],
            'dismissed' => $data['action'] === 'dismiss',
            'snoozed_until' => $data['action'] === 'snooze' ? str_replace('T', ' ', $data['until']) : null]], ['event_key']);

        return response()->json(['ok' => true]);
    }

    public function settings(Request $request): JsonResponse
    {
        DB::table('notification_settings')->where('id', 1)->update($request->validate([
            'enabled' => 'required|boolean', 'digest_at' => 'required|date_format:H:i',
            'quiet_start' => 'required|date_format:H:i', 'quiet_end' => 'required|date_format:H:i']));

        return response()->json(['ok' => true]);
    }
}
