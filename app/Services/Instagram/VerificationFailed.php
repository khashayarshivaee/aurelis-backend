<?php

namespace App\Services\Instagram;

use RuntimeException;

final class VerificationFailed extends RuntimeException
{
    /** @param array{instagram_user_id: string, username: string}|null $profile */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $providerCode = null,
        public readonly ?array $profile = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public function responseData(): array
    {
        $field = $this->profile ? 'instagram_user_id' : 'account';

        return array_filter([
            'message' => 'Account verification failed.',
            'errors' => [$field => [$this->getMessage()]],
            'reason' => $this->reason,
            'provider_code' => $this->providerCode,
            'verified_profile' => $this->profile,
        ], fn ($value) => $value !== null);
    }
}
