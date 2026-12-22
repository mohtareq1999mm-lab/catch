<?php

use App\Http\Controllers\Api\General\BannerController;
use App\Http\Controllers\Api\General\BrandController;
use App\Http\Controllers\Api\General\CategoryController;
use App\Http\Controllers\Api\Currency\CurrencyController;
use App\Http\Controllers\Api\General\CityController;
use App\Http\Controllers\Api\General\ContentPageController;
use App\Http\Controllers\Api\General\StaticPageController;
use App\Http\Controllers\Api\General\CountryController;
use App\Http\Controllers\Api\General\CouponController;
use App\Http\Controllers\Api\General\FAQController;
use App\Http\Controllers\Api\General\FastShippingController;
use App\Http\Controllers\Api\General\FlashSaleController;
use App\Http\Controllers\Api\General\GovernorateController;
use App\Http\Controllers\Api\General\HeroController;
use App\Http\Controllers\Api\General\HomeController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\General\OrderAnalyticsClaimController;
use App\Http\Controllers\Api\General\OrderController;
use App\Http\Controllers\Api\General\PaymentWebhookController;
use App\Http\Controllers\Api\General\PaymentGatewayController;
use App\Http\Controllers\Api\General\PickupLocationController;
use App\Http\Controllers\Api\General\ProductController;
use App\Http\Controllers\Api\General\PromotionController;
use App\Http\Controllers\Api\General\SettingController;
use App\Http\Controllers\Api\General\ShippingWebhookController;
use App\Http\Controllers\Api\General\SiteReviewController;
use App\Http\Controllers\Api\General\SliderController;
use App\Http\Controllers\Api\General\TagController;
use App\Http\Controllers\Api\ShipmentController;
use App\Http\Controllers\Api\General\OrderTrackingController;
use App\Http\Controllers\Api\Admin\AdminOrderTrackingController;
use App\Http\Controllers\Api\Admin\PaymentGatewaySettingsController;
use App\Http\Controllers\Api\Admin\CouponConfigurationController;
use App\Http\Controllers\Api\User\AccountController;
use App\Http\Controllers\Api\User\NotificationPreferencesController;
use App\Http\Controllers\Api\Admin\AnalyticsController;
use App\Http\Controllers\Api\Admin\AnalyticsExportController;
use App\Enums\GuestSurface;
use App\Http\Controllers\Api\Admin\GoogleAdsController;
use App\Http\Controllers\Api\Admin\GuestTrackingController;
use App\Http\Controllers\Api\General\Guest\GuestCartController;
use App\Http\Controllers\Api\General\Guest\GuestCheckoutController;
use App\Http\Controllers\Api\General\Guest\GuestMobileSessionController;
use App\Http\Controllers\Api\General\Guest\GuestOrderController;
use App\Http\Controllers\Api\General\Guest\GuestPublicOrderController;
use App\Http\Controllers\Api\General\Guest\GuestSessionController;
use App\Http\Controllers\Api\Admin\ShipmentController as AdminShipmentController;
use App\Http\Controllers\Api\Admin\ShippingOutboxController as AdminShippingOutboxController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/


