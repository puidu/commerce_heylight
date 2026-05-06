<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_heylight\Unit\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\commerce_heylight\Service\HeylightClient;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * @coversDefaultClass \Drupal\commerce_heylight\Service\HeylightClient
 * @group commerce_heylight
 */
class HeylightClientTest extends UnitTestCase {

  protected ClientInterface $httpClient;
  protected CacheBackendInterface $cache;
  protected LoggerChannelInterface $logger;
  protected HeylightClient $client;

  protected function setUp(): void {
    parent::setUp();

    $this->httpClient = $this->createMock(ClientInterface::class);
    $this->cache = $this->createMock(CacheBackendInterface::class);
    $this->logger = $this->createMock(LoggerChannelInterface::class);

    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->logger);

    $this->client = new HeylightClient($this->httpClient, $loggerFactory, $this->cache);
  }

  /**
   * @covers ::getToken
   */
  public function testGetTokenReturnsNullForEmptyMerchantId(): void {
    $this->httpClient->expects($this->never())->method('request');

    $this->assertNull($this->client->getToken('', 'https://api.example.com'));
  }

  /**
   * @covers ::getToken
   */
  public function testGetTokenReturnsNullForEmptyEndpoint(): void {
    $this->httpClient->expects($this->never())->method('request');

    $this->assertNull($this->client->getToken('merchant_key_123', ''));
  }

  /**
   * @covers ::getToken
   */
  public function testGetTokenReturnsCachedTokenWithoutHttpCall(): void {
    $cached = new \stdClass();
    $cached->data = 'cached_bearer_token';

    $this->cache->method('get')->willReturn($cached);
    $this->httpClient->expects($this->never())->method('request');

    $result = $this->client->getToken('merchant_key_123', 'https://api.example.com');

    $this->assertSame('cached_bearer_token', $result);
  }

  /**
   * @covers ::getToken
   */
  public function testGetTokenFetchesStoresAndReturnsToken(): void {
    $this->cache->method('get')->willReturn(FALSE);
    $this->cache->expects($this->once())
      ->method('set')
      ->with($this->anything(), 'fresh_token', $this->greaterThan(time()));

    $this->httpClient->method('request')
      ->willReturn($this->buildHttpResponse(['status' => 'success', 'data' => ['token' => 'fresh_token']]));

    $result = $this->client->getToken('merchant_key_123', 'https://api.example.com');

    $this->assertSame('fresh_token', $result);
  }

  /**
   * @covers ::getToken
   *
   * Trailing slash must be stripped so the appended path does not produce a
   * double-slash, which some API servers reject.
   */
  public function testGetTokenNormalizesTrailingSlashInEndpoint(): void {
    $this->cache->method('get')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with('POST', 'https://api.example.com/auth/v1/generate/', $this->anything())
      ->willReturn($this->buildHttpResponse(['status' => 'success', 'data' => ['token' => 't']]));

    $this->client->getToken('merchant_key_123', 'https://api.example.com/');
  }

  /**
   * @covers ::getToken
   */
  public function testGetTokenPassesCorrectTimeoutOptions(): void {
    $this->cache->method('get')->willReturn(FALSE);

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with($this->anything(), $this->anything(), $this->callback(function (array $options): bool {
        return $options['connect_timeout'] === 5 && $options['timeout'] === 10;
      }))
      ->willReturn($this->buildHttpResponse(['status' => 'success', 'data' => ['token' => 't']]));

    $this->client->getToken('merchant_key_123', 'https://api.example.com');
  }

  /**
   * @covers ::getToken
   */
  public function testGetTokenReturnsNullAndLogsWhenApiReturnsErrorStatus(): void {
    $this->cache->method('get')->willReturn(FALSE);
    $this->httpClient->method('request')
      ->willReturn($this->buildHttpResponse(['status' => 'error', 'message' => 'Invalid key']));

    $this->logger->expects($this->once())->method('error');
    $this->cache->expects($this->never())->method('set');

    $this->assertNull($this->client->getToken('merchant_key_123', 'https://api.example.com'));
  }

  /**
   * @covers ::getToken
   */
  public function testGetTokenReturnsNullAndLogsOnHttpException(): void {
    $this->cache->method('get')->willReturn(FALSE);
    $this->httpClient->method('request')
      ->willThrowException(new \RuntimeException('Connection refused'));

    $this->logger->expects($this->once())->method('error');

    $this->assertNull($this->client->getToken('merchant_key_123', 'https://api.example.com'));
  }

  /**
   * @covers ::createPayment
   */
  public function testCreatePaymentReturnsNullForEmptyToken(): void {
    $this->httpClient->expects($this->never())->method('request');

    $this->assertNull($this->client->createPayment('', 'https://api.example.com', []));
  }

  /**
   * @covers ::createPayment
   */
  public function testCreatePaymentReturnsNullForEmptyEndpoint(): void {
    $this->httpClient->expects($this->never())->method('request');

    $this->assertNull($this->client->createPayment('bearer_token', '', []));
  }

  /**
   * @covers ::createPayment
   */
  public function testCreatePaymentPostsToCorrectUrlAndReturnsDecodedResponse(): void {
    $payload = ['amount' => ['currency' => 'EUR', 'amount' => 199.90]];
    $apiResponse = ['redirect_url' => 'https://checkout.heylight.com/pay/abc123'];

    $this->httpClient->expects($this->once())
      ->method('request')
      ->with('POST', 'https://api.example.com/api/checkout/v1/init/', $this->anything())
      ->willReturn($this->buildHttpResponse($apiResponse));

    $result = $this->client->createPayment('bearer_token', 'https://api.example.com', $payload);

    $this->assertSame($apiResponse, $result);
  }

  /**
   * @covers ::createPayment
   */
  public function testCreatePaymentSendsBearerTokenInAuthorizationHeader(): void {
    $this->httpClient->expects($this->once())
      ->method('request')
      ->with($this->anything(), $this->anything(), $this->callback(function (array $options): bool {
        return ($options['headers']['Authorization'] ?? '') === 'Bearer my_token';
      }))
      ->willReturn($this->buildHttpResponse(['redirect_url' => 'https://example.com']));

    $this->client->createPayment('my_token', 'https://api.example.com', []);
  }

  /**
   * @covers ::createPayment
   */
  public function testCreatePaymentReturnsNullAndLogsOnRequestException(): void {
    $guzzleRequest = new GuzzleRequest('POST', 'https://api.example.com');
    $this->httpClient->method('request')
      ->willThrowException(new RequestException('Network error', $guzzleRequest));

    $this->logger->expects($this->atLeastOnce())->method('error');

    $this->assertNull($this->client->createPayment('bearer_token', 'https://api.example.com', []));
  }

  /**
   * @covers ::createPayment
   */
  public function testCreatePaymentLogsResponseBodyWhenExceptionHasResponse(): void {
    $guzzleRequest = new GuzzleRequest('POST', 'https://api.example.com');
    $errorResponse = $this->buildHttpResponse(['error' => 'Unauthorized']);
    $exception = new RequestException('Unauthorized', $guzzleRequest, $errorResponse);

    $this->httpClient->method('request')->willThrowException($exception);

    // Expects two error log calls: one for the message, one for the body.
    $this->logger->expects($this->exactly(2))->method('error');

    $this->client->createPayment('bearer_token', 'https://api.example.com', []);
  }

  /**
   * Builds a mock PSR-7 response with the given data as the JSON body.
   */
  private function buildHttpResponse(array $data): ResponseInterface {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('getContents')->willReturn(json_encode($data));
    $stream->method('__toString')->willReturn(json_encode($data));

    $response = $this->createMock(ResponseInterface::class);
    $response->method('getBody')->willReturn($stream);

    return $response;
  }

}
