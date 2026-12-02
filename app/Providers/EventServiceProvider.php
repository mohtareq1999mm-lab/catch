<?php

namespace App\Providers;

use App\Events\AdminLoggedIn;
use App\Events\ContactMessageReceived;
use App\Events\Coupons\CouponActivated;
use App\Events\Coupons\CouponDisabled;
use App\Events\Coupons\CouponExpired;
use App\Events\Coupons\CouponTargetingChanged;
use App\Events\Coupons\CustomerMetricsUpdated;
use App\Events\Coupons\UserAddressChanged;
use App\Events\DigitalProductsDelivered;
use App\Events\FrontendCacheInvalidation;
use App\Events\Fulfillment\FulfillmentProgressed;
use App\Events\InvoiceCreated;
use App\Events\AssignedCouponConsumed;
use App\Events\CouponAssigned;
use App\Events\CouponCreated;
use App\Events\FlashSaleActivated;
use App\Events\OrderCancelled;
use App\Events\OrderCreated;
// Phase 0 (#18): without this import the mapping below resolved to the
// nonexistent App\Providers\OrderDelivered, leaving delivered notifications
// permanently unwired despite production dispatches from OrderService.
use App\Events\OrderDelivered;
use App\Events\OrderStatusChanged;
use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Events\ProductBackInStock;
use App\Events\ProductDiscountChanged;
use App\Events\ProductPriceDrop;
use App\Events\PromotionActivated;
use App\Events\ReviewApproved;
use App\Events\ReviewRejected;
use App\Events\UserRolesUpdated;
use App\Events\OrderShipped;
use App\Events\RefundApproved;
use App\Events\Refund\RefundProcessed;
use App\Listeners\RevokePendingDigitalEntitlements;
use App\Listeners\SendUserFlashSaleAvailableNotification;
use App\Listeners\SendUserPromotionAvailableNotification;
use App\Listeners\SendUserDigitalProductsAvailableNotification;
use App\Listeners\FulfillDigitalProducts;
use App\Listeners\ReleaseFulfillmentOnCodPlacement;
use App\Listeners\ReleaseFulfillmentOnPayment;
use App\Listeners\DispatchFrontendCacheInvalidation;
use App\Listeners\LogInvoiceCreated;
use App\Listeners\LogUserRolesUpdated;
use App\Listeners\GenerateInvoiceListener;
use App\Listeners\SendAdminLoginNotification;
use App\Listeners\SendContactMessageNotification;
use App\Listeners\RestoreProductInventory;
use App\Listeners\SendNewOrderNotification;
use App\Listeners\SendOrderCancelledNotification;
use App\Listeners\SendOrderStatusChangedNotification;
use App\Listeners\SendPaymentFailedNotification;
use App\Listeners\SendPaymentSucceededNotification;
use App\Listeners\Coupon\MarkCouponClaimRedeemed;
use App\Listeners\Coupons\CancelCouponDistribution;
use App\Listeners\Coupons\StartCouponDistribution;
use App\Listeners\Coupons\StartUserCouponDistribution;
use App\Listeners\SendUserCouponAssignedNotification;
use App\Listeners\SendUserCouponAvailableNotification;
use App\Listeners\SendUserCouponUsedNotification;
use App\Listeners\SendUserOrderCancelledNotification;
use App\Listeners\SendUserOrderCreatedNotification;
use App\Listeners\SendUserOrderDeliveredNotification;
use App\Listeners\SendUserPaymentFailedNotification;
use App\Listeners\SendUserPaymentSucceededNotification;
use App\Listeners\SendUserProductBackInStockNotification;
use App\Listeners\SendUserProductDiscountChangedNotification;
use App\Listeners\SendUserProductPriceDropNotification;
use App\Listeners\SendUserPromotionPriceDropNotification;
use App\Listeners\SendUserFlashSalePriceDropNotification;
use App\Listeners\SendUserReviewApprovedNotification;
use App\Listeners\SendUserReviewRejectedNotification;
use App\Observers\BrandObserver;
use App\Observers\AddressObserver;
use App\Observers\CategoryObserver;
use App\Observers\ContentPageObserver;
use App\Observers\CouponObserver;
use App\Observers\FlashSaleObserver;
use App\Observers\MediaCleanupObserver;
use App\Observers\PickupLocationObserver;
use App\Observers\ProductObserver;
use App\Observers\PromotionObserver;
use App\Observers\RoleObserver;
use App\Observers\SectionObserver;
use App\Observers\SectionTypeObserver;
use App\Observers\SectionTypeSettingObserver;
use App\Observers\StaticPageObserver;
use App\Observers\StaticSectionObserver;
use App\Observers\HeroObserver;
use App\Observers\UserObserver;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Marvel\Database\Models\Banner;
use Marvel\Database\Models\Address;
use Marvel\Database\Models\Brand;
use Marvel\Database\Models\Category;
use Marvel\Database\Models\Coupon;
use Marvel\Database\Models\FlashSale;
use Marvel\Database\Models\PickupLocation;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\Promotion;
use Marvel\Database\Models\Review;
use Marvel\Database\Models\Role;
use Marvel\Database\Models\SectionType;
use Marvel\Database\Models\SectionTypeSetting;
use Marvel\Database\Models\Shop;
use Marvel\Database\Models\Slider;
use Marvel\Database\Models\Hero;
use Marvel\Database\Models\User;
use Marvel\Models\ContentPage;
use Marvel\Models\Section;
use Marvel\Database\Models\StaticPage;
use Marvel\Database\Models\StaticSection;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        \Illuminate\Queue\Events\JobFailed::class => [
            \App\Listeners\HandleFailedQueueJob::class,
        ],
        AdminLoggedIn::class => [
            SendAdminLoginNotification::class,
        ],
        ContactMessageReceived::class => [
            SendContactMessageNotification::class,
        ],
        Registered::class => [
            SendEmailVerificationNotification::class,
            StartUserCouponDistribution::class,
        ],
        UserRolesUpdated::class => [
            LogUserRolesUpdated::class,
        ],
        OrderCancelled::class => [
            RestoreProductInventory::class,
            SendOrderCancelledNotification::class,
            SendUserOrderCancelledNotification::class,
        ],
        OrderDelivered::class => [
            SendUserOrderDeliveredNotification::class,
            \App\Listeners\RecordOrderDeliveredInTimeline::class,
        ],
        OrderCreated::class => [
            SendNewOrderNotification::class,
            SendUserOrderCreatedNotification::class,
            ReleaseFulfillmentOnCodPlacement::class,
            \App\Listeners\RecordOrderCreatedInTimeline::class,
        ],
        OrderStatusChanged::class => [
            SendOrderStatusChangedNotification::class,
            \App\Listeners\SendOrderStatusSMS::class,
            \App\Listeners\SendOrderStatusEmail::class,
            \App\Listeners\SendOrderPushNotification::class,
            \App\Listeners\RecordOrderStatusChangeInTimeline::class,
        ],
        PaymentFailed::class => [
            SendPaymentFailedNotification::class,
            SendUserPaymentFailedNotification::class,
            \App\Listeners\RecordPaymentFailedInTimeline::class,
        ],
        PaymentSucceeded::class => [
            SendPaymentSucceededNotification::class,
            GenerateInvoiceListener::class,
            SendUserPaymentSucceededNotification::class,
            FulfillDigitalProducts::class,
            ReleaseFulfillmentOnPayment::class,
            MarkCouponClaimRedeemed::class,
            \App\Listeners\RecordPaymentSuccessInTimeline::class,
            // Converge the order when payment lands after warehouse progress
            // (e.g. COD paid after delivery): maybeCompleteOrder inside the
            // sync recovers the delivered step; otherwise a harmless no-op.
            \App\Listeners\SyncOrderWithFulfillmentProgress::class,
            \App\Listeners\Google\SendGa4PurchaseOnPaymentSucceeded::class,
        ],
        OrderShipped::class => [
            \App\Listeners\RecordOrderShippedInTimeline::class,
        ],
        RefundApproved::class => [
            // Phase 10 unification: inventory restoration is owned by the
            // single Marvel-ESP registration alongside its fan-out siblings.
            // The duplicate registration that lived here dispatched a second
            // queued job per approval (harmless via the state claim, but
            // wasteful) — removed.
            \App\Listeners\RecordRefundApprovedInTimeline::class,
        ],
        RefundProcessed::class => [
            \App\Listeners\Refund\RecordRefundInTimeline::class,
            \App\Listeners\Google\SendGa4RefundOnRefundProcessed::class,
        ],
        // #137: shipment status/timeline/mirror writes live only in
        // ShipmentService. No listener writes those aggregates any more; the
        // status event is dispatched after commit for read-side consumers.
        \App\Events\Shipment\ShipmentStatusChanged::class => [
            \App\Listeners\RecordShipmentNotification::class,
        ],
        DigitalProductsDelivered::class => [
            SendUserDigitalProductsAvailableNotification::class,
        ],
        AssignedCouponConsumed::class => [
            SendUserCouponUsedNotification::class,
        ],
        CouponAssigned::class => [
            SendUserCouponAssignedNotification::class,
        ],
        CouponCreated::class => [
            SendUserCouponAvailableNotification::class,
        ],
        CouponActivated::class => [
            StartCouponDistribution::class,
        ],
        CouponTargetingChanged::class => [
            StartCouponDistribution::class,
        ],
        CouponDisabled::class => [
            CancelCouponDistribution::class,
        ],
        CouponExpired::class => [
            CancelCouponDistribution::class,
        ],
        UserAddressChanged::class => [
            StartUserCouponDistribution::class,
        ],
        CustomerMetricsUpdated::class => [
            StartUserCouponDistribution::class,
        ],
        PromotionActivated::class => [
            SendUserPromotionAvailableNotification::class,
            SendUserPromotionPriceDropNotification::class,
        ],
        FlashSaleActivated::class => [
            SendUserFlashSaleAvailableNotification::class,
            SendUserFlashSalePriceDropNotification::class,
        ],
        ReviewApproved::class => [
            SendUserReviewApprovedNotification::class,
        ],
        ReviewRejected::class => [
            SendUserReviewRejectedNotification::class,
        ],
        ProductDiscountChanged::class => [
            SendUserProductDiscountChangedNotification::class,
        ],
        ProductPriceDrop::class => [
            SendUserProductPriceDropNotification::class,
        ],
        ProductBackInStock::class => [
            SendUserProductBackInStockNotification::class,
        ],
        InvoiceCreated::class => [
            LogInvoiceCreated::class,
        ],
        FrontendCacheInvalidation::class => [
            DispatchFrontendCacheInvalidation::class,
        ],
        // Fulfillment milestones converge the order through the authoritative
        // Order Flow service (convergent nudges; illegal steps are logged
        // skips, never forced). See FulfillmentOrderSyncService matrix.
        FulfillmentProgressed::class => [
            \App\Listeners\SyncOrderWithFulfillmentProgress::class,
            // Tamara settlement: capture the authorised payment once the
            // goods have shipped (full-shipment gated; adapter fresh-read
            // pre-fence rejects/dedupes; capture is bookkeeping, never
            // completion). Tamara-gated internally by payment row checks.
            \App\Listeners\CaptureTamaraOnShipment::class,
        ],
    ];

    /**
     * The model observers for the application.
     *
     * @var array
     */
    protected $observers = [
        Address::class         => [AddressObserver::class],
        Product::class        => [ProductObserver::class, MediaCleanupObserver::class],
        Category::class       => [CategoryObserver::class, MediaCleanupObserver::class],
        Brand::class          => [BrandObserver::class, MediaCleanupObserver::class],
        Coupon::class         => [CouponObserver::class],
        FlashSale::class      => [FlashSaleObserver::class, MediaCleanupObserver::class],
        Promotion::class      => [PromotionObserver::class],
        Role::class           => [RoleObserver::class],
        User::class           => [UserObserver::class, MediaCleanupObserver::class],
        PickupLocation::class => [PickupLocationObserver::class],
        ContentPage::class          => [ContentPageObserver::class],
        Section::class              => [SectionObserver::class],
        SectionType::class          => [SectionTypeObserver::class],
        SectionTypeSetting::class   => [SectionTypeSettingObserver::class],
        StaticPage::class           => [StaticPageObserver::class],
        StaticSection::class        => [StaticSectionObserver::class],
        Banner::class         => [MediaCleanupObserver::class],
        Review::class         => [MediaCleanupObserver::class],
        Shop::class           => [MediaCleanupObserver::class],
        Slider::class         => [MediaCleanupObserver::class],
        Hero::class           => [HeroObserver::class, MediaCleanupObserver::class],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        //
    }
}
