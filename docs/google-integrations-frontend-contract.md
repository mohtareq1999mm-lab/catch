# Meem Commerce — Google Integrations Frontend Contract (GTM & GA4 Ecommerce)

Status: **BACKEND PHASE 1 & PHASE 2 IMPLEMENTED AND TESTED**
Backend API Base: `/api/v1`
Frontend Repository: External SPA (not present in this backend workspace).

---

## 1. Architecture & Non-Negotiable Principles

1. **Single GTM Container Only**:
   - The frontend SPA must load **at most one** Google Tag Manager container using the validated `container_id` returned by `GET /api/v1/general/settings` under `data.google.gtm`.
   - **Never** install a standalone `gtag.js` script. Google Analytics 4 (`GA4`) must be configured and loaded **exclusively through GTM**.
   - **Never** hardcode GTM or GA4 IDs in frontend bundles if they can conflict with the backend environment contract.
2. **Environment Isolation (Fail-Closed)**:
   - The backend validates `GOOGLE_GTM_CONTAINER_ID` and `GOOGLE_GA4_MEASUREMENT_ID` against strict per-environment allowlists (`GoogleEnvironmentGuard`) using Laravel's runtime `app()->environment()`.
   - When disabled, missing, malformed, or mismatched with the current environment tier, `data.google.gtm.enabled` is `false` and `container_id` is `null`. In that state, the SPA must **not** inject any GTM script or `<noscript>` iframe.
3. **Never Trust Browser Redirects as Proof of Payment**:
   - Landing on `/{locale}/payment/success?order_id=...` or `?redirect=ux_only` is **never** proof that payment succeeded. Online lifecycle payment attempts (`PM-7`) complete asynchronously via webhooks or background reconciliation, and Cash-on-Delivery (`cod`) / Cashier (`pay_at_cashier`) orders enter `processing` while still `payment-pending`.
   - A `purchase` event may **only** be pushed to `window.dataLayer` when the backend purchase-claim endpoint (`POST .../orders/{orderId}/analytics-claim`) returns HTTP `200` with `data.claimed === true` and a non-null `data.payload`.
4. **Zero PII in Analytics**:
   - Never push customer name, email, phone number, street address, user ID, guest token, or payment credentials to `window.dataLayer`.
5. **Non-Blocking Analytics**:
   - Analytics is non-critical to the commerce transaction. A network timeout, `409`, `429`, or `5xx` from an analytics endpoint must **never** block order confirmation rendering, receipt viewing, or checkout navigation.

---

## 2. Configuration Discovery (`GET /api/v1/general/settings`)

### Endpoint
`GET /api/v1/general/settings`

### Response Shape (`data.google`)

```json
{
  "status": 200,
  "message": "Fetch data successfully",
  "success": true,
  "data": {
    "site_name": "Meem Store",
    "payment_gateways": {
      "myfatoorah": { "enabled": true, "available": true }
    },
    "google": {
      "environment": "production",
      "gtm": {
        "enabled": true,
        "container_id": "GTM-PRD9999"
      },
      "ga4": {
        "enabled": true,
        "measurement_id": "G-9Z8Y7X6W5V",
        "debug_mode": false
      }
    }
  }
}
```

### Field Semantics
| Field | Type | Description |
| :--- | :--- | :--- |
| `data.google.environment` | `string` | Actual backend runtime environment (`local`, `testing`, `staging`, `production`). |
| `data.google.gtm.enabled` | `boolean` | `true` only when GTM is enabled and `container_id` passed format + tier allowlist validation. |
| `data.google.gtm.container_id` | `string\|null` | Validated GTM ID (`^GTM-[A-Z0-9]{4,12}$`), or `null` when disabled/invalid. |
| `data.google.ga4.enabled` | `boolean` | `true` only when GA4 is enabled and `measurement_id` passed format + tier allowlist validation. |
| `data.google.ga4.measurement_id` | `string\|null` | Validated GA4 Measurement ID (`^G-[A-Z0-9]{6,16}$`), or `null` when disabled/invalid. |
| `data.google.ga4.debug_mode` | `boolean` | `true` only in non-production when debug mode is enabled; **always `false` in `production`**. |

