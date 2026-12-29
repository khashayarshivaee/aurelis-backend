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

    public function realtime(Request $request): JsonResponse
    {
        return $this->response(['data' => $this->settings($request->user()->id)]);
    }

    private function settings(int $id): ?array
    {
        $connection = config('broadcasting.connections.reverb');
        $public = config('reverb.apps.apps.0.options');
        $host = $public['host'] ?? null;
        $port = filter_var($public['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (! config('services.crm_reminders.enabled') || blank($connection['key'] ?? null)
            || blank($connection['secret'] ?? null) || blank($connection['app_id'] ?? null)
            || ! is_string($host) || ! $this->publicHost($host) || $port === false || ! is_bool($public['useTLS'] ?? null)) {
            return null;
        }

        return [
            'key' => $connection['key'],
            'host' => $host,
            'port' => $port,
            'tls' => $public['useTLS'],
            'channel' => 'crm.reminders.'.$id,
            'lifetime_seconds' => (int) config('session.lifetime') * 60,
        ];
    }

    private function publicHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
        }

        return str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && ! preg_match('/(?:^|\.)(?:localhost|local|internal|lan|home|corp)$/iD', $host)
            && ! preg_match('/^[0-9.]+$/D', $host);
    }

    public function authorize(Request $request): JsonResponse
    {
        $input = $request->validate(['channel_name' => 'required|string|max:150', 'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/D']]);
        $id = $request->user()->id;
        abort_unless(config('services.crm_reminders.enabled'), 403);
        $settings = $this->settings($id);
        abort_unless($settings, 503, 'Realtime unavailable.');
        $channel = $settings['channel'];
        abort_unless($input['channel_name'] === 'private-'.$channel, 403);
        $driver = Broadcast::connection('reverb');
        $driver->channel($channel, fn ($user) => $user->id === $id && $user->can('administrator'));

        return $this->response($driver->auth($request));
    }
}
