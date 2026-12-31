# Delta against upstream

Fork: `Fundacja-Przestrzen-Dobra/Hi.Events`
Upstream: `HiEventsDev/hi.events`
Baseline: **`v2.2.0`** (merged 2026-11-18; previous baseline `v2.0.0`, `5c7f34876f6d0c881a37a76f6caa583da5779d0e`)

Only deployment files and our own modules live on `malzenstwo`. Application code stays untouched unless a change is
unavoidable; every change to an upstream file is listed here with its reason, so bumping the pinned release stays cheap.

## v1 — deployment files (2026-11-03)

Added:

- `docker-compose.yml` — production stack: application (built from this fork as `hi.events-malzenstwo:v2.0.0-payu`, see
  v6), PostgreSQL 17, Redis 7, volumes for the database and uploaded files; app port bound to `127.0.0.1:8080` for a TLS
  reverse proxy.
- `docker-compose.local.yml` — local stack: same plus Mailpit (e-mail preview), app on `0.0.0.0:8810`.
- `.env.example` — every required variable with placeholder values.
- `DEPLOYMENT.md` — fork description, branch layout, running it, licence and attribution obligations.
- `CHANGES.md` — this file.

Modified (upstream files):

- `README.md` — short note at the top pointing at `DEPLOYMENT.md` and `CHANGES.md`, so it is clear what this fork is and
  where the source of the running version is.
- `.gitignore` — added `/.env` and `/.env.local`. Upstream ignores `frontend/.env`, `backend/.env` and
  `docker/all-in-one/.env` but not the repository-root `.env`, which our compose files read; without this a
  `cp .env.example .env` followed by `git add -A` would commit live credentials.

## v2 — payment provider layer (branch `feature/payu`, in progress)

Added:

- `backend/app/Services/Domain/Payment/Gateway/` — `PaymentGatewayInterface` (redirect and embedded response shapes),
  DTOs (payment request/response, status, webhook event with an idempotency key, refund request/result), and
  `PaymentGatewayRegistry`, which resolves implementations from `config/malzenstwo.php`.
- `.../Gateway/Offline/OfflinePaymentGateway.php` — the existing offline flow expressed through the same contract.
- `.../Gateway/PayU/` — `PayuClient` (OAuth `client_credentials`, order creation with amounts in grosze, status, refunds),
  `PayuGateway` (contract implementation, PLN only) and `PayuWebhookSignatureValidator` (MD5/SHA-256 over the raw body
  with the POS second key).
- `backend/config/malzenstwo.php` — provider map plus the `payu` configuration block (`PAYU_*` env vars).
- `backend/database/migrations/2026_11_05_000001_create_order_payments_table.php` and
  `..._000002_create_payment_webhook_events_table.php` — provider-agnostic payment records and an idempotent webhook inbox.
- Unit tests: registry, offline gateway, PayU client status mapping and grosze conversion, webhook signature validation
  and notification parsing (15 tests). Full upstream Unit suite still passes (2228 tests).

Modified (upstream file):

- `backend/app/DomainObjects/Enums/PaymentProviders.php` — added `PAYU`.

Not yet done in this branch: checkout/routes wiring, applying the new migrations, the frontend redirect step, and the
fake gateway for CI without a provider.

## v3 — checkout wiring (branch `feature/payu`, in progress)

Added:

- `backend/app/Http/Actions/Orders/Payment/Gateway/` — `CreatePaymentIntentActionPublic` (resolves the order, builds the
  request server-side, never trusts a client amount), `GetPaymentStatusActionPublic` (checkout polling) and
  `PaymentWebhookActionPublic` (single endpoint for every provider: verify signature → store in the idempotent inbox →
  apply → mark processed; a duplicate delivery returns `duplicate` and changes nothing).
- `tests/Support/FakePaymentGateway.php` — in-memory gateway so the whole pipeline runs without a live provider.
- `tests/Feature/Payments/PaymentWebhookTest.php` — 5 feature tests against a real database: invalid signature rejected
  (401, nothing stored), valid notification stored and processed, duplicate delivery idempotent, unknown provider and
  offline webhooks rejected, status endpoint 404 for an unknown order.

Modified (upstream file):

- `backend/routes/api.php` — three public routes: `POST .../payments/{provider}/intent`,
  `GET .../payments/status`, `POST /webhooks/payments/{provider}`.

Note for tests: nginx rewrites `/api(/.*)` to `/index.php$1`, so application routes are registered without the `/api`
prefix — feature tests must call `/public/...`, not `/api/public/...`.

## v4 — frontend checkout (branch `feature/payu`)

Added:

- `frontend/src/api/order.client.ts` — `createProviderPaymentIntent` and `findProviderPaymentStatus` (provider-agnostic
  checkout calls against the new endpoints).
- `frontend/src/components/routes/product-widget/Payment/index.tsx` — `PAYU` as a payment method: auto-selected when
  enabled, tab in the selector when more than one provider is enabled, and submit → intent call → `window.location`
  redirect to PayU's hosted page. The method selector now appears whenever two or more providers are enabled (it used to
  require exactly Stripe+offline).
- `frontend/src/types.ts` — `PaymentProvider` union gains `PAYU`.
- `frontend/src/components/routes/event/Settings/Sections/PaymentSettings/index.tsx` — PayU added to the organizer's
  payment-method options, so a provider that the backend already supports can actually be enabled per event.

The return page needed no PayU branch: `PaymentReturn` already polls the order and navigates to the summary when
`order.status === COMPLETED`, which the webhook produces through the shared mark-as-paid transition.

