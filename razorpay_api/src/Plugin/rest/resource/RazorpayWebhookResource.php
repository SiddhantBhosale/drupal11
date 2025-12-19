<?php

namespace Drupal\razorpay_api\Plugin\rest\resource;

use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\EventDispatcher\GenericEvent;

/**
 * Provides a resource to handle Razorpay webhooks.
 *
 * @RestResource(
 *   id = "razorpay_webhook",
 *   label = @Translation("Razorpay Webhook"),
 *   uri_paths = {
 *     "create" = "/api/razorpay/webhook"
 *   }
 * )
 */
class RazorpayWebhookResource extends ResourceBase {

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
   *   Webhook data.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The HTTP response object.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   */
  public function post(array $data) {
    $request = \Drupal::request();
    $webhook_signature = $request->headers->get('X-Razorpay-Signature');
    $webhook_body = $request->getContent();

    // Validate webhook signature header exists.
    if (empty($webhook_signature)) {
      $this->logger->warning('Webhook received without signature header');
      throw new BadRequestHttpException('Missing webhook signature');
    }

    // Verify webhook signature.
    try {
      if (!$this->verificationService->verifyWebhookSignature($webhook_body, $webhook_signature)) {
        $this->logger->warning('Invalid webhook signature received');
        throw new BadRequestHttpException('Invalid webhook signature');
      }
    }
    catch (\Exception $e) {
      $this->logger->error('Webhook verification failed: @message', [
        '@message' => $e->getMessage(),
      ]);
      throw new BadRequestHttpException('Webhook verification failed');
    }

    // Validate webhook data structure.
    if (empty($data['event']) || empty($data['payload'])) {
      $this->logger->error('Invalid webhook payload structure');
      throw new BadRequestHttpException('Invalid webhook payload');
    }

    // Process webhook event.
    try {
      $event = new GenericEvent($data);
      \Drupal::service('event_dispatcher')->dispatch($event, 'razorpay_api.webhook_received');

      $this->logger->info('Razorpay webhook processed successfully: @event', [
        '@event' => $data['event'],
      ]);

      return new ResourceResponse([
        'status' => 'success',
        'message' => 'Webhook processed',
      ], 200);
    }
    catch (\Exception $e) {
      $this->logger->error('Webhook processing error: @message', [
        '@message' => $e->getMessage(),
      ]);

      // Still return 200 to Razorpay to prevent retries for processing errors.
      // The error is logged and stored for manual review.
      return new ResourceResponse([
        'status' => 'error',
        'message' => 'Webhook received but processing failed',
      ], 200);
    }
  }

}