Route::prefix('v1/general')->group(function () {
    Route::middleware(['api', 'throttle:public-api'])->group(function () {
        //======================== nav data ========================/
        Route::get('nav-data', [HomeController::class, 'navData']);
        //======================== category ========================/
        Route::get('categories', [CategoryController::class, 'index']);
        Route::get('categories/{slug}', [CategoryController::class, 'getCategoryBySlug']);
        //======================== brand ========================/
        Route::get('brands', [BrandController::class, 'index']);
        Route::get('brands/{slug}', [BrandController::class, 'getBrandBySlug']);
        Route::get('brands-products', [BrandController::class, 'getBrandsProductsByQtySet']);
        //======================== banner ========================/
        Route::get('banners', [BannerController::class, 'index']);
        Route::get('banners/{slug}', [BannerController::class, 'getBannerBySlug']);
        //======================== slider ========================/
        Route::get('sliders', [SliderController::class, 'index']);
        Route::get('sliders/{slug}', [SliderController::class, 'getSliderBySlug']);
        //======================== hero ========================/
        Route::get('hero', [HeroController::class, 'index']);
        //======================== tags ========================/
        Route::get('tags', [TagController::class, 'index']);
        Route::get('tags/{slug}', [TagController::class, 'show']);
        //======================== promotions ========================/
        Route::get('promotions', [PromotionController::class, 'index']);
        Route::get('promotions/{slug}', [PromotionController::class, 'getPromotionBySlug']);
        //======================== coupons ========================/
        Route::get('coupons', [CouponController::class, 'index']);
        //======================== pages ========================/
        Route::controller(ContentPageController::class)->group(function () {
            Route::get('content-pages', 'index')->name('general-content-page-index');
            Route::get('content-pages/{slug}', 'show')->name('general-content-page-show');
        });
        //======================== static pages ========================/
        Route::controller(StaticPageController::class)->group(function () {
            Route::get('static-pages', 'index')->name('general-static-page-index');
            Route::get('static-pages/{slug}', 'show')->name('general-static-page-show');
        });
        //======================== products ========================/
        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/{slug}', [ProductController::class, 'getProductBySlug']);
        //======================== flash sales ========================/
        Route::get('flash-sales', [FlashSaleController::class, 'index']);
        Route::get('flash-sales/{slug}', [FlashSaleController::class, 'getFlashSaleBySlug']);
        Route::get('flash-sale-products', [FlashSaleController::class, 'getFlashSalesAndHereProductsByQtySet']);
        Route::get('flash-sale-products-ending-this-week', [FlashSaleController::class, 'getFlashSaleProductsEndingThisWeek']);
        Route::get('flash-sale-products-ending-today', [FlashSaleController::class, 'getFlashSaleProductsEndingToday']);
        //======================== settings ========================/
        Route::get('settings', [SettingController::class, 'index'])->name('settings.front');
        //======================== faqs ========================/
        Route::get('faqs', [FAQController::class, 'index']);
        //======================== governorates ========================/
        Route::get('governorates', [GovernorateController::class, 'index']);
        Route::get('governorates/{id}', [GovernorateController::class, 'show'])->whereNumber('id');
        //======================== countries ========================/
        Route::get('countries', [CountryController::class, 'index']);
        Route::get('countries/{id}', [CountryController::class, 'show'])->whereNumber('id');
        //======================== cities ========================/
        Route::get('cities', [CityController::class, 'index']);
        Route::get('cities/{id}', [CityController::class, 'show'])->whereNumber('id');
        //============================ pickup locations ========================/
        Route::get('pickup-locations', [PickupLocationController::class, 'index']);
        Route::get('pickup-locations/{id}', [PickupLocationController::class, 'show'])->whereNumber('id');
        //============================ fast shipping ========================/
        Route::get('fast-shipping/status', [FastShippingController::class, 'status']);
        //============================ site reviews ========================/
        Route::get('site-reviews', [SiteReviewController::class, 'index']);
        //============================ currencies ========================/
        Route::get('currencies', [CurrencyController::class, 'index']);
        Route::post('currencies/select', [CurrencyController::class, 'select']);
        //======================== payment options (public availability snapshot) ========================/
        Route::get('payment-gateways', [PaymentGatewayController::class, 'index'])->name('api.general.payment-gateways.index');
        //======================== order flow definitions (guest-safe discovery) ========================//
        // Canonical frontend discovery: every ACTIVE flow, sanitized
        // contract (no internal ids, no admin flags). The frontend selects
        // shipping_type; the backend resolves the Flow. Source pointers
        // (countries, governorates, ...) resolve via their own catalog
        // endpoints below.
        Route::get('order-flows/available', [\App\Http\Controllers\Api\General\FlowDefinitionController::class, 'available'])->name('api.order-flows.available');
        // Per-type convenience (D8b): same sanitized contract as available,
        // guest-accessible so the frontend needs no auth for discovery.
        Route::get('order-flows/by-shipping-type/{shippingType}', [\App\Http\Controllers\Api\General\FlowDefinitionController::class, 'byShippingType'])->name('api.order-flows.by-shipping-type');
        //======================== payment callbacks (gateway redirect, public) ========================/
        Route::match(['get', 'post'], 'checkout/callback', [OrderController::class, 'checkoutCallback'])->middleware('throttle:payment-callback')->name('api.checkout.callback');
        Route::match(['get', 'post'], 'checkout/error-callback', [OrderController::class, 'checkoutErrorCallback'])->middleware('throttle:payment-callback')->name('api.checkout.errorCallback');
        //======================== payment webhooks (provider-signed, public) ========================/
        // MyFatoorah has NO webhook: browser-callback only (see
        // PaymentWebhookController class docblock for why).
        Route::post('checkout/webhooks/stripe', [PaymentWebhookController::class, 'stripe'])->middleware('throttle:payment-webhook')->name('api.checkout.webhooks.stripe');
        Route::post('checkout/webhooks/paypal', [PaymentWebhookController::class, 'paypal'])->middleware('throttle:payment-webhook')->name('api.checkout.webhooks.paypal');
        Route::post('checkout/webhooks/tap', [PaymentWebhookController::class, 'tap'])->middleware('throttle:payment-webhook')->name('api.checkout.webhooks.tap');
        // Tabby webhook: self-service registered per merchant_code + key with
        // a custom auth header (TABBY_WEBHOOK_HEADER/SECRET); Tabby retries
        // on non-200, which the 404-unknown-transaction case relies on (see
        // the controller docblock).
        Route::post('checkout/webhooks/tabby', [PaymentWebhookController::class, 'tabby'])->middleware('throttle:payment-webhook')->name('api.checkout.webhooks.tabby');
        // Tamara webhook: one-time registered in the partner portal
        // (TAMARA_NOTIFICATION_TOKEN verifies the HS256 tamaraToken JWT in
        // both query string and Authorization header).
        Route::post('checkout/webhooks/tamara', [PaymentWebhookController::class, 'tamara'])->middleware('throttle:payment-webhook')->name('api.checkout.webhooks.tamara');
        //======================== shipping webhooks (provider-signed, public, inbox-only) ========================/
        // #143: fail-closed provider/IP limiter -> raw-body HMAC -> durable
        // inbox insert -> acknowledgement. Never mutates lifecycle state.
        Route::post('shipping/webhooks/{provider}', [ShippingWebhookController::class, 'handle'])
            ->where('provider', '[a-z0-9_-]+')
            ->name('api.shipping.webhook');
        //======================== public order tracking (no auth, verified by email/phone) ========================/
        // FAIL-CLOSED throttle (`throttle.failclosed`): enforced even while the
        // global disable switch is on — identity-less public surface, IP-keyed
        // `public-tracking` limiter (spec #73 F3, ticket #77).
        Route::post('track-order', [OrderTrackingController::class, 'trackByOrderNumber'])->middleware('throttle.failclosed:public-tracking')->name('api.tracking.public');
        //======================== GUEST CHECKOUT (no account required) ========================//
        // Ownership comes from the HttpOnly server-managed guest cookie, never
        // from a cart/order id. Tokens for public tracking/cancellation are
        // accepted in POST bodies only (never URLs / access logs).
        //
        // Declaration (#52): Origin is validated ONCE on this prefix group.
        // Every route declares exactly ONE surface token (a GuestSurface case
        // that names its limiter); the identity/CSRF/cookie-refresh duties
        // derive from that surface. The route contract test pins the
        // derivation — add a route and its surface in the same edit.
        Route::prefix('guest')->middleware(['guest.origin'])->group(function () {
            Route::post('session', [GuestSessionController::class, 'store'])
                ->middleware(GuestSurface::SESSION_OPEN->middleware())
                ->name('api.guest.session');
            Route::delete('session', [GuestSessionController::class, 'destroy'])
                ->middleware(GuestSurface::SESSION_REVOKE->middleware())
                ->name('api.guest.session.revoke');

            // Mobile native clients: opaque Bearer guest tokens, same Guest
            // Identity and same cart business logic (D1/D9). No cookies are
            // issued, no CSRF (no ambient cookie credential), Origin validated
            // only when a header is present. Not idempotent-resume: a usable
            // credential presented to store() is rejected 409 (A4).
            Route::post('mobile/session', [GuestMobileSessionController::class, 'store'])
                ->middleware(GuestSurface::MOBILE_SESSION->middleware())
                ->name('api.guest.mobile.session');
            Route::post('mobile/session/rotate', [GuestMobileSessionController::class, 'rotate'])
                ->middleware(GuestSurface::MOBILE_SESSION->middleware())
                ->name('api.guest.mobile.session.rotate');
            Route::delete('mobile/session', [GuestMobileSessionController::class, 'destroy'])
                ->middleware(GuestSurface::MOBILE_SESSION->middleware())
                ->name('api.guest.mobile.session.revoke');

            Route::get('cart', [GuestCartController::class, 'show'])
                ->middleware(GuestSurface::CART_READ->middleware())
                ->name('api.guest.cart.show');
            Route::post('cart/items', [GuestCartController::class, 'store'])
                ->middleware(GuestSurface::CART_WRITE->middleware())
                ->name('api.guest.cart.store');
            Route::put('cart/items', [GuestCartController::class, 'update'])
                ->middleware(GuestSurface::CART_WRITE->middleware())
                ->name('api.guest.cart.update');
            Route::delete('cart/items/{itemId}', [GuestCartController::class, 'destroyItem'])
                ->whereNumber('itemId')
                ->middleware(GuestSurface::CART_WRITE->middleware())
                ->name('api.guest.cart.item.destroy');
            Route::delete('cart', [GuestCartController::class, 'destroy'])
                ->middleware(GuestSurface::CART_WRITE->middleware())
                ->name('api.guest.cart.destroy');

            // Static token paths first (no {orderId} capture).
            // Possession proof for the cancellation link (#81): the link
            // alone never cancels; a code goes to the phone on the order.
            Route::post('orders/cancellation-otp', [GuestPublicOrderController::class, 'requestCancellationOtp'])
                ->middleware(GuestSurface::ORDER_CANCEL_OTP->middleware())
                ->name('api.guest.orders.cancellation-otp');
            Route::post('orders/track', [GuestPublicOrderController::class, 'track'])
                ->middleware(GuestSurface::ORDER_TRACK->middleware())
                ->name('api.guest.orders.track');
            Route::post('orders/cancel', [GuestPublicOrderController::class, 'cancel'])
                ->middleware(GuestSurface::ORDER_CANCEL->middleware())
                ->name('api.guest.orders.cancel');

            Route::get('orders/{orderId}', [GuestOrderController::class, 'show'])
                ->whereNumber('orderId')
                ->middleware(GuestSurface::ORDER_READ->middleware())
                ->name('api.guest.orders.show');
            Route::post('orders/{orderId}/payment', [GuestOrderController::class, 'payment'])
                ->whereNumber('orderId')
                ->middleware(GuestSurface::ORDER_PAYMENT->middleware())
                ->name('api.guest.orders.payment');
            Route::post('orders/{orderId}/access-tokens', [GuestOrderController::class, 'accessTokens'])
                ->whereNumber('orderId')
                ->middleware(GuestSurface::ORDER_PAYMENT->middleware())
                ->name('api.guest.orders.access-tokens');
            Route::post('orders/{orderId}/analytics-claim', [OrderAnalyticsClaimController::class, 'claimForGuest'])
                ->whereNumber('orderId')
                ->middleware(GuestSurface::ORDER_PAYMENT->middleware())
                ->name('api.guest.orders.analytics-claim');

            // Session-bound re-delivery of the tracking link (#80): the owning
            // device only, fresh credential rotated, notifier re-used verbatim.
            Route::post('orders/{orderId}/resend-tracking-link', [GuestOrderController::class, 'resendTrackingLink'])
                ->whereNumber('orderId')
                ->middleware(GuestSurface::ORDER_RESEND->middleware())
                ->name('api.guest.orders.resend-tracking-link');

            Route::post('checkout', [GuestCheckoutController::class, 'checkout'])
                ->middleware(GuestSurface::CHECKOUT->middleware())
                ->name('api.guest.checkout');
        });
    });

    Route::middleware(['api', 'auth:sanctum', 'throttle:authenticated'])->group(function () {
        //======================== coupons ========================/
        Route::get('coupons/mine', [CouponController::class, 'myCoupons']);
        Route::get('coupons/available', [CouponController::class, 'available']);
        Route::post('coupons/apply', [CouponController::class, 'applyCoupon']);
        Route::post('coupons/{id}/claim', [CouponController::class, 'claim'])->whereNumber('id');
        //======================== checkout ========================//
        Route::get('checkout/promotions', [OrderController::class, 'eligiblePromotions']);
        Route::post('checkout', [OrderController::class, 'checkout']);
        //======================== order flow definition (public schema, no values) ========================//
        // Frontend fetches this BEFORE checkout to render required inputs
        // dynamically. Definitions only — never runtime order values.
        // (The per-type route lives in the public section above, D8b.)
        // F-1 hardening: manual payment confirmation requires the dedicated
        // financial permission, NOT the generic update-order-status.
        Route::post('checkout/cod/{orderId}/mark-paid', [OrderController::class, 'markCodAsPaid'])->middleware(['permission:payments.mark_paid']);
        Route::post('checkout/cashier/{orderId}/mark-paid', [OrderController::class, 'markCashierPaid'])->middleware(['permission:payments.mark_paid']);
        //======================== fast shipping checkout ========================/
        Route::post('fast-shipping/checkout', [FastShippingController::class, 'checkout']);
        //======================== orders ========================//
        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{orderId}/invoice', [OrderController::class, 'invoiceByOrderId'])->whereNumber('orderId');
        Route::get('orders/{id}', [OrderController::class, 'show'])->whereNumber('id');
        Route::post('orders/{orderId}/analytics-claim', [OrderAnalyticsClaimController::class, 'claimForAuthenticatedUser'])
            ->whereNumber('orderId')
            ->name('api.general.orders.analytics-claim');
        // Customer self-cancellation (owner-only, pending/processing + unpaid).
        // Delegates to the canonical status pipeline; staff cancellations
        // continue through PATCH /api/v1/orders/status.
        Route::post('orders/{id}/cancel', [OrderController::class, 'cancel'])->whereNumber('id');
        //======================== order tracking (authenticated) ========================//
        Route::get('my-orders', [OrderTrackingController::class, 'listUserOrders'])->name('api.tracking.my-orders');
        Route::get('orders/{orderId}/track', [OrderTrackingController::class, 'trackAuthenticatedOrder'])->name('api.tracking.order');
        //======================== digital downloads ========================//
        Route::get('digital/downloads', [\App\Http\Controllers\Api\General\DigitalDownloadController::class, 'index']);
        // W5 — license/access credential reveal (auth-scoped, never signed:
        // secrets must not appear in shareable URLs or referrer headers).
        Route::get('digital/license/{entitlement}/{asset}', [\App\Http\Controllers\Api\General\DigitalDownloadController::class, 'reveal'])
            ->whereUuid('entitlement')->whereUuid('asset')
            ->name('general.digital.license');
        // W7 — audited external redirect for URL assets (auth-scoped, no
        // credit consumption; the application never fetches the target).
        Route::get('digital/url/{entitlement}/{asset}', [\App\Http\Controllers\Api\General\DigitalDownloadController::class, 'redirectToExternal'])
            ->whereUuid('entitlement')->whereUuid('asset')
            ->name('general.digital.url');

        // Digital product downloads via temporary SIGNED urls. Note: this group
        // enforces `auth:sanctum` (outer) + `signed` + `throttle:30,1`, so
        // redemption currently requires BOTH a session and a valid signature.
        // If guest (signature-only) redemption is intended, this route must be
        // moved out of the sanctum group — product decision, not done here.
        // Ownership is enforced when the URL is issued; the controller
        // re-checks entitlement status, asset ownership and the download limit.
        Route::get('digital/download/{entitlement}/{asset}', [\App\Http\Controllers\Api\General\DigitalDownloadController::class, 'download'])
            ->middleware(['signed', 'throttle:30,1'])
            ->whereUuid('entitlement')->whereUuid('asset')
            ->name('general.digital.download');
        //========================= product reviews =========================//
        Route::post('products/{id}/reviews', [ProductController::class, 'addProductReview']);
        Route::put('products/reviews/{id}', [ProductController::class, 'updateProductReview']);
        //========================= device tokens (FCM) =========================//
        Route::post('device-tokens', [\App\Http\Controllers\Api\General\DeviceTokenController::class, 'store']);
        Route::delete('device-tokens', [\App\Http\Controllers\Api\General\DeviceTokenController::class, 'destroy']);
        //========================= site reviews =========================//
        Route::post('site-reviews', [SiteReviewController::class, 'store']);
        //======================== invoices ========================/
        Route::prefix('invoices')->group(function () {
            Route::get('my-invoices', [InvoiceController::class, 'myInvoices']);
            // verify route — required by InvoiceVerifyEndpointTest; do not drop on merge
            Route::get('verify/{uuid}', [InvoiceController::class, 'verify'])->middleware('throttle:5,1');
        });
    });
});

