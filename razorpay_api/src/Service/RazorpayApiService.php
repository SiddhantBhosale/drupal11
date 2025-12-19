<?php

namespace Drupal\razorpay_api\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Razorpay\Api\Api;
use Razorpay\Api\Errors\Error;

/**
 * Service for Razorpay API operations.
 */
class RazorpayApiService {

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Razorpay API instance.
   *
   * @var \Razorpay\Api\Api
   */
  protected $api;

  /**
   * Razorpay API key.
   *
   * @var string
   */
  protected $keyId;

  /**
   * Razorpay API secret.
   *
   * @var string
   */
  protected $keySecret;

  /**
   * Constructs a RazorpayApiService object.
   *
   * @throws \Exception
   *   When API keys are not configured.
   */
  public function __construct(ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger_factory) {
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('razorpay_api');

    $config = $this->configFactory->get('custom_razorpay.settings');
    $this->keyId = $config->get('key_id');
    $this->keySecret = $config->get('key_secret');

    // Validate API keys are configured.
    if (empty($this->keyId) || empty($this->keySecret)) {
      $this->logger->critical('Razorpay API keys not configured');
      throw new \Exception('Razorpay API keys are not configured. Please configure them in the custom_razorpay settings.');
    }

    // Initialize Razorpay API.
    try {
      $this->api = new Api($this->keyId, $this->keySecret);
    }
    catch (\Exception $e) {
      $this->logger->critical('Failed to initialize Razorpay API: @message', ['@message' => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * Create a Razorpay order.
   *
   * @param array $order_data
   *   Order data including amount, currency, receipt.
   *
   * @return array|null
   *   Order response or NULL on failure.
   *
   * @throws \InvalidArgumentException
   *   When order data is invalid.
   */
  public function createOrder(array $order_data) {
    // Validate amount.
    if (empty($order_data['amount']) || !is_numeric($order_data['amount']) || $order_data['amount'] <= 0) {
      throw new \InvalidArgumentException('Invalid amount: must be a positive number');
    }

    // Validate amount is not too large (max 10 crore rupees = 1 billion paise).
    if ($order_data['amount'] > 10000000) {
      throw new \InvalidArgumentException('Amount exceeds maximum limit of 10,00,00,000 INR');
    }

    try {
      $order = $this->api->order->create([
        'amount' => $order_data['amount'] * 100,
        'currency' => $order_data['currency'] ?? 'INR',
        'receipt' => $order_data['receipt'] ?? 'order_' . time(),
        'notes' => $order_data['notes'] ?? [],
      ]);

      $data = $order->toArray();
      $this->logger->info('Razorpay order created: @order_id for amount @amount', [
        '@order_id' => $data['id'],
        '@amount' => $order_data['amount'],
      ]);

      return $data;
    }
    catch (Error $e) {
      $this->logger->error('Razorpay API error creating order: @code - @message', [
        '@code' => $e->getCode(),
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to create Razorpay order: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Fetch payment details.
   *
   * @param string $payment_id
   *   Razorpay payment ID.
   *
   * @return array|null
   *   Payment details or NULL on failure.
   */
  public function fetchPayment($payment_id) {
    try {
      $payment = $this->api->payment->fetch($payment_id);
      return $payment->toArray();
    }
    catch (Error $e) {
      $this->logger->error('Failed to fetch payment: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to fetch payment: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Get Razorpay key ID for frontend.
   *
   * @return string
   *   Razorpay key ID.
   */
  public function getKeyId() {
    return $this->keyId;
  }

  /**
   * Get Razorpay API instance.
   *
   * @return \Razorpay\Api\Api
   *   Razorpay API instance.
   */
  public function getApi() {
    return $this->api;
  }

}
