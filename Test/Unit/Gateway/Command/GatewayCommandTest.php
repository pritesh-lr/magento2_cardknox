<?php

declare(strict_types=1);

namespace CardknoxDevelopment\Cardknox\Test\Unit\Gateway\Command;

use CardknoxDevelopment\Cardknox\Gateway\Command\GatewayCommand;
use CardknoxDevelopment\Cardknox\Gateway\Config\Config as SystemConfig;
use CardknoxDevelopment\Cardknox\Model\ThreeDSecure\VerifiedAuthorization;
use CardknoxDevelopment\Cardknox\Model\Ui\ConfigProvider;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Data\OrderAdapterInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferFactoryInterface;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class GatewayCommandTest extends TestCase
{
    private const INCREMENT_ID = '000000123';
    private const REF_NUM = '9001';
    private const AMOUNT = '25.00';

    /** @var BuilderInterface&MockObject */
    private $requestBuilder;

    /** @var TransferFactoryInterface&MockObject */
    private $transferFactory;

    /** @var ClientInterface&MockObject */
    private $client;

    /** @var LoggerInterface&MockObject */
    private $logger;

    /** @var Session&MockObject */
    private $session;

    /** @var GatewayCommand */
    private $command;

    /** @var array<string, mixed> */
    private $sessionData = [];

    protected function setUp(): void
    {
        $this->requestBuilder = $this->createMock(BuilderInterface::class);
        $this->transferFactory = $this->createMock(TransferFactoryInterface::class);
        $this->client = $this->createMock(ClientInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData', '__call'])
            ->getMock();
        $this->session->method('getData')->willReturnCallback(
            function (string $key, bool $clear = false) {
                $value = $this->sessionData[$key] ?? null;
                if ($clear && array_key_exists($key, $this->sessionData)) {
                    unset($this->sessionData[$key]);
                }

                return $value;
            }
        );

        $this->command = new GatewayCommand(
            $this->requestBuilder,
            $this->transferFactory,
            $this->client,
            $this->logger,
            $this->createMock(SystemConfig::class),
            $this->session
        );
    }

    public function testItSkipsRequestAndReturnsNullWhenVerifiedPayloadMatches(): void
    {
        $this->sessionData[VerifiedAuthorization::SESSION_KEY] = VerifiedAuthorization::build(
            ConfigProvider::CODE,
            self::INCREMENT_ID,
            self::REF_NUM,
            self::AMOUNT
        );

        $this->requestBuilder->expects($this->never())->method('build');
        $this->transferFactory->expects($this->never())->method('create');
        $this->client->expects($this->never())->method('placeRequest');

        $result = $this->command->execute(
            $this->createSubject(ConfigProvider::CODE, self::INCREMENT_ID, self::REF_NUM, '25.0000')
        );

        $this->assertNull($result);
        $this->assertArrayNotHasKey(VerifiedAuthorization::SESSION_KEY, $this->sessionData);
    }

    public function testItLogsCriticalAndThrowsWithoutCallingGatewayWhenSameTransactionAmountDiffers(): void
    {
        $this->sessionData[VerifiedAuthorization::SESSION_KEY] = VerifiedAuthorization::build(
            ConfigProvider::CODE,
            self::INCREMENT_ID,
            self::REF_NUM,
            self::AMOUNT
        );

        $this->requestBuilder->expects($this->never())->method('build');
        $this->transferFactory->expects($this->never())->method('create');
        $this->client->expects($this->never())->method('placeRequest');
        $this->logger->expects($this->once())
            ->method('critical')
            ->with(
                $this->isType('string'),
                $this->callback(static function (array $context): bool {
                    return $context === [
                        'increment_id' => self::INCREMENT_ID,
                        'ref_num' => self::REF_NUM,
                        'verified_amount' => self::AMOUNT,
                        'requested_amount' => '30.00',
                    ];
                })
            );

        try {
            $this->command->execute(
                $this->createSubject(ConfigProvider::CODE, self::INCREMENT_ID, self::REF_NUM, '30.00')
            );
            $this->fail('Expected LocalizedException to be thrown.');
        } catch (LocalizedException $e) {
            $this->assertArrayNotHasKey(VerifiedAuthorization::SESSION_KEY, $this->sessionData);
            $this->assertStringContainsString('3D Secure verification', (string) $e->getMessage());
        }
    }

    #[DataProvider('mismatchedTransactionProvider')]
    public function testItClearsStaleSessionDataAndCallsPlaceRequestWhenTransactionDoesNotMatch(
        string $method,
        string $incrementId,
        string $refNum
    ): void {
        $this->sessionData[VerifiedAuthorization::SESSION_KEY] = VerifiedAuthorization::build(
            ConfigProvider::CODE,
            self::INCREMENT_ID,
            self::REF_NUM,
            self::AMOUNT
        );

        $this->expectNormalGatewayExecution();

        $this->command->execute($this->createSubject($method, $incrementId, $refNum, self::AMOUNT));

        $this->assertArrayNotHasKey(VerifiedAuthorization::SESSION_KEY, $this->sessionData);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function mismatchedTransactionProvider(): array
    {
        return [
            'different increment id' => [ConfigProvider::CODE, '000000999', self::REF_NUM],
            'different ref num' => [ConfigProvider::CODE, self::INCREMENT_ID, '9999'],
            'different payment method' => ['cardknox_google_pay', self::INCREMENT_ID, self::REF_NUM],
        ];
    }

    public function testItClearsMalformedSessionDataAndCallsPlaceRequest(): void
    {
        $this->sessionData[VerifiedAuthorization::SESSION_KEY] = ['increment_id' => self::INCREMENT_ID];
        $this->expectNormalGatewayExecution();

        $this->command->execute(
            $this->createSubject(ConfigProvider::CODE, self::INCREMENT_ID, self::REF_NUM, self::AMOUNT)
        );

        $this->assertArrayNotHasKey(VerifiedAuthorization::SESSION_KEY, $this->sessionData);
    }

    public function testItClearsSessionDataAndCallsPlaceRequestWhenPaymentIsPlainInfoInterface(): void
    {
        $this->sessionData[VerifiedAuthorization::SESSION_KEY] = VerifiedAuthorization::build(
            ConfigProvider::CODE,
            self::INCREMENT_ID,
            self::REF_NUM,
            self::AMOUNT
        );

        $order = $this->createMock(OrderAdapterInterface::class);
        $order->method('getOrderIncrementId')->willReturn(self::INCREMENT_ID);
        $payment = $this->createMock(InfoInterface::class);
        $payment->method('getAdditionalInformation')->with('xRefNum')->willReturn(self::REF_NUM);
        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getOrder')->willReturn($order);
        $paymentDO->method('getPayment')->willReturn($payment);

        $this->expectNormalGatewayExecution();

        $this->command->execute(['payment' => $paymentDO, 'amount' => self::AMOUNT]);

        $this->assertArrayNotHasKey(VerifiedAuthorization::SESSION_KEY, $this->sessionData);
    }

    public function testItCallsPlaceRequestWhenNoVerifiedSessionDataIsPresent(): void
    {
        $this->expectNormalGatewayExecution();

        $this->command->execute(
            $this->createSubject(ConfigProvider::CODE, self::INCREMENT_ID, self::REF_NUM, self::AMOUNT)
        );
    }

    public function testItDoesNotSkipPlaceRequestWhenOnlyLegacySkipValidationFlagIsSet(): void
    {
        $this->sessionData['skip_validation'] = true;
        $this->expectNormalGatewayExecution();

        $this->command->execute(
            $this->createSubject(ConfigProvider::CODE, self::INCREMENT_ID, self::REF_NUM, self::AMOUNT)
        );

        $this->assertTrue($this->sessionData['skip_validation']);
    }

    private function expectNormalGatewayExecution(): void
    {
        $transfer = $this->createMock(TransferInterface::class);
        $this->requestBuilder->expects($this->once())->method('build')->willReturn([]);
        $this->transferFactory->expects($this->once())->method('create')->with([])->willReturn($transfer);
        $this->client->expects($this->once())->method('placeRequest')->with($transfer)->willReturn(['xResult' => 'A']);
    }

    /**
     * @param string $method
     * @param string $incrementId
     * @param string $refNum
     * @param mixed $amount
     * @return array<string, mixed>
     */
    private function createSubject(string $method, string $incrementId, string $refNum, mixed $amount): array
    {
        $order = $this->createMock(OrderAdapterInterface::class);
        $order->method('getOrderIncrementId')->willReturn($incrementId);

        $payment = $this->createMock(OrderPaymentInterface::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->with('xRefNum')->willReturn($refNum);

        $paymentDO = $this->createMock(PaymentDataObjectInterface::class);
        $paymentDO->method('getOrder')->willReturn($order);
        $paymentDO->method('getPayment')->willReturn($payment);

        return [
            'payment' => $paymentDO,
            'amount' => $amount,
        ];
    }
}
