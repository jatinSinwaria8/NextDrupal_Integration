<?php

namespace Drupal\image_style_metadata\EventSubscriber;

use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds image style metadata to JSON:API responses.
 */
class JsonApiImageStyleMetadataSubscriber implements EventSubscriberInterface {

  /**
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * @var \Drupal\Core\Entity\EntityDisplayRepositoryInterface
   */
  protected $displayRepository;

  /**
   * Constructor.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    EntityFieldManagerInterface $entity_field_manager,
    EntityDisplayRepositoryInterface $display_repository
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->entityFieldManager = $entity_field_manager;
    $this->displayRepository = $display_repository;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() {
    return [
      KernelEvents::RESPONSE => ['onResponse', 0],
    ];
  }

  /**
   * React on JSON:API responses.
   */
  public function onResponse(ResponseEvent $event) {
    $request = $event->getRequest();
    $route_name = $request->attributes->get('_route');

    // Only touch JSON:API routes.
    if (strpos((string) $route_name, 'jsonapi.') !== 0) {
      return;
    }

    $response = $event->getResponse();
    if (!$response) {
      return;
    }

    // Only work on JSON / JSON:API responses.
    $content_type = (string) $response->headers->get('Content-Type');
    if (strpos($content_type, 'application/vnd.api+json') === FALSE
      && strpos($content_type, 'application/json') === FALSE) {
      return;
    }

    $raw = $response->getContent();
    if ($raw === '' || $raw === NULL) {
      return;
    }

    $data = json_decode($raw, TRUE);
    if ($data === NULL || !isset($data['data'])) {
      return;
    }

    // Augment the primary data (single resource or collection).
    $data['data'] = $this->augmentData($data['data']);

    // Also augment all "included" resources (paragraphs, media, etc.).
    if (isset($data['included']) && is_array($data['included'])) {
      foreach ($data['included'] as $index => $included_resource) {
        if (is_array($included_resource)) {
          $data['included'][$index] = $this->augmentResource($included_resource);
        }
      }
    }

    $response->setContent(json_encode($data));
  }

  /**
   * Handle single resource or collection.
   *
   * @param array $resourceData
   *   The "data" key from JSON:API response.
   *
   * @return array
   *   Modified data.
   */
  protected function augmentData($resourceData) {
    // Collection.
    if (is_array($resourceData) && isset($resourceData[0]) && is_array($resourceData[0])) {
      foreach ($resourceData as $index => $resource) {
        $resourceData[$index] = $this->augmentResource($resource);
      }
    }
    // Single resource.
    elseif (is_array($resourceData)) {
      $resourceData = $this->augmentResource($resourceData);
    }

    return $resourceData;
  }

  /**
   * Add image_display_styles attribute for a single resource object.
   *
   * @param array $resource
   *   JSON:API resource object.
   *
   * @return array
   *   Modified resource object.
   */
  protected function augmentResource(array $resource) {
    if (empty($resource['type']) || empty($resource['id'])) {
      return $resource;
    }

    // Types look like "node--article", "paragraph--hero", "media--image", etc.
    $type_parts = explode('--', $resource['type']);
    if (count($type_parts) !== 2) {
      return $resource;
    }

    [$entity_type_id, $bundle] = $type_parts;

    // Ensure this is a known entity type.
    if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
      return $resource;
    }

    // Find all image fields for this bundle (works for nodes, paragraphs, media, users, blocks, etc.).
    $field_definitions = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle);
    $image_field_names = [];
    foreach ($field_definitions as $field_name => $definition) {
      if ($definition->getType() === 'image') {
        $image_field_names[] = $field_name;
      }
    }

    if (!$image_field_names) {
      return $resource;
    }

    // Load the actual entity by UUID (JSON:API uses UUID as ID).
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $entities = $storage->loadByProperties(['uuid' => $resource['id']]);
    $entity = $entities ? reset($entities) : NULL;

    if (!$entity) {
      return $resource;
    }

    // Get 'default' view display config for this bundle.
    // This is where the formatter + image style are configured.
    $display = $this->displayRepository->getViewDisplay($entity_type_id, $bundle, 'default');

    $styles = [];
    foreach ($image_field_names as $field_name) {
      $component = $display->getComponent($field_name);

      // Only act on formatters that actually use an image_style setting.
      if ($component && !empty($component['type'])) {
        // Standard image formatter.
        if ($component['type'] === 'image') {
          $style = $component['settings']['image_style'] ?? NULL;
        }
        // You can add more formatter types here later if needed,
        // e.g. responsive_image, etc.
        else {
          $style = NULL;
        }

        if ($style) {
          $styles[$field_name] = $style;
        }
      }
    }

    if ($styles) {
      if (!isset($resource['attributes'])) {
        $resource['attributes'] = [];
      }
      $resource['attributes']['image_display_styles'] = $styles;
    }

    return $resource;
  }

}
