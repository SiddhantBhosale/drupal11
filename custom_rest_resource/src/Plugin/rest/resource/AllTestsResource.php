<?php

namespace Drupal\custom_rest_resource\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides a REST resource to list all tests.
 *
 * @RestResource(
 *   id = "all_tests_resource",
 *   label = @Translation("All Tests Resource"),
 *   uri_paths = {
 *     "canonical" = "/api/tests/all"
 *   }
 * )
 */
class AllTestsResource extends ResourceBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected RequestStack $requestStack;

  /**
   * Constructs a new AllTestsResource object.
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
   * @param \Symfony\Component\HttpFoundation\RequestStack $request_stack
   *   The request stack service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    EntityTypeManagerInterface $entity_type_manager,
    RequestStack $request_stack,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
    $this->requestStack = $request_stack;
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
      $container->get('request_stack'),
    );
  }

  /**
   * Responds to GET requests for all test content.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response containing all test content.
   */
  public function get(): ResourceResponse {
    $request = $this->requestStack->getCurrentRequest();
    // Get query parameters for filtering and sorting.
    $published_only = $request->query->get('published', 'true') === 'true';
    $sort_field = $request->query->get('sort', 'created');
    $sort_direction = strtoupper($request->query->get('direction', 'DESC'));

    // Validate sort direction.
    if (!in_array($sort_direction, ['ASC', 'DESC'])) {
      $sort_direction = 'DESC';
    }
    // No pagination: return all matching nodes in a single response.
    // Build query.
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->condition('type', 'test')
      ->accessCheck(TRUE);

    // Filter by published status.
    if ($published_only) {
      $query->condition('status', 1);
    }

    // Add sorting.
    $valid_sort_fields = ['created', 'changed', 'title', 'nid'];
    if (in_array($sort_field, $valid_sort_fields)) {
      $query->sort($sort_field, $sort_direction);
    }
    else {
      $query->sort('created', 'DESC');
    }

    // Count total before pagination using efficient entity query count().
    $count_query = clone $query;
    $total = (int) $count_query->count()->execute();
    // No pagination: do not set a range; retrieve all matching node IDs.
    $nids = $query->execute();

    $data = [];
    if (!empty($nids)) {
      $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);

      foreach ($nodes as $node) {
        if ($node->access('view')) {
          $data[] = $this->buildNodeData($node);
        }
      }
    }

    // Build minimal response: data + total count only.
    $response_data = [
      'data' => $data,
      'total' => $total,
    ];

    $response = new ResourceResponse($response_data);

    // Add cache metadata.
    $cache_metadata = new CacheableMetadata();
    $cache_metadata->addCacheTags(['node_list:test']);
    $cache_metadata->addCacheContexts(['url.query_args']);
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


    // id.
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
    /*if ($node->hasField('field_description') && !$node->get('field_description')->isEmpty()) {
      $data['description'] = $node->get('field_description')->value;
    }
    else {
      $data['description'] = '';
    }*/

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

    // read more - link to REST API endpoint.
    $data['read_more'] = '/api/test/' . $node->id();

  
    return $data;
  }

}
