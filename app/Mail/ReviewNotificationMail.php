<?php

namespace App\Mail;

use App\Models\EstablishmentReview;
use App\Models\Shop\ProductReview;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReviewNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  'product'|'establishment'  $type
     */
    public function __construct(
        public string $type,
        public ProductReview|EstablishmentReview $review,
        public string $moderationUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: project_mail_subject($this->type === 'product' ? 'review-product' : 'review-establishment'),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: project_mail_view('review-notification'),
        );
    }
}
