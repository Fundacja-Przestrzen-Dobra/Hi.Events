import {usePollGetOrderPublic} from "../../../../queries/usePollGetOrderPublic.ts";
import {useNavigate, useParams} from "react-router";
import {useEffect, useRef, useState} from "react";
import classes from './PaymentReturn.module.scss';
import {t} from "@lingui/macro";
import {useGetOrderPaymentStatusPublic} from "../../../../queries/useGetOrderPaymentStatusPublic.ts";
import {CheckoutContent} from "../../../layouts/Checkout/CheckoutContent";
import {eventCheckoutPath, eventHomepagePath} from "../../../../utilites/urlHelper.ts";
import {HomepageInfoMessage} from "../../../common/HomepageInfoMessage";
import {isSsr} from "../../../../utilites/helpers.ts";
import {trackEvent, AnalyticsEvents} from "../../../../utilites/analytics.ts";
import {Button} from "@mantine/core";
import {IconArrowLeft, IconCreditCard} from "@tabler/icons-react";
import {orderClientPublic} from "../../../../api/order.client.ts";
import {showError} from "../../../../utilites/notifications.tsx";

/** How long we wait for the provider's webhook before asking the provider ourselves. */
const WAIT_FOR_WEBHOOK_MS = 10000;
/**
 * A redirect payment can take a few seconds to show up as settled on the provider's
 * side (e.g. PayU's capture confirmation), so a single failed check is not final —
 * keep asking the provider for a while before telling the buyer the payment failed.
 */
const KEEP_VERIFYING_MS = 40000;
const VERIFY_INTERVAL_MS = 4000;

type PaymentReturnPhase = 'waiting' | 'verifying' | 'unconfirmed';

/**
 * This component is responsible for handling the return from the payment provider.
 * The provider sends a webhook to the backend, which moves the order to 'COMPLETED'.
 * If the webhook is delayed or never arrives, we poll the order status and, once the
 * short wait is over, ask the backend to verify the payment with the provider
 * (`verify=1`, repeated for a while). The backend settles the order through the same
 * transition the webhook uses, so a payment is never applied twice.
 *
 * A failed (or abandoned on the provider's page) payment must not be a dead end:
 * while the order is still reserved, the buyer can start the payment again with a
 * fresh provider payment — the order stays the same, only the payment attempt is new.
 **/
