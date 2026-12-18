<?php

/**
 * @file
 * Migrates saved Canvas pages and autosaves to the current fields and slots.
 *
 * Run with Drush php:script after rebuilding caches.
 */

declare(strict_types=1);

use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\Component\Utility\Html;

$entity_types = \Drupal::entityTypeManager();
$versions = $fields = [];
foreach (['event-hero', 'audience-grid', 'audience-card', 'container', 'title', 'prose', 'action-link'] as $name) {
  $id = "sdc.sfa_theme.$name";
  $component = $entity_types->getStorage('component')->load($id);
  if (!$component?->status()) {
    throw new RuntimeException("Canvas component $id is unavailable. Rebuild caches before running this migration.");
  }
  $versions[$id] = $component->getActiveVersion();
  if ($name === 'event-hero' && array_diff(['desktop_actions', 'mobile_actions'], array_keys($component->getSlotDefinitions()))) {
    throw new RuntimeException('Rebuild caches to discover both Event hero button slots before migrating.');
  }
  $fields[$id] = $component->getSettings()['prop_field_definitions'];
}
if (isset($fields['sdc.sfa_theme.event-hero']['outline_label'])
  || isset($fields['sdc.sfa_theme.audience-grid']['gap'])
  || isset($fields['sdc.sfa_theme.audience-card']['formatted_heading'])) {
  throw new RuntimeException('Rebuild caches to discover the simplified Canvas fields before migrating.');
}

$read_inputs = static fn (array $item): array => is_array($item['inputs'] ?? []) ? ($item['inputs'] ?? []) : json_decode($item['inputs'] ?: '{}', TRUE, flags: JSON_THROW_ON_ERROR);
$to_html = static fn (string $text): array => [
  'value' => '<p>' . nl2br(Html::escape($text), FALSE) . '</p>',
  'format' => 'canvas_full_html',
];
$to_plain = static function (mixed $field, string $uuid): ?string {
  if ($field === NULL || $field === '') {
    return NULL;
  }
  $html = is_array($field) ? ($field['value'] ?? NULL) : NULL;
  if (!is_string($html) || !preg_match('~\A(?:[^<]|</?(?:p|strong|b|em|i|u|s)\s*>|<br\s*/?>)*\z~i', $html)) {
    throw new RuntimeException("Review formatted copy on Audience card $uuid before migrating to plain text.");
  }
  $html = preg_replace(['~</p>\s*<p>~i', '~<br\s*/?>~i'], ["\n\n", "\n"], $html);
  return trim(Html::decodeEntities(strip_tags($html)));
};

$section_component_ids = $button_ids = [];
$migrate = static function (array $items) use ($versions, $fields, $read_inputs, $to_html, $to_plain, &$section_component_ids, &$button_ids): array {
  $updated = [];
  foreach ($items as $item) {
    $id = $item['component_id'];
    $uuid = $item['uuid'];
    if (!isset($versions[$id]) || in_array($id, ['sdc.sfa_theme.title', 'sdc.sfa_theme.prose', 'sdc.sfa_theme.action-link'], TRUE) || $item['component_version'] === $versions[$id]) {
      $updated[] = $item;
      continue;
    }
    $input = $before = $read_inputs($item);
    $buttons = [];

    if ($id === 'sdc.sfa_theme.event-hero') {
      if (!empty($input['heading']) && empty($input['formatted_heading']['value'])) {
        $input['formatted_heading'] = $to_html($input['heading']);
      }
      if (!empty($input['heading_second_line'])) {
        $suffix = '<br>' . Html::escape($input['heading_second_line']);
        $heading = $input['formatted_heading']['value'] ?? '';
        $heading = preg_replace_callback('~</p>\s*$~', static fn (array $match): string => $suffix . $match[0], $heading, 1, $replaced);
        $input['formatted_heading'] = [
          'value' => $replaced ? $heading : $heading . $suffix,
          'format' => $input['formatted_heading']['format'] ?? 'canvas_full_html',
        ];
      }
      if (!empty($input['summary']) && empty($input['formatted_summary']['value'])) {
        $input['formatted_summary'] = $to_html($input['summary']);
      }

      // Keep existing children intact. Convert fixed fields (including the
      // original primary/secondary names) into editable Button link children.
      foreach (['outline' => 'secondary', 'filled' => 'primary'] as $style => $legacy) {
        $label = $input[$style . '_label'] ?? $input[$legacy . '_label'] ?? '';
        $url = $input[$style . '_url'] ?? $input[$legacy . '_url'] ?? [];
        if (is_string($url)) {
          $url = ['uri' => $url, 'options' => []];
        }
        if ($label === '' && empty($url['uri'])) {
          continue;
        }
        if (!is_string($label) || trim($label) === '' || empty($url['uri'])) {
          throw new RuntimeException("Complete the $style link on Event hero $uuid before migrating.");
        }
        $values = ['label' => $label, 'url' => $url, 'variant' => $style];
        $buttons[] = [
          'uuid' => $button_ids[$uuid][$style] ??= \Drupal::service('uuid')->generate(),
          'parent_uuid' => $uuid,
          'slot' => 'desktop_actions',
          'component_id' => 'sdc.sfa_theme.action-link',
          'component_version' => $versions['sdc.sfa_theme.action-link'],
          'inputs' => is_array($item['inputs']) ? $values : json_encode($values, JSON_THROW_ON_ERROR),
        ];
      }
    }
    elseif ($id === 'sdc.sfa_theme.audience-grid') {
      // Preserve the group's authored introduction as standalone content.
      foreach ([
        'sdc.sfa_theme.title' => ['text' => $input['heading'] ?? NULL, 'formatted' => $input['formatted_heading'] ?? NULL],
        'sdc.sfa_theme.prose' => ['text' => $input['summary'] ?? NULL, 'formatted' => $input['formatted_summary'] ?? NULL],
      ] as $component => $copy) {
        $copy = array_filter($copy, static fn (mixed $value): bool => $value !== NULL && $value !== '');
        if ($copy) {
          $child = $item;
          $child['uuid'] = $section_component_ids[$uuid][$component] ??= \Drupal::service('uuid')->generate();
          $child['component_id'] = $component;
          $child['component_version'] = $versions[$component];
          $child['inputs'] = json_encode($copy, JSON_THROW_ON_ERROR);
          $updated[] = $child;
        }
      }
    }
    elseif ($id === 'sdc.sfa_theme.audience-card') {
      $heading = $to_plain($input['formatted_heading'] ?? NULL, $uuid);
      if ($heading !== NULL && $heading !== '') {
        if (preg_match('/[\r\n]/', $heading)) {
          throw new RuntimeException("Review the multiple heading lines on Audience card $uuid before migrating.");
        }
        $input['heading'] = $heading;
      }
      $summary = $to_plain($input['formatted_summary'] ?? NULL, $uuid);
      if ($summary !== NULL && $summary !== '') {
        $input['summary'] = $summary;
      }
    }
    elseif (!isset($input['width'])) {
      $input['width'] = 'full-boxed';
    }

    $input = array_intersect_key($input, $fields[$id]);
    if ($before !== $input) {
      $item['inputs'] = is_array($item['inputs'] ?? NULL) ? $input : json_encode((object) $input, JSON_THROW_ON_ERROR);
    }
    $item['component_version'] = $versions[$id];
    $updated[] = $item;
    array_push($updated, ...$buttons);
  }
  return $updated;
};

