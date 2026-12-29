<?php

namespace CardknoxDevelopment\Cardknox\Gateway\Command;

use Magento\Payment\Gateway\Validator\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Payment\Gateway\ErrorMapper\ErrorMessageMapperInterface;
use Magento\Payment\Gateway\Http\ClientException;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\ConverterException;
use Magento\Payment\Gateway\Http\TransferFactoryInterface;
use Magento\Payment\Gateway\Request\BuilderInterface;
use Magento\Payment\Gateway\Response\HandlerInterface;
use Magento\Payment\Gateway\Validator\ValidatorInterface;
use CardknoxDevelopment\Cardknox\Gateway\Config\Config as SystemConfig;
use CardknoxDevelopment\Cardknox\Model\ThreeDSecure\VerifiedAuthorization;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Psr\Log\LoggerInterface;
use Magento\Checkout\Model\Session;

class GatewayCommand implements CommandInterface
{

    /**
     * @var BuilderInterface
     */
    private $requestBuilder;

    /**
     * @var TransferFactoryInterface
     */
    private $transferFactory;

    /**
     * @var ClientInterface
     */
    private $client;

    /**
     * @var HandlerInterface
     */
    private $handler;

    /**
     * @var ValidatorInterface
     */
    private $validator;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var ErrorMessageMapperInterface
     */
    private $errorMessageMapper;

    /**
     * @var SystemConfig
     */
    private $systemConfig;

    /**
     * @var Session
     */
    protected $checkoutSession;

    /**
     * @param \Magento\Payment\Gateway\Request\BuilderInterface $requestBuilder
     * @param \Magento\Payment\Gateway\Http\TransferFactoryInterface $transferFactory
     * @param \Magento\Payment\Gateway\Http\ClientInterface $client
     * @param \Psr\Log\LoggerInterface $logger
     * @param \CardknoxDevelopment\Cardknox\Gateway\Config\Config $systemConfig
     * @param Session $checkoutSession
     * @param \Magento\Payment\Gateway\Response\HandlerInterface|null $handler
     * @param \Magento\Payment\Gateway\Validator\ValidatorInterface|null $validator
     * @param \Magento\Payment\Gateway\ErrorMapper\ErrorMessageMapperInterface|null $errorMessageMapper
     */
    public function __construct(
        BuilderInterface $requestBuilder,
        TransferFactoryInterface $transferFactory,
        ClientInterface $client,
        LoggerInterface $logger,
        SystemConfig $systemConfig,
        Session $checkoutSession,
        ?HandlerInterface $handler = null,
        ?ValidatorInterface $validator = null,
        ?ErrorMessageMapperInterface $errorMessageMapper = null,
    ) {
        $this->requestBuilder = $requestBuilder;
        $this->transferFactory = $transferFactory;
        $this->client = $client;
        $this->handler = $handler;
        $this->validator = $validator;
        $this->logger = $logger;
        $this->errorMessageMapper = $errorMessageMapper;
        $this->systemConfig = $systemConfig;
        $this->checkoutSession = $checkoutSession;
    }

    /**
     * Executes command basing on business object
     *
     * @param array $commandSubject
     * @return void
     * @throws ClientException
     * @throws ConverterException
     * @throws LocalizedException
     */
    public function execute(array $commandSubject)
    {
        $verifiedPayload = $this->checkoutSession->getData(VerifiedAuthorization::SESSION_KEY, true);
        if ($verifiedPayload !== null && $this->shouldSkipVerifiedAuthorization($verifiedPayload, $commandSubject)) {
            return;
        }

        // @TODO implement exceptions catching
        $transferO = $this->transferFactory->create(
            $this->requestBuilder->build($commandSubject)
        );

        $response = $this->client->placeRequest($transferO);
        if ($this->validator !== null) {
            $result = $this->validator->validate(
                array_merge($commandSubject, ['response' => $response])
            );
            if (!$result->isValid()) {
                $this->processErrors($result);
            }
        }

        if ($this->handler) {
            $this->handler->handle(
                $commandSubject,
                $response
            );
        }
    }