---

## 3. GTM Container Installation

### 3.1 Backend Blade Views (Placeholder Only — Does Not Cover Storefront)
For backend-rendered Blade views (`resources/views/welcome.blade.php`), GTM is rendered via:
- `resources/views/partials/gtm-head.blade.php` (inside `<head>`)
- `resources/views/partials/gtm-body.blade.php` (immediately after `<body>`)

> **IMPORTANT ARCHITECTURAL BOUNDARY**:
> `resources/views/welcome.blade.php` is **only** the Laravel backend API landing/placeholder view. Customer storefront browsing, cart, checkout, and order confirmation all run in the **external Next.js frontend repository**. Installing GTM in `welcome.blade.php` does **not** install GTM on the customer storefront; the external Next.js application must implement Section 3.2 and Section 8 below.

### 3.2 External SPA Initialization Rules
1. Fetch or bootstrap settings from `GET /api/v1/general/settings`.
2. Guard check:
   ```javascript
   const gtm = settings?.data?.google?.gtm;
   if (!gtm?.enabled || !gtm?.container_id || !/^GTM-[A-Z0-9]{4,12}$/.test(gtm.container_id)) {
       // Do NOT inject GTM.
       return;
   }
   ```
3. Prevent duplicate injection across SPA route transitions:
   ```javascript
   if (document.querySelector('script[data-meem-gtm="true"]')) {
       return; // Already installed
   }
   window.dataLayer = window.dataLayer || [];
   window.dataLayer.push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
   const script = document.createElement('script');
   script.async = true;
   script.dataset.meemGtm = 'true';
   script.src = `https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(gtm.container_id)}`;
   document.head.appendChild(script);
   ```

---

## 4. Currency & Financial Rules Across Events

Meem Commerce maintains three distinct currency concepts:
1. **Catalog Currency (`CurrencyService::getCatalogCode()`)**: The currency in which catalog prices are authored.
2. **Effective Storefront Currency (`CurrencyService::getEffectiveCode()`)**: The currency returned by `ProductResource`, `ProductMiniResource`, and `CartResource`. When currency selection is enabled and the user selects a currency (or sends `X-Currency`), `ProductResource` and `CartResource` **already return converted prices** in the effective currency alongside the effective currency code. **Never convert an API response price a second time on the frontend.**
3. **Order Currency (`orders.currency_code`)**: The immutable currency snapshot stored on the order at creation time and verified at payment completion. `Ga4PurchasePayloadService` emits `currency`, `value`, `tax`, `shipping`, and item `price` directly from the persisted order snapshot in the order currency.

### General `dataLayer` Hygiene
- Always clear the previous `ecommerce` object before pushing a new ecommerce event:
  ```javascript
  window.dataLayer = window.dataLayer || [];
  window.dataLayer.push({ ecommerce: null });
  window.dataLayer.push({ event: '<event_name>', ecommerce: payload });
  ```
- Never push `undefined`, `null`, or `"undefined"` strings for optional fields (`item_brand`, `item_category`, `item_variant`, `coupon`). Omit optional keys when absent.
- All `value`, `price`, `tax`, `shipping`, and `quantity` fields must be **JavaScript `Number`s**, never formatted strings with currency symbols.

---

## 5. Non-Purchase GA4 Ecommerce Events

### 5.1 `view_item`
- **Trigger**: Product detail page finishes loading after a successful `200 OK` from the product detail endpoint.
- **Source Endpoint**: `GET /api/v1/general/products/{slug}`
- **Source Fields** (`ProductResource`):
  - `data.currency.code` → `ecommerce.currency`
  - `data.current_price` → `ecommerce.value` and `items[0].price`
  - `data.sku` (fallback `PRD-${data.id}`) → `items[0].item_id`
  - `data.name` → `items[0].item_name`
  - `data.brands[0].name` (optional) → `items[0].item_brand`
  - `data.categories[0].name` (optional) → `items[0].item_category`
