<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class CrmReminderController extends Controller
{
    private function owned(Request $request): Builder
    {
        return DB::table('crm_reminders')->where('recipient_id', $request->user()->id);
    }

    private function unread(Request $request): Builder
    {
        return $this->owned($request)->whereNull('invalidated_at')->whereNull('read_at');
    }

    private function response(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'page' => 'sometimes|integer|min:1|max:10000', 'per_page' => 'sometimes|integer|min:1|max:100',
            'state' => 'sometimes|in:all,unread,read,invalidated',
        ])->validate();
        $query = match ($input['state'] ?? 'all') {
            'unread' => $this->unread($request),
            'read' => $this->owned($request)->whereNotNull('read_at')->whereNull('invalidated_at'),
            'invalidated' => $this->owned($request)->whereNotNull('invalidated_at'),
            'all' => $this->owned($request),
        };
        $page = $query->orderByDesc('id')->paginate($input['per_page'] ?? 25, [
            'id', 'crm_lead_id', 'revision', 'due_at', 'created_at', 'read_at', 'invalidated_at',
        ], 'page', $input['page'] ?? 1);
        $page->through(function (object $row): object {
            foreach (['due_at', 'created_at', 'read_at', 'invalidated_at'] as $field) {
                $row->$field = $row->$field === null ? null : Carbon::parse($row->$field)->toJSON();
            }

            return $row;
        });

        return $this->response(['data' => $page->items(), 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function count(Request $request): JsonResponse
    {
        return $this->response(['data' => ['unread' => $this->unread($request)->count()]]);
    }

    public function read(Request $request, int $reminder): JsonResponse
    {
        abort_unless($this->owned($request)->where('id', $reminder)->whereNull('invalidated_at')->exists(), 404);
        $this->unread($request)->where('id', $reminder)->update(['read_at' => now()]);

        return $this->count($request);
    }

    public function bulk(Request $request): JsonResponse
    {
        $input = Validator::make($request->post(), [
            'ids' => 'required|array|list|min:1|max:100', 'ids.*' => 'integer:strict|distinct|min:1|max:999999999999999999',
        ])->validate();
        $this->unread($request)->whereIn('id', $input['ids'])->update(['read_at' => now()]);

        return $this->count($request);
    }

    public function authorize(Request $request): JsonResponse
    {
        $input = $request->validate(['channel_name' => 'required|string|max:150', 'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/D']]);
        $id = $request->user()->id;
        $channel = 'crm.reminders.'.$id;
        abort_unless($input['channel_name'] === 'private-'.$channel, 403);
        $config = config('broadcasting.connections.reverb');
        abort_if(blank($config['key']) || blank($config['secret']) || blank($config['app_id']), 503, 'Realtime unavailable.');
        $driver = Broadcast::connection('reverb');
        $driver->channel($channel, fn ($user) => $user->id === $id && $user->can('administrator'));

        return $this->response($driver->auth($request));
    }
}
