<?php

namespace Drupal\commerce_heylight\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides the Heylight Payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "heylight_offsite",
 *   label = @Translation("Heylight (Offsite)"),
 *   display_label = @Translation("Heylight"),
 *   forms = {
 *     "offsite-payment" = "Drupal\commerce_heylight\PluginForm\HeyLightOffsiteForm"
 *   },
 *   payment_method_types = {"credit_card"},
 *   modes = {
 *     "test" = @Translation("Test"),
 *     "live" = @Translation("Live"),
 *   },
 * )
 */
class HeylightOffsite extends OffsitePaymentGatewayBase {

  /**
   * The logger.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * The messenger.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->logger = $container->get('logger.channel.heylight');
    $instance->messenger = $container->get('messenger');
    return $instance;
  }

  /**
   * {@inheritDoc}
   */
  public function defaultConfiguration() {
    return [
      'merchant_key' => '',
      'payment_agreement' => 'financing',
      'endpoint' => 'https://sbx-origination.heidipay.io',
      'store_id' => 'commerce',
      'language' => 'it',
      'pricing_structure_code' => 'PC6',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritDoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    $form['merchant_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Merchant Key'),
      '#default_value' => $this->configuration['merchant_key'],
      '#required' => TRUE,
    ];

    $form['payment_agreement'] = [
      '#type' => 'select',
      '#title' => $this->t('Financing Type'),
      '#options' => [
        'financing' => $this->t('Standard Financing'),
        'split' => $this->t('Interest-Free Financing'),
      ],
      '#default_value' => $this->configuration['payment_agreement'],
    ];

    $form['endpoint'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Endpoint'),
      '#default_value' => $this->configuration['endpoint'],
      '#required' => TRUE,
    ];

    $form['store_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Store ID'),
      '#default_value' => $this->configuration['store_id'],
      '#required' => TRUE,
    ];

    $form['language'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Language (eg. it, en)'),
      '#default_value' => $this->configuration['language'],
      '#size' => 5,
      '#required' => TRUE,
    ];

    $form['pricing_structure_code'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Pricing Structure Code'),
      '#default_value' => $this->configuration['pricing_structure_code'],
      '#required' => TRUE,
    ];

    return $form;
  }

  /**
   * {@inheritDoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::submitConfigurationForm($form, $form_state);
    // Commerce nests gateway form values under the plugin ID.
    $values = $form_state->getValues()['configuration']['heylight_offsite'];
    $this->configuration['merchant_key'] = $values['merchant_key'];
    $this->configuration['endpoint'] = $values['endpoint'];
    $this->configuration['payment_agreement'] = $values['payment_agreement'];
    $this->configuration['store_id'] = $values['store_id'];
    $this->configuration['language'] = $values['language'];
    $this->configuration['pricing_structure_code'] = $values['pricing_structure_code'];
  }

  /**
   * Handles the customer return after the offsite payment flow.
   */
  public function onReturn(OrderInterface $order, Request $request) {
    $status = $request->query->get('status');

    if ($status === 'success') {
      $this->messenger->addStatus($this->t('Your payment has been completed successfully.'));
      $this->logger->notice('Order @id successfully paid', ['@id' => $order->id()]);
    }
    else {
      $this->messenger->addError($this->t('Your payment could not be completed.'));
      $this->logger->error('Payment failed for order @id.', ['@id' => $order->id()]);
      throw new PaymentGatewayException('Payment could not be completed.');
    }
  }

  /**
   * Handles the server-to-server webhook notification from HeyLight.
   */
  public function onNotify(Request $request) {
    $data = json_decode($request->getContent(), TRUE);

    if (!isset($data['order_id'], $data['status'], $data['token'])) {
      $this->logger->warning('Webhook received with missing fields.');
      return;
    }

    // Verify authenticity: token is HMAC-SHA256(order_id, merchant_key),
    // generated at payment init and echoed back by HeyLight in the webhook.
    $expected_token = hash_hmac('sha256', (string) $data['order_id'], $this->configuration['merchant_key']);
    if (!hash_equals($expected_token, $data['token'])) {
      $this->logger->warning('Invalid webhook token for order @id.', ['@id' => $data['order_id']]);
      return;
    }

    $this->logger->notice('Webhook received for order @id.', ['@id' => $data['order_id']]);
    $order_id = $data['order_id'];
    $status = $data['status'];

    /** @var \Drupal\commerce_order\Entity\OrderInterface $order */
    $order = Order::load($order_id);
    if (!$order) {
      return;
    }

    // Load the payment associated with this gateway for the order.
    $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
    $payments = $payment_storage->loadByProperties([
      'order_id' => $order->id(),
      'payment_gateway' => $this->pluginId,
    ]);

    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = reset($payments);

    if (!$payment) {
      $this->logger->warning('Webhook: no payment found for order @id.', ['@id' => $order_id]);
      return;
    }

    if ($status === 'success') {
      // Guard against duplicate webhook deliveries (HeyLight may retry).
      if ($payment->getState()->getId() === 'completed') {
        $this->logger->notice('Webhook: payment for order @id already completed, skipping.', ['@id' => $order_id]);
        return;
      }
      $payment->setState('completed');
      $payment->save();
      /*
       * Only apply the order transition if the workflow
       * allows it from the current state.
       */
      if ($order->getState()->isTransitionAllowed('validate')) {
        $order->getState()->applyTransitionById('validate');
        $order->save();
      }
      $this->logger->notice('Webhook: payment completed for order @id.', ['@id' => $order_id]);
    }
    elseif ($status === 'failure') {
      if ($payment->getState()->getId() === 'failed') {
        return;
      }
      $payment->setState('failed');
      $payment->save();
      $this->logger->error('Webhook: payment failed for order @id.', ['@id' => $order_id]);
    }
  }

}