$pages = $entity_types->getStorage('canvas_page');
$autosaves = \Drupal::service(AutoSaveManager::class);
$draft_store = \Drupal::keyValue(AutoSaveManager::AUTO_SAVE_STORE);
$drafts = [];
foreach ($draft_store->getAll() as $key => $draft) {
  if (($draft['entity_type'] ?? '') !== 'canvas_page' || empty($draft['data']['components'])) {
    continue;
  }
  $page = $pages->load($draft['entity_id']);
  if ($page?->hasTranslation($draft['langcode'])) {
    $drafts[$key] = ['record' => $draft, 'had_conflict' => $autosaves->getUnresolvedConflictForEntity($page->getTranslation($draft['langcode'])) !== NULL];
  }
}

$database = \Drupal::database();
$transaction = $database->startTransaction();
$updated_trees = 0;
$updated_drafts = 0;
try {
  foreach (['canvas_page__components', 'canvas_page_revision__components'] as $table) {
    $trees = [];
    $rows = $database->select($table, 'c')->fields('c')->orderBy('delta')->execute();
    foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      $trees[$row['entity_id']][$row['revision_id']][$row['langcode']][$row['deleted']][] = $row;
    }
    foreach ($trees as $entity_id => $revisions) {
      foreach ($revisions as $revision_id => $languages) {
        foreach ($languages as $langcode => $states) {
          foreach ($states as $deleted => $rows) {
            $items = array_map(static function (array $row): array {
              $item = [];
              foreach ($row as $key => $value) {
                if (str_starts_with($key, 'components_')) {
                  $item[substr($key, strlen('components_'))] = $value;
                }
              }
              return $item;
            }, $rows);
            $updated = $migrate($items);
            if ($updated === $items) {
              continue;
            }
            $identity = [
              'entity_id' => $entity_id,
              'revision_id' => $revision_id,
              'langcode' => $langcode,
              'deleted' => $deleted,
              'bundle' => $rows[0]['bundle'],
            ];
            $delete = $database->delete($table);
            foreach ($identity as $key => $value) {
              $delete->condition($key, $value);
            }
            $delete->execute();
            $insert = $database->insert($table)->fields(array_keys($rows[0]));
            foreach ($updated as $delta => $item) {
              $row = $identity + ['delta' => $delta];
              foreach ($item as $key => $value) {
                $row['components_' . $key] = $value;
              }
              $insert->values(array_map(static fn (string $key): mixed => $row[$key] ?? NULL, array_keys($rows[0])));
            }
            $insert->execute();
            $updated_trees++;
          }
        }
      }
    }
  }

  $pages->resetCache();
  foreach ($drafts as $key => ['record' => $draft, 'had_conflict' => $had_conflict]) {
    $items = $migrate($draft['data']['components']);
    if ($items !== $draft['data']['components']) {
      if ($draft_store->get($key) !== $draft) {
        throw new RuntimeException("Canvas draft $key changed during migration. Retry after editing is complete.");
      }
      $draft['data']['components'] = $items;
      $draft_store->set($key, $draft);
      $updated_drafts++;
    }
    if (!$had_conflict) {
      $page = $pages->load($draft['entity_id'])->getTranslation($draft['langcode']);
      $autosaves->resolveConflict($page, AutoSaveManager::getConflictId($page));
    }
  }
}
catch (Throwable $error) {
  $transaction->rollBack();
  throw $error;
}
\Drupal::service('cache_tags.invalidator')->invalidateTags([AutoSaveManager::CACHE_TAG, 'canvas_page_list']);
printf("Updated %d saved component trees and %d Canvas autosaves.\n", $updated_trees, $updated_drafts);
