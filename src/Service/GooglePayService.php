<?php declare(strict_types=1);

namespace Wexo\AltaPay\Service;

use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use SimpleXMLElement;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Wexo\AltaPay\Service\Exception\AltaPayException;

/**
 * Google Pay: sheet configuration and authorization of the Google Pay token through AltaPay.
 */
class GooglePayService
{
    private const GATEWAY               = 'marketpay';
    private const ALLOWED_NETWORKS      = ['AMEX', 'DISCOVER', 'INTERAC', 'JCB', 'MASTERCARD', 'VISA'];
    private const ERROR_ORDER_NOT_FOUND = 'Order not found.';
    private const UNKNOWN_ERROR         = 'Unknown error';

    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly TerminalDataService $terminalData,
        private readonly SystemConfigService $systemConfigService,
        private readonly LoggerInterface $logger,
        private readonly EntityRepository $orderRepository,
        private readonly RouterInterface $router,
        private readonly RequestStack $requestStack
    ) {
    }

    /**
     * Order and terminal data plus the Google Pay sheet config for the fallback checkout page.
     */
    public function getGooglePayConfig(string $orderTransactionId, Context $context): array
    {
        $config = $this->paymentService->getApplePayConfig($orderTransactionId, $context);

        if (empty($config['terminal'])) {
            throw new AltaPayException('Google Pay terminal is not configured.');
        }

        $wallet = $this->terminalData->getTerminalWalletConfig(
            $config['salesChannelId'],
            $config['terminal'],
            TerminalDataService::GOOGLE_PAY_IDENTIFIER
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
            'gateway'           => self::GATEWAY,
            'gatewayMerchantId' => (string)($wallet['merchantId'] ?? ''),
            'allowedNetworks'   => $this->mapGooglePayNetworks($wallet['schemes'] ?? []),
            'authMethods'       => ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
        ];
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
            $terminal     = $customFields[PaymentService::ALTAPAY_TERMINAL_ID_CUSTOM_FIELD] ?? null;
            $scTerminal   = $customFields[PaymentService::ALTAPAY_SALES_CHANNEL_TERMINAL_ID] ?? null;

            if (!empty($scTerminal)) {
                $value = $this->systemConfigService->get('WexoAltaPay.config.' . $scTerminal, $context->getSalesChannelId());
                if (!empty($value)) {
                    $terminal = $value;
                }
            }

            $terminal = (string)$terminal;
            if (!$this->terminalData->isGooglePayTerminal($context->getSalesChannelId(), $terminal)) {
                continue;
            }

            try {
                $wallet = $this->terminalData->getTerminalWalletConfig(
                    $context->getSalesChannelId(),
                    $terminal,
                    TerminalDataService::GOOGLE_PAY_IDENTIFIER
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
     * @param string[] $schemes
     * @return string[]
     */
    private function mapGooglePayNetworks(array $schemes): array
    {
        $networks = array_values(array_unique(array_filter(
            array_map(static fn(string $s) => strtoupper(trim($s)), $schemes),
            static fn(string $n) => in_array($n, self::ALLOWED_NETWORKS, true)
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
            throw new AltaPayException(self::ERROR_ORDER_NOT_FOUND);
        }

        $salesChannelId = $config['salesChannelId'];
        $amount         = number_format((float)$order->getAmountTotal(), 2, '.', '');
        $client         = $this->paymentService->getAltaPayClient($salesChannelId);
        $callbackConfig = $this->getWalletCallbackConfig($returnUrl);

        $sessionId = $this->paymentService->checkoutSession(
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
                . ((string)($sessionXml->Body->MerchantErrorMessage ?? $sessionXml->Header->ErrorMessage ?? self::UNKNOWN_ERROR))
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
                . ((string)($altaPayResponse->Body?->MerchantErrorMessage ?? $altaPayResponse->Header?->ErrorMessage ?? self::UNKNOWN_ERROR))
            );
        }

        try {
            $this->requestStack->getSession()->set(PaymentService::ALTAPAY_APPLE_PAY_RESULT_PREFIX . $orderTransactionId, [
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
}