    /**
     * Decide whether to skip the gateway request for a verified 3DS authorization.
     *
     * Throws when the payload identifies the current transaction but the amount differs,
     * preventing both an under-authorized order and an accidental second charge.
     *
     * @param mixed $verifiedPayload
     * @param array $commandSubject
     * @return bool
     * @throws LocalizedException
     */
    private function shouldSkipVerifiedAuthorization($verifiedPayload, array $commandSubject): bool
    {
        $paymentDO = $commandSubject['payment'] ?? null;
        $order = $paymentDO instanceof PaymentDataObjectInterface ? $paymentDO->getOrder() : null;
        $payment = $paymentDO instanceof PaymentDataObjectInterface ? $paymentDO->getPayment() : null;
        $method = $payment instanceof OrderPaymentInterface ? (string) $payment->getMethod() : '';
        $incrementId = (string) ($order?->getOrderIncrementId() ?? '');
        $rawRefNum = $payment !== null ? $payment->getAdditionalInformation('xRefNum') : '';
        $refNum = is_string($rawRefNum) || is_int($rawRefNum) ? (string) $rawRefNum : '';
        $requestedAmount = $commandSubject['amount'] ?? null;

        if (!VerifiedAuthorization::isSameTransaction($verifiedPayload, $method, $incrementId, $refNum)) {
            return false;
        }

        if (VerifiedAuthorization::matches($verifiedPayload, $method, $incrementId, $refNum, $requestedAmount)) {
            return true;
        }

        $this->logger->critical(
            'Sola 3DS amount mismatch during order placement.',
            [
                'increment_id' => trim($incrementId),
                'ref_num' => trim($refNum),
                'verified_amount' => VerifiedAuthorization::formatAmount($verifiedPayload['amount']) ?? '',
                'requested_amount' => VerifiedAuthorization::formatAmount($requestedAmount) ?? '',
            ]
        );

        throw new LocalizedException(
            __(
                'The order total changed after 3D Secure verification. '
                . 'Please review your cart and place the order again.'
            )
        );
    }

    /**
     * Tries to map error messages from validation result and logs processed message
     *
     * Throws an exception with mapped message or default error.
     *
     * @param ResultInterface $result
     * @throws LocalizedException
     */
    private function processErrors(ResultInterface $result)
    {
        if ($this->systemConfig->isEnable3DSecure() && !empty($this->systemConfig->get3DSecureEnvironment())) {
            $this->process3DSErrors($result);
        }

        $messages = [];
        $errorsSource = array_merge($result->getErrorCodes(), $result->getFailsDescription());
        foreach ($errorsSource as $errorCodeOrMessage) {
            $errorCodeOrMessage = (string) $errorCodeOrMessage;

            // error messages mapper can be not configured if payment method doesn't have custom error messages.
            if ($this->errorMessageMapper !== null) {
                $mapped = (string) $this->errorMessageMapper->getMessage($errorCodeOrMessage);
                if (!empty($mapped)) {
                    $messages[] = $mapped;
                    $errorCodeOrMessage = $mapped;
                }
            }
            $this->logger->critical('Payment Error: ' . $errorCodeOrMessage);
        }

        throw new LocalizedException(
            !empty($messages)
                ? __(implode(PHP_EOL, $messages))
                : __('Transaction has been declined. Please try again later.')
        );
    }

    /**
     * Process Errors with Custom Logic
     *
     * @param ResultInterface $result
     * @throws LocalizedException
     */
    private function process3DSErrors(ResultInterface $result)
    {
        $errorsSource = $result->getFailsDescription();

        if (isset($errorsSource['requires_verification'])) {
            // Instead of throwing an exception, we encode and return the response directly
            $response = $errorsSource['requires_verification'];
            throw new LocalizedException(
                __('%1', http_build_query($response)) // Encode and pass the response in the exception message
            );
        }
    }
}
