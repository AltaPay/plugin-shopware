<?php declare(strict_types=1);

namespace Wexo\AltaPay\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Wexo\AltaPay\Service\Exception\AltaPayException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use SimpleXMLElement;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Wexo\AltaPay\WexoAltaPay;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\HttpFoundation\RequestStack;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Checkout\Cart\Order\RecalculationService;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Represents the Payment Method in Shopware,
 * and contains functions for communicating with AltaPay via API.
 */
class PaymentService extends AbstractPaymentHandler
{
    public const ALTAPAY_PAYMENT_ID_CUSTOM_FIELD = "wexoAltaPayPaymentId";
    public const ALTAPAY_TERMINAL_ID_CUSTOM_FIELD = "wexoAltaPayTerminalId";
    public const ALTAPAY_AUTO_CAPTURE_CUSTOM_FIELD = "wexoAltaPayAutoCapture";
    public const ALTAPAY_SURCHARGE_CUSTOM_FIELD = "wexoAltaPaySurcharge";
    public const ALTAPAY_TRANSACTION_ID_CUSTOM_FIELD = "wexoAltaPayTransactionId";
    public const ALTAPAY_TRANSACTION_PAYMENT_SCHEME_NAME_CUSTOM_FIELD = "wexoAltapayTransactionPaymentSchemeName";
    public const ALTAPAY_TRANSACTION_PAYMENT_NATURE_CUSTOM_FIELD = "wexoAltapayTransactionPaymentNature";
    public const ALTAPAY_IP_ADDRESS_SET = ["185.206.120.0/24", "2a10:a200::/29", '185.203.232.129', '185.203.233.129']; //NOSONAR
    public const ALTAPAY_ORDER_STATUS = "altaPayOrderStatus";
    public const ALTAPAY_SALES_CHANNEL_TERMINAL_ID = "altapaySalesChannelTerminalId";
    public const ALTAPAY_IS_APPLE_PAY_CUSTOM_FIELD = "wexoAltaPayIsApplePay";
    public const ALTAPAY_APPLE_PAY_NETWORKS_CUSTOM_FIELD = "wexoAltaPayApplePayNetworks";
    public const ALTAPAY_APPLE_PAY_SESSION_PREFIX = "altapay_apple_pay_checkout_";
    public const ALTAPAY_APPLE_PAY_RESULT_PREFIX = "altapay_apple_pay_data_";
    public const ALTAPAY_GOOGLE_PAY_IDENTIFIER = "GooglePay";
    public const ALTAPAY_GOOGLE_PAY_GATEWAY = "marketpay";
    /** Hidden system config key holding the synced terminal data. */
    public const ALTAPAY_TERMINAL_DATA_CONFIG_KEY = 'WexoAltaPay.terminalData';
    private const TERMINAL_DATA_REFRESH_INTERVAL = 600;
    private const TERMINAL_DATA_MAX_AGE = 86400;
    private const GOOGLE_PAY_ALLOWED_NETWORKS = ['AMEX', 'DISCOVER', 'INTERAC', 'JCB', 'MASTERCARD', 'VISA'];

    /** @var array<string, array> */
    private array $terminalsCache = [];

    public function __construct(
        protected readonly SystemConfigService $systemConfigService,
        protected readonly OrderTransactionStateHandler $orderTransactionStateHandler,
        protected readonly StateMachineRegistry $stateMachineRegistry,
        protected readonly LoggerInterface $logger,
        protected readonly EntityRepository $orderRepository,
        protected readonly EntityRepository $orderAddressRepository,
        protected readonly EntityRepository $orderLineItemRepository,
        protected readonly RouterInterface $router,
        protected readonly EntityRepository $languageRepository,
        protected readonly AbstractCartPersister $cartPersister,
        protected readonly ContainerInterface $container,
        protected readonly TranslatorInterface $translator,
        protected readonly EntityRepository $orderTransactionRepository,
        protected readonly RequestStack $requestStack,
        protected readonly AbstractSalesChannelContextFactory $salesChannelContextFactory,
        private readonly RecalculationService $recalculationService
    ) {
    }

    public function supports(PaymentHandlerType $type, string $paymentMethodId, Context $context): bool
    {
        return false;
    }

    /**
     * Update order state to "in progress" when payment is successful.
     */
    private function updateOrderStateToInProgress(OrderEntity $order, Context $context): void
    {
        try {
            $this->stateMachineRegistry->transition(
                new \Shopware\Core\System\StateMachine\Transition(
                    'order',
                    $order->getId(),
                    'process',
                    'stateId'
                ),
                $context
            );
        } catch (\Exception $e) {
            $this->logger->error("Error on updating order status ". $e->getMessage());
        }
    }

    /**
     * Load OrderTransaction and Order with related data.
     *
     * @param PaymentTransactionStruct $transaction
     * @param Context $context
     *
     * @return array{OrderTransactionEntity, OrderEntity, string|null, string|null}
     */
    private function loadOrderTransactionAndOrder(PaymentTransactionStruct $transaction, Context $context): array
    {
        $orderTransactionId = $transaction->getOrderTransactionId();

        $orderTransaction = $this->orderTransactionRepository
            ->search(new Criteria([$orderTransactionId]), $context)
            ->get($orderTransactionId);

        if (!$orderTransaction) {
            throw new AltaPayException("OrderTransaction not found.");
        }

        $orderId = $orderTransaction->getOrderId();

        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('currency');
        $criteria->addAssociation('language');
        $criteria->addAssociation('salesChannel');
        $criteria->addAssociation('customer');
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('deliveries');
        $criteria->addAssociation('billingAddress');
        $criteria->addAssociation('addresses');

        $order = $this->orderRepository->search($criteria, $context)->first();

        if (!$order) {
            throw new AltaPayException("Order not found.");
        }

        $billingAddress = $order->getBillingAddress();
        $countryStateId = $billingAddress?->getCountryStateId();

        $customer = $order->getOrderCustomer()?->getCustomer();
        $customerGroupId = $customer?->getGroupId();

        return [$orderTransaction, $order, $countryStateId, $customerGroupId];
    }


    public function pay(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
        ?Struct $validateStruct): ?RedirectResponse {
        $orderTransactionId = $transaction->getOrderTransactionId();
        [$orderTransaction, $order, $countryStateId, $customerGroupId]
            = $this->loadOrderTransactionAndOrder($transaction, $context);
        $currentRequest = $this->requestStack->getCurrentRequest();
        $contextToken   = $currentRequest->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN);

        $salesChannelContext = $this->salesChannelContextFactory->create(
            $contextToken,
            $order->getSalesChannelId(),
            [
                SalesChannelContextService::CURRENCY_ID => $order->getCurrencyId(),
                SalesChannelContextService::LANGUAGE_ID => $order->getLanguageId(),
                SalesChannelContextService::CUSTOMER_ID => $order->getOrderCustomer()->getCustomerId(),
                SalesChannelContextService::COUNTRY_STATE_ID => $countryStateId,
                SalesChannelContextService::CUSTOMER_GROUP_ID => $customerGroupId,
                SalesChannelContextService::PERMISSIONS => OrderConverter::ADMIN_EDIT_ORDER_PERMISSIONS,
                SalesChannelContextService::VERSION_ID => $context->getVersionId(),
            ]
        );

        $paymentMethod = $this->container->get('payment_method.repository')
            ->search(new Criteria([$orderTransaction->getPaymentMethodId()]), $context)
            ->first() ?? $salesChannelContext->getPaymentMethod();
        $terminal = $paymentMethod->getTranslated()['customFields'][self::ALTAPAY_TERMINAL_ID_CUSTOM_FIELD] ?? null;
        $salesChannelTerminal = $paymentMethod->getTranslated()['customFields'][self::ALTAPAY_SALES_CHANNEL_TERMINAL_ID] ?? null;

        if (!empty($salesChannelTerminal)) {
            $field = 'WexoAltaPay.config.' . $salesChannelTerminal;
            $salesChannelTerminalValue = $this->systemConfigService->get($field, $order->getSalesChannelId());

            if (!empty($salesChannelTerminalValue)) {
                $terminal = $salesChannelTerminalValue;
            }

        }

