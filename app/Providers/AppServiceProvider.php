<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        \Illuminate\Support\Facades\Event::listen(
            \Laravel\Sanctum\Events\TokenAuthenticated::class,
            [\App\Support\StaffLocationSession::class, 'handle']
        );

        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(
            fn ($accessToken, bool $isValid) => $isValid
                && ! ($accessToken->tokenable instanceof \App\Models\User && $accessToken->tokenable->status === 'inactive')
        );

        foreach ([
            \App\Models\Booking::class => 'booking',
            \App\Models\AttractionPurchase::class => 'attraction_purchase',
            \App\Models\EventPurchase::class => 'event_purchase',
            \App\Models\TicketOrder::class => 'ticket_order',
        ] as $removable => $entityType) {
            $removable::deleted(function ($record) use ($entityType) {
                app(\App\Services\AvailabilityBlockGuard::class)->recordRemoved(
                    $entityType,
                    (int) $record->getKey(),
                    method_exists($record, 'isForceDeleting') ? $record->isForceDeleting() : true
                );
            });
        }

        foreach ([
            \App\Models\Package::class => 'package_ids',
            \App\Models\Room::class => 'room_ids',
            \App\Models\Attraction::class => 'attraction_ids',
            \App\Models\Event::class => 'event_ids',
        ] as $blockable => $column) {
            $blockable::updated(function ($item) use ($column) {
                $from = $item->getOriginal('location_id');

                if (! $item->wasChanged('location_id') || $from === null) {
                    return;
                }

                app(\App\Services\AvailabilityBlockGuard::class)->releaseMovedItem($column, (int) $item->getKey(), (int) $from, (string) ($item->name ?? "#{$item->getKey()}"));
            });
        }

        Relation::morphMap([
            'booking' => \App\Models\Booking::class,
            'attraction_purchase' => \App\Models\AttractionPurchase::class,
            'event_purchase' => \App\Models\EventPurchase::class,
            'ticket_order' => \App\Models\TicketOrder::class,
            'gift_card' => \App\Models\GiftCard::class,
        ]);

        \App\Models\Company::created(function (\App\Models\Company $company) {
            try {
                \Database\Seeders\DefaultEmailNotificationSeeder::seedForCompany($company);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error(
                    'Failed to seed default email notifications for new company',
                    ['company_id' => $company->id, 'error' => $e->getMessage()]
                );
            }

            try {
                \Database\Seeders\DefaultSmsNotificationSeeder::seedForCompany($company);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error(
                    'Failed to seed default SMS notifications for new company',
                    ['company_id' => $company->id, 'error' => $e->getMessage()]
                );
            }
        });

        // Push hangs off the notification row so no producer had to change, and never escapes: a failed push must not fail the booking or payment behind it.
        \App\Models\Notification::created(function (\App\Models\Notification $notification) {
            try {
                app(\App\Services\PushNotificationService::class)->sendForNotification($notification);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error(
                    'Failed to send push notifications for a staff notification',
                    ['notification_id' => $notification->id, 'error' => $e->getMessage()]
                );
            }
        });

        $this->registerCacheInvalidation();
        $this->registerPhotoRateLimiters();
        $this->registerCheckoutConcernRateLimiters();
        $this->registerWaiverAdRateLimiters();
        $this->registerGiftCardRateLimiter();
        $this->registerCustomFieldRateLimiter();
        $this->registerStaffPinRateLimiters();
        $this->registerEventRegistrationRateLimiters();
    }

    private function registerEventRegistrationRateLimiters(): void
    {
        $code = fn (Request $request): string => strtolower((string) $request->route('code'));

        $network = function (Request $request): string {
            $ip = (string) $request->ip();

            if (str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return substr($ip, 7);
            }

            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return $ip;
            }

            $packed = inet_pton($ip);

            return $packed === false ? $ip : bin2hex(substr($packed, 0, 8));
        };

        RateLimiter::for('registration-form-view', fn (Request $request) => Limit::perMinute(240)
            ->by('regform:view:' . $code($request) . ':' . $network($request)));

        RateLimiter::for('registration-form-submit', fn (Request $request) => [
            Limit::perMinute(120)->by('regform:submit:' . $code($request) . ':' . $network($request)),
            Limit::perHour(1000)->by('regform:new:' . $network($request))
                ->after(fn ($response) => $response->getStatusCode() === 201),
        ]);
    }

    /**
     * Own counter for the checkout questions endpoint.
     *
     * Same trap as the photo routes above: on the string form of the throttle middleware
     * this endpoint would share one per-IP counter with POST ticket-orders (10/min), so a
     * guest with a multi-line cart could spend their own payment's allowance just by
     * opening the payment step.
     */
    private function registerStaffPinRateLimiters(): void
    {
        $terminalKey = function (Request $request): string {
            $presented = trim((string) $request->header(\App\Http\Middleware\EnsureStaffTerminal::HEADER, ''));

            return $presented !== '' ? substr(hash('sha256', $presented), 0, 32) : 'ip:' . $request->ip();
        };

        RateLimiter::for('staff-pin-unlock', fn (Request $request) => [
            Limit::perMinute(8)->by('pin:unlock:m:' . $terminalKey($request)),
            Limit::perHour(40)->by('pin:unlock:h:' . $terminalKey($request)),
            Limit::perMinute(30)->by('pin:unlock:ip:' . $request->ip()),
        ]);

        RateLimiter::for('staff-pin-context', fn (Request $request) => [
            Limit::perMinute(60)->by('pin:ctx:' . $terminalKey($request)),
        ]);

        RateLimiter::for('staff-pin-elevate', fn (Request $request) => [
            Limit::perMinute(6)->by('pin:elevate:m:' . $terminalKey($request)),
            Limit::perHour(30)->by('pin:elevate:h:' . $terminalKey($request)),
        ]);

        RateLimiter::for('staff-pin-manage', fn (Request $request) => [
            Limit::perMinute(20)->by('pin:manage:' . ($request->user()?->id ?? $request->ip())),
        ]);
    }

    private function registerCustomFieldRateLimiter(): void
    {
        RateLimiter::for('custom-fields', function (Request $request) {
            return Limit::perMinute(240)->by('cf:' . $request->ip());
        });
    }

    /**
     * Named limiters for the public photo routes.
     *
     * The string form of the throttle middleware ("throttle:120,1") keys unauthenticated
     * requests as sha1(domain|ip) — ONE counter shared by every route on the domain. At a
     * venue, the slideshow polls its feed and streams images from the same public IP as the
     * kiosk, so the display quietly spent the kiosk's allowance and the kiosk answered
     * "Too Many Attempts" when a customer pressed Start.
     *
     * Each purpose below gets its own key, and it includes the location, so one device can
     * never starve another and one venue can never affect a different venue.
     */
    private function registerPhotoRateLimiters(): void
    {
        $key = function (string $purpose, Request $request): string {
            $location = $request->route('locationId') ?? 'na';

            return 'photo:' . $purpose . ':' . $location . ':' . $request->ip();
        };

        // Passcode entry. Tight enough to stop guessing, loose enough for real typing.
        RateLimiter::for('photo-unlock', fn (Request $request) => Limit::perMinute(12)->by($key('unlock', $request)));

        // Kiosk session traffic: start, capture, retake, accept, timeout, context.
        RateLimiter::for('photo-kiosk', fn (Request $request) => Limit::perMinute(180)->by($key('kiosk', $request)));

        // The display polls this every 10 seconds.
        RateLimiter::for('photo-slideshow', fn (Request $request) => Limit::perMinute(120)->by($key('slideshow', $request)));

        // Customer photo pages and QR scans, keyed per IP only.
        RateLimiter::for('photo-customer', fn (Request $request) => Limit::perMinute(120)->by($key('customer', $request)));

        // Image streaming: a rotating slideshow plus several phones downloading at once.
        RateLimiter::for('photo-media', fn (Request $request) => Limit::perMinute(1200)->by($key('media', $request)));

        RateLimiter::for('visit-feedback', fn (Request $request) => Limit::perMinute(30)->by('visit-feedback:' . $request->ip()));
        RateLimiter::for('email-unsubscribe', fn (Request $request) => Limit::perMinute(600)->by('email-unsubscribe:' . $request->ip()));

        RateLimiter::for('escape-room-kiosk', fn (Request $request) => Limit::perMinute(240)->by($key('escape-kiosk', $request)));
        RateLimiter::for('escape-room-submit', fn (Request $request) => Limit::perMinute(60)->by($key('escape-submit', $request)));

        // Staff testing a channel. Each real send costs money, so keep the pace sensible.
        RateLimiter::for('photo-test-message', fn (Request $request) => Limit::perMinute(6)
            ->by('photo:test:' . ($this->photoRequestUserId($request) ?? $request->ip())));

        RateLimiter::for('photo-people-search', fn (Request $request) => Limit::perMinute(60)
            ->by('photo:search:' . ($this->photoRequestUserId($request) ?? $request->ip())));

        RateLimiter::for('photo-send', fn (Request $request) => Limit::perMinute(20)
            ->by('photo:send:' . ($this->photoRequestUserId($request) ?? $request->ip())));
    }

    private function registerGiftCardRateLimiter(): void
    {
        RateLimiter::for('gift-card-purchase', fn (Request $request) => [
            Limit::perMinute(5)->by('gc-buy:ip:' . $request->ip()),
            Limit::perHour(20)->by('gc-buy:hr:' . $request->ip()),
        ]);
    }

    private function registerWaiverAdRateLimiters(): void
    {
        RateLimiter::for('party-organizer', fn (Request $request) => [
            Limit::perMinute(30)->by('party:cust:' . ($request->user('sanctum')?->id ?? $request->ip())),
            Limit::perMinute(60)->by('party:ip:' . $request->ip()),
        ]);

        RateLimiter::for('party-organizer-add', fn (Request $request) => [
            Limit::perMinute(10)->by('party-add:cust:' . ($request->user('sanctum')?->id ?? $request->ip())),
            Limit::perMinute(20)->by('party-add:ip:' . $request->ip()),
        ]);

        RateLimiter::for('party-organizer-send', fn (Request $request) => [
            Limit::perMinute(10)->by('party-send:cust:' . ($request->user('sanctum')?->id ?? $request->ip())),
            Limit::perMinute(20)->by('party-send:ip:' . $request->ip()),
        ]);

        RateLimiter::for('gift-card-claim', fn (Request $request) => [
            Limit::perMinute(6)->by('gc-claim:ip:' . $request->ip()),
            Limit::perHour(20)->by('gc-claim:hr:' . $request->ip()),
            Limit::perHour(15)->by('gc-claim:cust:' . ($request->user()?->id ?? $request->ip())),
        ]);

        RateLimiter::for('sign-in', fn (Request $request) => [
            Limit::perMinute(10)->by('sign-in:' . (is_string($email = $request->input('email')) ? strtolower(trim($email)) : '') . '|' . $request->ip()),
            Limit::perMinute(60)->by('sign-in-ip:' . $request->ip()),
        ]);

        RateLimiter::for('sign-up', fn (Request $request) => Limit::perMinute(10)->by('sign-up:' . $request->ip()));

        $caller = function (Request $request): string {
            $who = $request->user('sanctum');

            return $who ? class_basename($who) . ':' . $who->getKey() : 'ip:' . $request->ip();
        };
        RateLimiter::for('order-quote', fn (Request $request) => Limit::perMinute(30)->by('order-quote:' . $caller($request)));
        RateLimiter::for('order-create', fn (Request $request) => Limit::perMinute(10)->by('order-create:' . $caller($request)));
        RateLimiter::for('email-send-test', fn (Request $request) => Limit::perMinute(10)->by('email-send-test:' . $caller($request)));
        RateLimiter::for('event-verify', fn (Request $request) => Limit::perMinute(60)->by('event-verify:' . $caller($request)));
        RateLimiter::for('waiver-scan', fn (Request $request) => Limit::perMinute(60)->by('waiver-scan:' . $caller($request)));

        RateLimiter::for('payment-charge', function (Request $request) {
            $who = $request->user('sanctum')?->getKey();
            $key = $who ? 'u:' . $who : 'ip:' . $request->ip();

            return [Limit::perMinute(60)->by('pay-charge:' . $key)];
        });

        RateLimiter::for('client-errors', fn (Request $request) => Limit::perMinute(30)->by(
            ($request->user()?->getKey() ?: 'guest') . '|' . $request->ip()
        ));

        RateLimiter::for('discount-code-validate', function (Request $request) {
            $who = $request->user('sanctum')?->getKey();
            $key = $who ? 'u:' . $who : 'ip:' . $request->ip();

            return [
                Limit::perMinute(10)->by('code-validate:m:' . $key),
                Limit::perHour(120)->by('code-validate:h:' . $key),
                Limit::perDay(400)->by('code-validate:d:' . $key),
            ];
        });

        RateLimiter::for('waiver-returning-lookup', fn (Request $request) => [
            Limit::perMinute(10)->by('waiver-lookup:ip:' . $request->ip()),
            Limit::perHour(120)->by('waiver-lookup:hour:' . $request->ip()),
        ]);

        RateLimiter::for('waiver-ad-learn-more', fn (Request $request) => [
            Limit::perMinute(6)->by('waiver-ad:ip:' . $request->ip()),
            Limit::perHour(30)->by('waiver-ad:waiver:' . (is_scalar($id = $request->input('waiver_id')) && $id !== '' ? $id : $request->ip())),
        ]);
    }

    private function registerCheckoutConcernRateLimiters(): void
    {
        RateLimiter::for('checkout-concern', fn (Request $request) => [
            Limit::perMinute(6)->by('concern:ip:' . $request->ip()),
            Limit::perHour(120)->by('concern:venue:' . ($request->input('location_id') ?? 'na')),
        ]);

        $beaconLocation = static function (Request $request) {
            $location = $request->input('location_id');

            if ($location === null) {
                $decoded = json_decode((string) $request->getContent(), true);
                $location = is_array($decoded) ? ($decoded['location_id'] ?? null) : null;
            }

            return $location === null ? 'na' : (string) $location;
        };

        RateLimiter::for('checkout-abandon', fn (Request $request) => [
            Limit::perMinute(10)->by('abandon:ip:' . $request->ip()),
            Limit::perHour(300)->by('abandon:venue:' . $beaconLocation($request)),
        ]);

        RateLimiter::for('analytics-identify', fn (Request $request) => [
            Limit::perMinute(10)->by('identify:v:' . ($request->input('visitor_id') ?: $request->ip())),
            Limit::perHour(600)->by('identify:ip:' . $request->ip()),
        ]);
    }

    private function photoRequestUserId(Request $request): ?int
    {
        $user = $request->user();

        return $user?->id;
    }

    private function registerCacheInvalidation(): void
    {
        $dashboards = \App\Support\CacheGroups::DASHBOARDS;
        $packages = \App\Support\CacheGroups::PACKAGES;
        $attractions = \App\Support\CacheGroups::ATTRACTIONS;
        $events = \App\Support\CacheGroups::EVENTS;
        $plans = \App\Support\CacheGroups::MEMBERSHIP_PLANS;
        $locations = \App\Support\CacheGroups::LOCATIONS;
        $brand = \App\Support\CacheGroups::BRAND;

        $map = [
            \App\Models\Package::class => [$packages, $locations, $dashboards],
            \App\Models\PackageAvailabilitySchedule::class => [$packages],
            \App\Models\Attraction::class => [$attractions, $dashboards],
            \App\Models\Event::class => [$events, $dashboards],
            \App\Models\MembershipPlan::class => [$plans, $dashboards],
            \App\Models\MembershipPlanBenefit::class => [$plans, $dashboards],
            \App\Models\Location::class => [$packages, $attractions, $events, $plans, $locations, $dashboards],
            \App\Models\Company::class => [$brand],
            \App\Models\SpecialPricing::class => [$packages, $attractions, $events, $dashboards],
            \App\Models\Booking::class => [$dashboards],
            \App\Models\AttractionPurchase::class => [$dashboards],
            \App\Models\EventPurchase::class => [$dashboards],
            \App\Models\Waiver::class => [$dashboards],
            \App\Models\Payment::class => [$dashboards],
            \App\Models\Membership::class => [$dashboards],
            \App\Models\MembershipPayment::class => [$dashboards],
            \App\Models\MembershipVisit::class => [$dashboards],
            \App\Models\MembershipBenefitRedemption::class => [$dashboards],
        ];

        foreach ($map as $model => $tags) {
            $flush = fn () => \App\Support\CacheGroups::flush($tags);
            $model::created($flush);
            $model::updated($flush);
            $model::deleted($flush);

            if (in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($model), true)) {
                $model::restored($flush);
                $model::forceDeleted($flush);
            }
        }
    }
}
