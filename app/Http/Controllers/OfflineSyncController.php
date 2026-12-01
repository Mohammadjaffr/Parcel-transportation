<?php

namespace App\Http\Controllers;

use App\Models\App;
use App\Models\Branch;
use App\Models\Broker;
use App\Models\CashCategory;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Office;
use App\Models\OfficeBranch;
use App\Models\OfflineSyncOperation;
use App\Models\Passengers;
use App\Models\PassengerTrip;
use App\Models\Shipment;
use App\Models\ShipmentPackage;
use App\Models\User;
use App\Notifications\AdminManifestCreated;
use App\Notifications\IncomingPackageNotification;
use App\Services\AdminLoggerService;
use App\Services\CashTransactionService;
use App\Services\CustomerTransactionService;
use App\Services\ShipmentStatusService;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class OfflineSyncController extends Controller
{
    /**
     * GET /offline-sync/csrf
     * Lightweight session & CSRF heartbeat endpoint (accessible without auth redirect).
     */
    public function csrf(Request $request): JsonResponse
    {
        return response()->json([
            'ok'            => true,
            'csrf_token'    => csrf_token(),
            'authenticated' => auth()->check(),
            'user_id'       => auth()->id(),
            'server_time'   => now()->toIso8601String(),
        ]);
    }

    /**
     * GET /offline-sync/bootstrap
     * Returns complete branch-scoped reference data & operational snapshot for offline PWA work.
     */
    public function bootstrap(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing(['branch', 'app.branches']);

        $app = $user->app;
        $branch = $user->branch;
        $branchCode = ($branch && !empty($branch->code))
            ? trim($branch->code)
            : ('B' . $user->branch_id);
        $branchName = $branch?->name ?? 'الفرع الرئيسي';

        // 1. Next bond sequence for {branchCode}-{seq}
        $nextBondSeq = $this->calculateNextBondSeq($branchCode);

        // 2. Next package tracking number
        try {
            $nextPackageTracking = ShipmentPackage::generateNextTrackingNumber(
                $user->branch_id,
                null,
                $user->app_id
            );
        } catch (Throwable $e) {
            $nextPackageTracking = "PKG-{$branchCode}-1";
        }

        // 3. Company branding & branch addresses
        $branchAddresses = [];
        if ($app) {
            $branchAddresses = $app->effective_branch_addresses ?? [];
            if (empty($branchAddresses)) {
                $branchAddresses = Branch::withoutGlobalScopes()
                    ->where('app_id', $app->id)
                    ->get(['name', 'address', 'city', 'phone', 'is_main'])
                    ->map(fn ($b) => [
                        'name'    => $b->is_main ? 'المركز الرئيسي' : $b->name,
                        'address' => trim(($b->city ? $b->city . ' - ' : '') . ($b->address ?? '')),
                        'phone'   => $b->phone,
                    ])
                    ->values()
                    ->all();
            }
        }

        $termsAndConditions = ($app && is_array($app->terms_and_conditions))
            ? array_values(array_filter($app->terms_and_conditions))
            : [];

        $meta = [
            'synced_at'             => now()->toIso8601String(),
            'app_id'                => $user->app_id,
            'branch_id'             => $user->branch_id,
            'branch_code'           => $branchCode,
            'branch_name'           => $branchName,
            'branch_phone'          => $branch?->phone,
            'branch_address'        => $branch?->address,
            'next_bond_seq'         => $nextBondSeq,
            'next_package_tracking' => $nextPackageTracking,
            'user'                  => [
                'id'              => $user->id,
                'name'            => $user->name,
                'phone'           => $user->phone,
                'type'            => $user->type,
                'is_branch_admin' => (bool) $user->is_branch_admin,
            ],
            'company'               => [
                'name'                 => $app?->name ?? 'نظام مرسل',
                'phone'                => $app?->phone ?? config('app.company_phone'),
                'logo_url'             => $app?->logo
                    ? asset('storage/' . $app->logo)
                    : asset('assets/image/icon_without_bg.png'),
                'primary_color'        => $app?->color ?? '#f79009',
                'terms_and_conditions' => $termsAndConditions,
                'branch_addresses'     => $branchAddresses,
            ],
        ];

        // 4. Permitted core GET paths for Service Worker precaching
        $precacheUrls = $this->buildPrecacheUrls($user, $app);

        // 5. 3-group destinations matching ShipmentController::getDestinationContext
        $destinations = $this->buildDestinations($user, $app);

        // 6. Reference datasets (tenant-scoped via BelongsToApp global scope)
        $customers = Customer::select('id', 'uuid', 'name', 'phone', 'branch_id')
            ->latest()
            ->limit(3000)
            ->get();

        $drivers = Driver::where('is_banned', false)
            ->select('id', 'name', 'phone', 'vehicle_type')
            ->orderBy('name')
            ->get();

        $officeSelectCols = Schema::hasColumn('offices', 'phone')
            ? ['id', 'name', 'phone']
            : ['id', 'name'];

        $offices = Office::where('is_banned', false)
            ->with('branches:id,office_id,name,phone,address')
            ->get($officeSelectCols)
            ->map(fn (Office $office) => [
                'id'       => $office->id,
                'name'     => $office->name,
                'phone'    => $office->getAttribute('phone') ?? $office->branches->first()?->phone,
                'branches' => $office->branches->values(),
            ])
            ->values();

        $branches = Branch::select('id', 'name', 'code', 'phone', 'address')->get();

        $cashCategories = CashCategory::where('is_active', true)
            ->select('id', 'name', 'type')
            ->orderBy('name')
            ->get();

        $brokers = Broker::select('id', 'name', 'phone')
            ->orderBy('name')
            ->get();

        // 7. Operational datasets for current branch
        $pendingParcels = collect();
        $inTransitIncoming = collect();
        $recentShipments = collect();
        $pendingPassengers = collect();

        if ($user->branch_id) {
            $pendingParcels = Shipment::with([
                'senderCustomer',
                'receiverCustomer',
                'receiverBranch',
                'receiverOfficeBranch.office',
            ])
                ->where('sender_branch_id', $user->branch_id)
                ->where('status', 'pending')
                ->whereNull('shipment_package_id')
                ->where('is_returned', false)
                ->latest()
                ->get()
                ->map(fn (Shipment $s) => $this->mapPendingParcel($s))
                ->values();

            $inTransitIncoming = Shipment::with([
                'senderCustomer',
                'receiverCustomer',
                'senderBranch',
                'senderOfficeBranch.office',
            ])
                ->where('receiver_branch_id', $user->branch_id)
                ->where('status', 'in_transit')
                ->latest()
                ->get()
                ->map(fn (Shipment $s) => [
                    'id'                 => $s->id,
                    'uuid'               => $s->uuid,
                    'bond_number'        => $s->bond_number,
                    'code'               => $s->code,
                    'sender_name'        => $s->senderCustomer?->name ?? '---',
                    'sender_phone'       => $s->senderCustomer?->phone ?? '',
                    'sender_branch_name' => $s->senderBranch?->name
                        ?? $s->senderOfficeBranch?->name
                        ?? '---',
                    'customer_name'      => $s->receiverCustomer?->name ?? '---',
                    'receiver_name'      => $s->receiverCustomer?->name ?? '---',
                    'receiver_phone'     => $s->receiverCustomer?->phone ?? '',
                    'package_type'       => $s->package_type,
                    'parcels_quantity'   => $s->parcels_quantity ?? 1,
                    'total_amount'       => (float) ($s->total_amount ?? 0),
                    'partial_amount'     => (float) ($s->partial_amount ?? 0),
                    'payment_method'     => $s->payment_method,
                    'status'             => $s->status,
                    'created_at'         => $s->created_at?->toIso8601String(),
                ])
                ->values();

            $recentShipments = Shipment::with([
                'senderCustomer',
                'receiverCustomer',
                'senderBranch',
                'receiverBranch',
                'receiverOfficeBranch.office',
                'senderOfficeBranch.office',
            ])
                ->where(function ($q) use ($user) {
                    $q->where('sender_branch_id', $user->branch_id)
                        ->orWhere('receiver_branch_id', $user->branch_id);
                })
                ->where('created_at', '>=', now()->subDays(30))
                ->latest()
                ->limit(250)
                ->get()
                ->map(fn (Shipment $s) => $this->mapRecentShipment($s, (int) $user->branch_id))
                ->values();

            $pendingPassengers = Passengers::with(['broker', 'driver'])
                ->where('branch_id', $user->branch_id)
                ->where('status', 'pending')
                ->latest()
                ->get()
                ->map(fn (Passengers $p) => [
                    'id'                      => $p->id,
                    'uuid'                    => $p->uuid,
                    'date'                    => $p->date?->format('Y-m-d'),
                    'passenger_name'          => $p->passenger_name,
                    'passenger_number'        => $p->passenger_number,
                    'pickup_location'         => $p->pickup_location,
                    'destination'             => $p->destination,
                    'vehicle_type'            => $p->vehicle_type,
                    'count'                   => (int) ($p->count ?? 1),
                    'office_commission'       => (float) ($p->office_commission ?? 0),
                    'other_office_commission' => (float) ($p->other_office_commission ?? 0),
                    'broker_id'               => $p->broker_id,
                    'broker_name'             => $p->broker?->name,
                    'broker_phone'            => $p->broker?->phone,
                    'driver_id'               => $p->driver_id,
                    'driver_name'             => $p->driver?->name,
                    'note'                    => $p->note,
                    'status'                  => $p->status,
                    'created_at'              => $p->created_at?->toIso8601String(),
                ])
                ->values();
        }

        return response()->json([
            'ok'                  => true,
            'meta'                => $meta,
            'precache_urls'       => $precacheUrls,
            'destinations'        => $destinations,
            'customers'           => $customers,
            'drivers'             => $drivers,
            'offices'             => $offices,
            'branches'            => $branches,
            'cash_categories'     => $cashCategories,
            'brokers'             => $brokers,
            'pending_parcels'     => $pendingParcels,
            'in_transit_incoming' => $inTransitIncoming,
            'recent_shipments'    => $recentShipments,
            'pending_passengers'  => $pendingPassengers,
        ]);
    }

    /**
     * POST /offline-sync/batch
     * Processes queued offline operations in sequential FIFO order with strict idempotency
     * and chained client_temp_id -> server_id resolution.
     */
    public function syncBatch(Request $request): JsonResponse
    {
        $request->validate([
            'operations' => ['present', 'array'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->loadMissing(['branch', 'app']);

        $operations = $request->input('operations', []);
        if (empty($operations)) {
            return response()->json([
                'ok'           => true,
                'synced_count' => 0,
                'failed_count' => 0,
                'results'      => [],
            ]);
        }

        // Load historical temp ID mappings for this user so cross-batch references resolve too
        $tempIdMap = $this->loadHistoricalTempIdMap($user->id);

        $results = [];
        $syncedCount = 0;
        $failedCount = 0;

        foreach ($operations as $index => $op) {
            if (!is_array($op)) {
                $failedCount++;
                $results[] = [
                    'operation_uuid' => null,
                    'index'          => $index,
                    'status'         => 'failed',
                    'error'          => 'بنية العملية غير صالحة.',
                ];
                continue;
            }

            $opUuid = trim((string) ($op['operation_uuid'] ?? $op['uuid'] ?? $op['id'] ?? ''));
            $rawPayload = is_array($op['payload'] ?? null)
                ? $op['payload']
                : (is_array($op['data'] ?? null) ? $op['data'] : []);

            $clientTempId = $op['client_temp_id']
                ?? $op['temp_id']
                ?? ($rawPayload['client_temp_id'] ?? $rawPayload['_temp_id'] ?? null);
            $clientTempId = is_string($clientTempId) && trim($clientTempId) !== ''
                ? trim($clientTempId)
                : null;

            $rawAction = trim((string) ($op['action'] ?? 'auto'));
            $rawEndpoint = trim((string) ($op['endpoint'] ?? $op['url'] ?? ''));
            $method = strtoupper(trim((string) ($rawPayload['_method'] ?? $op['method'] ?? 'POST')));

            if ($opUuid === '') {
                $failedCount++;
                $results[] = [
                    'operation_uuid' => null,
                    'client_temp_id' => $clientTempId,
                    'action'         => $rawAction,
                    'status'         => 'failed',
                    'error'          => 'معرف العملية (operation_uuid) مطلوب.',
                ];
                continue;
            }

            // 1. Idempotency Check
            $existing = OfflineSyncOperation::where('user_id', $user->id)
                ->where('operation_uuid', $opUuid)
                ->first();

            if ($existing && $existing->status === 'synced') {
                $cachedPayload = is_array($existing->response_payload) ? $existing->response_payload : [];
                $mappedId = $existing->entity_id ?? ($cachedPayload['server_id'] ?? null);
                $mappedTempKey = $existing->client_temp_id ?? $clientTempId;

                if ($mappedTempKey && $mappedId !== null) {
                    $tempIdMap[$mappedTempKey] = [
                        'server_id'       => $mappedId,
                        'entity_uuid'     => $existing->entity_uuid ?? ($cachedPayload['entity_uuid'] ?? null),
                        'bond_number'     => $cachedPayload['bond_number'] ?? null,
                        'tracking_number' => $cachedPayload['tracking_number'] ?? null,
                    ];
                }

                $results[] = array_merge($cachedPayload, [
                    'operation_uuid' => $opUuid,
                    'client_temp_id' => $mappedTempKey,
                    'action'         => $existing->action,
                    'already_synced' => true,
                    'status'         => 'synced',
                ]);
                $syncedCount++;
                continue;
            }

            // Normalize endpoint & resolve any OFF-* temp IDs in URL path and payload
            $normalizedEndpoint = $this->normalizeEndpointPath($rawEndpoint);
            $resolvedEndpoint = $this->resolveEndpointTempIds($normalizedEndpoint, $tempIdMap);
            $resolvedPayload = $this->resolveTempId($rawPayload, $tempIdMap);
            unset($resolvedPayload['client_temp_id'], $resolvedPayload['_temp_id']);

            $effectiveAction = $this->inferAction($rawAction, $resolvedEndpoint, $method);

            try {
                $outcome = $this->dispatchOperation(
                    $effectiveAction,
                    $resolvedPayload,
                    $resolvedEndpoint,
                    $method,
                    $user,
                    $request,
                    $tempIdMap
                );

                $responsePayload = $outcome['response'] ?? [];
                $entityId = $outcome['entity_id'] ?? ($responsePayload['server_id'] ?? null);
                $entityUuid = $outcome['entity_uuid'] ?? ($responsePayload['entity_uuid'] ?? null);
                $entityType = $outcome['entity_type'] ?? null;

                // Update live tempIdMap immediately for chained operations later in this batch
                if ($clientTempId && $entityId !== null) {
                    $tempIdMap[$clientTempId] = [
                        'server_id'       => $entityId,
                        'entity_uuid'     => $entityUuid,
                        'bond_number'     => $responsePayload['bond_number'] ?? null,
                        'tracking_number' => $responsePayload['tracking_number'] ?? null,
                    ];
                }

                try {
                    OfflineSyncOperation::updateOrCreate(
                        [
                            'user_id'        => $user->id,
                            'operation_uuid' => $opUuid,
                        ],
                        [
                            'app_id'           => $user->app_id,
                            'branch_id'        => $user->branch_id,
                            'client_temp_id'   => $clientTempId,
                            'action'           => $effectiveAction,
                            'entity_type'      => $entityType,
                            'entity_id'        => $entityId,
                            'entity_uuid'      => $entityUuid,
                            'status'           => 'synced',
                            'response_payload' => $responsePayload,
                            'synced_at'        => now(),
                        ]
                    );
                } catch (UniqueConstraintViolationException $dupEx) {
                    $already = OfflineSyncOperation::where('user_id', $user->id)
                        ->where('operation_uuid', $opUuid)
                        ->first();
                    if ($already && is_array($already->response_payload)) {
                        $responsePayload = $already->response_payload;
                    }
                }

                $results[] = array_merge($responsePayload, [
                    'operation_uuid' => $opUuid,
                    'client_temp_id' => $clientTempId,
                    'action'         => $effectiveAction,
                    'already_synced' => false,
                    'status'         => 'synced',
                ]);
                $syncedCount++;
            } catch (ValidationException $ve) {
                $failedCount++;
                $firstError = $ve->validator?->errors()?->first() ?: $ve->getMessage();
                $results[] = [
                    'operation_uuid' => $opUuid,
                    'client_temp_id' => $clientTempId,
                    'action'         => $effectiveAction,
                    'status'         => 'failed',
                    'error'          => $firstError,
                    'errors'         => $ve->errors(),
                ];
            } catch (Throwable $e) {
                Log::warning('[OfflineSync] Operation failed', [
                    'operation_uuid' => $opUuid,
                    'action'         => $effectiveAction,
                    'endpoint'       => $resolvedEndpoint,
                    'user_id'        => $user->id,
                    'error'          => $e->getMessage(),
                ]);
                $failedCount++;
                $results[] = [
                    'operation_uuid' => $opUuid,
                    'client_temp_id' => $clientTempId,
                    'action'         => $effectiveAction,
                    'status'         => 'failed',
                    'error'          => $e->getMessage() ?: 'حدث خطأ غير متوقع أثناء مزامنة العملية.',
                ];
            }
        }

        return response()->json([
            'ok'           => true,
            'synced_count' => $syncedCount,
            'failed_count' => $failedCount,
            'results'      => $results,
        ]);
    }

    // =========================================================================
    // Helper: Temp ID Resolution & Action Inference
    // =========================================================================

    /**
     * Recursively resolves any string starting with 'OFF-' (or 'temp-') using $tempIdMap.
     */
    protected function resolveTempId(mixed $val, array $tempIdMap): mixed
    {
        if (is_array($val)) {
            $resolved = [];
            foreach ($val as $k => $v) {
                $resolved[$k] = $this->resolveTempId($v, $tempIdMap);
            }
            return $resolved;
        }

        if (is_string($val)) {
            $trimmed = trim($val);
            if (
                (str_starts_with($trimmed, 'OFF-') || str_starts_with($trimmed, 'temp-')) &&
                isset($tempIdMap[$trimmed]['server_id'])
            ) {
                return $tempIdMap[$trimmed]['server_id'];
            }
        }

        return $val;
    }

    /**
     * Replaces any OFF-* segments embedded in URL paths (e.g., /shipment/OFF-SHP-123/status).
     */
    protected function resolveEndpointTempIds(string $endpoint, array $tempIdMap): string
    {
        if ($endpoint === '' || empty($tempIdMap)) {
            return $endpoint;
        }

        return (string) preg_replace_callback(
            '/\b((?:OFF|temp)-[A-Za-z0-9\-_]+)\b/',
            function (array $matches) use ($tempIdMap) {
                $key = $matches[1];
                return isset($tempIdMap[$key]['server_id'])
                    ? (string) $tempIdMap[$key]['server_id']
                    : $key;
            },
            $endpoint
        );
    }

    protected function loadHistoricalTempIdMap(int $userId): array
    {
        $map = [];
        $historical = OfflineSyncOperation::where('user_id', $userId)
            ->whereNotNull('client_temp_id')
            ->where('status', 'synced')
            ->orderBy('id')
            ->get(['client_temp_id', 'entity_id', 'entity_uuid', 'response_payload']);

        foreach ($historical as $row) {
            $resp = is_array($row->response_payload) ? $row->response_payload : [];
            $serverId = $row->entity_id ?? ($resp['server_id'] ?? null);
            if ($row->client_temp_id && $serverId !== null) {
                $map[$row->client_temp_id] = [
                    'server_id'       => $serverId,
                    'entity_uuid'     => $row->entity_uuid ?? ($resp['entity_uuid'] ?? null),
                    'bond_number'     => $resp['bond_number'] ?? null,
                    'tracking_number' => $resp['tracking_number'] ?? null,
                ];
            }
        }

        return $map;
    }

    protected function normalizeEndpointPath(string $endpoint): string
    {
        if ($endpoint === '') {
            return '';
        }

        if (str_starts_with($endpoint, 'http://') || str_starts_with($endpoint, 'https://')) {
            $path = parse_url($endpoint, PHP_URL_PATH) ?: '/';
            $query = parse_url($endpoint, PHP_URL_QUERY);
            return $query ? "{$path}?{$query}" : $path;
        }

        return str_starts_with($endpoint, '/') ? $endpoint : '/' . $endpoint;
    }

    protected function inferAction(string $action, string $endpoint, string $method): string
    {
        if ($action !== '' && !in_array($action, ['auto', 'generic.form'], true)) {
            return $action;
        }

        $path = rtrim((string) (parse_url($endpoint, PHP_URL_PATH) ?? ''), '/');
        if ($path === '') {
            $path = '/';
        }

        if ($method === 'POST') {
            if ($path === '/shipment/outgoing/store') {
                return 'shipment.create';
            }
            if ($path === '/shipment/incoming/scan/receive') {
                return 'shipment.scan_receive';
            }
            if ($path === '/shipment/incoming/batch-receive') {
                return 'shipment.batch_receive';
            }
            if (preg_match('#^/shipment/[^/]+/status$#', $path)) {
                return 'shipment.update_status';
            }
            if ($path === '/shipmentpackage/outgoing/store') {
                return 'package.create';
            }
            if (preg_match('#^/shipmentpackage/outgoing/updateStatus/[^/]+$#', $path)) {
                return 'package.update_status';
            }
            if ($path === '/customers' || $path === '/shipments/store-customer') {
                return 'customer.create';
            }
            if (preg_match('#^/customers/[^/]+/add-payment$#', $path)) {
                return 'customer.add_payment';
            }
            if ($path === '/cash-categories') {
                return 'cash_category.create';
            }
            if ($path === '/finance/cash-ledger/store') {
                return 'cash.create';
            }
            if ($path === '/passengers') {
                return 'passenger.create';
            }
            if (preg_match('#^/passengers/[^/]+/status$#', $path)) {
                return 'passenger.update_status';
            }
            if ($path === '/trips') {
                return 'trip.create';
            }
        }

        return 'generic.form';
    }

    protected function dispatchOperation(
        string $action,
        array $payload,
        string $endpoint,
        string $method,
        User $user,
        Request $request,
        array $tempIdMap
    ): array {
        return match ($action) {
            'shipment.create'         => $this->handleShipmentCreate($payload, $user),
            'shipment.scan_receive'   => $this->handleShipmentScanReceive($payload, $user, $tempIdMap),
            'shipment.batch_receive'  => $this->handleShipmentBatchReceive($payload, $user),
            'shipment.update_status'  => $this->handleShipmentUpdateStatus($payload, $endpoint, $user, $tempIdMap),
            'package.create'          => $this->handlePackageCreate($payload, $user, $tempIdMap),
            'package.update_status'   => $this->handlePackageUpdateStatus($payload, $endpoint, $user, $tempIdMap),
            'customer.create'         => $this->handleCustomerCreate($payload, $user),
            'customer.add_payment'    => $this->handleCustomerAddPayment($payload, $endpoint, $user, $tempIdMap),
            'cash_category.create'    => $this->handleCashCategoryCreate($payload, $user),
            'cash.create'             => $this->handleCashCreate($payload, $user),
            'passenger.create'        => $this->handlePassengerCreate($payload, $user),
            'passenger.update_status' => $this->handlePassengerUpdateStatus($payload, $endpoint, $user, $tempIdMap),
            'trip.create'             => $this->handleTripCreate($payload, $user, $tempIdMap),
            default                   => $this->handleGenericSubRequest($endpoint, $method, $payload, $request, $user),
        };
    }

    // =========================================================================
    // Operation Handlers
    // =========================================================================

    /**
     * 1. shipment.create (/shipment/outgoing/store)
     */
    protected function handleShipmentCreate(array $payload, User $user): array
    {
        // Clear unresolved temp customer IDs so name/phone fallback creates/finds the customer cleanly
        if (isset($payload['sender_customer_id']) && $this->isUnresolvedTempToken($payload['sender_customer_id'])) {
            $payload['sender_customer_id'] = null;
        }
        if (isset($payload['receiver_customer_id']) && $this->isUnresolvedTempToken($payload['receiver_customer_id'])) {
            $payload['receiver_customer_id'] = null;
        }

        // Support destination_key (e.g. internal_2, trusted_4_9, untrusted_3_7) if office_id was omitted
        if (empty($payload['office_id']) && !empty($payload['destination_key'])) {
            $keyParts = explode('_', (string) $payload['destination_key']);
            $destType = $keyParts[0] ?? '';
            if ($destType === 'internal' && isset($keyParts[1])) {
                $payload['office_id'] = 'internal_' . $user->app_id;
                $payload['receiver_branch_id'] = (int) $keyParts[1];
            } elseif (in_array($destType, ['trusted', 'untrusted'], true) && isset($keyParts[1], $keyParts[2])) {
                $payload['office_id'] = $destType . '_' . (int) $keyParts[1];
                $payload['receiver_branch_id'] = (int) $keyParts[2];
            }
        }

        // Normalize boolean fields from form strings ("1", "0", "on", "true", "false")
        if (array_key_exists('show_other_fee_in_receipt', $payload)) {
            $payload['show_other_fee_in_receipt'] = $this->toBool($payload['show_other_fee_in_receipt']);
        }
        $isPriceAgreed = array_key_exists('is_price_agreed', $payload)
            ? $this->toBool($payload['is_price_agreed'])
            : true;
        $payload['is_price_agreed'] = $isPriceAgreed;

        if (isset($payload['payment_method']) && $payload['payment_method'] === '') {
            $payload['payment_method'] = null;
        }

        // Check client UUID idempotency if already persisted
        $clientUuid = (!empty($payload['uuid']) && Str::isUuid((string) $payload['uuid']))
            ? (string) $payload['uuid']
            : null;

        if ($clientUuid) {
            $existingByUuid = Shipment::withoutGlobalScopes()
                ->where('uuid', $clientUuid)
                ->where('sender_branch_id', $user->branch_id)
                ->first();
            if ($existingByUuid) {
                return [
                    'entity_type' => Shipment::class,
                    'entity_id'   => $existingByUuid->id,
                    'entity_uuid' => $existingByUuid->uuid,
                    'response'    => [
                        'server_id'   => $existingByUuid->id,
                        'entity_uuid' => $existingByUuid->uuid,
                        'bond_number' => $existingByUuid->bond_number,
                        'receipt_url' => route('receipt.generate', ['type' => 'sender', 'id' => $existingByUuid->uuid]),
                        'message'     => "تمت مزامنة الطرد بنجاح ({$existingByUuid->bond_number})",
                    ],
                ];
            }
        }

        $rules = [
            'office_id'                 => 'nullable|string',
            'receiver_branch_id'        => 'nullable|integer',
            'sender_customer_id'        => 'nullable|exists:customers,id',
            'sender_name'               => 'nullable|string|max:255',
            'sender_phone'              => 'nullable|string|max:30',
            'receiver_customer_id'      => 'nullable|exists:customers,id',
            'receiver_name'             => 'nullable|string|max:255',
            'receiver_phone'            => 'nullable|string|max:30',
            'package_type'              => 'nullable|string|max:255',
            'parcels_quantity'          => 'nullable|integer|min:0',
            'weight'                    => 'nullable|numeric|min:0',
            'no_gallons_honey'          => 'nullable|numeric|min:0',
            'no_honey_jars'             => 'nullable|numeric|min:0',
            'package_fee'               => 'nullable|numeric|min:0',
            'package_commission_rate'   => 'nullable|numeric|min:0|max:100',
            'honey_fee'                 => 'nullable|numeric|min:0',
            'honey_commission_rate'     => 'nullable|numeric|min:0|max:100',
            'other_fee'                 => 'nullable|numeric|min:0',
            'other_fee_description'     => 'nullable|string|max:255',
            'show_other_fee_in_receipt' => 'nullable|boolean',
            'payment_method'            => 'nullable|in:prepaid,cod,partial_payment,customer_credit',
            'partial_amount'            => 'nullable|numeric|min:0',
            'is_price_agreed'           => 'nullable|boolean',
            'notes'                     => 'nullable|string',
        ];

        $validator = Validator::make($payload, $rules);

        $validator->after(function ($validator) use ($payload, $user) {
            if (($payload['payment_method'] ?? null) === 'partial_payment') {
                $total = ((float) ($payload['package_fee'] ?? 0)) + ((float) ($payload['honey_fee'] ?? 0));
                $partial = (float) ($payload['partial_amount'] ?? 0);
                if ($total > 0 && $partial >= $total) {
                    $validator->errors()->add(
                        'partial_amount',
                        'المبلغ المدفوع جزئياً يجب أن يكون أقل من الإجمالي (' . $total . ' ريال).'
                    );
                }
            }

            if (!empty($payload['office_id']) && !empty($payload['receiver_branch_id'])) {
                $officeId = (string) $payload['office_id'];
                $branchId = (int) $payload['receiver_branch_id'];
                $officeParts = explode('_', $officeId);
                $officeType = $officeParts[0] ?? '';
                $targetId = isset($officeParts[1]) ? (int) $officeParts[1] : 0;

                if ($officeType === 'internal') {
                    if ($targetId !== (int) $user->app_id) {
                        $validator->errors()->add('office_id', 'المكتب الداخلي المحدد غير صالح.');
                    }
                    if ($branchId === (int) $user->branch_id) {
                        $validator->errors()->add('receiver_branch_id', 'لا يمكن اختيار نفس فرع الإرسال كفرع استلام.');
                    }
                    $branchExists = Branch::withoutGlobalScopes()
                        ->where('app_id', $user->app_id)
                        ->where('id', $branchId)
                        ->exists();
                    if (!$branchExists) {
                        $validator->errors()->add('receiver_branch_id', 'الفرع الداخلي المختار غير موجود.');
                    }
                } elseif ($officeType === 'trusted') {
                    $app = $user->app;
                    $isTrusted = $app && (
                        $app->sentConnections()->where('receiver_app_id', $targetId)->where('status', 'accepted')->exists()
                        || $app->receivedConnections()->where('sender_app_id', $targetId)->where('status', 'accepted')->exists()
                    );
                    if (!$isTrusted) {
                        $validator->errors()->add('office_id', 'المكتب الموثوق المختار غير مرتبط أو غير معتمد.');
                    }
                    $trustedBranchExists = Branch::withoutGlobalScopes()
                        ->where('app_id', $targetId)
                        ->where('id', $branchId)
                        ->exists();
                    if (!$trustedBranchExists) {
                        $validator->errors()->add('receiver_branch_id', 'فرع المكتب الموثوق المختار غير موجود.');
                    }
                } elseif ($officeType === 'untrusted') {
                    $office = Office::withoutGlobalScopes()
                        ->where('app_id', $user->app_id)
                        ->find($targetId);
                    if (!$office) {
                        $validator->errors()->add('office_id', 'المكتب الخارجي المختار غير صالح.');
                    } else {
                        $officeBranchExists = OfficeBranch::where('office_id', $targetId)
                            ->where('id', $branchId)
                            ->exists();
                        if (!$officeBranchExists) {
                            $validator->errors()->add('receiver_branch_id', 'فرع المكتب الخارجي المختار غير صالح.');
                        }
                    }
                } else {
                    $validator->errors()->add('office_id', 'نوع الوجهة المحددة غير معروف.');
                }
            }
        });

        $data = $validator->validate();

        $shipment = DB::transaction(function () use ($data, $payload, $user, $clientUuid, $isPriceAgreed) {
            $senderBranchId = $user->branch_id;

            $officeIdParts = explode('_', $data['office_id'] ?? '');
            $officeType = $officeIdParts[0] ?? null;

            $finalReceiverBranchId = null;
            $finalReceiverOfficeBranchId = null;

            if ($officeType === 'untrusted') {
                $finalReceiverOfficeBranchId = isset($data['receiver_branch_id']) ? (int) $data['receiver_branch_id'] : null;
            } elseif (!empty($officeType)) {
                $finalReceiverBranchId = isset($data['receiver_branch_id']) ? (int) $data['receiver_branch_id'] : null;
            } elseif (!empty($payload['receiver_office_branch_id'])) {
                $finalReceiverOfficeBranchId = (int) $payload['receiver_office_branch_id'];
            } elseif (!empty($data['receiver_branch_id'])) {
                $finalReceiverBranchId = (int) $data['receiver_branch_id'];
            }

            // 1. Resolve/create Sender Customer
            $senderCustomerId = $this->resolveOrCreateShipmentCustomer(
                $data['sender_customer_id'] ?? null,
                $data['sender_name'] ?? null,
                $data['sender_phone'] ?? null,
                $user
            );

            // 2. Resolve/create Receiver Customer
            $receiverCustomerId = $this->resolveOrCreateShipmentCustomer(
                $data['receiver_customer_id'] ?? null,
                $data['receiver_name'] ?? null,
                $data['receiver_phone'] ?? null,
                $user
            );

            $paymentMethod = $data['payment_method'] ?? null;

            // Always strip any OFF-* or temp-* bond_number so Shipment::boot() assigns true sequential {BRANCH}-{SEQ}
            $attrs = [
                'sender_branch_id'          => $senderBranchId,
                'receiver_branch_id'        => $finalReceiverBranchId,
                'receiver_office_branch_id' => $finalReceiverOfficeBranchId,
                'sender_customer_id'        => $senderCustomerId,
                'receiver_customer_id'      => $receiverCustomerId,
                'package_type'              => $data['package_type'] ?? null,
                'parcels_quantity'          => $data['parcels_quantity'] ?? 1,
                'weight'                    => $data['weight'] ?? null,
                'package_fee'               => $data['package_fee'] ?? 0,
                'package_commission_rate'   => $data['package_commission_rate'] ?? 0,
                'other_fee'                 => $data['other_fee'] ?? null,
                'other_fee_description'     => $data['other_fee_description'] ?? null,
                'show_other_fee_in_receipt' => (bool) ($data['show_other_fee_in_receipt'] ?? false),
                'no_gallons_honey'          => $data['no_gallons_honey'] ?? null,
                'no_honey_jars'             => $data['no_honey_jars'] ?? null,
                'honey_fee'                 => $data['honey_fee'] ?? 0,
                'honey_commission_rate'     => $data['honey_commission_rate'] ?? 0,
                'is_price_agreed'           => $isPriceAgreed,
                'payment_method'            => $paymentMethod,
                'partial_amount'            => ($paymentMethod === 'partial_payment') ? ($data['partial_amount'] ?? 0) : 0,
                'notes'                     => $data['notes'] ?? null,
                'created_by'                => $user->id,
                'status'                    => 'pending',
                'customer_debt_status'      => ($paymentMethod === 'customer_credit') ? 'pending' : null,
            ];

            if ($clientUuid) {
                $attrs['uuid'] = $clientUuid;
            }

            if (!empty($payload['code']) && !$this->isUnresolvedTempToken($payload['code'])) {
                $attrs['code'] = (string) $payload['code'];
            }

            $createdShipment = Shipment::create($attrs);

            if (!empty($createdShipment->payment_method)) {
                (new CustomerTransactionService())->recordInitialShipment($createdShipment);
            }

            return $createdShipment;
        });

        return [
            'entity_type' => Shipment::class,
            'entity_id'   => $shipment->id,
            'entity_uuid' => $shipment->uuid,
            'response'    => [
                'server_id'   => $shipment->id,
                'entity_uuid' => $shipment->uuid,
                'bond_number' => $shipment->bond_number,
                'receipt_url' => route('receipt.generate', ['type' => 'sender', 'id' => $shipment->uuid]),
                'message'     => "تمت مزامنة الطرد بنجاح ({$shipment->bond_number})",
            ],
        ];
    }

    /**
     * 2. shipment.scan_receive (/shipment/incoming/scan/receive)
     */
    protected function handleShipmentScanReceive(array $payload, User $user, array $tempIdMap): array
    {
        $rawBond = trim((string) ($payload['bond_number'] ?? ''));
        if ($rawBond !== '' && isset($tempIdMap[$rawBond]['bond_number'])) {
            $rawBond = (string) $tempIdMap[$rawBond]['bond_number'];
        }
        $bondNumber = mb_strtoupper($rawBond);
        $idOrUuid = $payload['id'] ?? $payload['shipment_id'] ?? $payload['uuid'] ?? null;

        if ($bondNumber === '' && empty($idOrUuid)) {
            throw ValidationException::withMessages([
                'bond_number' => ['يرجى مسح باركود سند الشحنة.'],
            ]);
        }

        return DB::transaction(function () use ($bondNumber, $idOrUuid, $user) {
            $query = Shipment::where('receiver_branch_id', $user->branch_id)->lockForUpdate();

            if ($bondNumber !== '') {
                $query->where('bond_number', $bondNumber);
            } elseif (is_numeric($idOrUuid)) {
                $query->where('id', (int) $idOrUuid);
            } else {
                $query->where('uuid', (string) $idOrUuid);
            }

            $shipment = $query->first();

            if (!$shipment) {
                throw new Exception('السند غير موجود أو أن هذه الشحنة ليست موجهة إلى فرعك.');
            }

            // Idempotent success if already received or delivered
            if (in_array($shipment->status, ['received_at_branch', 'delivered'], true)) {
                return [
                    'entity_type' => Shipment::class,
                    'entity_id'   => $shipment->id,
                    'entity_uuid' => $shipment->uuid,
                    'response'    => [
                        'server_id'        => $shipment->id,
                        'entity_uuid'      => $shipment->uuid,
                        'bond_number'      => $shipment->bond_number,
                        'already_received' => true,
                        'message'          => "الشحنة مستلمة مسبقاً في الفرع ({$shipment->bond_number})",
                    ],
                ];
            }

            if (in_array($shipment->status, ['cancelled', 'returned'], true)) {
                throw new Exception('لا يمكن استلام هذه الشحنة لأن حالتها الحالية منتهية.');
            }

            $shipment->update(['status' => 'received_at_branch']);

            $this->runShipmentStatusSideEffects($shipment, 'received_at_branch', $user);

            try {
                AdminLoggerService::log(
                    'barcode_receive',
                    'Shipment',
                    $shipment->id,
                    "استلام شحنة بالباركود #{$shipment->bond_number}"
                );
            } catch (Throwable $logEx) {
                Log::warning('[OfflineSync] AdminLogger failed: ' . $logEx->getMessage());
            }

            return [
                'entity_type' => Shipment::class,
                'entity_id'   => $shipment->id,
                'entity_uuid' => $shipment->uuid,
                'response'    => [
                    'server_id'   => $shipment->id,
                    'entity_uuid' => $shipment->uuid,
                    'bond_number' => $shipment->bond_number,
                    'message'     => "تم استلام الشحنة في الفرع بنجاح ({$shipment->bond_number})",
                ],
            ];
        });
    }

    /**
     * 3. shipment.batch_receive (/shipment/incoming/batch-receive)
     */
    protected function handleShipmentBatchReceive(array $payload, User $user): array
    {
        $rawIds = $this->normalizeIdList($payload['parcel_ids'] ?? $payload['shipment_ids'] ?? []);
        if (empty($rawIds)) {
            throw ValidationException::withMessages([
                'parcel_ids' => ['يرجى تحديد طرد واحد على الأقل للاستلام.'],
            ]);
        }

        $resolvedIds = $this->resolveModelIds($rawIds, Shipment::class);
        if (empty($resolvedIds)) {
            throw new Exception('لم يتم العثور على الطرود المحددة للاستلام.');
        }

        return DB::transaction(function () use ($resolvedIds, $user) {
            $matched = Shipment::whereIn('id', $resolvedIds)
                ->where('receiver_branch_id', $user->branch_id)
                ->lockForUpdate()
                ->get();

            if ($matched->isEmpty()) {
                throw new Exception('لم يتم العثور على طرود موجهة لفرعكم ضمن القائمة المحددة.');
            }

            $receivedCount = 0;
            foreach ($matched as $shipment) {
                if (in_array($shipment->status, ['received_at_branch', 'delivered'], true)) {
                    continue;
                }
                if (in_array($shipment->status, ['cancelled', 'returned'], true)) {
                    continue;
                }

                $shipment->update(['status' => 'received_at_branch']);
                $this->runShipmentStatusSideEffects($shipment, 'received_at_branch', $user);

                try {
                    AdminLoggerService::log(
                        'batch_receive',
                        'Shipment',
                        $shipment->id,
                        "استلام طرد بالمستودع #{$shipment->bond_number}"
                    );
                } catch (Throwable $logEx) {
                    Log::warning('[OfflineSync] AdminLogger failed: ' . $logEx->getMessage());
                }

                $receivedCount++;
            }

            return [
                'entity_type' => Shipment::class,
                'entity_id'   => $matched->first()->id,
                'entity_uuid' => $matched->first()->uuid,
                'response'    => [
                    'count'   => $receivedCount,
                    'message' => $receivedCount > 0
                        ? "تم استلام ({$receivedCount}) طرد وتحديث حالتها إلى بالمستودع بنجاح"
                        : 'جميع الطرود المحددة مستلمة مسبقاً في الفرع.',
                ],
            ];
        });
    }

    /**
     * 4. shipment.update_status (/shipment/{id}/status)
     */
    protected function handleShipmentUpdateStatus(
        array $payload,
        string $endpoint,
        User $user,
        array $tempIdMap
    ): array {
        $rawId = $payload['id']
            ?? $payload['shipment_id']
            ?? $this->extractPathParam($endpoint, '#^/shipment/([^/]+)/status$#');
        $resolvedId = $this->resolveTempId($rawId, $tempIdMap);

        if ($this->isUnresolvedTempToken($resolvedId) || empty($resolvedId)) {
            throw new Exception('تعذر تحديد الطرد المطلوب تحديث حالته.');
        }

        $validated = Validator::make($payload, [
            'status' => 'required|string|in:pending,in_transit,received_at_branch,out_for_delivery,delivered,cancelled,returned',
        ])->validate();

        return DB::transaction(function () use ($resolvedId, $validated, $user) {
            $shipment = $this->findShipmentByIdentifier($resolvedId);
            if (!$shipment) {
                throw new Exception('الطرد غير موجود في النظام.');
            }

            $oldStatus = $shipment->status;
            $newStatus = $validated['status'];

            if ($oldStatus === $newStatus) {
                return [
                    'entity_type' => Shipment::class,
                    'entity_id'   => $shipment->id,
                    'entity_uuid' => $shipment->uuid,
                    'response'    => [
                        'server_id'   => $shipment->id,
                        'entity_uuid' => $shipment->uuid,
                        'bond_number' => $shipment->bond_number,
                        'status'      => $shipment->status,
                        'message'     => "حالة الطرد محدثة مسبقاً ({$shipment->bond_number})",
                    ],
                ];
            }

            $validTransitions = [
                'pending'            => ['in_transit', 'cancelled', 'returned'],
                'in_transit'         => ['received_at_branch', 'delivered', 'returned'],
                'received_at_branch' => ['out_for_delivery', 'delivered', 'returned'],
                'out_for_delivery'   => ['delivered', 'returned'],
            ];

            if (!isset($validTransitions[$oldStatus]) || !in_array($newStatus, $validTransitions[$oldStatus], true)) {
                throw new Exception("عفواً، لا يمكن تحويل الطرد من حالة ({$oldStatus}) إلى ({$newStatus}).");
            }

            $transactionService = new CustomerTransactionService();
            $statusService = new ShipmentStatusService();

            if ($newStatus === 'returned') {
                if ($oldStatus === 'in_transit' && !$shipment->is_returned) {
                    $packageId = $shipment->shipment_package_id;
                    $packageForCommission = $packageId ? ShipmentPackage::find($packageId) : null;

                    $shipment->update([
                        'status'              => 'pending',
                        'shipment_package_id' => null,
                    ]);
                    $statusService->checkAndClosePackage($packageId);

                    if ($packageForCommission) {
                        app(CashTransactionService::class)->adjustPackageCommission($packageForCommission);
                    }
                    $newStatus = 'pending';
                } elseif (!$shipment->is_returned) {
                    $packageId = $shipment->shipment_package_id;
                    $packageForCommission = $packageId ? ShipmentPackage::find($packageId) : null;

                    $shipment->update([
                        'is_returned'         => true,
                        'status'              => 'pending',
                        'shipment_package_id' => null,
                    ]);
                    $statusService->checkAndClosePackage($packageId);

                    if ($packageForCommission) {
                        app(CashTransactionService::class)->adjustPackageCommission($packageForCommission);
                    }
                    $newStatus = 'pending';
                } else {
                    $shipment->update(['status' => 'returned']);
                    $transactionService->cancelTransactions($shipment);
                }
            } else {
                $shipment->update(['status' => $newStatus]);
                if ($newStatus === 'delivered' && $oldStatus !== 'delivered') {
                    $transactionService->recordDelivery($shipment);
                }
            }

            $this->runShipmentStatusSideEffects($shipment, $newStatus, $user);

            return [
                'entity_type' => Shipment::class,
                'entity_id'   => $shipment->id,
                'entity_uuid' => $shipment->uuid,
                'response'    => [
                    'server_id'   => $shipment->id,
                    'entity_uuid' => $shipment->uuid,
                    'bond_number' => $shipment->bond_number,
                    'status'      => $shipment->status,
                    'message'     => "تم تحديث حالة الطرد ({$shipment->bond_number}) بنجاح",
                ],
            ];
        });
    }

    /**
     * 5. package.create (/shipmentpackage/outgoing/store)
     */
    protected function handlePackageCreate(array $payload, User $user, array $tempIdMap): array
    {
        $rawParcelIds = $this->normalizeIdList($payload['parcel_ids'] ?? []);
        if (empty($rawParcelIds)) {
            throw ValidationException::withMessages([
                'parcel_ids' => ['يرجى اختيار طرد واحد على الأقل لإنشاء الإرسالية.'],
            ]);
        }

        // Resolve any OFF-SHP-* temp IDs or UUIDs
        $resolvedParcelIds = [];
        foreach ($rawParcelIds as $pid) {
            $mapped = $this->resolveTempId($pid, $tempIdMap);
            if ($this->isUnresolvedTempToken($mapped)) {
                throw new Exception("تعذر ربط الطرد المؤقت ({$mapped}) بالإرسالية؛ تأكد من مزامنة الطرد أولاً.");
            }
            if (is_numeric($mapped)) {
                $resolvedParcelIds[] = (int) $mapped;
            } elseif (is_string($mapped) && Str::isUuid($mapped)) {
                $foundId = Shipment::withoutGlobalScopes()->where('uuid', $mapped)->value('id');
                if ($foundId) {
                    $resolvedParcelIds[] = (int) $foundId;
                }
            }
        }
        $resolvedParcelIds = array_values(array_unique($resolvedParcelIds));

        if (empty($resolvedParcelIds)) {
            throw ValidationException::withMessages([
                'parcel_ids' => ['الطرود المحددة للإرسالية غير موجودة في النظام.'],
            ]);
        }

        if (isset($payload['driver_id']) && $this->isUnresolvedTempToken($payload['driver_id'])) {
            $payload['driver_id'] = null;
        }

        $clientUuid = (!empty($payload['uuid']) && Str::isUuid((string) $payload['uuid']))
            ? (string) $payload['uuid']
            : null;

        if ($clientUuid) {
            $existingPkg = ShipmentPackage::withoutGlobalScopes()->where('uuid', $clientUuid)->first();
            if ($existingPkg) {
                return [
                    'entity_type' => ShipmentPackage::class,
                    'entity_id'   => $existingPkg->id,
                    'entity_uuid' => $existingPkg->uuid,
                    'response'    => [
                        'server_id'       => $existingPkg->id,
                        'entity_uuid'     => $existingPkg->uuid,
                        'tracking_number' => $existingPkg->tracking_number,
                        'receipt_url'     => route('receipt.generate', ['type' => 'ShipmentDetection', 'id' => $existingPkg->uuid]),
                        'message'         => "تمت مزامنة الإرسالية ({$existingPkg->tracking_number})",
                    ],
                ];
            }
        }

        Validator::make(
            array_merge($payload, ['parcel_ids' => $resolvedParcelIds]),
            [
                'parcel_ids'   => 'required|array|min:1',
                'parcel_ids.*' => 'exists:shipments,id',
                'driver_id'    => 'nullable|exists:drivers,id',
                'driver_phone' => 'required_without:driver_id|nullable|string|max:30',
                'driver_name'  => 'required_without:driver_id|nullable|string|max:100',
            ]
        )->validate();

        $package = DB::transaction(function () use ($payload, $resolvedParcelIds, $user, $clientUuid) {
            $driverId = !empty($payload['driver_id']) ? (int) $payload['driver_id'] : null;
            $vehicleType = $payload['driver_vehicle_type'] ?? $payload['vehicle_type'] ?? null;

            if ($driverId) {
                $selectedDriver = Driver::withoutGlobalScopes()->find($driverId);
                if ($selectedDriver && $selectedDriver->is_banned) {
                    throw new Exception('السائق المحدد محظور في النظام ولا يمكن تعيينه للشحنة.');
                }
                if ($selectedDriver && empty($selectedDriver->vehicle_type) && !empty($vehicleType)) {
                    $selectedDriver->update(['vehicle_type' => $vehicleType]);
                }
            } elseif (!empty($payload['driver_phone'])) {
                $driverPhone = trim((string) $payload['driver_phone']);
                $existingDriver = Driver::withoutGlobalScopes()
                    ->where('phone', $driverPhone)
                    ->where('app_id', $user->app_id)
                    ->first();

                if ($existingDriver && $existingDriver->is_banned) {
                    throw new Exception('هذا السائق محظور في النظام ولا يمكن اختياره.');
                }

                $driver = Driver::withoutGlobalScopes()->firstOrCreate(
                    [
                        'phone'  => $driverPhone,
                        'app_id' => $user->app_id,
                    ],
                    [
                        'name'         => $payload['driver_name'] ?? ('سائق ' . $driverPhone),
                        'vehicle_type' => $vehicleType,
                        'branch_id'    => $user->branch_id,
                        'created_by'   => $user->id,
                    ]
                );
                $driverId = $driver->id;
            }

            $pkgAttrs = [
                'app_id'           => $user->app_id,
                'created_by'       => $user->id,
                'sender_branch_id' => $user->branch_id,
                'driver_id'        => $driverId,
                'notes'            => $payload['notes'] ?? null,
            ];

            if ($clientUuid) {
                $pkgAttrs['uuid'] = $clientUuid;
            }

            // Strip any OFF-* or temp-* tracking_number so ShipmentPackage::boot() generates sequential PKG-{BRANCH}-{SEQ}
            $rawTracking = trim((string) ($payload['tracking_number'] ?? ''));
            if (
                $rawTracking !== '' &&
                !str_starts_with($rawTracking, 'OFF-') &&
                !str_starts_with($rawTracking, 'temp-') &&
                !ShipmentPackage::withoutGlobalScopes()
                    ->where('app_id', $user->app_id)
                    ->where('tracking_number', $rawTracking)
                    ->exists()
            ) {
                $pkgAttrs['tracking_number'] = $rawTracking;
            }

            $createdPackage = ShipmentPackage::create($pkgAttrs);

            Shipment::whereIn('id', $resolvedParcelIds)->update([
                'shipment_package_id' => $createdPackage->id,
            ]);

            return $createdPackage;
        });

        try {
            $admins = User::where('app_id', $user->app_id)->where('type', 'admin')->get();
            if ($admins->isNotEmpty()) {
                $package->load(['creator', 'senderBranch', 'driver']);
                Notification::send($admins, new AdminManifestCreated($package));
            }
        } catch (Throwable $notifyEx) {
            Log::warning('[OfflineSync] AdminManifestCreated notification error: ' . $notifyEx->getMessage());
        }

        return [
            'entity_type' => ShipmentPackage::class,
            'entity_id'   => $package->id,
            'entity_uuid' => $package->uuid,
            'response'    => [
                'server_id'       => $package->id,
                'entity_uuid'     => $package->uuid,
                'tracking_number' => $package->tracking_number,
                'receipt_url'     => route('receipt.generate', ['type' => 'ShipmentDetection', 'id' => $package->uuid]),
                'message'         => "تمت مزامنة الإرسالية ({$package->tracking_number})",
            ],
        ];
    }

    /**
     * 6. package.update_status (/shipmentpackage/outgoing/updateStatus/{id})
     */
    protected function handlePackageUpdateStatus(
        array $payload,
        string $endpoint,
        User $user,
        array $tempIdMap
    ): array {
        $rawId = $payload['id']
            ?? $payload['package_id']
            ?? $this->extractPathParam($endpoint, '#^/shipmentpackage/outgoing/updateStatus/([^/]+)$#');
        $resolvedId = $this->resolveTempId($rawId, $tempIdMap);

        if ($this->isUnresolvedTempToken($resolvedId) || empty($resolvedId)) {
            throw new Exception('تعذر تحديد الإرسالية المطلوب تحديث حالتها.');
        }

        $validated = Validator::make($payload, [
            'status' => 'required|string|in:pending,in_transit,delivered,returned,received_at_branch',
        ])->validate();

        $package = is_numeric($resolvedId)
            ? ShipmentPackage::find((int) $resolvedId)
            : ShipmentPackage::where('uuid', (string) $resolvedId)->first();

        if (!$package) {
            throw new Exception('الإرسالية غير موجودة في النظام.');
        }

        $newStatus = $validated['status'];
        $currentStatus = $package->status;

        if ($currentStatus === $newStatus) {
            return [
                'entity_type' => ShipmentPackage::class,
                'entity_id'   => $package->id,
                'entity_uuid' => $package->uuid,
                'response'    => [
                    'server_id'       => $package->id,
                    'entity_uuid'     => $package->uuid,
                    'tracking_number' => $package->tracking_number,
                    'status'          => $package->status,
                    'message'         => "حالة الإرسالية محدثة مسبقاً ({$package->tracking_number})",
                ],
            ];
        }

        $allowedTransitions = [
            'pending'    => ['in_transit', 'returned'],
            'in_transit' => ['delivered', 'returned', 'pending'],
        ];

        if (
            !isset($allowedTransitions[$currentStatus]) ||
            !in_array($newStatus, $allowedTransitions[$currentStatus], true)
        ) {
            throw new Exception('لا يمكن تغيير حالة الإرسالية من الحالة الحالية إلى الحالة المطلوبة.');
        }

        if ($newStatus === 'in_transit') {
            $shipmentsCount = Shipment::where('shipment_package_id', $package->id)->count();
            if ($shipmentsCount === 0) {
                throw new Exception('لا يمكن تحويل الإرسالية إلى "في الطريق" وهي فارغة.');
            }
        }

        if (in_array($newStatus, ['delivered', 'received_at_branch'], true)) {
            $unreceivedShipments = Shipment::where('shipment_package_id', $package->id)
                ->whereNotIn('status', ['received_at_branch', 'delivered', 'returned'])
                ->count();
            if ($unreceivedShipments > 0) {
                throw new Exception("لا يمكن إغلاق الإرسالية يدوياً؛ يوجد ({$unreceivedShipments}) طرود لم تستلمها الفروع بعد.");
            }
        }

        $message = DB::transaction(function () use ($package, $newStatus, $currentStatus, $user) {
            $package->update(['status' => $newStatus]);

            if ($newStatus === 'returned') {
                Shipment::where('shipment_package_id', $package->id)->update([
                    'status'              => 'pending',
                    'shipment_package_id' => null,
                ]);

                $appId = $package->app_id ?? $user->app_id;
                if ($appId) {
                    CashTransaction::withoutGlobalScopes()
                        ->where('app_id', $appId)
                        ->where('source_type', ShipmentPackage::class)
                        ->where('source_id', $package->id)
                        ->where('type', 'income')
                        ->where('notes', 'like', '%عمولة الحمولة%')
                        ->delete();
                }

                return 'تم إلغاء الرحلة وإرجاع جميع الطرود إلى قائمة الانتظار.';
            }

            if ($newStatus === 'pending' && $currentStatus === 'in_transit') {
                Shipment::where('shipment_package_id', $package->id)->update([
                    'status'              => 'pending',
                    'shipment_package_id' => null,
                ]);

                return 'تم إرجاع الإرسالية إلى المكتب، وإعادة جميع الطرود إلى حالة قيد الانتظار.';
            }

            if ($newStatus === 'in_transit') {
                $package->shipments()->each(function (Shipment $shipment) {
                    $shipment->update(['status' => 'in_transit']);
                });

                app(CashTransactionService::class)->recordPackageCommission($package);
            }

            return 'تم تحديث حالة الإرسالية بنجاح.';
        });

        if ($newStatus === 'in_transit') {
            try {
                $shipmentsGroupedByBranch = Shipment::select('receiver_branch_id', DB::raw('count(*) as total'))
                    ->where('shipment_package_id', $package->id)
                    ->whereNotNull('receiver_branch_id')
                    ->groupBy('receiver_branch_id')
                    ->get();

                foreach ($shipmentsGroupedByBranch as $group) {
                    $branchUsers = User::where('branch_id', $group->receiver_branch_id)->get();
                    if ($branchUsers->isNotEmpty()) {
                        Notification::send(
                            $branchUsers,
                            new IncomingPackageNotification($package->tracking_number, $group->total)
                        );
                    }
                }
            } catch (Throwable $notifyEx) {
                Log::warning('[OfflineSync] IncomingPackageNotification error: ' . $notifyEx->getMessage());
            }
        }

        return [
            'entity_type' => ShipmentPackage::class,
            'entity_id'   => $package->id,
            'entity_uuid' => $package->uuid,
            'response'    => [
                'server_id'       => $package->id,
                'entity_uuid'     => $package->uuid,
                'tracking_number' => $package->tracking_number,
                'status'          => $package->status,
                'message'         => $message,
            ],
        ];
    }

    /**
     * 7. customer.create (/customers)
     */
    protected function handleCustomerCreate(array $payload, User $user): array
    {
        if (isset($payload['phone']) && is_string($payload['phone'])) {
            $payload['phone'] = trim(str_replace(' ', '', $payload['phone']));
        }

        $validated = Validator::make($payload, [
            'name'  => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
        ], [
            'name.required' => 'اسم العميل مطلوب.',
        ])->validate();

        $clientUuid = (!empty($payload['uuid']) && Str::isUuid((string) $payload['uuid']))
            ? (string) $payload['uuid']
            : null;

        $phone = !empty($validated['phone']) ? $validated['phone'] : null;
        $name = trim($validated['name']);

        $customer = DB::transaction(function () use ($user, $name, $phone, $clientUuid) {
            if ($clientUuid) {
                $byUuid = Customer::withoutGlobalScopes()
                    ->where('app_id', $user->app_id)
                    ->where('uuid', $clientUuid)
                    ->first();
                if ($byUuid) {
                    return $byUuid;
                }
            }

            if ($phone !== null) {
                $existing = Customer::withoutGlobalScopes()
                    ->where('app_id', $user->app_id)
                    ->where('phone', $phone)
                    ->first();

                if ($existing) {
                    if ($name !== '' && $existing->name !== $name) {
                        $existing->update(['name' => $name]);
                    }
                    return $existing;
                }
            }

            $attrs = [
                'name'       => $name,
                'phone'      => $phone,
                'app_id'     => $user->app_id,
                'branch_id'  => $user->branch_id,
                'created_by' => $user->id,
            ];
            if ($clientUuid) {
                $attrs['uuid'] = $clientUuid;
            }

            return Customer::create($attrs);
        });

        return [
            'entity_type' => Customer::class,
            'entity_id'   => $customer->id,
            'entity_uuid' => $customer->uuid,
            'response'    => [
                'server_id'   => $customer->id,
                'entity_uuid' => $customer->uuid,
                'name'        => $customer->name,
                'phone'       => $customer->phone,
                'message'     => "تمت مزامنة العميل ({$customer->name})",
            ],
        ];
    }

    /**
     * 8. customer.add_payment (/customers/{id}/add-payment)
     */
    protected function handleCustomerAddPayment(
        array $payload,
        string $endpoint,
        User $user,
        array $tempIdMap
    ): array {
        $rawId = $payload['customer_id']
            ?? $payload['id']
            ?? $this->extractPathParam($endpoint, '#^/customers/([^/]+)/add-payment$#');
        $resolvedId = $this->resolveTempId($rawId, $tempIdMap);

        if ($this->isUnresolvedTempToken($resolvedId) || empty($resolvedId)) {
            throw new Exception('تعذر تحديد العميل لتسجيل العملية المالية.');
        }

        $validated = Validator::make($payload, [
            'amount'             => 'required|numeric|min:0.01',
            'notes'              => 'nullable|string|max:255',
            'transaction_action' => 'required|in:pay_debt,withdraw_balance',
        ])->validate();

        $customer = Customer::withoutGlobalScopes()
            ->where('app_id', $user->app_id)
            ->where(function ($q) use ($resolvedId) {
                if (is_numeric($resolvedId)) {
                    $q->where('id', (int) $resolvedId);
                } else {
                    $q->where('uuid', (string) $resolvedId);
                }
            })
            ->first();

        if (!$customer) {
            throw new Exception('العميل المحدد غير موجود.');
        }

        $trx = DB::transaction(function () use ($customer, $validated) {
            $service = new CustomerTransactionService();
            if ($validated['transaction_action'] === 'pay_debt') {
                return $service->addPayment($customer, (float) $validated['amount'], $validated['notes'] ?? null);
            }
            return $service->withdrawBalance($customer, (float) $validated['amount'], $validated['notes'] ?? null);
        });

        $msg = $validated['transaction_action'] === 'pay_debt'
            ? "تم تسجيل سداد مديونية للعميل ({$customer->name})"
            : "تم تسجيل صرف رصيد للعميل ({$customer->name})";

        return [
            'entity_type' => get_class($trx),
            'entity_id'   => $trx->id,
            'entity_uuid' => null,
            'response'    => [
                'server_id'   => $trx->id,
                'customer_id' => $customer->id,
                'message'     => $msg,
            ],
        ];
    }

    /**
     * 9. cash_category.create (/cash-categories)
     */
    protected function handleCashCategoryCreate(array $payload, User $user): array
    {
        $validated = Validator::make($payload, [
            'name'      => 'required|string|max:100',
            'type'      => 'required|in:income,expense',
            'is_active' => 'nullable|boolean',
        ], [
            'name.required' => 'يرجى إدخال اسم الفئة.',
            'type.required' => 'نوع الحركة المالية مطلوب.',
        ])->validate();

        $cat = CashCategory::withoutGlobalScopes()->firstOrCreate(
            [
                'app_id' => $user->app_id,
                'name'   => trim($validated['name']),
                'type'   => $validated['type'],
            ],
            [
                'is_active' => array_key_exists('is_active', $payload)
                    ? $this->toBool($payload['is_active'])
                    : true,
            ]
        );

        return [
            'entity_type' => CashCategory::class,
            'entity_id'   => $cat->id,
            'entity_uuid' => null,
            'response'    => [
                'server_id' => $cat->id,
                'name'      => $cat->name,
                'type'      => $cat->type,
                'message'   => "تمت مزامنة فئة الصندوق ({$cat->name})",
            ],
        ];
    }

    /**
     * 10. cash.create (/finance/cash-ledger/store)
     */
    protected function handleCashCreate(array $payload, User $user): array
    {
        if (isset($payload['driver_id']) && $this->isUnresolvedTempToken($payload['driver_id'])) {
            $payload['driver_id'] = null;
        }
        if (isset($payload['cash_category_id']) && $this->isUnresolvedTempToken($payload['cash_category_id'])) {
            throw new Exception('تعذر تحديد التصنيف المالي المؤقت؛ يرجى مزامنة الفئة أولاً.');
        }

        if (empty($payload['payment_method'])) {
            $payload['payment_method'] = 'cash';
        }
        if (empty($payload['transaction_date'])) {
            $payload['transaction_date'] = now()->toDateString();
        }

        $validated = Validator::make($payload, [
            'type'             => 'required|in:income,expense',
            'cash_category_id' => 'required|exists:cash_categories,id',
            'driver_id'        => 'nullable|exists:drivers,id',
            'amount'           => 'required|numeric|min:0.01',
            'payment_method'   => 'required|in:cash,bank_transfer',
            'transaction_date' => 'required|date',
            'reference_number' => 'nullable|string|max:100',
            'notes'            => 'nullable|string|max:1000',
        ])->validate();

        $category = CashCategory::withoutGlobalScopes()
            ->where('app_id', $user->app_id)
            ->find($validated['cash_category_id']);

        if (!$category) {
            throw new Exception('التصنيف المالي المحدد غير موجود.');
        }
        if ($category->type !== $validated['type']) {
            throw new Exception('التصنيف المختار لا يطابق نوع السند المحدد (وارد / منصرف).');
        }

        $branchId = ($user->type === 'admin' && !empty($payload['branch_id']) && is_numeric($payload['branch_id']))
            ? (int) $payload['branch_id']
            : $user->branch_id;

        $trxData = [
            'app_id'           => $user->app_id,
            'branch_id'        => $branchId,
            'user_id'          => $user->id,
            'cash_category_id' => (int) $validated['cash_category_id'],
            'driver_id'        => !empty($validated['driver_id']) ? (int) $validated['driver_id'] : null,
            'amount'           => (float) $validated['amount'],
            'payment_method'   => $validated['payment_method'],
            'transaction_date' => $validated['transaction_date'],
            'reference_number' => $validated['reference_number'] ?? null,
            'notes'            => $validated['notes'] ?? null,
        ];

        $cashService = app(CashTransactionService::class);
        $trx = $validated['type'] === 'income'
            ? $cashService->recordIncome($trxData)
            : $cashService->recordExpense($trxData);

        return [
            'entity_type' => CashTransaction::class,
            'entity_id'   => $trx->id,
            'entity_uuid' => null,
            'response'    => [
                'server_id'      => $trx->id,
                'receipt_number' => $trx->receipt_number,
                'receipt_url'    => route('cash.ledger.receipt', $trx->id),
                'message'        => "تمت مزامنة السند المالي ({$trx->receipt_number})",
            ],
        ];
    }

    /**
     * 11. passenger.create (/passengers)
     */
    protected function handlePassengerCreate(array $payload, User $user): array
    {
        if (isset($payload['broker_id']) && $this->isUnresolvedTempToken($payload['broker_id'])) {
            $payload['broker_id'] = null;
        }
        if (isset($payload['driver_id']) && $this->isUnresolvedTempToken($payload['driver_id'])) {
            $payload['driver_id'] = null;
        }
        if (empty($payload['date'])) {
            $payload['date'] = now()->toDateString();
        }
        if (empty($payload['count'])) {
            $payload['count'] = 1;
        }

        // If broker_id is provided without broker_name, hydrate broker_name
        if (!empty($payload['broker_id']) && empty($payload['broker_name'])) {
            $existingBroker = Broker::withoutGlobalScopes()->find($payload['broker_id']);
            if ($existingBroker) {
                $payload['broker_name'] = $existingBroker->name;
            }
        }

        $clientUuid = (!empty($payload['uuid']) && Str::isUuid((string) $payload['uuid']))
            ? (string) $payload['uuid']
            : null;

        if ($clientUuid) {
            $existingPassenger = Passengers::where('uuid', $clientUuid)->first();
            if ($existingPassenger) {
                return [
                    'entity_type' => Passengers::class,
                    'entity_id'   => $existingPassenger->id,
                    'entity_uuid' => $existingPassenger->uuid,
                    'response'    => [
                        'server_id'   => $existingPassenger->id,
                        'entity_uuid' => $existingPassenger->uuid,
                        'message'     => 'تمت مزامنة حجز الراكب',
                    ],
                ];
            }
        }

        $validated = Validator::make($payload, [
            'date'                    => 'required|date',
            'pickup_location'         => 'required|string|max:255',
            'destination'             => 'nullable|string|max:255',
            'passenger_name'          => 'nullable|string|max:255',
            'passenger_number'        => 'required|string|max:255',
            'broker_id'               => 'nullable|exists:brokers,id',
            'broker_name'             => 'required_without:broker_id|nullable|string|max:255',
            'broker_phone'            => 'nullable|string|max:25',
            'vehicle_type'            => 'nullable|string|max:255',
            'count'                   => 'required|integer|min:1',
            'office_commission'       => 'nullable|numeric|min:0|max:99999999.99',
            'other_office_commission' => 'nullable|numeric|min:0|max:99999999.99',
            'note'                    => 'nullable|string',
        ])->validate();

        $passenger = DB::transaction(function () use ($validated, $user, $clientUuid) {
            $brokerId = $validated['broker_id'] ?? null;
            $brokerPhone = !empty($validated['broker_phone'])
                ? $this->normalizePhone($validated['broker_phone'])
                : null;

            if (empty($brokerId) && !empty($validated['broker_name'])) {
                $broker = Broker::withoutGlobalScopes()->firstOrCreate(
                    [
                        'name'   => trim($validated['broker_name']),
                        'app_id' => $user->app_id,
                    ],
                    [
                        'phone' => $brokerPhone,
                    ]
                );

                if ($brokerPhone && $broker->phone !== $brokerPhone) {
                    $broker->update(['phone' => $brokerPhone]);
                }

                $brokerId = $broker->id;
            } elseif (!empty($brokerId) && $brokerPhone) {
                $broker = Broker::withoutGlobalScopes()->find($brokerId);
                if ($broker && $broker->phone !== $brokerPhone) {
                    $broker->update(['phone' => $brokerPhone]);
                }
            }

            $attrs = [
                'date'                    => $validated['date'],
                'pickup_location'         => $validated['pickup_location'],
                'destination'             => $validated['destination'] ?? null,
                'passenger_name'          => $validated['passenger_name'] ?? null,
                'passenger_number'        => $this->normalizePhone($validated['passenger_number']) ?? $validated['passenger_number'],
                'broker_id'               => $brokerId,
                'vehicle_type'            => $validated['vehicle_type'] ?? null,
                'count'                   => (int) $validated['count'],
                'office_commission'       => $validated['office_commission'] ?? 0,
                'other_office_commission' => $validated['other_office_commission'] ?? 0,
                'branch_id'               => $user->branch_id,
                'status'                  => 'pending',
                'note'                    => $validated['note'] ?? null,
            ];

            if ($clientUuid) {
                $attrs['uuid'] = $clientUuid;
            }

            return Passengers::create($attrs);
        });

        return [
            'entity_type' => Passengers::class,
            'entity_id'   => $passenger->id,
            'entity_uuid' => $passenger->uuid,
            'response'    => [
                'server_id'   => $passenger->id,
                'entity_uuid' => $passenger->uuid,
                'receipt_url' => route('receipt.generate', ['type' => 'passenger', 'id' => $passenger->uuid]),
                'message'     => 'تمت مزامنة حجز الراكب',
            ],
        ];
    }

    /**
     * 12. passenger.update_status (/passengers/{id}/status)
     */
    protected function handlePassengerUpdateStatus(
        array $payload,
        string $endpoint,
        User $user,
        array $tempIdMap
    ): array {
        $rawId = $payload['id']
            ?? $payload['passenger_id']
            ?? $this->extractPathParam($endpoint, '#^/passengers/([^/]+)/status$#');
        $resolvedId = $this->resolveTempId($rawId, $tempIdMap);

        if ($this->isUnresolvedTempToken($resolvedId) || empty($resolvedId)) {
            throw new Exception('تعذر تحديد حجز الراكب المطلوب تحديث حالته.');
        }

        $validated = Validator::make($payload, [
            'status'        => 'required|string|in:pending,confirmed,completed,cancel',
            'note'          => 'nullable|string|max:1000',
            'cancel_reason' => 'nullable|string|max:1000',
            'broker_phone'  => 'nullable|string|max:25',
        ])->validate();

        $passenger = is_numeric($resolvedId)
            ? Passengers::find((int) $resolvedId)
            : Passengers::where('uuid', (string) $resolvedId)->first();

        if (!$passenger) {
            throw new Exception('حجز الراكب غير موجود في النظام.');
        }

        $oldStatus = $passenger->status;
        $newStatus = $validated['status'];

        if ($oldStatus === 'completed' && !$this->toBool($payload['allow_completed_cancel'] ?? false)) {
            throw new Exception('لا يمكنك تحديث حالة الراكب المكتمل رحلته.');
        }

        DB::transaction(function () use ($passenger, $validated, $payload, $oldStatus, $newStatus, $user) {
            $updateData = ['status' => $newStatus];

            if ($newStatus === 'cancel') {
                $updateData['trip_id'] = null;
                if (array_key_exists('cancel_reason', $payload)) {
                    $updateData['cancel_reason'] = $validated['cancel_reason'] ?? null;
                }
            } else {
                if ($oldStatus === 'cancel' || $this->toBool($payload['is_rebook'] ?? false)) {
                    $updateData['cancel_reason'] = null;
                }
                if (array_key_exists('note', $payload)) {
                    $updateData['note'] = $validated['note'] ?? null;
                }
            }

            if (!empty($validated['broker_phone'])) {
                $cleanBrokerPhone = $this->normalizePhone($validated['broker_phone']);
                if ($passenger->broker) {
                    $passenger->broker->update(['phone' => $cleanBrokerPhone]);
                } elseif ($cleanBrokerPhone) {
                    $broker = Broker::withoutGlobalScopes()->firstOrCreate(
                        ['name' => 'وسيط', 'app_id' => $user->app_id],
                        ['phone' => $cleanBrokerPhone]
                    );
                    $updateData['broker_id'] = $broker->id;
                }
            }

            $passenger->update($updateData);
        });

        return [
            'entity_type' => Passengers::class,
            'entity_id'   => $passenger->id,
            'entity_uuid' => $passenger->uuid,
            'response'    => [
                'server_id'   => $passenger->id,
                'entity_uuid' => $passenger->uuid,
                'status'      => $passenger->status,
                'message'     => 'تم تحديث حالة الراكب بنجاح',
            ],
        ];
    }

    /**
     * 13. trip.create (/trips)
     */
    protected function handleTripCreate(array $payload, User $user, array $tempIdMap): array
    {
        $rawPassengerIds = $this->normalizeIdList($payload['passenger_ids'] ?? []);
        if (empty($rawPassengerIds)) {
            throw ValidationException::withMessages([
                'passenger_ids' => ['يجب اختيار راكب واحد على الأقل للرحلة.'],
            ]);
        }

        $resolvedPassengerIds = [];
        foreach ($rawPassengerIds as $pid) {
            $mapped = $this->resolveTempId($pid, $tempIdMap);
            if ($this->isUnresolvedTempToken($mapped)) {
                throw new Exception("تعذر ربط الراكب المؤقت ({$mapped}) بالرحلة؛ تأكد من مزامنة الراكب أولاً.");
            }
            if (is_numeric($mapped)) {
                $resolvedPassengerIds[] = (int) $mapped;
            } elseif (is_string($mapped) && Str::isUuid($mapped)) {
                $foundId = Passengers::where('uuid', $mapped)->value('id');
                if ($foundId) {
                    $resolvedPassengerIds[] = (int) $foundId;
                }
            }
        }
        $resolvedPassengerIds = array_values(array_unique($resolvedPassengerIds));

        if (empty($resolvedPassengerIds)) {
            throw ValidationException::withMessages([
                'passenger_ids' => ['الركاب المحددون للرحلة غير موجودين في النظام.'],
            ]);
        }

        if (isset($payload['driver_id']) && $this->isUnresolvedTempToken($payload['driver_id'])) {
            $payload['driver_id'] = null;
        }

        $clientUuid = (!empty($payload['uuid']) && Str::isUuid((string) $payload['uuid']))
            ? (string) $payload['uuid']
            : null;

        if ($clientUuid) {
            $existingTrip = PassengerTrip::where('uuid', $clientUuid)->first();
            if ($existingTrip) {
                return [
                    'entity_type' => PassengerTrip::class,
                    'entity_id'   => $existingTrip->id,
                    'entity_uuid' => $existingTrip->uuid,
                    'response'    => [
                        'server_id'   => $existingTrip->id,
                        'entity_uuid' => $existingTrip->uuid,
                        'receipt_url' => route('receipt.generate', ['type' => 'trip', 'id' => $existingTrip->uuid]),
                        'message'     => 'تمت مزامنة رحلة الركاب',
                    ],
                ];
            }
        }

        Validator::make(
            array_merge($payload, ['passenger_ids' => $resolvedPassengerIds]),
            [
                'driver_id'           => 'nullable|exists:drivers,id',
                'driver_phone'        => 'required_without:driver_id|nullable|string',
                'driver_name'         => 'required_without:driver_id|nullable|string',
                'driver_vehicle_type' => 'nullable|string|max:100',
                'passenger_ids'       => 'required|array|min:1',
            ]
        )->validate();

        $trip = DB::transaction(function () use ($payload, $resolvedPassengerIds, $user, $clientUuid) {
            $driverId = !empty($payload['driver_id']) ? (int) $payload['driver_id'] : null;
            $vehicleType = $payload['driver_vehicle_type'] ?? $payload['vehicle_type'] ?? null;

            if ($driverId) {
                $selectedDriver = Driver::withoutGlobalScopes()->find($driverId);
                if ($selectedDriver && $selectedDriver->is_banned) {
                    throw new Exception('السائق المحدد محظور ولا يمكن تعيينه لرحلة جديدة.');
                }
                if ($selectedDriver && !$selectedDriver->vehicle_type && !empty($vehicleType)) {
                    $selectedDriver->update(['vehicle_type' => $vehicleType]);
                }
            } else {
                $driverId = $this->resolveTripDriver(
                    $payload['driver_phone'] ?? null,
                    $payload['driver_name'] ?? null,
                    $vehicleType,
                    $user
                );
            }

            $branchId = $user->branch_id;
            if (!$branchId && !empty($resolvedPassengerIds)) {
                $branchId = Passengers::find($resolvedPassengerIds[0])?->branch_id;
            }

            $appId = $user->app_id
                ?: ($branchId ? Branch::withoutGlobalScopes()->find($branchId)?->app_id : null)
                ?: (App::first()?->id ?? 1);

            $tripAttrs = [
                'app_id'     => $appId,
                'branch_id'  => $branchId,
                'created_by' => $user->id,
                'driver_id'  => $driverId,
            ];
            if ($clientUuid) {
                $tripAttrs['uuid'] = $clientUuid;
            }

            $createdTrip = PassengerTrip::create($tripAttrs);

            $passengers = Passengers::whereIn('id', $resolvedPassengerIds)->get();
            foreach ($passengers as $passenger) {
                $passenger->update([
                    'trip_id' => $createdTrip->id,
                    'status'  => 'completed',
                ]);
            }

            app(CashTransactionService::class)->recordTripCommission($createdTrip);

            return $createdTrip;
        });

        return [
            'entity_type' => PassengerTrip::class,
            'entity_id'   => $trip->id,
            'entity_uuid' => $trip->uuid,
            'response'    => [
                'server_id'   => $trip->id,
                'entity_uuid' => $trip->uuid,
                'receipt_url' => route('receipt.generate', ['type' => 'trip', 'id' => $trip->uuid]),
                'message'     => 'تمت مزامنة رحلة الركاب',
            ],
        ];
    }

    /**
     * 14. Fallback (generic.form or any other web endpoint)
     * Executes an internal sub-request with session & CSRF bound cleanly.
     */
    protected function handleGenericSubRequest(
        string $endpoint,
        string $method,
        array $resolvedPayload,
        Request $request,
        User $user
    ): array {
        if ($endpoint === '' || !str_starts_with($endpoint, '/')) {
            throw new Exception('مسار العملية غير صالح للمزامنة.');
        }

        $cleanPath = rtrim((string) (parse_url($endpoint, PHP_URL_PATH) ?? ''), '/');
        if ($cleanPath === '/offline-sync/batch') {
            throw new Exception('لا يمكن استدعاء مسار المزامنة الدفعية بشكل متداخل.');
        }

        $csrfToken = $request->hasSession() ? $request->session()->token() : csrf_token();
        $actualMethod = strtoupper((string) ($resolvedPayload['_method'] ?? $method ?: 'POST'));
        $resolvedPayload['_token'] = $csrfToken;

        // Persist outer session state before sub-request so StartSession sees authenticated user & CSRF token
        if ($request->hasSession()) {
            $request->session()->save();
        }

        $subRequest = Request::create(
            $endpoint,
            $actualMethod,
            $resolvedPayload,
            $request->cookies->all(),
            [],
            $request->server->all()
        );

        $subRequest->headers->set('X-CSRF-TOKEN', $csrfToken);
        $subRequest->headers->set('Referer', url('/dashboard'));
        if ($request->hasSession()) {
            $subRequest->setLaravelSession($request->session());
        }
        $subRequest->setUserResolver(fn () => $user);

        try {
            $subResponse = app()->handle($subRequest);
        } finally {
            // Always restore outer request instance in container
            app()->instance('request', $request);
            Facade::clearResolvedInstance('request');
        }

        $statusCode = $subResponse->getStatusCode();
        $subSession = $subRequest->hasSession()
            ? $subRequest->session()
            : ($request->hasSession() ? $request->session() : null);

        // If JSON response returned directly by controller
        if ($subResponse instanceof JsonResponse) {
            $jsonData = $subResponse->getData(true) ?? [];
            if ($statusCode >= 400 || ($jsonData['success'] ?? true) === false) {
                $errMsg = $jsonData['message']
                    ?? (isset($jsonData['errors']) && is_array($jsonData['errors'])
                        ? collect($jsonData['errors'])->flatten()->first()
                        : null)
                    ?? "فشلت العملية برمز استجابة ({$statusCode}).";
                throw new Exception((string) $errMsg);
            }

            return [
                'entity_type' => null,
                'entity_id'   => $jsonData['id'] ?? $jsonData['server_id'] ?? null,
                'entity_uuid' => $jsonData['uuid'] ?? null,
                'response'    => [
                    'server_id' => $jsonData['id'] ?? $jsonData['server_id'] ?? null,
                    'message'   => $jsonData['message'] ?? 'تمت مزامنة العملية بنجاح.',
                ],
            ];
        }

        // Check session validation errors bag or WebResponseClass flashed error messages
        if ($subSession) {
            $errorsBag = $subSession->get('errors');
            if ($errorsBag && method_exists($errorsBag, 'any') && $errorsBag->any()) {
                $firstErr = $errorsBag->first();
                $this->clearSubRequestFlash($subSession);
                throw new Exception($firstErr ?: 'فشل التحقق من صحة البيانات المدخلة.');
            }

            $flashedErrorMsg = $subSession->get('error_message');
            $flashedErrorRaw = $subSession->get('error');
            if (is_string($flashedErrorMsg) && $flashedErrorMsg !== '') {
                $this->clearSubRequestFlash($subSession);
                throw new Exception($flashedErrorMsg);
            }
            if (is_string($flashedErrorRaw) && $flashedErrorRaw !== '') {
                $this->clearSubRequestFlash($subSession);
                throw new Exception($flashedErrorRaw);
            }
        }

        if ($statusCode >= 400) {
            if ($subSession) {
                $this->clearSubRequestFlash($subSession);
            }
            throw new Exception("فشلت العملية برمز استجابة ({$statusCode}).");
        }

        $successMessage = 'تمت مزامنة العملية بنجاح.';
        if ($subSession) {
            $flashedSuccess = $subSession->get('success_message') ?? $subSession->get('success');
            if (is_string($flashedSuccess) && $flashedSuccess !== '') {
                $successMessage = $flashedSuccess;
            }
            $this->clearSubRequestFlash($subSession);
        }

        return [
            'entity_type' => null,
            'entity_id'   => null,
            'entity_uuid' => null,
            'response'    => [
                'message' => $successMessage,
            ],
        ];
    }

    // =========================================================================
    // Internal Domain Helpers
    // =========================================================================

    protected function calculateNextBondSeq(string $branchCode): int
    {
        $bondPrefix = $branchCode . '-';

        try {
            $lastShipment = Shipment::withoutGlobalScopes()
                ->where('bond_number', 'LIKE', $bondPrefix . '%')
                ->orderByRaw('CAST(SUBSTRING_INDEX(bond_number, "-", -1) AS UNSIGNED) DESC')
                ->first(['bond_number']);

            if ($lastShipment && !empty($lastShipment->bond_number)) {
                $parts = explode('-', $lastShipment->bond_number);
                return ((int) end($parts)) + 1;
            }
            return 1;
        } catch (Throwable $e) {
            // Portable fallback for non-MySQL drivers (e.g. SQLite tests)
            $existingBonds = Shipment::withoutGlobalScopes()
                ->where('bond_number', 'LIKE', $bondPrefix . '%')
                ->pluck('bond_number');

            $maxSeq = 0;
            foreach ($existingBonds as $bn) {
                $parts = explode('-', (string) $bn);
                $seq = (int) end($parts);
                if ($seq > $maxSeq) {
                    $maxSeq = $seq;
                }
            }
            return $maxSeq + 1;
        }
    }

    protected function buildPrecacheUrls(User $user, ?App $app): array
    {
        $urls = ['/dashboard'];

        if ($user->type === 'super_admin') {
            return $urls;
        }

        $canService = function (string $slug) use ($app): bool {
            if (!$app) {
                return false;
            }
            try {
                return (bool) $app->hasService($slug);
            } catch (Throwable $e) {
                return false;
            }
        };

        if ($canService('Shipment_Out')) {
            $urls[] = '/shipment/outgoing';
            $urls[] = '/shipment/outgoing/create';
        }

        if ($canService('Shipment_In')) {
            $urls[] = '/shipment/incoming';
            $urls[] = '/shipment/incoming/scan';
        }

        if ($canService('Package_Out')) {
            $urls[] = '/shipmentpackage/outgoing/index';
            $urls[] = '/shipmentpackage/outgoing/create';
        }

        if ($canService('Package_In')) {
            $urls[] = '/shipmentpackage/incoming/index';
            $urls[] = '/shipmentpackage/incoming/create';
        }

        if ($canService('Customers')) {
            $urls[] = '/customers';
        }

        if ($canService('Drivers')) {
            $urls[] = '/drivers';
        }

        $urls[] = '/offices';

        if ($canService('Passengers')) {
            $urls[] = '/passengers';
            $urls[] = '/trips';
            $urls[] = '/trips/create';
        }

        $urls[] = '/finance/cash-ledger';
        $urls[] = '/cash-categories';

        return array_values(array_unique($urls));
    }

    protected function buildDestinations(User $user, ?App $app): array
    {
        if (!$app) {
            return [];
        }

        $destinations = [];

        // 1. Internal branches (excluding current sender branch)
        $myBranches = Branch::withoutGlobalScopes()
            ->where('app_id', $app->id)
            ->when($user->branch_id, fn ($q) => $q->where('id', '!=', $user->branch_id))
            ->get();

        foreach ($myBranches as $branch) {
            $destinations[] = [
                'key'       => 'internal_' . $branch->id,
                'office_id' => 'internal_' . $app->id,
                'branch_id' => (int) $branch->id,
                'name'      => $branch->name,
                'group'     => 'فروعنا الداخلية',
                'type'      => 'internal',
            ];
        }

        // 2. Connected trusted offices (accepted App connections)
        $sentAccepted = $app->sentConnections()->where('status', 'accepted')->pluck('receiver_app_id');
        $receivedAccepted = $app->receivedConnections()->where('status', 'accepted')->pluck('sender_app_id');
        $connectedAppIds = $sentAccepted->merge($receivedAccepted)->unique()->values();

        if ($connectedAppIds->isNotEmpty()) {
            $trustedApps = App::whereIn('id', $connectedAppIds)
                ->with(['branches' => fn ($q) => $q->withoutGlobalScopes()])
                ->get();

            foreach ($trustedApps as $tApp) {
                foreach ($tApp->branches as $tBranch) {
                    $destinations[] = [
                        'key'       => 'trusted_' . $tApp->id . '_' . $tBranch->id,
                        'office_id' => 'trusted_' . $tApp->id,
                        'branch_id' => (int) $tBranch->id,
                        'name'      => $tApp->name . ' - ' . $tBranch->name . ' (مكتب موثوق)',
                        'group'     => 'المكاتب الموثوقة (' . $tApp->name . ')',
                        'type'      => 'trusted',
                    ];
                }
            }
        }

        // 3. External untrusted offices
        $untrustedOffices = Office::withoutGlobalScopes()
            ->where('app_id', $app->id)
            ->where('is_banned', false)
            ->with('branches')
            ->get();

        foreach ($untrustedOffices as $uOffice) {
            foreach ($uOffice->branches as $uBranch) {
                $displayName = $uOffice->name;
                if ($uBranch->name && $uBranch->name !== $uOffice->name) {
                    $displayName .= ' - ' . $uBranch->name;
                }
                $displayName .= ' (مكتب خارجي)';

                $destinations[] = [
                    'key'       => 'untrusted_' . $uOffice->id . '_' . $uBranch->id,
                    'office_id' => 'untrusted_' . $uOffice->id,
                    'branch_id' => (int) $uBranch->id,
                    'name'      => $displayName,
                    'group'     => 'المكاتب الخارجية (' . $uOffice->name . ')',
                    'type'      => 'untrusted',
                ];
            }
        }

        return $destinations;
    }

    protected function mapPendingParcel(Shipment $s): array
    {
        $branchName = $s->receiverBranch?->name;
        if (!$branchName && $s->receiverOfficeBranch) {
            $officeName = $s->receiverOfficeBranch->office?->name;
            $branchName = $officeName
                ? ($officeName . ' - ' . $s->receiverOfficeBranch->name)
                : $s->receiverOfficeBranch->name;
        }

        return [
            'id'                        => $s->id,
            'uuid'                      => $s->uuid,
            'bond_number'               => $s->bond_number,
            'code'                      => $s->code,
            'weight'                    => $s->weight,
            'package_type'              => $s->package_type,
            'parcels_quantity'          => $s->parcels_quantity ?? 1,
            'total_amount'              => (float) ($s->total_amount ?? 0),
            'partial_amount'            => (float) ($s->partial_amount ?? 0),
            'payment_method'            => $s->payment_method,
            'is_price_agreed'           => (bool) ($s->is_price_agreed ?? true),
            'sender_name'               => $s->senderCustomer?->name ?? '---',
            'sender_phone'              => $s->senderCustomer?->phone ?? '',
            'customer_name'             => $s->receiverCustomer?->name ?? '---',
            'receiver_name'             => $s->receiverCustomer?->name ?? '---',
            'receiver_phone'            => $s->receiverCustomer?->phone ?? '',
            'branch_name'               => $branchName ?? 'غير محدد',
            'receiver_branch_id'        => $s->receiver_branch_id,
            'receiver_office_branch_id' => $s->receiver_office_branch_id,
            'notes'                     => $s->notes,
            'created_at'                => $s->created_at?->toIso8601String(),
        ];
    }

    protected function mapRecentShipment(Shipment $s, int $currentBranchId): array
    {
        $base = $this->mapPendingParcel($s);

        return array_merge($base, [
            'direction'                 => ((int) $s->sender_branch_id === $currentBranchId) ? 'outgoing' : 'incoming',
            'status'                    => $s->status,
            'is_returned'               => (bool) $s->is_returned,
            'sender_branch_id'          => $s->sender_branch_id,
            'sender_branch_name'        => $s->senderBranch?->name ?? $s->senderOfficeBranch?->name ?? '---',
            'package_fee'               => (float) ($s->package_fee ?? 0),
            'honey_fee'                 => (float) ($s->honey_fee ?? 0),
            'other_fee'                 => (float) ($s->other_fee ?? 0),
            'other_fee_description'     => $s->other_fee_description,
            'show_other_fee_in_receipt' => (bool) ($s->show_other_fee_in_receipt ?? false),
            'no_gallons_honey'          => $s->no_gallons_honey,
            'no_honey_jars'             => $s->no_honey_jars,
            'receipt_url'               => route('receipt.generate', ['type' => 'sender', 'id' => $s->uuid]),
            'thermal_receipt_url'       => route('receipt.generate', ['type' => 'thermal', 'id' => $s->uuid]),
        ]);
    }

    protected function resolveOrCreateShipmentCustomer(
        mixed $customerId,
        ?string $name,
        ?string $phone,
        User $user
    ): ?int {
        $cleanName = $name !== null ? trim($name) : '';
        $cleanPhone = $phone !== null ? trim(str_replace(' ', '', $phone)) : '';

        if (!empty($customerId)) {
            $existing = Customer::withoutGlobalScopes()->find((int) $customerId);
            if ($existing) {
                $updates = [];
                if ($cleanName !== '' && $existing->name !== $cleanName) {
                    $updates['name'] = $cleanName;
                }
                if ($cleanPhone !== '' && $existing->phone !== $cleanPhone) {
                    $updates['phone'] = $cleanPhone;
                }
                if (!empty($updates)) {
                    $existing->update($updates);
                }
                return $existing->id;
            }
        }

        if ($cleanPhone === '' && $cleanName === '') {
            return null;
        }

        if ($cleanPhone !== '') {
            $customer = Customer::withoutGlobalScopes()->firstOrCreate(
                [
                    'phone'  => $cleanPhone,
                    'app_id' => $user->app_id,
                ],
                [
                    'name'       => $cleanName !== '' ? $cleanName : 'غير معروف',
                    'branch_id'  => $user->branch_id,
                    'created_by' => $user->id,
                ]
            );

            if ($cleanName !== '' && $customer->name !== $cleanName) {
                $customer->update(['name' => $cleanName]);
            }

            return $customer->id;
        }

        $customer = Customer::create([
            'name'       => $cleanName,
            'phone'      => null,
            'app_id'     => $user->app_id,
            'branch_id'  => $user->branch_id,
            'created_by' => $user->id,
        ]);

        return $customer->id;
    }

    protected function resolveTripDriver(
        ?string $phone,
        ?string $name,
        ?string $vehicleType,
        User $user
    ): ?int {
        $normalized = $this->normalizePhone($phone);
        if (!$normalized) {
            return null;
        }

        $rawLocal = preg_replace('/^(967|966)/', '', $normalized);
        $driver = Driver::withoutGlobalScopes()
            ->where('app_id', $user->app_id)
            ->where(function ($q) use ($normalized, $rawLocal) {
                $q->where('phone', $normalized)
                    ->orWhere('phone', $rawLocal)
                    ->orWhere('phone', '0' . $rawLocal)
                    ->orWhere('phone', '+' . $normalized);
            })
            ->first();

        if ($driver) {
            if ($driver->is_banned) {
                throw new Exception("السائق صاحب هذا الهاتف ({$driver->phone}) محظور في النظام ولا يمكن تعيينه للرحلة.");
            }

            $changed = false;
            if ($name && $driver->name !== $name) {
                $driver->name = $name;
                $changed = true;
            }
            if ($vehicleType && !$driver->vehicle_type) {
                $driver->vehicle_type = $vehicleType;
                $changed = true;
            }
            if ($changed) {
                $driver->save();
            }

            return $driver->id;
        }

        $newDriver = Driver::create([
            'name'         => $name ?: ('سائق ' . $normalized),
            'phone'        => $normalized,
            'vehicle_type' => $vehicleType,
            'app_id'       => $user->app_id,
            'branch_id'    => $user->branch_id,
            'created_by'   => $user->id,
        ]);

        return $newDriver->id;
    }

    protected function runShipmentStatusSideEffects(Shipment $shipment, string $newStatus, User $user): void
    {
        $statusService = new ShipmentStatusService();

        try {
            $statusService->handlePackageSideEffects($shipment, $newStatus, $user);
        } catch (Throwable $e) {
            Log::warning('[OfflineSync] handlePackageSideEffects warning: ' . $e->getMessage());
            // Ensure package auto-close still runs even if notification failed inside handlePackageSideEffects
            if ($shipment->shipment_package_id && in_array($newStatus, ['received_at_branch', 'delivered'], true)) {
                $remaining = Shipment::where('shipment_package_id', $shipment->shipment_package_id)
                    ->whereIn('status', ['pending', 'in_transit'])
                    ->count();
                if ($remaining === 0) {
                    ShipmentPackage::where('id', $shipment->shipment_package_id)->update(['status' => 'delivered']);
                }
            }
        }

        try {
            $statusService->handleNotifications($shipment, $newStatus, $user);
        } catch (Throwable $e) {
            Log::warning('[OfflineSync] handleNotifications warning: ' . $e->getMessage());
        }
    }

    protected function findShipmentByIdentifier(mixed $identifier): ?Shipment
    {
        if (is_numeric($identifier)) {
            return Shipment::find((int) $identifier);
        }

        $str = trim((string) $identifier);
        if (Str::isUuid($str)) {
            return Shipment::where('uuid', $str)->first();
        }

        return Shipment::where('bond_number', mb_strtoupper($str))->first();
    }

    protected function resolveModelIds(array $rawList, string $modelClass): array
    {
        $ids = [];
        foreach ($rawList as $item) {
            if ($this->isUnresolvedTempToken($item)) {
                throw new Exception("تعذر معالجة المعرف المؤقت ({$item}) لعدم مزامنة السجل الأصلي بعد.");
            }
            if (is_numeric($item)) {
                $ids[] = (int) $item;
            } elseif (is_string($item) && Str::isUuid($item)) {
                $id = $modelClass::withoutGlobalScopes()->where('uuid', $item)->value('id');
                if ($id) {
                    $ids[] = (int) $id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    protected function normalizeIdList(mixed $value): array
    {
        if (is_string($value)) {
            return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
        }
        if (is_array($value)) {
            return array_values(array_filter($value, fn ($v) => $v !== null && $v !== ''));
        }
        return [];
    }

    protected function extractPathParam(string $endpoint, string $pattern): ?string
    {
        $path = rtrim((string) (parse_url($endpoint, PHP_URL_PATH) ?? ''), '/');
        if (preg_match($pattern, $path, $matches)) {
            return $matches[1] ?? null;
        }
        return null;
    }

    protected function isUnresolvedTempToken(mixed $val): bool
    {
        return is_string($val) && (
            str_starts_with(trim($val), 'OFF-') ||
            str_starts_with(trim($val), 'temp-')
        );
    }

    protected function toBool(mixed $val): bool
    {
        if (is_bool($val)) {
            return $val;
        }
        if (is_numeric($val)) {
            return ((int) $val) !== 0;
        }
        if (is_string($val)) {
            return in_array(strtolower(trim($val)), ['1', 'true', 'on', 'yes'], true);
        }
        return false;
    }

    protected function clearSubRequestFlash($session): void
    {
        $session->forget([
            'errors',
            'error',
            'error_title',
            'error_message',
            'error_buttonText',
            'success',
            'success_title',
            'success_message',
            'success_buttonText',
            'isModalOpen',
        ]);
        $session->save();
    }

    protected function normalizePhone(?string $phone): ?string
    {
        if (!$phone) {
            return null;
        }

        $phone = preg_replace('/[^\d]/', '', $phone);
        if ($phone === '') {
            return null;
        }

        while (str_starts_with($phone, '00')) {
            $phone = substr($phone, 2);
        }
        while (str_starts_with($phone, '967967')) {
            $phone = substr($phone, 3);
        }
        while (str_starts_with($phone, '966966')) {
            $phone = substr($phone, 3);
        }

        if (str_starts_with($phone, '9670')) {
            $phone = '967' . substr($phone, 4);
        }
        if (str_starts_with($phone, '9660')) {
            $phone = '966' . substr($phone, 4);
        }
        if (str_starts_with($phone, '05')) {
            return '966' . substr($phone, 1);
        }
        if (str_starts_with($phone, '0')) {
            return '967' . substr($phone, 1);
        }
        if (str_starts_with($phone, '7') && !str_starts_with($phone, '967')) {
            return '967' . $phone;
        }
        if (str_starts_with($phone, '5') && !str_starts_with($phone, '966') && strlen($phone) <= 10) {
            return '966' . $phone;
        }
        if (!str_starts_with($phone, '967') && !str_starts_with($phone, '966') && strlen($phone) <= 9) {
            return '967' . $phone;
        }

        return $phone;
    }
}
