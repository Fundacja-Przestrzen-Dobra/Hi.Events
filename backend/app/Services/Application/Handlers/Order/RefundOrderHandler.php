<?php

namespace HiEvents\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\DTO\RefundOrderDTO;
use HiEvents\Services\Application\Handlers\Order\Payment\Offline\RefundOfflineOrderHandler;
use HiEvents\Services\Application\Handlers\Order\Payment\PayU\RefundPayuOrderHandler;
use HiEvents\Services\Application\Handlers\Order\Payment\Stripe\RefundOrderHandler as RefundStripeOrderHandler;
use HiEvents\Services\Domain\Payment\Gateway\DTO\PaymentEventStatus;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

class RefundOrderHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly RefundStripeOrderHandler $refundStripeOrderHandler,
        private readonly RefundOfflineOrderHandler $refundOfflineOrderHandler,
        private readonly RefundPayuOrderHandler $refundPayuOrderHandler,
    ) {}

    /**
     * @throws RefundNotPossibleException
     * @throws Throwable
     */
    public function handle(RefundOrderDTO $refundOrderDTO): OrderDomainObject
    {
        $order = $this->orderRepository->findFirstWhere([
            OrderDomainObjectAbstract::EVENT_ID => $refundOrderDTO->event_id,
            OrderDomainObjectAbstract::ID => $refundOrderDTO->order_id,
        ]);

        if (! $order) {
            throw new ResourceNotFoundException(__('Order :id not found for event :eventId', [
                'id' => $refundOrderDTO->order_id,
                'eventId' => $refundOrderDTO->event_id,
            ]));
        }

        if ($order->isPaidOutsidePlatform()) {
            return $this->refundOfflineOrderHandler->handle($refundOrderDTO);
        }

        return match ($this->resolvePaymentProvider($order)) {
            PaymentProviders::PAYU->name => $this->refundPayuOrderHandler->handle($refundOrderDTO),
            PaymentProviders::STRIPE->name => $this->refundStripeOrderHandler->handle($refundOrderDTO),
            default => throw new RefundNotPossibleException(__('This order cannot be refunded automatically.')),
        };
    }

    /**
     * Orders paid through a redirected provider carry the provider in order_payments; the
     * orders.payment_provider column is only set when the payment settles. Fall back to the
     * paid payment row so orders settled before that column was populated can still be refunded.
     */
    private function resolvePaymentProvider(OrderDomainObject $order): ?string
    {
        $provider = $order->getPaymentProvider();

        if ($provider !== null && $provider !== '') {
            return $provider;
        }

        $payment = DB::table('order_payments')
            ->where('order_id', $order->getId())
            ->where('status', PaymentEventStatus::PAID->value)
            ->orderByDesc('updated_at')
            ->first(['provider']);

        return $payment?->provider;
    }
}
