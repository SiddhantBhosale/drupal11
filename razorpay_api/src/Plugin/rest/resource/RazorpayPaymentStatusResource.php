<?php

namespace Drupal\razorpay_api\Plugin\rest\resource;

use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides a resource to check Razorpay payment status.
 *
 * @RestResource(
 *   id = "razorpay_payment_status",
 *   label = @Translation("Razorpay Payment Status"),
 *   uri_paths = {
 *     "canonical" = "/api/razorpay/status/{payment_id}"
 *   }
 * )
 */
class RazorpayPaymentStatusResource extends ResourceBase {

  /**
   * The Razorpay API service.
   *
   * @var \Drupal\razorpay_api\Service\RazorpayApiService
   */
  protected $razorpayService;

  /**
   * Entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->razorpayService = $container->get('razorpay_api.api');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * Responds to GET requests.
   *
   * @param string $payment_id
   *   Razorpay payment ID.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The HTTP response object.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   */
  public function get($payment_id) {
    // Check permissions.
    if (!$this->currentUser->hasPermission('access razorpay api')) {
      throw new AccessDeniedHttpException('Access denied to Razorpay API');
    }

    // Validate payment ID format.
    if (empty($payment_id) || !preg_match('/^pay_[a-zA-Z0-9]+$/', $payment_id)) {
      throw new NotFoundHttpException('Invalid payment ID format');
    }

    // First check our database for the payment.
    $payment_nodes = $this->entityTypeManager
      ->getStorage('node')
      ->loadByProperties([
        'type' => 'payment',
        'field_razorpay_payment_id' => $payment_id,
      ]);

    if (!empty($payment_nodes)) {
      $node = reset($payment_nodes);
      $status = $node->get('field_payment_status')->value ?? 'unknown';
      $amount = $node->get('field_payment_amount')->value ?? 0;
      $order_id = $node->get('field_razorpay_order_id')->value ?? '';

      return new ResourceResponse([
        'success' => TRUE,
        'payment_id' => $payment_id,
        'order_id' => $order_id,
        'status' => $status,
        'amount' => $amount,
        'source' => 'database',
      ], 200);
    }

    // If not in database, fetch from Razorpay API.
    try {
      $payment = $this->razorpayService->fetchPayment($payment_id);

      if (!$payment) {
        throw new NotFoundHttpException('Payment not found');
      }

      return new ResourceResponse([
        'success' => TRUE,
        'payment_id' => $payment_id,
        'order_id' => $payment['order_id'] ?? '',
        'status' => $payment['status'] ?? 'unknown',
        'amount' => isset($payment['amount']) ? $payment['amount'] / 100 : 0,
        'method' => $payment['method'] ?? 'unknown',
        'source' => 'razorpay_api',
      ], 200);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to fetch payment status: @message', [
        '@message' => $e->getMessage(),
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'message' => 'Unable to fetch payment status',
        'error_code' => 'FETCH_ERROR',
      ], 500);
    }
  }

}
