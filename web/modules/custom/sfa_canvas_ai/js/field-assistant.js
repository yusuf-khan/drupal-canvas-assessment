/**
 * @file
 * AI Assistant for single-line text fields in the Canvas component form.
 *
 * Canvas renders the trigger buttons, so this only handles their clicks and
 * shows one shared dialog outside the React tree.
 */

((Drupal) => {
  const TRIGGER = '.sfa-canvas-ai__trigger';

  let ui;
  let active;
  let request;
  let csrfToken;

  function make(tag, className, text) {
    const element = document.createElement(tag);
    element.className = className;
    if (text) {
      element.textContent = text;
    }
    return element;
  }

  function makeTextarea(id, labelText) {
    const label = make('label', 'sfa-canvas-ai__label', labelText);
    label.htmlFor = id;
    const textarea = make('textarea', 'sfa-canvas-ai__textarea');
    textarea.id = id;
    textarea.rows = 3;
    return { label, textarea };
  }

  function makeButton(className, text) {
    const button = make('button', `sfa-canvas-ai__button ${className}`, text);
    button.type = 'button';
    return button;
  }

  function buildUi() {
    const dialog = make('dialog', 'sfa-canvas-ai');
    const title = make('h2', 'sfa-canvas-ai__title');
    title.id = 'sfa-canvas-ai-title';
    dialog.setAttribute('aria-labelledby', title.id);

    const instruction = makeTextarea(
      'sfa-canvas-ai-instruction',
      Drupal.t('What should this field say?'),
    );
    const help = make(
      'p',
      'sfa-canvas-ai__help',
      Drupal.t(
        'The current text is sent with your request, so you can also ask to shorten or rephrase it.',
      ),
    );
    const generate = makeButton(
      'sfa-canvas-ai__button--primary',
      Drupal.t('Generate'),
    );
    const status = make('p', 'sfa-canvas-ai__status');
    status.setAttribute('role', 'status');

    const result = make('div', 'sfa-canvas-ai__result');
    result.hidden = true;
    const suggestion = makeTextarea(
      'sfa-canvas-ai-suggestion',
      Drupal.t('Suggestion'),
    );
    result.append(suggestion.label, suggestion.textarea);

    const actions = make('div', 'sfa-canvas-ai__actions');
    const apply = makeButton(
      'sfa-canvas-ai__button--primary',
      Drupal.t('Use this text'),
    );
    const cancel = makeButton('', Drupal.t('Cancel'));
    actions.append(apply, cancel);

    dialog.append(
      title,
      instruction.label,
      instruction.textarea,
      help,
      generate,
      status,
      result,
      actions,
    );
    document.body.append(dialog);

    ui = {
      dialog,
      title,
      instruction: instruction.textarea,
      generate,
      status,
      result,
      suggestion: suggestion.textarea,
      apply,
    };
    generate.addEventListener('click', onGenerate);
    apply.addEventListener('click', onApply);
    cancel.addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => request?.abort());
  }

  // The form may be re-rendered while the dialog is open, so look the field up
  // each time instead of holding on to the element.
  function findField() {
    return document.querySelector(
      `[data-sfa-canvas-ai-field="${CSS.escape(active.sfaCanvasAiFor)}"]`,
    );
  }

  function setStatus(message, isError = false) {
    ui.status.textContent = message;
    ui.status.classList.toggle('sfa-canvas-ai__status--error', isError);
  }

  async function getCsrfToken() {
    if (!csrfToken) {
      const response = await fetch(Drupal.url('session/token'), {
        credentials: 'same-origin',
      });
      if (!response.ok) {
        throw new Error(Drupal.t('Your session has expired. Reload the page.'));
      }
      csrfToken = await response.text();
    }
    return csrfToken;
  }

  function open(trigger) {
    active = trigger.dataset;
    const field = findField();
    if (!field || field.disabled) {
      return;
    }
    if (!ui) {
      buildUi();
    }
    ui.title.textContent = `${Drupal.t('AI Assistant')}: ${active.sfaCanvasAiLabel}`;
    ui.instruction.value = '';
    ui.suggestion.value = '';
    ui.result.hidden = true;
    ui.apply.disabled = true;
    ui.generate.disabled = false;
    setStatus('');
    ui.dialog.showModal();
    ui.instruction.focus();
  }

  async function onGenerate() {
    const instruction = ui.instruction.value.trim();
    const field = findField();
    if (!instruction || !field) {
      setStatus(Drupal.t('Describe what you want first.'), true);
      ui.instruction.focus();
      return;
    }
    request = new AbortController();
    ui.generate.disabled = true;
    setStatus(Drupal.t('Generating…'));
    try {
      const response = await fetch(Drupal.url('sfa-canvas-ai/generate'), {
        method: 'POST',
        credentials: 'same-origin',
        signal: request.signal,
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': await getCsrfToken(),
        },
        body: JSON.stringify({
          instruction,
          current: field.value,
          mode: active.sfaCanvasAiMode,
          label: active.sfaCanvasAiLabel,
          component: active.sfaCanvasAiComponent,
          max_length: field.maxLength > 0 ? field.maxLength : null,
        }),
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.text) {
        throw new Error(
          data.message ||
            Drupal.t('The AI service did not return a suggestion. Try again.'),
        );
      }
      ui.suggestion.value = data.text;
      ui.result.hidden = false;
      ui.apply.disabled = false;
      setStatus(Drupal.t('Review the suggestion before using it.'));
      ui.suggestion.focus();
    } catch (error) {
      if (error.name !== 'AbortError') {
        setStatus(error.message, true);
      }
    } finally {
      ui.generate.disabled = false;
    }
  }

  function onApply() {
    const field = findField();
    const text = ui.suggestion.value.trim();
    if (!field || !text) {
      return;
    }
    if (field.maxLength > 0 && text.length > field.maxLength) {
      setStatus(
        Drupal.t(
          'Shorten the text to @max characters or fewer. It is @count now.',
          { '@max': field.maxLength, '@count': text.length },
        ),
        true,
      );
      return;
    }
    // Canvas intercepts this setter and treats the change as typed input, so
    // the preview, auto-save and undo history all follow.
    // @see canvas/ui/src/components/form/components/formChangeUtils.ts
    field.value = text;
    ui.dialog.close();
    field.focus();
  }

  document.addEventListener('click', (event) => {
    const trigger = event.target.closest?.(TRIGGER);
    if (trigger) {
      open(trigger);
    }
  });
})(Drupal);
