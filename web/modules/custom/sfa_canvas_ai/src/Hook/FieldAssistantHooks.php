<?php

declare(strict_types=1);

namespace Drupal\sfa_canvas_ai\Hook;

use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Adds the AI Assistant button to text fields without a rich-text editor.
 *
 * Applies to every form built from field widgets: entity forms such as the
 * node form, and the Canvas component form.
 */
final class FieldAssistantHooks {

  use StringTranslationTrait;

  /**
   * Field widgets that render a bare input or textarea, and what the generated
   * text may contain. Widgets with CKEditor use its AI Assistant instead.
   */
  private const MODES = [
    'string_textfield' => 'plain',
    'string_textarea' => 'plain',
    'text_textfield' => 'inline',
  ];

  public function __construct(
    private readonly AccountInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityTypeBundleInfoInterface $bundleInfo,
  ) {}

  /**
   * Implements hook_field_widget_single_element_form_alter().
   */
  #[Hook('field_widget_single_element_form_alter')]
  public function fieldWidgetSingleElementFormAlter(array &$element, FormStateInterface $form_state, array $context): void {
    $mode = self::MODES[$context['widget']->getPluginId()] ?? NULL;
    if ($mode === NULL || !$this->currentUser->hasPermission('use ai ckeditor')) {
      return;
    }

    $definition = $context['items']->getFieldDefinition();
    // Field parents keep the key unique when a form nests other entity forms.
    $key = implode(':', [...($element['#field_parents'] ?? []), $definition->getName(), $context['delta']]);
    $label = (string) $definition->getLabel();

    // A text_format element copies its attributes to the input it creates.
    if ($mode === 'plain') {
      $element['value']['#attributes']['data-sfa-canvas-ai-field'] = $key;
    }
    else {
      $element['#attributes']['data-sfa-canvas-ai-field'] = $key;
    }

    $element['sfa_canvas_ai'] = [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => $this->t('AI'),
      '#attributes' => [
        'type' => 'button',
        'class' => ['sfa-canvas-ai__trigger'],
        'title' => $this->t('AI Assistant'),
        'aria-label' => $this->t('AI Assistant for @label', ['@label' => $label]),
        'data-sfa-canvas-ai-for' => $key,
        'data-sfa-canvas-ai-mode' => $mode,
        'data-sfa-canvas-ai-label' => $label,
        'data-sfa-canvas-ai-context' => $this->describeContext($definition, $context['items']),
      ],
      '#attached' => ['library' => ['sfa_canvas_ai/field-assistant']],
    ];
  }

  /**
   * Describes where the field is used, as context for the AI model.
   */
  private function describeContext(FieldDefinitionInterface $definition, FieldItemListInterface $items): string {
    // Canvas records which component a prop belongs to on the widget's field.
    // Its props are not attached to an entity, so check this first.
    // @see \Drupal\canvas\PropSource\StaticPropSource::getWidget()
    $component_id = $definition->getDisplayOptions('form')['third_party_settings']['canvas']['component_id'] ?? NULL;
    if ($component_id) {
      $component = $this->entityTypeManager->getStorage('component')->load($component_id);
      return $component ? $component->label() . ' component' : '';
    }

    $entity = $items->getEntity();
    $type = (string) $entity->getEntityType()->getLabel();
    $bundle = $this->bundleInfo->getBundleInfo($entity->getEntityTypeId())[$entity->bundle()]['label'] ?? NULL;
    return $bundle !== NULL && $entity->getEntityType()->hasKey('bundle') ? "$bundle ($type)" : $type;
  }

}
