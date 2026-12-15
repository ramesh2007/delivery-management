<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ErpOrderSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class ErpOrderController extends Controller
{
    public function __construct(protected ErpOrderSyncService $erpSyncService)
    {
    }

    /**
     * Report current active order sync mode (erp or shopify).
     * GET /api/erp/sync-mode
     */
    public function syncMode(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'order_sync_mode' => $this->erpSyncService->getSyncMode(),
            'erp_active' => $this->erpSyncService->isErpMode(),
            'shopify_active' => $this->erpSyncService->isShopifyMode(),
        ], 200);
    }

    /**
     * Create or update a Sales Order pushed from ERPNext.
     * POST /api/erp/orders/sync
     */
    public function syncOrder(Request $request): JsonResponse
    {
        if (!$this->erpSyncService->isErpMode() && !$request->boolean('force')) {
            return response()->json([
                'success' => true,
                'skipped' => true,
                'order_sync_mode' => $this->erpSyncService->getSyncMode(),
                'message' => 'Skipped: ORDER_SYNC_MODE is set to shopify.',
            ], 200);
        }

        try {
            $payload = $request->json()->all();
            if (empty($payload)) {
                $payload = $request->all();
            }
            if (isset($payload['data']) && is_array($payload['data']) && !isset($payload['order_number'])) {
                $payload = $payload['data'];
            }

            $result = $this->erpSyncService->syncOrderFromErp($payload);

            return response()->json($result, 200);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to sync order from ERP: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Cancel an order or specific items pushed from ERPNext.
     * POST /api/erp/orders/cancel
     */
    public function cancelOrder(Request $request): JsonResponse
    {
        if (!$this->erpSyncService->isErpMode() && !$request->boolean('force')) {
            return response()->json([
                'success' => true,
                'skipped' => true,
                'order_sync_mode' => $this->erpSyncService->getSyncMode(),
                'message' => 'Skipped: ORDER_SYNC_MODE is set to shopify.',
            ], 200);
        }

        try {
            $payload = $request->json()->all();
            if (empty($payload)) {
                $payload = $request->all();
            }

            $result = $this->erpSyncService->cancelOrderFromErp($payload);

            return response()->json($result, $result['success'] ? 200 : 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel order from ERP: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Pull Sales Orders directly from ERPNext API.
     * POST /api/erp/orders/pull
     */
    public function pullOrders(Request $request): JsonResponse
    {
        if (!$this->erpSyncService->isErpMode() && !$request->boolean('force')) {
            return response()->json([
                'success' => true,
                'skipped' => true,
                'order_sync_mode' => $this->erpSyncService->getSyncMode(),
                'message' => 'Skipped: ORDER_SYNC_MODE is set to shopify.',
            ], 200);
        }

        $result = $this->erpSyncService->pullOrdersFromErp([
            'limit' => (int) ($request->input('limit') ?? 50),
        ]);

        return response()->json($result, $result['success'] ? 200 : 422);
    }
}

