/**
 * @file
 * AI Assistant for text fields without a rich-text editor.
 *
 * Drupal renders the trigger buttons, in entity forms and in the Canvas
 * component form. This only handles their clicks and shows one shared dialog,
 * which in Canvas sits outside the React tree.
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

  function makeTextarea(id, labelText, rows) {
    const label = make('label', 'sfa-canvas-ai__label', labelText);
    label.htmlFor = id;
    const textarea = make('textarea', 'sfa-canvas-ai__textarea');
    textarea.id = id;
    textarea.rows = rows;
    return { label, textarea };
  }

  function makeButton(className, text) {
    const button = make('button', `sfa-canvas-ai__button ${className}`, text);
    button.type = 'button';
    return button;
  }

  // Mirrors the layout and wording of the AI CKEditor "Generate with AI"
  // dialog, with a plain textarea where that dialog has an editor.
  function buildUi() {
    const dialog = make('dialog', 'sfa-canvas-ai');

    const header = make('div', 'sfa-canvas-ai__header');
    const title = make(
      'h2',
      'sfa-canvas-ai__title',
      Drupal.t('AI Assistant - Generate with AI'),
    );
    title.id = 'sfa-canvas-ai-title';
    dialog.setAttribute('aria-labelledby', title.id);
    const close = make('button', 'sfa-canvas-ai__close', '×');
    close.type = 'button';
    close.setAttribute('aria-label', Drupal.t('Close'));
    header.append(title, close);

    const body = make('div', 'sfa-canvas-ai__body');
    const intro = make(
      'p',
      'sfa-canvas-ai__intro',
      Drupal.t('Get ideas and text completion assistance from AI.'),
    );
    const instruction = makeTextarea(
      'sfa-canvas-ai-instruction',
      Drupal.t('What would you like to ask or get ideas for?'),
      5,
    );
    instruction.label.classList.add('sfa-canvas-ai__label--required');
    instruction.textarea.required = true;
    const help = make(
      'p',
      'sfa-canvas-ai__help',
      Drupal.t(
        'The current text is sent with your request, so you can also ask to shorten or rephrase it.',
      ),
    );
    const generateRow = make('div', 'sfa-canvas-ai__generate');
    const status = make('p', 'sfa-canvas-ai__status');
    status.setAttribute('role', 'status');
    const generate = makeButton(
      'sfa-canvas-ai__button--primary',
      Drupal.t('Generate'),
    );
    generateRow.append(status, generate);
    const suggestion = makeTextarea(
      'sfa-canvas-ai-suggestion',
      Drupal.t('Response from AI'),
      4,
    );
    body.append(
      intro,
      instruction.label,
      instruction.textarea,
      help,
      generateRow,
      suggestion.label,
      suggestion.textarea,
    );

    const footer = make('div', 'sfa-canvas-ai__footer');
    const apply = makeButton('', '');
    footer.append(apply);

    dialog.append(header, body, footer);
    document.body.append(dialog);

    ui = {
      dialog,
      instruction: instruction.textarea,
      generate,
      status,
      suggestion: suggestion.textarea,
      apply,
    };
    generate.addEventListener('click', onGenerate);
    apply.addEventListener('click', onApply);
    close.addEventListener('click', () => dialog.close());
    suggestion.textarea.addEventListener('input', updateApply);
    dialog.addEventListener('close', () => request?.abort());
  }

  function updateApply() {
    ui.apply.disabled = !ui.suggestion.value.trim();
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
    ui.apply.textContent = Drupal.t('Save changes to !label', {
      '!label': active.sfaCanvasAiLabel,
    });
    ui.instruction.value = '';
    ui.suggestion.value = '';
    updateApply();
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
          multiline: field.tagName === 'TEXTAREA',
          label: active.sfaCanvasAiLabel,
          context: active.sfaCanvasAiContext,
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
      updateApply();
      setStatus(Drupal.t('Review the response before saving it.'));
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
    setFieldValue(field, text);
    ui.dialog.close();
    field.focus();
  }

  // Writes the text the way typing would. The prototype's setter bypasses the
  // value tracking React adds to Canvas's inputs, so the events below reach
  // its change handlers (preview, auto-save, undo). Outside Canvas the same
  // events keep Drupal behaviors such as form states and autosave in sync.
  function setFieldValue(field, text) {
    Object.getOwnPropertyDescriptor(
      Object.getPrototypeOf(field),
      'value',
    ).set.call(field, text);
    field.dispatchEvent(new Event('input', { bubbles: true }));
    field.dispatchEvent(new Event('change', { bubbles: true }));
  }

  document.addEventListener('click', (event) => {
    const trigger = event.target.closest?.(TRIGGER);
    if (trigger) {
      open(trigger);
    }
  });
})(Drupal);