- **Duplicate Prevention**: Fire once per product slug load (do not re-fire on image gallery clicks or tab switches; if the user selects a different variant on the page, only fire again if your GTM configuration tracks variant switches, otherwise keep one `view_item` per page view).
- **Example `dataLayer` Push**:
  ```javascript
  window.dataLayer = window.dataLayer || [];
  window.dataLayer.push({ ecommerce: null });
  window.dataLayer.push({
      event: 'view_item',
      ecommerce: {
          currency: 'KWD',
          value: 14.500,
          items: [
              {
                  item_id: 'PRD-105',
                  item_name: 'Organic Sidr Honey',
                  item_brand: 'Meem Naturals',
                  item_category: 'Honey',
                  price: 14.500,
                  quantity: 1
              }
          ]
      }
  });
  ```

### 5.2 `add_to_cart`
- **Trigger**: Only after the server responds with `201 Created` or `200 OK` to an add-to-cart or quantity-increment request. Never fire optimistically before the HTTP response succeeds (stock or channel validation may reject the request with `422`).
- **Source Endpoints**:
  - Authenticated:
    - `POST /api/v1/cart` (`data` = `CartResource`)
    - `PUT /api/v1/cart/update-item` with `item.operation = "increment"` (`data` = `CartResource`)
  - Guest:
    - `POST /api/v1/general/guest/cart/items` (`data.cart` = `CartResource`)
    - `PUT /api/v1/general/guest/cart/items` with `item.operation = "increment"` (`data.cart` = `CartResource`)
- **Source Fields** (`CartResource` + `CartItemResource`):
  - Locate the affected line inside `cart.normal_items` or `cart.fast_items` matching `product_id` and `product_variant_id`.
  - Compute `addedQuantity` as the actual delta between the server-confirmed `line.quantity` after the response and the prior known quantity for that line (or `line.quantity` if newly added), so server-side quantity caps are respected. If `addedQuantity <= 0` (e.g., a decrement operation), do **not** fire `add_to_cart`.
  - `cart.currency` → `ecommerce.currency`
  - `Number((line.price * addedQuantity).toFixed(3))` → `ecommerce.value`
  - `PRD-${line.product_id}` (or product SKU if available in page context) → `items[0].item_id`
  - `line.product.name` → `items[0].item_name`
  - `String(line.product_variant_id)` (when `line.product_variant_id !== null`) → `items[0].item_variant`
  - `Number(line.price)` → `items[0].price`
  - `Number(addedQuantity)` → `items[0].quantity`
- **Example `dataLayer` Push**:
  ```javascript
  window.dataLayer = window.dataLayer || [];
  window.dataLayer.push({ ecommerce: null });
  window.dataLayer.push({
      event: 'add_to_cart',
      ecommerce: {
          currency: 'KWD',
          value: 29.000,
          items: [
              {
                  item_id: 'PRD-105',
                  item_name: 'Organic Sidr Honey',
                  item_variant: '42',
                  price: 14.500,
                  quantity: 2
              }
          ]
      }
  });
  ```

### 5.3 `view_cart`
- **Trigger**: Cart drawer or cart page is opened by the user and the cart fetch succeeds with at least one item (`(cart.total_items ?? 0) > 0`).
- **Source Endpoints**:
  - Authenticated: `GET /api/v1/cart` (`data.data[0]` = `CartResource`)
  - Guest: `GET /api/v1/general/guest/cart` (`data.cart` = `CartResource`)
- **Source Fields** (`CartResource`):
  - `cart.currency` → `ecommerce.currency`
  - `Number(cart.total_price)` → `ecommerce.value`
  - Combine `[...(cart.normal_items || []), ...(cart.fast_items || [])]` → `ecommerce.items`
