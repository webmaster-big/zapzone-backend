<?php

namespace App\Services;

use App\Mail\TicketOrderReceipt;

use App\Models\AttractionPurchase;
use App\Models\Booking;
use App\Models\EventPurchase;
use App\Models\Company;
use App\Models\EmailNotification;
use App\Models\EmailNotificationLog;
use App\Models\Location;
use App\Models\Payment;
use App\Models\TicketOrder;
use App\Models\User;
use App\Models\Waiver;
use App\Support\BookingFee;
use App\Support\PartyOrganizerLink;
use App\Support\TemplatePlaceholders;
use Database\Seeders\DefaultEmailNotificationSeeder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class EmailNotificationService
{
    public const NON_TRANSACTIONAL_TRIGGERS = [
        EmailNotification::TRIGGER_BOOKING_FOLLOWUP,
        EmailNotification::TRIGGER_PURCHASE_FOLLOWUP,
        EmailNotification::TRIGGER_VISIT_COMPLETED,
        EmailNotification::TRIGGER_VISIT_FOLLOWUP,
    ];

    protected ?GmailApiService $gmailService = null;

    public function __construct()
    {
    }


    public function triggerBookingNotification(Booking $booking, string $triggerType): void
    {
        try {
            $booking->load(['customer', 'package', 'location.company', 'room', 'addOns']);

            $this->ensureDefaultsSeeded($booking->location?->company);

            $notifications = EmailNotification::findForBooking($booking, $triggerType);

            if ($notifications->isNotEmpty()) {
                foreach ($notifications as $notification) {
                    $this->sendNotification($notification, $booking, 'booking');
                }
            } else {
                if (in_array($triggerType, [EmailNotification::TRIGGER_BOOKING_CREATED, EmailNotification::TRIGGER_BOOKING_CONFIRMED])) {
                    $this->sendDefaultBookingNotification($booking, $triggerType);
                }
            }
        } catch (\Exception $e) {
            Log::error('Error processing booking notification', [
                'booking_id' => $booking->id,
                'trigger_type' => $triggerType,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->dispatchSms(fn ($sms) => $sms->triggerBookingNotification($booking, $triggerType));
        }
    }

    public function triggerPurchaseNotification(AttractionPurchase $purchase, string $triggerType): void
    {
        try {
            $purchase->load(['customer', 'attraction.location.company']);

            $this->ensureDefaultsSeeded($purchase->attraction?->location?->company);

            $notifications = EmailNotification::findForPurchase($purchase, $triggerType);

            if ($notifications->isNotEmpty()) {
                foreach ($notifications as $notification) {
                    $this->sendNotification($notification, $purchase, 'purchase');
                }
            } else {
                if (in_array($triggerType, [EmailNotification::TRIGGER_PURCHASE_CREATED, EmailNotification::TRIGGER_PURCHASE_CONFIRMED])) {
                    $this->sendDefaultPurchaseNotification($purchase, $triggerType);
                }
            }
        } catch (\Exception $e) {
            Log::error('Error processing purchase notification', [
                'purchase_id' => $purchase->id,
                'trigger_type' => $triggerType,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->dispatchSms(fn ($sms) => $sms->triggerPurchaseNotification($purchase, $triggerType));
        }
    }

    public function triggerCheckoutConcernNotification(\App\Models\CheckoutConcern $concern, string $triggerType): void
    {
        try {
            $concern->loadMissing(['location.company']);

            $this->ensureDefaultsSeeded($concern->location?->company);

            $notifications = EmailNotification::findForConcern($concern, $triggerType);

            foreach ($notifications as $notification) {
                if ($concern->kind === \App\Models\CheckoutConcern::KIND_ABANDONED_CHECKOUT) {
                    $notification->recipient_types = array_values(array_diff(
                        $notification->recipient_types ?? [],
                        [EmailNotification::RECIPIENT_CUSTOMER]
                    ));
                }

                $this->sendNotification($notification, $concern, 'concern');
            }
        } catch (\Exception $e) {
            Log::error('Error processing checkout concern notification', [
                'checkout_concern_id' => $concern->id,
                'trigger_type' => $triggerType,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->dispatchSms(fn ($sms) => $sms->triggerCheckoutConcernNotification($concern, $triggerType));
        }
    }

    public function triggerOrderNotification(TicketOrder $order): void
    {
        try {
            $order->loadMissing([
                'location.company',
                'customer',
                'attractionPurchases.attraction',
                'attractionPurchases.addOns',
                'eventPurchases.event',
                'eventPurchases.addOns',
            ]);

            $recipient = $order->customer_email;

            if ($recipient) {
                $mailable = new TicketOrderReceipt($order, $order->qr_code);
                $qrCid = $order->qr_code && base64_decode($order->qr_code, true) !== false
                    ? self::inlineQrId('order', $order->id)
                    : null;

                $html = view('emails.ticket-order-receipt', [
                    'order' => $order,
                    'lines' => $mailable->lines,
                    'qrCodeBase64' => $order->qr_code,
                    'qrCid' => $qrCid,
                    'bookingFee' => $mailable->bookingFee,
                ])->render();

                $attachments = $qrCid !== null ? self::qrParts($order->qr_code, $qrCid, 'order-qrcode.png') : [];

                $this->sendEmail(
                    $recipient,
                    'Your ZapZone order ' . $order->reference_number,
                    $html,
                    ['company_name' => $order->location?->company?->name ?? 'Zap Zone'],
                    $attachments,
                    true
                );
            }
        } catch (\Throwable $e) {
            Log::error('Order receipt email failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->dispatchSms(fn ($sms) => $sms->triggerOrderNotification($order));
        }
    }

    public function triggerPaymentNotification(Payment $payment, string $triggerType): void
    {
        try {
            $payment->load(['payable']);

            $company = null;
            if ($payment->payable instanceof Booking) {
                $payment->payable->load('location.company');
                $company = $payment->payable->location?->company;
            } elseif ($payment->payable instanceof AttractionPurchase) {
                $payment->payable->load('attraction.location.company');
                $company = $payment->payable->attraction?->location?->company;
            } elseif ($payment->payable instanceof EventPurchase) {
                $payment->payable->load('location.company');
                $company = $payment->payable->location?->company;
            }
            $this->ensureDefaultsSeeded($company);

            $notifications = EmailNotification::findForPayment($payment, $triggerType);

            foreach ($notifications as $notification) {
                $this->sendNotification($notification, $payment, 'payment');
            }
        } catch (\Exception $e) {
            Log::error('Error processing payment notification', [
                'payment_id' => $payment->id,
                'trigger_type' => $triggerType,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->dispatchSms(fn ($sms) => $sms->triggerPaymentNotification($payment, $triggerType));
        }
    }


    public function triggerEventNotification(EventPurchase $purchase, string $triggerType): void
    {
        try {
            $purchase->load(['customer', 'event', 'location.company', 'addOns']);

            $this->ensureDefaultsSeeded($purchase->location?->company);

            $notifications = EmailNotification::findForEvent($purchase, $triggerType);

            if ($notifications->isNotEmpty()) {
                foreach ($notifications as $notification) {
                    $this->sendNotification($notification, $purchase, 'event');
                }
            } else {
                if ($triggerType === EmailNotification::TRIGGER_EVENT_CONFIRMED) {
                    $this->sendDefaultEventNotification($purchase);
                }
            }
        } catch (\Exception $e) {
            Log::error('Error processing event notification', [
                'event_purchase_id' => $purchase->id,
                'trigger_type' => $triggerType,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->dispatchSms(fn ($sms) => $sms->triggerEventNotification($purchase, $triggerType));
        }
    }

    public function triggerWaiverNotification(Waiver $waiver, string $triggerType): int
    {
        $delivered = 0;

        try {
            $waiver->load(['customer', 'location.company', 'company', 'booking', 'event', 'template']);

            $this->ensureDefaultsSeeded($waiver->company ?? $waiver->location?->company);

            $notifications = EmailNotification::findForWaiver($waiver, $triggerType);

            foreach ($notifications as $notification) {
                $delivered += $this->sendNotification($notification, $waiver, 'waiver');
            }
        } catch (\Throwable $e) {
            Log::error('Error processing waiver notification', [
                'waiver_id' => $waiver->id,
                'trigger_type' => $triggerType,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->dispatchSms(function ($sms) use ($waiver, $triggerType, &$delivered) {
                $delivered += (int) $sms->triggerWaiverNotification($waiver, $triggerType);
            });
        }

        return $delivered;
    }

    /**
     * Fire the matching SMS notification for the same trigger.
     *
     * The isolation runs both ways, and both directions matter. SMS failures are swallowed
     * here so they can never interfere with the email send. Every caller invokes this from a
     * finally block so the reverse cannot happen either: this used to be the last statement
     * inside the email try block, which meant one throwing email send silently took the
     * paired text message down with it and logged only the email error.
     */
    protected function dispatchSms(callable $callback): void
    {
        try {
            $callback(app(SmsNotificationService::class));
        } catch (\Throwable $e) {
            Log::warning('SMS dispatch from email notification failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function sendDefaultEventNotification(EventPurchase $purchase): void
    {
        $customerEmail = $purchase->customer?->email ?? $purchase->guest_email;

        if (!$customerEmail) {
            return;
        }

        try {
            $companyId = $purchase->location?->company_id;

            if ($companyId && EmailNotification::findDefault($companyId, EmailNotification::DEFAULT_EVENT_CONFIRMATION_CUSTOMER)?->excludesEmail($customerEmail)) {
                return;
            }

            $mailable = new \App\Mail\EventPurchaseConfirmation($purchase);
            $htmlBody = $mailable->render();
            $subject = 'Event Purchase Confirmation - ' . ($purchase->reference_number ?? '');
            $variables = $this->buildEventVariables($purchase);

            $this->sendEmail($customerEmail, $subject, $htmlBody, $variables, [], true);
        } catch (\Exception $e) {
            Log::error('Failed to send default event notification', [
                'event_purchase_id' => $purchase->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function ensureDefaultsSeeded(?Company $company): void
    {
        if (!$company) {
            return;
        }

        $hasDefaults = EmailNotification::where('company_id', $company->id)
            ->where('is_default', true)
            ->exists();

        if (!$hasDefaults) {
            try {
                DefaultEmailNotificationSeeder::seedForCompany($company);
            } catch (\Exception $e) {
                Log::warning('Failed to auto-seed email defaults', [
                    'company_id' => $company->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }


    public function processBookingCreated(Booking $booking): void
    {
        $this->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CREATED);
    }

    public function processPurchaseCreated(AttractionPurchase $purchase): void
    {
        $this->triggerPurchaseNotification($purchase, EmailNotification::TRIGGER_PURCHASE_CREATED);
    }

    protected function sendNotification(EmailNotification $notification, $entity, string $type, ?string $overrideRecipient = null): int
    {
        $recipients = $overrideRecipient
            ? [['email' => $overrideRecipient, 'type' => 'custom']]
            : $this->getRecipients($notification, $entity, $type);

        $sent = 0;

        foreach ($recipients as $recipient) {
            $log = null;

            try {
                $log = $entity->exists ? EmailNotificationLog::create([
                    'email_notification_id' => $notification->id,
                    'recipient_email' => $recipient['email'],
                    'recipient_type' => $recipient['type'],
                    'notifiable_type' => get_class($entity),
                    'notifiable_id' => $entity->id,
                    'status' => EmailNotificationLog::STATUS_PENDING,
                ]) : null;

                $variables = $this->buildVariables($entity, $type, $notification->include_qr_code);
                $template = $notification->getEffectiveBody();

                if ($type === 'booking') {
                    if (($recipient['type'] ?? null) !== 'customer') {
                        $variables['party_section'] = '';
                        $variables['party_line'] = '';
                        $variables['party_link'] = '';
                    } elseif (in_array($notification->trigger_type, [EmailNotification::TRIGGER_BOOKING_CREATED, EmailNotification::TRIGGER_BOOKING_CONFIRMED], true)) {
                        $template = $this->withPartySection($template, $variables);
                    }
                }

                if (in_array($notification->trigger_type, self::RECEIPT_TRIGGERS, true)) {
                    $template = $this->withBookingFeeNote($template, $variables, $type);
                }

                $subject = $this->replaceVariables($notification->getEffectiveSubject(), $variables);
                $body = $this->renderBody($template, $variables);

                $htmlBody = $this->generateHtmlEmail($body);

                $attachments = $this->buildAttachments($entity, $type, $notification->include_qr_code, $htmlBody);

                $this->sendEmail(
                    $recipient['email'],
                    $subject,
                    $htmlBody,
                    $variables,
                    $attachments,
                    !in_array($notification->trigger_type, self::NON_TRANSACTIONAL_TRIGGERS, true)
                );

                $log?->markAsSent();

                if ($recipient['type'] === 'customer') {
                    $sent++;
                }

                Log::info('Email notification sent', [
                    'notification_id' => $notification->id,
                    'recipient' => $recipient['email'],
                    'type' => $type,
                ]);

            } catch (\Exception $e) {
                $log?->markAsFailed($e->getMessage());

                Log::error('Failed to send email notification', [
                    'notification_id' => $notification->id,
                    'recipient' => $recipient['email'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    public function sendDailySalesReport(EmailNotification $notification, array $variables): void
    {
        $recipients = $this->getReportRecipients($notification);

        if (empty($recipients)) {
            Log::warning('Daily sales report has no recipients', [
                'notification_id' => $notification->id,
            ]);
            return;
        }

        $subject = $this->replaceVariables($notification->getEffectiveSubject(), $variables);
        $body = $this->renderBody($notification->getEffectiveBody(), $variables);
        $htmlBody = $this->generateHtmlEmail($body);

        foreach ($recipients as $recipient) {
            $log = EmailNotificationLog::create([
                'email_notification_id' => $notification->id,
                'recipient_email' => $recipient['email'],
                'recipient_type' => $recipient['type'],
                'notifiable_type' => Company::class,
                'notifiable_id' => $notification->company_id,
                'status' => EmailNotificationLog::STATUS_PENDING,
            ]);

            try {
                $this->sendEmail($recipient['email'], $subject, $htmlBody, $variables, [], true);
                $log->markAsSent();

                Log::info('Daily sales report sent', [
                    'notification_id' => $notification->id,
                    'recipient' => $recipient['email'],
                ]);
            } catch (\Exception $e) {
                $log->markAsFailed($e->getMessage());

                Log::error('Failed to send daily sales report', [
                    'notification_id' => $notification->id,
                    'recipient' => $recipient['email'],
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function getReportRecipients(EmailNotification $notification): array
    {
        $recipients = [];
        $recipientTypes = $notification->recipient_types ?? [];

        foreach ($recipientTypes as $recipientType) {
            if ($recipientType === EmailNotification::RECIPIENT_CUSTOM) {
                foreach (($notification->custom_emails ?? []) as $email) {
                    $recipients[] = ['email' => $email, 'type' => 'custom'];
                }
            } elseif ($recipientType === EmailNotification::RECIPIENT_COMPANY_ADMIN) {
                $adminEmails = User::where('company_id', $notification->company_id)
                    ->whereIn('role', ['company_admin', 'owner'])
                    ->where('status', 'active')
                    ->whereNotNull('email')
                    ->pluck('email')
                    ->toArray();
                foreach ($adminEmails as $email) {
                    $recipients[] = ['email' => $email, 'type' => 'company_admin'];
                }
            }
        }

        $seen = [];
        return array_values(array_filter($recipients, function ($recipient) use (&$seen, $notification) {
            if (in_array($recipient['email'], $seen) || $notification->excludesEmail($recipient['email'])) {
                return false;
            }
            $seen[] = $recipient['email'];
            return true;
        }));
    }

    protected function getRecipients(EmailNotification $notification, $entity, string $type): array
    {
        $recipients = [];
        $recipientTypes = $notification->recipient_types ?? [];

        foreach ($recipientTypes as $recipientType) {
            switch ($recipientType) {
                case EmailNotification::RECIPIENT_CUSTOMER:
                    $email = $this->getCustomerEmail($entity, $type);
                    if ($email) {
                        $recipients[] = ['email' => $email, 'type' => 'customer'];
                    }
                    break;

                case EmailNotification::RECIPIENT_STAFF:
                    $staffEmails = $this->getStaffEmails($entity, $type);
                    foreach ($staffEmails as $email) {
                        $recipients[] = ['email' => $email, 'type' => 'staff'];
                    }
                    break;

                case EmailNotification::RECIPIENT_COMPANY_ADMIN:
                    $adminEmails = $this->getCompanyAdminEmails($entity, $type);
                    foreach ($adminEmails as $email) {
                        $recipients[] = ['email' => $email, 'type' => 'company_admin'];
                    }
                    break;

                case EmailNotification::RECIPIENT_LOCATION_MANAGER:
                    $managerEmails = $this->getLocationManagerEmails($entity, $type);
                    foreach ($managerEmails as $email) {
                        $recipients[] = ['email' => $email, 'type' => 'location_manager'];
                    }
                    break;

                case EmailNotification::RECIPIENT_CUSTOM:
                    $customEmails = $notification->custom_emails ?? [];
                    foreach ($customEmails as $email) {
                        $recipients[] = ['email' => $email, 'type' => 'custom'];
                    }
                    break;
            }
        }

        $seen = [];
        return array_filter($recipients, function ($recipient) use (&$seen, $notification) {
            if (in_array($recipient['email'], $seen) || $notification->excludesEmail($recipient['email'])) {
                return false;
            }
            $seen[] = $recipient['email'];
            return true;
        });
    }

    protected function getCustomerEmail($entity, string $type): ?string
    {
        if ($type === 'payment') {
            $email = $entity->customer?->email;
            if (!$email && $entity->payable) {
                $email = $entity->payable->customer?->email ?? ($entity->payable->guest_email ?? null);
            }
            return $email;
        }

        if ($type === 'waiver') {
            return $entity->adult_email ?? $entity->customer?->email;
        }

        if ($type === 'concern') {
            return $entity->kind === \App\Models\CheckoutConcern::KIND_ABANDONED_CHECKOUT
                ? null
                : $entity->email;
        }

        return $entity->customer?->email ?? $entity->guest_email;
    }

    protected function resolveLocationId($entity, string $type): ?int
    {
        if ($type === 'booking' || $type === 'waiver' || $type === 'concern') {
            return $entity->location_id;
        }

        if ($type === 'payment') {
            $locationId = $entity->location_id;
            if (!$locationId && $entity->payable) {
                $locationId = $entity->payable->location_id
                    ?? ($entity->payable->attraction->location_id ?? null);
            }
            return $locationId;
        }

        return $entity->attraction->location_id ?? null;
    }

    protected function resolveLocation($entity, string $type)
    {
        if ($type === 'booking' || $type === 'waiver' || $type === 'concern') {
            return $entity->location;
        }

        if ($type === 'payment') {
            $location = $entity->location;
            if (!$location && $entity->payable) {
                $location = $entity->payable->location
                    ?? ($entity->payable->attraction->location ?? null);
            }
            return $location;
        }

        return $entity->attraction->location ?? null;
    }

    protected function buildConcernVariables($concern): array
    {
        $location = $concern->location;

        return array_merge($this->buildCommonVariables($location, $location?->company), [
            'customer_name' => $concern->name,
            'customer_phone' => $concern->phone,
            'customer_email' => $concern->email ?? '',
            'concern_message' => $concern->message ?? '',
            'concern_kind' => match ($concern->kind) {
                \App\Models\CheckoutConcern::KIND_CALL_TO_BOOK => 'Call to book',
                \App\Models\CheckoutConcern::KIND_SCHEDULE_HELP => 'Schedule help',
                default => 'Unfinished checkout',
            },
            'item_name' => $concern->entity_name ?? 'Not chosen yet',
            'preferred_date' => $concern->preferred_date ? $concern->preferred_date->format('l, F j, Y') : 'None selected',
            'preferred_time' => $concern->preferred_time_label ?? 'None selected',
            'what_they_wanted' => $concern->what_they_wanted,
            'step_reached' => data_get($concern->context, 'step_label', 'Details'),
            'location_name' => $location?->name ?? '',
            'location_phone' => $location?->phone ?? '',
            'company_name' => $location?->company?->company_name ?? 'Zap Zone',
        ]);
    }

    protected function getStaffEmails($entity, string $type): array
    {
        $locationId = $this->resolveLocationId($entity, $type);

        if (!$locationId) {
            return [];
        }

        return User::where('location_id', $locationId)
            ->where('role', 'attendant')
            ->where('status', 'active')
            ->whereNotNull('email')
            ->pluck('email')
            ->toArray();
    }

    protected function getCompanyAdminEmails($entity, string $type): array
    {
        $location = $this->resolveLocation($entity, $type);

        if (!$location) {
            return [];
        }

        return User::where('company_id', $location->company_id)
            ->whereIn('role', ['company_admin', 'owner'])
            ->where('status', 'active')
            ->whereNotNull('email')
            ->pluck('email')
            ->toArray();
    }

    protected function getLocationManagerEmails($entity, string $type): array
    {
        $locationId = $this->resolveLocationId($entity, $type);

        if (!$locationId) {
            return [];
        }

        return User::workingAt($locationId)
            ->where('role', 'location_manager')
            ->where('status', 'active')
            ->whereNotNull('email')
            ->pluck('email')
            ->toArray();
    }

    public function buildVariables($entity, string $type, bool $includeQrCode = true): array
    {
        $variables = match ($type) {
            'concern' => $this->buildConcernVariables($entity),
            'booking' => $this->buildBookingVariables($entity, $includeQrCode),
            'purchase' => $this->buildPurchaseVariables($entity, $includeQrCode),
            'event' => $this->buildEventVariables($entity),
            'payment' => $this->buildPaymentVariables($entity),
            'waiver' => $this->buildWaiverVariables($entity),
            default => $this->buildCommonVariables(),
        };

        // Always expose the waiver link in booking/event/attraction confirmations so it
        // rides along with the confirmation message. {{waiver_section}} (HTML) and
        // {{waiver_line}} (plain text, for SMS) render the call-to-action when a waiver
        // applies and collapse to an empty string when none does (no dangling buttons).
        if (in_array($type, ['booking', 'event', 'purchase'], true)) {
            $link = $variables['waiver_link'] ?? $this->waiverLinkFor($entity, $type);
            $variables['waiver_link'] = $link;
            $variables['waiver_section'] = $link ? $this->waiverSectionHtml($link) : '';
            $variables['waiver_line'] = $link ? self::waiverLine($link) : '';
            $variables['escape_room_checkin_link'] = '';

            $checkInLink = $type === 'booking' ? $this->escapeRoomCheckInLinkFor($entity) : '';

            if ($type === 'booking') {
                $partyLink = $this->partyLinkFor($entity);
                $variables['party_link'] = $partyLink;
                $variables['party_section'] = $partyLink !== '' ? $this->partySectionHtml($partyLink) : '';
                $variables['party_line'] = $partyLink !== ''
                    ? 'Invite your party guests, send waiver links and see who has signed: ' . $partyLink
                    : '';
            }

            if ($checkInLink !== '') {
                $variables['escape_room_checkin_link'] = $checkInLink;
                $variables['waiver_section'] = $this->escapeRoomWaiverSectionHtml($link, $checkInLink);
                $variables['waiver_line'] = trim(
                    ($link ? 'Your waiver: ' . $link . ' ' : '')
                    . 'Every adult player signs their own waiver (under-18s need a parent or guardian), any time before the game: ' . $checkInLink
                );
            }
        }

        return $variables;
    }

    protected function bookingRoomNames($booking, $room): string
    {
        if (! $booking instanceof Booking || empty($booking->id)) {
            return $room?->name ?? '';
        }

        $names = $booking->loadMissing('timeSlots.room')->timeSlots
            ->sortBy('id')
            ->map(fn ($slot) => $slot->room?->name)
            ->filter()
            ->unique()
            ->values();

        if ($names->count() <= 1) {
            return $room?->name ?? ($names->first() ?? '');
        }

        if ($room?->name && $names->contains($room->name)) {
            $names = collect([$room->name])->merge($names->reject(fn ($name) => $name === $room->name))->values();
        }

        return $names->implode(', ');
    }

    protected function partyLinkFor($booking): string
    {
        if (! $booking instanceof Booking || empty($booking->id) || $booking->status === 'cancelled') {
            return '';
        }

        $booking->loadMissing('package');

        if (! $booking->package?->party_invites_enabled) {
            return '';
        }

        if (! \App\Models\WaiverBulkInvite::where('booking_id', $booking->id)->exists() && ! PartyOrganizerLink::template($booking)) {
            return '';
        }

        return PartyOrganizerLink::url($booking);
    }

    public function partySectionHtml(string $link): string
    {
        $link = e($link);

        return <<<HTML
<div style="margin: 24px 0; padding: 20px; background: #f5f3ff; border: 1px solid #ddd6fe; border-radius: 8px; text-align: center;">
    <p style="margin: 0 0 14px 0; font-size: 14px; color: #4c1d95; line-height: 1.5;">Invite your party guests, send waiver links and see who has signed.</p>
    <a href="{$link}" style="display: inline-block; background-color: #6d28d9; color: #ffffff; padding: 11px 26px; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">Manage party invitations and waivers</a>
</div>
HTML;
    }

    public const RECEIPT_TRIGGERS = [
        EmailNotification::TRIGGER_BOOKING_CREATED,
        EmailNotification::TRIGGER_BOOKING_CONFIRMED,
        EmailNotification::TRIGGER_PURCHASE_CREATED,
        EmailNotification::TRIGGER_PURCHASE_CONFIRMED,
        EmailNotification::TRIGGER_EVENT_CONFIRMED,
    ];

    public function withBookingFeeNote(string $template, array $variables, string $type): string
    {
        [$note, $total] = match ($type) {
            'booking' => ['booking_fee_note', 'booking_total'],
            'purchase' => ['purchase_booking_fee_note', 'purchase_total'],
            'event' => ['event_booking_fee_note', 'event_total'],
            default => [null, null],
        };

        if ($note === null || ($variables[$note] ?? '') === '' || preg_match('/\{\{\s*[a-z_]*(booking_fee|paid_with_fee)[a-z_]*\s*\}\}/', $template)) {
            return $template;
        }

        if (preg_match('/\{\{\s*' . $total . '\s*\}\}(\s*<\/span>)?/', $template, $match, PREG_OFFSET_CAPTURE)) {
            return substr_replace($template, '{{' . $note . '}}', $match[0][1] + strlen($match[0][0]), 0);
        }

        $bodyClose = stripos($template, '</body>');

        return $bodyClose !== false
            ? substr_replace($template, '{{' . $note . '}}' . "\n", $bodyClose, 0)
            : $template . "\n{{" . $note . '}}';
    }

    public function withPartySection(string $template, array $variables): string
    {
        if (($variables['party_section'] ?? '') === '' || preg_match('/\{\{\s*party_(section|link|line)\s*\}\}/', $template)) {
            return $template;
        }

        if (preg_match('/\{\{\s*waiver_section\s*\}\}/', $template, $match, PREG_OFFSET_CAPTURE)) {
            $end = $match[0][1] + strlen($match[0][0]);

            return substr_replace($template, "\n{{party_section}}", $end, 0);
        }

        $bodyClose = stripos($template, '</body>');

        if ($bodyClose !== false) {
            return substr_replace($template, "{{party_section}}\n", $bodyClose, 0);
        }

        $lastDiv = strripos($template, '</div>');

        return $lastDiv !== false && trim(substr($template, $lastDiv + 6)) === ''
            ? substr_replace($template, "{{party_section}}\n", $lastDiv, 0)
            : $template . "\n{{party_section}}";
    }

    protected function escapeRoomCheckInLinkFor($booking): string
    {
        return app(EscapeRoomSessionService::class)->checkInLinkForBooking($booking);
    }

    protected function escapeRoomWaiverSectionHtml(string $link, string $checkInLink): string
    {
        $button = $link !== ''
            ? '<a href="' . e($link) . '" style="display: inline-block; background-color: #1e40af; color: #ffffff; padding: 11px 26px; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">Sign Your Waiver</a>'
            : '';
        $checkIn = e($checkInLink);
        $signNow = $link !== '' ? 'Sign yours now to save time. ' : '';

        return <<<HTML
<div style="margin: 24px 0; padding: 20px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; text-align: center;">
    <p style="margin: 0 0 10px 0; font-size: 14px; color: #1e3a8a; line-height: 1.5;"><strong>Every adult player signs their own waiver.</strong> Players under 18 need a parent or guardian to sign for them. Your group photo and finish time are emailed after the game to everyone who signed.</p>
    <p style="margin: 0 0 14px 0; font-size: 14px; color: #1e3a8a; line-height: 1.5;">{$signNow}The rest of your group can sign on their phones any time before the game here: <a href="{$checkIn}" style="color: #1e40af;">{$checkIn}</a></p>
    {$button}
</div>
HTML;
    }

    /** Resolve the public waiver link for a booking / event / attraction purchase. */
    protected function waiverLinkFor($entity, string $type): string
    {
        $waiver = match ($type) {
            'booking' => Waiver::where('booking_id', $entity->id)->whereNull('bulk_invite_id')->exceptEscapeRoomSignIns()->latest('id')->first(),
            'event' => $this->eventWaiverFor($entity),
            'purchase' => Waiver::where('attraction_purchase_id', $entity->id)->latest('id')->first(),
            default => null,
        };

        return $waiver?->signing_url ?? '';
    }

    private function eventWaiverFor($purchase): ?Waiver
    {
        if (Waiver::supportsEventPurchaseId() && !empty($purchase->id)) {
            $linked = Waiver::where('event_purchase_id', $purchase->id)->latest('id')->first();
            if ($linked) {
                return $linked;
            }
        }

        if (empty($purchase->event_id) || empty($purchase->purchase_date)) {
            return null;
        }

        $query = Waiver::where('event_id', $purchase->event_id)->whereDate('selected_date', $purchase->purchase_date);

        if (!empty($purchase->customer_id)) {
            return $query->where('customer_id', $purchase->customer_id)->latest('id')->first();
        }

        if (!empty($purchase->guest_email)) {
            return $query->whereNull('customer_id')->where('adult_email', $purchase->guest_email)->latest('id')->first();
        }

        return null;
    }

    /** Pre-rendered waiver call-to-action block embedded in confirmation emails. */
    public function waiverSectionHtml(string $link): string
    {
        $link = e($link);

        return <<<HTML
<div style="margin: 24px 0; padding: 20px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; text-align: center;">
    <p style="margin: 0 0 14px 0; font-size: 14px; color: #1e3a8a; line-height: 1.5;">Save time when you arrive &mdash; please complete your waiver before your visit.</p>
    <a href="{$link}" style="display: inline-block; background-color: #1e40af; color: #ffffff; padding: 11px 26px; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">Complete Your Waiver</a>
</div>
HTML;
    }

    public function buildWaiverVariables(Waiver $waiver): array
    {
        $customer = $waiver->customer;
        $location = $waiver->location;
        $company = $waiver->company ?? $location?->company;

        $name = $waiver->adult_full_name !== ''
            ? $waiver->adult_full_name
            : ($customer ? trim($customer->first_name . ' ' . $customer->last_name) : 'Guest');

        $activityName = $waiver->event?->name ?? $waiver->booking?->packageLabel() ?? $waiver->manual_activity_name ?? '';
        $game = null;

        try {
            if (Waiver::supportsEscapeRoomSessionId() && $waiver->escape_room_session_id) {
                $game = app(EscapeRoomSessionService::class)->describeWaiverGame(\App\Models\EscapeRoomSession::find($waiver->escape_room_session_id));
            }
        } catch (\Throwable $e) {
            $game = null;
        }

        return array_merge($this->buildCommonVariables($location, $company), [
            'customer_name' => $name,
            'customer_first_name' => $waiver->adult_first_name ?? $customer?->first_name ?? explode(' ', $name)[0],
            'customer_last_name' => $waiver->adult_last_name ?? $customer?->last_name ?? '',
            'customer_email' => $waiver->adult_email ?? $customer?->email ?? '',
            'customer_phone' => $waiver->adult_phone ?? $customer?->phone ?? '',

            'waiver_link' => $waiver->signing_url,
            'waiver_reference' => $waiver->reference_number ?? '',
            'waiver_status' => ucfirst($waiver->status ?? ''),
            'waiver_date' => $waiver->selected_date?->format('F j, Y') ?? '',
            'waiver_title' => $waiver->template?->title ?? 'Waiver',
            'activity_name' => $game['room_name'] ?? $activityName,
            'escape_room_name' => $game['room_name'] ?? '',
            'escape_room_time' => $game['time_label'] ?? '',
            'business_legal_name' => $company?->company_name ?? '',
        ]);
    }

    public function buildEventVariables(EventPurchase $purchase): array
    {
        $customer = $purchase->customer;
        $event = $purchase->event;
        $location = $purchase->location;
        $company = $location?->company;

        $total = (float) ($purchase->total_amount ?? 0);
        $paid = (float) ($purchase->amount_paid ?? 0);
        $bookingFee = BookingFee::netForPayable(Payment::TYPE_EVENT_PURCHASE, $purchase->id);
        $paidWithFee = round($paid + $bookingFee, 2);

        return array_merge($this->buildCommonVariables($location, $company), [
            'customer_name' => $customer ? trim($customer->first_name . ' ' . $customer->last_name) : ($purchase->guest_name ?? 'Guest'),
            'customer_first_name' => $customer?->first_name ?? explode(' ', $purchase->guest_name ?? 'Guest')[0],
            'customer_last_name' => $customer?->last_name ?? '',
            'customer_email' => $customer?->email ?? $purchase->guest_email ?? '',
            'customer_phone' => $customer?->phone ?? $purchase->guest_phone ?? '',

            'event_reference' => $purchase->reference_number ?? '',
            'event_name' => $event?->name ?? '',
            'event_date' => $purchase->purchase_date?->format('F j, Y') ?? '',
            'event_time' => $purchase->purchase_time?->format('g:i A') ?? '',
            'event_quantity' => (string) ($purchase->quantity ?? 1),
            'event_status' => ucfirst($purchase->status ?? ''),
            'event_total' => '$' . number_format($total, 2),
            'event_amount_paid' => '$' . number_format($paid, 2),
            'event_balance' => '$' . number_format(max($total - $paid, 0), 2),
            'event_booking_fee' => '$' . number_format($bookingFee, 2),
            'event_paid_with_fee' => '$' . number_format($paidWithFee, 2),
            'event_booking_fee_note' => $this->bookingFeeNote($bookingFee, $paidWithFee, $total),
            'event_notes' => $purchase->notes ?? '',
            'event_created_at' => $purchase->created_at?->format('F j, Y g:i A') ?? '',
        ]);
    }

    public function buildCommonVariables(?Location $location = null, ?Company $company = null): array
    {
        return [
            'current_date' => now()->format('F j, Y'),
            'current_year' => (string) now()->year,
            'current_time' => now()->format('g:i A'),
            'location_name' => $location?->name ?? '',
            'location_address' => $location ? trim(implode(', ', array_filter([
                $location->address,
                $location->city,
                $location->state,
                $location->zip_code
            ]))) : '',
            'location_phone' => $location?->phone ?? '',
            'location_email' => $location?->email ?? '',
            'company_name' => $company?->company_name ?? '',
            'company_email' => $company?->email ?? '',
            'company_phone' => $company?->phone ?? '',
            'company_address' => $company?->address ?? '',
        ];
    }

    protected function buildBookingVariables(Booking $booking, bool $includeQrCode = true): array
    {
        $customer = $booking->customer;
        $package = $booking->package;
        $location = $booking->location;
        $room = $booking->room;
        $company = $location?->company;
        $bookingFee = BookingFee::netForPayable(Payment::TYPE_BOOKING, $booking->id);
        $bookingPaidWithFee = round((float) ($booking->amount_paid ?? 0) + $bookingFee, 2);

        $addOnItems = [];
        $addOnsTotal = 0;
        if ($booking->addOns && $booking->addOns->count() > 0) {
            foreach ($booking->addOns as $addOn) {
                $qty = $addOn->pivot->quantity ?? 1;
                $price = $addOn->pivot->price_at_booking ?? $addOn->price;
                $subtotal = $qty * $price;
                $addOnsTotal += $subtotal;
                $addOnItems[] = e($addOn->name) . " x{$qty} - \${$subtotal}";
            }
        }
        foreach ($booking->oneTimeAddOns() as $oneTimeAddOn) {
            $addOnsTotal += $oneTimeAddOn['total'];
            $addOnItems[] = e($oneTimeAddOn['name']) . " x{$oneTimeAddOn['quantity']} - \${$oneTimeAddOn['total']}";
        }
        $addOnsList = implode('<br>', $addOnItems);

        $qrCodeHtml = '';
        if ($includeQrCode && self::storedQrFile($booking->qr_code_path) !== null) {
            $qrCodeHtml = '<img src="cid:' . e(self::inlineQrId('booking', $booking->id)) . '" alt="Booking QR Code" width="150" height="150" style="width: 150px; height: 150px;" />';
        }

        $locationAddress = $location
            ? trim(implode(', ', array_filter([
                $location->address,
                $location->city,
                $location->state,
                $location->zip_code
            ])))
            : '';

        $variables = [
            'customer_name' => $customer ? trim($customer->first_name . ' ' . $customer->last_name) : ($booking->guest_name ?? 'Guest'),
            'customer_first_name' => $customer?->first_name ?? explode(' ', $booking->guest_name ?? 'Guest')[0],
            'customer_last_name' => $customer?->last_name ?? '',
            'customer_email' => $customer?->email ?? $booking->guest_email ?? '',
            'customer_phone' => $customer?->phone ?? $booking->guest_phone ?? '',

            'booking_id' => (string) $booking->id,
            'booking_reference' => $booking->reference_number ?? '',
            'booking_date' => $booking->booking_date?->format('F j, Y') ?? '',
            'booking_time' => $booking->booking_time?->format('g:i A') ?? '',
            'booking_status' => ucfirst($booking->status ?? ''),
            'booking_participants' => (string) ($booking->participants ?? 0),
            'booking_total' => '$' . number_format($booking->total_amount ?? 0, 2),
            'booking_amount_paid' => '$' . number_format($booking->amount_paid ?? 0, 2),
            'booking_balance' => '$' . number_format(($booking->total_amount ?? 0) - ($booking->amount_paid ?? 0), 2),
            'booking_fee' => '$' . number_format($bookingFee, 2),
            'booking_paid_with_fee' => '$' . number_format($bookingPaidWithFee, 2),
            'booking_fee_note' => $this->bookingFeeNote($bookingFee, $bookingPaidWithFee, (float) ($booking->total_amount ?? 0)),
            'booking_payment_status' => ucfirst($booking->payment_status ?? ''),
            'booking_payment_method' => ucfirst($booking->payment_method ?? ''),
            'booking_notes' => $booking->notes ?? '',
            'booking_created_at' => $booking->created_at?->format('F j, Y g:i A') ?? '',

            'package_name' => $package?->name ?? '',
            'package_description' => $package?->description ?? '',
            'package_duration' => \App\Support\DurationLabel::make($package?->duration, $package?->duration_unit),
            'package_price' => '$' . number_format($package?->price ?? 0, 2),
            'package_min_participants' => (string) ($package?->min_participants ?? 1),
            'package_max_participants' => (string) ($package?->max_participants ?? 10),
            'booking_kind' => $package?->isEscapeRoom() ? 'escape room game' : 'party',
            'booking_kind_title' => $package?->isEscapeRoom() ? 'Escape room game' : 'Party',

            'room_name' => $this->bookingRoomNames($booking, $room),
            'room_description' => $room?->description ?? '',

            'location_name' => $location?->name ?? '',
            'location_address' => $locationAddress,
            'location_phone' => $location?->phone ?? '',
            'location_email' => $location?->email ?? '',

            'company_name' => $company?->company_name ?? '',
            'company_email' => $company?->email ?? '',
            'company_phone' => $company?->phone ?? '',
            'company_address' => $company?->address ?? '',

            'addons_list' => $addOnsList,
            'addons_total' => '$' . number_format($addOnsTotal, 2),

            'qr_code' => $qrCodeHtml,
            'qr_code_url' => $booking->qr_code_path ? Storage::url($booking->qr_code_path) : '',

            'current_date' => now()->format('F j, Y'),
            'current_year' => (string) now()->year,
            'current_time' => now()->format('g:i A'),
        ];

        if ($booking->isCustomPackage()) {
            $guestRange = $booking->customGuestRange();
            $variables = array_merge($variables, [
                'package_name' => (string) $booking->packageLabel(),
                'package_description' => (string) $booking->packageCategoryLabel(),
                'package_duration' => \App\Support\DurationLabel::make($booking->duration, $booking->duration_unit),
                'package_price' => '$' . number_format((float) $booking->package_price_at_booking, 2) . ($booking->package_pricing_type_at_booking === 'per_person' ? ' per guest' : ''),
                'package_min_participants' => (string) ($guestRange['min'] ?? 1),
                'package_max_participants' => (string) ($guestRange['max'] ?? ''),
            ]);
        }

        return $variables;
    }

    protected function buildPurchaseVariables(AttractionPurchase $purchase, bool $includeQrCode = true): array
    {
        $customer = $purchase->customer;
        $attraction = $purchase->attraction;
        $location = $attraction?->location;
        $company = $location?->company;
        $purchaseFee = BookingFee::netForPayable(Payment::TYPE_ATTRACTION_PURCHASE, $purchase->id);
        $purchasePaidWithFee = round((float) ($purchase->amount_paid ?? 0) + $purchaseFee, 2);

        $qrCodeHtml = '';
        if ($includeQrCode && $purchase->qrcode_path) {
            $qrCodeUrl = Storage::url($purchase->qrcode_path);
            $qrCodeHtml = '<img src="' . e($qrCodeUrl) . '" alt="Purchase QR Code" style="width: 150px; height: 150px;" />';
        }

        $locationAddress = $location
            ? trim(implode(', ', array_filter([
                $location->address,
                $location->city,
                $location->state,
                $location->zip_code
            ])))
            : '';

        return [
            'customer_name' => $customer ? trim($customer->first_name . ' ' . $customer->last_name) : ($purchase->guest_name ?? 'Guest'),
            'customer_first_name' => $customer?->first_name ?? explode(' ', $purchase->guest_name ?? 'Guest')[0],
            'customer_last_name' => $customer?->last_name ?? '',
            'customer_email' => $customer?->email ?? $purchase->guest_email ?? '',
            'customer_phone' => $customer?->phone ?? $purchase->guest_phone ?? '',

            'purchase_id' => (string) $purchase->id,
            'purchase_reference' => $purchase->reference_number ?? '',
            'purchase_date' => $purchase->purchase_date?->format('F j, Y') ?? '',
            'purchase_visit_date' => ($purchase->scheduled_date ?? $purchase->purchase_date)?->format('l, F j, Y') ?? '',
            'purchase_visit_time' => $purchase->scheduled_time?->format('g:i A') ?? '',
            'purchase_discount' => $this->purchaseDiscountText($purchase),
            'purchase_status' => ucfirst($purchase->status ?? ''),
            'purchase_quantity' => (string) ($purchase->quantity ?? 1),
            'purchase_unit_price' => '$' . number_format((float) ($purchase->unit_price ?? $attraction?->price ?? 0), 2),
            'purchase_total' => '$' . number_format($purchase->total_amount ?? 0, 2),
            'purchase_amount_paid' => '$' . number_format($purchase->amount_paid ?? 0, 2),
            'purchase_balance' => '$' . number_format(($purchase->total_amount ?? 0) - ($purchase->amount_paid ?? 0), 2),
            'purchase_booking_fee' => '$' . number_format($purchaseFee, 2),
            'purchase_paid_with_fee' => '$' . number_format($purchasePaidWithFee, 2),
            'purchase_booking_fee_note' => $this->bookingFeeNote($purchaseFee, $purchasePaidWithFee, (float) ($purchase->total_amount ?? 0)),
            'purchase_payment_method' => ucfirst($purchase->payment_method ?? ''),
            'purchase_notes' => $purchase->notes ?? '',
            'purchase_created_at' => $purchase->created_at?->format('F j, Y g:i A') ?? '',

            'attraction_name' => $attraction?->name ?? '',
            'attraction_description' => $attraction?->description ?? '',
            'attraction_price' => '$' . number_format($attraction?->price ?? 0, 2),
            'attraction_duration' => \App\Support\DurationLabel::make($attraction?->duration, $attraction?->duration_unit),

            'location_name' => $location?->name ?? '',
            'location_address' => $locationAddress,
            'location_phone' => $location?->phone ?? '',
            'location_email' => $location?->email ?? '',

            'company_name' => $company?->company_name ?? '',
            'company_email' => $company?->email ?? '',
            'company_phone' => $company?->phone ?? '',
            'company_address' => $company?->address ?? '',

            'qr_code' => $qrCodeHtml,
            'qr_code_url' => $purchase->qrcode_path ? Storage::url($purchase->qrcode_path) : '',

            'current_date' => now()->format('F j, Y'),
            'current_year' => (string) now()->year,
            'current_time' => now()->format('g:i A'),
        ];
    }

    protected function buildPaymentVariables(Payment $payment): array
    {
        $payable = $payment->payable;
        $location = null;
        $company = null;
        $customerName = 'Customer';

        if ($payable instanceof Booking) {
            $location = $payable->location;
            $company = $location?->company;
            $customerName = $payable->customer
                ? trim($payable->customer->first_name . ' ' . $payable->customer->last_name)
                : ($payable->guest_name ?? 'Guest');
        } elseif ($payable instanceof \App\Models\AttractionPurchase) {
            $location = $payable->location ?? $payable->attraction?->location;
            $company = $location?->company;
            $customerName = $payable->customer
                ? trim($payable->customer->first_name . ' ' . $payable->customer->last_name)
                : ($payable->guest_name ?? 'Guest');
        } elseif ($payable instanceof \App\Models\EventPurchase) {
            $location = $payable->location;
            $company = $location?->company;
            $customerName = $payable->customer
                ? trim($payable->customer->first_name . ' ' . $payable->customer->last_name)
                : ($payable->guest_name ?? 'Guest');
        }

        return array_merge($this->buildCommonVariables($location, $company), [
            'payment_id' => (string) $payment->id,
            'payment_amount' => '$' . number_format($payment->amount ?? 0, 2),
            'payment_method' => ucfirst($payment->method ?? ''),
            'payment_status' => ucfirst($payment->status ?? ''),
            'payment_date' => $payment->created_at?->format('F j, Y g:i A') ?? '',
            'payment_transaction_id' => $payment->transaction_id ?? '',
            'payment_reference' => $payable?->reference_number ?? '',
            'customer_name' => $customerName,
            'payable_type' => class_basename($payment->payable_type ?? ''),
            'payable_id' => (string) ($payment->payable_id ?? ''),
        ]);
    }

    public function purchaseDiscountText(AttractionPurchase $purchase): string
    {
        $amount = round((float) ($purchase->discount_amount ?? 0), 2);
        if ($amount <= 0) {
            return 'None';
        }

        $names = collect((array) ($purchase->applied_discounts ?? []))
            ->filter(fn ($entry) => is_array($entry))
            ->map(fn (array $entry) => ($entry['source'] ?? null) === 'gift_card' || ! empty($entry['gift_card_id'])
                ? 'Gift card'
                : trim((string) ($entry['discount_name'] ?? $entry['name'] ?? '')))
            ->filter()
            ->unique()
            ->implode(', ');

        return '-$' . number_format($amount, 2) . ($names !== '' ? " ({$names})" : '');
    }

    public const HTML_VARIABLES = ['waiver_section', 'qr_code', 'addons_list', 'location_breakdown_rows', 'category_breakdown_rows', 'receipts_location_table', 'unclassified_receipts_row', 'category_sales_rows', 'party_section', 'booking_fee_note', 'purchase_booking_fee_note', 'event_booking_fee_note'];

    public function bookingFeeNote(float $fee, float $paidWithFee, ?float $orderTotal = null): string
    {
        if ($fee <= 0) {
            return '';
        }

        $line = fn (string $label, float $value): string => '<div style="clear: both; padding-top: 6px; font-size: 13px; color: #6b7280;">'
            . $label . '<span style="color: #111827; float: right;">$' . number_format($value, 2) . '</span></div>';

        return $line('Booking fee', $fee)
            . ($orderTotal !== null ? $line('Total with booking fee', round($orderTotal + $fee, 2)) : '')
            . $line('Amount paid (incl. booking fee)', $paidWithFee);
    }

    public static function waiverLine(string $link): string
    {
        return 'To save time at check-in, please complete your waiver before you arrive: ' . $link;
    }

    public function replaceVariables(string $content, array $variables): string
    {
        return TemplatePlaceholders::fill($content, $variables);
    }

    public function renderBody(string $content, array $variables): string
    {
        return TemplatePlaceholders::fill($content, $variables, true, self::HTML_VARIABLES);
    }

    public function generateHtmlEmail(string $body): string
    {
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body>
    {$body}
</body>
</html>
HTML;
    }

    public function sendEmail(string $to, string $subject, string $htmlBody, array $variables, array $attachments = [], bool $transactional = false, array $headers = []): void
    {
        $useGmailApi = GmailApiService::enabled();

        if ($useGmailApi) {
            $this->gmailService ??= new GmailApiService();
            $send = $transactional ? 'sendTransactional' : 'sendEmail';
            $this->gmailService->{$send}(
                $to,
                $subject,
                $htmlBody,
                $variables['company_name'] ?? 'Zap Zone',
                $attachments,
                $headers
            );
        } else {
            \Illuminate\Support\Facades\Mail::html($htmlBody, function ($message) use ($to, $subject, $variables, $attachments) {
                $message->to($to)
                    ->subject($subject)
                    ->from(config('mail.from.address'), $variables['company_name'] ?? config('mail.from.name'));

                self::attachParts($message, $attachments);
            });
        }
    }

    public static function attachParts($message, array $attachments): void
    {
        foreach ($attachments as $attachment) {
            if (isset($attachment['data'], $attachment['content_id'])) {
                $message->getSymfonyMessage()->addPart(
                    (new \Symfony\Component\Mime\Part\DataPart(
                        base64_decode($attachment['data']),
                        $attachment['filename'] ?? 'image.jpg',
                        $attachment['mime_type'] ?? 'image/jpeg'
                    ))->asInline()->setContentId($attachment['content_id'])
                );
            } elseif (isset($attachment['data'])) {
                $message->attachData(
                    base64_decode($attachment['data']),
                    $attachment['filename'] ?? 'attachment',
                    ['mime' => $attachment['mime_type'] ?? 'application/octet-stream']
                );
            } elseif (isset($attachment['path']) && file_exists($attachment['path'])) {
                $message->attach($attachment['path'], [
                    'as' => $attachment['filename'] ?? basename($attachment['path']),
                    'mime' => $attachment['mime_type'] ?? null,
                ]);
            }
        }
    }

    public static function inlineQrId(string $kind, int|string $id): string
    {
        return $kind . '-qr-' . $id . '@zapzone';
    }

    public static function storedQrFile(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $fullPath = storage_path('app/public/' . $path);

        return is_file($fullPath) ? $fullPath : null;
    }

    public static function qrParts(string $base64Png, string $contentId, string $filename): array
    {
        return [
            ['data' => $base64Png, 'filename' => $filename, 'mime_type' => 'image/png', 'content_id' => $contentId],
            ['data' => $base64Png, 'filename' => $filename, 'mime_type' => 'image/png'],
        ];
    }

    protected function buildAttachments($entity, string $type, bool $includeQrCode = true, ?string $html = null): array
    {
        $attachments = [];

        if ($type === 'booking' && $includeQrCode && ($qrFile = self::storedQrFile($entity->qr_code_path)) !== null) {
            $contentId = self::inlineQrId('booking', $entity->id);
            $parts = self::qrParts(base64_encode(file_get_contents($qrFile)), $contentId, 'booking-qrcode.png');

            if ($html !== null && ! str_contains($html, 'cid:' . $contentId)) {
                $parts = array_values(array_filter($parts, fn (array $part) => ! isset($part['content_id'])));
            }

            array_push($attachments, ...$parts);
        }

        if ($type === 'purchase' && $includeQrCode && $entity->qrcode_path) {
            $fullPath = storage_path('app/public/' . $entity->qrcode_path);
            if (file_exists($fullPath)) {
                $attachments[] = [
                    'data' => base64_encode(file_get_contents($fullPath)),
                    'filename' => 'purchase-qrcode.png',
                    'mime_type' => 'image/png',
                ];
            }
        }

        if ($type === 'booking' && $entity->package && $entity->package->invitation_file) {
            $invitationFile = $entity->package->invitation_file;
            if (!str_starts_with($invitationFile, 'data:') && !str_starts_with($invitationFile, 'http')) {
                $storagePath = \App\Models\Package::storedInvitationPath($invitationFile);
                if ($storagePath !== null) {
                    $attachments[] = [
                        'data' => base64_encode(file_get_contents($storagePath)),
                        'filename' => 'invitation.' . pathinfo($storagePath, PATHINFO_EXTENSION),
                        'mime_type' => mime_content_type($storagePath),
                    ];
                }
            }
        }

        return $attachments;
    }

    protected function sendDefaultBookingNotification(Booking $booking, string $triggerType = 'booking_confirmed'): void
    {
        $customerEmail = $booking->customer?->email ?? $booking->guest_email;

        if (!$customerEmail) {
            Log::info('No customer email for booking, skipping default notification', [
                'booking_id' => $booking->id,
            ]);
            return;
        }

        try {
            $variables = $this->buildVariables($booking, 'booking', true);

            $companyId = $booking->location?->company_id;
            $defaultNotification = null;

            if ($companyId) {
                $defaultNotification = EmailNotification::findDefault(
                    $companyId,
                    EmailNotification::DEFAULT_BOOKING_CONFIRMATION_CUSTOMER
                );
            }

            if ($defaultNotification?->excludesEmail($customerEmail)) {
                return;
            }

            if ($defaultNotification && $defaultNotification->is_active) {
                $subject = $this->replaceVariables($defaultNotification->getEffectiveSubject(), $variables);
                $body = $this->renderBody($this->withBookingFeeNote($this->withPartySection($defaultNotification->getEffectiveBody(), $variables), $variables, 'booking'), $variables);

                $this->createDefaultLog($defaultNotification, $customerEmail, $booking);
            } else {
                $subject = "Booking Confirmation - {$variables['booking_reference']}";
                $body = $this->renderBody($this->withBookingFeeNote($this->withPartySection($this->getDefaultBookingEmailBody(), $variables), $variables, 'booking'), $variables);
            }

            $htmlBody = $this->generateHtmlEmail($body);

            $attachments = $this->buildAttachments($booking, 'booking', true, $htmlBody);

            $this->sendEmail($customerEmail, $subject, $htmlBody, $variables, $attachments, true);

            Log::info('Default booking notification sent', [
                'booking_id' => $booking->id,
                'recipient' => $customerEmail,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send default booking notification', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function sendDefaultPurchaseNotification(AttractionPurchase $purchase, string $triggerType = 'purchase_confirmed'): void
    {
        $customerEmail = $purchase->customer?->email ?? $purchase->guest_email;

        if (!$customerEmail) {
            Log::info('No customer email for purchase, skipping default notification', [
                'purchase_id' => $purchase->id,
            ]);
            return;
        }

        try {
            $variables = $this->buildVariables($purchase, 'purchase', true);

            $companyId = $purchase->attraction?->location?->company_id;
            $defaultNotification = null;

            if ($companyId) {
                $defaultNotification = EmailNotification::findDefault(
                    $companyId,
                    EmailNotification::DEFAULT_PURCHASE_CONFIRMATION_CUSTOMER
                );
            }

            if ($defaultNotification?->excludesEmail($customerEmail)) {
                return;
            }

            if ($defaultNotification && $defaultNotification->is_active) {
                $subject = $this->replaceVariables($defaultNotification->getEffectiveSubject(), $variables);
                $body = $this->renderBody($this->withBookingFeeNote($defaultNotification->getEffectiveBody(), $variables, 'purchase'), $variables);

                $this->createDefaultLog($defaultNotification, $customerEmail, $purchase);
            } else {
                $subject = "Purchase Confirmation - {$variables['attraction_name']}";
                $body = $this->renderBody($this->withBookingFeeNote($this->getDefaultPurchaseEmailBody(), $variables, 'purchase'), $variables);
            }

            $htmlBody = $this->generateHtmlEmail($body);

            $attachments = $this->buildAttachments($purchase, 'purchase', true);

            $this->sendEmail($customerEmail, $subject, $htmlBody, $variables, $attachments, true);

            Log::info('Default purchase notification sent', [
                'purchase_id' => $purchase->id,
                'recipient' => $customerEmail,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send default purchase notification', [
                'purchase_id' => $purchase->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function createDefaultLog(EmailNotification $notification, string $recipientEmail, $entity): void
    {
        try {
            EmailNotificationLog::create([
                'email_notification_id' => $notification->id,
                'recipient_email' => $recipientEmail,
                'recipient_type' => 'customer',
                'notifiable_type' => get_class($entity),
                'notifiable_id' => $entity->id,
                'status' => EmailNotificationLog::STATUS_SENT,
                'sent_at' => now(),
            ]);
        } catch (\Exception $e) {
            Log::warning('Failed to create default notification log', [
                'notification_id' => $notification->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function getDefaultBookingEmailBody(): string
    {
        return <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
    <h1 style="color: #333;">Booking Confirmation</h1>

    <p>Dear {{customer_name}},</p>

    <p>Thank you for your booking! Here are your booking details:</p>

    <div style="background: #f9f9f9; padding: 20px; border-radius: 8px; margin: 20px 0;">
        <h3 style="margin-top: 0;">Booking Details</h3>
        <p><strong>Reference:</strong> {{booking_reference}}</p>
        <p><strong>Package:</strong> {{package_name}}</p>
        <p><strong>Date:</strong> {{booking_date}}</p>
        <p><strong>Time:</strong> {{booking_time}}</p>
        <p><strong>Participants:</strong> {{booking_participants}}</p>
        <p><strong>Room:</strong> {{room_name}}</p>
        <p><strong>Total:</strong> {{booking_total}}</p>
    </div>

    <div style="background: #f0f8ff; padding: 20px; border-radius: 8px; margin: 20px 0;">
        <h3 style="margin-top: 0;">Location</h3>
        <p><strong>{{location_name}}</strong></p>
        <p>{{location_address}}</p>
        <p>Phone: {{location_phone}}</p>
    </div>

    <div style="text-align: center; margin: 30px 0;">
        {{qr_code}}
        <p style="color: #666; font-size: 12px;">Show this QR code at check-in</p>
    </div>

    {{party_section}}

    <p>If you have any questions, please contact us at {{location_email}} or {{location_phone}}.</p>

    <p>We look forward to seeing you!</p>

    <p>Best regards,<br>{{company_name}} Team</p>

    <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">
    <p style="color: #999; font-size: 12px;">© {{current_year}} {{company_name}}. All rights reserved.</p>
</div>
HTML;
    }

    protected function getDefaultPurchaseEmailBody(): string
    {
        return <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
    <h1 style="color: #333;">Purchase Confirmation</h1>

    <p>Dear {{customer_name}},</p>

    <p>Thank you for your purchase! Here are your purchase details:</p>

    <div style="background: #f9f9f9; padding: 20px; border-radius: 8px; margin: 20px 0;">
        <h3 style="margin-top: 0;">Purchase Details</h3>
        <p><strong>Attraction:</strong> {{attraction_name}}</p>
        <p><strong>Quantity:</strong> {{purchase_quantity}}</p>
        <p><strong>Unit Price:</strong> {{purchase_unit_price}}</p>
        <p><strong>Discount:</strong> {{purchase_discount}}</p>
        <p><strong>Total:</strong> {{purchase_total}}</p>
        <p><strong>Visit Date:</strong> {{purchase_visit_date}} {{purchase_visit_time}}</p>
    </div>

    <div style="background: #f0f8ff; padding: 20px; border-radius: 8px; margin: 20px 0;">
        <h3 style="margin-top: 0;">Location</h3>
        <p><strong>{{location_name}}</strong></p>
        <p>{{location_address}}</p>
        <p>Phone: {{location_phone}}</p>
    </div>

    <div style="text-align: center; margin: 30px 0;">
        {{qr_code}}
        <p style="color: #666; font-size: 12px;">Show this QR code when you arrive</p>
    </div>

    <p>If you have any questions, please contact us at {{location_email}} or {{location_phone}}.</p>

    <p>Enjoy your experience!</p>

    <p>Best regards,<br>{{company_name}} Team</p>

    <hr style="margin: 30px 0; border: none; border-top: 1px solid #eee;">
    <p style="color: #999; font-size: 12px;">© {{current_year}} {{company_name}}. All rights reserved.</p>
</div>
HTML;
    }

    public static function getAvailableVariables(): array
    {
        return [
            'booking' => [
                'Customer' => [
                    'customer_name' => 'Full customer name',
                    'customer_first_name' => 'Customer first name',
                    'customer_last_name' => 'Customer last name',
                    'customer_email' => 'Customer email',
                    'customer_phone' => 'Customer phone',
                ],
                'Booking' => [
                    'booking_id' => 'Booking ID',
                    'booking_reference' => 'Booking reference number',
                    'booking_date' => 'Booking date (formatted)',
                    'booking_time' => 'Booking time',
                    'booking_status' => 'Booking status',
                    'booking_participants' => 'Number of participants',
                    'booking_total' => 'Total amount',
                    'booking_amount_paid' => 'Amount paid',
                    'booking_balance' => 'Remaining balance',
                    'booking_fee' => 'Booking fee charged on booking-site card payments',
                    'booking_paid_with_fee' => 'Amount paid including the booking fee',
                    'booking_fee_note' => 'Booking fee and amount-paid lines (blank when there is no booking fee)',
                    'booking_payment_status' => 'Payment status',
                    'booking_payment_method' => 'Payment method',
                    'booking_notes' => 'Booking notes',
                    'booking_created_at' => 'Booking creation date/time',
                ],
                'Package' => [
                    'package_name' => 'Package name',
                    'package_description' => 'Package description',
                    'package_duration' => 'Package duration',
                    'package_price' => 'Package price',
                    'package_min_participants' => 'Minimum participants',
                    'package_max_participants' => 'Maximum participants',
                    'booking_kind' => 'What was booked: "party", or "escape room game" for escape rooms',
                    'booking_kind_title' => 'Same, starting with a capital: "Party" or "Escape room game"',
                ],
                'Room' => [
                    'room_name' => 'Room name',
                    'room_description' => 'Room description',
                ],
                'Add-ons' => [
                    'addons_list' => 'List of add-ons with prices',
                    'addons_total' => 'Total add-ons amount',
                ],
                'QR Code' => [
                    'qr_code' => 'QR code image HTML',
                    'qr_code_url' => 'QR code image URL',
                ],
                'Waiver' => [
                    'waiver_section' => 'Box with a Complete Your Waiver button; empty when no waiver applies',
                    'party_section' => 'Box with a Manage party invitations and waivers button; empty unless the package sends party invitations and waivers',
                    'party_link' => 'Link to the party organizer page (opens without signing in); empty unless the package sends party invitations and waivers',
                    'party_line' => 'One plain-text sentence with the party organizer link, for text messages',
                    'waiver_link' => 'Link to sign the waiver; empty when no waiver applies',
                    'waiver_line' => 'One sentence with the waiver link, handy for plain text; empty when no waiver applies',
                    'escape_room_checkin_link' => 'Escape rooms only: link each player uses to sign and join the game',
                ],
            ],
            'purchase' => [
                'Customer' => [
                    'customer_name' => 'Full customer name',
                    'customer_first_name' => 'Customer first name',
                    'customer_last_name' => 'Customer last name',
                    'customer_email' => 'Customer email',
                    'customer_phone' => 'Customer phone',
                ],
                'Purchase' => [
                    'purchase_id' => 'Purchase ID',
                    'purchase_reference' => 'Purchase reference number',
                    'purchase_date' => 'Purchase date (formatted)',
                    'purchase_visit_date' => 'Visit date with its weekday',
                    'purchase_visit_time' => 'Visit time, if one was booked',
                    'purchase_discount' => 'Discount amount with the names of the specials or codes used, or None',
                    'purchase_status' => 'Purchase status',
                    'purchase_quantity' => 'Quantity purchased',
                    'purchase_unit_price' => 'Unit price',
                    'purchase_total' => 'Total amount',
                    'purchase_amount_paid' => 'Amount paid',
                    'purchase_balance' => 'Remaining balance',
                    'purchase_booking_fee' => 'Booking fee charged on booking-site card payments',
                    'purchase_paid_with_fee' => 'Amount paid including the booking fee',
                    'purchase_booking_fee_note' => 'Booking fee and amount-paid lines (blank when there is no booking fee)',
                    'purchase_payment_method' => 'Payment method',
                    'purchase_notes' => 'Purchase notes',
                    'purchase_created_at' => 'Purchase creation date/time',
                ],
                'Attraction' => [
                    'attraction_name' => 'Attraction name',
                    'attraction_description' => 'Attraction description',
                    'attraction_price' => 'Attraction price',
                    'attraction_duration' => 'Attraction duration',
                ],
                'QR Code' => [
                    'qr_code' => 'QR code image HTML',
                    'qr_code_url' => 'QR code image URL',
                ],
                'Waiver' => [
                    'waiver_section' => 'Box with a Complete Your Waiver button; empty when no waiver applies',
                    'waiver_link' => 'Link to sign the waiver; empty when no waiver applies',
                    'waiver_line' => 'One sentence with the waiver link, handy for plain text; empty when no waiver applies',
                ],
            ],
            'event' => [
                'Event' => [
                    'event_name' => 'Event name',
                    'event_date' => 'Event date, e.g. October 31, 2026',
                    'event_time' => 'Event start time, e.g. 7:00 PM',
                    'event_reference' => 'Ticket order reference',
                    'event_quantity' => 'Number of tickets',
                    'event_status' => 'Order status, e.g. Confirmed',
                    'event_total' => 'Order total',
                    'event_amount_paid' => 'Amount paid',
                    'event_balance' => 'Remaining balance',
                    'event_booking_fee' => 'Booking fee charged on booking-site card payments',
                    'event_paid_with_fee' => 'Amount paid including the booking fee',
                    'event_booking_fee_note' => 'Booking fee and amount-paid lines (blank when there is no booking fee)',
                    'event_notes' => 'Notes on the order',
                    'event_created_at' => 'When the order was placed',
                ],
                'Customer' => [
                    'customer_name' => 'Full customer name',
                    'customer_first_name' => 'Customer first name',
                    'customer_last_name' => 'Customer last name',
                    'customer_email' => 'Customer email',
                    'customer_phone' => 'Customer phone',
                ],
                'Waiver' => [
                    'waiver_section' => 'Box with a Complete Your Waiver button; empty when no waiver applies',
                    'waiver_link' => 'Link to sign the waiver; empty when no waiver applies',
                    'waiver_line' => 'One sentence with the waiver link, handy for plain text; empty when no waiver applies',
                ],
            ],
            'waiver' => [
                'Waiver' => [
                    'waiver_link' => 'Link to sign or view the waiver',
                    'waiver_reference' => 'Waiver reference number',
                    'waiver_status' => 'Waiver status, e.g. Signed',
                    'waiver_date' => 'Visit date the waiver covers',
                    'waiver_title' => 'Waiver title',
                    'activity_name' => 'What it is for: the package, event or escape room',
                    'escape_room_name' => 'Escape room name (escape-room waivers only)',
                    'escape_room_time' => 'Escape room game time (escape-room waivers only)',
                    'business_legal_name' => 'Business name on the waiver',
                ],
                'Customer' => [
                    'customer_name' => 'Full customer name',
                    'customer_first_name' => 'Customer first name',
                    'customer_last_name' => 'Customer last name',
                    'customer_email' => 'Customer email',
                    'customer_phone' => 'Customer phone',
                ],
            ],
            'concern' => [
                'Request' => [
                    'concern_kind' => 'What they asked for: Schedule help, Call to book or Unfinished checkout',
                    'concern_message' => 'Their message',
                    'item_name' => 'What they were looking at, e.g. a package name',
                    'preferred_date' => 'Date they asked for',
                    'preferred_time' => 'Time they asked for',
                    'what_they_wanted' => 'Summary of what they wanted',
                    'step_reached' => 'How far they got in checkout',
                ],
                'Customer' => [
                    'customer_name' => 'Name they gave',
                    'customer_email' => 'Email they gave',
                    'customer_phone' => 'Phone they gave',
                ],
            ],
            'payment' => [
                'Payment' => [
                    'payment_id' => 'Payment ID',
                    'payment_amount' => 'Payment amount',
                    'payment_method' => 'Payment method',
                    'payment_status' => 'Payment status',
                    'payment_date' => 'Payment date/time',
                    'payment_transaction_id' => 'Transaction ID',
                    'payment_reference' => 'Related booking/purchase reference',
                    'customer_name' => 'Customer name',
                    'payable_type' => 'Payment type (Booking/Purchase)',
                    'payable_id' => 'Related booking/purchase ID',
                ],
            ],
            'report' => [
                'Report' => [
                    'report_date' => 'Business day the report covers (formatted)',
                    'report_scope' => 'Scope label (e.g. All Locations)',
                    'generated_at' => 'Date/time the report was generated',
                    'total_locations' => 'Number of locations included',
                    'items_sold' => 'Total quantity sold across all segments',
                ],
                'Financials' => [
                    'gross_sales' => 'Gross sales (before discounts)',
                    'discount_total' => 'Total discounts applied',
                    'net_sales' => 'Net sales (after discounts)',
                    'tax_total' => 'Total tax collected',
                    'fee_total' => 'Total non-tax fees',
                    'total_billed' => 'Total amount billed',
                    'total_collected' => 'Total amount collected today',
                    'balance_due' => 'Outstanding balance due',
                    'collected_card' => 'Online revenue plus unclassified receipts posted today, so card + cash = total',
                    'collected_cash' => 'In-store collected today (same as in_store_collected)',
                ],
                'Daily receipts' => [
                    'online_revenue' => 'Online payments posted today, less online refunds posted today',
                    'in_store_collected' => 'Cash and venue-terminal payments recorded today, less in-store refunds posted today',
                    'unclassified_receipts' => 'Payments and refunds posted today whose collection channel still needs checking',
                    'receipts_total' => 'All payments posted today, less all refunds posted today',
                    'unclassified_receipts_row' => 'HTML summary row for unclassified receipts (empty when there are none)',
                    'receipts_location_table' => 'HTML table: online and in-store receipts per location',
                ],
                'Breakdown' => [
                    'location_breakdown_rows' => 'HTML table rows: per-location breakdown',
                    'category_breakdown_rows' => 'HTML table rows: per-category breakdown',
                    'category_sales_rows' => 'HTML table rows: per-category gross sales and total billed',
                ],
            ],
            'visit_completed' => [
                'Guest' => [
                    'customer_name' => 'Guest full name',
                    'customer_first_name' => 'Guest first name',
                    'customer_email' => 'Guest email',
                ],
                'Visit' => [
                    'activity_name' => 'What they did: the package, escape room or event name',
                    'visit_date' => 'Visit date',
                    'visit_time' => 'Visit start time',
                    'visit_when' => 'Date and time together, e.g. "October 3, 2026 at 2:00 PM"',
                    'booking_reference' => 'Booking or purchase reference (blank for escape-room games, which are emailed from the game screen)',
                ],
                'Escape room result' => [
                    'game_result_section' => 'Styled result box; empty when the visit was not an escape-room game',
                    'escape_result' => 'Result sentence, e.g. "Your group escaped in 47:12!"',
                    'completion_time' => 'Finish time, e.g. 47:12, or "Did not escape"',
                    'room_name' => 'Escape room name (empty for other visits)',
                ],
                'Group photo' => [
                    'group_photo_section' => 'The group photo with a download button; empty when there is no photo',
                    'photo_link' => 'Link to view and download the photos',
                    'photos_line' => 'Sentence saying the photos are in this email',
                    'expires_on' => 'Date the photo link stops working',
                ],
                'Return-visit offer' => [
                    'promo_section' => 'Styled coupon box with the chosen promo code; empty when no code is chosen, it cannot be used, or the guest unsubscribed. Added automatically if you leave it out',
                    'promo_code' => 'The promo code. A paragraph that uses it is left out when there is no code',
                    'promo_offer' => 'What it is worth, e.g. "20% off"',
                    'promo_description' => 'The promo code description',
                    'promo_terms' => 'Where it works, e.g. "Valid on Laser Tag at Brighton only."; empty when it works everywhere',
                    'promo_expires' => '"Valid until ..." or empty',
                    'opt_out_link' => 'Unsubscribe link for offers (added automatically when the email carries a code)',
                ],
            ],
            'visit_followup' => [
                'Guest' => [
                    'customer_name' => 'Guest full name',
                    'customer_first_name' => 'Guest first name',
                ],
                'Visit' => [
                    'activity_name' => 'What they did: the package, escape room or event name',
                    'visit_date' => 'Visit date',
                    'visit_time' => 'Visit start time',
                    'visit_when' => 'Date and time together, e.g. "October 3, 2026 at 2:00 PM"',
                ],
                'Rating and review' => [
                    'rating_section' => 'Five tappable stars that record the guest rating',
                    'rating_link' => 'Link to the rating page',
                    'review_section' => 'A "Leave a review" button; empty when there is no review link',
                    'review_link' => 'The public review link set on this email, or else on the location',
                    'opt_out_link' => 'Unsubscribe link (added automatically if you leave it out)',
                ],
            ],
            'common' => [
                'Location' => [
                    'location_name' => 'Location name',
                    'location_address' => 'Full location address',
                    'location_phone' => 'Location phone',
                    'location_email' => 'Location email',
                ],
                'Company' => [
                    'company_name' => 'Company name',
                    'company_email' => 'Company email',
                    'company_phone' => 'Company phone',
                    'company_address' => 'Company address',
                ],
                'Date/Time' => [
                    'current_date' => 'Current date (formatted)',
                    'current_time' => 'Current time',
                    'current_year' => 'Current year',
                ],
            ],
        ];
    }
}
