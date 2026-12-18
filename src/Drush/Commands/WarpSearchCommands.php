<?php

declare(strict_types=1);

namespace Drupal\search_api_warpsearch\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api_warpsearch\Plugin\search_api\backend\WarpSearchBackend;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Psr\Container\ContainerInterface;

/**
 * Drush commands for WarpSearch servers.
 */
final class WarpSearchCommands extends DrushCommands {

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * Prints the collection schema a WarpSearch server needs, as JSON.
   */
  #[CLI\Command(name: 'search-api-warpsearch:schema', aliases: ['sapi-ws-schema'])]
  #[CLI\Argument(name: 'server_id', description: 'The machine name of a WarpSearch server.')]
  #[CLI\Usage(name: 'drush search-api-warpsearch:schema default_server', description: 'Print the schema of all indexes on the server.')]
  public function schema(string $server_id): void {
    $backend = $this->backend($server_id);
    $schema = ['fields' => []];
    foreach ($backend->getServer()->getIndexes() as $index) {
      $schema['fields'] += $backend->buildSchema($index)['fields'];
    }
    ksort($schema['fields']);
    $this->output()->writeln(json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  }

  /**
   * Adds the fields of a WarpSearch server's indexes to its collection.
   *
   * The editor key is read from the WARPSEARCH_EDITOR_KEY environment
   * variable, so it does not end up in the shell history; without it, the
   * server's own key is tried.
   */
  #[CLI\Command(name: 'search-api-warpsearch:apply-schema', aliases: ['sapi-ws-apply'])]
  #[CLI\Argument(name: 'server_id', description: 'The machine name of a WarpSearch server.')]
  #[CLI\Usage(name: 'WARPSEARCH_EDITOR_KEY=ws_live_... drush search-api-warpsearch:apply-schema default_server', description: 'Apply the schema with an editor key.')]
  public function applySchema(string $server_id): void {
    $backend = $this->backend($server_id);
    $key = getenv('WARPSEARCH_EDITOR_KEY');
    $count = $backend->applySchema(is_string($key) && trim($key) !== '' ? trim($key) : NULL);
    $message = $count
      ? dt('Added @count fields to collection @c.', [
        '@count' => $count,
        '@c' => $backend->getClient()->getCollection(),
      ])
      : dt('The collection schema is up to date.');
    $this->logger()->success($message);
  }

  /**
   * Shows the connection and schema status of a WarpSearch server.
   */
  #[CLI\Command(name: 'search-api-warpsearch:status', aliases: ['sapi-ws-status'])]
  #[CLI\Argument(name: 'server_id', description: 'The machine name of a WarpSearch server.')]
  public function status(string $server_id): void {
    $backend = $this->backend($server_id);
    $status = $backend->connectionStatus();
    $this->output()->writeln($status['message']);
    if (!$status['ok']) {
      return;
    }
    foreach ($backend->getServer()->getIndexes() as $index) {
      $this->output()->writeln(sprintf('%s: %s', $index->id(), $backend->schemaStatus($index)['message']));
    }
  }

  /**
   * Loads the backend of a WarpSearch server.
   */
  protected function backend(string $serverId): WarpSearchBackend {
    $server = $this->entityTypeManager->getStorage('search_api_server')->load($serverId);
    $backend = $server?->getBackend();
    if (!$backend instanceof WarpSearchBackend) {
      throw new \InvalidArgumentException(dt('@id is not a WarpSearch server.', ['@id' => $serverId]));
    }
    return $backend;
  }

}