// Customer invoice PDF VIEW/DOWNLOAD via temporary SIGNED urls (no Sanctum).
// Ownership is enforced when the urls are generated (my-invoices / order invoice).
Route::prefix('v1/general/invoices')->middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('view/{uuid}', [\App\Http\Controllers\Api\InvoiceController::class, 'viewByUuidSigned'])
        ->whereUuid('uuid')->name('general.invoices.view');
    Route::get('download/{uuid}', [\App\Http\Controllers\Api\InvoiceController::class, 'downloadByUuidSigned'])
        ->whereUuid('uuid')->name('general.invoices.download');
});

Route::prefix('v1/general/shipping/labels')->middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('{uuid}', [\App\Http\Controllers\Api\General\ShipmentLabelController::class, 'show'])
        ->whereUuid('uuid')->name('general.shipping.labels.show');
});

// Proof of delivery files are private and served only via short-lived signed URLs.
// Signed link is bound to actor uid + permission/ownership check in controller.
Route::prefix('v1/general/shipments')->middleware(['signed', 'auth:sanctum', 'throttle:30,1'])->group(function () {
    Route::get('pods/{pod}/file', [\App\Http\Controllers\Api\Shipping\ShipmentPodFileController::class, 'show'])
        ->whereNumber('pod')
        ->name('api.v1.shipments.pods.file');
});