        $terminals = $this->getActiveTerminals($salesChannelContext);
        if (($key = array_search($terminal, $terminals)) !== false) {
            unset($terminals[$key]);
        }
        array_unshift($terminals, $terminal);

        // Keyed per terminal: a retry after a failed or cancelled payment may use another payment method,
        // and reusing the session created for the previous terminal opens the old payment window.
        $sessionKey = 'altapay_checkout_session_id_' . $order->getId() . '_' . $terminal;
        $altapaySessionId = null;

        try {
            $session = $this->requestStack->getSession();
            $altapaySessionId = $session->get($sessionKey);
        } catch (\Exception $e) {
            $session = null;
        }
        if (empty($altapaySessionId)) {
            $sessionIdentifier = Hasher::hash([
                'cartToken' => $order->getCustomFieldsValue(WexoAltaPay::ALTAPAY_CART_TOKEN),
                'orderId' => $order->getId(),
                'orderNumber' => $order->getOrderNumber(),
                'terminal' => $terminal,
            ]);
            $altapaySessionId = $this->checkoutSession(
                $sessionIdentifier,
                $terminals,
                $order->getSalesChannelId(),
                $order->getOrderNumber(),
                $order->getAmountTotal(),
                $order->getCurrency()->getIsoCode(),
                $terminal
            );

            if ($session && $altapaySessionId) {
                try {
                    $session->set($sessionKey, $altapaySessionId);
                } catch (\Exception $e) {
                    // Optional: Failure to store in session should not interrupt the payment flow.
                }
            }
        }

        $paymentRequestType = ($paymentMethod->getTranslated()['customFields'][self::ALTAPAY_AUTO_CAPTURE_CUSTOM_FIELD] ?? null) ? 'paymentAndCapture' : 'payment';

        $isApplePay = (bool)($paymentMethod->getTranslated()['customFields'][self::ALTAPAY_IS_APPLE_PAY_CUSTOM_FIELD] ?? false);
        if ($isApplePay) {
            $applePayCheckoutUrl = $this->router->generate(
                'altapay.applepay.checkout',
                [
                    'orderTransactionId' => $orderTransactionId,
                    'returnUrl'          => $transaction->getReturnUrl(),
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            );
            return new RedirectResponse($applePayCheckoutUrl);
        }

        if ($this->isGooglePayTerminal($order->getSalesChannelId(), (string)$terminal)) {
            return new RedirectResponse($this->router->generate(
                'altapay.googlepay.checkout',
                [
                    'orderTransactionId' => $orderTransactionId,
                    'returnUrl'          => $transaction->getReturnUrl(),
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            ));
        }

        try {
            $altaPayResponse = $this->createPaymentRequest(
                $order,
                $transaction->getReturnUrl(),
                $salesChannelContext,
                $terminal,
                $paymentRequestType,
                $altapaySessionId
            );
        } catch (GuzzleException $e) {
            throw PaymentException::asyncProcessInterrupted(
                $orderTransactionId,
                'Request error when creating payment request @ AltaPay' . PHP_EOL . $e->getMessage()
            );
        }
        if (!$altaPayResponse->Body?->Result) {
            throw PaymentException::asyncProcessInterrupted(
                $orderTransactionId,
                'An error occurred',
            );
        }
        return new RedirectResponse((string)$altaPayResponse->Body->Url, 302, [
            // In case someone wants to embed a payment window
            'X-Dynamic-JavaScript-Url' => (string)$altaPayResponse->DynamicJavascriptUrl
        ]);
    }
    /**
     * Get active terminals for the current sales channel, with fallback to global terminal if sales channel specific terminal is not set.
     *
     * @param SalesChannelContext $context
     *
     * @return array<int, string>
     */
    public function getActiveTerminals(SalesChannelContext $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('handlerIdentifier', PaymentService::class));
        $criteria->addFilter(new EqualsFilter('active', true));

        $paymentMethods = $this->container->get('payment_method.repository')
            ->search($criteria, $context->getContext())
            ->getEntities();

        $terminals = [];
        foreach ($paymentMethods as $paymentMethod) {
            $terminal = $paymentMethod->getTranslated()['customFields'][self::ALTAPAY_TERMINAL_ID_CUSTOM_FIELD] ?? null;
            $salesChannelTerminal = $paymentMethod->getTranslated()['customFields'][self::ALTAPAY_SALES_CHANNEL_TERMINAL_ID] ?? null;

            if (!empty($salesChannelTerminal)) {
                $field = 'WexoAltaPay.config.' . $salesChannelTerminal;
                $salesChannelTerminalValue = $this->systemConfigService->get($field, $context->getSalesChannelId());

                if (!empty($salesChannelTerminalValue)) {
                    $terminal = $salesChannelTerminalValue;
                }
            }

            if (!empty($terminal)) {
                $terminals[] = $terminal;
            }
        }

        return array_unique($terminals);
    }

    /**
     *  Creates or retrieves an AltaPay checkout session.
     *
     * @throws GuzzleException
     * @param string $sessionId
     * @param array<int, string> $terminals
     * @param string $salesChannelId
     * @param string $shopOrderId
     * @param float $amount
     * @param string $currency
     * @param string $terminal
     *
     * @return string|null
     */
    public function checkoutSession(
        string $sessionId,
        array $terminals,
        string $salesChannelId,
        string $shopOrderId,
        float $amount,
        string $currency,
        string $terminal
    ): ?string {
        try {
            $response = $this->getAltaPayClient($salesChannelId)->request('POST', 'checkoutSession', [
                'form_params' => [
                    'session_id' => $sessionId,
                    'terminals' => $terminals,
                    'shop_orderid' => $shopOrderId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'terminal' => $terminal,
                ]
            ]);

            $xml = new SimpleXMLElement($response->getBody()->getContents());

            if ($xml->Body->Session->Id) {
                return (string)$xml->Body->Session->Id;
            }
        } catch (\Exception $e) {
            $this->logger->error('AltaPay CheckoutSession error: ' . $e->getMessage(), [
                'exception' => $e,
                'shopOrderId' => $shopOrderId,
                'sessionId' => $sessionId,
            ]);
        }

        return null;
    }

    /**
     * This method will be called after redirect from the external payment provider.
     */
    public function finalize(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context
    ): void {
        [$orderTransaction, $order, $countryStateId, $customerGroupId] =
            $this->loadOrderTransactionAndOrder($transaction, $context);

        $salesChannelContext = $this->salesChannelContextFactory->create(
            $order->getDeepLinkCode() ?? $orderTransaction->getOrderId(),
            $order->getSalesChannelId(),
            [
                SalesChannelContextService::CURRENCY_ID => $order->getCurrencyId(),
                SalesChannelContextService::LANGUAGE_ID => $order->getLanguageId(),
                SalesChannelContextService::CUSTOMER_ID => $order->getOrderCustomer()->getCustomerId(),
                SalesChannelContextService::COUNTRY_STATE_ID => $countryStateId,
                SalesChannelContextService::CUSTOMER_GROUP_ID => $customerGroupId,
                SalesChannelContextService::PERMISSIONS => OrderConverter::ADMIN_EDIT_ORDER_PERMISSIONS,
                SalesChannelContextService::VERSION_ID => $context->getVersionId(),
            ]
        );

        $allRequestParams = array_merge($request->query->all(), $request->request->all());
        $xmlString        = $request->get('xml');

        // For Apple Pay / Google Pay payments the XML result is stored in the session
        if (empty($xmlString)) {
            $sessionKey = self::ALTAPAY_APPLE_PAY_RESULT_PREFIX . $transaction->getOrderTransactionId();
            try {
                $session    = $this->requestStack->getSession();
                $storedData = $session->get($sessionKey);
                if ($storedData) {
                    $xmlString        = $storedData['xml'];
                    $allRequestParams = array_merge($allRequestParams, $storedData['params'] ?? []);
                    $session->remove($sessionKey);
                }
            } catch (\Exception $e) {
                $this->logger->warning('Apple Pay: failed to restore stored payment result from session: ' . $e->getMessage());
            }
        }

        $this->transactionCallback(
            new SimpleXMLElement($xmlString),
            $order,
            $orderTransaction,
            $salesChannelContext,
            $allRequestParams
        );
    }

