<?php

namespace Drupal\razorpay_api\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;

/**
 * Event subscriber for Razorpay events.
 */
class RazorpayEventSubscriber implements EventSubscriberInterface {

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * Entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The state service.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * Constructs a RazorpayEventSubscriber object.
   */
  public function __construct(LoggerChannelFactoryInterface $logger_factory, Connection $database, EntityTypeManagerInterface $entity_type_manager, StateInterface $state) {
    $this->logger = $logger_factory->get('razorpay_api');
    $this->database = $database;
    $this->entityTypeManager = $entity_type_manager;
    $this->state = $state;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() {
    return [
      'razorpay_api.payment_success' => 'onPaymentSuccess',
      'razorpay_api.webhook_received' => 'onWebhookReceived',
    ];
  }

  /**
   * Handle successful payment verification.
   */
  public function onPaymentSuccess(GenericEvent $event) {
    $data = $event->getSubject();
    $payment_id = $data['razorpay_payment_id'] ?? NULL;

    if (!$payment_id) {
      $this->logger->error('Payment ID missing in payment success event');
      return;
    }

    $this->logger->info('Payment successful: @payment_id', [
      '@payment_id' => $payment_id,
    ]);

    // Check if payment node already exists (avoid duplicates from webhook).
    $existing = $this->entityTypeManager
      ->getStorage('node')
      ->loadByProperties([
        'type' => 'payments',
        'field_razorpay_payment_id' => $payment_id,
      ]);

    if (!empty($existing)) {
      $this->logger->info('Payment node already exists for @payment_id, skipping creation', [
        '@payment_id' => $payment_id,
      ]);
      return;
    }

    // Create payment node from frontend verification.
    try {
      $node = $this->entityTypeManager->getStorage('node')->create([
        'type' => 'payment',
        'title' => 'Payment ' . $payment_id,
        'field_razorpay_order_id' => $data['razorpay_order_id'] ?? '',
        'field_razorpay_payment_id' => $payment_id,
        'field_payment_status' => 'captured',
        'status' => 1,
      ]);
      $node->save();

      $order = $this->entityTypeManager
        ->getStorage('node')
        ->loadByProperties([
          'type' => 'order',
          'field_razorpay_order_id' => $data['razorpay_order_id'] ?? '',
        ]);
      $order_node = !empty($order) ? reset($order) : NULL;

      // Execute post-payment business logic.
      if ($order_node) {
        $order_node->set('field_payment_status', 'Completed');
        $order_node->save();
      }

      $this->logger->info('Payment node created from frontend verification: NID @nid', [
        '@nid' => $node->id(),
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to create payment node: @message', [
        '@message' => $e->getMessage(),
      ]);
    }

    // Add your custom business logic here.
    // e.g., Update order status, send email, create commerce order, etc.
  }

  /**
   * Handle webhook events.
   */
  public function onWebhookReceived(GenericEvent $event) {
    $data = $event->getSubject();
    $webhook_id = $data['id'] ?? NULL;
    $webhook_event = $data['event'] ?? 'unknown';

    $this->logger->info('Webhook received: @event (ID: @id)', [
      '@event' => $webhook_event,
      '@id' => $webhook_id,
    ]);

    // Prevent webhook replay attacks - check if already processed.
    if ($webhook_id) {
      $processed = $this->state->get('razorpay_webhook_processed_' . $webhook_id, FALSE);
      if ($processed) {
        $this->logger->warning('Webhook @id already processed, skipping', [
          '@id' => $webhook_id,
        ]);
        return;
      }
    }

    // Handle different webhook events.
    try {
      if (isset($data['event'])) {
        switch ($data['event']) {
          case 'payment.captured':
            $this->handlePaymentCaptured($data);
            break;

          case 'payment.failed':
            $this->handlePaymentFailed($data);
            break;

          case 'order.paid':
            $this->handleOrderPaid($data);
            break;

          default:
            $this->logger->info('Unhandled webhook event: @event', ['@event' => $data['event']]);
        }
      }

      // Mark webhook as processed (prevent replay).
      if ($webhook_id) {
        $this->state->set('razorpay_webhook_processed_' . $webhook_id, TRUE);
      }
    }
    catch (\Exception $e) {
      $this->logger->error('Error processing webhook: @message', [
        '@message' => $e->getMessage(),
      ]);

      // Store failed webhook for manual review/retry.
      $this->storeFailedWebhook($data, $e->getMessage());
    }
  }

  /**
   * Handle payment captured event.
   */
  protected function handlePaymentCaptured(array $data) {
    if (!isset($data['payload']['payment']['entity'])) {
      $this->logger->error('Invalid payment.captured webhook: missing payment entity');
      return;
    }

    $payment = $data['payload']['payment']['entity'];
    $payment_id = $payment['id'] ?? NULL;
    $order_id = $payment['order_id'] ?? '';
    $amount = isset($payment['amount']) ? $payment['amount'] / 100 : 0;
    $method = $payment['method'] ?? 'unknown';
    $email = $payment['email'] ?? '';
    $contact = $payment['contact'] ?? '';

    if (!$payment_id) {
      $this->logger->error('Payment ID missing in webhook payload');
      return;
    }

    $this->logger->info('Processing payment.captured: @payment_id for order @order_id', [
      '@payment_id' => $payment_id,
      '@order_id' => $order_id,
    ]);

    // Check if payment node exists (frontend may have created it).
    $existing = $this->entityTypeManager
      ->getStorage('node')
      ->loadByProperties([
        'type' => 'payment',
        'field_razorpay_payment_id' => $payment_id,
      ]);

    if (!empty($existing)) {
      // Update existing node with complete webhook data.
      $node = reset($existing);
      $node->set('field_payment_amount', $amount);
      $node->set('field_payment_method', $method);
      $node->set('field_payment_status', 'captured');
      $node->set('field_customer_email', $email);
      $node->set('field_customer_contact', $contact);

      try {
        $node->save();
        $this->logger->info('Updated existing payment node @nid for @payment_id', [
          '@nid' => $node->id(),
          '@payment_id' => $payment_id,
        ]);
      }
      catch (\Exception $e) {
        $this->logger->error('Failed to update payment node: @message', [
          '@message' => $e->getMessage(),
        ]);
      }
    }
    else {
      // Create new payment node.
      // Required content type "payment" with fields:
      // - field_razorpay_order_id (Text)
      // - field_razorpay_payment_id (Text)
      // - field_payment_amount (Number - decimal)
      // - field_payment_method (Text)
      // - field_payment_status (List - captured/failed/refunded)
      // - field_customer_email (Email)
      // - field_customer_contact (Telephone)
      try {
        $node = $this->entityTypeManager->getStorage('node')->create([
          'type' => 'payment',
          'title' => 'Payment ' . $payment_id,
          'field_razorpay_order_id' => $order_id,
          'field_razorpay_payment_id' => $payment_id,
          'field_payment_amount' => $amount,
          'field_payment_method' => $method,
          'field_payment_status' => 'captured',
          'field_customer_email' => $email,
          'field_customer_contact' => $contact,
          'status' => 1,
        ]);
        $node->save();

        $this->logger->info('Payment node created from webhook: NID @nid for @payment_id', [
          '@nid' => $node->id(),
          '@payment_id' => $payment_id,
        ]);
      }
      catch (\Exception $e) {
        $this->logger->error('Failed to create payment node: @message', [
          '@message' => $e->getMessage(),
        ]);
        // Re-throw to trigger failed webhook storage.
        throw $e;
      }
    }

    // Execute post-payment business logic.
    $this->executePostPaymentLogic($payment_id, $order_id, $amount, $email);
  }

  /**
   * Handle payment failed event.
   */
  protected function handlePaymentFailed(array $data) {
    if (!isset($data['payload']['payment']['entity'])) {
      $this->logger->error('Invalid payment.failed webhook: missing payment entity');
      return;
    }

    $payment = $data['payload']['payment']['entity'];
    $payment_id = $payment['id'] ?? NULL;
    $order_id = $payment['order_id'] ?? '';
    $error_code = $payment['error_code'] ?? 'unknown';
    $error_description = $payment['error_description'] ?? 'Payment failed';
    $error_source = $payment['error_source'] ?? 'unknown';
    $error_step = $payment['error_step'] ?? 'unknown';
    $error_reason = $payment['error_reason'] ?? 'unknown';

    if (!$payment_id) {
      $this->logger->error('Payment ID missing in failed payment webhook');
      return;
    }

    $this->logger->warning('Payment failed: @payment_id - @error (@code)', [
      '@payment_id' => $payment_id,
      '@error' => $error_description,
      '@code' => $error_code,
    ]);

    // Check for duplicate - don't create multiple failure records.
    $existing = $this->entityTypeManager
      ->getStorage('node')
      ->loadByProperties([
        'type' => 'payment',
        'field_razorpay_payment_id' => $payment_id,
        'field_payment_status' => 'failed',
      ]);

    if (!empty($existing)) {
      $this->logger->info('Payment failure already recorded for @payment_id', [
        '@payment_id' => $payment_id,
      ]);
      return;
    }

    // Create payment failure node for tracking and analytics.
    try {
      $node = $this->entityTypeManager->getStorage('node')->create([
        'type' => 'payment',
        'title' => 'Payment Failed - ' . $payment_id,
        'field_razorpay_order_id' => $order_id,
        'field_razorpay_payment_id' => $payment_id,
        'field_payment_status' => 'failed',
        'field_error_code' => $error_code,
        'field_error_description' => $error_description,
        'field_error_source' => $error_source,
        'field_error_step' => $error_step,
        'field_error_reason' => $error_reason,
        'status' => 1,
      ]);
      $node->save();

      $this->logger->info('Payment failure node created: NID @nid', [
        '@nid' => $node->id(),
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to create payment failure node: @message', [
        '@message' => $e->getMessage(),
      ]);
    }

    // Execute failure handling logic.
    $this->executePaymentFailureLogic($payment_id, $order_id, $error_code, $error_description);
  }

  /**
   * Handle order paid event.
   */
  protected function handleOrderPaid(array $data) {
    $this->logger->info('Order paid: @order_id', [
      '@order_id' => $data['payload']['order']['entity']['id'] ?? 'unknown',
    ]);
    // Add your logic here.
  }

  /**
   * Execute post-payment business logic.
   *
   * @param string $payment_id
   *   Razorpay payment ID.
   * @param string $order_id
   *   Razorpay order ID.
   * @param float $amount
   *   Payment amount.
   * @param string $email
   *   Customer email.
   */
  protected function executePostPaymentLogic($payment_id, $order_id, $amount, $email) {
    // @todo Implement business logic: send confirmation email, update
    // Commerce order status, update inventory/stock, trigger fulfillment,
    // sync with external CRM/ERP systems, send admin notification.
    $this->logger->info('Post-payment logic executed for @payment_id', [
      '@payment_id' => $payment_id,
    ]);
  }

  /**
   * Execute payment failure logic.
   *
   * @param string $payment_id
   *   Razorpay payment ID.
   * @param string $order_id
   *   Razorpay order ID.
   * @param string $error_code
   *   Error code.
   * @param string $error_description
   *   Error description.
   */
  protected function executePaymentFailureLogic($payment_id, $order_id, $error_code, $error_description) {
    // @todo Implement failure handling: send failure notification with retry
    // link, update order status, release reserved inventory, log for
    // analytics/fraud detection, notify admin for high-value failures.
    $this->logger->info('Payment failure logic executed for @payment_id', [
      '@payment_id' => $payment_id,
    ]);
  }

  /**
   * Store failed webhook for manual review/retry.
   *
   * @param array $webhook_data
   *   Webhook data.
   * @param string $error_message
   *   Error message.
   */
  protected function storeFailedWebhook(array $webhook_data, $error_message) {
    try {
      $this->database->insert('razorpay_failed_webhooks')
        ->fields([
          'webhook_id' => $webhook_data['id'] ?? '',
          'event_type' => $webhook_data['event'] ?? 'unknown',
          'payload' => json_encode($webhook_data),
          'error_message' => $error_message,
          'created' => time(),
          'retry_count' => 0,
        ])
        ->execute();

      $this->logger->info('Failed webhook stored for manual review: @event', [
        '@event' => $webhook_data['event'] ?? 'unknown',
      ]);
    }
    catch (\Exception $e) {
      $this->logger->critical('Failed to store failed webhook: @message', [
        '@message' => $e->getMessage(),
      ]);
    }
  }

}