// NOTE: the signed digital-download route lives inside the `v1/general` group
// above (same name `general.digital.download`; effective middleware
// `auth:sanctum` (outer) + `signed` + `throttle:30,1`). A top-level
// signed-only duplicate was removed (RT-003): it was already shadowed at
// runtime (first-registered wins), so removal is a no-op. Guest
// (signature-only) redemption would require un-nesting — product decision.

// Admin tracking dashboard
Route::prefix('v1/admin/tracking')->middleware(['api', 'auth:sanctum', 'throttle:admin'])->group(function () {
    Route::get('dashboard', [AdminOrderTrackingController::class, 'dashboard'])->name('api.admin.tracking.dashboard');
    Route::get('orders', [AdminOrderTrackingController::class, 'listOrders'])->name('api.admin.tracking.orders');
    Route::get('orders/{orderId}', [AdminOrderTrackingController::class, 'trackOrder'])->whereNumber('orderId')->name('api.admin.tracking.order');
    Route::get('requires-attention', [AdminOrderTrackingController::class, 'requiresAttention'])->name('api.admin.tracking.attention');
});

// #178: manual outbox requeue is an admin-only, audited operator action.
Route::prefix('v1/admin/shipping-outbox')->middleware(['api', 'auth:sanctum', 'throttle:admin'])->group(function () {
    Route::post('{outbox}/requeue', [AdminShippingOutboxController::class, 'requeue'])
        ->whereNumber('outbox')
        ->name('api.admin.shipping-outbox.requeue');
});

