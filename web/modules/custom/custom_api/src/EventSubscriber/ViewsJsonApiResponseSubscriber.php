<?php

namespace Drupal\custom_api\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Drupal\views\Views;

/**
 * Event subscriber to alter JSON:API Views responses.
 */
class ViewsJsonApiResponseSubscriber implements EventSubscriberInterface
{

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents()
  {
    $events[KernelEvents::RESPONSE][] = ['onResponse', -100];
    return $events;
  }

  /**
   * Alter the response for JSON:API views requests.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event)
  {
    $request = $event->getRequest();
    $response = $event->getResponse();

    // Only process JSON:API views routes.
    if (strpos($request->getPathInfo(), '/jsonapi/views/') !== 0) {
      return;
    }

    if ($response->getStatusCode() !== 200) {
      return;
    }

    $content_type = $response->headers->get('Content-Type');
    if (!$content_type || strpos($content_type, 'application/vnd.api+json') === FALSE) {
      return;
    }

    // Decode the existing response.
    $content = json_decode($response->getContent(), TRUE);

    if (!$content || !is_array($content)) {
      return;
    }

    // Path format: /jsonapi/views/{view_id}/{display_id}.
    $path_parts = explode('/', trim($request->getPathInfo(), '/'));

    if (count($path_parts) < 4 || $path_parts[0] !== 'jsonapi' || $path_parts[1] !== 'views') {
      return;
    }

    $view_id = $path_parts[2];
    $display_id = $path_parts[3];

    $view = Views::getView($view_id);
    if (!$view || !$view->access($display_id)) {
      return;
    }

    $view->setDisplay($display_id);
    $view->initDisplay();

    if (!isset($content['meta'])) {
      $content['meta'] = [];
    }

    $content['meta']['exposed_filters'] = $this->getExposedFilters($view);
    $content['meta']['exposed_sorts'] = $this->getExposedSorts($view);
    $response->setContent(json_encode($content));

    $response->headers->set('Content-Type', 'application/vnd.api+json');
  }

  /**
   * Get exposed filter options from the view.
   *
   * @param mixed $view
   *   The view object.
   *
   * @return array The exposed filters data.
   */
  private function getExposedFilters($view)
  {
    $filters = [];
    $filter_handlers = $view->display_handler->getHandlers('filter');

    foreach ($filter_handlers as $filter_id => $filter) {
      if (!empty($filter->options['exposed'])) {
        $filter_data = [
          'id' => $filter_id,
          'label' => $filter->options['expose']['label'] ?? $filter_id,
          'identifier' => $filter->options['expose']['identifier'] ?? $filter_id,
          'type' => $filter->getPluginId(),
          'required' => !empty($filter->options['expose']['required']),
          'options' => [],
          'all-filter-options' => $filter->options,
        ];

        // Handle taxonomy term reference filters.
        if ($filter->getPluginId() == 'taxonomy_index_tid') {
          $vid = $filter->options['vid'] ?? NULL;

          if ($vid) {
            $terms = \Drupal::entityTypeManager()
              ->getStorage('taxonomy_term')
              ->loadTree($vid, 0, NULL, TRUE);

            foreach ($terms as $term) {
              $filter_data['options'][] = [
                'value' => (string) $term->id(),
                'label' => $term->getName(),
              ];
            }
          }
        }

        // Handle entity reference filters.
        elseif (strpos($filter->getPluginId(), 'entity_reference') !== FALSE) {
          $target_type = $filter->options['target_type'] ?? NULL;

          if ($target_type) {
            $entities = \Drupal::entityTypeManager()
              ->getStorage($target_type)
              ->loadMultiple();

            foreach ($entities as $entity) {
              $filter_data['options'][] = [
                'value' => (string) $entity->id(),
                'label' => $entity->label(),
              ];
            }
          }
        }

        // Handle boolean filters.
        elseif ($filter->getPluginId() == 'boolean') {
          $filter_data['options'] = [
            ['value' => '1', 'label' => 'Yes'],
            ['value' => '0', 'label' => 'No'],
          ];
        }

        // Handle string/numeric filters (they don't have predefined options)
        // These filters accept user input rather than selecting from options.
        elseif (in_array($filter->getPluginId(), ['string', 'numeric', 'search_api_string', 'search_api_numeric'])) {
          $filter_data['field_type'] = 'text_input';
        }

        // Handle list field filters.
        elseif ($filter->getPluginId() == 'list_field') {
          $field_name = $filter->options['field'] ?? NULL;

          if ($field_name) {
            $field_storage_definitions = \Drupal::service('entity_field.manager')
              ->getFieldStorageDefinitions($view->getBaseEntityType()->id());

            if (isset($field_storage_definitions[$field_name])) {
              $allowed_values = $field_storage_definitions[$field_name]
                ->getSetting('allowed_values');

              foreach ($allowed_values as $key => $value) {
                $filter_data['options'][] = [
                  'value' => (string) $key,
                  'label' => $value,
                ];
              }
            }
          }
        }

        $filters[$filter_id] = $filter_data;
      }
    }

    return $filters;
  }

  /**
   * Get exposed sort options from the view.
   */
  private function getExposedSorts($view)
  {
    $sorts = [];
    $sort_handlers = $view->display_handler->getHandlers('sort');

    foreach ($sort_handlers as $sort_id => $sort) {
      if (!empty($sort->options['exposed'])) {
        $sorts[$sort_id] = [
          'id' => $sort_id,
          'label' => $sort->options['expose']['label'] ?? $sort_id,
          'field' => $sort->options['field'] ?? $sort_id,
          'default_order' => $sort->options['order'] ?? 'ASC',
          'all-sort-options' => $sort->options,
        ];
      }
    }

    return $sorts;
  }

}
