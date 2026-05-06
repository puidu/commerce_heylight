<?php

namespace Drupal\commerce_heylight\PluginForm;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm as BasePaymentOffsiteForm;
use Drupal\commerce_heylight\Service\HeylightClient;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;

/**
 * Builds the offsite redirect form for the HeyLight Compass payment gateway.
 */
class HeyLightOffsiteForm extends BasePaymentOffsiteForm implements ContainerInjectionInterface {

  /**
   * HeyLight API client.
   *
   * @var \Drupal\commerce_heylight\Service\HeylightClient
   */
  protected HeylightClient $heylight;

  /**
   * Logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  public function __construct(HeylightClient $heylight, LoggerChannelFactoryInterface $logger) {
    $this->heylight = $heylight;
    $this->logger = $logger->get('heylight_offsite');
  }

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('heylight.client'),
      $container->get('logger.factory'),
    );
  }

  /**
   * {@inheritDoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $config = $this->plugin->getConfiguration();
    $token = $this->heylight->getToken($config['merchant_key'], $config['endpoint']);

    if (!$token) {
      $this->logger->error('Could not obtain HeyLight token. Check merchant key and endpoint.');
      throw new PaymentGatewayException('Errore di comunicazione con Compass Heylight.');
    }

    $payment = $this->entity;
    $order = $payment->getOrder();
    // Narrows type for static analysis; Order is always set at this stage.
    assert($order instanceof Order);

    // Base return URL; success/failure status is appended as a query parameter
    // so onReturn() can distinguish the outcome without a separate route.
    $return_url = Url::fromRoute(
      'commerce_payment.checkout.return',
      [
        'commerce_payment_gateway' => $this->plugin->getPluginId(),
        'commerce_order' => $order->id(),
        'step' => 'payment',
      ],
      ['absolute' => TRUE]
    )->toString();

    // Webhook URL for server-to-server status notifications.
    $notify_url = Url::fromRoute(
      'commerce_payment.notify',
      ['commerce_payment_gateway' => $this->plugin->getPluginId()],
      ['absolute' => TRUE]
    )->toString();

    $success_url = $return_url . '&status=success';
    $failure_url = $return_url . '&status=failure';

    $first_name = '';
    $last_name = '';
    if ($billingAddress = $order->getBillingProfile()->get('address')) {
      /** @var \Drupal\address\Plugin\Field\FieldType\AddressItem $billingAddress */
      $billingAddress = $billingAddress->first();
      $first_name = $billingAddress->getGivenName();
      $last_name = $billingAddress->getFamilyName();
    }

    // Build the product list from order items.
    $items = $order->getItems();
    $products = [];
    foreach ($items as $key => $item) {
      $variation = $item->getPurchasedEntity();
      $product = $variation->getProduct();
      $products[$key] = [
        'external_id' => $product->id(),
        'sku' => $variation->getSku(),
        'name' => $product->getTitle(),
        'quantity' => 1,
        'price' => round((float) $item->getTotalPrice()->getNumber(), 2),
      ];
    }

    // Allowed installment terms differ by contract type.
    if ($config['payment_agreement'] == 'split') {
      $allowed_terms = [2, 3, 4, 5];
    }
    else {
      $allowed_terms = [12, 18, 24];
    }

    $payment_data = [
      'amount' => [
        'currency' => $order->getTotalPrice()->getCurrencyCode(),
        'amount' => round((float) $order->getTotalPrice()->getNumber(), 2),
      ],
      'amount_format' => 'DECIMAL',
      'customer_details' => [
        'email_address' => $order->getEmail(),
        'first_name' => $first_name,
        'last_name' => $last_name,
        'contact_number' => '',
      ],
      'redirect_urls' => [
        'success_url' => $success_url,
        'failure_url' => $failure_url,
      ],
      'webhooks' => [
        'status_url' => $notify_url,
        'mapping_scheme' => 'DEFAULT',
        // HMAC token used in onNotify() to verify the webhook is from HeyLight.
        'token' => hash_hmac('sha256', (string) $order->id(), $config['merchant_key']),
      ],
      'products' => $products,
      'store_id' => $config['store_id'],
      'language' => $config['language'],
      'order_reference' => $order->id(),
      'allowed_terms' => $allowed_terms,
      'pricing_structure_code' => $config['pricing_structure_code'],
    ];

    $response = $this->heylight->createPayment($token, $config['endpoint'], $payment_data);

    if (!empty($response['redirect_url'])) {
      return $this->buildRedirectForm($form, $form_state, $response['redirect_url'], $response);
    }

    // Return FALSE if the API did not provide a redirect URL.
    return FALSE;
  }

}