    /**
     * Called upon receiving ok,open,notification,fail callback.
     * Marks authorized/paid if gateway transaction's ReservedAmount/CapturedAmount > 0.
     * Ignores if Result is Open.
     * Marks cancelled/failed based on Result in the xml body.
     * Does not perform capture on require_capture = 'true' when called from callback notification.
     */

    public function transactionCallback(
        SimpleXMLElement $result,
        OrderEntity $order,
        OrderTransactionEntity $transaction,
        SalesChannelContext $salesChannelContext,
        array $allRequestParams,
        bool $is_notification = false
    ): void {
        $status = (string)$result->Body?->Result;
        if (
            ($allRequestParams['type'] == 'paymentAndCapture' and $result->Body?->Transactions?->Transaction?->CapturedAmount > 0)
            or
            ($allRequestParams['type'] == 'payment' and $result->Body?->Transactions?->Transaction?->ReservedAmount > 0)
        ) {
            $status = "Success";
        }
        $customFields = $order->getCustomFields() ?? [];
        $orderStatus  = $customFields[self::ALTAPAY_ORDER_STATUS] ?? null;

        if ($orderStatus === 'processed') {
            return;
        }

        if ($status === "Open" || $status === "Success") {
            $altaPayTransactionId     = (string)$result->Body->Transactions->Transaction->TransactionId;
            $altaPayPaymentSchemeName = (string)$result->Body->Transactions->Transaction->PaymentSchemeName;
            $altaPayPaymentNature     = (string)$result->Body->Transactions->Transaction->PaymentNature;
            $altaPayPaymentId         = (string)$result->Body->Transactions->Transaction->PaymentId;

            $this->orderRepository->update([
                [
                    'id' => $order->getId(),
                    'customFields' => [
                        self::ALTAPAY_TRANSACTION_ID_CUSTOM_FIELD => $altaPayTransactionId,
                        self::ALTAPAY_TRANSACTION_PAYMENT_SCHEME_NAME_CUSTOM_FIELD => $altaPayPaymentSchemeName,
                        self::ALTAPAY_TRANSACTION_PAYMENT_NATURE_CUSTOM_FIELD => $altaPayPaymentNature,
                        self::ALTAPAY_PAYMENT_ID_CUSTOM_FIELD => $altaPayPaymentId,
                        self::ALTAPAY_ORDER_STATUS => 'processed'
                    ],
                ]
            ], $salesChannelContext->getContext());
        }
        switch ($status) {
            case "Open":
                break;
            case "Success":
                // Delete cart when either customer or AltaPay reaches this page.
                $cartToken = $order->getCustomFieldsValue(field: WexoAltaPay::ALTAPAY_CART_TOKEN);
                if (!empty($cartToken)) {
                    $this->cartPersister->delete(
                        $cartToken,
                        $salesChannelContext
                    );
                }
                $updateOrderStateAfterPayment = $this->systemConfigService->getBool('WexoAltaPay.config.updateOrderStateAfterPayment', $salesChannelContext->getSalesChannelId());
                $stateMachineState = $transaction->getStateMachineState();
                // Handle case when state machine state is null - force status update
                if (!$stateMachineState) {
                    try {
                        // Force the transaction to open state first, then process
                        $this->orderTransactionStateHandler->reopen(
                            $transaction->getId(),
                            $salesChannelContext->getContext()
                        );

                        // Now process to in_progress
                        $this->orderTransactionStateHandler->process(
                            $transaction->getId(),
                            $salesChannelContext->getContext()
                        );

                        // Handle payment status
                        if ($result->Body->Transactions->Transaction->CapturedAmount > 0) {
                            $this->orderTransactionStateHandler->paid(
                                $transaction->getId(),
                                $salesChannelContext->getContext()
                            );

                            if ($updateOrderStateAfterPayment) {
                                // Update order state to "in progress"
                                $this->updateOrderStateToInProgress($order, $salesChannelContext->getContext());
                            }
                        } elseif ($result->Body->Transactions->Transaction->ReservedAmount > 0) {
                            $this->orderTransactionStateHandler->authorize(
                                $transaction->getId(),
                                $salesChannelContext->getContext()
                            );

                            if ($updateOrderStateAfterPayment) {
                                // Update order state to "in progress"
                                $this->updateOrderStateToInProgress($order, $salesChannelContext->getContext());
                            }
                        }
                    } catch (\Exception $e) {
                        $this->logger->error("order transaction state error:". $e->getMessage());
                    }
                    break;
                }

                if ($stateMachineState->getTechnicalName() !== OrderTransactionStates::STATE_OPEN) {
                    break;
                }
                $this->orderTransactionStateHandler->process(
                    $transaction->getId(),
                    $salesChannelContext->getContext()
                );

                if ($result->Body->Transactions->Transaction->CapturedAmount > 0) {
                    $this->orderTransactionStateHandler->paid(
                        $transaction->getId(),
                        $salesChannelContext->getContext()
                    );
                    if ($updateOrderStateAfterPayment) {
                        // Update order state to "in progress"
                        $this->updateOrderStateToInProgress($order, $salesChannelContext->getContext());
                    }
                } elseif (!$is_notification and $allRequestParams['type'] == 'paymentAndCapture' and $allRequestParams['require_capture'] == 'true') {
                    $captureResponse = $this->captureReservation($order, $salesChannelContext->getSalesChannelId(), (string)$result->Body->Transactions->Transaction->TransactionId);
                    $captureResponseAsXml = new SimpleXMLElement($captureResponse->getBody()->getContents());
                    if ((string)$captureResponseAsXml->Body?->Result === "Success") {
                        $this->orderTransactionStateHandler->paid(
                            $transaction->getId(),
                            $salesChannelContext->getContext()
                        );
                    }
                } elseif ($result->Body->Transactions->Transaction->ReservedAmount > 0) {
                    $this->orderTransactionStateHandler->authorize(
                        $transaction->getId(),
                        $salesChannelContext->getContext()
                    );
                    if ($updateOrderStateAfterPayment) {
                        // Update order state to "in progress"
                        $this->updateOrderStateToInProgress($order, $salesChannelContext->getContext());
                    }
                }
                break;
            case "Cancel":
                throw PaymentException::customerCanceled(
                    $transaction->getId(),
                    "Transaction was cancelled in AltaPay"
                );
            // From the docs it seems like the body can potentially be empty, in which case the header still has data.
            case "":
            case "Error":
            case "Fail":
            default:
                throw PaymentException::asyncProcessInterrupted(
                    $transaction->getId(),
                    (string)$result->Body?->MerchantErrorMessage
                    ?? (string)$result->APIResponse?->Header?->ErrorMessage
                );
        }

        $surchargeAmount = (float)$result->Body->Transactions->Transaction->SurchargeAmount;
        $paymentMethod = $salesChannelContext->getPaymentMethod();
        $surchargeEnabled = (bool)(($paymentMethod->getTranslated()['customFields'][self::ALTAPAY_SURCHARGE_CUSTOM_FIELD] ?? null));

        if ($surchargeEnabled && $surchargeAmount > 0) {
        $orderId       = $order->getId();
        $systemContext = Context::createDefaultContext();

        $versionId      = $this->orderRepository->createVersion($orderId, $systemContext);
        $versionContext = $systemContext->createWithVersionId($versionId);

        $lineItemId = Uuid::randomHex();
        $identifier = 'altapay_fee_' . $lineItemId;

        $this->orderLineItemRepository->upsert([[
            'id' => $lineItemId,
            'versionId' => $versionId,
            'orderId' => $orderId,
            'orderVersionId' => $versionId,
            'type' => 'custom',
            'identifier' => $identifier,
            'label' => $this->translator->trans('altapay.gateway.surcharge'),
            'quantity' => 1,
            'price' => [
            'unitPrice' => $surchargeAmount,
            'totalPrice' => $surchargeAmount,
            'quantity' => 1,
            'calculatedTaxes' => [['tax' => 0.0, 'taxRate' => 0.0, 'price' => $surchargeAmount]],
            'taxRules' => [['taxRate' => 0.0, 'percentage' => 100.0]],
            ],
            'priceDefinition' => [
            'type' => 'quantity',
            'price' => $surchargeAmount,
            'quantity' => 1,
            'taxRules' => [['taxRate' => 0.0, 'percentage' => 100.0]]
            ]
        ]], $versionContext);

        $this->recalculationService->recalculate($orderId, $versionContext);

        $this->orderRepository->merge($versionId, $systemContext);
        }
    }

