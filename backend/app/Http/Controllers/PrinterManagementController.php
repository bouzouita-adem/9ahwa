<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPrintQueue;
use App\Models\User;
use App\Support\PrinterAudit;
use App\Support\PrintQueue;
use App\Support\SaasEntitlements;
use App\Support\Printing\PrinterAddressPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PrinterManagementController extends Controller
{
    private function restaurant(Request $request, bool $lock = false): array
    {
        $authenticated = $request->user();
        abort_unless($authenticated && $authenticated->tokenCan('business'), 403);
        $query = User::query()->where('role', 'owner')->where('restaurant_id', $authenticated->restaurant_id);
        if ($lock) $query->lockForUpdate();
        $owner = $query->find($authenticated->id);
        abort_unless($owner && $owner->is_active && $owner->restaurant_id, 403);
        $restaurantId = (int) $owner->restaurant_id;
        abort_unless(DB::table('restaurants')->where('id', $restaurantId)->where('active', true)->exists(), 403);
        return [$restaurantId, $owner];
    }

    public function index(Request $request): array
    {
        [$restaurantId] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');
        $jobs = DB::table('print_jobs as job')->leftJoin('restaurant_printers as printer', 'printer.id', '=', 'job.printer_id')
            ->leftJoin('users as actor', function ($join): void {
                $join->on('actor.id', '=', 'job.actor_id')->on('actor.restaurant_id', '=', 'job.restaurant_id');
            })
            ->where('job.restaurant_id', $restaurantId)->orderByDesc('job.id')->limit(100)
            ->get(['job.id', 'job.branch_id', 'job.printer_id', 'printer.name as printer_name', 'job.actor_id',
                'actor.name as actor_name', 'job.source_type', 'job.source_id', 'job.ticket_type', 'job.station',
                'job.status', 'job.payload', 'job.attempt_count', 'job.max_attempts', 'job.last_error',
                'job.created_at', 'job.printed_at', 'job.sent_at']);
        $safeJobs = $jobs->map(static function (object $job): array {
            $payload = json_decode($job->payload, true, 512, JSON_THROW_ON_ERROR);
            return [
                'id' => (int) $job->id, 'branch_id' => $job->branch_id === null ? null : (int) $job->branch_id,
                'printer_id' => $job->printer_id === null ? null : (int) $job->printer_id,
                'printer_name' => $job->printer_name, 'actor_name' => $job->actor_name,
                'source_type' => $job->source_type, 'source_id' => $job->source_id === null ? null : (int) $job->source_id,
                'ticket_type' => $job->ticket_type, 'station' => $job->station, 'status' => $job->status,
                'location' => is_string($payload['location'] ?? null) ? $payload['location'] : '',
                'amount_millimes' => isset($payload['amount_millimes']) ? (int) $payload['amount_millimes'] : null,
                'payment_method' => in_array($payload['payment_method'] ?? null, ['cash', 'card_terminal'], true)
                    ? $payload['payment_method'] : null,
                'lines' => collect($payload['lines'] ?? [])->map(static fn (array $line): array => [
                    'name' => (string) ($line['name'] ?? ''), 'quantity' => (int) ($line['quantity'] ?? 0),
                    'station' => (string) ($line['station'] ?? ''),
                    'options' => collect($line['options'] ?? [])->map(static fn (array $option): array => [
                        'group_name' => isset($option['group_name']) ? (string) $option['group_name'] : null,
                        'name' => (string) ($option['name'] ?? ''),
                    ])->values()->all(),
                ])->values()->all(),
                'changes' => collect($payload['change']['items'] ?? [])->map(static fn (array $change): array => [
                    'name' => (string) ($change['name'] ?? ''),
                    'previous_quantity' => (int) ($change['previous_quantity'] ?? 0),
                    'quantity' => (int) ($change['quantity'] ?? 0),
                ])->values()->all(),
                'attempt_count' => (int) $job->attempt_count, 'max_attempts' => (int) $job->max_attempts,
                'last_error' => self::safeError($job->last_error),
                'created_at' => $job->created_at, 'printed_at' => $job->printed_at, 'sent_at' => $job->sent_at,
            ];
        })->values()->all();
        $allowedAuditDetails = [
            'branch_created' => ['active'], 'branch_updated' => ['active'],
            'printer_created' => ['adapter', 'station'], 'printer_updated' => ['active'],
            'route_saved' => ['scope_key', 'match_key', 'printer_id', 'station'],
            'route_deleted' => ['scope_key', 'match_key', 'printer_id', 'station'],
            'print_retry_confirmed' => ['from_status', 'printer_id', 'confirmed_not_printed'],
            'print_sent' => ['adapter', 'ticket_type'], 'print_delivery_unknown' => ['adapter', 'ticket_type'],
            'print_blocked' => ['adapter', 'error_code'],
        ];
        $auditEvents = DB::table('printer_audit_events as event')
            ->leftJoin('users as actor', function ($join): void {
                $join->on('actor.id', '=', 'event.actor_id')->on('actor.restaurant_id', '=', 'event.restaurant_id');
            })
            ->where('event.restaurant_id', $restaurantId)->orderByDesc('event.id')->limit(100)
            ->get(['event.id', 'event.event_type', 'event.details', 'event.created_at', 'actor.name as actor_name'])
            ->map(static function (object $event) use ($allowedAuditDetails): array {
                $details = json_decode($event->details, true);
                $allowedKeys = $allowedAuditDetails[$event->event_type] ?? [];
                $safeDetails = is_array($details) ? array_intersect_key($details, array_flip($allowedKeys)) : [];
                return [
                    'id' => (int) $event->id, 'event_type' => $event->event_type,
                    'actor_name' => $event->actor_name, 'details' => $safeDetails, 'created_at' => $event->created_at,
                ];
            })->values()->all();

        return [
            'branches' => DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                ->orderBy('name')->get(['id', 'name', 'active']),
            'printers' => DB::table('restaurant_printers')->where('restaurant_id', $restaurantId)
                ->orderBy('name')->get(['id', 'branch_id', 'name', 'station', 'adapter', 'host', 'active']),
            'routes' => DB::table('printer_routes as route')
                ->join('restaurant_printers as printer', function ($join): void {
                    $join->on('printer.id', '=', 'route.printer_id')->on('printer.restaurant_id', '=', 'route.restaurant_id');
                })
                ->where('route.restaurant_id', $restaurantId)->orderBy('route.scope_key')->orderBy('route.match_key')
                ->get(['route.id', 'route.branch_id', 'route.scope_key', 'route.match_key', 'route.selector_type',
                    'route.selector_id', 'route.station', 'route.printer_id', 'route.active', 'printer.name as printer_name']),
            'categories' => DB::table('menu_categories')->where('restaurant_id', $restaurantId)->orderBy('name')->get(['id', 'name']),
            'products' => DB::table('menu_products')->where('restaurant_id', $restaurantId)->orderBy('name')->get(['id', 'name', 'station']),
            'jobs' => $safeJobs,
            'audit_events' => $auditEvents,
            'physical_output_enabled' => (bool) config('printing.network_enabled')
                && is_array(config('printing.network_cidrs')) && config('printing.network_cidrs') !== [],
        ];
    }

    private static function safeError(?string $error): ?string
    {
        return in_array($error, ['NO_PRINTER_ROUTE', 'PRINTER_INACTIVE', 'BRANCH_INACTIVE',
            'PRINTER_CONFIGURATION_MISMATCH', 'PRINT_WORKER_TIMEOUT', 'PRINT_WORKER_RECOVERED',
            'PRINT_ADAPTER_FAILED', 'PRINT_PHYSICAL_OUTPUT_DISABLED', 'PRINT_DELIVERY_UNKNOWN',
            'PRINT_ADDRESS_NOT_ALLOWED', 'PRINT_ENCODING_UNSUPPORTED', 'PRINT_CONNECT_FAILED',
            'PRINT_CONFIGURATION_INVALID', 'PRINT_TICKET_INVALID'], true)
            ? $error : ($error === null ? null : 'PRINT_ERROR');
    }

    public function createBranch(Request $request): \Illuminate\Http\JsonResponse
    {
        [$restaurantId, $owner] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
        $data = $request->validate(['name' => ['required', 'string', 'max:100',
            Rule::unique('restaurant_branches', 'name')->where('restaurant_id', $restaurantId)]]);
        $id = DB::transaction(function () use ($restaurantId, $owner, $data): int {
            $id = DB::table('restaurant_branches')->insertGetId($data + [
                'restaurant_id' => $restaurantId, 'sync_uuid' => (string) \Illuminate\Support\Str::uuid(),
                'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            PrinterAudit::record($restaurantId, (int) $id, (int) $owner->id, null, null,
                'branch_created', ['active' => true]);
            return (int) $id;
        });
        return response()->json(['id' => (int) $id], 201);
    }

    public function updateBranch(Request $request, int $id): \Illuminate\Http\Response
    {
        [$restaurantId, $owner] = $this->restaurant($request);
        $data = $request->validate(['active' => 'required|boolean']);
        if ($data['active']) SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
        DB::transaction(function () use ($restaurantId, $owner, $id, $data): void {
            $branch = DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                ->where('id', $id)->lockForUpdate()->first();
            abort_unless($branch, 404);
            if (!$data['active']) {
                abort_if(DB::table('dining_tables')->where('restaurant_id', $restaurantId)->where('branch_id', $id)->exists()
                    || DB::table('restaurant_orders')->where('restaurant_id', $restaurantId)->where('branch_id', $id)->exists()
                    || DB::table('takeaway_orders')->where('restaurant_id', $restaurantId)->where('branch_id', $id)->exists(), 409,
                    'Une succursale utilisée ne peut pas être désactivée; préservez son historique et ses tables.');
                abort_if(DB::table('print_jobs')->where('restaurant_id', $restaurantId)->where('branch_id', $id)
                    ->whereIn('status', ['queued', 'printing'])->exists(), 409,
                    'Traitez la file d’impression avant de désactiver la succursale.');
            }
            DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->update($data + ['updated_at' => now()]);
            PrinterAudit::record($restaurantId, $id, (int) $owner->id, null, null,
                'branch_updated', ['active' => (bool) $data['active']]);
        });
        return response()->noContent();
    }

    public function createPrinter(Request $request): \Illuminate\Http\JsonResponse
    {
        [$restaurantId, $owner] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');
        $data = $request->validate([
            'name' => 'required|string|max:100', 'station' => ['required', Rule::in(['kitchen', 'bar', 'receipt'])],
            'branch_id' => ['nullable', 'integer', Rule::exists('restaurant_branches', 'id')
                ->where('restaurant_id', $restaurantId)->where('active', true)],
            'adapter' => ['nullable', Rule::in(['simulated', 'network_escpos'])],
            'host' => 'nullable|string|max:45',
        ]);
        $adapter = (string) ($data['adapter'] ?? 'simulated');
        $host = $data['host'] ?? null;
        if ($adapter === 'network_escpos') {
            $allowlist = config('printing.network_cidrs', []);
            abort_unless(config('printing.network_enabled') && is_array($allowlist) && $allowlist !== [], 422,
                'Physical network printing is disabled by the server administrator.');
            abort_unless(is_string($host) && PrinterAddressPolicy::isAllowed($host, $allowlist), 422,
                'Enter a literal IPv4 address inside the administrator-configured printer subnet.');
        } else {
            $host = null;
        }
        if (isset($data['branch_id'])) SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
        $id = DB::transaction(function () use ($restaurantId, $owner, $data, $adapter, $host): int {
            $id = DB::table('restaurant_printers')->insertGetId([
                'restaurant_id' => $restaurantId, 'branch_id' => isset($data['branch_id']) ? (int) $data['branch_id'] : null,
                'name' => $data['name'], 'station' => $data['station'], 'adapter' => $adapter,
                'host' => $host, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            PrinterAudit::record($restaurantId, isset($data['branch_id']) ? (int) $data['branch_id'] : null,
                (int) $owner->id, (int) $id, null, 'printer_created', [
                    'adapter' => $adapter, 'station' => $data['station'],
                ]);
            return (int) $id;
        });
        return response()->json(['id' => $id, 'adapter' => $adapter], 201);
    }

    public function updatePrinter(Request $request, int $id): \Illuminate\Http\Response
    {
        [$restaurantId, $owner] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');
        $data = $request->validate(['active' => 'required|boolean']);
        $printer = DB::table('restaurant_printers')->where('restaurant_id', $restaurantId)->where('id', $id)->first();
        abort_unless($printer, 404);
        if ($printer->branch_id !== null) SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
        DB::transaction(function () use ($restaurantId, $owner, $id, $data, $printer): void {
            DB::table('restaurant_printers')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->update($data + ['updated_at' => now()]);
            PrinterAudit::record($restaurantId, $printer->branch_id === null ? null : (int) $printer->branch_id,
                (int) $owner->id, $id, null, 'printer_updated', ['active' => (bool) $data['active']]);
        });
        return response()->noContent();
    }

    public function saveRoute(Request $request): \Illuminate\Http\JsonResponse
    {
        [$restaurantId, $owner] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('restaurant_branches', 'id')
                ->where('restaurant_id', $restaurantId)->where('active', true)],
            'selector_type' => ['required', Rule::in(['station', 'category', 'product'])],
            'selector_id' => 'nullable|integer|min:1', 'station' => ['required', Rule::in(['kitchen', 'bar', 'receipt'])],
            'printer_id' => 'required|integer|min:1',
        ]);
        if (isset($data['branch_id'])) SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
        $selectorId = isset($data['selector_id']) ? (int) $data['selector_id'] : null;
        if ($data['selector_type'] === 'station') {
            abort_unless($selectorId === null, 422, 'Un routage de poste ne nécessite pas d’identifiant.');
        } else {
            abort_unless($selectorId !== null, 422, 'Un produit ou une catégorie doit être sélectionné.');
            if ($data['selector_type'] === 'product') {
                $product = DB::table('menu_products')->where('restaurant_id', $restaurantId)->where('id', $selectorId)->first();
                abort_unless($product, 404);
                abort_unless($product->station === $data['station'], 422,
                    'Le poste du produit et celui de la règle doivent correspondre.');
            } else {
                $categoryExists = DB::table('menu_categories')->where('restaurant_id', $restaurantId)
                    ->where('id', $selectorId)->exists();
                abort_unless($categoryExists, 404);
                abort_unless(DB::table('menu_products')->where('restaurant_id', $restaurantId)
                    ->where('category_id', $selectorId)->where('station', $data['station'])->exists(), 422,
                    'La catégorie ne contient aucun produit pour ce poste.');
            }
        }
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $printerQuery = DB::table('restaurant_printers')->where('restaurant_id', $restaurantId)
            ->where('id', $data['printer_id'])->where('active', true)->where('station', $data['station']);
        if ($branchId === null) $printerQuery->whereNull('branch_id');
        else $printerQuery->where(fn ($query) => $query->where('branch_id', $branchId)->orWhereNull('branch_id'));
        $printer = $printerQuery->first();
        abort_unless($printer, 422, 'Choisissez une imprimante active compatible avec le même établissement, poste et périmètre.');

        $scopeKey = $branchId === null ? 'restaurant' : 'branch:'.$branchId;
        $matchKey = match ($data['selector_type']) {
            'station' => 'station:'.$data['station'],
            'category' => 'category:'.$selectorId,
            'product' => 'product:'.$selectorId,
        };
        $routeKey = ['restaurant_id' => $restaurantId, 'scope_key' => $scopeKey, 'match_key' => $matchKey];
        $id = DB::transaction(function () use ($routeKey, $restaurantId, $branchId, $data, $selectorId,
            $scopeKey, $matchKey, $printer, $owner): int {
            DB::table('printer_routes')->upsert([$routeKey + [
                'branch_id' => $branchId, 'selector_type' => $data['selector_type'], 'selector_id' => $selectorId,
                'station' => $data['station'], 'printer_id' => (int) $printer->id,
                'active' => true, 'updated_at' => now(), 'created_at' => now(),
            ]], ['restaurant_id', 'scope_key', 'match_key'], [
                'branch_id', 'selector_type', 'selector_id', 'station', 'printer_id', 'active', 'updated_at',
            ]);
            $id = (int) DB::table('printer_routes')->where('restaurant_id', $restaurantId)
                ->where('scope_key', $scopeKey)->where('match_key', $matchKey)->value('id');
            PrinterAudit::record($restaurantId, $branchId, (int) $owner->id, (int) $printer->id, null, 'route_saved', [
                'scope_key' => $scopeKey, 'match_key' => $matchKey,
                'printer_id' => (int) $printer->id, 'station' => $data['station'],
            ]);
            return $id;
        });
        return response()->json(['id' => $id], 201);
    }

    public function deleteRoute(Request $request, int $id): \Illuminate\Http\Response
    {
        [$restaurantId, $owner] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');
        DB::transaction(function () use ($restaurantId, $owner, $id): void {
            $route = DB::table('printer_routes')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->lockForUpdate()->first();
            abort_unless($route, 404);
            PrinterAudit::record($restaurantId, $route->branch_id === null ? null : (int) $route->branch_id,
                (int) $owner->id, (int) $route->printer_id, null, 'route_deleted', [
                    'scope_key' => $route->scope_key, 'match_key' => $route->match_key,
                    'printer_id' => (int) $route->printer_id, 'station' => $route->station,
                ]);
            DB::table('printer_routes')->where('restaurant_id', $restaurantId)->where('id', $id)->delete();
        });
        return response()->noContent();
    }

    public function testPrint(Request $request, int $id): array
    {
        [$restaurantId, $owner] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');
        $printer = DB::table('restaurant_printers')->where('restaurant_id', $restaurantId)
            ->where('id', $id)->where('active', true)->first();
        abort_unless($printer, 404);
        if ($printer->branch_id !== null) {
            SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
            abort_unless(DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                ->where('id', $printer->branch_id)->where('active', true)->exists(), 409, 'La succursale est inactive.');
        }
        $jobId = DB::transaction(function () use ($printer, $owner): int {
            $jobId = PrintQueue::enqueueTest($printer, (int) $owner->id);
            DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
            return $jobId;
        });
        return ['job_id' => $jobId, 'message' => 'Ticket de diagnostic mis en file. Le statut indique une simulation ou une transmission réseau.'];
    }

    public function retry(Request $request, int $id): \Illuminate\Http\Response
    {
        [$restaurantId] = $this->restaurant($request);
        SaasEntitlements::requireFeature($restaurantId, 'thermal_printing');
        $data = $request->validate([
            'printer_id' => 'nullable|integer|min:1', 'confirmed_not_printed' => 'sometimes|accepted',
        ]);
        DB::transaction(function () use ($restaurantId, $id, $data, $request): void {
            $job = DB::table('print_jobs')->where('restaurant_id', $restaurantId)->where('id', $id)
                ->lockForUpdate()->first();
            abort_unless($job, 404);
            abort_if(PrintQueue::isWaitingForTakeawayPayment($job), 409,
                'Le paiement intégral est requis avant la préparation.');
            $confirmedNotPrinted = $job->status === 'delivery_unknown'
                && in_array($data['confirmed_not_printed'] ?? null, [true, 1, '1', 'yes', 'on'], true);
            if ($job->status === 'delivery_unknown') {
                abort_unless($confirmedNotPrinted, 409,
                    'Un ticket au résultat incertain exige une confirmation explicite qu’il n’a pas été imprimé.');
            } else {
                abort_unless(in_array($job->status, ['failed', 'blocked'], true), 409,
                    'Seuls les tickets bloqués ou en échec peuvent être relancés.');
            }
            $printerId = isset($data['printer_id']) ? (int) $data['printer_id'] : ($job->printer_id === null ? null : (int) $job->printer_id);
            abort_unless($printerId !== null, 422, 'Sélectionnez une imprimante active.');
            if ($job->branch_id !== null) {
                SaasEntitlements::requireFeature($restaurantId, 'multi_branch');
                abort_unless(DB::table('restaurant_branches')->where('restaurant_id', $restaurantId)
                    ->where('id', $job->branch_id)->where('active', true)->exists(), 409, 'La succursale est inactive.');
            }
            $printerQuery = DB::table('restaurant_printers')->where('restaurant_id', $restaurantId)
                ->where('id', $printerId)->where('station', $job->station)->where('active', true);
            if ($job->branch_id === null) $printerQuery->whereNull('branch_id');
            else $printerQuery->where(fn ($query) => $query->where('branch_id', $job->branch_id)->orWhereNull('branch_id'));
            abort_unless($printerQuery->exists(), 422, 'L’imprimante doit appartenir au même poste et périmètre.');
            DB::table('print_jobs')->where('id', $id)->update([
                'printer_id' => $printerId, 'status' => 'queued', 'attempt_count' => 0,
                'processing_at' => null, 'next_attempt_at' => null, 'last_error' => null, 'updated_at' => now(),
            ]);
            PrinterAudit::record($restaurantId, $job->branch_id === null ? null : (int) $job->branch_id,
                (int) $request->user()->id, $printerId, $id, 'print_retry_confirmed', [
                    'from_status' => $job->status, 'printer_id' => $printerId,
                    'confirmed_not_printed' => $confirmedNotPrinted,
                ]);
            DB::afterCommit(fn () => ProcessPrintQueue::dispatch());
        });
        return response()->noContent();
    }
}
