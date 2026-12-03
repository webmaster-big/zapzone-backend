<?php

use App\Http\Controllers\Api\AccountingAnalyticsController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AddOnController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AttractionController;
use App\Http\Controllers\Api\AttractionPurchaseController;
use App\Http\Controllers\Api\AuthController as ApiAuthController;
use App\Http\Controllers\Api\AuthorizeNetAccountController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\LocationChangeRequestController;
use App\Http\Controllers\Api\BookingInvitationController;
use App\Http\Controllers\Api\PartyOrganizerController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\ClientErrorController;
use App\Http\Controllers\Api\CheckoutConcernController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerNotificationController;
use App\Http\Controllers\Api\DayOffController;
use App\Http\Controllers\Api\EmailCampaignController;
use App\Http\Controllers\Api\EmailNotificationController;
use App\Http\Controllers\Api\SmsNotificationController;
use App\Http\Controllers\Api\EmailTemplateController;
use App\Http\Controllers\Api\EscapeRoomSessionController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventPurchaseController;
use App\Http\Controllers\Api\FeeSupportController;
use App\Http\Controllers\Api\GiftCardController;
use App\Http\Controllers\Api\GlobalNoteController;
use App\Http\Controllers\Api\GoogleCalendarController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\MetricsController;
use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\MembershipPlanController;
use App\Http\Controllers\Api\MembershipPlanBenefitController;
use App\Http\Controllers\Api\MembershipCheckInController;
use App\Http\Controllers\Api\MembershipReportController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\PackageTimeSlotController;
use App\Http\Controllers\Api\PageAnalyticsController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PhotoDeliveryController;
use App\Http\Controllers\Api\PhotoLibraryController;
use App\Http\Controllers\Api\PhotoMediaController;
use App\Http\Controllers\Api\PhotoOverlayController;
use App\Http\Controllers\Api\PhotoPublicController;
use App\Http\Controllers\Api\PhotoReportController;
use App\Http\Controllers\Api\PhotoSessionController;
use App\Http\Controllers\Api\PhotoSettingController;
use App\Http\Controllers\Api\SlideshowQueueController;
use App\Http\Controllers\Api\PromoController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\ScheduleWindowController;
use App\Http\Controllers\Api\RsvpController;
use App\Http\Controllers\Api\SpecialPricingController;
use App\Http\Controllers\Api\TicketOrderController;
use App\Http\Controllers\Api\ShareableTokenController;
use App\Http\Controllers\Api\MobileAvailabilityController;
use App\Http\Controllers\Api\MobilePackageController;
use App\Http\Controllers\Api\MobilePushDeviceController;
use App\Http\Controllers\Api\MobileVersionController;
use App\Http\Controllers\Api\StreamController;
use App\Http\Controllers\Api\StripeController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WaiverAdController;
use App\Http\Controllers\Api\WaiverBulkInviteController;
use App\Http\Controllers\Api\DashboardSettingController;
use App\Http\Controllers\Api\WaiverController;
use App\Http\Controllers\Api\WaiverPublicController;
use App\Http\Controllers\Api\WaiverProfileController;
use App\Http\Controllers\Api\WaiverReportController;
use App\Http\Controllers\Api\WaiverSettingController;
use App\Http\Controllers\Api\WaiverTemplateController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('login', [ApiAuthController::class, 'login'])->middleware('throttle:sign-in'); // include
Route::post('customer-login', [ApiAuthController::class, 'customerLogin'])->middleware('throttle:sign-in'); // include
Route::post('customer-register', [ApiAuthController::class, 'customerRegister'])->middleware('throttle:sign-up'); // include

// --- Public waiver flows (token-addressed, no auth) ---
Route::get('waivers/access/{token}',          [WaiverPublicController::class, 'show']);
Route::get('waivers/status/{token}',          [WaiverPublicController::class, 'status']);
Route::post('waivers/access/{token}/submit',  [WaiverPublicController::class, 'submit'])->middleware('throttle:30,1,waiver-access-submit');
Route::get('waivers/kiosk/{templateId}',      [WaiverPublicController::class, 'kioskShow'])->whereNumber('templateId');
Route::post('waivers/kiosk/{templateId}/submit', [WaiverPublicController::class, 'kioskSubmit'])->middleware('throttle:60,1,waiver-kiosk-submit')->whereNumber('templateId');
Route::post('waivers/ads/learn-more', [WaiverAdController::class, 'learnMore'])->middleware('throttle:waiver-ad-learn-more');
Route::post('waivers/kiosk/{templateId}/lookup', [WaiverPublicController::class, 'kioskLookup'])->middleware('throttle:waiver-returning-lookup')->whereNumber('templateId');
Route::get('waivers/escape-room/{locationId}', [WaiverPublicController::class, 'escapeRoomKiosk'])->whereNumber('locationId')->middleware('throttle:escape-room-kiosk');
Route::get('waivers/escape-room/{locationId}/rooms/{packageId}', [WaiverPublicController::class, 'escapeRoomForm'])->whereNumber(['locationId', 'packageId'])->middleware('throttle:escape-room-kiosk');
Route::post('waivers/escape-room/{locationId}/submit', [WaiverPublicController::class, 'escapeRoomSubmit'])->whereNumber('locationId')->middleware('throttle:escape-room-submit');
// Bulk / chaperone (manage-token addressed, no auth)
Route::get('waivers/bulk/{manageToken}',             [WaiverPublicController::class, 'bulkShow']);
Route::post('waivers/bulk/{manageToken}/recipients', [WaiverPublicController::class, 'bulkAddRecipients'])->middleware('throttle:30,1,waiver-bulk-recipients');
Route::post('waivers/bulk/{manageToken}/send',       [WaiverPublicController::class, 'bulkSend'])->middleware('throttle:10,1,waiver-bulk-send');
Route::post('waivers/bulk/{manageToken}/recipients/{recipientId}/resend', [WaiverPublicController::class, 'bulkResendRecipient'])->middleware('throttle:10,1,waiver-bulk-resend')->whereNumber('recipientId');
Route::patch('waivers/bulk/{manageToken}/recipients/{recipientId}', [WaiverPublicController::class, 'bulkUpdateRecipient'])->middleware('throttle:10,1,waiver-bulk-edit')->whereNumber('recipientId');
Route::get('waivers/group/{shareableToken}',         [WaiverPublicController::class, 'groupShow']);
Route::post('waivers/group/{shareableToken}/submit', [WaiverPublicController::class, 'groupSubmit'])->middleware('throttle:30,1,waiver-group-submit');

Route::post('client-errors', [ClientErrorController::class, 'store'])->middleware('throttle:client-errors');

Route::middleware('throttle:visit-feedback')->group(function () {
    Route::get('visit-feedback/{token}', [\App\Http\Controllers\Api\VisitFeedbackController::class, 'show']);
    Route::post('visit-feedback/{token}', [\App\Http\Controllers\Api\VisitFeedbackController::class, 'rate']);
    Route::post('visit-feedback/{token}/unsubscribe', [\App\Http\Controllers\Api\VisitFeedbackController::class, 'unsubscribe']);
});
Route::post('email-unsubscribe/{token}', [\App\Http\Controllers\Api\VisitFeedbackController::class, 'unsubscribe'])->middleware('throttle:email-unsubscribe');
Route::get('email-unsubscribe/{token}', [\App\Http\Controllers\Api\VisitFeedbackController::class, 'unsubscribePage'])->middleware('throttle:email-unsubscribe');

// --- Public photo flows (passcode-protected devices and token-addressed customer pages, no auth) ---
Route::prefix('photos')->group(function () {
    Route::post('kiosk/{locationId}/unlock',   [PhotoPublicController::class, 'kioskUnlock'])->whereNumber('locationId')->middleware('throttle:photo-unlock');
    Route::get('kiosk/{locationId}',           [PhotoPublicController::class, 'kioskContext'])->whereNumber('locationId')->middleware('throttle:photo-kiosk');
    Route::post('kiosk/{locationId}/sessions', [PhotoPublicController::class, 'kioskStartSession'])->whereNumber('locationId')->middleware('throttle:photo-kiosk');

    Route::middleware('throttle:photo-kiosk')->group(function () {
        Route::post('kiosk/{locationId}/sessions/{photoSession}/capture', [PhotoPublicController::class, 'kioskCapture'])->whereNumber(['locationId', 'photoSession']);
        Route::post('kiosk/{locationId}/sessions/{photoSession}/retake',  [PhotoPublicController::class, 'kioskRetake'])->whereNumber(['locationId', 'photoSession']);
        Route::post('kiosk/{locationId}/sessions/{photoSession}/accept',  [PhotoPublicController::class, 'kioskAccept'])->whereNumber(['locationId', 'photoSession']);
        Route::post('kiosk/{locationId}/sessions/{photoSession}/timeout', [PhotoPublicController::class, 'kioskTimeout'])->whereNumber(['locationId', 'photoSession']);
    });

    Route::post('slideshow/{locationId}/unlock', [PhotoPublicController::class, 'slideshowUnlock'])->whereNumber('locationId')->middleware('throttle:photo-unlock');
    Route::get('slideshow/{locationId}/feed',    [PhotoPublicController::class, 'slideshowFeed'])->whereNumber('locationId')->middleware('throttle:photo-slideshow');

    // The ONLY read path for photo media. Media lives on a private disk; this route is
    // reachable solely via a short-lived signed URL minted after an authorization check.
    Route::get('media/{photo}/{variant}', [PhotoMediaController::class, 'show'])
        ->whereNumber('photo')
        ->whereIn('variant', ['delivery', 'slideshow', 'thumb'])
        ->middleware(['signed', 'throttle:photo-media'])
        ->name('photos.media');

    Route::get('qr/{qrToken}',                    [PhotoPublicController::class, 'resolveQr'])->middleware('throttle:photo-customer');
    Route::get('access/{accessToken}',            [PhotoPublicController::class, 'photoPage'])->middleware('throttle:photo-customer');
    Route::post('access/{accessToken}/contact',   [PhotoPublicController::class, 'submitKioskContact'])->middleware('throttle:photo-unlock');
    Route::get('access/{accessToken}/photos/{photoId}/download', [PhotoPublicController::class, 'downloadPhoto'])->whereNumber('photoId')->middleware('throttle:photo-media');
});

Route::middleware('throttle:120,1,analytics')->group(function () {
    Route::post('analytics/track',       [PageAnalyticsController::class, 'track']);
    Route::post('analytics/track/batch', [PageAnalyticsController::class, 'trackBatch']);
    Route::post('analytics/duration',    [PageAnalyticsController::class, 'patchDuration']);
});