    public function getAltaPayClient(string $salesChannelId): Client
    {
        return $this->buildAltaPayClient($salesChannelId);
    }

    private function buildAltaPayClient(?string $salesChannelId): Client
    {
        $paymentEnvironment = (string) $this->systemConfigService->get('WexoAltaPay.config.paymentEnvironment', $salesChannelId);
        $shopName = (string) $this->systemConfigService->get('WexoAltaPay.config.shopName', $salesChannelId);
        $gatewayUrl = (string) $this->systemConfigService->get('WexoAltaPay.config.gatewayUrl', $salesChannelId);
        $username = $this->systemConfigService->get('WexoAltaPay.config.username', $salesChannelId);
        $password = $this->systemConfigService->get('WexoAltaPay.config.password', $salesChannelId);

        // Default behavior: expand $PLACEHOLDER$ with shopName.
        // Override behavior: if a Gateway URL is configured, it overrides the shopName.
        // The merchant/API/ path is appended automatically.
        if (!empty($gatewayUrl)) {
            $gatewayUrl = trim($gatewayUrl);
            if (preg_match('#^http://#i', $gatewayUrl)) {
                $gatewayUrl = 'https://' . substr($gatewayUrl, 7);
            } elseif (!preg_match('#^https://#i', $gatewayUrl)) {
                $gatewayUrl = 'https://' . ltrim($gatewayUrl, '/');
            }
            $baseUri = rtrim($gatewayUrl, '/') . '/merchant/API/';
        } else {
            $baseUri = str_replace('$PLACEHOLDER$', $shopName, $paymentEnvironment);
        }

        return new Client([
            'base_uri' => $baseUri,
            'auth' => [
                $username,
                $password
            ]
        ]);
    }

    /**
     * Escape hatch that can be overridden for custom line items.
     */
    public function getUnknownLineItemFormat(OrderEntity $order, OrderLineItemEntity $lineItem, ?string $gatewayItemId = null): array
    {
        return [
            'description' => $lineItem->getLabel(),
            'itemId' => $gatewayItemId ?? $lineItem->getId(),
            'quantity' => $lineItem->getQuantity(),
            'unitPrice' => $lineItem->getPrice()?->getUnitPrice() ?? 0.0,
            'taxAmount' => $lineItem->getPrice()?->getCalculatedTaxes()->getAmount() ?? 0.0,
            'discount' => 0,
            'goodsType' => match ($lineItem->getType()) {
                LineItem::PRODUCT_LINE_ITEM_TYPE,
                LineItem::CONTAINER_LINE_ITEM,
                LineItem::CUSTOM_LINE_ITEM_TYPE => 'item',
                LineItem::CREDIT_LINE_ITEM_TYPE,
                LineItem::DISCOUNT_LINE_ITEM,
                LineItem::PROMOTION_LINE_ITEM_TYPE => 'handling',
            }
        ];
    }

    /**
     * @see https://documentation.altapay.com/Content/Ecom/API/API%20Methods/createPaymentRequest.htm
     * @throws GuzzleException
     */
    public function createPaymentRequest(
        OrderEntity $order,
        string      $returnUrl,
        SalesChannelContext $context,
        string      $terminal,
        string $paymentRequestType,
        string $sessionId = null,
        string $providerData = null
    ): SimpleXMLElement {
        $orderLines = [];
        $itemIdCounter = 0;
        foreach ($order->getLineItems() as $lineItem) {
            $unitTaxRate = $lineItem->getPrice()?->getCalculatedTaxes()->getAmount() / $lineItem->getQuantity();

            $unitPrice = round(($lineItem->getPrice()?->getUnitPrice() ?? 0.0) - ($unitTaxRate ?? 0.0), 2);

            if (empty($unitPrice)) {
                continue;
            }

            $taxAmount = $lineItem->getPrice()?->getCalculatedTaxes()->getAmount() ?? 0.0;
            $gatewayItemId = 'item-' . (++$itemIdCounter);

            $orderLines[] = match ($lineItem->getType()) {
                LineItem::PRODUCT_LINE_ITEM_TYPE,
                LineItem::CONTAINER_LINE_ITEM,
                LineItem::CUSTOM_LINE_ITEM_TYPE,
                LineItem::CREDIT_LINE_ITEM_TYPE,
                LineItem::DISCOUNT_LINE_ITEM,
                LineItem::PROMOTION_LINE_ITEM_TYPE => [
                    'description' => $lineItem->getLabel(),
                    'itemId' => $gatewayItemId,
                    'quantity' => $lineItem->getQuantity(),
                    'unitPrice' => $unitPrice,
                    'taxAmount' => $taxAmount,
                    'discount' => 0,
                    'goodsType' => match ($lineItem->getType()) {
                        LineItem::PRODUCT_LINE_ITEM_TYPE,
                        LineItem::CONTAINER_LINE_ITEM,
                        LineItem::CUSTOM_LINE_ITEM_TYPE => 'item',
                        LineItem::CREDIT_LINE_ITEM_TYPE,
                        LineItem::DISCOUNT_LINE_ITEM,
                        LineItem::PROMOTION_LINE_ITEM_TYPE => 'handling',
                    }
                ],
                default => $this->getUnknownLineItemFormat($order, $lineItem, $gatewayItemId)
            };
        }
        $shippingIdCounter = 0;
        foreach ($order->getDeliveries() as $delivery) {
            $netUnitPrice = round($delivery->getShippingCosts()->getUnitPrice()
                - $delivery->getShippingCosts()->getCalculatedTaxes()->getAmount(), 2);

            if (empty($netUnitPrice)) {
                continue;
            }

            $taxAmount = $delivery->getShippingCosts()->getCalculatedTaxes()->getAmount();

            $orderLines[] = [
                'description' => $delivery->getShippingMethod()?->getDescription() ?? 'Shipping',
                'itemId' => 'shipping-' . (++$shippingIdCounter),
                'quantity' => 1,
                'unitPrice' => $netUnitPrice,
                'taxAmount' => $taxAmount,
                'discount' => 0,
                'goodsType' => 'shipment'
            ];
        }

        $totalAmount = round($order->getAmountTotal(), 2);
        $orderLinesTotal = 0;
        foreach ($orderLines as $orderLine) {
            $orderLinePriceWithTax = ($orderLine['unitPrice'] * $orderLine['quantity']) + $orderLine['taxAmount'];
            $orderLinesTotal += $orderLinePriceWithTax - ($orderLinePriceWithTax * ($orderLine['discount'] / 100));
        }

        $compensationAmount = round(($totalAmount - $orderLinesTotal), 3);
        if ($compensationAmount != 0) {
            $orderLines[] = [
                'description' => "compensation",
                'itemId' => "comp-amount",
                'quantity' => 1,
                'unitPrice' => $compensationAmount,
                'taxAmount' => 0,
                'discount' => 0,
                'goodsType' => 'handling'
            ];
        }

        $customer = $order->getOrderCustomer();

        $gatewayStyleUrl = $this->router->generate(
            name: 'altapay.gateway.styling',
            referenceType: UrlGeneratorInterface::ABSOLUTE_URL
        );

        parse_str(parse_url($returnUrl, PHP_URL_QUERY), $params);

        $gatewayErrorUrl = $this->router->generate(
            name: 'altapay.gateway.error',
            parameters: $params,
            referenceType: UrlGeneratorInterface::ABSOLUTE_URL
        );

        $gatewayNotificationUrl = $this->router->generate(
            name: 'altapay.gateway.notification',
            parameters: $params,
            referenceType: UrlGeneratorInterface::ABSOLUTE_URL
        );

        $gatewayRedirectUrl = $this->router->generate(
            name: 'altapay.gateway.redirect',
            referenceType: UrlGeneratorInterface::ABSOLUTE_URL
        );

        $billingAddress = $order->getBillingAddress();
        $shippingAddress = $order->getAddresses()->first();

        if ($order->getLanguage()) {
            $criteria = new Criteria();
            $criteria->addFilter(new EqualsFilter('id', $order->getLanguage()->getId()));
            $criteria->addAssociation('locale');

            /** @var LanguageEntity $languageEntity */
            $languageEntity = $this->languageRepository->search(
                $criteria,
                $context->getContext()
            )->get($order->getLanguageId());
            $languageCode = substr($languageEntity->getLocale()->getCode(), 0, 2);
        }

        $salesChannelId = $context->getSalesChannelId();

        $formParams = [
          'type' => $paymentRequestType,
          'terminal' => $terminal,
          'language' => $languageCode ?? 'en',
          'shop_orderid' => $order->getOrderNumber(),
          'amount' => $totalAmount,
          'currency' => $order->getCurrency()->getIsoCode(),
          'config' => [
            'callback_ok' => $returnUrl,
            'callback_fail' => $gatewayErrorUrl,
            'callback_open' => $returnUrl,
            'callback_form' => $gatewayStyleUrl,
            'callback_notification' => $gatewayNotificationUrl,
            'callback_redirect' => $gatewayRedirectUrl,
          ],
          'orderLines' => $orderLines,
          'customer_info' => [
            'username' => $customer->getCustomerNumber(),
            'shipping_lastname' => $shippingAddress->getLastName(),
            'shipping_firstname' => $shippingAddress->getFirstName(),
            'shipping_address' => $shippingAddress->getStreet(),
            'shipping_postal' => $shippingAddress->getZipcode(),
            'shipping_region' => $shippingAddress->getCountryState()?->getName() ?? '',
            'shipping_country' => $context->getShippingLocation()?->getCountry()?->getIso(),
            'shipping_city' => $shippingAddress->getCity(),
            'email' => $customer->getEmail(),
            'customer_phone' => $billingAddress->getPhoneNumber() ?? '',
            'birthdate' => $customer->getCustomer()?->getBirthday()?->format('Y-m-d') ?? '',
            'billing_lastname' => $billingAddress->getLastName(),
            'billing_firstname' => $billingAddress->getFirstName(),
            'billing_address' => $billingAddress->getStreet(),
            'billing_city' => $billingAddress->getCity(),
            'billing_region' => $billingAddress->getCountryState()?->getName() ?? '',
            'billing_postal' => $billingAddress->getZipcode(),
            'billing_country' => $billingAddress->getCountry()?->getIso() ?? $context->getCustomer()?->getActiveBillingAddress()?->getCountry()?->getIso(),
          ],
          'transaction_info' => [
            'ecomPlatform' => 'Shopware',
            'ecomVersion' => WexoAltaPay::getShopwareVersionFromComposer($this->container),
            'ecomPluginName' => WexoAltaPay::ALTAPAY_PLUGIN_NAME,
            'ecomPluginVersion' => WexoAltaPay::ALTAPAY_PLUGIN_VERSION,
            'otherInfo' => WexoAltaPay::getShopName($this->systemConfigService, $salesChannelId),
          ]
        ];

        if ($sessionId) {
            $formParams['session_id'] = $sessionId;
        }

        if ($providerData !== null) {
            $formParams['provider_data'] = $providerData;
        }

        $checkoutStyle = $this->systemConfigService->get('WexoAltaPay.config.checkoutStyle', $salesChannelId);
        if (!empty($checkoutStyle)) {
          $formParams['form_template'] = $checkoutStyle;
        }

        $response = $this->getAltaPayClient($salesChannelId)->request('POST', 'createPaymentRequest', [
            'form_params' => $formParams
        ]);

        return new SimpleXMLElement($response->getBody()->getContents());
    }

