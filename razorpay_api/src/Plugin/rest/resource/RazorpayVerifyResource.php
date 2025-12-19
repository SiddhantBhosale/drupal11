<?php

namespace Drupal\razorpay_api\Plugin\rest\resource;

use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\EventDispatcher\GenericEvent;

/**
 * Provides a resource to verify Razorpay payments.
 *
 * @RestResource(
 *   id = "razorpay_verify",
 *   label = @Translation("Razorpay Verify"),
 *   uri_paths = {
 *     "create" = "/api/razorpay/verify"
 *   }
 * )
 */
class RazorpayVerifyResource extends ResourceBase {

  /**
   * The Razorpay verification service.
   *
   * @var \Drupal\razorpay_api\Service\RazorpayVerificationService
   */
  protected $verificationService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->verificationService = $container->get('razorpay_api.verification');
    return $instance;
  }

  /**
   * Responds to POST requests.
   *
   * @param array $data
   *   Request data containing payment details.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The HTTP response object.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   */
  public function post(array $data) {
    // Check permissions.
    if (!$this->currentUser->hasPermission('access razorpay api')) {
      throw new AccessDeniedHttpException('Access denied to Razorpay API');
    }

    // Validate required fields with specific error messages.
    if (empty($data['razorpay_order_id'])) {
      throw new BadRequestHttpException('razorpay_order_id is required');
    }

    if (empty($data['razorpay_payment_id'])) {
      throw new BadRequestHttpException('razorpay_payment_id is required');
    }

    if (empty($data['razorpay_signature'])) {
      throw new BadRequestHttpException('razorpay_signature is required');
    }

    // Verify signature.
    try {
      $is_valid = $this->verificationService->verifyPaymentSignature(
        $data['razorpay_order_id'],
        $data['razorpay_payment_id'],
        $data['razorpay_signature']
      );

      if ($is_valid) {
        // Dispatch event for successful payment.
        $event = new GenericEvent($data);
        \Drupal::service('event_dispatcher')->dispatch($event, 'razorpay_api.payment_success');

        return new ResourceResponse([
          'success' => TRUE,
          'message' => 'Payment verified successfully',
          'payment_id' => $data['razorpay_payment_id'],
          'order_id' => $data['razorpay_order_id'],
        ], 200);
      }
      else {
        // Log suspicious activity - invalid signature.
        $this->logger->warning('Payment verification failed for order @order_id', [
          '@order_id' => $data['razorpay_order_id'],
        ]);

        return new ResourceResponse([
          'success' => FALSE,
          'message' => 'Payment verification failed. Invalid signature.',
          'error_code' => 'INVALID_SIGNATURE',
        ], 400);
      }
    }
    catch (\Exception $e) {
      $this->logger->error('Payment verification error: @message', [
        '@message' => $e->getMessage(),
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'message' => 'Payment verification error. Please contact support.',
        'error_code' => 'VERIFICATION_ERROR',
      ], 500);
    }
  }

}
