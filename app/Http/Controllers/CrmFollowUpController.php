<?php

namespace App\Http\Controllers;

use App\Models\CrmLead;
use App\Services\CrmFollowUps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class CrmFollowUpController extends Controller
{
    private const PAGE = ['page' => 'sometimes|integer|min:1|max:10000', 'per_page' => 'sometimes|integer|min:1|max:100'];

    private const ID = 'sometimes|integer|min:1|max:999999999999999999';

    private function leads(Request $request): Builder
    {
        $filters = Validator::make($request->query(), [
            'crm_customer_id' => self::ID, 'assigned_to' => self::ID, 'lead_id' => self::ID,
        ])->validate();
        if (isset($filters['lead_id'])) {
            $filters['id'] = $filters['lead_id'];
            unset($filters['lead_id']);
        }

        return CrmLead::where($filters);
    }

    private function active(Builder $query): Builder
    {
        return $query->whereIn('status', CrmLead::OPEN)->whereNull('archived_at')->whereNotNull('next_follow_up_at');
    }

    private function nextBusinessDay(Carbon $now): Carbon
    {
        return $now->copy()->setTimezone('Asia/Dubai')->addDay()->startOfDay()->utc();
    }

    public function index(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), self::PAGE + ['view' => 'sometimes|in:overdue,today,upcoming,completed'])->validate();
        $view = $input['view'] ?? 'today';
        $query = $this->leads($request);
        if ($view === 'completed') {
            return $this->historyPage($query, $input, true);
        }
        $now = now();
        $tomorrow = $this->nextBusinessDay($now);
        $this->active($query);
        match ($view) {
            'overdue' => $query->where('next_follow_up_at', '<', $now),
            'today' => $query->where('next_follow_up_at', '>=', $now)->where('next_follow_up_at', '<', $tomorrow),
            'upcoming' => $query->where('next_follow_up_at', '>=', $tomorrow),
        };
        $page = $query->with(['customer:id,display_name', 'assignee'])->orderBy('next_follow_up_at')->orderBy('id')
            ->paginate($input['per_page'] ?? 25, ['id', 'title', 'crm_customer_id', 'assigned_to', 'status', 'next_follow_up_at', 'follow_up_revision'], 'page', $input['page'] ?? 1);

        return $this->paginated($page);
    }

    public function counters(Request $request): JsonResponse
    {
        $query = $this->leads($request);
        $now = now();
        $tomorrow = $this->nextBusinessDay($now);
        $counts = $this->active(clone $query)->toBase()->selectRaw(
            'COUNT(CASE WHEN next_follow_up_at < ? THEN 1 END) AS overdue,
             COUNT(CASE WHEN next_follow_up_at >= ? AND next_follow_up_at < ? THEN 1 END) AS today,
             COUNT(CASE WHEN next_follow_up_at >= ? THEN 1 END) AS upcoming', [$now, $now, $tomorrow, $tomorrow]
        )->first();

        return $this->response(['data' => [
            'overdue' => (int) $counts->overdue, 'today' => (int) $counts->today, 'upcoming' => (int) $counts->upcoming,
            'completed' => $this->entries($query)->where('action', 'completed')->count(),
        ]]);
    }

    public function history(Request $request, int $lead): JsonResponse
    {
        $input = Validator::make($request->query(), self::PAGE)->validate();
        CrmLead::findOrFail($lead, ['id']);

        return $this->historyPage(CrmLead::whereKey($lead), $input, false);
    }

    private function entries(Builder $leads): \Illuminate\Database\Query\Builder
    {
        return DB::table('crm_follow_up_history')->whereIn('crm_lead_id', $leads->select('id'));
    }

    private function historyPage(Builder $leads, array $input, bool $completed): JsonResponse
    {
        $query = $this->entries($leads);
        if ($completed) {
            $query->where('action', 'completed');
        }
        $page = $query->orderByDesc('id')->paginate($input['per_page'] ?? 25, [
            'id', 'crm_lead_id', 'administrator_id', 'revision', 'action', 'previous_schedule', 'new_schedule', 'note', 'created_at',
        ], 'page', $input['page'] ?? 1);
        $page->through(function (object $row): object {
            $row->note = $row->note === null ? null : Crypt::decryptString($row->note);
            foreach (['previous_schedule', 'new_schedule', 'created_at'] as $field) {
                $row->$field = $row->$field === null ? null : Carbon::parse($row->$field)->toJSON();
            }

            return $row;
        });

        return $this->paginated($page);
    }

    private function paginated(LengthAwarePaginator $page): JsonResponse
    {
        return $this->response(['data' => $page->items(), 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    private function response(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'private, no-store');
    }

    public function schedule(Request $request, int $lead): JsonResponse
    {
        return $this->change($request, $lead, 'scheduled');
    }

    public function reschedule(Request $request, int $lead): JsonResponse
    {
        return $this->change($request, $lead, 'rescheduled');
    }

    public function complete(Request $request, int $lead): JsonResponse
    {
        return $this->change($request, $lead, 'completed');
    }

    private function change(Request $request, int $lead, string $action): JsonResponse
    {
        $rules = [
            'client_id' => 'required|string|uuid',
            'expected_revision' => 'required|integer:strict|min:0|max:999999999999999999',
            'next_follow_up_at' => ($action === 'completed' ? 'nullable' : 'required').'|date_format:Y-m-d\TH:i:s\Z|after_or_equal:1000-01-01',
            'note' => 'nullable|string|max:4000',
        ];
        $data = $request->post();
        abort_if(array_diff_key($data, $rules), 422, 'Unsupported follow-up fields.');
        $input = Validator::make($data, $rules)->validate();
        $admin = $request->user()->id;
        $clientId = strtolower($input['client_id']);
        $next = $input['next_follow_up_at'] ?? null;
        $note = $input['note'] ?? null;
        $fingerprint = hash('sha256', json_encode([$action, $input['expected_revision'], $next, $note], JSON_THROW_ON_ERROR));

        return CrmFollowUps::transaction(function () use ($lead, $admin, $clientId, $fingerprint, $input, $next, $note, $action): JsonResponse {
            $record = CrmLead::lockForUpdate()->findOrFail($lead);
            $previous = DB::table('crm_follow_up_history')->where('crm_lead_id', $lead)->where('client_id', $clientId)->first();
            if ($previous) {
                abort_if($previous->administrator_id !== $admin || Crypt::decryptString($previous->fingerprint) !== $fingerprint, 409, 'Client ID already used.');
            } else {
                abort_if($record->follow_up_revision !== $input['expected_revision'], 409, 'Follow-up revision changed.');
                abort_if($record->archived_at || ! in_array($record->status, CrmLead::OPEN, true), 409, 'Lead is closed or archived.');
                abort_if(($record->next_follow_up_at === null) !== ($action === 'scheduled'), 409, 'Follow-up schedule changed.');
                $record->next_follow_up_at = $next;
                $record->updated_by = $admin;
                CrmFollowUps::save($record, $action, $note, $clientId, $fingerprint);
            }

            return $this->response(['data' => $record->only(['id', 'next_follow_up_at', 'follow_up_revision'])]);
        });
    }
}