    /**
     * Load Apple Pay config (terminal, label, networks) from a payment method ID directly.
     *
     * @throws \RuntimeException
     */
    public function getApplePayConfigByPaymentMethodId(
        string $paymentMethodId,
        Context $context,
        string $salesChannelId
    ): array {
        $criteria      = new Criteria([$paymentMethodId]);
        $paymentMethod = $this->container->get('payment_method.repository')
            ->search($criteria, $context)
            ->first();

        if (!$paymentMethod) {
            throw new AltaPayException('Payment method not found: ' . $paymentMethodId);
        }

        $customFields = $paymentMethod->getTranslated()['customFields'] ?? [];

        if (empty($customFields[self::ALTAPAY_IS_APPLE_PAY_CUSTOM_FIELD])) {
            throw new AltaPayException('Payment method is not an Apple Pay terminal: ' . $paymentMethodId);
        }

        $terminal             = $customFields[self::ALTAPAY_TERMINAL_ID_CUSTOM_FIELD] ?? null;
        $salesChannelTerminal = $customFields[self::ALTAPAY_SALES_CHANNEL_TERMINAL_ID] ?? null;

        if (!empty($salesChannelTerminal)) {
            $field                     = 'WexoAltaPay.config.' . $salesChannelTerminal;
            $salesChannelTerminalValue = $this->systemConfigService->get($field, $salesChannelId);
            if (!empty($salesChannelTerminalValue)) {
                $terminal = $salesChannelTerminalValue;
            }
        }

        if (empty($terminal)) {
            throw new AltaPayException(
                'Apple Pay terminal is not configured. Please set the AltaPay Terminal ID on the payment method "'
                . ($paymentMethod->getName() ?? $paymentMethodId) . '" in the Shopware admin.'
            );
        }

        return [
            'terminal'      => $terminal,
            'applePayLabel' => (string)($paymentMethod->getTranslated()['name'] ?? $paymentMethod->getName() ?? 'Payment'),
            'networks'      => array_values(array_filter(array_map('trim',
                explode(',', $customFields[self::ALTAPAY_APPLE_PAY_NETWORKS_CUSTOM_FIELD] ?? 'visa,masterCard,amex')
            ))),
        ];
    }

