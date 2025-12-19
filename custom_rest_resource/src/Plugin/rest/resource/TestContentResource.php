<?php

namespace Drupal\custom_rest_resource\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Provides a REST resource for Test content type.
 *
 * @RestResource(
 *   id = "test_content_resource",
 *   label = @Translation("Test Content Resource"),
 *   uri_paths = {
 *     "canonical" = "/api/test/{id}"
 *   }
 * )
 */
class TestContentResource extends ResourceBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs a new TestContentResource object.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param array $serializer_formats
   *   The available serialization formats.
   * @param \Psr\Log\LoggerInterface $logger
   *   A logger instance.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    EntityTypeManagerInterface $entity_type_manager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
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
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Responds to GET requests for a single test content.
   *
   * @param int $id
   *   The node ID.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response containing test content data.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   Thrown when the node does not exist or is not of type 'test'.
   */
  public function get(int $id): ResourceResponse {
    // Load the node.
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node = $node_storage->load($id);

    // Check if node exists and is of type 'test'.
    if (!$node || $node->bundle() !== 'test') {
      throw new NotFoundHttpException('Test content not found.');
    }

    // Check access.
    if (!$node->access('view')) {
      throw new NotFoundHttpException('Access denied to this test content.');
    }

    // Build response data.
    $data = $this->buildNodeData($node);

    // Create response with cache metadata.
    $response = new ResourceResponse($data);
    $cache_metadata = new CacheableMetadata();
    $cache_metadata->addCacheableDependency($node);
    $cache_metadata->addCacheTags(['node:' . $node->id()]);
    $response->addCacheableDependency($cache_metadata);

    return $response;
  }

  /**
   * Build structured data from a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return array
   *   Structured data array.
   */
  protected function buildNodeData(NodeInterface $node): array {
    // Output order:
    // id, uuid, code, title, description,
    // categories, eta, price, discounted_price.
    $data = [];

    // id, uuid.
    $data['id'] = (int) $node->id();

    // title.
    $data['title'] = $node->getTitle();

    // code.
    if ($node->hasField('field_code') && !$node->get('field_code')->isEmpty()) {
      $data['code'] = $node->get('field_code')->value;
    }
    else {
      $data['code'] = '';
    }

    // description.
    if ($node->hasField('field_description') && !$node->get('field_description')->isEmpty()) {
      $data['description'] = $node->get('field_description')->value;
    }
    else {
      $data['description'] = '';
    }

    // categories: array of { tid, name }.
    $data['categories'] = [];
    if ($node->hasField('field_category') && !$node->get('field_category')->isEmpty()) {
      foreach ($node->get('field_category') as $item) {
        if ($item->entity instanceof Term) {
          $data['categories'][] = [
            'tid' => (int) $item->entity->id(),
            'name' => $item->entity->label(),
          ];
        }
      }
    }

    // eta.
    if ($node->hasField('field_eta') && !$node->get('field_eta')->isEmpty()) {
      $data['eta'] = $node->get('field_eta')->value;
    }
    else {
      $data['eta'] = '';
    }

    // price.
    if ($node->hasField('field_price') && !$node->get('field_price')->isEmpty()) {
      $data['price'] = (float) $node->get('field_price')->value;
    }
    else {
      $data['price'] = NULL;
    }

    // discounted_price.
    if ($node->hasField('field_discounted_price') && !$node->get('field_discounted_price')->isEmpty()) {
      $data['discounted_price'] = (float) $node->get('field_discounted_price')->value;
    }
    else {
      $data['discounted_price'] = NULL;
    }

    return $data;
  }

}
