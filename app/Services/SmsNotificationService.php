<?php

namespace App\Services;

use App\Models\AttractionPurchase;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EventPurchase;
use App\Models\TicketOrder;
use App\Models\Payment;
use App\Models\SmsNotification;
use App\Models\SmsNotificationLog;
use App\Models\User;
use App\Models\Waiver;
use App\Support\BookingFee;
use Database\Seeders\DefaultSmsNotificationSeeder;
use Illuminate\Support\Facades\Log;

class SmsNotificationService
{
    protected SmsService $smsService;
    protected EmailNotificationService $variableSource;

    public function __construct()
    {
        $this->smsService = new SmsService();
        // Reuse the proven merge-variable builders from the email engine so
        // email and SMS always resolve the same {{fields}} identically.
        $this->variableSource = new EmailNotificationService();
    }

    public function triggerBookingNotification(Booking $booking, string $triggerType): void
    {
        if (!$this->enabled()) {
            return;
        }

        $booking->loadMissing(['customer', 'package', 'location.company', 'room', 'addOns']);
        $this->ensureDefaultsSeeded($booking->location?->company);

        $notifications = SmsNotification::findForBooking($booking, $triggerType);
        if ($notifications->isEmpty() && $triggerType === 'booking_created') {
            $notifications = SmsNotification::findForBooking($booking, SmsNotification::TRIGGER_BOOKING_CONFIRMED);
        }

        foreach ($notifications as $notification) {
            $this->send($notification, $booking, 'booking');
        }
    }

    public function triggerPurchaseNotification(AttractionPurchase $purchase, string $triggerType): void
    {
        if (!$this->enabled()) {
            return;
        }

        $purchase->loadMissing(['customer', 'attraction.location.company']);
        $this->ensureDefaultsSeeded($purchase->attraction?->location?->company);

        $notifications = SmsNotification::findForPurchase($purchase, $triggerType);
        if ($notifications->isEmpty() && $triggerType === 'purchase_created') {
            $notifications = SmsNotification::findForPurchase($purchase, SmsNotification::TRIGGER_PURCHASE_CONFIRMED);
        }

        foreach ($notifications as $notification) {
            $this->send($notification, $purchase, 'purchase');
        }
    }

    public function triggerCheckoutConcernNotification(\App\Models\CheckoutConcern $concern, string $triggerType): void
    {
        if (!$this->enabled()) {
            return;
        }

        $concern->loadMissing(['location.company']);
        $this->ensureDefaultsSeeded($concern->location?->company);

        $notifications = SmsNotification::findForConcern($concern, $triggerType);

        foreach ($notifications as $notification) {
            if ($concern->kind === \App\Models\CheckoutConcern::KIND_ABANDONED_CHECKOUT) {
                $notification->recipient_types = array_values(array_diff(
                    $notification->recipient_types ?? [],
                    [SmsNotification::RECIPIENT_CUSTOMER]
                ));
            }

            $this->send($notification, $concern, 'concern');
        }
    }

