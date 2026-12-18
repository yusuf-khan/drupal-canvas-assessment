<?php

declare(strict_types=1);

namespace Drupal\sfa_canvas_ai\Hook;

use Drupal\canvas\Form\ComponentInstanceForm;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Adds the AI Assistant button to text inputs in the Canvas component form.
 */
final class FieldAssistantHooks {

  use StringTranslationTrait;

  /**
   * Field widgets that Canvas renders as a single-line input, and what the
   * generated text may contain.
   */
  private const MODES = [
    'string_textfield' => 'plain',
    'text_textfield' => 'inline',
  ];

  public function __construct(
    private readonly AccountInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_field_widget_single_element_form_alter().
   */
  #[Hook('field_widget_single_element_form_alter')]
  public function fieldWidgetSingleElementFormAlter(array &$element, FormStateInterface $form_state, array $context): void {
    $mode = self::MODES[$context['widget']->getPluginId()] ?? NULL;
    if (
      $mode === NULL
      || !$form_state->getFormObject() instanceof ComponentInstanceForm
      || !$this->currentUser->hasPermission('use ai ckeditor')
    ) {
      return;
    }

    $definition = $context['items']->getFieldDefinition();
    $key = $definition->getName() . ':' . $context['delta'];
    $label = (string) $definition->getLabel();

    // Canvas records which component a prop belongs to on the widget's field.
    // @see \Drupal\canvas\PropSource\StaticPropSource::getWidget()
    $component_id = $definition->getDisplayOptions('form')['third_party_settings']['canvas']['component_id'] ?? NULL;
    $component = $component_id ? $this->entityTypeManager->getStorage('component')->load($component_id) : NULL;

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
        'data-sfa-canvas-ai-component' => (string) $component?->label(),
      ],
      '#attached' => ['library' => ['sfa_canvas_ai/field-assistant']],
    ];
  }

}
