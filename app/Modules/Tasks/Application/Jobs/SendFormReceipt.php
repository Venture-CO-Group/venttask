<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Jobs;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * M6.6 E3 (Figma 145:23561 "After submit"): the submitter's confirmation, through ventMail only
 * (template venttask_form_receipt, HUMAN-QUEUE H58), in the page's language. At most a few a day
 * to one address — a form must not be a way to flood someone's inbox. Logged by id, never address.
 */
final class SendFormReceipt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $submissionId,
        #[\SensitiveParameter] public readonly string $email,
        public readonly string $locale,
        public readonly string $title,
        public readonly string $reference,
    ) {
        $this->onQueue('notify');
    }

    public function handle(Mailer $mailer, Messages $messages): void
    {
        $key = 'form-receipt:'.hash('sha256', mb_strtolower($this->email));
        if (RateLimiter::tooManyAttempts($key, (int) config('venttask.forms.receipts_per_address_day'))) {
            Log::info('form_receipt_skipped', ['event' => 'form_receipt_skipped', 'submission_id' => $this->submissionId, 'reason' => 'address_limit']);

            return;
        }
        RateLimiter::hit($key, 86400);
        $values = ['title' => $this->title, 'reference' => $this->reference];
        try {
            $mailer->send('venttask_form_receipt', $this->email, $this->locale, [
                'subject' => $messages->format($this->locale, 'publicform.mail.subject', $values),
                'heading' => $messages->format($this->locale, 'publicform.mail.heading', $values),
                'summary' => $messages->format($this->locale, 'publicform.mail.summary', $values),
                'footer' => $messages->format($this->locale, 'publicform.mail.footer', $values),
                'locale' => $this->locale,
            ], 'form-receipt:'.$this->submissionId);
        } catch (Throwable $e) {
            Log::warning('form_receipt_failed', ['event' => 'form_receipt_failed', 'submission_id' => $this->submissionId, 'exception' => $e::class]);

            throw $e;
        }
    }
}
