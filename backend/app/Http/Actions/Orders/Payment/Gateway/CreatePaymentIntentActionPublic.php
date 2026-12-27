<?php

namespace HiEvents\Http\Actions\Orders\Payment\Gateway;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Models\Order;
use HiEvents\Services\Application\Handlers\Order\DTO\GetOrderPublicDTO;
use HiEvents\Services\Application\Handlers\Order\GetOrderPublicHandler;
use HiEvents\Services\Domain\Payment\Gateway\OrderPaymentReconciler;
use HiEvents\Services\Domain\Payment\Gateway\PaymentGatewayRegistry;
use HiEvents\Services\Domain\Payment\Gateway\PaymentRequestFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Starts a payment for an existing order with any registered provider.
 * The amount always comes from the persisted order, never from the request.
 *
 * The same endpoint is used for retries after an unsuccessful payment: each call
 * gets its own provider reference (PayU rejects duplicate extOrderId values), and
 * the order must still be payable — an expired or already settled order is refused.
 */
class CreatePaymentIntentActionPublic extends BaseAction
{
    public const ERROR_ALREADY_PAID = 'ORDER_ALREADY_PAID';

    public function __construct(
        private readonly GetOrderPublicHandler $getOrderPublicHandler,
        private readonly PaymentRequestFactory $paymentRequestFactory,
        private readonly OrderPaymentReconciler $orderPaymentReconciler,
    ) {
    }

    public function __invoke(Request $request, int $eventId, string $orderShortId, string $provider): JsonResponse
    {
        $providerEnum = PaymentProviders::tryFrom(strtoupper($provider));

        abort_if($providerEnum === null, 404, 'Unknown payment provider');

        if ($providerEnum === PaymentProviders::OFFLINE) {
            abort(422, 'Offline payments do not need a payment intent');
        }

        $gateway = PaymentGatewayRegistry::fromConfig()->get($providerEnum);

        abort_unless($gateway->isConfigured(), 422, 'This payment provider is not configured');

        $order = $this->getOrderPublicHandler->handle(new GetOrderPublicDTO(
            eventId: $eventId,
            orderShortId: $orderShortId,
            includeEventInResponse: false,
        ));

        $this->assertOrderCanBePaid($order);

        if ($order->isOrderCompleted() || $order->getPaymentStatus() === OrderPaymentStatus::PAYMENT_RECEIVED->name) {
            return $this->alreadyPaidResponse();
        }

        abort_unless($gateway->supportsCurrency($order->getCurrency()), 422, 'Unsupported currency for this provider');

        $attempt = $this->attemptNumber((int) $order->getId(), $providerEnum);

        if ($attempt > 1 && $this->earlierAttemptWasPaid((int) $order->getId())) {
            return $this->alreadyPaidResponse();
        }

        $paymentRequest = $this->paymentRequestFactory->fromOrder(
            order: $order,
            provider: $providerEnum,
            eventId: $eventId,
            buyerIp: $request->ip(),
            returnBaseUrl: $request->getSchemeAndHttpHost(),
            attempt: $attempt,
        );

        try {
            $payment = $gateway->createPayment($paymentRequest);
        } catch (Throwable $exception) {
            report($exception);
            abort(502, __('Could not start the payment with the payment provider. Please try again or contact the event organizer.'));
        }

        DB::table('order_payments')->updateOrInsert(
            [
                'provider' => $providerEnum->value,
                'provider_reference' => $payment->providerReference,
            ],
            [
                'order_id' => $order->getId(),
                'status' => 'PENDING',
                'amount' => $order->getTotalGross(),
                'currency' => $order->getCurrency(),
                'raw_payload' => json_encode($payment->rawResponse),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        return response()->json([
            'data' => [
                'provider' => $providerEnum->value,
                'reference' => $payment->providerReference,
                'redirect_url' => $payment->redirectUrl,
                'client_secret' => $payment->clientSecret,
            ],
        ]);
    }

    private function assertOrderCanBePaid($order): void
    {
        if ($order->isOrderCancelled() || $order->getStatus() === OrderStatus::ABANDONED->name) {
            abort(422, __('This order has been cancelled. Please start a new order.'));
        }

        if ($order->isOrderReserved() && $order->isReservedOrderExpired()) {
            abort(422, __('This order has expired. Please start a new order.'));
        }
    }

    private function alreadyPaidResponse(): JsonResponse
    {
        return response()->json([
            'message' => __('This order has already been paid.'),
            'error_code' => self::ERROR_ALREADY_PAID,
        ], 409);
    }

    /**
     * Before charging again, ask the provider about earlier attempts: a payment that
     * actually went through (its webhook never arrived, the verify on return failed)
     * must settle the order instead of letting the buyer pay a second time.
     */
    private function earlierAttemptWasPaid(int $orderId): bool
    {
        $order = Order::query()->find($orderId);

        return $order !== null && $this->orderPaymentReconciler->reconcile($order);
    }

    /**
     * Payment attempt number for this order and provider. The first attempt uses the
     * order short id as the provider reference, later ones get a unique suffix.
     */
    private function attemptNumber(int $orderId, PaymentProviders $provider): int
    {
        return DB::table('order_payments')
            ->where('order_id', $orderId)
            ->where('provider', $provider->value)
            ->count() + 1;
    }
}
