<?php

namespace HiEvents\Services\Application\Handlers\Order\Payment\PayU;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\Status\OrderRefundStatus;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Mail\Order\OrderRefunded;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRefundRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\DTO\RefundOrderDTO;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Domain\Order\OrderCancelService;
use HiEvents\Services\Domain\Payment\Gateway\DTO\PaymentEventStatus;
use HiEvents\Services\Domain\Payment\Gateway\DTO\RefundRequestDTO;
use HiEvents\Services\Domain\Payment\Gateway\PaymentGatewayRegistry;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use HiEvents\Values\MoneyValue;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

/**
 * Refunds a PayU-paid order through the PayU refund API (POST .../orders/{orderId}/refunds).
 *
 * PayU keeps the provider order id in order_payments.provider_reference (the same reference
 * used for the payment intent), so the refund is issued against that reference and recorded
 * in order_refunds / orders.total_refunded / orders.refund_status just like offline refunds.
 */
class RefundPayuOrderHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderRefundRepositoryInterface $orderRefundRepository,
        private readonly EventRepositoryInterface $eventRepository,
        private readonly Mailer $mailer,
        private readonly OrderCancelService $orderCancelService,
        private readonly EventStatisticsRefundService $eventStatisticsRefundService,
        private readonly DomainEventDispatcherService $domainEventDispatcherService,
        private readonly DatabaseManager $databaseManager,
    ) {
    }

    /**
     * @throws RefundNotPossibleException
     * @throws Throwable
     */
    public function handle(RefundOrderDTO $refundOrderDTO): OrderDomainObject
    {
        return $this->databaseManager->transaction(fn () => $this->refundOrder($refundOrderDTO));
    }

    private function refundOrder(RefundOrderDTO $dto): OrderDomainObject
    {
        $order = $this->orderRepository->findFirstWhere([
            OrderDomainObjectAbstract::EVENT_ID => $dto->event_id,
            OrderDomainObjectAbstract::ID => $dto->order_id,
        ]);

        if (! $order) {
            throw new ResourceNotFoundException(__('Order :id not found for event :eventId', [
                'id' => $dto->order_id,
                'eventId' => $dto->event_id,
            ]));
        }

        $this->validateRefundability($order, $dto->amount);

        $payment = DB::table('order_payments')
            ->where('order_id', $order->getId())
            ->where('provider', PaymentProviders::PAYU->value)
            ->where('status', PaymentEventStatus::PAID->value)
            ->orderByDesc('updated_at')
            ->first(['id', 'provider_reference']);

        if ($payment === null) {
            throw new RefundNotPossibleException(__('This order was not paid through PayU.'));
        }

        $amount = MoneyValue::fromFloat($dto->amount, $order->getCurrency());

        $gateway = PaymentGatewayRegistry::fromConfig()->get(PaymentProviders::PAYU);

        if (! $gateway->isConfigured()) {
            throw new RefundNotPossibleException(__('PayU is not configured.'));
        }

        try {
            $result = $gateway->refund(new RefundRequestDTO(
                providerReference: (string) $payment->provider_reference,
                amount: $amount,
                description: sprintf('Zwrot zamówienia %s', $order->getShortId()),
            ));
        } catch (Throwable $exception) {
            throw new RefundNotPossibleException(__('PayU refund failed: :message', [
                'message' => $exception->getMessage(),
            ]));
        }

        if (! $result->success) {
            throw new RefundNotPossibleException(__('PayU refund failed: :message', [
                'message' => $result->message ?? __('unknown error'),
            ]));
        }

        if ($dto->cancel_order && ! $order->isOrderCancelled()) {
            $this->orderCancelService->cancelOrder($order);
        }

        $refundedAmount = $amount->toFloat();
        $refundId = $result->providerReference ?: 'payu_' . Str::uuid()->toString();

        $this->orderRefundRepository->create([
            'order_id' => $order->getId(),
            'payment_provider' => PaymentProviders::PAYU->value,
            'refund_id' => $refundId,
            'amount' => $refundedAmount,
            'currency' => $order->getCurrency(),
            'status' => 'succeeded',
            'metadata' => [
                'notify_buyer' => $dto->notify_buyer,
                'payu_response' => $result->rawResponse,
            ],
        ]);

        $this->orderRepository->increment(
            id: $order->getId(),
            column: OrderDomainObjectAbstract::TOTAL_REFUNDED,
            amount: $refundedAmount,
        );

        $refundStatus = $refundedAmount + $order->getTotalRefunded() >= $order->getTotalGross()
            ? OrderRefundStatus::REFUNDED->name
            : OrderRefundStatus::PARTIALLY_REFUNDED->name;

        $this->orderRepository->updateFromArray($order->getId(), [
            OrderDomainObjectAbstract::REFUND_STATUS => $refundStatus,
            OrderDomainObjectAbstract::PAYMENT_PROVIDER => PaymentProviders::PAYU->value,
        ]);

        $this->eventStatisticsRefundService->updateForRefund($order, $amount);

        $this->domainEventDispatcherService->dispatch(
            new OrderEvent(
                type: DomainEventType::ORDER_REFUNDED,
                orderId: $order->getId(),
            ),
        );

        if ($dto->notify_buyer && $order->getEmail() !== null) {
            $this->notifyBuyer($order, $amount);
        }

        return $this->orderRepository->findById($order->getId());
    }

    /**
     * @throws RefundNotPossibleException
     */
    private function validateRefundability(OrderDomainObject $order, float $amount): void
    {
        if ($order->getRefundStatus() === OrderRefundStatus::REFUNDED->name) {
            throw new RefundNotPossibleException(__('This order has already been fully refunded.'));
        }

        if ($order->getRefundStatus() === OrderRefundStatus::REFUND_PENDING->name) {
            throw new RefundNotPossibleException(
                __("There is already a refund pending for this order.\n                Please wait for the refund to be processed before requesting another one.")
            );
        }

        if ($amount <= 0) {
            throw new RefundNotPossibleException(__('The refund amount cannot exceed the amount available to refund.'));
        }

        if ($amount > $order->getTotalGross() - $order->getTotalRefunded()) {
            throw new RefundNotPossibleException(__('The refund amount cannot exceed the amount available to refund.'));
        }
    }

    private function notifyBuyer(OrderDomainObject $order, MoneyValue $amount): void
    {
        $event = $this->eventRepository
            ->loadRelation(new Relationship(domainObject: OrganizerDomainObject::class, name: 'organizer'))
            ->loadRelation(EventSettingDomainObject::class)
            ->findById($order->getEventId());

        $this->mailer
            ->to($order->getEmail())
            ->locale($order->getLocale())
            ->send(new OrderRefunded(
                order: $order,
                event: $event,
                organizer: $event->getOrganizer(),
                eventSettings: $event->getEventSettings(),
                refundAmount: $amount,
            ));
    }
}