Verification: `tsc --noEmit` clean across the frontend, and the production bundle builds — with the project's own
toolchain: **yarn with the committed `yarn.lock`** (`yarn install --frozen-lockfile && yarn build` under Node 22). Note
that `npm install` in this repository is a dead end (it ignores the lockfile, resolves `@swc/core` versions incompatible
with the pinned `@lingui/swc-plugin` wasm, and then fails on `entry.client.tsx`), and the vite client pass needs a raised
heap (`NODE_OPTIONS=--max-old-space-size=7168`, set in `Dockerfile.all-in-one`) — with Node's default it dies with
"Ineffective mark-compacts near heap limit".

## v5 — sandbox contract verification (branch `feature/payu`)

Verified against the real PayU sandbox (public test POS, `secure.snd.payu.com`): order creation returns an order id and
a hosted-page URL, `extOrderId` is our order short id, and status retrieval reports `PENDING` for a fresh order.

That run found a real bug, fixed here: PayU answers the redirect flow with **302 + `Location`** and Laravel's HTTP client
follows redirects by default, so the client received the hosted page instead of the URL. Order creation now disables
redirect following, reads the URL from the body or the `Location` header, and falls back to the `orderId` query
parameter when a bare 302 carries no body. Error messages now include the HTTP status and a truncated body.

Tests: 16 unit tests (a 302/`Location` regression test was added) and the 5 webhook feature tests remain green; the
upstream Unit suite is green at 2229 tests.

## v6 — settling a payment without a webhook, and an image built from this fork

Added:

- `GetPaymentStatusActionPublic` accepts `?verify=1`: for every outstanding payment it asks the provider for the current
  status and, when the provider reports the payment as settled, applies the same mark-as-paid transition the webhook uses.
  This is the fallback for a webhook that never arrived — and the only path that works locally, where a provider cannot
  reach an instance on a private network. A payment already applied is never applied twice, and a provider that cannot
  be reached never turns the checkout poll into an error.
- `frontend/src/queries/useGetOrderPaymentStatusPublic.ts`; `PaymentReturn` now uses it instead of the Stripe-specific
  intent fallback. After the short wait the page asks the backend to verify with the provider, and only reports a
  failure when the provider does not confirm either.

Modified (upstream files):

- `Dockerfile.all-in-one` — raises the Node heap for the frontend build (see v4).
- `.dockerignore` — excludes `frontend/node_modules`, `frontend/dist`, `backend/vendor`, `backend/node_modules` from the
  build context: the image installs its own dependencies, and shipping a developer's local tree slows the build down.
- `docker-compose.yml` / `docker-compose.local.yml` — the app service now **builds** `hi.events-malzenstwo:v2.0.0-payu`
  from this fork instead of pulling the upstream image. The upstream image does not contain our payment modules, so
  pulling it would silently run code without PayU.

## v7 — first live run: the checkout reaches PayU

Verified in a browser against the running stack: the payment step offers **PayU** and **Przelew** (Stripe is gone),
"Pay PLN 200.00" redirects to PayU's hosted sandbox page showing the right amount and buyer e-mail, and the order is
recorded in `order_payments` with status `PENDING`.

That run found two bugs the gateway unit tests could not see, both in the mapping from a stored order to a provider
request — order items are a domain-object collection (passing them to `array_map` threw a `TypeError`, HTTP 500) and the
line-item name was read through a non-existent `getName()` instead of `getItemName()`. The mapping now lives in
`PaymentRequestFactory` with its own unit tests.

Deployment note: the SPA calls the API at `VITE_API_URL_CLIENT`. Opening the app on a host that differs from the one in
that variable (for example `127.0.0.1` while the variable says the LAN address) makes every API call cross-origin and the
payment step renders "No payment methods are currently available" — the frontend never gets the event settings. Portal
links must therefore use the same host the instance is configured with.

## v8 — a paid online order is completed; instance language

A real sandbox payment exposed the gap: PayU confirmed 700 PLN, the payment row became `PAID`,
and the order stayed `RESERVED` — the buyer saw "we could not confirm your payment". The shared
mark-as-paid transition only accepted an order awaiting an offline transfer. It now accepts a
reserved order when the caller is an online provider (the provider's confirmation is the
authority): the order becomes `COMPLETED`, attendees `ACTIVE`, and the confirmation e-mail goes
out. Both the webhook and the verify-on-return path pass the flag.

Also in this change:

- `VITE_DEFAULT_LOCALE` — an instance default language that wins over the browser's
  Accept-Language but never over the visitor's own choice. Set to `pl` here, so the checkout is
  Polish for visitors whose browser is not.
- The dead Stripe tab is no longer rendered in the payment step (it showed up as a useless
  "Online" option next to PayU), and the PayU notice is Polish.
- Remaining seats: the registration system publishes the count when the organizer enables it
  (`show_quantity_remaining` / `show_available_occurrence_capacity`); `999999999` means
  "no limit". The portal's catalogue reads it, so cards show how many places are left.

## v9 — our branding, one section per event, and a readable weekend

