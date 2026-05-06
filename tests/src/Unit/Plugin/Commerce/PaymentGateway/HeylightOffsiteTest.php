<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_heylight\Unit\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_heylight\Plugin\Commerce\PaymentGateway\HeylightOffsite;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Unit tests for the HeylightOffsite payment gateway plugin.
 *
 * Covers onReturn() in full and the early-exit paths of onNotify()
 * (field validation and token verification). The webhook success/failure
 * processing paths require entity loading and are covered by kernel tests.
 *
 * @coversDefaultClass \Drupal\commerce_heylight\Plugin\Commerce\PaymentGateway\HeylightOffsite
 * @group commerce_heylight
 */
class HeylightOffsiteTest extends UnitTestCase {

  protected HeylightOffsite $gateway;
  protected LoggerChannelInterface $logger;
  protected MessengerInterface $messenger;

  protected function setUp(): void {
    parent::setUp();

    // Instantiate without calling the DI constructor so we can inject stubs.
    $this->gateway = $this->getMockBuilder(HeylightOffsite::class)
      ->disableOriginalConstructor()
      ->onlyMethods([])
      ->getMock();

    $this->logger = $this->createMock(LoggerChannelInterface::class);
    $this->messenger = $this->createMock(MessengerInterface::class);

    $this->setProtectedProperty('logger', $this->logger);
    $this->setProtectedProperty('messenger', $this->messenger);
    $this->gateway->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * @covers ::defaultConfiguration
   */
  public function testDefaultConfigurationContainsRequiredKeys(): void {
    // Call only the HeylightOffsite-level keys by inspecting the array literal
    // returned before the parent merge, using reflection.
    $reflection = new \ReflectionMethod($this->gateway, 'defaultConfiguration');

    // Set the minimum plugin definition needed by the parent chain.
    $this->setProtectedProperty('pluginDefinition', [
      'display_label' => 'HeyLight',
      'payment_method_types' => ['credit_card'],
      'modes' => ['test' => 'Test', 'live' => 'Live'],
    ]);

    $config = $this->gateway->defaultConfiguration();

    $this->assertArrayHasKey('merchant_key', $config);
    $this->assertArrayHasKey('payment_agreement', $config);
    $this->assertArrayHasKey('endpoint', $config);
    $this->assertArrayHasKey('store_id', $config);
    $this->assertArrayHasKey('language', $config);
    $this->assertArrayHasKey('pricing_structure_code', $config);
  }

  /**
   * @covers ::defaultConfiguration
   */
  public function testDefaultConfigurationHasExpectedValues(): void {
    $this->setProtectedProperty('pluginDefinition', [
      'display_label' => 'HeyLight',
      'payment_method_types' => ['credit_card'],
      'modes' => ['test' => 'Test', 'live' => 'Live'],
    ]);

    $config = $this->gateway->defaultConfiguration();

    $this->assertSame('', $config['merchant_key']);
    $this->assertSame('financing', $config['payment_agreement']);
    $this->assertSame('https://sbx-origination.heidipay.io', $config['endpoint']);
    $this->assertSame('commerce', $config['store_id']);
    $this->assertSame('it', $config['language']);
    $this->assertSame('PC6', $config['pricing_structure_code']);
  }

  /**
   * @covers ::onReturn
   */
  public function testOnReturnSuccessAddsStatusMessageAndLogsNotice(): void {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn('99');

    $this->messenger->expects($this->once())->method('addStatus');
    $this->logger->expects($this->once())->method('notice');

    $request = Request::create('/return?status=success');
    $this->gateway->onReturn($order, $request);
  }

  /**
   * @covers ::onReturn
   */
  public function testOnReturnFailureAddsErrorMessageLogsAndThrowsException(): void {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn('99');

    $this->messenger->expects($this->once())->method('addError');
    $this->logger->expects($this->once())->method('error');

    $this->expectException(PaymentGatewayException::class);

    $request = Request::create('/return?status=failure');
    $this->gateway->onReturn($order, $request);
  }

  /**
   * @covers ::onReturn
   */
  public function testOnReturnTreatsUnknownStatusAsFailure(): void {
    $order = $this->createMock(OrderInterface::class);
    $order->method('id')->willReturn('99');

    $this->expectException(PaymentGatewayException::class);

    $request = Request::create('/return?status=cancelled');
    $this->gateway->onReturn($order, $request);
  }

  /**
   * @covers ::onNotify
   */
  public function testOnNotifyReturnsEarlyAndLogsWarnWhenFieldsMissing(): void {
    $this->logger->expects($this->once())
      ->method('warning')
      ->with('Webhook received with missing fields.');

    $request = $this->buildNotifyRequest(['order_id' => '1', 'status' => 'success']);
    // 'token' is intentionally missing.
    $this->gateway->onNotify($request);
  }

  /**
   * @covers ::onNotify
   */
  public function testOnNotifyReturnsEarlyAndLogsWarnWhenTokenIsInvalid(): void {
    $this->setProtectedProperty('configuration', ['merchant_key' => 'real_merchant_key']);

    $this->logger->expects($this->once())
      ->method('warning')
      ->with('Invalid webhook token for order @id.', $this->anything());

    $request = $this->buildNotifyRequest([
      'order_id' => '42',
      'status' => 'success',
      'token' => 'tampered_token_value',
    ]);

    $this->gateway->onNotify($request);
  }

  /**
   * @covers ::onNotify
   */
  public function testOnNotifyAcceptsRequestWithValidHmacToken(): void {
    $merchantKey = 'real_merchant_key';
    $orderId = '42';
    $validToken = hash_hmac('sha256', $orderId, $merchantKey);

    $this->setProtectedProperty('configuration', ['merchant_key' => $merchantKey]);

    // No warning should be logged for a valid token; the method will then
    // attempt to load the order entity, which throws in a unit test context
    // because there is no Drupal container. We catch that to verify the
    // token check itself passed.
    $this->logger->expects($this->never())->method('warning');

    $request = $this->buildNotifyRequest([
      'order_id' => $orderId,
      'status' => 'success',
      'token' => $validToken,
    ]);

    try {
      $this->gateway->onNotify($request);
    }
    catch (\Exception $e) {
      // Expected: Order::load() fails without a Drupal container.
      // The important assertion is that no warning was logged.
    }
  }

  // -------------------------------------------------------------------------
  // Helpers
  // -------------------------------------------------------------------------

  /**
   * Sets a protected/private property on the gateway via reflection.
   */
  private function setProtectedProperty(string $name, mixed $value): void {
    $class = new \ReflectionClass($this->gateway);
    // Walk up the class hierarchy to find the property.
    while ($class !== FALSE) {
      if ($class->hasProperty($name)) {
        $prop = $class->getProperty($name);
        $prop->setAccessible(TRUE);
        $prop->setValue($this->gateway, $value);
        return;
      }
      $class = $class->getParentClass();
    }
    throw new \RuntimeException("Property '{$name}' not found in class hierarchy.");
  }

  /**
   * Builds a mock Symfony Request whose getContent() returns the given data as JSON.
   */
  private function buildNotifyRequest(array $data): Request {
    $request = $this->createMock(Request::class);
    $request->method('getContent')->willReturn(json_encode($data));
    return $request;
  }

}
