<?php

namespace Drupal\razorpay_api\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Datetime\TimeInterface;

/**
 * Service for managing Orders.
 */
class OrderService {

  /**
   * Entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Time service.
   *
   * @var \Drupal\Core\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Constructs an OrderService object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, AccountProxyInterface $current_user, TimeInterface $time) {
    $this->entityTypeManager = $entity_type_manager;
    $this->currentUser = $current_user;
    $this->time = $time;
  }

  /**
   * Creates an Order node.
   *
   * @param array $data
   *   Order data array.
   *
   * @return \Drupal\node\NodeInterface
   *   The created order node.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  public function createOrderNode(array $data) {
    $timestamp = $this->time->getRequestTime();
    $order_id = 'Order #' . date('Ymd-His', $timestamp);

    $order = $this->entityTypeManager->getStorage('node')->create([
      'type' => 'order',
      'title' => $order_id,
      'field_order_id' => $order_id,
      'field_razorpay_order_id' => $data['razorpay_order_id'] ?? '',
      'field_user' => ['target_id' => $data['user_id'] ?? $this->currentUser->id()],
      'field_tests' => array_map(function ($test_id) {
        return ['target_id' => $test_id];
      }, is_array($data['tests']) ? $data['tests'] : [$data['tests']]),
      'field_total_price' => $data['total_price'] ?? 0,
      'field_total_amount' => $data['total_amount'] ?? 0,
      'field_payment_status' => 'Pending',
    ]);

    $order->save();
    return $order;
  }

  /**
   * Updates order status.
   *
   * @param \Drupal\node\NodeInterface $order
   *   The order node.
   * @param string $status
   *   The new status.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  public function updateOrderStatus($order, $status) {
    $order->set('field_payment_status', $status);
    $order->save();
  }

}
