<?php

namespace Drupal\custom_rest_resource\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Core\File\FileUrlGeneratorInterface;

/**
 * Provides a REST resource to list featured packages with image URLs.
 *
 * @RestResource(
 *   id = "featured_packages_resource",
 *   label = @Translation("All Packages Featured Resource"),
 *   uri_paths = {
 *     "canonical" = "/api/packages/featured"
 *   }
 * )
 */
class FeaturedPackagesResource extends ResourceBase {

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
   * The file URL generator service.
   *
   * @var \Drupal\Core\File\FileUrlGeneratorInterface
   */
  protected $fileUrlGenerator;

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
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $file_url_generator
   *   The file URL generator service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    EntityTypeManagerInterface $entity_type_manager,
    RequestStack $request_stack,
    FileUrlGeneratorInterface $file_url_generator,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
    $this->requestStack = $request_stack;
    $this->fileUrlGenerator = $file_url_generator;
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
      $container->get('file_url_generator'),
    );
  }

  /**
   * Responds to GET requests to return featured packages with image URLs.
   *
   * @return \Drupal\rest\ResourceResponse
   *   REST response with featured package data.
   */
  public function get(): ResourceResponse {
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->condition('type', 'packages')
      ->condition('field_featured_package', 1)
      ->condition('status', 1)
      ->sort('field_featured_display_order', 'ASC')
      ->range(0, 5)
      ->accessCheck(TRUE);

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
   * Builds structured array data from a featured package node entity.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The package node entity.
   *
   * @return array
   *   Structured featured package data with image URL.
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

    if ($node->hasField('field_featured_package') && $node->get('field_featured_package')->value && $node->hasField('field_featured_image') && !$node->get('field_featured_image')->isEmpty()) {
      $file = $node->get('field_featured_image')->entity;
      if ($file) {
        $data['featured_image_url'] = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
      }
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
