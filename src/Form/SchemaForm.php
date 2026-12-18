<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api\ServerInterface;
use Drupal\search_api_warpsearch\Plugin\search_api\backend\WarpSearchBackend;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the collection schema a server needs and applies it.
 *
 * Applying needs an editor key; the key typed here is used for one call and
 * is never stored.
 */
class SchemaForm extends FormBase {

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'search_api_warpsearch_schema';
  }

  /**
   * Allows the tab only on WarpSearch servers.
   */
  public static function access(ServerInterface $search_api_server): AccessResultInterface {
    return AccessResult::allowedIf($search_api_server->getBackendId() === 'warpsearch')->addCacheableDependency($search_api_server);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?ServerInterface $search_api_server = NULL) {
    $backend = $search_api_server?->getBackend();
    if (!$backend instanceof WarpSearchBackend) {
      return $form;
    }
    $form_state->set('server_id', $search_api_server->id());

    $form['intro'] = [
      '#type' => 'item',
      '#markup' => $this->t('Every index field is a declared field of the collection. Adding fields to the schema needs a key with the <em>editor</em> role; indexing and searching need only the <em>writer</em> key of the server. Types, multi-valued settings and analyzers of existing fields cannot change: for such a change, use a new collection and reindex.'),
    ];

    $status = $backend->connectionStatus();
    $form['connection'] = [
      '#type' => 'item',
      '#title' => $this->t('Connection'),
      '#plain_text' => $status['message'],
    ];

    $schema = ['fields' => []];
    $rows = [];
    foreach ($search_api_server->getIndexes() as $index) {
      $indexSchema = $backend->buildSchema($index);
      $schema['fields'] += $indexSchema['fields'];
      $state = $status['ok'] ? $backend->schemaStatus($index) : NULL;
      $rows[] = [
        $index->label(),
        count($indexSchema['fields']),
        $state ? $state['message'] : $this->t('Unknown (no connection)'),
      ];
    }
    ksort($schema['fields']);

    $form['indexes'] = [
      '#type' => 'table',
      '#header' => [$this->t('Index'), $this->t('Fields'), $this->t('Schema')],
      '#rows' => $rows,
      '#empty' => $this->t('No index uses this server yet.'),
    ];

    $form['schema'] = [
      '#type' => 'details',
      '#title' => $this->t('Schema document'),
      '#description' => $this->t('You can also paste this into the collection schema in the WarpSearch console, or send it with PUT /v1/collections/@c/schema.', ['@c' => $backend->getConfiguration()['collection']]),
      'json' => [
        '#type' => 'textarea',
        '#value' => json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        '#rows' => 16,
        '#attributes' => ['readonly' => 'readonly'],
      ],
    ];

    $form['editor_key'] = [
      '#type' => 'password',
      '#title' => $this->t('Editor key'),
      '#description' => $this->t("An API key with the editor role, used once to add the missing fields. It is not stored. Leave empty to try the server's own key."),
      '#maxlength' => 512,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['apply'] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply schema'),
      '#disabled' => !$status['ok'] || !$rows,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $server = $this->entityTypeManager->getStorage('search_api_server')->load($form_state->get('server_id'));
    $backend = $server?->getBackend();
    if (!$backend instanceof WarpSearchBackend) {
      return;
    }
    $key = trim((string) $form_state->getValue('editor_key'));
    try {
      $count = $backend->applySchema($key !== '' ? $key : NULL);
      $this->messenger()->addStatus($count
        ? $this->formatPlural($count, 'Added 1 field to the collection schema.', 'Added @count fields to the collection schema.')
        : $this->t('The collection schema was already up to date.'));
    }
    catch (SearchApiException $e) {
      $this->messenger()->addError($this->t('The schema was not applied: @message', ['@message' => $e->getMessage()]));
    }
  }

}