Route::post('analytics/identify', [\App\Http\Controllers\Api\VisitorTrackingController::class, 'identify'])
    ->middleware('throttle:analytics-identify');

Route::get('authorize-net/public-key/{locationId}', [AuthorizeNetAccountController::class, 'getPublicKey']); // include
Route::get('authorize-net/accounts/all', [AuthorizeNetAccountController::class, 'allAccounts'])->middleware(['auth:sanctum', 'staff']);
Route::post('authorize-net/test-connection', [AuthorizeNetAccountController::class, 'testConnection'])->middleware(['auth:sanctum', 'staff']);
Route::post('authorize-net/test-connection/{locationId}', [AuthorizeNetAccountController::class, 'testConnectionForLocation'])->middleware(['auth:sanctum', 'staff']);



Route::get('/packages/grouped-by-name', [PackageController::class, 'packagesGroupedByName']); // include
Route::get('/packages/{id}', [PackageController::class, 'show']); // include
Route::get('attractions/grouped', [AttractionController::class, 'attractionsGroupedByName']);  // include
Route::get('attractions/popular', [AttractionController::class, 'getPopular']);
Route::get('attractions/location/{locationId}', [AttractionController::class, 'getByLocation']);
Route::get('attractions/{id}/slot-availability/{date}', [AttractionController::class, 'slotAvailability'])->middleware('throttle:120,1,slot-availability');
Route::get('custom-fields/applicable', [\App\Http\Controllers\Api\CustomFieldController::class, 'applicable'])->middleware('throttle:custom-fields');
Route::get('attractions/{id}', [AttractionController::class, 'show']); // include
Route::get('packages/location/{locationId}', [PackageController::class, 'getByLocation']);

Route::get('membership-plans/public', [MembershipPlanController::class, 'publicIndex']); // include

Route::get('customers/search', [CustomerController::class, 'search']); // include

Route::post('customers', [CustomerController::class, 'store'])->middleware('throttle:sign-up'); // include

Route::get('customers/bookings', [BookingController::class, 'customerBookings']); //include

Route::post('payments/charge', [PaymentController::class, 'charge'])->middleware('throttle:payment-charge'); // include

Route::post('bookings', [BookingController::class, 'store']); // include
Route::post('bookings/{booking}/qrcode', [BookingController::class, 'storeQrCode']); // include
Route::delete('bookings/{booking}', [BookingController::class, 'destroy']);
Route::delete('bookings/{id}/force-delete', [BookingController::class, 'publicForceDelete']);

Route::post('ticket-orders/quote', [TicketOrderController::class, 'quote'])->middleware('throttle:order-quote');
Route::post('ticket-orders', [TicketOrderController::class, 'store'])->middleware('throttle:order-create');
Route::delete('ticket-orders/{id}/rollback', [TicketOrderController::class, 'publicRollback'])->middleware('throttle:10,1,order-rollback');
Route::post('ticket-orders/{id}/qrcode', [TicketOrderController::class, 'storeQrCode'])->middleware('throttle:20,1,order-qrcode');

Route::post('attraction-purchases', [AttractionPurchaseController::class, 'store']); // include
Route::post('attraction-purchases/{attractionPurchase}/qrcode', [AttractionPurchaseController::class, 'storeQrCode'])->middleware('throttle:20,1,ticket-receipt'); // include
Route::get('attraction-purchases/customer', [AttractionPurchaseController::class, 'customerPurchases']); // include
Route::delete('attraction-purchases/{attractionPurchase}', [AttractionPurchaseController::class, 'destroy']);
Route::delete('attraction-purchases/{id}/force-delete', [AttractionPurchaseController::class, 'publicForceDelete']);

Route::get('locations', [LocationController::class, 'index']);
Route::get('storefront/locations', [LocationController::class, 'storefront']);
Route::get('storefront/brand', [CompanyController::class, 'storefront']);

Route::post('users', [UserController::class, 'store'])->middleware('throttle:10,1,registration');

// Reads and store() stay public: the storefront checkout flow needs them. update() and
// destroy() reschedule/void a booking's slot, so they moved into the staff group below - no
// frontend caller uses those two verbs.
Route::apiResource('package-time-slots', PackageTimeSlotController::class)->only(['index', 'store', 'show']); // include
Route::get('package-time-slots/available-slots/{packageId}/{date}', [PackageTimeSlotController::class, 'getAvailableSlotsAuto']); // include


Route::post('shareable-tokens/check', [ShareableTokenController::class, 'check'])->middleware('throttle:30,1,invite-check');
Route::post('shareable-tokens', [ShareableTokenController::class, 'store'])->middleware('throttle:20,1,invite-create');

Route::post('contacts/deactivate', [ContactController::class, 'deactivate']);

Route::post('checkout-concerns', [CheckoutConcernController::class, 'store'])->middleware('throttle:checkout-concern');
Route::post('checkout-concerns/abandoned', [CheckoutConcernController::class, 'abandon'])->middleware('throttle:checkout-abandon');

Route::get('rsvp/{token}', [RsvpController::class, 'show']); // include
Route::post('rsvp/{token}', [RsvpController::class, 'store']); // include

Route::get('registration-forms/{code}', [\App\Http\Controllers\Api\RegistrationFormController::class, 'show'])->where('code', '[A-Za-z0-9-]{8,40}')->middleware('throttle:registration-form-view');
Route::post('registration-forms/{code}', [\App\Http\Controllers\Api\RegistrationFormController::class, 'store'])->where('code', '[A-Za-z0-9-]{8,40}')->middleware('throttle:registration-form-submit');

Route::get('events/grouped-by-name', [EventController::class, 'eventsGroupedByName']); // include
Route::get('events', [EventController::class, 'index']);
Route::get('events/{event}', [EventController::class, 'show']); // include
Route::get('events/location/{locationId}', [EventController::class, 'getByLocation']);
Route::get('events/{event}/available-dates', [EventController::class, 'getAvailableDates']); // include
Route::get('events/{event}/available-time-slots/{date}', [EventController::class, 'getAvailableTimeSlots']); // include
Route::post('event-purchases', [EventPurchaseController::class, 'store']);
Route::get('event-purchases/customer', [EventPurchaseController::class, 'customerPurchases']); // include
Route::delete('event-purchases/{eventPurchase}', [EventPurchaseController::class, 'destroy']);
Route::delete('event-purchases/{id}/force-delete', [EventPurchaseController::class, 'publicForceDelete']);

Route::get('day-offs/location/{locationId}', [DayOffController::class, 'getByLocation']); // include

Route::get('special-pricings/for-entity', [SpecialPricingController::class, 'getForEntity']); // include
Route::post('special-pricings/check-date', [SpecialPricingController::class, 'checkDate']); // include
Route::get('special-pricings/upcoming-dates', [SpecialPricingController::class, 'getUpcomingDates']); // include
Route::get('special-pricings/deals', [SpecialPricingController::class, 'deals']); // include
Route::get('fee-supports/for-entity', [FeeSupportController::class, 'getForEntity']); // include
Route::get('booking-fee', [\App\Http\Controllers\Api\BookingFeeController::class, 'show']);

Route::post('promos/validate-code', [PromoController::class, 'validateByCode'])->middleware('throttle:discount-code-validate'); // include
Route::post('gift-cards/validate-code', [GiftCardController::class, 'validateByCode'])->middleware('throttle:discount-code-validate'); // include
Route::post('gift-cards/purchase', [GiftCardController::class, 'purchase'])->middleware('throttle:gift-card-purchase');

Route::get('google-calendar/callback', [GoogleCalendarController::class, 'handleCallback']);

//ignore
Route::prefix('mobile')->group(function () {
    Route::get('version', [MobileVersionController::class, 'index']);
    Route::get('locations', [MobileAvailabilityController::class, 'getLocations']);
    Route::get('locations/{locationId}/packages', [MobileAvailabilityController::class, 'getPackagesByLocationAndDate']);
    Route::get('packages/{packageId}/availability', [MobileAvailabilityController::class, 'getPackageAvailability']);
});

Route::prefix('staff-pin')->group(function () {
    Route::get('terminal-context', [\App\Http\Controllers\Api\StaffTerminalController::class, 'context'])
        ->middleware('throttle:staff-pin-context');
    Route::post('unlock', [\App\Http\Controllers\Api\StaffPinController::class, 'unlock'])
        ->middleware(['staff.terminal', 'throttle:staff-pin-unlock']);
});

