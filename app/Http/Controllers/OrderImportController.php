<?php

namespace App\Http\Controllers;

use App\Models\OrderImportBatch;
use App\Services\OrderImportService;
use Illuminate\Http\Request;
use Throwable;

class OrderImportController extends Controller
{
    public function __construct(private readonly OrderImportService $service)
    {
    }

    public function index(Request $request)
    {
        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
        $batches = OrderImportBatch::query()
            ->withCount('rows')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $items = $batches->getCollection()->map(function (OrderImportBatch $batch) {
            return [
                'id' => $batch->id,
                'filename' => $batch->original_filename,
                'source' => $batch->source,
                'source_sheet' => $batch->source_sheet,
                'mapping_source' => $batch->mapping_source,
                'status' => $batch->status,
                'defaults' => $batch->defaults ?? [],
                'totals' => $this->service->totals($batch),
                'created_order_ids' => $batch->rows()->whereNotNull('order_id')->pluck('order_id')->map(fn ($id) => (int) $id)->values()->all(),
                'created_at' => optional($batch->created_at)->toIso8601String(),
                'updated_at' => optional($batch->updated_at)->toIso8601String(),
            ];
        })->values();

        return response()->json([
            'statut' => 1,
            'data' => $items,
            'meta' => [
                'current_page' => $batches->currentPage(),
                'last_page' => $batches->lastPage(),
                'per_page' => $batches->perPage(),
                'total' => $batches->total(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $file = $request->file('file');
        if (!$file || !$file->isValid()) {
            return response()->json(['statut' => 0, 'data' => 'A valid .xlsx file is required.'], 422);
        }

        $accountUser = getAccountUser();
        if (!$accountUser) {
            return response()->json(['statut' => 0, 'data' => 'Account user not found.'], 401);
        }

        try {
            $batch = $this->service->upload(
                $file,
                (int) $accountUser->account_id,
                $this->jsonArray($request, 'defaults'),
                $this->jsonArrayOrNull($request, 'mapping'),
                $accountUser->id,
            );

            return response()->json(['statut' => 1, 'data' => $this->service->batchPayload($batch)], 201);
        } catch (Throwable $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->getMessage()], 422);
        }
    }

    public function show(Request $request, int $batch)
    {
        $model = OrderImportBatch::query()->findOrFail($batch);
        $perPage = max(1, min(200, (int) $request->input('per_page', 50)));
        $rows = $model->rows()->with(['product.price', 'variation.variationAttribute.childVariationAttributes.attribute', 'city'])->orderBy('row_number')->paginate($perPage);

        return response()->json(['statut' => 1, 'data' => $this->service->batchPayload($model, $rows)]);
    }

    public function updateMapping(Request $request, int $batch)
    {
        $model = OrderImportBatch::query()->findOrFail($batch);
        $mapping = $this->jsonArray($request, 'mapping');

        try {
            $model = $this->service->updateMapping($model, $mapping);
            return response()->json(['statut' => 1, 'data' => $this->service->batchPayload($model)]);
        } catch (Throwable $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->getMessage()], 422);
        }
    }

    public function updateRow(Request $request, int $batch, int $row)
    {
        $model = OrderImportBatch::query()->findOrFail($batch);
        $rowModel = $model->rows()->findOrFail($row);

        try {
            $updated = $this->service->updateRow($model, $rowModel, $request->all());
            return response()->json(['statut' => 1, 'data' => $this->service->rowPayload($updated)]);
        } catch (Throwable $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->getMessage()], 422);
        }
    }

    public function validateRows(Request $request, int $batch)
    {
        $model = OrderImportBatch::query()->findOrFail($batch);

        try {
            $defaults = $this->jsonArray($request, 'defaults');
            if ($defaults !== []) {
                $this->service->applyDefaults($model, $defaults);
            }
            $model = $this->service->validateBatch($model);

            return response()->json(['statut' => 1, 'data' => $this->service->batchPayload($model)]);
        } catch (Throwable $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->getMessage()], 422);
        }
    }

    public function createOrders(Request $request, int $batch)
    {
        $model = OrderImportBatch::query()->findOrFail($batch);

        try {
            $payload = $request->all();
            $result = $this->service->createOrders(
                $model,
                $this->jsonArray($request, 'defaults'),
                array_key_exists('row_ids', $payload) ? (array) $payload['row_ids'] : null,
                (array) ($payload['force_row_ids'] ?? []),
                $request->boolean('force_all'),
            );

            return response()->json([
                'statut' => 1,
                'data' => [
                    'created' => $result['created'],
                    'skipped' => $result['skipped'],
                    'failed' => $result['failed'],
                    'counts' => $result['counts'],
                    'batch' => $this->service->batchPayload($result['batch']),
                ],
            ]);
        } catch (Throwable $exception) {
            return response()->json(['statut' => 0, 'data' => $exception->getMessage()], 422);
        }
    }

    /** @return array<string, mixed> */
    private function jsonArray(Request $request, string $key): array
    {
        $value = $request->input($key, []);
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? $value : [];
    }

    /** @return array<string, mixed>|null */
    private function jsonArrayOrNull(Request $request, string $key): ?array
    {
        if (!$request->has($key)) {
            return null;
        }

        return $this->jsonArray($request, $key);
    }
}
