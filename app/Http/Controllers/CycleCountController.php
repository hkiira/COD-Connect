<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Services\CycleCountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CycleCountController extends Controller
{
    public function __construct(
        private readonly CycleCountService $cycleCountService
    ) {
    }

    private function accountId(): int
    {
        return (int) getAccountUser()->account_id;
    }

    public function index(Request $request): JsonResponse
    {
        $result = $this->cycleCountService->list($this->accountId(), $request->query());

        return response()->json([
            'statut' => 1,
            'data' => $result['data'],
            'meta' => $result['meta'],
            'summary' => $result['summary'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'warehouse_id' => 'required|integer|min:1',
            'scope_type' => 'required|string|in:all,category,brand,selected,barcode',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer|min:1',
            'brand_ids' => 'nullable|array',
            'brand_ids.*' => 'integer|min:1',
            'pva_ids' => 'nullable|array',
            'pva_ids.*' => 'integer|min:1',
            'only_in_stock' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'status' => 'error',
                'message' => 'Paramètres de session invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $this->cycleCountService->createSession($this->accountId(), getAccountUser(), $validator->validated());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ], 201);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $data = $this->cycleCountService->show((int) $id, $this->accountId(), $request->query());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function updateLines(Request $request, $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'lines' => 'required|array',
            'lines.*.pva_id' => 'required|integer|min:1',
            'lines.*.counted_quantity' => 'nullable|numeric|min:0',
            'lines.*.reason' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'status' => 'error',
                'message' => 'Lignes de comptage invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $this->cycleCountService->saveLines(
            (int) $id,
            $this->accountId(),
            getAccountUser(),
            $validator->validated()['lines']
        );

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function scan(Request $request, $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'code' => 'required|string|max:120',
            'mode' => 'nullable|string|in:increment,set',
            'quantity' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut' => 0,
                'status' => 'error',
                'message' => 'Paramètres de scan invalides.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $data = $this->cycleCountService->scanBarcode(
            (int) $id,
            $this->accountId(),
            getAccountUser(),
            (string) $validated['code'],
            (string) ($validated['mode'] ?? 'increment'),
            (float) ($validated['quantity'] ?? 1)
        );

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function review(Request $request, $id): JsonResponse
    {
        $ready = $request->has('ready') ? filter_var($request->input('ready'), FILTER_VALIDATE_BOOLEAN) : true;
        $data = $this->cycleCountService->toggleReview((int) $id, $this->accountId(), $ready);

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function approve(Request $request, $id): JsonResponse
    {
        try {
            $data = $this->cycleCountService->approveAndPost(
                (int) $id,
                $this->accountId(),
                getAccountUser(),
                $request->only(['acknowledge_drift', 'force_negative_stock', 'override_reason'])
            );
        } catch (InsufficientStockException $e) {
            throw $e;
        }

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function cancel($id): JsonResponse
    {
        $data = $this->cycleCountService->cancel((int) $id, $this->accountId(), getAccountUser());

        return response()->json([
            'statut' => 1,
            'data' => $data,
        ]);
    }

    public function print($id): JsonResponse
    {
        $base64Pdf = $this->cycleCountService->generatePdf((int) $id, $this->accountId());

        return response()->json([
            'statut' => 1,
            'data' => $base64Pdf,
        ]);
    }
}
