<?php

namespace App\Http\Controllers;

use App\Services\OrderDuplicateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class OrderDuplicateController extends Controller
{
    protected OrderDuplicateService $duplicateService;

    public function __construct(OrderDuplicateService $duplicateService)
    {
        $this->duplicateService = $duplicateService;
    }

    /**
     * GET api/orders/duplicates
     * List paginated duplicate order groups.
     */
    public function index(Request $request)
    {
        $accountUser = getAccountUser();
        if (! $accountUser) {
            return response()->json(['statut' => 0, 'message' => 'Non autorisé.'], 401);
        }

        $statusScope = $request->query('status_scope', 'active');
        if (! in_array($statusScope, ['active', 'all'], true)) {
            $statusScope = 'active';
        }

        $filters = [
            'window_hours' => $request->query('window_hours', 48),
            'start_date'   => $request->query('start_date'),
            'end_date'     => $request->query('end_date'),
            'search'       => $request->query('search', ''),
            'status_scope' => $statusScope,
            'page'         => (int) $request->query('page', 1),
            'per_page'     => (int) $request->query('per_page', 10),
        ];

        $data = $this->duplicateService->getDuplicates($accountUser->account_id, $filters);

        return response()->json([
            'statut' => 1,
            'data'   => $data,
        ]);
    }

    /**
     * POST api/orders/duplicates/bulk-delete
     * Soft-delete selected duplicate orders.
     */
    public function bulkDelete(Request $request)
    {
        $accountUser = getAccountUser();
        if (! $accountUser) {
            return response()->json(['statut' => 0, 'message' => 'Non autorisé.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'order_ids'   => 'required|array|min:1',
            'order_ids.*' => 'required|integer',
        ], [
            'order_ids.required' => 'La liste des commandes à supprimer est requise.',
            'order_ids.array'    => 'Format invalide pour les commandes.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut'  => 0,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $result = $this->duplicateService->bulkDelete($accountUser->account_id, $request->input('order_ids'));

        return response()->json([
            'statut'  => 1,
            'message' => "{$result['deleted_count']} commande(s) doublon supprimée(s) avec succès.",
            'data'    => $result,
        ]);
    }

    /**
     * POST api/orders/duplicates/merge
     * Merge unshipped duplicate orders into a kept order.
     */
    public function merge(Request $request)
    {
        $accountUser = getAccountUser();
        if (! $accountUser) {
            return response()->json(['statut' => 0, 'message' => 'Non autorisé.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'keep_order_id'     => 'required|integer',
            'merge_order_ids'   => 'required|array|min:1',
            'merge_order_ids.*' => 'required|integer',
        ], [
            'keep_order_id.required'   => 'La commande à conserver est requise.',
            'merge_order_ids.required' => 'La liste des commandes à fusionner est requise.',
            'merge_order_ids.array'    => 'Format invalide pour les commandes à fusionner.',
            'merge_order_ids.min'      => 'Sélectionnez au moins une commande à fusionner.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut'  => 0,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            $result = $this->duplicateService->mergeIntoKeptOrder(
                $accountUser->account_id,
                $accountUser->id,
                (int) $request->input('keep_order_id'),
                $request->input('merge_order_ids')
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'statut'  => 0,
                'message' => $e->getMessage(),
            ], 422);
        }

        $count = count($result['merged_order_ids']);

        return response()->json([
            'statut'  => 1,
            'message' => "{$count} commande(s) fusionnée(s) dans {$result['keep_order_code']} avec succès.",
            'data'    => $result,
        ]);
    }

    /**
     * POST api/orders/duplicates/dismiss
     * Dismiss a duplicate order group for this account.
     */
    public function dismiss(Request $request)
    {
        $accountUser = getAccountUser();
        if (! $accountUser) {
            return response()->json(['statut' => 0, 'message' => 'Non autorisé.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'group_key'   => 'required|string|max:191',
            'order_ids'   => 'required|array|min:2',
            'order_ids.*' => 'required|integer',
            'reason'      => 'nullable|string|max:255',
        ], [
            'group_key.required' => 'La clé du groupe est requise.',
            'order_ids.required' => 'La liste des commandes du groupe est requise.',
            'order_ids.array'    => 'Format invalide pour les commandes.',
            'order_ids.min'      => 'Au moins 2 commandes sont requises pour ignorer un groupe.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'statut'  => 0,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            $result = $this->duplicateService->dismissGroup(
                $accountUser->account_id,
                $accountUser->id,
                (string) $request->input('group_key'),
                $request->input('order_ids'),
                $request->input('reason')
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'statut'  => 0,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'statut'  => 1,
            'message' => 'Groupe de doublons ignoré avec succès.',
            'data'    => $result,
        ]);
    }
}
