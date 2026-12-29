<?php

namespace App\Http\Controllers;

use App\Models\CrmCustomer;
use App\Models\CrmLead;
use App\Models\InstagramAccount;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CrmLeadController extends Controller
{
    private const SUMMARY = ['id', 'title', 'crm_customer_id', 'status', 'priority', 'lead_source', 'assigned_to', 'estimated_value', 'currency', 'expected_closing_date', 'next_follow_up_at', 'created_at', 'updated_at', 'closed_at', 'archived_at'];

    private const ID = 'integer|min:1|max:999999999999999999';

    private const PAGE = ['page' => 'sometimes|integer|min:1|max:10000', 'per_page' => 'sometimes|integer|min:1|max:100'];

    public function index(Request $request): JsonResponse
    {
        return $this->directory($request->query(), false);
    }

    public function search(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);

        return $this->directory($request->json()->all(), true);
    }

    private function directory(array $data, bool $search): JsonResponse
    {
        $input = Validator::make($data, self::PAGE + [
            'q' => $search ? 'required|string|max:150' : 'missing',
            'sort' => 'sometimes|in:created_at,updated_at,title,next_follow_up_at,expected_closing_date',
            'direction' => 'sometimes|in:asc,desc',
        ])->validate();
        $query = $this->filtered($data);
        if ($search) {
            $term = strtr($input['q'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->where(function (Builder $query) use ($term): void {
                $query->whereRaw("lower(title) like lower(?) escape '!'", ["%{$term}%"])
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->whereRaw("lower(display_name) like lower(?) escape '!'", ["%{$term}%"]));
            });
        }
        $direction = $input['direction'] ?? 'desc';
        $page = $query->with(['customer:id,display_name', 'assignee'])->orderBy($input['sort'] ?? 'created_at', $direction)->orderBy('id', $direction)
            ->paginate($input['per_page'] ?? 25, self::SUMMARY, 'page', $input['page'] ?? 1);

        return $this->paginated($page);
    }

    private function filtered(array $data): Builder
    {
        $filters = Validator::make($data, [
            'status' => ['sometimes', 'string', Rule::in(CrmLead::STAGES)],
            'priority' => ['sometimes', 'string', Rule::in(CrmLead::PRIORITIES)],
            'lead_source' => ['sometimes', 'string', Rule::in(CrmLead::SOURCES)],
            'assigned_to' => 'sometimes|'.self::ID,
            'crm_customer_id' => 'sometimes|'.self::ID,
            'archive' => 'sometimes|in:active,archived,all',
            'overdue' => 'sometimes|boolean',
        ])->validate();
        $query = CrmLead::query();
        match ($filters['archive'] ?? 'active') {
            'active' => $query->whereNull('archived_at'),
            'archived' => $query->whereNotNull('archived_at'),
            'all' => null,
        };
        if ($filters['overdue'] ?? false) {
            $query->whereIn('status', CrmLead::OPEN)->whereNull('archived_at')->where('next_follow_up_at', '<', now());
        }
        unset($filters['archive'],$filters['overdue']);

        return $query->where($filters);
    }

    public function pipeline(Request $request): JsonResponse
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $amount = $sqlite ? "CAST(REPLACE(estimated_value, '.', '') AS INTEGER)" : 'estimated_value';
        $rows = $this->filtered($request->query())->toBase()->select('status')
            ->selectRaw("COUNT(*) AS total, COALESCE(SUM({$amount}), 0) AS estimated_total")
            ->groupBy('status')->get()->keyBy('status');
        $open = BigDecimal::zero()->toScale(2);
        $stages = [];
        foreach (CrmLead::STAGES as $status) {
            $row = $rows->get($status);
            $value = $sqlite ? BigDecimal::ofUnscaledValue($row->estimated_total ?? 0, 2) : BigDecimal::of($row->estimated_total ?? 0)->toScale(2);
            $stages[$status] = ['count' => (int) ($row->total ?? 0), 'estimated_value' => (string) $value];
            if (in_array($status, CrmLead::OPEN, true)) {
                $open = $open->plus($value);
            }
        }

        return $this->response(['data' => [
            'currency' => 'AED', 'stages' => $stages, 'open_estimated_value' => (string) $open,
            'won_estimated_value' => $stages['won']['estimated_value'],
        ]]);
    }

    public function assignees(Request $request): JsonResponse
    {
        $input = Validator::make($request->query(), self::PAGE)->validate();
        $page = User::where('role', 'administrator')->where('is_active', true)
            ->orderBy('name')->orderBy('id')
            ->paginate($input['per_page'] ?? 25, ['id', 'name as display_name'], 'page', $input['page'] ?? 1);

        return $this->paginated($page);
    }

    public function show(int $lead): JsonResponse
    {
        $record = CrmLead::with(['customer:id,display_name,archived_at', 'assignee'])->findOrFail($lead);

        return $this->response(['data' => $record->toArray() + [
            'internal_notes' => $record->internal_notes, 'lost_reason' => $record->lost_reason,
        ]]);
    }

    public function history(Request $request, int $lead): JsonResponse
    {
        $input = Validator::make($request->query(), self::PAGE)->validate();
        CrmLead::findOrFail($lead, ['id']);
        $page = DB::table('crm_lead_stage_history')->where('crm_lead_id', $lead)->orderByDesc('id')
            ->paginate($input['per_page'] ?? 25, ['*'], 'page', $input['page'] ?? 1);
        $page->through(function (object $entry): object {
            $entry->created_at = Carbon::parse($entry->created_at)->toJSON();
            $entry->reason = $entry->reason === null ? null : Crypt::decryptString($entry->reason);

            return $entry;
        });

        return $this->paginated($page);
    }

    private function paginated(LengthAwarePaginator $page): JsonResponse
    {
        return $this->response(['data' => $page->items(), 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    private function response(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store');
    }

    private function summary(CrmLead $lead, int $status = 200): JsonResponse
    {
        $lead->loadMissing(['customer:id,display_name', 'assignee']);

        return $this->response(['data' => $lead->only(self::SUMMARY) + [
            'customer' => $lead->customer, 'assignee' => $lead->assignee,
        ]], $status);
    }

    private function fields(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';
        $rules = [
            'title' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:150', 'not_regex:/[\p{C}]/u'],
            'crm_customer_id' => $creating ? 'required|integer:strict|min:1|max:999999999999999999' : 'missing',
            'client_id' => $creating ? 'required|string|uuid' : 'missing',
            'assigned_to' => $required.'|integer:strict|min:1|max:999999999999999999',
            'product_interest' => 'nullable|string|max:2000',
            'instagram_media_id' => 'nullable|integer:strict|min:1|max:999999999999999999',
            'estimated_value' => ['nullable', 'string', 'regex:/^(?:0|[1-9]\d{0,11})(?:\.\d{1,2})?$/D'],
            'currency' => 'sometimes|required|string|in:AED',
            'lead_source' => ['sometimes', 'required', 'string', Rule::in(CrmLead::SOURCES)],
            'priority' => ['sometimes', 'required', 'string', Rule::in(CrmLead::PRIORITIES)],
            'expected_closing_date' => 'nullable|date_format:Y-m-d|after_or_equal:1000-01-01',
            'next_follow_up_at' => 'nullable|date_format:Y-m-d\TH:i:s\Z|after_or_equal:1000-01-01',
            'internal_notes' => 'nullable|string|max:4000',
        ];
        $data = $request->post();
        abort_if(array_diff_key($data, $rules), 422, 'Unsupported lead fields.');
        $fields = Validator::make($data, $rules)->validate();
        abort_if(! $fields, 422, 'Provide lead fields.');
        if (isset($fields['estimated_value'])) {
            $fields['estimated_value'] = (string) BigDecimal::of($fields['estimated_value'])->toScale(2);
        }

        return $fields;
    }

    private function verifyReferences(array $fields): void
    {
        if (isset($fields['assigned_to'])) {
            $assignee = User::lockForUpdate()->find($fields['assigned_to']);
            abort_unless($assignee?->is_active && $assignee->can('administrator'), 422, 'Assign an active administrator.');
        }
        if (isset($fields['instagram_media_id'])) {
            $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->lockForUpdate()->first();
            abort_unless($account && $account->connectionStatus() === 'connected' &&
                $account->activeMedia()->lockForUpdate()->find($fields['instagram_media_id'], ['id']), 422, 'Instagram media unavailable.');
        }
    }

    public function store(Request $request): JsonResponse
    {
        $fields = $this->fields($request, true);
        $admin = $request->user()->id;
        $clientId = strtolower($fields['client_id']);
        unset($fields['client_id']);
        $fields += ['currency' => 'AED', 'priority' => 'normal', 'lead_source' => 'manual'];
        ksort($fields);
        $fingerprint = hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
        try {
            return $this->transaction(function () use ($admin, $clientId, $fields, $fingerprint): JsonResponse {
                $existing = CrmLead::where('client_id', $clientId)->first();
                if ($existing) {
                    return $this->replay($existing, $admin, $fingerprint);
                }
                $customer = CrmCustomer::lockForUpdate()->find($fields['crm_customer_id']);
                abort_unless($customer, 422, 'Customer unavailable.');
                abort_if($customer->archived_at, 409, 'Customer is archived.');
                $this->verifyReferences($fields);
                $lead = new CrmLead($fields);
                $lead->crm_customer_id = $customer->id;
                $lead->created_by = $lead->updated_by = $admin;
                $lead->client_id = $clientId;
                $lead->creation_fingerprint = $fingerprint;
                $lead->save();
                $lead->recordStage(null);

                return $this->summary($lead, 201);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->replay(CrmLead::where('client_id', $clientId)->firstOrFail(), $admin, $fingerprint);
        }
    }

    private function replay(CrmLead $lead, int $admin, string $fingerprint): JsonResponse
    {
        abort_if($lead->created_by !== $admin || $lead->creation_fingerprint !== $fingerprint, 409, 'Client ID already used.');

        return $this->summary($lead);
    }

    public function update(Request $request, int $lead): JsonResponse
    {
        $fields = $this->fields($request, false);

        return $this->transaction(function () use ($request, $lead, $fields): JsonResponse {
            $record = CrmLead::lockForUpdate()->findOrFail($lead);
            abort_if($record->archived_at || $record->closed_at, 409, 'Restore or reopen the lead before editing.');
            $this->verifyReferences($fields);
            $record->fill($fields);

            return $this->save($record, $request->user()->id);
        });
    }

    public function stage(Request $request, int $lead): JsonResponse
    {
        return $this->transition($request, $lead, false);
    }

    public function reopen(Request $request, int $lead): JsonResponse
    {
        return $this->transition($request, $lead, true);
    }

    private function transition(Request $request, int $lead, bool $reopen): JsonResponse
    {
        $data = $request->post();
        abort_if(array_diff_key($data, array_flip(['status', 'reason', 'expected_status'])), 422, 'Unsupported transition fields.');
        $input = Validator::make($data, [
            'status' => [$reopen ? 'sometimes' : 'required', 'string', Rule::in($reopen ? CrmLead::OPEN : CrmLead::STAGES)],
            'reason' => 'required_if:status,lost|nullable|string|max:1000',
            'expected_status' => ['sometimes', 'string', Rule::in(CrmLead::STAGES)],
        ])->validate();
        $target = $input['status'] ?? 'new';
        $reason = $input['reason'] ?? null;

        return $this->transaction(function () use ($request, $lead, $input, $target, $reason, $reopen): JsonResponse {
            $record = CrmLead::lockForUpdate()->findOrFail($lead);
            abort_if($record->archived_at, 409, 'Restore the lead first.');
            $previous = $record->status;
            if ($previous === $target) {
                if ($reopen) {
                    $last = DB::table('crm_lead_stage_history')->where('crm_lead_id', $lead)->orderByDesc('id')->first();
                    abort_unless($last && in_array($last->previous_status, ['won', 'lost'], true)
                        && $last->administrator_id === $request->user()->id
                        && ($input['expected_status'] ?? $last->previous_status) === $last->previous_status
                        && ($last->reason === null ? null : Crypt::decryptString($last->reason)) === $reason, 409, 'Only closed leads can be reopened.');
                }
                abort_if($target === 'lost' && $record->lost_reason !== $reason, 409, 'Lead already closed with another reason.');

                return $this->summary($record);
            }
            abort_if(isset($input['expected_status']) && $input['expected_status'] !== $previous, 409, 'Lead status changed.');
            abort_if($reopen !== ($record->closed_at !== null), 409, $reopen ? 'Only closed leads can be reopened.' : 'Reopen the lead first.');
            $record->status = $target;
            $record->closed_at = in_array($target, CrmLead::OPEN, true) ? null : now();
            $record->lost_reason = $target === 'lost' ? $reason : null;
            $response = $this->save($record, $request->user()->id);
            $record->recordStage($previous, $reason);

            return $response;
        });
    }

    public function archive(Request $request, int $lead): JsonResponse
    {
        return $this->setArchive($lead, $request->user()->id, true);
    }

    public function restore(Request $request, int $lead): JsonResponse
    {
        return $this->setArchive($lead, $request->user()->id, false);
    }

    private function setArchive(int $lead, int $admin, bool $archived): JsonResponse
    {
        return $this->transaction(function () use ($lead, $admin, $archived): JsonResponse {
            $record = CrmLead::lockForUpdate()->findOrFail($lead);
            if ($archived === ($record->archived_at !== null)) {
                return $this->summary($record);
            }
            $record->archived_at = $archived ? now() : null;
            $record->archived_by = $archived ? $admin : null;

            return $this->save($record, $admin);
        });
    }

    private function save(CrmLead $record, int $admin): JsonResponse
    {
        $record->updated_by = $admin;
        $record->save();

        return $this->summary($record);
    }

    private function transaction(\Closure $operation): JsonResponse
    {
        try {
            return DB::transaction(function () use ($operation): JsonResponse {
                // SQLite ignores FOR UPDATE, so acquire its writer lock before reading.
                if (DB::getDriverName() === 'sqlite') {
                    DB::update('update crm_leads set id = id where 0 = 1');
                }

                return $operation();
            }, 5);
        } catch (UniqueConstraintViolationException $error) {
            throw $error;
        } catch (QueryException) {
            Log::error('CRM lead write failed.');
            abort(503, 'Lead write unavailable.');
        }
    }
}