    /**
     * Load all Apple Pay configuration needed for the checkout page, merchant validation,
     * and payment authorisation. Reads fresh from the DB — no session dependency.
     *
     * @throws \RuntimeException
     */
    public function getApplePayConfig(string $orderTransactionId, Context $context): array
    {
        $criteria = new Criteria([$orderTransactionId]);
        $orderTransaction = $this->orderTransactionRepository->search($criteria, $context)->get($orderTransactionId);

        if (!$orderTransaction) {
            throw new AltaPayException('OrderTransaction not found: ' . $orderTransactionId);
        }

        $orderId  = $orderTransaction->getOrderId();
        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('currency');
        $criteria->addAssociation('billingAddress.country');
        $criteria->addAssociation('salesChannel');

        $order = $this->orderRepository->search($criteria, $context)->first();
        if (!$order) {
            throw new AltaPayException('Order not found for transaction: ' . $orderTransactionId);
        }

        $pmCriteria    = new Criteria([$orderTransaction->getPaymentMethodId()]);
        $paymentMethod = $this->container->get('payment_method.repository')
            ->search($pmCriteria, $context)
            ->first();

        $customFields = ($paymentMethod ? $paymentMethod->getTranslated()['customFields'] : null) ?? [];

        $terminal             = $customFields[self::ALTAPAY_TERMINAL_ID_CUSTOM_FIELD] ?? null;
        $salesChannelTerminal = $customFields[self::ALTAPAY_SALES_CHANNEL_TERMINAL_ID] ?? null;

        if (!empty($salesChannelTerminal)) {
            $field                     = 'WexoAltaPay.config.' . $salesChannelTerminal;
            $salesChannelTerminalValue = $this->systemConfigService->get($field, $order->getSalesChannelId());
            if (!empty($salesChannelTerminalValue)) {
                $terminal = $salesChannelTerminalValue;
            }
        }

        $paymentMethodName = $paymentMethod
            ? ($paymentMethod->getTranslated()['name'] ?? $paymentMethod->getName())
            : null;
        $applePayLabel     = (string)$paymentMethodName ?: $order->getSalesChannel()?->getName() ?: 'Payment';
        $networksRaw        = (string)($customFields[self::ALTAPAY_APPLE_PAY_NETWORKS_CUSTOM_FIELD] ?? 'visa,masterCard,amex');
        $networks           = array_values(array_filter(array_map('trim', explode(',', $networksRaw))));
        $paymentRequestType = ($customFields[self::ALTAPAY_AUTO_CAPTURE_CUSTOM_FIELD] ?? false) ? 'paymentAndCapture' : 'payment';

        return [
            'orderTransactionId' => $orderTransactionId,
            'orderId'            => $order->getId(),
            'terminal'           => $terminal,
            'paymentRequestType' => $paymentRequestType,
            'amount'             => (string)round($order->getAmountTotal(), 2),
            'currency'           => $order->getCurrency()->getIsoCode(),
            'countryCode'        => $order->getBillingAddress()?->getCountry()?->getIso() ?? 'US',
            'salesChannelId'     => $order->getSalesChannelId(),
            'applePayLabel'      => $applePayLabel,
            'supportedNetworks'  => $networks,
        ];
    }

    /**
     * Validate an Apple Pay merchant session via AltaPay's cardWalletSession API.
     *
     * @see https://documentation.altapay.com/Content/Ecom/API/API%20Methods/cardWalletSession.htm
     * @throws GuzzleException
     */
    public function cardWalletSession(
        string $validationUrl,
        string $terminal,
        string $domain,
        string $salesChannelId
    ): string {
        $response = $this->getAltaPayClient($salesChannelId)->request('POST', 'cardWallet/session', [
            'form_params' => [
                'terminal'      => $terminal,
                'validationUrl' => $validationUrl,
                'domain'        => $domain,
            ]
        ]);

        $xml = new SimpleXMLElement($response->getBody()->getContents());

        if ((string)$xml->Body->Result !== 'Success') {
            throw new AltaPayException(
                'Apple Pay merchant validation failed: '
                . ((string)($xml->Body->MerchantErrorMessage ?? $xml->Header->ErrorMessage ?? 'Unknown error'))
            );
        }

        return (string)$xml->Body->ApplePaySession;
    }

    /**
     * Process an Apple Pay payment token via AltaPay's createPaymentRequest with provider_data.
     *
     * @throws GuzzleException|\RuntimeException
     * @return string The returnUrl that the browser should navigate to (Shopware's finalize URL).
     */
    public function processApplePayPayment(
        string $orderTransactionId,
        string $providerData,
        string $returnUrl,
        Context $context
    ): string {
        $config = $this->getApplePayConfig($orderTransactionId, $context);

        $criteria = new Criteria([$config['orderId']]);
        $criteria->addAssociation('currency');
        $order = $this->orderRepository->search($criteria, $context)->first();
        if (!$order) {
            throw new AltaPayException('Order not found.');
        }

        $amount      = number_format((float)$order->getAmountTotal(), 2, '.', '');
        $currency    = $order->getCurrency()?->getIsoCode() ?? 'EUR';
        $shopOrderId = $order->getOrderNumber();

        // --- Call AltaPay cardWallet/authorize ---
        $response = $this->getAltaPayClient($config['salesChannelId'])->request('POST', 'cardWallet/authorize', [
            'form_params' => [
                'provider_data' => $providerData,
                'terminal'      => $config['terminal'],
                'shop_orderid'  => $shopOrderId,
                'amount'        => $amount,
                'currency'      => $currency,
            ]
        ]);

        $altaPayResponse = new SimpleXMLElement($response->getBody()->getContents());

        $result = strtolower((string)($altaPayResponse->Body?->Result ?? ''));
        if (!in_array($result, ['success', 'open'], true)) {
            throw new AltaPayException(
                'AltaPay Apple Pay payment failed: '
                . ((string)($altaPayResponse->Body?->MerchantErrorMessage ?? $altaPayResponse->Header?->ErrorMessage ?? 'Unknown error'))
            );
        }

        // --- Store XML result in session so finalize() can read it ---
        $xmlString = $altaPayResponse->asXML();
        $resultKey = self::ALTAPAY_APPLE_PAY_RESULT_PREFIX . $orderTransactionId;
        try {
            $session = $this->requestStack->getSession();
            $session->set($resultKey, [
                'xml'    => $xmlString,
                'params' => [
                    'type'            => $config['paymentRequestType'] ?? 'payment',
                    'require_capture' => 'false',
                ],
            ]);
        } catch (\Exception $e) {
            $this->logger->warning('Apple Pay: could not store payment result in session: ' . $e->getMessage());
        }

        return $returnUrl;
    }

    /**
     * Order and terminal data plus the Google Pay sheet config for the fallback checkout page.
     */
    public function getGooglePayConfig(string $orderTransactionId, Context $context): array
    {
        $config = $this->getApplePayConfig($orderTransactionId, $context);

        if (empty($config['terminal'])) {
            throw new AltaPayException('Google Pay terminal is not configured.');
        }

        $wallet = $this->getTerminalWalletConfig(
            $config['salesChannelId'],
            $config['terminal'],
            self::ALTAPAY_GOOGLE_PAY_IDENTIFIER
        );

        if ($this->isGooglePayMerchantMissing($wallet)) {
            $this->logger->error('AltaPay Google Pay: no merchant ID in the terminal data.', [
                'terminal' => $config['terminal'],
                'wallet'   => $wallet,
            ]);
            throw new AltaPayException(
                'Google Pay merchant ID is missing on AltaPay terminal "' . $config['terminal']
                . '". Check that the terminal has a Google Pay merchant configuration at AltaPay.'
            );
        }

        return [
            'orderTransactionId' => $config['orderTransactionId'],
            'orderId'            => $config['orderId'],
            'terminal'           => $config['terminal'],
            'paymentRequestType' => $config['paymentRequestType'],
            'amount'             => number_format((float)$config['amount'], 2, '.', ''),
            'currency'           => $config['currency'],
            'countryCode'        => $config['countryCode'],
            'salesChannelId'     => $config['salesChannelId'],
        ] + $this->buildGooglePayWalletConfig($wallet, $config['applePayLabel']);
    }

    /**
     * The merchant ID is only required in production.
     *
     * @param array{environment?: string, merchantId?: string} $wallet
     */
    private function isGooglePayMerchantMissing(array $wallet): bool
    {
        return strtoupper((string)($wallet['environment'] ?? '')) === 'PRODUCTION'
            && empty($wallet['merchantId']);
    }

    /**
     * Google Pay sheet config from a terminal's wallet entry.
     *
     * @param array{environment?: string, merchantId?: string, merchantName?: string, schemes?: string[]} $wallet
     */
    private function buildGooglePayWalletConfig(array $wallet, string $fallbackName): array
    {
        $isProduction = strtoupper((string)($wallet['environment'] ?? '')) === 'PRODUCTION';

        return [
            'environment'       => $isProduction ? 'PRODUCTION' : 'TEST',
            'merchantId'        => $isProduction ? (string)($wallet['merchantId'] ?? '') : '',
            'merchantName'      => (string)($wallet['merchantName'] ?? '') ?: $fallbackName,
            'gateway'           => self::ALTAPAY_GOOGLE_PAY_GATEWAY,
            'gatewayMerchantId' => (string)($wallet['merchantId'] ?? ''),
            'allowedNetworks'   => $this->mapGooglePayNetworks($wallet['schemes'] ?? []),
            'authMethods'       => ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
        ];
    }