- **Example `dataLayer` Push**:
  ```javascript
  window.dataLayer = window.dataLayer || [];
  window.dataLayer.push({ ecommerce: null });
  window.dataLayer.push({
      event: 'view_cart',
      ecommerce: {
          currency: 'KWD',
          value: 29.000,
          items: [
              {
                  item_id: 'PRD-105',
                  item_name: 'Organic Sidr Honey',
                  item_variant: '42',
                  price: 14.500,
                  quantity: 2
              }
          ]
      }
  });
  ```

### 5.4 `begin_checkout`
- **Trigger**: User enters the checkout step with a verified non-empty cart (`(cart.total_items ?? 0) > 0`). Do **not** fire if the cart is empty or if the user merely opened `/checkout` without an active cart.
- **Source Endpoints**:
  - Cart state from `GET /api/v1/cart` (authenticated) or `GET /api/v1/general/guest/cart` (guest).
- **Source Fields** (`CartResource`):
  - `cart.currency` → `ecommerce.currency`
  - `Number(cart.total_after_coupon ?? cart.total_price)` → `ecommerce.value`
  - `cart.coupon_code` (only when non-empty string) → `ecommerce.coupon`
  - Combine `[...(cart.normal_items || []), ...(cart.fast_items || [])]` → `ecommerce.items`
- **Example `dataLayer` Push**:
  ```javascript
  window.dataLayer = window.dataLayer || [];
  window.dataLayer.push({ ecommerce: null });
  window.dataLayer.push({
      event: 'begin_checkout',
      ecommerce: {
          currency: 'KWD',
          value: 26.100,
          coupon: 'WELCOME10',
          items: [
              {
                  item_id: 'PRD-105',
                  item_name: 'Organic Sidr Honey',
                  item_variant: '42',
                  price: 14.500,
                  quantity: 2
              }
          ]
      }
  });
  ```

---

## 6. Authoritative `purchase` Event & Recoverable Claim Protocol

### 6.1 Why a Lease + Acknowledge Protocol Exists
- A naive one-shot `Cache::add()` permanently loses the purchase event if the browser crashes, loses connectivity, or closes immediately after receiving the claim response but before `window.dataLayer.push()` executes.
- Conversely, emitting `purchase` on every order detail read causes duplicate revenue reporting on every refresh.
- The backend therefore provides a **2-phase lease + acknowledgment protocol** over the shared cache store (Redis in production), combined with a stable `transaction_id` (`order.order_number`) that GA4 also deduplicates natively.

### 6.2 Endpoints

| Buyer Type | Method & Path | Authentication & Headers |
| :--- | :--- | :--- |
| **Authenticated Buyer** | `POST /api/v1/general/orders/{orderId}/analytics-claim` | `Authorization: Bearer <sanctum_token>` |
| **Guest Buyer (Web Cookie)** | `POST /api/v1/general/guest/orders/{orderId}/analytics-claim` | `withCredentials: true` (`meem_guest` cookie) + `X-CSRF-Token: <meem_guest_csrf>` |
| **Guest Buyer (Mobile Bearer)** | `POST /api/v1/general/guest/orders/{orderId}/analytics-claim` | `Authorization: Bearer <guest_mobile_token>` |

> **Ownership Security**:
> - Authenticated users can only claim orders where `orders.user_id === auth.id`.
> - Guest sessions can only claim orders where `orders.guest_id === guest.id` and `orders.user_id IS NULL`. Never send `guest_id` in the body; it is ignored.
> - Foreign or nonexistent order IDs return `404 Not Found` identically.

### 6.3 Step 1 — Request a Purchase Claim Lease

#### Request Body
```json
{}
```
*(Optional: if retrying an in-flight lease within the same page session, you may pass `{"claim_token": "<active_claim_token>"}` to re-read the leased payload idempotently.)*

