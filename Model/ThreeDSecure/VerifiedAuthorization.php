<?php

declare(strict_types=1);

namespace CardknoxDevelopment\Cardknox\Model\ThreeDSecure;

/**
 * Shared contract for the transaction-scoped 3DS authorization skip stored in checkout session.
 */
class VerifiedAuthorization
{
    public const SESSION_KEY = 'verified_three_ds';

    /**
     * Build a normalized verified-authorization payload.
     *
     * @param string $method
     * @param string $incrementId
     * @param string $refNum
     * @param mixed $amount
     * @return array<string, string>
     * @throws \InvalidArgumentException
     */
    public static function build(string $method, string $incrementId, string $refNum, mixed $amount): array
    {
        $method = trim($method);
        $incrementId = trim($incrementId);
        $refNum = trim($refNum);
        $formattedAmount = self::formatAmount($amount);

        if ($method === '' || $incrementId === '' || $refNum === '' || $formattedAmount === null) {
            throw new \InvalidArgumentException(
                'Verified 3DS authorization requires non-empty method, increment_id, ref_num, and positive amount.'
            );
        }

        return [
            'method' => $method,
            'increment_id' => $incrementId,
            'ref_num' => $refNum,
            'amount' => $formattedAmount,
        ];
    }

    /**
     * Validate that a session value is a complete verified-authorization payload.
     *
     * @param mixed $payload
     * @return bool
     */
    public static function isValidPayload(mixed $payload): bool
    {
        if (!is_array($payload)) {
            return false;
        }

        foreach (['method', 'increment_id', 'ref_num'] as $key) {
            if (!array_key_exists($key, $payload) || !is_string($payload[$key]) || trim($payload[$key]) === '') {
                return false;
            }
        }

        return array_key_exists('amount', $payload) && self::formatAmount($payload['amount']) !== null;
    }

    /**
     * Check whether the payload belongs to the exact given transaction identity.
     *
     * @param mixed $payload
     * @param string $method
     * @param string $incrementId
     * @param string $refNum
     * @return bool
     */
    public static function isSameTransaction(
        mixed $payload,
        string $method,
        string $incrementId,
        string $refNum
    ): bool {
        if (!self::isValidPayload($payload)) {
            return false;
        }

        $method = trim($method);
        $incrementId = trim($incrementId);
        $refNum = trim($refNum);

        if ($method === '' || $incrementId === '' || $refNum === '') {
            return false;
        }

        return trim($payload['method']) === $method
            && trim($payload['increment_id']) === $incrementId
            && trim($payload['ref_num']) === $refNum;
    }

    /**
     * Check whether the payload matches the exact transaction identity and positive amount.
     *
     * @param mixed $payload
     * @param string $method
     * @param string $incrementId
     * @param string $refNum
     * @param mixed $amount
     * @return bool
     */
    public static function matches(
        mixed $payload,
        string $method,
        string $incrementId,
        string $refNum,
        mixed $amount
    ): bool {
        if (!self::isSameTransaction($payload, $method, $incrementId, $refNum)) {
            return false;
        }

        $expectedAmount = self::formatAmount($payload['amount']);
        $requestedAmount = self::formatAmount($amount);

        return $expectedAmount !== null
            && $requestedAmount !== null
            && $expectedAmount === $requestedAmount;
    }

    /**
     * Format a positive finite numeric value to two decimals, or null if invalid.
     *
     * @param mixed $amount
     * @return string|null
     */
    public static function formatAmount(mixed $amount): ?string
    {
        if (!is_string($amount) && !is_int($amount) && !is_float($amount)) {
            return null;
        }

        $normalized = trim((string) $amount);
        if ($normalized === '' || !is_numeric($normalized)) {
            return null;
        }

        $float = (float) $normalized;
        if (!is_finite($float) || $float <= 0) {
            return null;
        }

        $formatted = sprintf('%.2F', $float);

        return $formatted === '0.00' ? null : $formatted;
    }
}