export const PaymentReturn = () => {
    const {eventId, orderShortId} = useParams();
    const navigate = useNavigate();
    const [phase, setPhase] = useState<PaymentReturnPhase>('waiting');
    const [isRetryingPayment, setIsRetryingPayment] = useState(false);
    const hasTrackedPurchase = useRef(false);

    // While we ask the provider directly, its answer also carries the order status;
    // otherwise we poll the order (waiting for the webhook, or after giving up).
    const {data: order} = usePollGetOrderPublic(
        eventId,
        orderShortId,
        phase !== 'verifying',
        ['event'],
    );

    const paymentStatusQuery = useGetOrderPaymentStatusPublic(
        eventId,
        orderShortId,
        phase !== 'waiting',
        {
            enabled: phase === 'verifying',
            refetchInterval: phase === 'verifying' ? VERIFY_INTERVAL_MS : false,
        },
    );

    const trackPurchaseOnce = () => {
        if (hasTrackedPurchase.current || !order) {
            return;
        }

        hasTrackedPurchase.current = true;
        const totalCents = Math.round((order.total_gross || 0) * 100);
        trackEvent(AnalyticsEvents.PURCHASE_COMPLETED_PAID, {value: totalCents});
    };

    useEffect(() => {
        if (phase !== 'waiting') {
            return;
        }

        const timeout = setTimeout(() => setPhase('verifying'), WAIT_FOR_WEBHOOK_MS);

        return () => clearTimeout(timeout);
    }, [phase]);

    useEffect(() => {
        if (phase !== 'verifying') {
            return;
        }

        const timeout = setTimeout(() => setPhase('unconfirmed'), KEEP_VERIFYING_MS);

        return () => clearTimeout(timeout);
    }, [phase]);

    useEffect(() => {
        if (phase !== 'verifying' || !paymentStatusQuery.isFetched) {
            return;
        }

        const data = paymentStatusQuery.data;

        if (!data) {
            return;
        }

        if (data.order_status === 'COMPLETED') {
            trackPurchaseOnce();
            navigate(eventCheckoutPath(eventId, orderShortId, 'summary'), {replace: true});
            return;
        }

        // Every attempt is already rejected (the provider says failed/cancelled):
        // waiting longer cannot change the outcome, so offer the retry right away.
        const payments = data.payments ?? [];
        if (!payments.some((payment) => payment.status === 'PENDING')) {
            setPhase('unconfirmed');
        }
    }, [phase, paymentStatusQuery.isFetched, paymentStatusQuery.data]);

    useEffect(() => {
        if (isSsr() || !order) {
            return;
        }

        if (order.status === 'COMPLETED') {
            trackPurchaseOnce();
            navigate(eventCheckoutPath(eventId, orderShortId, 'summary'), {replace: true});
        }
        if (order.payment_status === 'PAYMENT_FAILED' || (typeof window !== 'undefined' && window?.location.search.includes('failed'))) {
            navigate(eventCheckoutPath(eventId, orderShortId, 'payment') + '?payment_failed=true');
        }
    }, [order]);

    const isOrderStillPayable = !!order && order.status === 'RESERVED' && !order.is_expired;
    const isPayuEnabled = (order?.event?.settings?.payment_providers ?? []).includes('PAYU');

    const handleRetryPayment = async () => {
        if (!isPayuEnabled) {
            navigate(eventCheckoutPath(eventId, orderShortId, 'payment'));
            return;
        }

        setIsRetryingPayment(true);

        try {
            const response = await orderClientPublic.createProviderPaymentIntent(eventId, orderShortId, 'PAYU');
            const redirectUrl = response.data?.redirect_url;

            if (!redirectUrl) {
                throw new Error('Missing redirect URL');
            }

            // Leave the button in its loading state; the browser is navigating away.
            window.location.assign(redirectUrl);
            return;
        } catch (error: any) {
            if (error?.response?.data?.error_code === 'ORDER_ALREADY_PAID') {
                // The earlier payment did go through — the order is settled, go to the summary.
                navigate(eventCheckoutPath(eventId, orderShortId, 'summary'), {replace: true});
                return;
            }

            showError(error?.response?.data?.message || t`Could not start the payment. Please try again or contact the event organizer.`);
        }

        setIsRetryingPayment(false);
    };

    const handleBackToEvent = () => {
        if (order?.event) {
            navigate(eventHomepagePath(order.event));
            return;
        }
        navigate(`/event/${eventId}`);
    };

    return (
        <CheckoutContent>
            <div className={classes.container}>
                {phase === 'waiting' && (
                    <HomepageInfoMessage
                        status="processing"
                        message={t`We're processing your order. Please wait...`}
                    />
                )}

                {phase === 'verifying' && (
                    <HomepageInfoMessage
                        status="processing"
                        message={t`Almost there! We're just waiting for your payment to be processed. This should only take a few seconds.`}
                    />
                )}

                {phase === 'unconfirmed' && isOrderStillPayable && (
                    <HomepageInfoMessage
                        status="error"
                        message={t`We were unable to confirm your payment. Please try again or contact support.`}
                        subtitle={t`Your places are still reserved. You can try paying again.`}
                        actions={(
                            <>
                                <Button
                                    leftSection={<IconCreditCard size={18}/>}
                                    onClick={handleRetryPayment}
                                    loading={isRetryingPayment}
                                    data-testid="retry-payment-button"
                                >
                                    {t`Try paying again`}
                                </Button>
                                <Button
                                    variant="subtle"
                                    onClick={() => navigate(eventCheckoutPath(eventId, orderShortId, 'payment'))}
                                    disabled={isRetryingPayment}
                                >
                                    {t`Back to payment`}
                                </Button>
                            </>
                        )}
                    />
                )}

                {phase === 'unconfirmed' && !isOrderStillPayable && (
                    <HomepageInfoMessage
                        status="error"
                        message={t`We were unable to confirm your payment. Please try again or contact support.`}
                        subtitle={t`This order can no longer be paid. Please start a new order.`}
                        actions={(
                            <Button
                                variant="subtle"
                                leftSection={<IconArrowLeft size={18}/>}
                                onClick={handleBackToEvent}
                            >
                                {t`Back to event page`}
                            </Button>
                        )}
                    />
                )}
            </div>
        </CheckoutContent>
    );
}

export default PaymentReturn;
