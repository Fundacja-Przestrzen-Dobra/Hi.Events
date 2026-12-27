<?php

namespace HiEvents\Services\Domain\Payment\Gateway\PayU;

use HiEvents\Services\Domain\Payment\Gateway\DTO\CreatePaymentRequestDTO;
use HiEvents\Services\Domain\Payment\Gateway\DTO\CreatePaymentResponseDTO;
use HiEvents\Services\Domain\Payment\Gateway\DTO\PaymentEventStatus;
use HiEvents\Services\Domain\Payment\Gateway\DTO\PaymentStatusDTO;
use HiEvents\Services\Domain\Payment\Gateway\DTO\RefundRequestDTO;
use HiEvents\Services\Domain\Payment\Gateway\DTO\RefundResultDTO;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for the PayU GPO Europe REST API.
 *
 * Amounts are passed as MoneyValue and converted to minor units (grosze) here —
 * PayU expects the lowest currency unit as a string. Nothing in this class
 * trusts a client-supplied amount: callers build the value from the order.
 */
class PayuClient
{
    private const TOKEN_CACHE_KEY = 'payu:oauth_token';

    public function __construct(
        private readonly string $posId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $baseUrl = 'https://secure.payu.com',
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            posId: (string) config('malzenstwo.payu.pos_id'),
            clientId: (string) config('malzenstwo.payu.client_id'),
            clientSecret: (string) config('malzenstwo.payu.client_secret'),
            baseUrl: config('malzenstwo.payu.sandbox', true)
                ? 'https://secure.snd.payu.com'
                : 'https://secure.payu.com',
        );
    }

    public function createOrder(CreatePaymentRequestDTO $request): CreatePaymentResponseDTO
    {
        $payload = [
            'notifyUrl' => $request->notifyUrl,
            'continueUrl' => $request->returnUrl,
            'customerIp' => $request->buyerIp,
            'merchantPosId' => $this->posId,
            'description' => $request->description,
            'currencyCode' => $request->currencyCode,
            'totalAmount' => (string) $request->amount->toMinorUnit(),
            // PayU requires extOrderId to be unique per POS, so retries of the same order
            // arrive with a suffixed merchant reference (see PaymentRequestFactory).
            'extOrderId' => $request->providerOrderReference ?? $request->orderShortId,
            'products' => array_map(
                fn (array $product): array => [
                    'name' => $product['name'],
                    'unitPrice' => (string) $product['unitPrice']->toMinorUnit(),
                    'quantity' => (string) $product['quantity'],
                ],
                $request->products
            ),
        ];

        if ($request->buyerEmail !== null) {
            $payload['buyer'] = array_filter([
                'email' => $request->buyerEmail,
                'firstName' => $request->buyerFirstName,
                'lastName' => $request->buyerLastName,
                'language' => $request->buyerLanguage ?? 'pl',
            ], static fn ($value) => $value !== null && $value !== '');
        }

        // PayU answers the redirect flow with 302 + Location: <hosted page>. Do not
        // follow it here — we need the URL to send the buyer to, not the page itself.
        $response = $this->client()
            ->withOptions(['allow_redirects' => false])
            ->post('/api/v2_1/orders', $payload);

        // PayU answers 302 with the hosted-page URL in the Location header for the
        // redirect flow; some configurations return 201 with redirectUri in the body.
        $body = $response->json() ?? [];
        $redirectUri = $body['redirectUri'] ?? $response->header('Location');
        $orderId = $body['orderId'] ?? null;

        // A bare 302 carries the order id in the hosted-page query string only.
        if ($orderId === null && is_string($redirectUri) && $redirectUri !== '') {
            parse_str((string) parse_url($redirectUri, PHP_URL_QUERY), $query);
            $orderId = $query['orderId'] ?? null;
        }

        if ($orderId === null || $redirectUri === null || $redirectUri === '') {
            throw new RuntimeException(sprintf(
                'PayU did not return an order id and redirect URL (HTTP %d): %s',
                $response->status(),
                mb_substr(strip_tags($response->body()), 0, 300)
            ));
        }

        return new CreatePaymentResponseDTO(
            providerReference: (string) $orderId,
            redirectUrl: (string) $redirectUri,
            rawResponse: $body,
        );
    }

    public function getOrder(string $payuOrderId): PaymentStatusDTO
    {
        $status = $this->fetchOrder($payuOrderId);

        // POS accounts with auto-receive disabled (the public sandbox POS among them) leave
        // an authorised payment in WAITING_FOR_CONFIRMATION and expect the shop to capture
        // it. Capture it right away so the payment settles like it does with auto-receive on.
        $rawStatus = strtoupper((string) ($status->rawResponse['orders'][0]['status'] ?? ''));
        if ($rawStatus === 'WAITING_FOR_CONFIRMATION' && $this->captureOrder($payuOrderId)) {
            $refreshed = $this->fetchOrder($payuOrderId);
            if ($refreshed->status !== PaymentEventStatus::PENDING) {
                return $refreshed;
            }
        }

        return $status;
    }

    private function fetchOrder(string $payuOrderId): PaymentStatusDTO
    {
        $response = $this->client()->get('/api/v2_1/orders/' . rawurlencode($payuOrderId));
        $body = $response->json() ?? [];
        $order = $body['orders'][0] ?? [];

        return new PaymentStatusDTO(
            providerReference: $payuOrderId,
            status: $this->mapStatus((string) ($order['status'] ?? '')),
            rawResponse: $body,
        );
    }

    public function captureOrder(string $payuOrderId): bool
    {
        // PayU requires an explicitly empty body with Content-Type: application/json;
        // a missing/JSON array body returns ERROR_SYNTAX (Bad syntax).
        $response = $this->client()
            ->withBody('', 'application/json')
            ->post('/api/v2_1/orders/' . rawurlencode($payuOrderId) . '/captures');
        $body = $response->json() ?? [];
        $statusCode = strtoupper((string) ($body['status']['statusCode'] ?? ''));

        return $response->successful() && ($statusCode === '' || $statusCode === 'SUCCESS');
    }

    public function refund(string $payuOrderId, RefundRequestDTO $request): RefundResultDTO
    {
        // PayU expects the refund data nested under "refund" (a bare object is rejected
        // with "field: refund, may not be null").
        $response = $this->client()->post(
            '/api/v2_1/orders/' . rawurlencode($payuOrderId) . '/refunds',
            [
                'refund' => [
                    'description' => $request->description,
                    'amount' => (string) $request->amount->toMinorUnit(),
                    'currencyCode' => $request->amount->getMoney()->getCurrency()->getCurrencyCode(),
                ],
            ]
        );

        $body = $response->json() ?? [];

        $statusCode = strtoupper((string) ($body['status']['statusCode'] ?? ''));
        $successful = $response->successful() && ($statusCode === '' || $statusCode === 'SUCCESS');

        return new RefundResultDTO(
            success: $successful,
            providerReference: $body['refund']['refundId'] ?? null,
            message: $body['status']['statusDesc']
                ?? $body['refund']['status']
                ?? ($successful ? null : mb_substr(strip_tags($response->body()), 0, 300)),
            rawResponse: $body,
        );
    }

    public function mapStatus(string $payuStatus): PaymentEventStatus
    {
        return match (strtoupper($payuStatus)) {
            'COMPLETED' => PaymentEventStatus::PAID,
            'CANCELED', 'REJECTED', 'TIMEOUT' => PaymentEventStatus::FAILED,
            'REFUND', 'REFUNDED' => PaymentEventStatus::REFUNDED,
            default => PaymentEventStatus::PENDING,
        };
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->accessToken())
            ->acceptJson()
            ->asJson()
            ->timeout(20);
    }

    private function accessToken(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = Http::baseUrl($this->baseUrl)
            ->asForm()
            ->acceptJson()
            ->timeout(20)
            ->post('/pl/standard/user/oauth/authorize', [
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ]);

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('PayU OAuth failed: ' . $response->body());
        }

        // PayU tokens live ~12h; refresh well before that.
        Cache::put(self::TOKEN_CACHE_KEY, $token, now()->addMinutes(10));

        return $token;
    }
}