// Guest public-tracking revocation (admin action; invalidates the hash).
Route::prefix('v1/admin/orders')->middleware(['api', 'auth:sanctum', 'throttle:admin'])->group(function () {
    Route::delete('{orderId}/guest-tracking', [GuestTrackingController::class, 'revoke'])
        ->whereNumber('orderId')
        ->middleware('permission:update-order-status')
        ->name('api.admin.orders.guest-tracking.revoke');
});

// Admin Google Ads product campaign management
Route::prefix('v1')->middleware(['api', 'auth:sanctum', 'throttle:admin'])->group(function () {
    Route::get('google-ads/campaign-types', [GoogleAdsController::class, 'campaignTypes'])
        ->name('api.admin.google-ads.campaign-types');
    Route::get('products/{product}/google-ads', [GoogleAdsController::class, 'index'])
        ->whereNumber('product')
        ->name('api.admin.products.google-ads.index');
    Route::post('products/{product}/google-ads', [GoogleAdsController::class, 'store'])
        ->whereNumber('product')
        ->name('api.admin.products.google-ads.store');
    Route::patch('google-ads/{adCampaign}/toggle', [GoogleAdsController::class, 'toggleStatus'])
        ->whereNumber('adCampaign')
        ->name('api.admin.google-ads.toggle');
});

