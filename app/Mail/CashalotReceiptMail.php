<?php

namespace App\Mail;

use App\Models\Shop\CashalotLog;
use App\Models\Shop\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CashalotReceiptMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Order $order,
        public CashalotLog $cashalotLog,
    ) {
        app()->setLocale('uk');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: project_mail_subject('cashalot-receipt', [
                ':number' => $this->order->number ?? $this->order->id,
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: project_mail_view('cashalot-receipt'),
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