#### Case A: Order Is Paid and Lease Is Granted (`200 OK`)
```json
{
  "status": 200,
  "message": "Fetch data successfully",
  "success": true,
  "data": {
    "eligible": true,
    "claimed": true,
    "status": "leased",
    "transaction_id": "ORD-00009001",
    "claim_token": "9f8e7d6c5b4a3f2e1d0c9b8a7f6e5d4c3b2a1f0e9d8c7b6a",
    "lease_expires_at": "2026-11-24T12:46:00+00:00",
    "attempt": 1,
    "payload": {
      "transaction_id": "ORD-00009001",
      "currency": "KWD",
      "value": 32.500,
      "tax": 1.500,
      "shipping": 2.000,
      "coupon": "WELCOME10",
      "items": [
        {
          "item_id": "PRD-105",
          "item_name": "Organic Sidr Honey",
          "price": 14.500,
          "quantity": 2,
          "item_variant": "VAR-42"
        }
      ]
    }
  }
}
```

#### Case B: Another Tab Currently Holds an Active Unexpired Lease (`200 OK`)
```json
{
  "status": 200,
  "message": "Fetch data successfully",
  "success": true,
  "data": {
    "eligible": true,
    "claimed": false,
    "status": "in_progress",
    "transaction_id": "ORD-00009001",
    "claim_token": null,
    "lease_expires_at": "2026-11-24T12:46:00+00:00",
    "attempt": 1,
    "payload": null
  }
}
```
*Action*: Do **not** push to `dataLayer`.

#### Case C: Purchase Already Acknowledged Earlier (`200 OK`)
```json
{
  "status": 200,
  "message": "Fetch data successfully",
  "success": true,
  "data": {
    "eligible": true,
    "claimed": false,
    "status": "acknowledged",
    "transaction_id": "ORD-00009001",
    "claim_token": null,
    "lease_expires_at": null,
    "attempt": 1,
    "payload": null
  }
}
```
*Action*: Do **not** push to `dataLayer`.

#### Case D: Cache / Lock Temporarily Unavailable (`200 OK`, Fail-Closed)
If the backend cache store (Redis) is unreachable or fails to persist a lease, the endpoint fails closed so an untracked purchase payload is never exposed without a valid lease:
```json
{
  "status": 200,
  "message": "Fetch data successfully",
  "success": true,
  "data": {
    "eligible": true,
    "claimed": false,
    "status": "unavailable",
    "transaction_id": "ORD-00009001",
    "claim_token": null,
    "lease_expires_at": null,
    "attempt": 0,
    "payload": null
  }
}
```
*Action*: Do **not** push to `dataLayer`.

#### Case E: Order Is Not Yet Paid (`409 Conflict`)
Returned for `payment-pending` online orders (e.g., webhook still in flight), `payment-failed` orders, unpaid COD orders, and unpaid Cashier orders:
```json
{
  "status": 409,
  "message": "Order payment is not yet confirmed for purchase analytics.",
  "success": false,
  "data": {
    "eligible": false,
    "claimed": false,
    "status": "unpaid",
    "transaction_id": null,
    "claim_token": null,
    "lease_expires_at": null,
    "attempt": 0,
    "payload": null
  }
}
```
*Action*: Do **not** push to `dataLayer`. No claim state was consumed; once the order transitions to `payment-success`, a later claim request will succeed.

### 6.4 Step 2 — Push to `dataLayer` and Acknowledge the Lease

When `data.claimed === true` and `data.payload` is present:

1. Check secondary client-side `localStorage` guard (`ga4_purchase_ack_${data.transaction_id}`).
2. If not already pushed locally, push the backend `data.payload` **verbatim** into `window.dataLayer`.
3. Immediately send the acknowledgment POST to the same endpoint with `{ "acknowledge": true, "claim_token": data.claim_token }`.

#### Acknowledgment Request Body
```json
{
  "acknowledge": true,
  "claim_token": "9f8e7d6c5b4a3f2e1d0c9b8a7f6e5d4c3b2a1f0e9d8c7b6a"
}
```