// Legacy admin coupon helpers — backward-compat alias for the pre-existing
// /api/v1/admin/coupons/* URLs (tests, admin frontend). Canonical routes live
// in packages/marvel/src/Rest/Routes.php under /api/v1/coupons/* with the
// api.admin.coupons.* names; these aliases carry no names to avoid collision.

Route::prefix('v1/user')->middleware(['api', 'auth:sanctum', 'throttle:authenticated'])->group(function () {
    Route::get('notification-preferences', [NotificationPreferencesController::class, 'index'])->name('api.user.notification-preferences.index');
    Route::put('notification-preferences', [NotificationPreferencesController::class, 'update'])->name('api.user.notification-preferences.update');
    Route::post('devices/register', [NotificationPreferencesController::class, 'registerDevice'])->name('api.user.devices.register');
    Route::delete('devices/{deviceId}', [NotificationPreferencesController::class, 'unregisterDevice'])->whereNumber('deviceId')->name('api.user.devices.unregister');
    Route::get('notifications/history', [NotificationPreferencesController::class, 'notificationHistory'])->name('api.user.notifications.history');
    Route::delete('delete-account', [AccountController::class, 'destroy'])->name('api.user.account.destroy');
});


        // //======================== shipments ========================/
        // Route::get('shipments/track/{trackingNumber}', [ShipmentController::class, 'trackShipment'])->name('shipments.track');
        // Route::get('shipments/{id}', [ShipmentController::class, 'show'])->middleware('auth:sanctum');