Route::get('customer/party/{booking}', [PartyOrganizerController::class, 'show'])->middleware('throttle:party-organizer');
Route::post('customer/party/{booking}/guests', [PartyOrganizerController::class, 'addGuests'])->middleware('throttle:party-organizer-add');
Route::post('customer/party/{booking}/guests/{recipientId}/resend', [PartyOrganizerController::class, 'resend'])->middleware('throttle:party-organizer-send')->whereNumber('recipientId');
Route::patch('customer/party/{booking}/guests/{recipientId}', [PartyOrganizerController::class, 'update'])->middleware('throttle:party-organizer-send')->whereNumber('recipientId');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', function (Request $request) {
        $user = $request->user();

        return $user instanceof \App\Models\User
            ? array_merge($user->toArray(), $user->locationAccessPayload())
            : $user;
    });

    Route::post('logout', [ApiAuthController::class, 'logout']); // include

    // auth:sanctum alone would let a customer token in — ScopesByAuthUser applies no
    // scoping for a non-staff principal, so these need the fail-closed staff gate.
    Route::middleware('staff')->group(function () {
        Route::get('targeting-options', [\App\Http\Controllers\Api\TargetingOptionController::class, 'index']);

        Route::get('staff-locations', [\App\Http\Controllers\Api\StaffLocationController::class, 'index']);
        Route::put('staff-locations/active', [\App\Http\Controllers\Api\StaffLocationController::class, 'activate']);

        // A manager's PIN approves a booking that overlaps something already in the space. Any
        // staff member may ASK (they are standing at the desk with the manager); only a manager's
        // PIN will actually mint a token, and only a manager can set one.
        Route::get('override-pin', [\App\Http\Controllers\Api\OverridePinController::class, 'show']);
        Route::post('override-pin', [\App\Http\Controllers\Api\OverridePinController::class, 'store']);
        Route::post('override-pin/verify', [\App\Http\Controllers\Api\OverridePinController::class, 'verify']);

        Route::get('staff-pin/status', [\App\Http\Controllers\Api\StaffPinController::class, 'status']);
        Route::post('staff-pin/lock', [\App\Http\Controllers\Api\StaffPinController::class, 'lock']);
        Route::post('staff-pin/self', [\App\Http\Controllers\Api\StaffPinController::class, 'setOwn'])
            ->middleware('throttle:staff-pin-manage');

        Route::middleware(['staff:company_admin|location_manager', 'throttle:staff-pin-manage'])->group(function () {
            Route::get('staff-pin/roster', [\App\Http\Controllers\Api\StaffPinController::class, 'roster']);
            Route::post('staff-pin/users/{user}', [\App\Http\Controllers\Api\StaffPinController::class, 'issue']);
            Route::delete('staff-pin/users/{user}', [\App\Http\Controllers\Api\StaffPinController::class, 'clear']);
            Route::post('staff-pin/users/{user}/unlock', [\App\Http\Controllers\Api\StaffPinController::class, 'unlockAccount']);

            Route::get('staff-terminals', [\App\Http\Controllers\Api\StaffTerminalController::class, 'index']);
            Route::post('staff-terminals', [\App\Http\Controllers\Api\StaffTerminalController::class, 'store']);
            Route::patch('staff-terminals/{staffTerminal}', [\App\Http\Controllers\Api\StaffTerminalController::class, 'update']);
            Route::delete('staff-terminals/{staffTerminal}', [\App\Http\Controllers\Api\StaffTerminalController::class, 'destroy']);
        });

        Route::get('custom-fields', [\App\Http\Controllers\Api\CustomFieldController::class, 'index']);
        Route::get('custom-fields/{customField}', [\App\Http\Controllers\Api\CustomFieldController::class, 'show']);
    });

    // Creating or retargeting a required question changes what every guest is asked, so
    // it stays with the roles the admin UI already limits the page to.
    Route::middleware('staff:company_admin|admin|location_manager')->group(function () {
        Route::post('custom-fields', [\App\Http\Controllers\Api\CustomFieldController::class, 'store']);
        Route::put('custom-fields/{customField}', [\App\Http\Controllers\Api\CustomFieldController::class, 'update']);
        Route::delete('custom-fields/{customField}', [\App\Http\Controllers\Api\CustomFieldController::class, 'destroy']);
    });

    Route::get('ticket-orders', [TicketOrderController::class, 'index']);
    Route::get('ticket-orders/{ticketOrder}', [TicketOrderController::class, 'show']);
    Route::post('ticket-orders/{ticketOrder}/check-in', [TicketOrderController::class, 'checkIn'])->middleware('staff');
    Route::post('ticket-orders/{ticketOrder}/cancel', [TicketOrderController::class, 'cancel'])->middleware('staff');

    Route::get('metrics/dashboard/{user}', [MetricsController::class, 'dashboard'])->middleware('staff');
    Route::get('metrics/attendant', [MetricsController::class, 'attendant'])->middleware('staff');

    Route::get('analytics/company', [AnalyticsController::class, 'getCompanyAnalytics'])->middleware('staff');
    Route::post('analytics/company/export', [AnalyticsController::class, 'exportAnalytics'])->middleware('staff');

    Route::get('analytics/location', [AnalyticsController::class, 'getLocationAnalytics'])->middleware('staff');
    Route::post('analytics/location/export', [AnalyticsController::class, 'exportAnalytics'])->middleware('staff');

    Route::get('accounting-analytics/report', [AccountingAnalyticsController::class, 'getReport'])->middleware('staff');
    Route::get('accounting-analytics/summary-trend', [AccountingAnalyticsController::class, 'getSummaryTrend'])->middleware('staff');
    Route::get('accounting-analytics/export', [AccountingAnalyticsController::class, 'exportReport'])->middleware('staff');
    Route::get('accounting-analytics/card-detail', [AccountingAnalyticsController::class, 'getCardDetail'])->middleware('staff');
    Route::get('accounting-analytics/card-preferences', [AccountingAnalyticsController::class, 'getCardPreferences'])->middleware('staff');
    Route::put('accounting-analytics/card-preferences', [AccountingAnalyticsController::class, 'saveCardPreferences'])->middleware('staff');

    Route::middleware('staff')->group(function () {
        Route::get('page-analytics/overview',          [PageAnalyticsController::class, 'overview']);
        Route::get('page-analytics/timeseries',        [PageAnalyticsController::class, 'timeseries']);
        Route::get('page-analytics/top-pages',         [PageAnalyticsController::class, 'topPages']);
        Route::get('page-analytics/top-entities',      [PageAnalyticsController::class, 'topEntities']);
        Route::get('page-analytics/sources',           [PageAnalyticsController::class, 'sources']);
        Route::get('page-analytics/devices',           [PageAnalyticsController::class, 'devices']);
        Route::get('page-analytics/funnel',            [PageAnalyticsController::class, 'funnel']);
        Route::get('page-analytics/conversions',       [PageAnalyticsController::class, 'conversions']);
        Route::get('page-analytics/events',            [PageAnalyticsController::class, 'events']);
        Route::get('page-analytics/live',              [PageAnalyticsController::class, 'live']);
        Route::get('page-analytics/landing-pages',     [PageAnalyticsController::class, 'landingPages']);
        Route::get('page-analytics/searches',          [PageAnalyticsController::class, 'searches']);

        Route::prefix('visitor-sessions')->middleware('staff')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\VisitorTrackingController::class, 'sessions']);
            Route::get('/statistics', [\App\Http\Controllers\Api\VisitorTrackingController::class, 'statistics']);
            Route::get('/export', [\App\Http\Controllers\Api\VisitorTrackingController::class, 'export']);
            Route::get('/detail', [\App\Http\Controllers\Api\VisitorTrackingController::class, 'detail']);
        });
        Route::get('page-analytics/promo-performance', [PageAnalyticsController::class, 'promoPerformance']);
        Route::get('page-analytics/gift-card-performance', [PageAnalyticsController::class, 'giftCardPerformance']);
        Route::get('page-analytics/attribution',       [PageAnalyticsController::class, 'attribution']);
        Route::get('page-analytics/entities-leaderboard', [PageAnalyticsController::class, 'entitiesLeaderboard']);
        Route::get('page-analytics/entities/{type}/{id}', [PageAnalyticsController::class, 'entityDetail'])
            ->whereIn('type', ['package', 'attraction', 'event', 'booking', 'attraction_purchase', 'event_purchase', 'gift_card', 'promo'])
            ->whereNumber('id');
        Route::get('page-analytics/sessions/{sessionId}', [PageAnalyticsController::class, 'session']);
    });

    Route::apiResource('companies', CompanyController::class)->only(['index', 'show'])->middleware('staff');
    Route::apiResource('companies', CompanyController::class)->only(['store', 'update', 'destroy'])->middleware('staff:company_admin|admin|location_manager');
    Route::get('companies/{company}/statistics', [CompanyController::class, 'statistics'])->middleware('staff');
    Route::patch('companies/{company}/logo', [CompanyController::class, 'updateLogo'])->middleware('staff:company_admin|admin|location_manager');

    Route::post('locations', [LocationController::class, 'store'])->middleware('staff:company_admin|admin|location_manager');
    Route::apiResource('locations', LocationController::class)->only(['show'])->middleware('staff');
    Route::apiResource('locations', LocationController::class)->only(['update', 'destroy'])->middleware('staff:company_admin|admin|location_manager');
    Route::get('locations/company/{companyId}', [LocationController::class, 'getByCompany'])->middleware('staff');
    Route::patch('locations/{location}/toggle-status', [LocationController::class, 'toggleStatus'])->middleware('staff:company_admin|admin|location_manager');
    Route::patch('locations/{location}/logo', [LocationController::class, 'updateLogo'])->middleware('staff:company_admin|admin');
    Route::get('locations/{location}/statistics', [LocationController::class, 'statistics'])->middleware('staff');

    Route::middleware('staff')->group(function () {
        Route::apiResource('users', UserController::class)->except(['store']);
        Route::post('users/staff', [UserController::class, 'createWithCredentials']);
        Route::post('users/{user}/resend-credentials', [UserController::class, 'resendCredentials']);
        Route::get('users/company/{companyId}', [UserController::class, 'getByCompany']);
        Route::get('users/location/{locationId}', [UserController::class, 'getByLocation']);
        Route::get('users/role/{role}', [UserController::class, 'getByRole']);
        Route::patch('users/{user}/toggle-status', [UserController::class, 'toggleStatus']);
        Route::patch('users/{user}/update-last-login', [UserController::class, 'updateLastLogin']);
        Route::patch('users/{user}/update-email', [UserController::class, 'updateEmail']);
        Route::patch('users/{user}/update-password', [UserController::class, 'updatePassword']);
        Route::patch('users/{user}/update-profile-path', [UserController::class, 'updateProfilePath']);
        Route::post('users/bulk-delete', [UserController::class, 'bulkDelete']);
    });

    Route::get('customers/list/{user}', [CustomerController::class, 'fetchCustomerList'])->middleware('staff');
    Route::get('customers/analytics', [CustomerController::class, 'analytics'])->middleware('staff');
    Route::post('customers/analytics/export', [CustomerController::class, 'exportAnalytics'])->middleware('staff');
    Route::apiResource('customers', CustomerController::class)->except(['store'])->middleware('staff');
    Route::patch('customers/{customer}/toggle-status', [CustomerController::class, 'toggleStatus'])->middleware('staff');
    Route::get('customers/{customer}/statistics', [CustomerController::class, 'statistics'])->middleware('staff');
    Route::patch('customers/{customer}/update-last-visit', [CustomerController::class, 'updateLastVisit'])->middleware('staff');

    Route::get('categories', [CategoryController::class, 'index']);
    Route::middleware('staff:company_admin|admin|location_manager')->group(function () {
        Route::post('categories', [CategoryController::class, 'store']);
        Route::get('categories/{category}', [CategoryController::class, 'show']);
        Route::put('categories/{category}', [CategoryController::class, 'update']);
        Route::patch('categories/{category}', [CategoryController::class, 'update']);
        Route::delete('categories/{category}', [CategoryController::class, 'destroy']);
    });

    // Lightweight and mobile-optimized packages list
    Route::get('mobile/packages', [MobilePackageController::class, 'index']);

    // Mobile app version management (Web Admin)
    Route::get('mobile/versions', [MobileVersionController::class, 'adminIndex'])->middleware('staff:company_admin|admin|location_manager');
    Route::put('mobile/version/{mobileAppVersion}', [MobileVersionController::class, 'update'])->middleware('staff:company_admin|admin|location_manager');

    // Expo push token registration for the staff mobile app
    Route::post('mobile/push-devices', [MobilePushDeviceController::class, 'store']);
    Route::delete('mobile/push-devices', [MobilePushDeviceController::class, 'destroy']);

    Route::post('packages/room/create', [PackageController::class, 'storePackageRoom'])->middleware('staff');
    Route::patch('packages/bulk-update-min-notice', [PackageController::class, 'bulkUpdateMinBookingNotice'])->middleware('staff');
    Route::apiResource('packages', PackageController::class)->middleware('staff');
    Route::post('packages/{id}/restore', [PackageController::class, 'restore'])->middleware('staff');
    Route::delete('packages/{id}/force', [PackageController::class, 'forceDelete'])->middleware('staff');
    Route::delete('packages/addons/{packageId}', [PackageController::class, 'deletePackageAddOns'])->middleware('staff');
    Route::post('packages/bulk-import', [PackageController::class, 'bulkImport'])->middleware('staff');
    Route::get('packages/category/{category}', [PackageController::class, 'getByCategory'])->middleware('staff');
    Route::patch('packages/{package}/toggle-status', [PackageController::class, 'toggleIsActiveStatus'])->middleware('staff');
    Route::patch('packages/{package}/online-availability', [PackageController::class, 'updateOnlineAvailability'])->middleware('staff:company_admin|admin|location_manager');
    Route::post('packages/reorder', [PackageController::class, 'reorder'])->middleware('staff');
    Route::post('packages/{package}/attractions/attach', [PackageController::class, 'attachAttractions'])->middleware('staff');
    Route::post('packages/{package}/attractions/detach', [PackageController::class, 'detachAttractions'])->middleware('staff');
    Route::post('packages/{package}/addons/attach', [PackageController::class, 'attachAddOns'])->middleware('staff');
    Route::post('packages/{package}/addons/detach', [PackageController::class, 'detachAddOns'])->middleware('staff');

    Route::get('packages/{package}/availability-schedules', [PackageController::class, 'getAvailabilitySchedules'])->middleware('staff');
    Route::post('packages/{package}/availability-schedules', [PackageController::class, 'storeAvailabilitySchedule'])->middleware('staff');
    Route::put('packages/{package}/availability-schedules', [PackageController::class, 'updateAvailabilitySchedules'])->middleware('staff');
    Route::delete('packages/{package}/availability-schedules/{scheduleId}', [PackageController::class, 'deleteAvailabilitySchedule'])->middleware('staff');

    Route::get('attractions/category/{category}', [AttractionController::class, 'getByCategory']);
    Route::apiResource('attractions', AttractionController::class)->only(['index']);
    Route::get('attractions/{attraction}/statistics', [AttractionController::class, 'statistics'])->middleware('staff');

    Route::middleware('staff')->group(function () {
        Route::post('attractions/bulk-import', [AttractionController::class, 'bulkImport']);
        Route::apiResource('attractions', AttractionController::class)->only(['store', 'update', 'destroy']);
        Route::patch('attractions/{attraction}/toggle-status', [AttractionController::class, 'toggleStatus']);
        Route::patch('attractions/{attraction}/activate', [AttractionController::class, 'activate']);
        Route::patch('attractions/{attraction}/deactivate', [AttractionController::class, 'deactivate']);
        Route::post('attractions/bulk-delete', [AttractionController::class, 'bulkDelete']);
        Route::post('attractions/reorder', [AttractionController::class, 'reorder']);
    });

    Route::get('attraction-purchases/trashed', [AttractionPurchaseController::class, 'trashed'])->middleware('staff');
    Route::get('attraction-purchases/statistics', [AttractionPurchaseController::class, 'statistics'])->middleware('staff');
    Route::post('attraction-purchases/bulk-restore', [AttractionPurchaseController::class, 'bulkRestore'])->middleware('staff');
    Route::apiResource('attraction-purchases', AttractionPurchaseController::class)->except(['store', 'destroy'])->middleware('staff');
    Route::patch('attraction-purchases/{attractionPurchase}/update-status', [AttractionPurchaseController::class, 'updateStatus'])->middleware('staff');
    Route::post('attraction-purchases/{attractionPurchase}/special-quote', [AttractionPurchaseController::class, 'specialQuote'])->middleware('staff');
    Route::get('attraction-purchases/customer/{customerId}', [AttractionPurchaseController::class, 'getByCustomer'])->middleware('staff');
    Route::get('attraction-purchases/attraction/{attractionId}', [AttractionPurchaseController::class, 'getByAttraction'])->middleware('staff');
    Route::patch('attraction-purchases/{attractionPurchase}/confirm', [AttractionPurchaseController::class, 'markAsConfirmed'])->middleware('staff');
    Route::patch('attraction-purchases/{attractionPurchase}/cancel', [AttractionPurchaseController::class, 'cancel'])->middleware('staff');
    Route::post('attraction-purchases/{attractionPurchase}/send-receipt', [AttractionPurchaseController::class, 'sendReceipt'])->middleware('staff');
    Route::get('attraction-purchases/{id}/verify', [AttractionPurchaseController::class, 'verify'])->middleware('staff');
    Route::patch('attraction-purchases/{id}/check-in', [AttractionPurchaseController::class, 'checkIn'])->middleware('staff');
    Route::post('attraction-purchases/bulk-delete', [AttractionPurchaseController::class, 'bulkDelete'])->middleware('staff');
    Route::post('attraction-purchases/{id}/restore', [AttractionPurchaseController::class, 'restore'])->middleware('staff');

    Route::middleware('staff')->group(function () {
        Route::get('schedule/day-window', [ScheduleWindowController::class, 'dayWindow']);
    });

    Route::apiResource('rooms', RoomController::class)->only(['index', 'show']);
    Route::get('rooms/location/{locationId}', [RoomController::class, 'getByLocation']);
    Route::get('rooms/available', [RoomController::class, 'getAvailableRooms']);

    Route::middleware('staff')->group(function () {
        Route::apiResource('rooms', RoomController::class)->only(['store', 'update', 'destroy']);
        Route::patch('rooms/{room}/toggle-availability', [RoomController::class, 'toggleAvailability']);
        Route::patch('rooms/area-group/{areaGroup}/update-booking-interval', [RoomController::class, 'updateBookingIntervalByAreaGroup']);
        Route::post('rooms/bulk-delete', [RoomController::class, 'bulkDelete']);
    });

    Route::middleware('staff')->group(function () {
        Route::get('day-offs/calendar', [DayOffController::class, 'calendar']);
        Route::post('day-offs/check-date', [DayOffController::class, 'checkDate']);
    });

    Route::middleware('staff:company_admin|admin|location_manager')->group(function () {
        Route::get('day-offs/change-log', [DayOffController::class, 'changeLog']);
        Route::apiResource('day-offs', DayOffController::class)->only(['store', 'update', 'destroy']);
        Route::post('day-offs/bulk-delete', [DayOffController::class, 'bulkDelete']);
    });

    Route::apiResource('day-offs', DayOffController::class)->only(['index', 'show'])->middleware('staff');

    Route::get('special-pricings/location/{locationId}', [SpecialPricingController::class, 'getByLocation'])->middleware('staff');
    Route::patch('special-pricings/{specialPricing}/toggle-status', [SpecialPricingController::class, 'toggleStatus'])->middleware('staff');
    Route::post('special-pricings/bulk-delete', [SpecialPricingController::class, 'bulkDelete'])->middleware('staff');
    Route::apiResource('special-pricings', SpecialPricingController::class)->middleware('staff');

    Route::get('fee-supports/location/{locationId}', [FeeSupportController::class, 'getByLocation'])->middleware('staff');
    Route::patch('fee-supports/{feeSupport}/toggle-status', [FeeSupportController::class, 'toggleStatus'])->middleware('staff');
    Route::post('fee-supports/bulk-delete', [FeeSupportController::class, 'bulkDelete'])->middleware('staff');
    Route::apiResource('fee-supports', FeeSupportController::class)->middleware('staff');

    Route::apiResource('addons', AddOnController::class)->only(['index', 'show']);
    Route::get('addons/location/{locationId}', [AddOnController::class, 'getByLocation']);
    Route::get('addons/popular', [AddOnController::class, 'getPopular']);

    Route::middleware('staff')->group(function () {
        Route::apiResource('addons', AddOnController::class)->only(['store', 'update', 'destroy']);
        Route::patch('addons/{addOn}/toggle-status', [AddOnController::class, 'toggleStatus']);
        Route::post('addons/bulk-delete', [AddOnController::class, 'bulkDelete']);
        Route::post('addons/bulk-import', [AddOnController::class, 'bulkImport']);
    });

    Route::apiResource('global-notes', GlobalNoteController::class)->middleware('staff');
    Route::get('global-notes/package/{packageId}', [GlobalNoteController::class, 'getForPackage'])->middleware('staff');
    Route::patch('global-notes/{globalNote}/toggle-status', [GlobalNoteController::class, 'toggleStatus'])->middleware('staff');

    Route::get('gift-cards', [GiftCardController::class, 'index']);
    Route::get('gift-cards/{gift_card}', [GiftCardController::class, 'show'])->whereNumber('gift_card');
    Route::post('gift-cards/claim', [GiftCardController::class, 'claim'])->middleware('throttle:gift-card-claim');
    Route::middleware('staff')->group(function () {
        // Booking change log: staff-only. A customer token passes auth:sanctum (see EnsureStaff),
        // so these must not sit on bare auth:sanctum.
        // Venue-only booking changes (see the note on the bookings apiResource below).
        Route::post('bookings/bulk-restore', [BookingController::class, 'bulkRestore']);
        Route::get('bookings/custom-package/categories', [BookingController::class, 'customPackageCategories']);
        Route::post('bookings/bulk-import-csv', [BookingController::class, 'bulkImportCsv']);
        Route::post('bookings/check-in', [BookingController::class, 'checkIn']);
        Route::patch('bookings/{booking}/complete', [BookingController::class, 'complete']);
        Route::patch('bookings/{booking}/status', [BookingController::class, 'updateStatus']);
        Route::patch('bookings/{booking}/location', [BookingController::class, 'updateLocation']);
        Route::patch('bookings/{booking}/payment-status', [BookingController::class, 'updatePaymentStatus']);
        // internal notes are a permanent, append-only log: read the whole thing, or add one entry
        Route::get('bookings/{id}/internal-notes', [BookingController::class, 'internalNotes']);
        Route::post('bookings/{id}/internal-notes', [BookingController::class, 'storeInternalNote']);
        // a note can be corrected; the version it replaces is kept
        Route::match(['put', 'patch'], 'bookings/{id}/internal-notes/{note}', [BookingController::class, 'updateInternalNote'])->whereNumber('note');
        // kept only so a tab left open across the change gets a sentence instead of a 405
        Route::patch('bookings/{id}/internal-notes', [BookingController::class, 'updateInternalNotes']);
        Route::post('bookings/bulk-delete', [BookingController::class, 'bulkDelete']);
        Route::post('bookings/{id}/restore', [BookingController::class, 'restore']);
        Route::post('bookings/{booking}/reprice', [BookingController::class, 'repriceQuote'])->whereNumber('booking');
        Route::match(['put', 'patch'], 'bookings/{booking}', [BookingController::class, 'update'])->whereNumber('booking');
        Route::patch('bookings/{booking}/cancel', [BookingController::class, 'cancel'])->whereNumber('booking');

        Route::get('bookings/change-reason-options', [BookingController::class, 'changeReasonOptions']);
        Route::get('bookings/{id}/change-logs', [BookingController::class, 'changeLogs'])->whereNumber('id');

        // Rescheduling a booking's slot is a staff action; reads and store() stay public for checkout.
        Route::put('package-time-slots/{package_time_slot}', [PackageTimeSlotController::class, 'update'])->whereNumber('package_time_slot');
        Route::patch('package-time-slots/{package_time_slot}', [PackageTimeSlotController::class, 'update'])->whereNumber('package_time_slot');
        Route::delete('package-time-slots/{package_time_slot}', [PackageTimeSlotController::class, 'destroy'])->whereNumber('package_time_slot');

        Route::post('gift-cards', [GiftCardController::class, 'store']);
        Route::match(['put', 'patch'], 'gift-cards/{gift_card}', [GiftCardController::class, 'update'])->whereNumber('gift_card');
        Route::delete('gift-cards/{gift_card}', [GiftCardController::class, 'destroy'])->whereNumber('gift_card');
        Route::post('gift-cards/{giftCard}/redeem', [GiftCardController::class, 'redeem'])->whereNumber('giftCard');
        Route::patch('gift-cards/{giftCard}/deactivate', [GiftCardController::class, 'deactivate'])->whereNumber('giftCard');
        Route::patch('gift-cards/{giftCard}/reactivate', [GiftCardController::class, 'reactivate'])->whereNumber('giftCard');
    });

    Route::get('promos/valid', [PromoController::class, 'getValid'])->middleware('staff');
    Route::post('promos/generate-bulk', [PromoController::class, 'generateBulk'])->middleware('staff');
    Route::get('promos/batches', [PromoController::class, 'listBatches'])->middleware('staff');
    Route::get('promos/batches/{batchId}', [PromoController::class, 'showBatch'])->middleware('staff');
    Route::get('promos/batches/{batchId}/export-csv', [PromoController::class, 'exportBatchCsv'])->middleware('staff');
    Route::patch('promos/batches/{batchId}/deactivate', [PromoController::class, 'deactivateBatch'])->middleware('staff');
    Route::delete('promos/batches/{batchId}', [PromoController::class, 'destroyBatch'])->middleware('staff');
    Route::apiResource('promos', PromoController::class)->middleware('staff');
    Route::post('promos/{promo}/apply', [PromoController::class, 'apply'])->middleware('staff');
    Route::patch('promos/{promo}/toggle-status', [PromoController::class, 'toggleStatus'])->middleware('staff');

    // Immutable booking change history (read-only; activity_logs is append-only).
    Route::get('bookings/export', [BookingController::class, 'exportIndex'])->middleware('staff');

    Route::get('bookings/details-report', [BookingController::class, 'bookingDetailsReport'])->middleware('staff');

    Route::get('bookings/summaries/export', [BookingController::class, 'summariesExport'])->middleware('staff');
    Route::get('bookings/summaries/day/{date}', [BookingController::class, 'summariesDay'])->middleware('staff');
    Route::get('bookings/summaries/week/{week?}', [BookingController::class, 'summariesWeek'])->middleware('staff');

    Route::get('bookings/trashed', [BookingController::class, 'trashed'])->middleware('staff');
    Route::get('bookings/location-date', [BookingController::class, 'getByLocationAndDate'])->middleware('staff');
    Route::get('bookings/search', [BookingController::class, 'search'])->middleware('staff');

    // Customers legitimately read their own bookings, so index/show stay on auth:sanctum.
    // Changing or cancelling a booking is a VENUE action - a guest who wants either contacts the
    // venue and a manager makes the change - so those verbs are staff-only. This also keeps the
    // required-reason prompt off the customer side entirely.
    Route::apiResource('bookings', BookingController::class)->only(['index', 'show']);
    Route::post('bookings/{booking}/location-change-requests', [LocationChangeRequestController::class, 'store'])->middleware('staff');
    Route::get('location-change-requests', [LocationChangeRequestController::class, 'index'])->middleware('staff');
    Route::patch('location-change-requests/{locationChangeRequest}/approve', [LocationChangeRequestController::class, 'approve'])->middleware('staff');
    Route::patch('location-change-requests/{locationChangeRequest}/reject', [LocationChangeRequestController::class, 'reject'])->middleware('staff');
    // these PDFs print bookings.internal_notes, which is desk commentary the guest must never read.
    // auth:sanctum alone lets a CUSTOMER token through, and the id is unvalidated.
    Route::get('bookings/{booking}/summary', [BookingController::class, 'summary'])->middleware('staff');
    Route::get('bookings/{booking}/summary/view', [BookingController::class, 'summaryView'])->middleware('staff');

    Route::get('bookings/{booking}/invitations', [BookingInvitationController::class, 'index']);
    Route::post('bookings/{booking}/invitations', [BookingInvitationController::class, 'store']);
    Route::post('bookings/{booking}/invitations/{invitation}/resend', [BookingInvitationController::class, 'resend']);
    Route::delete('bookings/{booking}/invitations/{invitation}', [BookingInvitationController::class, 'destroy']);
    Route::get('bookings/{booking}/invitation-preview', [BookingInvitationController::class, 'preview']);

    Route::get('payments/invoices/report', [PaymentController::class, 'invoicesReport'])->middleware('staff');
    Route::get('payments/invoices/export', [PaymentController::class, 'invoicesExport'])->middleware('staff');
    Route::get('payments/package-invoices/export', [PaymentController::class, 'packageInvoicesExport'])->middleware('staff');
    Route::get('payments/invoices/day/{date}', [PaymentController::class, 'invoicesDay'])->middleware('staff');
    Route::get('payments/invoices/week/{week?}', [PaymentController::class, 'invoicesWeek'])->middleware('staff');
    Route::post('payments/invoices/bulk', [PaymentController::class, 'invoicesBulk'])->middleware('staff');

    Route::get('payments/trashed', [PaymentController::class, 'trashed'])->middleware('staff');
    Route::apiResource('payments', PaymentController::class)->except(['update'])->middleware('staff');
    Route::patch('payments/{payment}/refund', [PaymentController::class, 'refund'])->middleware('staff');
    Route::patch('payments/{payment}/manual-refund', [PaymentController::class, 'manualRefund'])->middleware('staff');
    Route::patch('payments/{payment}/void', [PaymentController::class, 'voidTransaction'])->middleware('staff');
    Route::patch('payments/{payment}/restore', [PaymentController::class, 'restore'])->middleware('staff:company_admin|admin|location_manager');
    Route::delete('payments/{payment}/force-delete', [PaymentController::class, 'forceDelete'])->middleware('staff:company_admin|admin|location_manager');
    // the booking branch of this invoice prints internal_notes too
    Route::get('payments/{payment}/invoice', [PaymentController::class, 'invoice'])->middleware('staff');
    Route::get('payments/{payment}/invoice/view', [PaymentController::class, 'invoiceView'])->middleware('staff');


    Route::apiResource('activity-logs', ActivityLogController::class)->only(['index', 'store', 'show'])->middleware('staff');

    Route::middleware('staff')->group(function () {
        Route::get('notifications/live', [StreamController::class, 'liveNotifications']);
        Route::get('notifications/feed', [NotificationController::class, 'feed']);
        Route::patch('notifications/mark-all-as-read', [NotificationController::class, 'markAllAsRead']);
        Route::delete('notifications/clear-all', [NotificationController::class, 'clearAll']);
        Route::patch('notifications/{notification}/mark-as-read', [NotificationController::class, 'markAsRead']);
        Route::apiResource('notifications', NotificationController::class);
    });

    Route::apiResource('customer-notifications', CustomerNotificationController::class);
    Route::patch('customer-notifications/{customerNotification}/mark-as-read', [CustomerNotificationController::class, 'markAsRead']);
    Route::patch('customer-notifications/mark-all-as-read/{customerId}', [CustomerNotificationController::class, 'markAllAsRead']);
    Route::get('customer-notifications/unread-count/{customerId}', [CustomerNotificationController::class, 'getUnreadCount']);

    Route::prefix('authorize-net')->group(function () {
        Route::get('account', [AuthorizeNetAccountController::class, 'show'])->middleware('staff');
        Route::post('account', [AuthorizeNetAccountController::class, 'store'])->middleware('staff:company_admin|admin|location_manager');
        Route::put('account', [AuthorizeNetAccountController::class, 'update'])->middleware('staff:company_admin|admin|location_manager');
        Route::delete('account/{locationId?}', [AuthorizeNetAccountController::class, 'destroy'])->middleware('staff:company_admin|admin|location_manager');
    });

    Route::prefix('email-templates')->middleware('staff')->group(function () {
        Route::get('/', [EmailTemplateController::class, 'index']);
        Route::post('/', [EmailTemplateController::class, 'store']);
        Route::get('/variables', [EmailTemplateController::class, 'getAvailableVariables']);
        Route::post('/preview', [EmailTemplateController::class, 'previewCustom']);
        Route::get('/{emailTemplate}', [EmailTemplateController::class, 'show']);
        Route::put('/{emailTemplate}', [EmailTemplateController::class, 'update']);
        Route::delete('/{emailTemplate}', [EmailTemplateController::class, 'destroy']);
        Route::post('/{emailTemplate}/duplicate', [EmailTemplateController::class, 'duplicate']);
        Route::get('/{emailTemplate}/preview', [EmailTemplateController::class, 'preview']);
        Route::patch('/{emailTemplate}/status', [EmailTemplateController::class, 'updateStatus']);
    });

    Route::prefix('email-campaigns')->middleware('staff')->group(function () {
        Route::get('/', [EmailCampaignController::class, 'index']);
        Route::post('/', [EmailCampaignController::class, 'store']);
        Route::get('/statistics', [EmailCampaignController::class, 'statistics']);
        Route::post('/preview-recipients', [EmailCampaignController::class, 'previewRecipients']);
        Route::post('/send-test', [EmailCampaignController::class, 'sendTest'])->middleware('throttle:email-send-test');
        Route::post('/upload-image', [EmailCampaignController::class, 'uploadImage']);
        Route::get('/{emailCampaign}', [EmailCampaignController::class, 'show']);
        Route::delete('/{emailCampaign}', [EmailCampaignController::class, 'destroy']);
        Route::post('/{emailCampaign}/cancel', [EmailCampaignController::class, 'cancel']);
        Route::post('/{emailCampaign}/resend', [EmailCampaignController::class, 'resend']);
    });

    Route::prefix('checkout-concerns')->middleware('staff')->group(function () {
        Route::get('/', [CheckoutConcernController::class, 'index']);
        Route::get('/statistics', [CheckoutConcernController::class, 'statistics']);
        Route::get('/{checkoutConcern}', [CheckoutConcernController::class, 'show']);
        Route::put('/{checkoutConcern}', [CheckoutConcernController::class, 'update']);
    });

    Route::prefix('contacts')->middleware('staff')->group(function () {
        Route::get('/', [ContactController::class, 'index']);
        Route::post('/', [ContactController::class, 'store']);
        Route::get('/tags', [ContactController::class, 'getTags']);
        Route::get('/statistics', [ContactController::class, 'statistics']);
        Route::post('/bulk-import', [ContactController::class, 'bulkImport']);
        Route::post('/bulk-delete', [ContactController::class, 'bulkDelete']);
        Route::post('/bulk-update', [ContactController::class, 'bulkUpdate']);
        Route::post('/export-for-campaign', [ContactController::class, 'exportForCampaign']);
        Route::get('/{contact}', [ContactController::class, 'show']);
        Route::put('/{contact}', [ContactController::class, 'update']);
        Route::delete('/{contact}', [ContactController::class, 'destroy']);
        Route::post('/{contact}/add-tag', [ContactController::class, 'addTag']);
        Route::post('/{contact}/remove-tag', [ContactController::class, 'removeTag']);
    });

    Route::prefix('email-notifications')->middleware('staff')->group(function () {
        Route::get('/', [EmailNotificationController::class, 'index']);
        Route::post('/', [EmailNotificationController::class, 'store']);
        Route::get('/variables', [EmailNotificationController::class, 'getVariables']);
        Route::get('/entities', [EmailNotificationController::class, 'getEntities']);
        Route::get('/trigger-types', [EmailNotificationController::class, 'getTriggerTypes']);
        Route::get('/entity-types', [EmailNotificationController::class, 'getEntityTypes']);
        Route::get('/recipient-types', [EmailNotificationController::class, 'getRecipientTypes']);
        Route::get('/defaults', [EmailNotificationController::class, 'getDefaults']);
        Route::get('/default-keys', [EmailNotificationController::class, 'getDefaultKeys']);
        Route::post('/seed-defaults', [EmailNotificationController::class, 'seedDefaults']);
        Route::get('/{emailNotification}', [EmailNotificationController::class, 'show']);
        Route::put('/{emailNotification}', [EmailNotificationController::class, 'update']);
        Route::delete('/{emailNotification}', [EmailNotificationController::class, 'destroy']);
        Route::patch('/{emailNotification}/toggle-status', [EmailNotificationController::class, 'toggleStatus']);
        Route::post('/{emailNotification}/duplicate', [EmailNotificationController::class, 'duplicate']);
        Route::post('/{emailNotification}/send-test', [EmailNotificationController::class, 'sendTest']);
        Route::post('/{emailNotification}/preview', [EmailNotificationController::class, 'preview']);
        Route::post('/{emailNotification}/reset-default', [EmailNotificationController::class, 'resetDefault']);
        Route::get('/{emailNotification}/logs', [EmailNotificationController::class, 'getLogs']);
        Route::post('/{emailNotification}/logs/{logId}/resend', [EmailNotificationController::class, 'resendLog']);
    });

    Route::prefix('visit-follow-ups')->middleware('staff')->group(function () {
        Route::get('visit', [\App\Http\Controllers\Api\VisitFollowUpController::class, 'visit']);
        Route::get('ratings', [\App\Http\Controllers\Api\VisitFollowUpController::class, 'ratings']);
        Route::post('send-thanks', [\App\Http\Controllers\Api\VisitFollowUpController::class, 'sendThanks']);
        Route::post('{visitFollowUp}/send-now', [\App\Http\Controllers\Api\VisitFollowUpController::class, 'sendNow'])->whereNumber('visitFollowUp');
        Route::post('{visitFollowUp}/cancel', [\App\Http\Controllers\Api\VisitFollowUpController::class, 'cancel'])->whereNumber('visitFollowUp');
    });

    Route::prefix('sms-notifications')->middleware('staff')->group(function () {
        Route::get('/', [SmsNotificationController::class, 'index']);
        Route::post('/', [SmsNotificationController::class, 'store']);
        Route::get('/options', [SmsNotificationController::class, 'options']);
        Route::post('/seed-defaults', [SmsNotificationController::class, 'seedDefaults']);
        Route::post('/preview', [SmsNotificationController::class, 'preview']);
        Route::post('/{smsNotification}/location-versions', [SmsNotificationController::class, 'createLocationVersion']);
        Route::get('/{smsNotification}', [SmsNotificationController::class, 'show']);
        Route::put('/{smsNotification}', [SmsNotificationController::class, 'update']);
        Route::delete('/{smsNotification}', [SmsNotificationController::class, 'destroy']);
        Route::patch('/{smsNotification}/toggle-status', [SmsNotificationController::class, 'toggleStatus']);
        Route::post('/{smsNotification}/send-test', [SmsNotificationController::class, 'sendTest']);
        Route::post('/{smsNotification}/reset-default', [SmsNotificationController::class, 'resetDefault']);
        Route::get('/{smsNotification}/logs', [SmsNotificationController::class, 'logs']);
    });

    Route::middleware('staff')->group(function () {
        Route::apiResource('events', EventController::class)->except(['index', 'show']);
        Route::patch('events/{event}/toggle-status', [EventController::class, 'toggleStatus']);
    });

    Route::get('event-purchases/verify/{reference}', [EventPurchaseController::class, 'verifyByReference'])
        ->middleware(['staff', 'throttle:event-verify']);
    Route::get('event-purchases/trashed', [EventPurchaseController::class, 'trashed'])->middleware('staff');
    Route::post('event-purchases/bulk-restore', [EventPurchaseController::class, 'bulkRestore'])->middleware('staff');
    Route::apiResource('event-purchases', EventPurchaseController::class)->except(['store', 'update'])->middleware('staff');
    Route::match(['put', 'patch'], 'event-purchases/{eventPurchase}', [EventPurchaseController::class, 'update'])->middleware('staff');
    Route::patch('event-purchases/{eventPurchase}/cancel', [EventPurchaseController::class, 'cancel'])->middleware('staff');
    Route::post('event-purchases/{eventPurchase}/special-quote', [EventPurchaseController::class, 'specialQuote'])->middleware('staff');
    Route::patch('event-purchases/{eventPurchase}/status', [EventPurchaseController::class, 'updateStatus'])->middleware('staff');
    Route::post('event-purchases/{id}/restore', [EventPurchaseController::class, 'restore'])->middleware('staff');

    Route::prefix('google-calendar')->middleware('staff')->group(function () {
        Route::get('/connections', [GoogleCalendarController::class, 'connections']);
        Route::get('/status', [GoogleCalendarController::class, 'status']);
        Route::get('/auth-url', [GoogleCalendarController::class, 'getAuthUrl']);
        Route::post('/disconnect', [GoogleCalendarController::class, 'disconnect']);
        Route::get('/calendars', [GoogleCalendarController::class, 'getCalendars']);
        Route::put('/calendar', [GoogleCalendarController::class, 'updateCalendar']);
        Route::post('/sync', [GoogleCalendarController::class, 'syncBookings']);
        Route::post('/resync', [GoogleCalendarController::class, 'resyncBookings']); // Full resync - deletes all and recreates
        Route::post('/sync/{bookingId}', [GoogleCalendarController::class, 'syncSingleBooking']);
        Route::delete('/bookings/{bookingId}/event', [GoogleCalendarController::class, 'removeBookingEvent']);
    });


    Route::get('customer-bookings/waivers', [\App\Http\Controllers\Api\CustomerBookingWaiverController::class, 'index']);
    Route::get('memberships/me',        [MembershipController::class, 'myMembership']);
    Route::get('memberships/mine/all',  [MembershipController::class, 'myMemberships']);
    Route::post('memberships/purchase', [MembershipController::class, 'purchase']);
    Route::get('memberships/gateway-key', [MembershipController::class, 'gatewayKey']);

    Route::post('memberships/benefits/quote', [MembershipController::class, 'quote']);

    Route::get('membership-plans/export', [MembershipPlanController::class, 'export'])->middleware('staff');
    Route::apiResource('membership-plans', MembershipPlanController::class)->only(['index', 'show'])->middleware('staff');
    Route::apiResource('membership-plans', MembershipPlanController::class)->only(['store', 'update', 'destroy'])->middleware('staff:company_admin|admin|location_manager');
    Route::patch('membership-plans/{membershipPlan}/toggle-status', [MembershipPlanController::class, 'toggleStatus'])->middleware('staff:company_admin|admin|location_manager');

    Route::get('membership-plans/{membershipPlan}/benefits',                 [MembershipPlanBenefitController::class, 'index'])->middleware('staff');
    Route::post('membership-plans/{membershipPlan}/benefits',                [MembershipPlanBenefitController::class, 'store'])->middleware('staff:company_admin|admin|location_manager');
    Route::put('membership-plans/{membershipPlan}/benefits/{benefit}',       [MembershipPlanBenefitController::class, 'update'])->middleware('staff:company_admin|admin|location_manager');
    Route::delete('membership-plans/{membershipPlan}/benefits/{benefit}',    [MembershipPlanBenefitController::class, 'destroy'])->middleware('staff:company_admin|admin|location_manager');

    Route::get('membership-reports/summary', [MembershipReportController::class, 'summary'])->middleware('staff');

    Route::post('memberships/scan', [MembershipCheckInController::class, 'scan'])->middleware('staff');

    Route::get('memberships/export',           [MembershipController::class, 'export'])->middleware('staff');
    Route::get('memberships',                  [MembershipController::class, 'index'])->middleware('staff');
    Route::post('memberships',                 [MembershipController::class, 'store'])->middleware('staff');
    Route::get('memberships/{membership}',     [MembershipController::class, 'show'])->middleware('staff');

    Route::patch('memberships/{membership}/status',         [MembershipController::class, 'updateStatus'])->middleware('staff');
    Route::patch('memberships/{membership}/freeze',         [MembershipController::class, 'freeze']);
    Route::patch('memberships/{membership}/unfreeze',       [MembershipController::class, 'unfreeze'])->middleware('staff');
    Route::patch('memberships/{membership}/cancel',         [MembershipController::class, 'cancel']);
    Route::patch('memberships/{membership}/extend',         [MembershipController::class, 'extend'])->middleware('staff');
    Route::delete('memberships/{membership}',               [MembershipController::class, 'destroy'])->middleware('staff:company_admin|admin|location_manager');
    Route::patch('memberships/{membership}/change-plan',    [MembershipController::class, 'changePlan'])->middleware('staff');
    Route::post('memberships/{membership}/upgrade-plan',    [MembershipController::class, 'upgradePlan']);
    Route::patch('memberships/{membership}/payment-method', [MembershipController::class, 'updatePaymentMethod']);
    Route::post('memberships/{membership}/retry-payment',   [MembershipController::class, 'retryPayment']);
    Route::get('memberships/{membership}/payments',         [MembershipController::class, 'payments']);
    Route::post('memberships/{membership}/payments/{membershipPayment}/refund', [MembershipController::class, 'refundMembershipPayment'])->middleware('staff:company_admin|admin|location_manager');
    Route::post('memberships/{membership}/payments/{membershipPayment}/void',   [MembershipController::class, 'voidMembershipPayment'])->middleware('staff:company_admin|admin|location_manager');
    Route::post('memberships/{membership}/photo',           [MembershipController::class, 'uploadPhoto'])->middleware('staff');
    Route::post('memberships/{membership}/notes',           [MembershipController::class, 'addNote'])->middleware('staff');
    Route::get('memberships/{membership}/eligibility',      [MembershipController::class, 'eligibility'])->middleware('staff');
    Route::post('memberships/{membership}/check-in',        [MembershipCheckInController::class, 'checkIn'])->middleware('staff');
    Route::post('memberships/{membership}/redeem-pass',     [MembershipCheckInController::class, 'redeemPassCheckIn'])->middleware('staff');

    // --- Waivers (staff/admin) ---
    // Waiver templates (builder)
    Route::get('waiver-templates/content-tokens',        [WaiverTemplateController::class, 'contentTokens'])->middleware('staff');
    Route::get('waiver-templates/available-activities',  [WaiverTemplateController::class, 'availableActivities'])->middleware('staff');
    Route::get('waiver-templates/{waiverTemplate}/versions', [WaiverTemplateController::class, 'versions'])->middleware('staff');
    Route::get('waiver-templates/{waiverTemplate}/kiosk-preview', [WaiverTemplateController::class, 'kioskPreview'])->middleware('staff');
    Route::patch('waiver-templates/{waiverTemplate}/status',  [WaiverTemplateController::class, 'updateStatus'])->middleware('staff');
    Route::post('waiver-templates/{id}/restore',         [WaiverTemplateController::class, 'restore'])->middleware('staff');
    Route::delete('waiver-templates/{id}/force-delete',  [WaiverTemplateController::class, 'forceDestroy'])->middleware('staff');
    Route::apiResource('waiver-templates', WaiverTemplateController::class)->middleware('staff');

    // Waiver settings (admin)
    Route::get('waiver-settings',  [WaiverSettingController::class, 'show'])->middleware('staff');
    Route::put('waiver-settings',  [WaiverSettingController::class, 'update'])->middleware('staff');

    // Bulk waiver invites (staff-initiated)
    Route::post('waiver-bulk-invites/{waiverBulkInvite}/resend', [WaiverBulkInviteController::class, 'resend'])->middleware('staff');
    Route::apiResource('waiver-bulk-invites', WaiverBulkInviteController::class)->only(['index', 'show', 'store'])->middleware('staff');

    // Waiver records — specific routes BEFORE the resource so they aren't shadowed
    Route::get('waivers/deletion-log',      [WaiverController::class, 'deletionLog'])->middleware('staff');
    Route::get('waivers/export',            [WaiverController::class, 'export'])->middleware('staff');
    Route::get('waivers/for',               [WaiverController::class, 'entityWaivers'])->middleware('staff');
    Route::get('waivers/reports/{type}',    [WaiverReportController::class, 'report'])->middleware('staff');

    Route::middleware('staff:company_admin|admin|location_manager')->group(function () {
        Route::get('waiver-templates/{templateId}/ads',              [WaiverAdController::class, 'index'])->whereNumber('templateId');
        Route::post('waiver-templates/{templateId}/ads',             [WaiverAdController::class, 'store'])->whereNumber('templateId');
        Route::put('waiver-templates/{templateId}/ads/reorder',      [WaiverAdController::class, 'reorder'])->whereNumber('templateId');
        Route::patch('waiver-templates/{templateId}/ad-settings',    [WaiverAdController::class, 'updateSettings'])->whereNumber('templateId');
        Route::post('waiver-ads/{waiverAd}',                         [WaiverAdController::class, 'update'])->whereNumber('waiverAd');
        Route::delete('waiver-ads/{waiverAd}',                       [WaiverAdController::class, 'destroy'])->whereNumber('waiverAd');
    });

    Route::prefix('registration-events')->middleware('staff:company_admin|admin|location_manager')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\RegistrationEventController::class, 'index']);
        Route::get('/event-options', [\App\Http\Controllers\Api\RegistrationEventController::class, 'eventOptions']);
        Route::post('/', [\App\Http\Controllers\Api\RegistrationEventController::class, 'store'])->middleware(\Illuminate\Http\Middleware\ValidatePostSize::class);
        Route::get('/{registrationEvent}', [\App\Http\Controllers\Api\RegistrationEventController::class, 'show'])->whereNumber('registrationEvent');
        Route::post('/{registrationEvent}', [\App\Http\Controllers\Api\RegistrationEventController::class, 'update'])->whereNumber('registrationEvent')->middleware(\Illuminate\Http\Middleware\ValidatePostSize::class);
        Route::delete('/{registrationEvent}', [\App\Http\Controllers\Api\RegistrationEventController::class, 'destroy'])->whereNumber('registrationEvent');
        Route::get('/{registrationEvent}/registrations', [\App\Http\Controllers\Api\RegistrationEventController::class, 'registrations'])->whereNumber('registrationEvent');
        Route::get('/{registrationEvent}/registrations/export', [\App\Http\Controllers\Api\RegistrationEventController::class, 'export'])->whereNumber('registrationEvent');
        Route::get('/{registrationEvent}/contacts/{registrationContact}/history', [\App\Http\Controllers\Api\RegistrationEventController::class, 'contactHistory'])->whereNumber(['registrationEvent', 'registrationContact']);
        Route::post('/{registrationEvent}/entries/{registrationEntry}/hide', [\App\Http\Controllers\Api\RegistrationEventController::class, 'hideEntry'])->whereNumber(['registrationEvent', 'registrationEntry']);
        Route::post('/{registrationEvent}/entries/{registrationEntry}/restore', [\App\Http\Controllers\Api\RegistrationEventController::class, 'restoreEntry'])->whereNumber(['registrationEvent', 'registrationEntry']);
    });

    Route::prefix('registration-event-groups')->middleware('staff:company_admin|admin|location_manager')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\RegistrationEventGroupController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\RegistrationEventGroupController::class, 'store'])->middleware(\Illuminate\Http\Middleware\ValidatePostSize::class);
        Route::get('/{registrationEventGroup}', [\App\Http\Controllers\Api\RegistrationEventGroupController::class, 'show'])->whereNumber('registrationEventGroup');
        Route::post('/{registrationEventGroup}', [\App\Http\Controllers\Api\RegistrationEventGroupController::class, 'update'])->whereNumber('registrationEventGroup')->middleware(\Illuminate\Http\Middleware\ValidatePostSize::class);
        Route::delete('/{registrationEventGroup}', [\App\Http\Controllers\Api\RegistrationEventGroupController::class, 'destroy'])->whereNumber('registrationEventGroup');
        Route::get('/{registrationEventGroup}/export', [\App\Http\Controllers\Api\RegistrationEventGroupController::class, 'export'])->whereNumber('registrationEventGroup');
    });

    Route::middleware('staff:company_admin|admin|location_manager')->group(function () {
        Route::get('waiver-profiles',                                  [WaiverProfileController::class, 'index']);
        Route::get('waiver-profiles/{waiverProfile}',                  [WaiverProfileController::class, 'show'])->whereNumber('waiverProfile');
        Route::patch('waiver-profiles/{waiverProfile}',                [WaiverProfileController::class, 'update'])->whereNumber('waiverProfile');
        Route::post('waiver-profiles/{waiverProfile}/dependents',      [WaiverProfileController::class, 'storeDependent'])->whereNumber('waiverProfile');
        Route::patch('waiver-profile-dependents/{dependent}',          [WaiverProfileController::class, 'updateDependent'])->whereNumber('dependent');
        Route::delete('waiver-profile-dependents/{dependent}',         [WaiverProfileController::class, 'destroyDependent'])->whereNumber('dependent');
    });
    Route::post('waivers/assign',           [WaiverController::class, 'assign'])->middleware('staff');
    Route::post('waivers/kiosk-session',    [WaiverController::class, 'kioskSession'])->middleware('staff');
    Route::get('dashboard-settings',  [DashboardSettingController::class, 'show'])->middleware('staff');
    Route::put('dashboard-settings',  [DashboardSettingController::class, 'update'])->middleware('staff');
    Route::post('waivers/scan',             [WaiverController::class, 'scan'])->middleware(['staff', 'throttle:waiver-scan']);
    Route::post('waivers/check-in-all',     [WaiverController::class, 'checkInAll'])->middleware('staff');
    Route::post('waivers/{waiver}/check-in',      [WaiverController::class, 'checkIn'])->middleware('staff');
    Route::post('waivers/{waiver}/undo-check-in', [WaiverController::class, 'undoCheckIn'])->middleware('staff');
    Route::get('waivers/{waiver}/print',    [WaiverController::class, 'print'])->middleware('staff');
    Route::get('waivers',                   [WaiverController::class, 'index'])->middleware('staff');
    Route::get('waivers/period-summary',    [WaiverController::class, 'periodSummary'])->middleware('staff');
    Route::get('waivers/{waiver}',          [WaiverController::class, 'show'])->whereNumber('waiver')->middleware('staff');
    Route::delete('waivers/{waiver}',       [WaiverController::class, 'destroy'])->whereNumber('waiver')->middleware('staff');

    // Every photo endpoint requires a real staff User with an approved role. The shared
    // ScopesByAuthUser trait applies no scoping at all for a non-User principal, so this
    // gate is what keeps a customer token out.
    Route::middleware('photo.staff')->group(function () {
        // --- Photo delivery, kiosk, QR and slideshow (staff/admin) ---
        // Staff capture and delivery
        Route::get('photo-sessions/context',        [PhotoSessionController::class, 'context']);
        Route::get('photo-sessions/waiver-search',  [PhotoSessionController::class, 'waiverSearch']);
        Route::get('photo-sessions/people-search',  [PhotoSessionController::class, 'peopleSearch'])->middleware('throttle:photo-people-search');
        Route::get('photo-sessions',                [PhotoSessionController::class, 'index']);
        Route::post('photo-sessions',               [PhotoSessionController::class, 'store']);
        Route::get('photo-sessions/{photoSession}', [PhotoSessionController::class, 'show'])->whereNumber('photoSession');
        Route::post('photo-sessions/{photoSession}/photos',          [PhotoSessionController::class, 'addPhoto'])->whereNumber('photoSession');
        Route::post('photo-sessions/{photoSession}/photos/reorder',  [PhotoSessionController::class, 'reorderPhotos'])->whereNumber('photoSession');
        Route::delete('photo-sessions/{photoSession}/photos/{photo}', [PhotoSessionController::class, 'destroyPhoto'])->whereNumber(['photoSession', 'photo']);
        Route::post('photo-sessions/{photoSession}/deliver',         [PhotoSessionController::class, 'deliver'])->whereNumber('photoSession')->middleware('throttle:photo-send');
        Route::delete('photo-sessions/{photoSession}',               [PhotoSessionController::class, 'destroy'])->whereNumber('photoSession');

        // Daily photo library
        Route::get('photo-library',                          [PhotoLibraryController::class, 'index']);
        Route::post('photo-library/download',                [PhotoLibraryController::class, 'downloadMany']);
        Route::get('photo-library/{photo}',                  [PhotoLibraryController::class, 'show'])->whereNumber('photo');
        Route::get('photo-library/{photo}/download',         [PhotoLibraryController::class, 'download'])->whereNumber('photo');
        Route::post('photo-library/{photo}/send',            [PhotoLibraryController::class, 'send'])->whereNumber('photo')->middleware('throttle:photo-send');
        // Deleting is irreversible, so it stays with managers and admins.
        Route::post('photo-library/delete',                  [PhotoLibraryController::class, 'destroyMany'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::delete('photo-library/{photo}',               [PhotoLibraryController::class, 'destroy'])->whereNumber('photo')->middleware('photo.staff:company_admin|admin|location_manager');

        // Slideshow queue management
        Route::get('slideshow-queues',                          [SlideshowQueueController::class, 'index']);
        Route::get('slideshow-queues/{slideshowQueue}',         [SlideshowQueueController::class, 'show'])->whereNumber('slideshowQueue');
        Route::post('slideshow-queues/{slideshowQueue}/reorder', [SlideshowQueueController::class, 'reorder'])->whereNumber('slideshowQueue');
        Route::post('slideshow-queues/{slideshowQueue}/paused',  [SlideshowQueueController::class, 'setPaused'])->whereNumber('slideshowQueue');
        Route::patch('slideshow-photos/{photo}',                [SlideshowQueueController::class, 'updatePhoto'])->whereNumber('photo');
        // Put any photo on the venue screen, staff captures included, or take it off.
        Route::post('slideshow-photos/{photo}/inclusion',        [SlideshowQueueController::class, 'setInclusion'])->whereNumber('photo');
        Route::post('slideshow-photos/{photo}/approval',         [SlideshowQueueController::class, 'setApproval'])->whereNumber('photo');
        Route::post('slideshow-queues/{slideshowQueue}/approve-pending', [SlideshowQueueController::class, 'approvePending'])->whereNumber('slideshowQueue');

        // Overlays
        Route::get('photo-overlays',                   [PhotoOverlayController::class, 'index'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::get('photo-overlays/event-days',        [PhotoOverlayController::class, 'eventDays'])->middleware(['photo.staff:company_admin|admin|location_manager', 'staff:company_admin|admin|location_manager']);
        Route::post('photo-overlays',                  [PhotoOverlayController::class, 'store'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::post('photo-overlays/{photoOverlay}',   [PhotoOverlayController::class, 'update'])->whereNumber('photoOverlay')->middleware('photo.staff:company_admin|admin|location_manager');
        Route::delete('photo-overlays/{photoOverlay}', [PhotoOverlayController::class, 'destroy'])->whereNumber('photoOverlay')->middleware('photo.staff:company_admin|admin|location_manager');

        // Delivery log
        Route::get('photo-deliveries',                          [PhotoDeliveryController::class, 'index']);
        Route::post('photo-deliveries/{photoDelivery}/retry',   [PhotoDeliveryController::class, 'retry'])->whereNumber('photoDelivery');
        Route::post('photo-deliveries/{photoDelivery}/cancel',  [PhotoDeliveryController::class, 'cancel'])->whereNumber('photoDelivery');
        Route::post('photo-deliveries/status',                  [PhotoDeliveryController::class, 'refreshStatus']);
        Route::post('photo-deliveries/{photoDelivery}/confirm-receipt', [PhotoDeliveryController::class, 'confirmReceipt'])->whereNumber('photoDelivery');

        // Settings, passcodes and message templates
        Route::get('photo-settings',                 [PhotoSettingController::class, 'show'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::put('photo-settings',                 [PhotoSettingController::class, 'update'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::post('photo-settings/passcode',       [PhotoSettingController::class, 'rotatePasscode'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::post('photo-settings/test-message',   [PhotoSettingController::class, 'sendTestMessage'])->middleware(['photo.staff:company_admin|admin|location_manager', 'throttle:photo-test-message']);
        Route::post('photo-settings/test-message/status', [PhotoSettingController::class, 'testMessageStatus'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::post('photo-settings/texting/reset',  [PhotoSettingController::class, 'resetTextingVerification'])->middleware('photo.staff:company_admin|admin');
        Route::get('photo-templates',                [PhotoSettingController::class, 'templates'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::get('photo-message-links',            [\App\Http\Controllers\Api\MessageLinkController::class, 'index'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::post('photo-message-links',           [\App\Http\Controllers\Api\MessageLinkController::class, 'store'])->middleware('photo.staff:company_admin|admin|location_manager');
        Route::put('photo-message-links/{messageLink}',      [\App\Http\Controllers\Api\MessageLinkController::class, 'update'])->whereNumber('messageLink')->middleware('photo.staff:company_admin|admin|location_manager');
        Route::put('photo-message-links/{messageLink}/url',  [\App\Http\Controllers\Api\MessageLinkController::class, 'setUrl'])->whereNumber('messageLink')->middleware('photo.staff:company_admin|admin|location_manager');
        Route::delete('photo-message-links/{messageLink}',   [\App\Http\Controllers\Api\MessageLinkController::class, 'destroy'])->whereNumber('messageLink')->middleware('photo.staff:company_admin|admin|location_manager');
        Route::put('photo-templates/{photoMessageTemplate}',       [PhotoSettingController::class, 'updateTemplate'])->whereNumber('photoMessageTemplate')->middleware('photo.staff:company_admin|admin|location_manager');
        Route::post('photo-templates/{photoMessageTemplate}/reset', [PhotoSettingController::class, 'resetTemplate'])->whereNumber('photoMessageTemplate')->middleware('photo.staff:company_admin|admin|location_manager');

        // Reporting
        Route::get('photo-reports/{type}', [PhotoReportController::class, 'report'])->middleware('photo.staff:company_admin|admin|location_manager');

        Route::get('escape-rooms/day',   [EscapeRoomSessionController::class, 'day']);
        Route::get('escape-rooms/rooms', [EscapeRoomSessionController::class, 'rooms']);
        Route::post('escape-rooms/sessions', [EscapeRoomSessionController::class, 'open']);
        Route::get('escape-rooms/sessions/{escapeRoomSession}', [EscapeRoomSessionController::class, 'show'])->whereNumber('escapeRoomSession');
        Route::post('escape-rooms/sessions/{escapeRoomSession}/photo-session', [EscapeRoomSessionController::class, 'startPhoto'])->whereNumber('escapeRoomSession');
        Route::post('escape-rooms/sessions/{escapeRoomSession}/complete', [EscapeRoomSessionController::class, 'complete'])->whereNumber('escapeRoomSession');
        Route::post('escape-rooms/sessions/{escapeRoomSession}/send-new', [EscapeRoomSessionController::class, 'sendToNew'])->whereNumber('escapeRoomSession');
        Route::post('escape-rooms/sessions/{escapeRoomSession}/waivers/{waiver}/move', [EscapeRoomSessionController::class, 'moveWaiver'])->whereNumber(['escapeRoomSession', 'waiver']);
        Route::post('escape-rooms/sessions/{escapeRoomSession}/waivers/{waiver}/booking', [EscapeRoomSessionController::class, 'linkBooking'])->whereNumber(['escapeRoomSession', 'waiver']);
        Route::post('escape-rooms/sessions/{escapeRoomSession}/waivers/{waiver}/remove', [EscapeRoomSessionController::class, 'removeWaiver'])->whereNumber(['escapeRoomSession', 'waiver']);
        Route::post('escape-rooms/sessions/{escapeRoomSession}/waivers/{waiver}/resend', [EscapeRoomSessionController::class, 'resendToPlayer'])->whereNumber(['escapeRoomSession', 'waiver']);
        Route::post('escape-rooms/sessions/{escapeRoomSession}/result', [EscapeRoomSessionController::class, 'correctResult'])->whereNumber('escapeRoomSession');
        Route::get('escape-rooms/bookings/{booking}', [EscapeRoomSessionController::class, 'bookingGame'])->whereNumber('booking');
    });
});

