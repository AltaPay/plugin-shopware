<?php declare(strict_types=1);

namespace Wexo\AltaPay\Controller;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Controller\StorefrontController;
use SimpleXMLElement;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Wexo\AltaPay\Service\Exception\AltaPayException;
use Wexo\AltaPay\Service\GooglePayService;
use Wexo\AltaPay\Service\PaymentService;
use Twig\Environment;

#[Route(defaults: ['_routeScope' => ['storefront']])]
class CallbackController
{
    private const ERROR_MISSING_PARAMETERS = 'Missing required parameters';

    public function __construct(
        protected readonly PaymentService $paymentService,
        protected readonly EntityRepository $orderRepository,
        protected readonly LoggerInterface $logger,
        protected readonly RouterInterface $router,
        protected readonly TranslatorInterface $translator,
        protected readonly SystemConfigService $systemConfigService,
        protected readonly EntityRepository $mediaRepository,
        protected Environment $twig,
        protected readonly RequestStack $requestStack,
        protected readonly GooglePayService $googlePayService
    ) {
    }

    protected function renderTemplate(string $template, array $data = []): Response
    {
        return new Response(
            $this->twig->render($template, $data)
        );
    }

    #[Route(
        path: '/altapay/getStyling',
        name: 'altapay.gateway.styling',
        defaults: ['auth_required' => false],
        methods: ['POST']
    )]
    public function getTerminalStyling(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $orderNumber = $request->get('shop_orderid');

        $criteria = new Criteria();
        $criteria->addAssociation('currency');
        $criteria->addAssociation('language');
        $criteria->addAssociation('language.locale');
        $criteria->addFilter(new EqualsFilter('orderNumber', $orderNumber));

        /** @var OrderEntity|null $order */
        $order = $this->orderRepository->search($criteria, $salesChannelContext->getContext())->first();
        if (!$order) {
            throw CartException::orderNotFound($orderNumber);
        }

        $mediaId = $this->systemConfigService->get(
            'WexoAltaPay.config.paymentGatewayMedia',
            $salesChannelContext->getSalesChannelId()
        );

        /** @var MediaEntity|null $media */
        $media = !empty($mediaId) ? $this->mediaRepository->search(
            new Criteria([$mediaId]),
            $salesChannelContext->getContext()
        )->get($mediaId) : null;

        $formTemplate = $request->get('form_template');

        $map = [
          'form_checkout_div' => 'checkout-style',
          'form_checkout'     => 'checkout-style checkout-v2',
        ];

        $formTemplateClass = $map[$formTemplate] ?? '';

        $data = [
            'shopName' => $salesChannelContext->getSalesChannel()->getName(),
            'shopOrderId' => $orderNumber,
            'totalAmount' => $request->get('amount'),
            'isoCode' => $order->getCurrency()?->getIsoCode() ?? '',
            'symbol' => $order->getCurrency()?->getSymbol() ?? '',
            'languageCode' => $request->get('language'),
            'mediaUrl' => $media?->getUrl(),
            'title' => $this->translator->trans('altapay.gateway.title'),
            'orderNumberSnippet' => $this->translator->trans('altapay.gateway.orderNumber'),
            'totalPriceSnippet' => $this->translator->trans('altapay.gateway.totalPrice'),
            'surchargeLabel' => $this->translator->trans('altapay.gateway.surcharge'),
            'context' => $salesChannelContext,
            'order' => $order,
            'formTemplateClass' => $formTemplateClass
        ];

        return $this->renderTemplate(
            '@WexoAltaPay/gateway/index.html.twig',
            ['gatewayData' => $data]
        );
    }

    #[Route(
        path: '/altapay/redirect',
        name: 'altapay.gateway.redirect',
        defaults: ['auth_required' => false],
        methods: ['POST']
    )]
    public function gatewayRedirect(Request $request): Response
    {
        $data = [
            'languageCode' => $request->get('language'),
            'title' => $this->translator->trans('altapay.gateway.title'),
        ];

        return $this->renderTemplate(
            '@WexoAltaPay/gateway/redirect.html.twig',
            ['gatewayData' => $data]
        );
    }

    #[Route(
        path: '/altapay/getError',
        name: 'altapay.gateway.error',
        defaults: ['auth_required' => false],
        methods: ['POST']
    )]
    public function getError(Request $request): Response
    {
        $this->logger->error(json_encode($request->getPayload()));

        $returnUrl = $this
            ->router
            ->generate(
                'payment.finalize.transaction',
                array_merge(
                    $request->query->all(),
                    $request->request->all(),
                    ['_sw_payment_token' => $request->get('_sw_payment_token'), 'xml' => $request->get('xml')]
                ),
                UrlGeneratorInterface::ABSOLUTE_URL
            );

        return new RedirectResponse($returnUrl);
    }

    #[Route(
        path: '/altapay/callback/notification',
        name: 'altapay.gateway.notification',
        defaults: ['auth_required' => false],
        methods: ['POST']
    )]
    public function notification(Request $request, SalesChannelContext $salesChannelContext)
    {
        $enableKnownIpProtection = $this->systemConfigService->getBool(
            'WexoAltaPay.config.enableKnownIpProtection',
            $salesChannelContext->getSalesChannelId()
        );
        if ($enableKnownIpProtection && !IpUtils::checkIp($request->getClientIp(), PaymentService::ALTAPAY_IP_ADDRESS_SET)) {
            return new Response('Invalid callback request', 400);
        }
        try {
            $result = new SimpleXMLElement($request->get('xml'));
            $orderNumber = (string)$result?->Body?->Transactions?->Transaction?->ShopOrderId;
            if (!$orderNumber) {
                throw new AltaPayException();
            }
        } catch (Exception) {
            return new Response('Error processing request', 400);
        }
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('orderNumber', $orderNumber));
        $criteria->getAssociation('transactions')
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));
        /** @var OrderEntity|null $order */
        $order = $this->orderRepository->search($criteria, $salesChannelContext->getContext())->first();
        if (!$order) {
            return new Response('Order not found in the CMS', 400);
        }
        $transaction = $order->getTransactions()->first();
        $allRequestParams = array_merge($request->query->all(), $request->request->all());
        $this->paymentService->transactionCallback($result, $order, $transaction, $salesChannelContext, $allRequestParams, true);
        return new Response("Acknowledged", 200);
    }

    /**
     * Validate an Apple Pay merchant session using only the payment method ID.
     */
    #[Route(
        path: '/altapay/applepay/validate-merchant-by-method',
        name: 'altapay.applepay.validate_merchant_by_method',
        defaults: ['auth_required' => false, 'csrf_protected' => false],
        methods: ['POST']
    )]
    public function validateMerchantByMethod(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $validationUrl   = $request->get('validationUrl');
        $paymentMethodId = $request->get('paymentMethodId');

        if (!$validationUrl || !$paymentMethodId) {
            return new JsonResponse(['success' => false, 'error' => self::ERROR_MISSING_PARAMETERS]);
        }

        try {
            $config = $this->paymentService->getApplePayConfigByPaymentMethodId(
                $paymentMethodId,
                $salesChannelContext->getContext(),
                $salesChannelContext->getSalesChannelId()
            );
        } catch (\Throwable $e) {
            $this->logger->error('Apple Pay validate-by-method config error: ' . $e->getMessage(), ['exception' => $e]);
            return new JsonResponse(['success' => false, 'error' => 'Payment method config not found: ' . $e->getMessage()]);
        }

        try {
            $applePaySession = $this->paymentService->cardWalletSession(
                $validationUrl,
                $config['terminal'],
                $request->getHost(),
                $salesChannelContext->getSalesChannelId()
            );
            return new JsonResponse(['success' => true, 'applePaySession' => $applePaySession]);
        } catch (\Throwable $e) {
            $this->logger->error('Apple Pay validate-by-method error: ' . $e->getMessage(), ['exception' => $e]);
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Serve the dedicated Apple Pay checkout page.
     */
    #[Route(
        path: '/altapay/applepay/checkout',
        name: 'altapay.applepay.checkout',
        defaults: ['auth_required' => false],
        methods: ['GET']
    )]
    public function applePayCheckout(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $orderTransactionId = $request->get('orderTransactionId');
        $returnUrl          = $request->get('returnUrl');

        if (!$orderTransactionId || !$returnUrl) {
            return new Response('Missing orderTransactionId or returnUrl', 400);
        }

        try {
            $config = $this->paymentService->getApplePayConfig($orderTransactionId, $salesChannelContext->getContext());
        } catch (\Exception $e) {
            $this->logger->error('Apple Pay checkout config error: ' . $e->getMessage());
            return new Response('Error loading payment data: ' . $e->getMessage(), 500);
        }

        $config['returnUrl']   = $returnUrl;
        $config['sessionUrl']  = $this->router->generate('altapay.applepay.session',   [], UrlGeneratorInterface::ABSOLUTE_URL);
        $config['authorizeUrl']= $this->router->generate('altapay.applepay.authorize', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->renderTemplate(
            '@WexoAltaPay/gateway/applepay.html.twig',
            ['applePayData' => $config]
        );
    }

    /**
     * Validate the Apple Pay merchant session with AltaPay (called by onvalidatemerchant JS event).
     */
    #[Route(
        path: '/altapay/applepay/session',
        name: 'altapay.applepay.session',
        defaults: ['auth_required' => false, 'csrf_protected' => false],
        methods: ['POST']
    )]
    public function applePaySession(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $validationUrl      = $request->get('validationUrl');
        $orderTransactionId = $request->get('orderTransactionId');

        if (!$validationUrl || !$orderTransactionId) {
            return new JsonResponse(['success' => false, 'error' => self::ERROR_MISSING_PARAMETERS], 400);
        }

        try {
            $config = $this->paymentService->getApplePayConfig($orderTransactionId, $salesChannelContext->getContext());
        } catch (GuzzleException $e) {
            $this->logger->error('Apple Pay session config error: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'error' => 'Failed to load payment config: ' . $e->getMessage()]);
        }

        try {
            $applePaySession = $this->paymentService->cardWalletSession(
                $validationUrl,
                $config['terminal'],
                $request->getHost(),
                $config['salesChannelId']
            );
            return new JsonResponse(['success' => true, 'applePaySession' => $applePaySession]);
        } catch (GuzzleException $e) {
            $this->logger->error('Apple Pay merchant validation network error: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'error' => 'Network error during merchant validation: ' . $e->getMessage()]);
        } catch (\Exception $e) {
            $this->logger->error('Apple Pay merchant validation error: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Process the Apple Pay payment token received after onpaymentauthorized.
     */
    #[Route(
        path: '/altapay/applepay/authorize',
        name: 'altapay.applepay.authorize',
        defaults: ['auth_required' => false, 'csrf_protected' => false],
        methods: ['POST']
    )]
    public function applePayAuthorize(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $content = $request->getContent();
        $data    = json_decode($content, true);

        $orderTransactionId = $data['orderTransactionId'] ?? null;
        $providerData       = $data['providerData'] ?? null;
        $returnUrl          = $data['returnUrl'] ?? null;

        if (!$orderTransactionId || $providerData === null || !$returnUrl) {
            return new JsonResponse(['success' => false, 'error' => self::ERROR_MISSING_PARAMETERS], 400);
        }

        $providerDataJson = json_encode($providerData);

        try {
            $finalReturnUrl = $this->paymentService->processApplePayPayment(
                $orderTransactionId,
                $providerDataJson,
                $returnUrl,
                $salesChannelContext->getContext()
            );
            return new JsonResponse(['success' => true, 'redirectUrl' => $finalReturnUrl]);
        } catch (GuzzleException $e) {
            $this->logger->error('Apple Pay authorize network error: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'error' => 'Network error during payment processing: ' . $e->getMessage()]);
        } catch (\Exception $e) {
            $this->logger->error('Apple Pay authorize error: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'error' => 'Payment processing failed: ' . $e->getMessage()]);
        }
    }

    /**
     * Google Pay checkout page (fallback when the sheet was not opened on the confirm page).
     */
    #[Route(
        path: '/altapay/googlepay/checkout',
        name: 'altapay.googlepay.checkout',
        defaults: ['auth_required' => false],
        methods: ['GET']
    )]
    public function googlePayCheckout(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $orderTransactionId = $request->get('orderTransactionId');
        $returnUrl          = $request->get('returnUrl');

        if (!$orderTransactionId || !$returnUrl) {
            return new Response('Missing orderTransactionId or returnUrl', 400);
        }

        if (!$this->isSameHostUrl($returnUrl, $request)) {
            return new Response('Invalid returnUrl', 400);
        }

        try {
            $config = $this->googlePayService->getGooglePayConfig($orderTransactionId, $salesChannelContext->getContext());
        } catch (\Throwable $e) {
            $this->logger->error('Google Pay checkout config error: ' . $e->getMessage());
            return new Response('Error loading payment data: ' . $e->getMessage(), 500);
        }

        $config['returnUrl']    = $returnUrl;
        $config['authorizeUrl'] = $this->router->generate('altapay.googlepay.authorize', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->renderTemplate(
            '@WexoAltaPay/gateway/googlepay.html.twig',
            ['googlePayData' => $config]
        );
    }

    /**
     * Authorize a Google Pay token.
     */
    #[Route(
        path: '/altapay/googlepay/authorize',
        name: 'altapay.googlepay.authorize',
        defaults: ['auth_required' => false, 'csrf_protected' => false],
        methods: ['POST']
    )]
    public function googlePayAuthorize(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $data = json_decode($request->getContent(), true);

        $orderTransactionId = $data['orderTransactionId'] ?? null;
        $providerData       = $data['providerData'] ?? null;
        $returnUrl          = $data['returnUrl'] ?? null;

        if (!$orderTransactionId || $providerData === null || !$returnUrl) {
            return new JsonResponse(['success' => false, 'error' => self::ERROR_MISSING_PARAMETERS], 400);
        }

        if (!is_string($returnUrl) || !$this->isSameHostUrl($returnUrl, $request)) {
            return new JsonResponse(['success' => false, 'error' => 'Invalid returnUrl'], 400);
        }

        $browserInfo = is_array($data['browserInfo'] ?? null) ? $data['browserInfo'] : [];
        $browserInfo['accept'] = $request->headers->get('Accept', '');

        try {
            $result = $this->googlePayService->processGooglePayPayment(
                $orderTransactionId,
                is_string($providerData) ? $providerData : json_encode($providerData),
                $returnUrl,
                $browserInfo,
                $salesChannelContext->getContext()
            );
            return new JsonResponse(['success' => true] + $result);
        } catch (GuzzleException $e) {
            $this->logger->error('Google Pay authorize network error: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'error' => 'Network error during payment processing.']);
        } catch (\Exception $e) {
            $this->logger->error('Google Pay authorize error: ' . $e->getMessage());
            return new JsonResponse(['success' => false, 'error' => 'Payment processing failed.']);
        }
    }

    /**
     * Only accept return URLs on this shop's host.
     */
    private function isSameHostUrl(string $url, Request $request): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && strcasecmp($host, $request->getHost()) === 0;
    }
}
