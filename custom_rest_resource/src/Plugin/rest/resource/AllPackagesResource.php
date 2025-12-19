<?php

namespace Drupal\custom_rest_resource\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides a REST resource to list all packages without image URLs.
 *
 * @RestResource(
 *   id = "all_packages_resource",
 *   label = @Translation("All Packages Resource"),
 *   uri_paths = {
 *     "canonical" = "/api/packages/all"
 *   }
 * )
 */
class AllPackagesResource extends ResourceBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;


  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * Constructs a new AllPackagesResource object.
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
   * Responds to GET requests to return all packages.
   *
   * @return \Drupal\rest\ResourceResponse
   *   REST response with package data.
   */
  public function get(): ResourceResponse {
    $request = $this->requestStack->getCurrentRequest();
    $published_only = $request->query->get('published', 'true') === 'true';

    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->condition('type', 'packages')
      ->accessCheck(TRUE);

    if ($published_only) {
      $query->condition('status', 1);
    }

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

    $response_data = ['data' => $data, 'total' => count($data)];
    $response = new ResourceResponse($response_data);

    $cache_metadata = new CacheableMetadata();
    $cache_metadata->addCacheTags(['node_list:package']);
    $cache_metadata->addCacheContexts(['url.query_args']);
    $response->addCacheableDependency($cache_metadata);

    return $response;
  }

  /**
   * Builds structured array data from a package node entity.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The package node entity.
   *
   * @return array
   *   Structured package data.
   */
  protected function buildNodeData(NodeInterface $node): array {
    $data = [
      'id' => $node->id(),
      'title' => $node->getTitle(),
      'code' => '',
      'total_tests' => 0,
      'description' => '',
      'eta' => '',
      'price' => NULL,
      'discounted_price' => NULL,
      'tests_included' => [],
    ];

    if ($node->hasField('field_code') && !$node->get('field_code')->isEmpty()) {
      $data['code'] = $node->get('field_code')->value;
    }

    if ($node->hasField('field_total_tests_included') && !$node->get('field_total_tests_included')->isEmpty()) {
      $data['total_tests'] = (int) $node->get('field_total_tests_included')->value;
    }

    if ($node->hasField('field_description') && !$node->get('field_description')->isEmpty()) {
      $data['description'] = $node->get('field_description')->value;
    }

    if ($node->hasField('field_eta') && !$node->get('field_eta')->isEmpty()) {
      $data['eta'] = $node->get('field_eta')->value;
    }

    if ($node->hasField('field_price') && !$node->get('field_price')->isEmpty()) {
      $data['price'] = (float) $node->get('field_price')->value;
    }

    if ($node->hasField('field_discounted_price') && !$node->get('field_discounted_price')->isEmpty()) {
      $data['discounted_price'] = (float) $node->get('field_discounted_price')->value;
    }

    // Extract paragraph tests_included.
    if ($node->hasField('field_tests_included') && !$node->get('field_tests_included')->isEmpty()) {
      foreach ($node->get('field_tests_included')->referencedEntities() as $paragraph) {
        if ($paragraph instanceof Paragraph) {
          $data['tests_included'][] = [
            'test_title' => $paragraph->hasField('field_test_title') && !$paragraph->get('field_test_title')->isEmpty()
              ? $paragraph->get('field_test_title')->value
              : '',
            'description' => $paragraph->hasField('field_description') && !$paragraph->get('field_description')->isEmpty()
              ? $paragraph->get('field_description')->value
              : '',
          ];
        }
      }
    }

    return $data;
  }

}