    public function triggerOrderNotification(TicketOrder $order): void
    {
        if (!$this->enabled()) {
            return;
        }

        $phone = $order->customer_phone;

        if (!$phone) {
            return;
        }

        $order->loadMissing(['location.company', 'customer']);

        $companyId = $order->location?->company_id;

        if (!$companyId) {
            return;
        }

        $this->ensureDefaultsSeeded($order->location?->company);

        $configured = SmsNotification::active()
            ->forTrigger(SmsNotification::TRIGGER_PURCHASE_CONFIRMED)
            ->where('company_id', $companyId)
            ->get()
            ->contains(fn ($notification) => in_array(SmsNotification::RECIPIENT_CUSTOMER, $notification->recipient_types ?? [], true));

        if (!$configured) {
            return;
        }

        $contactEmail = $order->customer?->email ?? $order->guest_email;
        $contact = $contactEmail
            ? Contact::where('company_id', $companyId)->where('email', $contactEmail)->first()
            : null;

        if (!$contact || $contact->sms_consent !== true) {
            return;
        }

        $venue = $order->location?->name ? ' at ' . $order->location->name : '';
        $items = $order->item_count . ' ' . ($order->item_count === 1 ? 'item' : 'items');
        $tickets = $order->ticket_count . ' ' . ($order->ticket_count === 1 ? 'ticket' : 'tickets');
        $body = "ZapZone order {$order->reference_number}{$venue}: {$items}, {$tickets}, $"
            . number_format((float) $order->total_amount + BookingFee::netForPayable(Payment::TYPE_TICKET_ORDER, $order->id), 2)
            . '. Show this reference when you arrive.';

        try {
            app(SmsService::class)->sendSms($phone, $body);
        } catch (\Throwable $e) {
            Log::warning('Order SMS failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function triggerEventNotification(EventPurchase $purchase, string $triggerType): void
    {
        if (!$this->enabled()) {
            return;
        }

        $purchase->loadMissing(['customer', 'event', 'location.company']);
        $this->ensureDefaultsSeeded($purchase->location?->company);

        $notifications = SmsNotification::findForEvent($purchase, $triggerType);
        if ($notifications->isEmpty() && $triggerType === 'event_created') {
            $notifications = SmsNotification::findForEvent($purchase, SmsNotification::TRIGGER_EVENT_CONFIRMED);
        }

        foreach ($notifications as $notification) {
            $this->send($notification, $purchase, 'event');
        }
    }

    public function triggerWaiverNotification(Waiver $waiver, string $triggerType): int
    {
        if (!$this->enabled()) {
            return 0;
        }

        $waiver->loadMissing(['customer', 'location.company', 'company', 'booking', 'event', 'template']);
        $this->ensureDefaultsSeeded($waiver->company ?? $waiver->location?->company);

        $notifications = SmsNotification::findForWaiver($waiver, $triggerType);

        $sent = 0;

        foreach ($notifications as $notification) {
            $sent += $this->send($notification, $waiver, 'waiver');
        }

        return $sent;
    }

    public function triggerPaymentNotification(Payment $payment, string $triggerType): void
    {
        if (!$this->enabled()) {
            return;
        }

        $payment->loadMissing(['payable']);

        $company = null;
        if ($payment->payable instanceof Booking) {
            $payment->payable->loadMissing('location.company');
            $company = $payment->payable->location?->company;
        } elseif ($payment->payable instanceof AttractionPurchase) {
            $payment->payable->loadMissing('attraction.location.company');
            $company = $payment->payable->attraction?->location?->company;
        } elseif ($payment->payable instanceof EventPurchase) {
            $payment->payable->loadMissing('location.company');
            $company = $payment->payable->location?->company;
        }
        $this->ensureDefaultsSeeded($company);

        foreach (SmsNotification::findForPayment($payment, $triggerType) as $notification) {
            $this->send($notification, $payment, 'payment');
        }
    }

    protected function enabled(): bool
    {
        return SmsService::isConfigured();
    }

    protected function ensureDefaultsSeeded(?Company $company): void
    {
        if (!$company) {
            return;
        }

        $hasDefaults = SmsNotification::where('company_id', $company->id)
            ->where('is_default', true)
            ->exists();

        if (!$hasDefaults) {
            try {
                DefaultSmsNotificationSeeder::seedForCompany($company);
            } catch (\Exception $e) {
                Log::warning('Failed to auto-seed SMS defaults', [
                    'company_id' => $company->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function send(SmsNotification $notification, $entity, string $type, ?string $overrideRecipient = null): int
    {
        $recipients = $overrideRecipient
            ? [['phone' => $overrideRecipient, 'type' => 'custom']]
            : $this->getRecipients($notification, $entity, $type);

        if (empty($recipients)) {
            return 0;
        }

        $variables = $this->variableSource->buildVariables($entity, $type, false);

        if ($type === 'purchase' && $entity instanceof AttractionPurchase) {
            $purchaseFee = BookingFee::netForPayable(Payment::TYPE_ATTRACTION_PURCHASE, $entity->id);

            if ($purchaseFee > 0) {
                $variables['purchase_total'] = '$' . number_format((float) $entity->total_amount + $purchaseFee, 2);
            }
        }

        $message = $this->toPlainText($this->replaceVariables($notification->getEffectiveBody(), $variables));
        $othersMessage = ($variables['party_link'] ?? '') === ''
            ? $message
            : $this->toPlainText($this->replaceVariables($notification->getEffectiveBody(), array_merge($variables, ['party_link' => '', 'party_line' => '', 'party_section' => ''])));

        if ($message === '' && $othersMessage === '') {
            return 0;
        }

        $sent = 0;

        foreach ($recipients as $recipient) {
            $text = $recipient['type'] === 'customer' ? $message : $othersMessage;

            if ($text === '') {
                continue;
            }

            $segments = SmsNotification::segmentCount($text);
            $log = null;
            try {
                $log = $entity->exists ? SmsNotificationLog::create([
                    'sms_notification_id' => $notification->id,
                    'recipient_phone' => $recipient['phone'],
                    'recipient_type' => $recipient['type'],
                    'notifiable_type' => get_class($entity),
                    'notifiable_id' => $entity->id,
                    'status' => SmsNotificationLog::STATUS_PENDING,
                    'segments' => $segments,
                ]) : null;

                $sid = $this->smsService->sendSms($recipient['phone'], $text);
                $log?->markAsSent($sid, $segments);

                if ($recipient['type'] === 'customer') {
                    $sent++;
                }
            } catch (\Throwable $e) {
                if ($log) {
                    $log->markAsFailed($e->getMessage());
                }
                Log::error('Failed to send SMS notification', [
                    'sms_notification_id' => $notification->id,
                    'recipient' => $recipient['phone'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    protected function getRecipients(SmsNotification $notification, $entity, string $type): array
    {
        $recipients = [];

        foreach (($notification->recipient_types ?? []) as $recipientType) {
            switch ($recipientType) {
                case SmsNotification::RECIPIENT_CUSTOMER:
                    $phone = $this->getCustomerPhone($entity, $type);
                    if ($phone) {
                        $recipients[] = ['phone' => $phone, 'type' => 'customer'];
                    }
                    break;
                case SmsNotification::RECIPIENT_STAFF:
                    foreach ($this->getRolePhones($entity, $type, ['attendant']) as $phone) {
                        $recipients[] = ['phone' => $phone, 'type' => 'staff'];
                    }
                    break;
                case SmsNotification::RECIPIENT_COMPANY_ADMIN:
                    foreach ($this->getCompanyRolePhones($entity, $type, ['company_admin', 'owner']) as $phone) {
                        $recipients[] = ['phone' => $phone, 'type' => 'company_admin'];
                    }
                    break;
                case SmsNotification::RECIPIENT_LOCATION_MANAGER:
                    foreach ($this->getRolePhones($entity, $type, ['location_manager']) as $phone) {
                        $recipients[] = ['phone' => $phone, 'type' => 'location_manager'];
                    }
                    break;
                case SmsNotification::RECIPIENT_CUSTOM:
                    foreach (($notification->custom_phones ?? []) as $phone) {
                        $recipients[] = ['phone' => $phone, 'type' => 'custom'];
                    }
                    break;
            }
        }

        // Compare on the dialled form. The same person stored as "(810) 555-0134" on a
        // booking and "810-555-0134" as a staff user used to read as two people and be
        // texted twice; a number Twilio cannot use is dropped here rather than attempted.
        $seen = [];
        return array_values(array_filter($recipients, function ($r) use (&$seen) {
            $dialled = SmsService::toE164($r['phone']);

            if ($dialled === null || in_array($dialled, $seen, true)) {
                return false;
            }

            $seen[] = $dialled;
            return true;
        }));
    }

    protected function getCustomerPhone($entity, string $type): ?string
    {
        if ($type === 'payment') {
            $phone = $entity->customer?->phone ?? null;
            if (!$phone && $entity->payable) {
                $phone = $entity->payable->customer?->phone ?? ($entity->payable->guest_phone ?? null);
            }
            return $phone;
        }

        if ($type === 'waiver') {
            return $entity->adult_phone ?? $entity->customer?->phone;
        }

        if ($type === 'concern') {
            return $entity->kind === \App\Models\CheckoutConcern::KIND_ABANDONED_CHECKOUT
                ? null
                : $entity->phone;
        }

        return $entity->customer?->phone ?? ($entity->guest_phone ?? null);
    }

    protected function resolveLocationId($entity, string $type): ?int
    {
        if ($type === 'booking' || $type === 'event' || $type === 'waiver' || $type === 'concern') {
            return $entity->location_id;
        }
        if ($type === 'purchase') {
            return $entity->attraction->location_id ?? null;
        }
        // payment
        $locationId = $entity->location_id ?? null;
        if (!$locationId && $entity->payable) {
            $locationId = $entity->payable->location_id ?? ($entity->payable->attraction->location_id ?? null);
        }
        return $locationId;
    }

    protected function resolveCompanyId($entity, string $type): ?int
    {
        if ($type === 'waiver' || $type === 'concern') {
            return $entity->company_id ?? $entity->location?->company_id;
        }
        if ($type === 'booking' || $type === 'event') {
            return $entity->location?->company_id;
        }
        if ($type === 'purchase') {
            return $entity->attraction?->location?->company_id;
        }
        $payable = $entity->payable ?? null;
        if ($payable instanceof Booking || $payable instanceof EventPurchase) {
            return $payable->location?->company_id;
        }
        if ($payable instanceof AttractionPurchase) {
            return $payable->attraction?->location?->company_id;
        }
        return null;
    }

    protected function getRolePhones($entity, string $type, array $roles): array
    {
        $locationId = $this->resolveLocationId($entity, $type);
        if (!$locationId) {
            return [];
        }

        return User::workingAt($locationId)
            ->whereIn('role', $roles)
            ->where('status', 'active')
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->pluck('phone')
            ->toArray();
    }

    protected function getCompanyRolePhones($entity, string $type, array $roles): array
    {
        $companyId = $this->resolveCompanyId($entity, $type);
        if (!$companyId) {
            return [];
        }

        return User::where('company_id', $companyId)
            ->whereIn('role', $roles)
            ->where('status', 'active')
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->pluck('phone')
            ->toArray();
    }

    public function render(string $body, array $variables): string
    {
        return $this->toPlainText($this->replaceVariables($body, $variables));
    }

    protected function replaceVariables(string $content, array $variables): string
    {
        foreach ($variables as $key => $value) {
            $content = preg_replace_callback(
                '/\{\{\s*' . preg_quote($key, '/') . '\s*\}\}/',
                fn() => (string) ($value ?? ''),
                $content
            );
        }
        return $content;
    }

    /**
     * SMS is plain text: strip any HTML, decode entities, collapse whitespace.
     */
    protected function toPlainText(string $content): string
    {
        $text = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $content);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }
}
