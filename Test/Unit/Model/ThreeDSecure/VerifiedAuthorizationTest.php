<?php

declare(strict_types=1);

namespace CardknoxDevelopment\Cardknox\Test\Unit\Model\ThreeDSecure;

use CardknoxDevelopment\Cardknox\Model\ThreeDSecure\VerifiedAuthorization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VerifiedAuthorizationTest extends TestCase
{
    public function testItBuildsANormalizedPayloadWithTrimmedIdentifiersAndTwoDecimalAmount(): void
    {
        $payload = VerifiedAuthorization::build(' cardknox ', ' 000000123 ', ' 9001 ', '25.5');

        $this->assertSame(
            [
                'method' => 'cardknox',
                'increment_id' => '000000123',
                'ref_num' => '9001',
                'amount' => '25.50',
            ],
            $payload
        );
    }

    #[DataProvider('invalidBuildInputProvider')]
    public function testItThrowsInvalidArgumentExceptionFromBuildWhenAnyIdentifierIsEmptyOrAmountIsInvalid(
        string $method,
        string $incrementId,
        string $refNum,
        mixed $amount
    ): void {
        $this->expectException(\InvalidArgumentException::class);

        VerifiedAuthorization::build($method, $incrementId, $refNum, $amount);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: mixed}>
     */
    public static function invalidBuildInputProvider(): array
    {
        return [
            'empty method' => ['', '000000123', '9001', '25.00'],
            'whitespace method' => ['   ', '000000123', '9001', '25.00'],
            'empty increment id' => ['cardknox', '', '9001', '25.00'],
            'empty ref num' => ['cardknox', '000000123', ' ', '25.00'],
            'zero amount' => ['cardknox', '000000123', '9001', '0.00'],
            'negative amount' => ['cardknox', '000000123', '9001', '-1.00'],
            'sub-cent rounding to zero' => ['cardknox', '000000123', '9001', '0.001'],
            'boolean true amount' => ['cardknox', '000000123', '9001', true],
            'non-numeric amount' => ['cardknox', '000000123', '9001', 'abc'],
            'infinite float' => ['cardknox', '000000123', '9001', INF],
            'nan float' => ['cardknox', '000000123', '9001', NAN],
            'overflow numeric string' => ['cardknox', '000000123', '9001', '1e309'],
        ];
    }

    public function testItValidatesCompletePayloadsWithNonEmptyStringsAndPositiveNumericAmount(): void
    {
        $payload = [
            'method' => 'cardknox',
            'increment_id' => '000000123',
            'ref_num' => '9001',
            'amount' => '10.50',
        ];

        $this->assertTrue(VerifiedAuthorization::isValidPayload($payload));
        $this->assertTrue(VerifiedAuthorization::isValidPayload(array_merge($payload, ['amount' => 10.5])));
        $this->assertTrue(VerifiedAuthorization::isValidPayload(array_merge($payload, ['amount' => 10])));
    }

    #[DataProvider('invalidPayloadProvider')]
    public function testItRejectsInvalidPayloads(mixed $payload): void
    {
        $this->assertFalse(VerifiedAuthorization::isValidPayload($payload));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidPayloadProvider(): array
    {
        $valid = [
            'method' => 'cardknox',
            'increment_id' => '000000123',
            'ref_num' => '9001',
            'amount' => '25.00',
        ];

        return [
            'null' => [null],
            'boolean' => [true],
            'string' => ['verified'],
            'empty array' => [[]],
            'missing method' => [array_diff_key($valid, ['method' => true])],
            'missing increment_id' => [array_diff_key($valid, ['increment_id' => true])],
            'missing ref_num' => [array_diff_key($valid, ['ref_num' => true])],
            'missing amount' => [array_diff_key($valid, ['amount' => true])],
            'empty method' => [array_merge($valid, ['method' => '  '])],
            'empty increment_id' => [array_merge($valid, ['increment_id' => ''])],
            'empty ref_num' => [array_merge($valid, ['ref_num' => ''])],
            'non-string ref_num' => [array_merge($valid, ['ref_num' => 9001])],
            'zero amount' => [array_merge($valid, ['amount' => '0.00'])],
            'negative amount' => [array_merge($valid, ['amount' => '-5.00'])],
            'boolean true amount' => [array_merge($valid, ['amount' => true])],
            'boolean false amount' => [array_merge($valid, ['amount' => false])],
            'sub-cent amount' => [array_merge($valid, ['amount' => '0.001'])],
            'array amount' => [array_merge($valid, ['amount' => ['25.00']])],
            'non-numeric amount' => [array_merge($valid, ['amount' => 'abc'])],
        ];
    }

    public function testItReturnsTrueFromIsSameTransactionWhenMethodIncrementIdAndRefNumMatch(): void
    {
        $payload = VerifiedAuthorization::build('cardknox', '000000123', '9001', '25.00');

        $this->assertTrue(
            VerifiedAuthorization::isSameTransaction($payload, ' cardknox ', ' 000000123 ', ' 9001 ')
        );
    }

    #[DataProvider('mismatchedTransactionProvider')]
    public function testItReturnsFalseFromIsSameTransactionWhenAnyIdentifierDiffersOrIsEmpty(
        string $method,
        string $incrementId,
        string $refNum
    ): void {
        $payload = VerifiedAuthorization::build('cardknox', '000000123', '9001', '25.00');

        $this->assertFalse(VerifiedAuthorization::isSameTransaction($payload, $method, $incrementId, $refNum));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function mismatchedTransactionProvider(): array
    {
        return [
            'different method' => ['cardknox_google_pay', '000000123', '9001'],
            'different increment id' => ['cardknox', '000000124', '9001'],
            'different ref num' => ['cardknox', '000000123', '9002'],
            'empty method' => ['', '000000123', '9001'],
            'empty increment id' => ['cardknox', '', '9001'],
            'empty ref num' => ['cardknox', '000000123', ''],
        ];
    }

    public function testItReturnsTrueFromMatchesWhenIdentifiersAndFormattedAmountMatch(): void
    {
        $payload = VerifiedAuthorization::build('cardknox', '000000123', '9001', '25.50');

        $this->assertTrue(VerifiedAuthorization::matches($payload, 'cardknox', '000000123', '9001', '25.5000'));
        $this->assertTrue(VerifiedAuthorization::matches($payload, 'cardknox', '000000123', '9001', 25.5));
    }

    #[DataProvider('mismatchedAmountProvider')]
    public function testItReturnsFalseFromMatchesWhenAmountDiffersOrIsInvalid(mixed $amount): void
    {
        $payload = VerifiedAuthorization::build('cardknox', '000000123', '9001', '25.00');

        $this->assertFalse(VerifiedAuthorization::matches($payload, 'cardknox', '000000123', '9001', $amount));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function mismatchedAmountProvider(): array
    {
        return [
            'higher amount' => ['25.01'],
            'lower amount' => ['24.99'],
            'zero amount' => ['0.00'],
            'sub-cent amount' => ['0.001'],
            'boolean true' => [true],
            'empty string' => [''],
            'null' => [null],
            'non-numeric' => ['abc'],
        ];
    }
}