#### Acknowledgment Success Response (`200 OK`)
```json
{
  "status": 200,
  "message": "Fetch data successfully",
  "success": true,
  "data": {
    "eligible": true,
    "acknowledged": true,
    "status": "acknowledged",
    "transaction_id": "ORD-00009001",
    "attempt": 1
  }
}
```

### 6.5 Reference SPA Implementation for Order Confirmation Page

```javascript
export async function reportVerifiedPurchaseIfEligible(orderId, apiClient, isGuest = false) {
    const endpoint = isGuest
        ? `/api/v1/general/guest/orders/${encodeURIComponent(orderId)}/analytics-claim`
        : `/api/v1/general/orders/${encodeURIComponent(orderId)}/analytics-claim`;

    try {
        const res = await apiClient.post(endpoint, {});
        const claim = res?.data?.data;

        if (!claim?.claimed || !claim?.payload || !claim?.claim_token) {
            return;
        }

        const storageKey = `meem_ga4_purchase_ack_${claim.transaction_id}`;
        const alreadyPushedLocally = (() => {
            try {
                return window.localStorage.getItem(storageKey) === '1';
            } catch {
                return false;
            }
        })();

        if (!alreadyPushedLocally) {
            window.dataLayer = window.dataLayer || [];
            window.dataLayer.push({ ecommerce: null });
            window.dataLayer.push({
                event: 'purchase',
                ecommerce: claim.payload,
            });

            try {
                window.localStorage.setItem(storageKey, '1');
            } catch {
                // Storage quota / privacy mode: ignore
            }
        }

        // Acknowledge completion of local dataLayer push so future refreshes do not re-emit
        await apiClient.post(endpoint, {
            acknowledge: true,
            claim_token: claim.claim_token,
        });
    } catch {
        // Non-critical: never block order confirmation UX on analytics errors
    }
}
```

---

## 7. Error Handling Summary

| HTTP Status | Meaning | Frontend Action |
| :--- | :--- | :--- |
| `200 OK` (`claimed: true`) | Order is verified paid and caller holds the active lease. | Push `data.payload` to `dataLayer`, record in `localStorage`, and POST `acknowledge: true`. |
| `200 OK` (`claimed: false`) | `in_progress` (another tab holds lease), `acknowledged` (already reported), or `unavailable` (cache fail-closed). | Do nothing. |
| `401 Unauthorized` | Missing/expired Sanctum token or guest session cookie. | Do nothing on analytics path; follow normal auth/session flow. |
| `403 Forbidden` | Origin not allowed on guest surface. | Check `CORS_ALLOWED_ORIGINS` deployment configuration. |
| `404 Not Found` | Order does not exist or belongs to another user/guest. | Do nothing. |
| `409 Conflict` | Order is not paid (`status: "unpaid"`) or stale `claim_token` presented on acknowledge. | Do not push `purchase`. If polling an online order waiting for webhook completion, retry only after order `payment_status` becomes `payment-success`. |
| `419 Page Expired` | Missing or mismatched `X-CSRF-Token` on cookie-authenticated guest POST. | Attach `X-CSRF-Token` from `meem_guest_csrf` / `POST /guest/session`. |
| `422 Unprocessable Entity` | Malformed request body (`acknowledge` not boolean or `claim_token` > 128 chars). | Fix request payload shape. |
| `429 Too Many Requests` / `5xx` / Timeout | Rate limit (`throttle:guest_payment` = 6 req/min on guest surface, `throttle:api` = 60 req/min on auth surface) or transient error. | Swallow silently on analytics path; never disrupt customer UX. |

---

## 8. FRONTEND IMPLEMENTATION REQUIRED (External Next.js Repository)

Because the customer-facing Next.js storefront resides in a separate repository outside this Laravel backend workspace, the following tasks **must be implemented in the Next.js frontend repository** before end-to-end browser tracking is active:

