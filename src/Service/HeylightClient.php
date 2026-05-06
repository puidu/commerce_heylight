<?php

namespace Drupal\commerce_heylight\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;

/**
 * Stateless HTTP client for the HeyLight/Compass API.
 *
 * Credentials (merchant_id, endpoint) are passed per-call so a single
 * service instance can serve multiple gateway configurations.
 */
class HeylightClient {

  /**
   * Logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  public function __construct(
    protected ClientInterface $httpClient,
    LoggerChannelFactoryInterface $logger,
    protected CacheBackendInterface $cache,
  ) {
    $this->logger = $logger->get('heylight_service');
  }

  /**
   * Returns a bearer token for the given merchant.
   *
   * Token is fetched and cached it as needed.
   * Cache key is derived from a SHA-256 hash of merchant+endpoint to avoid
   * special characters in cache bin keys.
   */
  public function getToken(string $merchant_id, string $endpoint): ?string {
    // Normalize trailing slash so path concatenation is consistent.
    $endpoint = rtrim($endpoint ?? '', '/');

    if (!$merchant_id || !$endpoint) {
      $this->logger->error('Missing HeyLight credentials.');
      return NULL;
    }

    $cid = 'heylight.token.' . hash('sha256', $merchant_id . $endpoint);
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    try {
      $url = $endpoint . '/auth/v1/generate/';
      $response = $this->httpClient->request('POST', $url, [
        'json'            => ['merchant_key' => $merchant_id],
        'headers'         => ['Content-Type' => 'application/json'],
        'connect_timeout' => 5,
        'timeout'         => 10,
      ]);
      $result = json_decode($response->getBody()->getContents(), TRUE);
      if ($result['status'] == 'success' && !empty($result['data']['token'])) {
        /*
         * Token TTL is 1 hour; cache for ~50 min
         * to avoid using an expired token.
         */
        $this->cache->set($cid, $result['data']['token'], time() + 3000);
        return $result['data']['token'];
      }
      else {
        $this->logger->error('HeyLight token error: @status', ['@status' => $result['status']]);
      }
    }
    catch (\Throwable $e) {
      $this->logger->error('HeyLight token request failed: @msg', ['@msg' => $e->getMessage()]);
    }
    return NULL;
  }

  /**
   * Initialises a HeyLight payment session and returns the API response array.
   */
  public function createPayment(string $token, string $endpoint, array $payment_data): ?array {
    $endpoint = rtrim($endpoint ?? '', '/');
    if (!$token || !$endpoint) {
      return NULL;
    }

    try {
      $response = $this->httpClient->request('POST', $endpoint . '/api/checkout/v1/init/', [
        'json'            => $payment_data,
        'headers'         => [
          'Authorization' => "Bearer $token",
          'Content-Type'  => 'application/json',
        ],
        'connect_timeout' => 5,
        'timeout'         => 10,
      ]);
      return json_decode($response->getBody()->getContents(), TRUE);
    }
    catch (RequestException $e) {
      $this->logger->error('HeyLight payment request failed: @msg', ['@msg' => $e->getMessage()]);
      if ($e->hasResponse()) {
        $this->logger->error('HeyLight error response body: @body', ['@body' => $e->getResponse()->getBody()]);
      }
      return NULL;
    }
  }

}