- **Favicon and web-app icon** are ours (`frontend/public/manifest-icons/*`, rendered from the
  portal's mark), and `site.webmanifest` carries our name and accent colour. The licence
  (`LICENCE`, first 11 lines) protects one thing only — the visible "Powered by Hi.Events"
  attribution in the footer of pages and e-mails, linked to https://hi.events — and never
  mentions icons, the logo or colours. That attribution stays exactly where it was.
- **One section per event.** Each run of the example-events script used to create a fresh
  "Zapisy" category, so the event page grew a second, empty one next to an empty "Bilety";
  the catalogue became "Bilety / Brak dostępnych biletów / Zapisy / Brak dostępnych produktów".
  The script now reuses a category named "Zapisy" when one exists, and empty "Bilety" categories
  are hidden on our events.
- **A weekend no longer reads as one evening.** For a range that crosses midnight the end used
  to be printed as "15. lut 14:00" beside the start's full day, so "sobota, 13 lutego 2027 ·
  17:00 – 15. lut 14:00" was easy to misread. The end now carries its own day: "17:00 –
  poniedziałek, 15 lutego 2027, 14:00".
- **`pl` catalogue**: "Tickets" is "Zapisy" (the event page's own region label), so no screen
  mixes "bilety" with "zapisy". The remaining catalogue is still untouched upstream text.

## v10 — the instance wears our brand, and an optional box stops looking required

- **Branding comes from the environment, not from code.** The app renders `window.hievents` from the
  container's `VITE_*` variables at request time, so `VITE_APP_NAME`, `VITE_APP_LOGO_LIGHT`,
  `VITE_APP_LOGO_DARK`, `VITE_APP_PRIMARY_COLOR`, `VITE_APP_SECONDARY_COLOR`, `VITE_APP_FAVICON`,
  `VITE_TOS_URL` and `VITE_PRIVACY_URL` in the stack's env file are enough; only the logo files
  (`frontend/public/logos/malzenstwo-*.svg`) needed this rebuild. The “Powered by Hi.Events”
  attribution in the footer is untouched, and the terms/privacy links now point at the organizer's
  own documents instead of hi.events'.
- **The marketing opt-in no longer reads as mandatory.** It sat directly under the required consent
  question, so that question's asterisk looked like it belonged to the opt-in: there is now a divider
  and a Polish “Opcjonalnie — możesz to zmienić w każdej chwili.” beneath the label.
- Event/page colours live in the database (`event_settings.homepage_*`, `homepage_theme_settings`,
  `ticket_design_settings`, `organizer_settings.homepage_theme_settings`); they now carry the portal's
  navy and muted gold, so the public event page matches malzenstwo.org.

## v11 — upstream v2.2.0 (merge, 2026-11-18)

Upstream shipped v2.1.0 and v2.2.0 on top of our baseline: 677 files, +99k lines. The two
releases bring a rebuilt registration-questions builder (conditional questions, field
locking, a question logic module), offline-payment reporting with payment links, a reworked
order/checkout flow, an MCP server, and a Czech translation.

**How:** merged, not rebased. Rebasing our 22 commits would have meant 22 conflict
resolutions; a merge resolves the same files once and keeps the history readable. Merge
commit `3b0feee0`, branch `update/v2.2.0`.

Files that both sides touched (the whole conflict surface, and what we kept):

| file | resolution |
| --- | --- |
| `frontend/src/api/order.client.ts` | both sides only added methods — ours (`createProviderPaymentIntent`, `findProviderPaymentStatus`) and theirs (`createPaymentLink`, `reportOfflinePayment`) |
| `frontend/src/components/routes/product-widget/Payment/index.tsx` | upstream's naming (`checkoutEvent`) and `isPayingLater`; our flags, PayU method card and PayU/Przelew tabs. Their `isEventFetched` is gone from the file, so the "no methods" guard uses `isOrderFetched`; their offline component's new `isPayer` prop replaces our `event` prop |
| `frontend/src/components/routes/product-widget/CollectInformation/index.tsx` | upstream's `LockedFields` wrapper **and** our separator plus "optional" line above the marketing opt-in |
| `frontend/src/locales.ts` | upstream's locale list (adds `cs`) plus our `getConfig` import |
| `.gitignore` | both rulesets: `/.env`, `/.env.local` here, `.cloudflare/` upstream |

**Consequences worth knowing:**

- Payment links (v2.2.0) are gated on Stripe in the checkout; this deployment offers PayU
  and bank transfer, so the flow stays dormant. Enabling it later is a one-line change
  (`canCreatePaymentLink` checking `PAYU`), not a rewrite.
- Stripe's code path is still present but unreachable, exactly as before the merge.
- Upstream's new conditional-question machinery is unreachable only if we turn it off in
  settings; on by default it works as shipped, and our checkout keeps our consent copy.
- The image tag is now `hi.events-malzenstwo:v2.2.0-payu` (compose files updated).

**Verified:** image builds from source; backend unit suite passes inside the built image;
the instance boots with the v2.2.0 migrations, serves the public API the portal reads, and
the checkout still offers PayU and bank transfer.

## v12 — „ktoś inny płaci" działa z PayU, bez Stripe (2026-11-18)

v2.2.0 przynosi linki do płatności: kupujący na kroku płatności może wysłać link, a **ktoś inny
płaci za jego zamówienie** — z własnego telefonu, bez logowania i bez ciasteczka zakupu (link daje
płatnikowi własną sesję). Upstream zamyka ten przepływ na Stripe, którego ta instancja nie oferuje,
więc u nas wejście „wyślij link" było niewidoczne. Zmiana podmienia „online" ze Stripe na „Stripe
albo PayU" i nic więcej.

Zmodyfikowane pliki upstreamu:

| plik | zmiana |
| --- | --- |
| `backend/app/Services/Application/Handlers/Order/Public/CreateOrderPaymentLinkPublicHandler.php` | bramka „zamówienie z rezerwacją wymaga dostawcy online" pyta teraz `hasOnlineProvider()` (Stripe **albo** PayU) zamiast wyłącznie Stripe |
| `frontend/src/components/routes/product-widget/Payment/index.tsx` | `canCreatePaymentLink` liczy dostawcę online tak samo; wejście „wyślij link" jest widoczne przy PayU |
| `frontend/src/components/routes/event/Settings/Sections/PaymentSettings/index.tsx` | przełącznik „let someone else pay" i pole godzin trzymania miejsc działają przy PayU (dwie bramki na Stripe) |
| `backend/app/Services/Domain/Event/CreateEventService.php` | nowe wydarzenie domyślnie dostaje `[OFFLINE, PAYU]` zamiast `[STRIPE]` — martwy Stripe dawał checkout z komunikatem „brak dostępnych metod płatności" |
| `backend/app/Services/Application/Handlers/EventSettings/DTO/UpdateEventSettingsDTO.php` | ten sam domyślny zestaw metod w DTO |

Czego **nie** zmieniamy: upstreamowe `assertLinksAvailable()` nadal wymaga włączonego przełącznika
i dostawcy przelewu (link to „wyślij komuś link do zapłaty"), a ścieżka Stripe zostaje w kodzie,
tylko nieosiągalna z UI. Przełącznik pozostaje **wyłączony domyślnie** — włącza go organizator per
wydarzenie, więc żadne istniejące wydarzenie nie zmienia zachowania.

**Testy:** `backend/tests/Feature/Http/Actions/Orders/Public/OrderPaymentLinkTest.php` — dwa nowe
przypadki: wydarzenie z PayU tworzy link i wysyła mail; wydarzenie tylko z przelewem nadal dostaje
409. Cały plik: 32 testy, 93 asercje, zielone. Ścieżkę pieniędzy osoby płacącej pokrywa test e2e
portalu `e2e/tests/payment-link.spec.ts` (link otwierany w **nowym kontekście przeglądarki**, żeby
nie sprawdzić przypadkiem sesji kupującego).

## Where the end-to-end tests live

They live in the **portal's** repository (`malzenstwo.org/e2e/`), not here: the journey starts at the
portal, the operator's decisions are made there, and one home means one runner. `e2e/run-e2e.sh` runs
both specs — the catalogue hand-off, and the whole money path against this instance (seeded event, a
couple booked, PayU clicked, a provider notification signed with the POS second key, both attendees
active). Secrets come from `~/.secrets/hievents/e2e.env`, never from the repository.

The e2e files this fork used to carry were removed so the fork stays close to upstream; upstream's own
suite (`.github/workflows/e2e.yml`, Stripe-based) is switched off on this fork — it cannot pass here,
because this deployment offers PayU and the direct transfer instead of Stripe.

## Planned

- Webhook delivery in staging/production: needs a publicly reachable `notifyUrl` (the VPS deployment provides it).
- Polish translations for the checkout screens: the new labels are Polish already, the rest of the upstream checkout is
  English; the locale catalogues are only patched where our wording differs (see v9).
- Bumping the pinned upstream release (see below).

## Bumping the upstream release

```bash
git fetch upstream --tags                      # upstream = https://github.com/HiEventsDev/hi.events.git
git checkout malzenstwo
git rebase <new-tag>                           # never rebase onto develop
```

`develop` is not a valid base: upstream cuts releases from separate branches. After a rebase: update the image tag in
the compose files, add an entry here, push the corresponding source tag to this fork, and smoke-test the local stack.

## Licence

Everything here is covered by [`LICENCE`](LICENCE) (AGPL-3.0 with additional terms, §7b), including our own changes.
The “Powered by Hi.Events” attribution stays visible on generated pages and e-mails.

## v13 — język instancji pochodzi ze środowiska (2026-11-18)

`backend/config/app.php` miał `'locale' => 'en'` na sztywno, więc `APP_LOCALE` w env był ignorowany,
a instancja odpowiadała po angielsku każdemu gościowi bez polskich preferencji językowych w
przeglądarce — przy polskim interfejsie (`VITE_DEFAULT_LOCALE=pl`) i polskim katalogu `pl.po`.
Widać to było na kroku danych uczestnika: „This field is required." zamiast „To pole jest wymagane."
(`backend/lang/pl.json` te komunikaty ma, 1507 wpisów).

Zmiana: `'locale' => env('APP_LOCALE', 'en')` i `'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en')`.
Kolejność wyboru języka na żądanie zostaje upstreamowa (`SetUserLocaleMiddleware`): ciasteczko
`locale` → język zapisany przy użytkowniku → `Accept-Language`. Zmiana dotyczy więc **tylko
zachowania domyślnego**, gdy żadne z tych źródeł nic nie mówi — i tylko tego brakowało, żeby
instancja była konsekwentnie polska.

## v14 — nagłówek portalu na publicznych stronach zapisów (2026-12-21)

Publiczna strona wydarzenia (i strona organizatora) nie miała nagłówka portalu — wejście z
malzenstwo.org „gubiło” markę i drogę powrotną (zostawała tylko stopka Hi.Events z wymaganym
„Powered by Hi.Events”, co jest zgodne z licencją).

Dodane: `frontend/src/components/layouts/PortalHeader/` (`PortalHeader.tsx` +
`PortalHeader.module.scss`) — pasek w barwach portalu (kremowe tło, granat `#23415c`) z logo
„Małżeństwo.org”, linkami do Wydarzeń, Kalendarza, Bazy wiedzy i O platformie oraz przyciskiem
„← Wszystkie wydarzenia” (na wąskich ekranach linki nawigacji są schowane).

Zmodyfikowane pliki upstreamu:

| plik | zmiana |
| --- | --- |
| `frontend/src/components/layouts/EventHomepage/index.tsx` | renderuje `<PortalHeader/>` nad arkuszem wydarzenia (pomijane w podglądzie panelu) |
| `frontend/src/components/layouts/OrganizerHomepage/index.tsx` | to samo dla publicznej strony organizatora |

Stopka Hi.Events i atrybucja „Powered by Hi.Events” zostają bez zmian.

## v15 — polski komunikat limitu prób (429) (2026-12-22)

Laravel buduje odpowiedź 429 z zaszytym angielskim tekstem „Too Many Attempts.”, więc osoba
łącząca się z sieci współdzielonej (sala, szkoła) widziała po polsku tylko angielski toast.
`Handler::render` przechwytuje teraz `ThrottleRequestsException` i zwraca przetłumaczony
komunikat z `backend/lang/pl.json` („Zbyt wiele prób. Odczekaj chwilę i spróbuj ponownie.”),
zachowując nagłówki `Retry-After`. Pozostałe komunikaty (wyprzedane, brak miejsc) już są
tłumaczone przez `lang/pl.json` i frontend.

## v16 — zwroty PayU z panelu (2026-12-22)

PayU dziedziczyło routing zwrotów po Stripe: `RefundOrderHandler` kierował każdy paid-online
order do handlera Stripe, więc próba zwrotu zamówienia PayU kończyła się błędem „There is no
Stripe data associated with this order.”, a `isOrderRefundable()` w ogóle nie dopuszczało PAYU.

Dodane / zmienione:

| plik | zmiana |
| --- | --- |
| `backend/app/Services/Application/Handlers/Order/Payment/PayU/RefundPayuOrderHandler.php` | nowy handler: waliduje zamówienie i płatność PayU (`order_payments` status `PAID`), woła `PaymentGatewayRegistry` → `PayuGateway::refund()` (POST `.../orders/{orderId}/refunds`), zapisuje `order_refunds` (provider `PAYU`, refund_id z PayU), zwiększa `orders.total_refunded`, ustawia `refund_status`, aktualizuje statystyki, emituje `order.refunded` i opcjonalnie wysyła `OrderRefunded` |
| `backend/app/Services/Application/Handlers/Order/RefundOrderHandler.php` | routing po providerze: offline → handler offline, `PAYU` → nowy handler, `STRIPE` → handler Stripe; fallback po `order_payments` (gdy `orders.payment_provider` nie ustawione); jasny błąd zamiast odwołania do Stripe dla nieobsługiwanych przypadków |
| `backend/app/Services/Domain/Payment/Gateway/PayU/PayuClient.php` | `refund()` uznaje sukces tylko przy HTTP 2xx i `status.statusCode=SUCCESS`; komunikat błędu z PayU (`statusDesc` / `refund.status` / treść odpowiedzi) |
| `backend/app/DomainObjects/OrderDomainObject.php` | `isRefundable()` dopuszcza `PAYU` |
| `backend/app/Http/Actions/Orders/Payment/Gateway/GetPaymentStatusActionPublic.php`, `PaymentWebhookActionPublic.php` | po potwierdzeniu płatności ustawiają `orders.payment_provider` (gdy puste) |
| `frontend/src/utilites/orderHelper.ts` | `isOrderRefundable()` dopuszcza `PAYU` (modal anulowania pokazuje „Also refund this order”) |
| `backend/lang/pl.json` | komunikaty błędów zwrotu PayU po polsku |
| testy | `RefundOrderHandlerTest` (routing PayU), `OrderDomainObjectRefundabilityTest` (PAYU refundable) |

Zweryfikowane lokalnie na obrazie `hi.events-malzenstwo:v2.2.0-payu` z podstawionym fake
gatewayem PayU: pełny zwrot 20 zł → `status=CANCELLED`, `payment_provider=PAYU`,
`refund_status=REFUNDED`, `total_refunded=20`, wiersz `order_refunds` (`provider=PAYU`,
`refund_id=FAKE-REF-1`, `status=succeeded`), wywołanie z poprawnym `provider_reference` i kwotą
2000 groszy. Ścieżka błędu PayU → polski komunikat „Zwrot PayU nie powiódł się: …”, brak zmian w
DB. Ponowny zwrot → „To zamówienie zostało już w całości zwrócone.”.

Dodatkowo (ten sam dzień, po teście sandbox): `PayuClient::getOrder()` rozpoznaje status
`WAITING_FOR_CONFIRMATION` (POS z wyłączonym auto-capture — m.in. publiczny POS sandboxa) i
wywołuje `POST /api/v2_1/orders/{id}/captures` z jawnie pustym ciałem i nagłówkiem
`Content-Type: application/json` (bez tego PayU odpowiada `ERROR_SYNTAX`), po czym ponownie
pobiera status; bez tego płatność zaakceptowana na sandboxie nigdy nie przechodziła w
`COMPLETED`. `PayuClient::refund()` wysyła dane w obiekcie `refund` (PayU odrzuca płaskie
pola błędem „field: refund, may not be null”). `APP_URL` w `.env.zapisy` musi wskazywać
`https://zapisy.malzenstwo.org` — bez niego `notifyUrl` w PayU wskazywał
`http://localhost:5173` i webhook nigdy nie docierał.

Zakres: zwroty z panelu Hi.Events (częściowe i pełne). Automatyczne rozliczanie zwrotów
zrobionych ręcznie w panelu PayU (webhook `REFUND`) i reporting organizatora po stronie forka
nadal poza zakresem (slice 5 z `docs/04-architektura/payment-providers-adapter.md`).

## v17 — automatyczne pytania rejestracyjne Fundacji dla nowych wydarzeń (2026-12-22)

Nowe wydarzenie tworzone w instancji dla organizatora **Fundacja Przestrzeń Dobra
(`organizer_id = 1`)** dostaje automatycznie trzy wymagane pytania ORDER-level:

1. „Imię współmałżonka / współmałżonki” (SINGLE_LINE_TEXT, tylko imię),
2. „Oświadczenie o poinformowaniu współmałżonka” (CHECKBOX),
3. „Regulamin i polityka prywatności” (CHECKBOX z adresami dokumentów w treści).

Szablon żyje w `backend/config/malzenstwo.php` → `default_event_questions.<organizerId>`
i jest kopiowany przez `CreateEventService::createDefaultQuestions()` w tej samej transakcji
co tworzenie wydarzenia — działa dla panelu i API. Dodatkowe pytania specyficzne dla wydarzenia
dodaje się normalnie w panelu; szablon ich nie usuwa ani nie nadpisuje. Organizatorzy spoza
konfiguracji nie dostają żadnych pytań. Istniejące wydarzenia uzupełnia idempotentnie
`ops/ensure-couple-questions.py` (portal repo).

## v18 — klikalne linki do regulaminu, polskie etykiety i logo w mailach (2026-12-23)

- Pytanie „Regulamin i polityka prywatności”: linki do regulaminu zapisów i polityki prywatności
  przeniesione do `description` jako HTML `<a href="…">…</a>` — `UserGeneratedContent` renderuje je
  jako klikalne i automatycznie dodaje `target="_blank" rel="nofollow ugc noopener noreferrer"`.
  Treść checkboxa bez surowych URL-i. Szablon nowych wydarzeń: `config/malzenstwo.php`;
  istniejące wydarzenia synchronizuje `ops/ensure-couple-questions.py` (PUT + `option_renames`).
- Polskie etykiety: `Order Reference` → „Numer zamówienia”; nowy msgid `Full Name` → „Imię i nazwisko”
  w podsumowaniu zamówienia i panelu (zamiast ogólnego „Nazwa”).
- `frontend/public/logos/malzenstwo-horizontal-dark.png` — logo do maili (config
  `APP_EMAIL_LOGO_URL`); w nagłówku maila logo organizacji, w stopce pozostaje wymagane przez AGPL
  §7b „Powered by Hi.Events” z linkiem do hi.events.

## v19 — przegląd polskich tłumaczeń i polska walidacja (2026-12-27)

- **Terminologia odprawy (`frontend/src/locales/pl.po`, ~100 wpisów; `backend/lang/pl.json`):**
  „check-in / check-in list / check out” ujednolicone na **odprawa / odprawić / odprawiony /
  cofnąć odprawę** (wcześniej mieszanka „weryfikacja”, „zameldowanie”, „lista check-in”).
- **`frontend/src/locales/pl.po`: ~280 poprawionych tłumaczeń** — błędy maszynowe (kalki,
  zła zgoda i rodzaj, literówki w rodzaju „Zrealizaowane”, „oarz”, „linka”), błędne znaczenia
  (np. `Charge` → „Obciąż” zamiast „Pobierz”, `Subtotal` → „Suma częściowa”, `Failed At` →
  „Czas niepowodzenia”, `Early bird` zostaje „Early bird” zamiast „Wcześniak”), spójny
  glosariusz (occurrence → termin, tier → poziom, slot → przedział czasowy, impersonation →
  podszywanie się, waitlist → lista oczekujących, `e-mail` zamiast `email`, tryb „Ty” zamiast
  „Proszę sprawdzić”).
- **`backend/lang/pl/{validation,auth,passwords,pagination}.php` (nowe pliki):** przy
  `APP_LOCALE=pl` Laravel nie miał polskich plików językowych i zwracał surowe klucze
  (`validation.required`, `auth.failed`) w odpowiedziach 422. Polskie komunikaty walidacji
  z mapą `attributes` („Pole adres e-mail jest wymagane.”).
- **`backend/lang/pl.json`:** +44 brakujące klucze (m.in. tematy maili: „Masz nowe zamówienie!”,
  „Zwrot środków za zamówienie”, „Zaproszenie do :appName”, treść maila o odwołaniu terminu),
  poprawki terminologii odprawy, tłumaczenia komunikatów frameworka (`Unauthenticated.`,
  `The given data was invalid.`, `(and :count more errors)`, `CSRF token mismatch.`, 403/404).
- **`CheckInAttendeeHandler`:** komunikat `Cannot check :actionName attendee…`, który podstawiał
  `__('in')`/`__('out')` („wejście”/„wyjście”), rozdzielony na dwa pełne zdania dla check-in
  i check-out — po polsku nie dało się go poprawnie przetłumaczyć z tym placeholderem.
- **`Handler` + `UnauthorizedException`:** odpowiedzi frameworka z twardo wpisanym angielskim —
  401 `Unauthenticated.` (sesja wygasła), 404 `ModelNotFoundException` („No query results for
  model […]”), 403 `AuthorizationException` („This action is unauthorized.”) oraz domyślny
  komunikat `UnauthorizedException` — przechodzą teraz przez `__()` i mają polskie wersje
  w `lang/pl.json`.
- **Twardo wpisany angielski w komponentach (teraz w katalogu Lingui):** demo-bilet na ekranie logowania
  (`AuthShell`), strefa przesyłania obrazu (`ImageUploadDropzone`), tabela/logi webhooków,
  raporty („Report not found”, „Back to Reports”), przycisk „Create” w kodach promocyjnych,
  placeholdery zakresu dat i faktury — objęte katalogiem `pl.po` (13 nowych wpisów).

## v20 — ponowienie płatności po nieudanej próbie (2026-12-27)

Po nieudanej płatności PayU (karta odrzucona, porzucona strona PayU, brak potwierdzenia po
powrocie) checkout pokazywał tylko kartę „Nie mogliśmy potwierdzić Twojej płatności…”, a jedyną
drogą było anulowanie zamówienia i rozpoczęcie od nowa (przycisk wstecz → „Czy na pewno chcesz
wyjść?” → „Tak, anuluj moje zamówienie”). Ponowienie płatności nie było możliwe z UI, a ponowne
`POST .../payments/payu/intent` dla tego samego zamówienia kończyło się błędem 500, bo PayU
odrzuca drugie zamówienie z tym samym `extOrderId` (`ERROR_ORDER_NOT_UNIQUE`, sprawdzone na
sandboxie po anulowaniu zamówienia).

| plik | zmiana |
| --- | --- |
| `frontend/src/components/routes/product-widget/PaymentReturn/index.tsx` | po powrocie z PayU: 10 s czekania na webhook → `verify=1`; gdy dostawca odrzucił już wszystkie próby (`FAILED`/`CANCELED`, żadnej `PENDING`) od razu karta błędu, a gdy płatność może się jeszcze przetwarzać — ponawianie `verify=1` co 4 s do 40 s (powolne potwierdzenie u dostawcy nie pokazuje fałszywego błędu) → karta błędu z przyciskiem „Spróbuj ponownie zapłacić” (nowa próba płatności PayU na tym samym zamówieniu, bez anulowania), „Wróć do płatności” oraz — gdy zamówienie wygasło/nie można już zapłacić — „Powrót do strony wydarzenia” |
| `frontend/src/queries/useGetOrderPaymentStatusPublic.ts` | opcje `enabled` / `refetchInterval` dla powtarzanego `verify` |
| `frontend/src/components/routes/product-widget/Payment/index.tsx` | komunikat „Twoja płatność nie powiodła się. Spróbuj ponownie.” po powrocie z `?payment_failed=true`; obsługa odpowiedzi `ORDER_ALREADY_PAID` (przejście do podsumowania) |
| `frontend/src/components/common/HomepageInfoMessage/index.tsx` | opcjonalny slot `actions` (przyciski pod komunikatem) |
| `frontend/src/locales/pl.po` | nowe komunikaty ponowienia płatności po polsku |
| `backend/app/Http/Actions/Orders/Payment/Gateway/CreatePaymentIntentActionPublic.php` | walidacja stanu zamówienia (opłacone/anulowane/wygasłe → 422 z polskim komunikatem, `ORDER_ALREADY_PAID` → 409 z `error_code`), numer próby płatności (kolejny `extOrderId`), obsługa błędu dostawcy (502 zamiast 500), przed kolejną próbą uzgodnienie statusu wcześniejszych prób z providerem (`OrderPaymentReconciler`) — ponowienie nie może obciążyć dwa razy płatności, która faktycznie przeszła |
| `backend/app/Services/Domain/Payment/Gateway/PaymentRequestFactory.php` | `attempt` → `providerOrderReference`: pierwsza próba `o_xxx`, kolejne `o_xxx-2`, `o_xxx-3`… |
| `backend/app/Services/Domain/Payment/Gateway/DTO/CreatePaymentRequestDTO.php` | pole `providerOrderReference` |
| `backend/app/Services/Domain/Payment/Gateway/PayU/PayuClient.php` | `extOrderId` z `providerOrderReference` (gdy ustawione) |
| `backend/app/Services/Domain/Payment/Gateway/OrderPaymentReconciler.php` | wyodrębnione z `GetPaymentStatusActionPublic` (wspólne dla `?verify=1` i ponowienia płatności) |
| `backend/app/Http/Actions/Orders/Payment/Gateway/GetPaymentStatusActionPublic.php` | korzysta z `OrderPaymentReconciler` |
| `backend/app/Http/Actions/Orders/Payment/Gateway/PaymentWebhookActionPublic.php` | webhook rozwiązuje zamówienie po wierszu `order_payments` (a nie po samym `extOrderId`), więc działa też dla prób z sufiksem `-2`, `-3`… |
| `backend/lang/pl.json` | komunikaty: zamówienie opłacone / anulowane / nie udało się rozpocząć płatności |
| testy | `PaymentRequestFactoryTest` (numeracja prób), `PayuGatewayTest` (extOrderId z sufiksem próby) |

Zweryfikowane lokalnie na `hi.events-malzenstwo:v2.2.0-payu` + sandbox PayU: po anulowaniu
zamówienia PayU ponowne `intent` tworzy nowe zamówienie PayU (`extOrderId=o_xxx-2`, HTTP 200),
webhook z `extOrderId=o_xxx-2` rozlicza zamówienie (COMPLETED/PAYMENT_RECEIVED/PAYU), a
zamówienie opłacone/wygasłe odrzuca kolejną próbę polskim komunikatem 422 (opłacone: 409 z
`error_code=ORDER_ALREADY_PAID`). Pełny przepływ w przeglądarce na lokalnym stacku: wejście w
`payment_return` bez płatności → 10 s „Przetwarzamy…”, 40 s „Prawie gotowe…” → karta błędu z
„Spróbuj ponownie zapłacić” → nowe zamówienie PayU (`o_xxx-2`) → płatność testową kartą →
powrót → `verify` rozlicza zamówienie i przechodzi do podsumowania. Pełny zestaw Unit (2557
testów) i `tsc --noEmit` przechodzą.

## v21 — etykieta zakładki: „Przelew/BLIK na telefon” (2026-12-28)

Treść instrukcji przelewu na produkcji (15 wydarzeń, pole `offline_payment_instructions`,
poza repo) zawiera teraz BLIK na telefon Fundacji (736 860 340) obok numeru konta Nest Bank;
bez zdania „przy BLIK-u wystarczy numer zamówienia”. W repo zmiana tylko w UI:

| plik | zmiana |
| --- | --- |
| `frontend/src/components/routes/product-widget/Payment/index.tsx` | etykieta zakładki `OFFLINE`: „Przelew” → „Przelew/BLIK na telefon” |
| `frontend/src/components/routes/product-widget/Payment/Payment.module.scss` | zakładki metod płatności: równe szerokości (`flex: 1 1 auto`, `justify-content: center`), zawijanie na wąskich ekranach (`flex-wrap: wrap`) i mniejszy padding, żeby dłuższa etykieta mieściła się na telefonie |

Zweryfikowane lokalnie (build + przeglądarka 360 px) i na produkcji po wdrożeniu obrazu.

## v22 — telefon kontaktowy i data zawarcia małżeństwa w pytaniach domyślnych (2026-12-31)

Szablon `default_event_questions` organizatora 1 (Fundacja Przestrzeń Dobra) ma teraz pięć
pytań zamiast trzech: między „Imię współmałżonka / współmałżonki” a wymaganymi checkboxami
zgód stoją dwa **opcjonalne** pytania:

- `Telefon kontaktowy (opcjonalnie)` (`PHONE`, `required = false`) — kontakt organizacyjny
  dotyczący wydarzenia (zmiana godziny/miejsca, odwołanie); podstawa art. 6 ust. 1 lit. b RODO;
- `Data zawarcia małżeństwa (opcjonalnie)` (`DATE`, `required = false`) — zbiorcze statystyki
  i planowanie wydarzeń; podstawa art. 6 ust. 1 lit. f RODO.

Puste odpowiedzi na pytania opcjonalne nie tworzą wiersza w `question_answers`. Kod
`CreateEventService::createDefaultQuestions()` bez zmian (obsługuje `PHONE`/`DATE` od v17);
zmiana to wyłącznie dane szablonu w `backend/config/malzenstwo.php`. Istniejące wydarzenia
uzupełnia (i porządkuje przez `POST /events/{id}/questions/sort`) skrypt
`ops/ensure-couple-questions.py` w repo portalu.

| plik | zmiana |
| --- | --- |
| `backend/config/malzenstwo.php` | dwa opcjonalne pytania (`PHONE`, `DATE`) w `default_event_questions.1`, kolejność: imię współmałżonka → telefon → data ślubu → potwierdzenia |

Zweryfikowane lokalnie: nowe wydarzenie organizatora 1 dostaje 5 pytań w poprawnej kolejności
(`CreateEventServiceTest` 8/8, `php -l`), organizer 2 → 0 pytań; checkout w przeglądarce zapisuje
telefon i datę w `question_answers`, a zapis bez nich przechodzi bez pustych wierszy.

## v23 — telefon, data ślubu i oświadczenie o związku małżeńskim jako wymagane pytania (2026-12-31)

Kolejny krok po v22: te same pytania w szablonie `default_event_questions.1` są teraz
**wymagane**, a między „Data zawarcia małżeństwa” a potwierdzeniami doszło pytanie
`Oświadczenie o pozostawaniu w związku małżeńskim` (`CHECKBOX`, wymagane) — świadome
oświadczenie kwalifikacyjne (wydarzenia Fundacji są przeznaczone dla małżeństw) zamiast
„weryfikacji dokumentowej”. Opis pola telefonu wskazuje alternatywę dla osób bez telefonu
(zapis mailem na kontakt@malzenstwo.org). Kolejność: imię współmałżonka → telefon →
data ślubu → oświadczenie o związku małżeńskim → oświadczenie o poinformowaniu
współmałżonka → regulamin i polityka prywatności.

| plik | zmiana |
| --- | --- |
| `backend/config/malzenstwo.php` | `PHONE` i `DATE` `required = true`, nowe `CHECKBOX` „Oświadczenie o pozostawaniu w związku małżeńskim”, zaktualizowane tytuły/opisy |

Zweryfikowane lokalnie: nowe wydarzenie organizatora 1 dostaje 6 wymaganych pytań w tej
kolejności; checkout w przeglądarce blokuje wysłanie bez telefonu i daty („To pole jest
wymagane.”), a po uzupełnieniu zapisuje wszystkie odpowiedzi w `question_answers`.
`CreateEventServiceTest` 8/8, `php -l` czysty.

## v24 — data ślubu jako miesiąc + rok, bez osobnego oświadczenia (2026-12-31)

Poprawka po decyzji organizatorów w tym samym dniu:

- „Data zawarcia małżeństwa” (`DATE`) → **„Miesiąc i rok zawarcia małżeństwa”** (`DROPDOWN`,
  wymagane): opcje „miesiąc rok” po polsku, od bieżącego roku do 1950, najnowsze na górze
  (924 pozycje, generowane pętlą w `config/malzenstwo.php`, bez closure, więc `config:cache`
  działa). Pełna data nie jest zbierana — miesiąc i rok wystarczą do kwalifikacji i statystyk
  (minimalizacja danych).
- usunięte pytanie `CHECKBOX` „Oświadczenie o pozostawaniu w związku małżeńskim” z v23 —
  organizatorzy uznali je za przesadę; nie ma osobnego oświadczenia.

| plik | zmiana |
| --- | --- |
| `backend/config/malzenstwo.php` | pytanie o datę ślubu → `DROPDOWN` „Miesiąc i rok zawarcia małżeństwa”, usunięte oświadczenie o związku małżeńskim; szablon = 5 pytań wymaganych |

Zweryfikowane lokalnie: nowe wydarzenie organizatora 1 dostaje 5 pytań (dropdown z 924
opcjami), checkout zapisuje „czerwiec 2015” w `question_answers`; skrypt w repo portalu
przemianowuje istniejące pytanie `DATE` na `DROPDOWN` w miejscu (bez duplikatów).