1. **Single GTM Initialization Point**:
   - Read `data.google.gtm.enabled` and `data.google.gtm.container_id` from `GET /api/v1/general/settings` (or the app's settings bootstrap context).
   - Inject GTM once in the root layout / `_app` / `RootLayout` only when `gtm.enabled === true` and `gtm.container_id` matches `^GTM-[A-Z0-9]{4,12}$`.
   - Guard with `document.querySelector('script[data-meem-gtm="true"]')` so soft route changes or React StrictMode double-mounts never inject GTM twice.
   - Do **not** install standalone `gtag.js` (`G-...`) scripts in the Next.js codebase; configure the GA4 Configuration Tag and GA4 Ecommerce Event Tags inside the GTM container.
2. **SPA Route & Page-View Handling**:
   - Ensure Next.js App Router / Pages Router client-side navigation either relies on GTM's History Change trigger or pushes a single virtual page view event per committed route change (avoid firing both GTM History Change and a manual page_view push simultaneously).
3. **Ecommerce Event Triggers (`dataLayer`)**:
   - Always execute `window.dataLayer.push({ ecommerce: null })` immediately before pushing any GA4 ecommerce event.
   - Implement `view_item` on the Product Detail Page after `GET /api/v1/general/products/{slug}` resolves (`200 OK`).
   - Implement `add_to_cart` only after the add/increment cart API call succeeds (`200`/`201`) using the server-confirmed quantity delta and `cart.currency`.
   - Implement `view_cart` when the cart drawer/page opens with `(cart.total_items ?? 0) > 0`.
   - Implement `begin_checkout` when entering checkout with a verified non-empty cart (`(cart.total_items ?? 0) > 0`).
4. **Authoritative `purchase` Claim & Acknowledgment Flow**:
   - On the Order Confirmation / Payment Success route (`/{locale}/payment/success?order_id=...`), **never** fire `purchase` from URL query parameters alone.
   - Once the order detail poll shows `payment_status === "payment-success"` (or immediately on confirmation load for already-paid orders), call:
     - Authenticated user (`Bearer` token): `POST /api/v1/general/orders/{orderId}/analytics-claim`
     - Guest user (`withCredentials: true` + `meem_guest` cookie + `X-CSRF-Token` header from `meem_guest_csrf` + allowed `Origin`): `POST /api/v1/general/guest/orders/{orderId}/analytics-claim`
   - Push `event: 'purchase'` with `ecommerce: claim.payload` **only** when the response returns HTTP `200` with `data.claimed === true` and non-null `data.payload`.
   - Immediately send `{ "acknowledge": true, "claim_token": claim.claim_token }` to the same endpoint after pushing to `window.dataLayer`.
   - Note on guest rate limiting: The guest claim endpoint sits inside the guest orders route group (`throttle:guest_payment`, 6 requests/minute per IP + guest header, with `Cache-Control: no-store, private`). Only invoke `analytics-claim` once the order is confirmed paid (1 claim POST + 1 acknowledge POST = 2 requests), never in a tight polling loop.
5. **What Acknowledgment Means & Deduplication Boundaries**:
   - `acknowledge: true` confirms that the browser completed its local `window.dataLayer.push({ event: 'purchase', ... })`. It does **not** prove that Google's collection servers received the network beacon (e.g., if the user runs a browser ad-blocker that blocks `googletagmanager.com` or `google-analytics.com`).
   - `localStorage` (`meem_ga4_purchase_ack_${transaction_id}`) is a secondary single-browser guard; the backend Redis lease/acknowledgment state (`google:ga4:purchase_delivery:{orderId}`, 90-day TTL) prevents duplicate claims across refreshes and devices; and GA4 natively deduplicates any residual retry by the immutable `transaction_id` (`order.order_number`).
6. **Zero PII Enforcement**:
   - Audit existing Next.js components to ensure no customer name, email, phone number, address, `user_id`, `guest_id`, or payment token is ever pushed to `window.dataLayer`.


