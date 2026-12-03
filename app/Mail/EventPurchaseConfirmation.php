<?php

namespace App\Mail;

use App\Models\EventPurchase;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class EventPurchaseConfirmation extends Mailable
{
    use Queueable, SerializesModels;

    public $purchase;

    public function __construct(EventPurchase $purchase)
    {
        $purchase->loadMissing(['event.location.company', 'customer', 'addOns']);
        $this->purchase = $purchase;
    }

    public function build()
    {
        $this->subject('Event Purchase Confirmation - ' . $this->purchase->reference_number)
            ->view('emails.event-purchase-confirmation')
            ->with([
                'purchase' => $this->purchase,
                'bookingFee' => \App\Support\BookingFee::netForPayable(\App\Models\Payment::TYPE_EVENT_PURCHASE, $this->purchase->id),
            ]);

        return $this;
    }
}
