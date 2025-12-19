<?php

namespace Drupal\custom_rest_resource\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Provides a REST resource for Package content type.
 *
 * @RestResource(
 *   id = "package_content_resource",
 *   label = @Translation("Package Content Resource"),
 *   uri_paths = {
 *     "canonical" = "/api/package/{id}"
 *   }
 * )
 */
class PackageContentResource extends ResourceBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs a new PackageContentResource object.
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
   * Responds to GET requests for a single package content.
   *
   * @param int $id
   *   The node ID.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response containing package content data.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   Thrown when the node does not exist or is not of type 'packages'.
   */
  public function get(int $id): ResourceResponse {
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node = $node_storage->load($id);

    if (!$node || $node->bundle() !== 'packages') {
      throw new NotFoundHttpException('Package content not found.');
    }

    if (!$node->access('view')) {
      throw new NotFoundHttpException('Access denied to this package content.');
    }

    $data = $this->buildNodeData($node);

    $response = new ResourceResponse($data);
    $cache_metadata = new CacheableMetadata();
    $cache_metadata->addCacheableDependency($node);
    $cache_metadata->addCacheTags(['node:' . $node->id()]);
    $response->addCacheableDependency($cache_metadata);

    return $response;
  }

  /**
   * Build structured data from a package node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return array
   *   Structured data array.
   */
  protected function buildNodeData(NodeInterface $node): array {
    $data = [];

    $data['id'] = (int) $node->id();
    $data['title'] = $node->getTitle();

    // Description (formatted, long).
    $data['description'] = '';
    if ($node->hasField('field_description') && !$node->get('field_description')->isEmpty()) {
      $data['description'] = $node->get('field_description')->value;
    }

    // Discounted price (decimal).
    $data['discounted_price'] = NULL;
    if ($node->hasField('field_discounted_price') && !$node->get('field_discounted_price')->isEmpty()) {
      $data['discounted_price'] = (float) $node->get('field_discounted_price')->value;
    }

    // ETA (plain text).
    $data['eta'] = '';
    if ($node->hasField('field_eta') && !$node->get('field_eta')->isEmpty()) {
      $data['eta'] = $node->get('field_eta')->value;
    }

    // Featured Order (integer).
    $data['featured_display_order'] = NULL;
    if ($node->hasField('field_featured_display_order') && !$node->get('field_featured_display_order')->isEmpty()) {
      $data['featured_display_order'] = (int) $node->get('field_featured_display_order')->value;
    }

    // Featured Package (boolean).
    $data['featured_package'] = FALSE;
    if ($node->hasField('field_featured_package') && !$node->get('field_featured_package')->isEmpty()) {
      $data['featured_package'] = (bool) $node->get('field_featured_package')->value;
    }

    // Hero Package (boolean).
    $data['hero_package'] = FALSE;
    if ($node->hasField('field_hero_package') && !$node->get('field_hero_package')->isEmpty()) {
      $data['hero_package'] = (bool) $node->get('field_hero_package')->value;
    }

    // Price (decimal).
    $data['price'] = NULL;
    if ($node->hasField('field_price') && !$node->get('field_price')->isEmpty()) {
      $data['price'] = (float) $node->get('field_price')->value;
    }

    // Tests Included: paragraph items of type Package Tests.
    $data['tests_included'] = [];
    if ($node->hasField('field_tests_included') && !$node->get('field_tests_included')->isEmpty()) {
      foreach ($node->get('field_tests_included')->referencedEntities() as $paragraph) {
        if ($paragraph instanceof Paragraph && $paragraph->bundle() === 'package_tests') {
          $item = [
            'description' => '',
            'test_title' => '',
          ];
          // Paragraph Description (formatted, long, with summary).
          if ($paragraph->hasField('field_description') && !$paragraph->get('field_description')->isEmpty()) {
            $item['description'] = $paragraph->get('field_description')->value;
          }
          // Paragraph Test title (plain text).
          if ($paragraph->hasField('field_test_title') && !$paragraph->get('field_test_title')->isEmpty()) {
            $item['test_title'] = $paragraph->get('field_test_title')->value;
          }
          $data['tests_included'][] = $item;
        }
      }
    }

    // Total Test Included (plain text).
    $data['total_test_included'] = '';
    if ($node->hasField('field_total_test_included') && !$node->get('field_total_test_included')->isEmpty()) {
      $data['total_test_included'] = $node->get('field_total_test_included')->value;
    }

    return $data;
  }

}
