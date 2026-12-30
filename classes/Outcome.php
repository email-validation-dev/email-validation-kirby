<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

/**
 * What one check decided. `refused`: the form must not accept the address. `status`, `action`, `reason` and
 * `checkedAt` (UTC): the API's answer (null when no check was made or it failed). `error`: why the check could not be
 * made (`missing_key`, `wrong_region`, `visitor_limit`, an API error code, `timeout`, …), else null. Never shown to the
 * visitor: the visitor sees one message, whatever the status.
 */
final class Outcome
{
    public function __construct(
        public bool $refused,
        public ?string $status = null,
        public ?string $action = null,
        public ?string $reason = null,
        public ?string $checkedAt = null,
        public ?string $error = null
    ) {
    }

    /** Nothing was sent (not shaped like an address, or nothing could be refused). */
    public static function skipped(): self
    {
        return new self(false);
    }

    /** No answer about the address: refused only when the settings fail closed. */
    public static function failed(bool $refused, string $error): self
    {
        return new self($refused, null, null, null, null, $error);
    }

    /**
     * For a site that keeps the answer beside its own record.
     *
     * @return array{refused: bool, status: ?string, action: ?string, reason: ?string, checked_at: ?string, error: ?string}
     */
    public function toArray(): array
    {
        return [
            'refused' => $this->refused,
            'status' => $this->status,
            'action' => $this->action,
            'reason' => $this->reason,
            'checked_at' => $this->checkedAt,
            'error' => $this->error,
        ];
    }
}
