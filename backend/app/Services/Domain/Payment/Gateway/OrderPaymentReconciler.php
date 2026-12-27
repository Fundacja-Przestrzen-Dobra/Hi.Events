<?php

namespace HiEvents\Services\Domain\Payment\Gateway;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\Models\Order;
use HiEvents\Services\Application\Handlers\Order\DTO\MarkOrderAsPaidDTO;
use HiEvents\Services\Application\Handlers\Order\MarkOrderAsPaidHandler;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Asks the payment providers about an order's outstanding payments and settles the
 * order when one of them reports the payment as received.
 *
 * Used by the checkout poll (`?verify=1`) when a webhook is late or never arrives, and
 * before starting another payment attempt so a retry can never charge a buyer twice
 * when the previous attempt actually succeeded.
 *
 * The state change goes through the same mark-as-paid transition as the webhook and
 * the organizer's manual confirmation, so a payment already applied is never applied
 * twice.
 */
class OrderPaymentReconciler
{
    public function __construct(
        private readonly MarkOrderAsPaidHandler $markOrderAsPaidHandler,
    ) {
    }

    /**
     * @return bool whether a provider confirmed a payment for this order
     */
    public function reconcile(Order $order): bool
    {
        if ($order->payment_status === OrderPaymentStatus::PAYMENT_RECEIVED->name) {
            return false;
        }

        $outstanding = DB::table('order_payments')
            ->where('order_id', $order->id)
            ->whereIn('status', ['PENDING', 'FAILED'])
            ->orderByDesc('updated_at')
            ->get(['id', 'provider', 'provider_reference']);

        if ($outstanding->isEmpty()) {
            return false;
        }

        $registry = PaymentGatewayRegistry::fromConfig();

        foreach ($outstanding as $payment) {
            $provider = PaymentProviders::tryFrom(strtoupper((string) $payment->provider));

            if ($provider === null || $provider === PaymentProviders::OFFLINE) {
                continue;
            }

            try {
                $gateway = $registry->get($provider);
            } catch (Throwable $exception) {
                report($exception);
                continue;
            }

            if (! $gateway->isConfigured()) {
                continue;
            }

            try {
                $status = $gateway->fetchStatus((string) $payment->provider_reference);
            } catch (Throwable $exception) {
                // A provider we cannot reach must not turn the checkout poll into an
                // error: a webhook or a later poll will settle the payment.
                report($exception);
                continue;
            }

            DB::table('order_payments')->where('id', $payment->id)->update([
                'status' => $status->status->value,
                'raw_payload' => json_encode($status->rawResponse),
                'updated_at' => now(),
            ]);

            if (! $status->isPaid()) {
                continue;
            }

            Order::query()
                ->where('id', $order->id)
                ->whereNull('payment_provider')
                ->update(['payment_provider' => $provider->value]);

            try {
                $this->markOrderAsPaidHandler->handle(new MarkOrderAsPaidDTO(
                    eventId: (int) $order->event_id,
                    orderId: (int) $order->id,
                    allowReservedOrder: true,
                ));
            } catch (Throwable $exception) {
                // An order that is already paid raises a conflict — a success here.
                report($exception);
            }

            return true;
        }

        return false;
    }
}