    /**
     * Wallet config of a terminal from the synced AltaPay terminal data.
     *
     * @return array{environment: string, merchantId: string, merchantName: string, schemes: string[]}
     */
    public function getTerminalWalletConfig(string $salesChannelId, string $terminalName, string $identifier): array
    {
        $terminal = $this->loadTerminals($salesChannelId, $terminalName)[$terminalName] ?? null;
        if ($terminal === null) {
            throw new AltaPayException('Terminal not found at AltaPay: ' . $terminalName);
        }

        return ($terminal['wallets'][strtolower($identifier)] ?? ['environment' => '', 'merchantId' => '', 'merchantName' => ''])
            + ['schemes' => $terminal['schemes']];
    }

    /**
     * Whether the terminal's primary method at AltaPay is Google Pay.
     */
    public function isGooglePayTerminal(string $salesChannelId, string $terminalName): bool
    {
        if ($terminalName === '') {
            return false;
        }

        try {
            $terminal = $this->loadTerminals($salesChannelId, $terminalName)[$terminalName] ?? null;

            if ($terminal === null) {
                return false;
            }

            // Primary method decides; the wallet entry is only a fallback when none is reported.
            if ($terminal['primary'] !== '') {
                return strcasecmp($terminal['primary'], self::ALTAPAY_GOOGLE_PAY_IDENTIFIER) === 0;
            }

            return isset($terminal['wallets'][strtolower(self::ALTAPAY_GOOGLE_PAY_IDENTIFIER)]);
        } catch (\Throwable $e) {
            $this->logger->warning('AltaPay getTerminals failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Google Pay methods among the given payment methods, with their sheet config.
     *
     * @param iterable<\Shopware\Core\Checkout\Payment\PaymentMethodEntity> $paymentMethods
     * @return array<int, array<string, mixed>>
     */
    public function getGooglePayMethods(iterable $paymentMethods, SalesChannelContext $context): array
    {
        $methods = [];
        foreach ($paymentMethods as $method) {
            if ($method->getHandlerIdentifier() !== self::class) {
                continue;
            }

            $customFields = $method->getTranslated()['customFields'] ?? $method->getCustomFields() ?? [];
            $terminal     = $customFields[self::ALTAPAY_TERMINAL_ID_CUSTOM_FIELD] ?? null;
            $scTerminal   = $customFields[self::ALTAPAY_SALES_CHANNEL_TERMINAL_ID] ?? null;

            if (!empty($scTerminal)) {
                $value = $this->systemConfigService->get('WexoAltaPay.config.' . $scTerminal, $context->getSalesChannelId());
                if (!empty($value)) {
                    $terminal = $value;
                }
            }

            $terminal = (string)$terminal;
            if (!$this->isGooglePayTerminal($context->getSalesChannelId(), $terminal)) {
                continue;
            }

            try {
                $wallet = $this->getTerminalWalletConfig(
                    $context->getSalesChannelId(),
                    $terminal,
                    self::ALTAPAY_GOOGLE_PAY_IDENTIFIER
                );
            } catch (\Throwable $e) {
                continue;
            }

            if ($this->isGooglePayMerchantMissing($wallet)) {
                continue;
            }

            $methods[] = ['id' => $method->getId()]
                + $this->buildGooglePayWalletConfig($wallet, (string)($method->getTranslated()['name'] ?? $method->getName()));
        }

        return $methods;
    }

    /**
     * Terminal data keyed by title, read from the stored copy and refreshed when missing or old.
     *
     * @return array<string, array{primary: string, wallets: array, schemes: string[]}>
     */
    private function loadTerminals(string $salesChannelId, ?string $terminalName = null): array
    {
        $key = $salesChannelId;
        if (isset($this->terminalsCache[$key])) {
            return $this->terminalsCache[$key];
        }

        $stored    = $this->systemConfigService->get(self::ALTAPAY_TERMINAL_DATA_CONFIG_KEY, $salesChannelId);
        $terminals = (($stored['v'] ?? 1) === 2 && is_array($stored['terminals'] ?? null)) ? $stored['terminals'] : null;
        $fetchedAt   = (int)($stored['fetchedAt'] ?? 0);
        $attemptedAt = (int)($stored['attemptedAt'] ?? $fetchedAt);

        // Refresh at most once per interval, so a failing gateway is not called on every request.
        $mayRetry = time() - $attemptedAt > self::TERMINAL_DATA_REFRESH_INTERVAL;
        $stale    = $terminals === null
            || ($mayRetry && (
                ($terminalName !== null && !isset($terminals[$terminalName]))
                || time() - $fetchedAt > self::TERMINAL_DATA_MAX_AGE
            ));

        if ($stale) {
            try {
                $terminals = $this->refreshTerminalData($salesChannelId);
            } catch (\Throwable $e) {
                // Keep the last known data and remember the attempt.
                $this->logger->warning('AltaPay getTerminals failed: ' . $e->getMessage());
                $terminals ??= [];
                $this->systemConfigService->set(
                    self::ALTAPAY_TERMINAL_DATA_CONFIG_KEY,
                    ['v' => 2, 'fetchedAt' => $fetchedAt, 'attemptedAt' => time(), 'terminals' => $terminals],
                    $salesChannelId
                );
            }
        }

        return $this->terminalsCache[$key] = $terminals;
    }

    /**
     * First child with the given name, ignoring case.
     */
    private function xmlChild(SimpleXMLElement $node, string $name): ?SimpleXMLElement
    {
        foreach ($node->children() as $child) {
            if (strcasecmp($child->getName(), $name) === 0) {
                return $child;
            }
        }

        return null;
    }

    private function xmlText(SimpleXMLElement $node, string $name): string
    {
        $child = $this->xmlChild($node, $name);

        return $child === null ? '' : trim((string)$child);
    }

    /**
     * Fetch the terminals from AltaPay and store them in hidden system config.
     *
     * @return array<string, array{primary: string, wallets: array, schemes: string[]}>
     * @throws GuzzleException
     */
    public function refreshTerminalData(?string $salesChannelId = null): array
    {
        $response = $this->buildAltaPayClient($salesChannelId)->request('GET', 'getTerminals', ['timeout' => 5, 'connect_timeout' => 3]);
        $xml      = new SimpleXMLElement($response->getBody()->getContents());

        $terminals = [];
        foreach ($xml->Body->Terminals->Terminal ?? [] as $terminal) {
            $primary = $terminal->PrimaryMethod ?? null;
            $entry   = [
                'primary' => $primary ? $this->xmlText($primary, 'Identifier') : '',
                'wallets' => [],
                'schemes' => [],
            ];

            $configs = $this->xmlChild($terminal, 'MethodConfigurations');
            foreach ($configs ? $configs->children() : [] as $methodConfig) {
                $identifier = strtolower($this->xmlText($methodConfig, 'identifier'));
                if ($identifier !== '') {
                    $entry['wallets'][$identifier] = [
                        'environment'  => $this->xmlText($methodConfig, 'WalletEnvironment'),
                        'merchantId'   => $this->xmlText($methodConfig, 'MerchantId'),
                        'merchantName' => $this->xmlText($methodConfig, 'MerchantName'),
                    ];
                }
            }

            $schemes = $this->xmlChild($terminal, 'Schemes');
            foreach ($schemes ? $schemes->children() : [] as $scheme) {
                $code = (string)($scheme['code'] ?? '') ?: $this->xmlText($scheme, 'code');
                if ($code !== '') {
                    $entry['schemes'][] = $code;
                }
            }

            $terminals[$this->xmlText($terminal, 'Title')] = $entry;
        }

        $this->systemConfigService->set(
            self::ALTAPAY_TERMINAL_DATA_CONFIG_KEY,
            ['v' => 2, 'fetchedAt' => time(), 'attemptedAt' => time(), 'terminals' => $terminals],
            $salesChannelId
        );
        $this->terminalsCache = [];

        return $terminals;
    }

    /**
     * @param string[] $schemes
     * @return string[]
     */
    private function mapGooglePayNetworks(array $schemes): array
    {
        $networks = array_values(array_unique(array_filter(
            array_map(static fn(string $s) => strtoupper(trim($s)), $schemes),
            static fn(string $n) => in_array($n, self::GOOGLE_PAY_ALLOWED_NETWORKS, true)
        )));

        return $networks ?: ['MASTERCARD', 'VISA'];
    }

    /**
     * Create the wallet session and authorize the Google Pay token.
     *
     * @return array{redirectUrl: string, method: string, data: array<string,string>} Where to send the browser
     * @throws GuzzleException|AltaPayException
     */
    public function processGooglePayPayment(
        string $orderTransactionId,
        string $providerData,
        string $returnUrl,
        array $browserInfo,
        Context $context
    ): array {
        $config = $this->getGooglePayConfig($orderTransactionId, $context);

        $criteria = new Criteria([$config['orderId']]);
        $criteria->addAssociation('currency');
        $criteria->addAssociation('orderCustomer');
        $order = $this->orderRepository->search($criteria, $context)->first();
        if (!$order) {
            throw new AltaPayException('Order not found.');
        }

        $salesChannelId = $config['salesChannelId'];
        $amount         = number_format((float)$order->getAmountTotal(), 2, '.', '');
        $client         = $this->getAltaPayClient($salesChannelId);
        $callbackConfig = $this->getWalletCallbackConfig($returnUrl);

        $sessionId = $this->checkoutSession(
            Hasher::hash(['orderId' => $order->getId(), 'orderNumber' => $order->getOrderNumber(), 'wallet' => 'googlepay']),
            [$config['terminal']],
            $salesChannelId,
            $order->getOrderNumber(),
            (float)$amount,
            $config['currency'],
            $config['terminal']
        );
        if (!$sessionId) {
            throw new AltaPayException('Google Pay checkout session could not be created.');
        }

        $sessionResponse = $client->request('POST', 'cardWallet/session', [
            'form_params' => [
                'terminal'      => $config['terminal'],
                'shop_orderid'  => $order->getOrderNumber(),
                'amount'        => $amount,
                'currency'      => $config['currency'],
                'session_id'    => $sessionId,
                'config'        => $callbackConfig,
                'customer_info' => array_filter([
                    'client_javascript_enabled' => 'true',
                    'client_screen_width'       => (string)($browserInfo['screenWidth'] ?? ''),
                    'client_screen_height'      => (string)($browserInfo['screenHeight'] ?? ''),
                    'client_color_depth'        => (string)($browserInfo['colorDepth'] ?? ''),
                    'client_timezone'           => (string)($browserInfo['timezone'] ?? ''),
                    'client_accept'             => (string)($browserInfo['accept'] ?? ''),
                    'client_java_enabled'       => 'false',
                    'email'                     => $order->getOrderCustomer()?->getEmail(),
                ], static fn($v) => $v !== null && $v !== ''),
            ]
        ]);
        $sessionXml = new SimpleXMLElement($sessionResponse->getBody()->getContents());
        $paymentId  = (string)($sessionXml->Body->Transactions->Transaction->PaymentId ?? '');
        if ((string)$sessionXml->Body->Result !== 'Success' || $paymentId === '') {
            throw new AltaPayException(
                'Google Pay session did not return a payment id: '
                . ((string)($sessionXml->Body->MerchantErrorMessage ?? $sessionXml->Header->ErrorMessage ?? 'Unknown error'))
            );
        }

        $response = $client->request('POST', 'cardWallet/authorize', [
            'form_params' => [
                'provider_data' => $providerData,
                'terminal'      => $config['terminal'],
                'shop_orderid'  => $order->getOrderNumber(),
                'amount'        => $amount,
                'currency'      => $config['currency'],
                'payment_id'    => $paymentId,
                'session_id'    => $sessionId,
                'type'          => $config['paymentRequestType'],
                'config'        => $callbackConfig,
            ]
        ]);
        $altaPayResponse = new SimpleXMLElement($response->getBody()->getContents());
        $result          = strtolower((string)($altaPayResponse->Body?->Result ?? ''));

        // 3-D Secure: send the browser to the ACS.
        if ($result === 'redirect') {
            $redirect = $altaPayResponse->Body->RedirectResponse;
            $data     = [];
            foreach ($redirect->Data ?? [] as $item) {
                if (isset($item->key)) {
                    $data[(string)$item->key] = (string)$item->Item;
                }
            }

            return [
                'redirectUrl' => (string)$redirect->Url,
                'method'      => strtoupper((string)$redirect->Method) === 'POST' ? 'POST' : 'GET',
                'data'        => $data,
            ];
        }

        if (!in_array($result, ['success', 'open'], true)) {
            throw new AltaPayException(
                'AltaPay Google Pay payment failed: '
                . ((string)($altaPayResponse->Body?->MerchantErrorMessage ?? $altaPayResponse->Header?->ErrorMessage ?? 'Unknown error'))
            );
        }

        try {
            $this->requestStack->getSession()->set(self::ALTAPAY_APPLE_PAY_RESULT_PREFIX . $orderTransactionId, [
                'xml'    => $altaPayResponse->asXML(),
                'params' => [
                    'type'            => $config['paymentRequestType'],
                    'require_capture' => 'false',
                ],
            ]);
        } catch (\Exception $e) {
            $this->logger->warning('Google Pay: could not store payment result in session: ' . $e->getMessage());
        }

        return ['redirectUrl' => $returnUrl, 'method' => 'GET', 'data' => []];
    }

    /**
     * @return array<string,string>
     */
    private function getWalletCallbackConfig(string $returnUrl): array
    {
        parse_str((string)parse_url($returnUrl, PHP_URL_QUERY), $params);

        return [
            'callback_ok'           => $returnUrl,
            'callback_open'         => $returnUrl,
            'callback_fail'         => $this->router->generate('altapay.gateway.error', $params, UrlGeneratorInterface::ABSOLUTE_URL),
            'callback_notification' => $this->router->generate('altapay.gateway.notification', $params, UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    public function getTransaction(OrderEntity $order, string $salesChannelId): ResponseInterface    {
        return $this->getAltaPayClient($salesChannelId)->request('GET', 'payments', [
            'query' => [
                'transaction_id' => $order->getCustomFields()[self::ALTAPAY_TRANSACTION_ID_CUSTOM_FIELD],
                'shop_orderid' => $order->getOrderNumber(),
            ]
        ]);
    }

    /**
     * @see https://documentation.altapay.com/Content/Ecom/API/API%20Methods/captureReservation.htm
     */
    public function captureReservation(OrderEntity $order, string $salesChannelId, string $transactionId = null, $amount = null): ResponseInterface
    {
        return $this->getAltaPayClient($salesChannelId)->request('POST', 'captureReservation', [
            'form_params' => [
                'amount' => $amount ?: $order->getAmountTotal(),
                'transaction_id' => $order->getCustomFields()[self::ALTAPAY_TRANSACTION_ID_CUSTOM_FIELD]?:$transactionId
            ]
        ]);
    }

    /**
     * @see https://documentation.altapay.com/Content/Ecom/API/API%20Methods/releaseReservation.htm
     */
    public function releaseReservation(string $altaPayTransactionId, string $salesChannelId): ResponseInterface
    {
        return $this->getAltaPayClient($salesChannelId)->request('POST', 'releaseReservation', [
            'form_params' => [
                'transaction_id' => $altaPayTransactionId
            ]
        ]);
    }

    /**
     * @see https://documentation.altapay.com/Content/Ecom/API/API%20Methods/refundCapturedReservation.htm
     * @param float|null $amount If you do not set an amount, the full amount is refunded.
     *
     * @throws GuzzleException
     */
    public function refundCapturedReservation(
        string $altaPayTransactionId,
        string $salesChannelId,
        ?float $amount = null
    ): ResponseInterface {
        $params = ['transaction_id' => $altaPayTransactionId];
        if ($amount !== null) {
            $params['amount'] = $amount;
        }

        return $this->getAltaPayClient($salesChannelId)->request('POST', 'refundCapturedReservation', [
            'form_params' => $params
        ]);
    }
}
