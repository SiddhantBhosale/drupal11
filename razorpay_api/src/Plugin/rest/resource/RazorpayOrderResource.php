<?php

namespace Drupal\razorpay_api\Plugin\rest\resource;

use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides a resource to create Razorpay orders.
 *
 * @RestResource(
 *   id = "razorpay_order",
 *   label = @Translation("Razorpay Order"),
 *   uri_paths = {
 *     "create" = "/api/razorpay/order"
 *   }
 * )
 */
class RazorpayOrderResource extends ResourceBase {

  /**
   * The Razorpay API service.
   *
   * @var \Drupal\razorpay_api\Service\RazorpayApiService
   */
  protected $razorpayService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->razorpayService = $container->get('razorpay_api.api');
    return $instance;
  }

  /**
   * Responds to POST requests.
   *
   * @param array $data
   *   Request data.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The HTTP response object.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   */
  public function post(array $data) {
    // Check if user is authenticated (not anonymous).
    // Next.js must send OAuth Bearer token in Authorization header.
    if ($this->currentUser->isAnonymous()) {
      throw new AccessDeniedHttpException('Authentication required. Please provide a valid access token.');
    }

    // Validate required fields.
    if (empty($data['amount'])) {
      throw new BadRequestHttpException('Amount is required');
    }

    if (!is_numeric($data['amount'])) {
      throw new BadRequestHttpException('Amount must be a valid number');
    }

    if ($data['amount'] <= 0) {
      throw new BadRequestHttpException('Amount must be greater than zero');
    }

    if ($data['amount'] > 10000000) {
      throw new BadRequestHttpException('Amount exceeds maximum limit of 1,00,00,000 INR');
    }

    // Validate currency if provided.
    $allowed_currencies = [
      'INR',
    ];

    if (!empty($data['currency']) && !in_array($data['currency'], $allowed_currencies)) {
      throw new BadRequestHttpException('Invalid currency. Allowed: ' . implode(', ', $allowed_currencies));
    }

    // Create order.
    try {
      $order_data = [
        'amount' => $data['amount'],
        'currency' => $data['currency'] ?? 'INR',
        'receipt' => $data['receipt'] ?? 'order_' . uniqid(),
        'notes' => $data['notes'] ?? [],
      ];

      $order = $this->razorpayService->createOrder($order_data);

      if (!$order) {
        throw new BadRequestHttpException('Failed to create Razorpay order. Please try again.');
      }

      // Create order node.
      $order_service = \Drupal::service('razorpay_api.order_service');
      $order_service->createOrderNode($order);

      return new ResourceResponse([
        'success' => TRUE,
        'order' => $order,
        'key_id' => $this->razorpayService->getKeyId(),
      ], 200);
    }
    catch (\InvalidArgumentException $e) {
      throw new BadRequestHttpException($e->getMessage());
    }
    catch (\Exception $e) {
      $this->logger->error('Order creation failed: @message', ['@message' => $e->getMessage()]);
      throw new BadRequestHttpException('Unable to create order. Please contact support.');
    }
  }

}
