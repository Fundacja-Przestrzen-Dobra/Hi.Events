<?php

namespace HiEvents\Http\Actions\Orders\Payment\Gateway;

use HiEvents\Http\Actions\BaseAction;
use HiEvents\Models\Order;
use HiEvents\Services\Domain\Payment\Gateway\OrderPaymentReconciler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lets the checkout poll for the outcome of an asynchronous (redirect) payment.
 *
 * With `?verify=1` the endpoint additionally asks the provider for the current status
 * of every outstanding payment. This is the safety net for a webhook that never
 * arrived (unreachable notify URL, provider outage, delayed delivery): the buyer has
 * just come back from the provider's page, so the outcome is knowable. The state
 * change goes through the same mark-as-paid transition as the webhook and the
 * organizer's manual confirmation, so a payment already applied is never applied
 * twice.
 */
class GetPaymentStatusActionPublic extends BaseAction
{
    public function __construct(
        private readonly OrderPaymentReconciler $orderPaymentReconciler,
    ) {
    }

    public function __invoke(Request $request, int $eventId, string $orderShortId): JsonResponse
    {
        $order = Order::query()
            ->where('short_id', $orderShortId)
            ->where('event_id', $eventId)
            ->first();

        abort_if($order === null, 404, 'Order not found');

        $verified = $request->boolean('verify') ? $this->orderPaymentReconciler->reconcile($order) : false;

        $order->refresh();

        $payments = DB::table('order_payments')
            ->where('order_id', $order->id)
            ->orderByDesc('updated_at')
            ->get(['provider', 'provider_reference', 'status', 'amount', 'currency', 'updated_at']);

        return response()->json([
            'data' => [
                'order_short_id' => $order->short_id,
                'order_status' => $order->status,
                'payment_status' => $order->payment_status,
                'verified' => $verified,
                'payments' => $payments,
            ],
        ]);
    }
}
