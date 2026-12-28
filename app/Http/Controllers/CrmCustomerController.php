<?php

namespace App\Http\Controllers;

use App\Models\CrmCustomer;
use App\Models\CrmCustomerSource;
use App\Models\InstagramAccount;
use App\Models\InstagramComment;
use App\Models\InstagramContact;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CrmCustomerController extends Controller
{
    private const DIRECTORY = ['id', 'display_name', 'archived_at', 'creation_source', 'created_at'];

    public function index(Request $request): JsonResponse
    {
        return $this->directory($request->query(), false);
    }

    public function search(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);

        return $this->directory($request->json()->all(), true)->header('Cache-Control', 'private, no-store');
    }

    private function directory(array $data, bool $search): JsonResponse
    {
        $input = Validator::make($data, [
            'q' => $search ? 'required|string|max:150' : 'missing',
            'status' => 'sometimes|in:active,archived,all',
            'page' => 'sometimes|integer|min:1|max:10000',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ])->validate();

        $query = CrmCustomer::query();
        match ($input['status'] ?? 'active') {
            'active' => $query->whereNull('archived_at'),
            'archived' => $query->whereNotNull('archived_at'),
            'all' => null,
        };
        if (isset($input['q'])) {
            $term = strtr($input['q'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("lower(display_name) like lower(?) escape '!'", ["%{$term}%"]);
        }
        $page = $query->orderBy('display_name')->orderBy('id')
            ->paginate($input['per_page'] ?? 25, self::DIRECTORY);

        return response()->json(['data' => $page->items(), 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function show(int $customer): JsonResponse
    {
        $record = CrmCustomer::findOrFail($customer);

        return response()->json(['data' => $record->toArray() + [
            'phone' => $record->phone, 'email' => $record->email,
            'sources' => $record->sources()->get(['source_type', 'source_id', 'linked_by', 'created_at']),
        ]]);
    }

    private function profile(Request $request, bool $creating): array
    {
        $input = Validator::make($request->post(), [
            'display_name' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:150', 'not_regex:/[\p{C}]/u'],
            'phone' => ['nullable', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
            'email' => 'nullable|string|max:254|email:rfc',
            'country' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'preferred_language' => ['nullable', 'string', 'max:35', 'regex:/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/D'],
            'client_id' => $creating ? 'required_without:source|missing_with:source|string|uuid' : 'missing',
            'creation_source' => $creating ? 'sometimes|required|missing_with:source|in:manual,whatsapp,telephone,in_store' : 'missing',
            'source' => $creating ? 'sometimes|required|array:source_type,source_id' : 'prohibited',
            'source.source_type' => ['required_with:source', 'string', Rule::in([CrmCustomerSource::CONTACT, CrmCustomerSource::COMMENT])],
            'source.source_id' => 'required_with:source|integer:strict|min:1|max:999999999999999999',
        ])->validate();
        abort_if(! $input, 422, 'Provide customer fields.');

        return $input;
    }

    public function store(Request $request): JsonResponse
    {
        $profile = $this->profile($request, true);
        $source = $profile['source'] ?? null;
        if ($source) {
            unset($profile['source']);

            return $this->write($request, null, $profile, $source);
        }

        $clientId = strtolower($profile['client_id']);
        $creationSource = $profile['creation_source'] ?? 'manual';
        unset($profile['client_id'], $profile['creation_source']);
        $fingerprint = hash('sha256', json_encode([$creationSource, $profile], JSON_THROW_ON_ERROR));
        $record = new CrmCustomer($profile);
        $record->client_id = $clientId;
        $record->creation_fingerprint = $fingerprint;
        $record->creation_source = $creationSource;
        $record->created_by = $record->updated_by = $request->user()->id;

        try {
            DB::transaction(fn () => $record->save(), 5);
        } catch (UniqueConstraintViolationException) {
            $existing = CrmCustomer::where('client_id', $clientId)->firstOrFail();
            abort_if($existing->created_by !== $record->created_by || $existing->creation_fingerprint !== $fingerprint, 409, 'Client ID already used.');

            return $this->summary($existing);
        } catch (QueryException) {
            $this->writeFailed($record->created_by, null);
        }

        return $this->summary($record, 201);
    }

    public function link(Request $request, int $customer): JsonResponse
    {
        $source = Validator::make($request->post(), [
            'source_type' => ['required', 'string', Rule::in([CrmCustomerSource::CONTACT, CrmCustomerSource::COMMENT])],
            'source_id' => 'required|integer:strict|min:1|max:999999999999999999',
        ])->validate();

        return $this->write($request, $customer, [], $source);
    }

    public function update(Request $request, int $customer): JsonResponse
    {
        return $this->write($request, $customer, $this->profile($request, false));
    }

    public function archive(Request $request, int $customer): JsonResponse
    {
        return $this->write($request, $customer, [], null, true);
    }

    public function restore(Request $request, int $customer): JsonResponse
    {
        return $this->write($request, $customer, [], null, false);
    }

    private function write(Request $request, ?int $customer, array $profile, ?array $source = null, ?bool $archive = null): JsonResponse
    {
        $admin = $request->user()->id;
        try {
            return DB::transaction(function () use ($admin, $customer, $profile, $source, $archive): JsonResponse {
                // SQLite ignores FOR UPDATE. Acquire its writer lock before reading any state.
                if (DB::getDriverName() === 'sqlite') {
                    DB::update('update crm_customers set id = id where 0 = 1');
                }
                if ($source) {
                    $this->verifySource($source);
                    $existing = CrmCustomerSource::where($source)->first();
                    if ($existing) {
                        abort_if($customer !== null && $existing->crm_customer_id !== $customer, 409, 'Source already linked.');

                        return $this->summary($existing->customer);
                    }
                }
                $record = $customer ? CrmCustomer::lockForUpdate()->findOrFail($customer) : new CrmCustomer;
                if ($archive !== null) {
                    if ($archive === ($record->archived_at !== null)) {
                        return $this->summary($record);
                    }
                    $record->archived_at = $archive ? now() : null;
                    $record->archived_by = $archive ? $admin : null;
                } else {
                    abort_if($record->archived_at, 409, 'Restore the customer first.');
                    $record->fill($profile);
                }
                if (! $customer) {
                    $record->created_by = $admin;
                    $record->creation_source = $source['source_type'];
                }
                $record->updated_by = $admin;
                $record->save();
                if ($source) {
                    $link = new CrmCustomerSource;
                    $link->forceFill($source + ['linked_by' => $admin]);
                    $record->sources()->save($link);
                }

                return $this->summary($record, $customer ? 200 : 201);
            }, 5);
        } catch (QueryException) {
            $this->writeFailed($admin, $customer);
        }
    }

    private function writeFailed(int $admin, ?int $customer): never
    {
        Log::error('CRM write failed', ['administrator_id' => $admin, 'customer_id' => $customer]);
        abort(503, 'Customer write unavailable.');
    }

    private function summary(CrmCustomer $record, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $record->only(self::DIRECTORY)], $status);
    }

    private function verifySource(array $source): void
    {
        $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->lockForUpdate()->first();
        abort_unless($account && $account->connectionStatus() === 'connected', 404);
        if ($source['source_type'] === CrmCustomerSource::CONTACT) {
            abort_unless($account->inboxReady(), 404);
            $query = InstagramContact::where([
                'instagram_account_id' => $account->id,
                'instagram_user_id' => $account->instagram_user_id,
                'facebook_page_id' => $account->facebook_page_id ?? '',
            ])->whereHas('conversations', fn ($query) => $query->where('scope', $account->inboxScope()));
        } else {
            $query = InstagramComment::owned($account)->where('business', false);
        }
        abort_unless($query->whereKey($source['source_id'])->lockForUpdate()->first(['id']), 404);
    }
}
