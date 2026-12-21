<?php

declare(strict_types=1);

namespace Drupal\sfa_canvas_ai\Controller;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Generates copy for a single text field.
 */
final class GenerateController extends ControllerBase {

  private const MAX_INPUT_LENGTH = 2000;

  private const INLINE_TAGS = ['strong', 'em', 'u', 'a'];

  public function __construct(
    private readonly AiProviderPluginManager $aiProvider,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ai.provider'),
    );
  }

  /**
   * Returns a suggestion for the field described in the JSON request body.
   */
  public function generate(Request $request): JsonResponse {
    $data = Json::decode($request->getContent());
    $data = is_array($data) ? $data : [];

    $instruction = self::text($data, 'instruction');
    if ($instruction === '') {
      return $this->error($this->t('Describe what you want first.'), 400);
    }
    $inline = ($data['mode'] ?? NULL) === 'inline';
    $multiline = ($data['multiline'] ?? NULL) === TRUE;
    $max_length = is_int($data['max_length'] ?? NULL) && $data['max_length'] > 0 ? $data['max_length'] : NULL;

    $system = 'You write copy for one text field of a website. Reply with the field text only, '
      . ($multiline ? '' : 'on a single line, ')
      . 'with no labels, quotation marks, Markdown or commentary. '
      . ($inline ? 'You may use only these HTML tags: <strong>, <em>, <u> and <a href>.' : 'Reply in plain text without any HTML.');
    if ($max_length) {
      $system .= " Keep the reply under $max_length characters.";
    }
    $prompt = implode("\n", array_filter([
      self::line('Used in', self::text($data, 'context')),
      self::line('Field', self::text($data, 'label')),
      self::line('Current text', self::text($data, 'current')),
      self::line('Request', $instruction),
    ]));

    try {
      $model = $this->resolveModel();
      if ($model === NULL) {
        return $this->error($this->t('No AI chat model is configured.'), 503);
      }
      [$provider, $model_id] = $model;
      $input = new ChatInput([new ChatMessage('user', $prompt)]);
      $input->setSystemPrompt($system);
      $text = self::clean($provider->chat($input, $model_id, ['sfa_canvas_ai'])->getNormalized()->getText(), $inline, $multiline);
    }
    catch (\Exception $e) {
      $this->getLogger('sfa_canvas_ai')->error($e->getMessage());
      $text = '';
    }

    if ($text === '') {
      return $this->error($this->t('The AI service did not return a suggestion. Try again.'), 502);
    }
    return new JsonResponse(['text' => $text]);
  }

  /**
   * Reduces a model reply to text that is safe to place in the field.
   */
  public static function clean(string $text, bool $inline, bool $multiline = FALSE): string {
    // Small models often wrap the reply in a code fence or quotation marks.
    $text = preg_replace('/^\s*```[a-z]*\s*|\s*```\s*$/i', '', $text) ?? $text;
    if ($multiline) {
      // Keep the line breaks of any block markup that is about to be removed.
      $text = preg_replace('~<br\s*/?>|</(p|li|div|h[1-6])>~i', "\n", $text) ?? $text;
    }
    $text = $inline ? Xss::filter($text, self::INLINE_TAGS) : Html::decodeEntities(strip_tags($text));
    if ($multiline) {
      $text = preg_replace(['/\R/u', '/[^\S\n]+/u', '/ ?\n ?/', '/\n{3,}/'], ["\n", ' ', "\n", "\n\n"], $text) ?? $text;
    }
    else {
      $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    }
    $text = trim($text);
    return preg_replace('/^["“]([^"“”]+)["”]$/u', '$1', $text) ?? $text;
  }

  /**
   * Uses the model of the Canvas editor's "Generate with AI" action, if set.
   *
   * @return array{0: object, 1: string}|null
   *   The provider and model ID, or NULL when no chat model is configured.
   */
  private function resolveModel(): ?array {
    $preferred = $this->config('editor.editor.canvas_full_html')
      ->get('settings.plugins.ai_ckeditor_ai.plugins.ai_ckeditor_completion.provider');
    if ($preferred) {
      $provider = $this->aiProvider->loadProviderFromSimpleOption($preferred);
      return $provider ? [$provider, $this->aiProvider->getModelNameFromSimpleOption($preferred)] : NULL;
    }
    $default = $this->aiProvider->getDefaultProviderForOperationType('chat');
    if (empty($default['provider_id']) || empty($default['model_id'])) {
      return NULL;
    }
    return [$this->aiProvider->createInstance($default['provider_id']), $default['model_id']];
  }

  private static function text(array $data, string $key): string {
    $value = $data[$key] ?? '';
    return is_string($value) ? mb_substr(trim($value), 0, self::MAX_INPUT_LENGTH) : '';
  }

  private static function line(string $name, string $value): ?string {
    return $value === '' ? NULL : "$name: $value";
  }

  private function error(string|\Stringable $message, int $status): JsonResponse {
    return new JsonResponse(['message' => (string) $message], $status);
  }

}