//Card: 4242 4242 4242 4242
//Expiry: أي تاريخ مستقبلي
//CVC: أي 3 أرقام
//ZIP: أي قيمة مناسبة
Route::prefix('v1/representative')->middleware(['api', 'auth:sanctum', 'representative'])->group(function () {
    Route::get('me', [\App\Http\Controllers\Api\Representative\RepresentativeController::class, 'me'])->name('api.representative.me');
    Route::get('assignments', [\App\Http\Controllers\Api\Representative\RepresentativeController::class, 'assignments'])->name('api.representative.assignments.index');
    Route::get('assignments/{assignment}', [\App\Http\Controllers\Api\Representative\RepresentativeController::class, 'showAssignment'])->whereNumber('assignment')->name('api.representative.assignments.show');
    Route::get('attempts/{attempt}', [\App\Http\Controllers\Api\Representative\RepresentativeController::class, 'showAttempt'])->whereNumber('attempt')->name('api.representative.attempts.show');
    Route::get('pods/{pod}', [\App\Http\Controllers\Api\Representative\RepresentativeController::class, 'showPod'])->whereNumber('pod')->name('api.representative.pods.show');
    Route::post('assignments/{assignment}/attempts', [\App\Http\Controllers\Api\Representative\AssignmentController::class, 'storeAttempt'])->whereNumber('assignment')->name('api.representative.assignments.attempts.store');
});
