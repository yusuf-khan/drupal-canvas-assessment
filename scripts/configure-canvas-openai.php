<?php

/**
 * @file
 * Configure the two Canvas AI CKEditor actions via scripts/setup-openai.sh.
 */

declare(strict_types=1);

use Drupal\editor\Entity\Editor;
use Drupal\key\Entity\Key;

$model = 'gpt-6.3-astra';
$key_id = 'canvas_openai';
$directory = dirname(DRUPAL_ROOT) . '/.canvas-secrets';
$path = $directory . '/openai.key';
$editor = Editor::load('canvas_full_html');
$settings = $editor?->getSettings();
$actions = ['ai_ckeditor_completion', 'ai_ckeditor_modify_prompt'];
$provider = \Drupal::configFactory()->getEditable('ai_provider_openai.settings');
if (!\Drupal::service('ai.provider')->hasDefinition('openai')
  || \Drupal::config('ai_provider_openai.settings')->get('host')
  || ($provider->get('api_key') && $provider->get('api_key') !== $key_id)) {
  throw new RuntimeException('Check the OpenAI provider. This setup requires the official endpoint and will not replace an unrelated key.');
}
foreach ($actions as $action) {
  if (empty($settings['plugins']['ai_ckeditor_ai']['plugins'][$action]['enabled'])) {
    throw new RuntimeException('Enable Generate and Modify in the Canvas Full HTML format first.');
  }
  $settings['plugins']['ai_ckeditor_ai']['plugins'][$action]['provider'] = 'openai__' . $model;
}

$key = Key::load($key_id);
if ($key && ($key->get('key_provider') !== 'file' || ($key->get('key_provider_settings')['file_location'] ?? '') !== $path)) {
  throw new RuntimeException('The canvas_openai Key entry already has another provider or path.');
}
$key ??= Key::create([
  'id' => $key_id,
  'label' => 'Canvas OpenAI',
  'key_type' => 'authentication',
  'key_provider' => 'file',
  'key_provider_settings' => [
    'file_location' => $path,
    'base64_encoded' => FALSE,
    'strip_line_breaks' => TRUE,
  ],
  'key_input' => 'none',
]);

$secret = rtrim((string) fgets(STDIN), "\r\n");
if (!preg_match('/\Ask-[A-Za-z0-9_-]{20,}\z/', $secret)) {
  throw new RuntimeException('Expected a fresh OpenAI API key. No settings changed.');
}

// Only check model access. Do not submit a prompt or disclose the response body.
try {
  $response = \Drupal::httpClient()->request('GET', 'https://api.openai.com/v1/models/' . $model, [
    'headers' => ['Authorization' => 'Bearer ' . $secret],
    'allow_redirects' => FALSE,
    'http_errors' => FALSE,
    'timeout' => 20,
  ]);
}
catch (\GuzzleHttp\Exception\GuzzleException) {
  throw new RuntimeException('Could not reach OpenAI. No settings changed.');
}
$status = $response->getStatusCode();
if ($status !== 200 || (json_decode((string) $response->getBody(), TRUE)['id'] ?? '') !== $model) {
  throw new RuntimeException("OpenAI did not confirm access to $model (HTTP $status). Check the project key, model access and Models read permission. No settings changed.");
}

// Store only the file reference in Drupal. Write atomically for key rotation.
if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700))) {
  throw new RuntimeException('Cannot create the private key directory.');
}
$temporary = tempnam($directory, 'key-');
if (!$temporary || dirname($temporary) !== $directory) {
  throw new RuntimeException('Cannot create a private file in the project.');
}
try {
  if (!chmod($temporary, 0600) || file_put_contents($temporary, $secret) !== strlen($secret) || !rename($temporary, $path)) {
    throw new RuntimeException('Could not store the new key.');
  }
}
finally {
  if (is_file($temporary)) {
    unlink($temporary);
  }
}
if (!hash_equals($secret, (string) $key->getKeyValue(TRUE))) {
  throw new RuntimeException('Drupal cannot read the key file. Canvas settings are unchanged.');
}
unset($secret);
$key->save();
$provider->set('api_key', $key_id)->save();
$editor->setSettings($settings)->save();
echo "Canvas Generate and Modify now use $model. Reload the editor.\n";
