<?php

namespace Drupal\custom_rest_resource\Plugin\rest\resource;

use Drupal\rest\Plugin\ResourceBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Psr\Log\LoggerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\razorpay_api\Service\RazorpayApiService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides Order Init REST Resource.
 *
 * @RestResource(
 *   id = "order_init_resource",
 *   label = @Translation("Order Init Resource"),
 *   uri_paths = {
 *     "create" = "/api/orders/init"
 *   }
 * )
 */
class OrderInitResource extends ResourceBase {

  /**
   * The current user proxy.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * Time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Razorpay API service.
   *
   * @var \Drupal\razorpay_api\Service\RazorpayApiService
   */
  protected $razorpayApi;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    AccountProxyInterface $current_user,
    EntityTypeManagerInterface $entity_type_manager,
    TimeInterface $time,
    RazorpayApiService $razorpay_api,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->currentUser = $current_user;
    $this->entityTypeManager = $entity_type_manager;
    $this->time = $time;
    $this->razorpayApi = $razorpay_api;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->getParameter('serializer.formats'),
      $container->get('logger.factory')->get('custom_rest_resource'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('datetime.time'),
      $container->get('razorpay_api.api')
    );
  }

  /**
   * POST: Create order and Razorpay order.
   *
   * @param array $data
   *   The decoded JSON payload.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response payload.
   */
  public function post(array $data): JsonResponse {

    if (empty($data['tests']) || !is_array($data['tests'])) {
      return new JsonResponse(['message' => 'Tests are required'], Response::HTTP_BAD_REQUEST);
    }

    $uid = (int) $this->currentUser->id();
    if ($uid === 0) {
      return new JsonResponse(['message' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
    }

    // Permission: ensure user can create 'order' content.
    if (!$this->currentUser->hasPermission('create order content')) {
      return new JsonResponse(['message' => 'Forbidden'], Response::HTTP_FORBIDDEN);
    }

    // Sanitize and load tests via entity storage.
    $test_ids = array_values(array_unique(array_map('intval', $data['tests'])));
    $test_ids = array_filter($test_ids, static fn($id) => $id > 0);
    $node_storage = $this->entityTypeManager->getStorage('node');
    $paragraph_storage = $this->entityTypeManager->getStorage('paragraph');

    $tests = $node_storage->loadMultiple($test_ids);
    if (count($tests) !== count($test_ids)) {
      return new JsonResponse(['message' => 'Invalid test selected'], Response::HTTP_BAD_REQUEST);
    }

    $total = 0;
    $items = [];

    foreach ($tests as $test) {
      // Access and field validations.
      if (!$test->access('view', $this->currentUser)) {
        return new JsonResponse(['message' => 'Access denied for selected test'], Response::HTTP_FORBIDDEN);
      }

      // Calculate price: prefer field_discounted_price when exists and
      // not empty.
      if ($test->hasField('field_discounted_price') && !$test->get('field_discounted_price')->isEmpty()) {
        // Use discounted price even if it's 0. Cast to float to ensure numeric.
        $price = (float) $test->get('field_discounted_price')->value;
      }
      else {
        // Fallback to field_price.
        if (!$test->hasField('field_price') || $test->get('field_price')->isEmpty()) {
          return new JsonResponse(['message' => 'Selected test is missing price'], Response::HTTP_BAD_REQUEST);
        }
        $price = (float) $test->get('field_price')->value;
      }

      if ($price < 0) {
        return new JsonResponse(['message' => 'Invalid price detected'], Response::HTTP_BAD_REQUEST);
      }

      $total += $price;

      $paragraph = $paragraph_storage->create([
        'type' => 'order_item',
        'field_test' => ['target_id' => $test->id()],
        'field_price' => $price,
      ]);
      $paragraph->save();

      $items[] = [
        'target_id' => $paragraph->id(),
        'target_revision_id' => $paragraph->getRevisionId(),
      ];
    }

    // Create order via entity storage.
    $order = $node_storage->create([
      'type' => 'order',
      'title' => 'Order - ' . $this->time->getRequestTime(),
      'field_order_items' => $items,
      'field_total_amount' => $total,
      'field_total_payable_amount' => $total,
      'field_payment_status' => 'initiated',
      'field_user' => ['target_id' => $uid],
      'uid' => $uid,
      'status' => 1,
    ]);
    $order->save();

    // Create Razorpay order using service.
    $razorpayOrder = $this->razorpayApi->createOrder([
      'amount' => $total,
      'currency' => 'INR',
      'receipt' => 'drupal_order_' . $order->id(),
    ]);

    // Service logs error internally and returns NULL on failure.
    if (!$razorpayOrder) {
      return new JsonResponse(['message' => 'Failed to initialize payment'], Response::HTTP_BAD_GATEWAY);
    }

    $order->set('field_razorpay_order_id', $razorpayOrder['id']);
    $order->set('field_payment_status', 'payment_pending');
    $order->save();

    return new JsonResponse([
      'order_nid' => $order->id(),
      'razorpay_order_id' => $razorpayOrder['id'],
      'amount' => (int) ($total * 100),
      'currency' => 'INR',
    ], Response::HTTP_CREATED);
  }

}
