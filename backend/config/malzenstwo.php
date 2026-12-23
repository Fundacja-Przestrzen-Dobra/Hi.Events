<?php

/*
 * Fundacja Przestrzeń Dobra additions (see CHANGES.md).
 *
 * Payment providers are pluggable: each provider value from PaymentProviders
 * maps to a class implementing PaymentGatewayInterface. Adding a provider is a
 * configuration entry plus the implementation — checkout code stays untouched.
 * An implementation whose credentials are missing reports isConfigured() = false
 * and is simply not offered.
 */

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\Services\Domain\Payment\Gateway\Offline\OfflinePaymentGateway;
use HiEvents\Services\Domain\Payment\Gateway\PayU\PayuGateway;

return [
    'payment_gateways' => [
        PaymentProviders::OFFLINE->value => OfflinePaymentGateway::class,
        PaymentProviders::PAYU->value => PayuGateway::class,
        // Stripe: wrapped in the same contract before it can be registered here.
    ],

    'payu' => [
        'pos_id' => env('PAYU_POS_ID'),
        'client_id' => env('PAYU_CLIENT_ID'),
        'client_secret' => env('PAYU_CLIENT_SECRET'),
        'second_key' => env('PAYU_SECOND_KEY'),
        'sandbox' => (bool) env('PAYU_SANDBOX', true),
    ],

    /*
     * Standard registration questions copied into every newly created event of the
     * given organizer (keyed by organizer id; Fundacja Przestrzeń Dobra = 1).
     * Extra event-specific questions can still be added in the panel — these are only
     * the baseline (spouse's first name, spouse informed, terms & privacy acceptance).
     */
    'default_event_questions' => [
        1 => [
            [
                'title' => 'Imię współmałżonka / współmałżonki',
                'description' => 'Podaj wyłącznie imię współmałżonka lub współmałżonki — nazwisko nie jest potrzebne.',
                'type' => 'SINGLE_LINE_TEXT',
                'required' => true,
                'options' => null,
            ],
            [
                'title' => 'Oświadczenie o poinformowaniu współmałżonka',
                'description' => 'Potwierdzenie nie jest zgodą współmałżonka na przetwarzanie danych — dotyczy obowiązku poinformowania go o przekazaniu imienia Fundacji.',
                'type' => 'CHECKBOX',
                'required' => true,
                'options' => [
                    'Potwierdzam, że poinformowałem/am współmałżonka o przekazaniu jego/jej imienia Fundacji Przestrzeni Dobra oraz o przetwarzaniu tych danych zgodnie z polityką prywatności.',
                ],
            ],
            [
                'title' => 'Regulamin i polityka prywatności',
                'description' => '<p>Przeczytaj przed zapisem: <a href="https://malzenstwo.org/regulamin-zapisu">Regulamin zapisów</a> · <a href="https://malzenstwo.org/prywatnosc">Polityka prywatności</a></p>',
                'type' => 'CHECKBOX',
                'required' => true,
                'options' => [
                    'Potwierdzam, że zapoznałem/am się z Regulaminem zapisów oraz Polityką prywatności i akceptuję ich postanowienia.',
                ],
            ],
        ],
    ],
];
