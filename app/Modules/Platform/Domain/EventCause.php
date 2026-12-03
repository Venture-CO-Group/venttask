<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/**
 * ADR-0022: what caused an outbox event, as its metadata (additive payload keys `cause`,
 * `cause_chain`). A person's own change has no cause (depth 0). Each automation run that writes adds
 * its rule to the chain: the event it writes is `automation:{rule}` at depth = the chain's length, and
 * a rule already in the chain never runs on it again (loop protection). A bulk action stamps its
 * own `cause_batch` on the events of its tasks.
 */
final readonly class EventCause
{
    public const AUTOMATION = 'automation:';

    /**
     * @param  list<string>  $chain  the rules that caused it, oldest first
     * @param  string|null  $batch  one bulk action's id: its per-task events count as ONE for a rule's rate (M7-terv)
     */
    public function __construct(public array $chain = [], public ?string $batch = null) {}

    public function depth(): int
    {
        return count($this->chain);
    }

    public function contains(string $ruleId): bool
    {
        return in_array($ruleId, $this->chain, true);
    }

    /** The cause of what a run of $ruleId writes on top of this event. */
    public function then(string $ruleId): self
    {
        return new self([...$this->chain, $ruleId]);
    }

    /** `automation:{last rule}`, or null for a person's own change. */
    public function cause(): ?string
    {
        return $this->chain === [] ? null : self::AUTOMATION.$this->chain[count($this->chain) - 1];
    }

    /** @param  array<string, mixed>  $payload  an outbox row's payload */
    public static function fromPayload(array $payload): self
    {
        $chain = is_array($payload['cause_chain'] ?? null) ? array_values(array_filter($payload['cause_chain'], 'is_string')) : [];

        return new self($chain, is_string($payload['cause_batch'] ?? null) ? $payload['cause_batch'] : null);
    }
}
