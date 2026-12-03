<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Api\Domain\PinnedRequest;
use App\Modules\Api\Domain\TransportResult;

/** Tests only: records every webhook POST and answers from a script (default 200). */
final class FakeWebhookTransport implements WebhookTransport
{
    /** @var list<PinnedRequest> */
    public array $sent = [];

    /** @var list<TransportResult> answers in order; the last one repeats */
    public array $answers = [];

    public function __construct(public bool $live = true) {}

    public function available(): bool
    {
        return $this->live;
    }

    public function post(PinnedRequest $request): TransportResult
    {
        $this->sent[] = $request;
        if ($this->answers === []) {
            return new TransportResult(200, 12);
        }

        return count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
    }

    public function answer(TransportResult ...$answers): self
    {
        $this->answers = array_values($answers);

        return $this;
    }
}
