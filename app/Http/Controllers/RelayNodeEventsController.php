<?php

namespace App\Http\Controllers;

use App\Models\ConsoleAudit;
use App\Models\RelayNode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RelayNodeEventsController extends Controller
{
    public function __invoke(Request $request, RelayNode $node): JsonResponse
    {
        $before = $request->validate(['before_id' => 'sometimes|integer|min:1'])['before_id'] ?? null;
        $events = ConsoleAudit::query()
            ->where('target_type', 'relay_node')->where('target_id', (string) $node->id)
            ->when($before, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')->limit(51)->get(['id', 'action', 'summary', 'created_at']);
        $page = $events->take(50);

        return response()->json([
            'node_uid' => $node->node_uid, 'events' => $page,
            'next_before_id' => $events->count() > 50 ? $page->last()->id : null,
        ])->header('Cache-Control', 'private, no-store');
    }
}
