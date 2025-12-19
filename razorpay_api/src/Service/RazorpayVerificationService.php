<?php

namespace Drupal\razorpay_api\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Razorpay\Api\Errors\SignatureVerificationError;

/**
 * Service for Razorpay payment verification.
 */
class RazorpayVerificationService {

  /**
   * The Razorpay API service.
   *
   * @var \Drupal\razorpay_api\Service\RazorpayApiService
   */
  protected $razorpayService;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Constructs a RazorpayVerificationService object.
   */
  public function __construct(RazorpayApiService $razorpay_service, LoggerChannelFactoryInterface $logger_factory, ConfigFactoryInterface $config_factory) {
    $this->razorpayService = $razorpay_service;
    $this->logger = $logger_factory->get('razorpay_api');
    $this->configFactory = $config_factory;
  }

  /**
   * Verify Razorpay payment signature.
   *
   * @param string $order_id
   *   Razorpay order ID.
   * @param string $payment_id
   *   Razorpay payment ID.
   * @param string $signature
   *   Payment signature.
   *
   * @return bool
   *   TRUE if signature is valid, FALSE otherwise.
   */
  public function verifyPaymentSignature($order_id, $payment_id, $signature) {
    try {
      $attributes = [
        'razorpay_order_id' => $order_id,
        'razorpay_payment_id' => $payment_id,
        'razorpay_signature' => $signature,
      ];

      // Use Razorpay SDK's utility verification method.
      $this->razorpayService->getApi()->utility->verifyPaymentSignature($attributes);

      $this->logger->info('Payment signature verified: @payment_id', ['@payment_id' => $payment_id]);
      return TRUE;
    }
    catch (SignatureVerificationError $e) {
      $this->logger->warning('Invalid payment signature: @payment_id - @message', [
        '@payment_id' => $payment_id,
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
    catch (\Exception $e) {
      $this->logger->error('Payment verification error: @message', ['@message' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Verify webhook signature.
   *
   * @param string $webhook_body
   *   Raw webhook body.
   * @param string $webhook_signature
   *   Webhook signature from header.
   *
   * @return bool
   *   TRUE if signature is valid, FALSE otherwise.
   */
  public function verifyWebhookSignature($webhook_body, $webhook_signature) {
    // Check if webhook signature is provided.
    if (empty($webhook_signature)) {
      $this->logger->warning('Webhook signature missing in request headers');
      return FALSE;
    }

    try {
      $webhook_secret = $this->configFactory->get('custom_razorpay.settings')->get('webhook_secret');

      // Check if webhook secret is configured.
      if (empty($webhook_secret)) {
        $this->logger->critical('Webhook secret not configured');
        return FALSE;
      }

      // Use Razorpay SDK's utility verification method.
      $this->razorpayService->getApi()->utility->verifyWebhookSignature(
        $webhook_body,
        $webhook_signature,
        $webhook_secret
      );

      $this->logger->info('Webhook signature verified successfully');
      return TRUE;
    }
    catch (SignatureVerificationError $e) {
      $this->logger->warning('Invalid webhook signature: @message', ['@message' => $e->getMessage()]);
      return FALSE;
    }
    catch (\Exception $e) {
      $this->logger->error('Webhook verification error: @message', ['@message' => $e->getMessage()]);
      return FALSE;
    }
  }

}
