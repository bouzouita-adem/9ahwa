export async function checkBusinessModalInBrowser() {
  const report = document.querySelector('pre');
  const frame = document.querySelector('iframe');
  const results = [];
  const assert = (pass, message) => { if (!pass) throw new Error(message); };
  async function until(predicate, expected) {
    for (let tries = 0; tries < 160; tries++) {
      const result = predicate();
      if (result) return result;
      await new Promise(resolve => setTimeout(resolve, 25));
    }
    throw new Error('Timed out waiting for ' + expected + '.');
  }

  const backdrop = (win, dialog) => {
    const point = { bubbles: true, clientX: 1, clientY: 1 };
    dialog.dispatchEvent(new win.PointerEvent('pointerdown', point));
    dialog.dispatchEvent(new win.MouseEvent('click', point));
  };

  try {
    for (const [width, locale] of [[320, 'ar'], [1280, 'en']]) {
      frame.style.width = width + 'px';
      frame.style.height = width === 320 ? '568px' : '800px';
      const fixturePath = '/business-fixture?test=' + width + locale;
      frame.src = fixturePath;
      await until(() => frame.contentWindow.location.pathname + frame.contentWindow.location.search === fixturePath
        && frame.contentDocument?.querySelector('#business-login-email'), 'the login form');
      const d = frame.contentDocument;
      const win = frame.contentWindow;
      const picker = d.querySelector('.language-picker select');
      picker.value = locale;
      picker.dispatchEvent(new win.Event('change', { bubbles: true }));
      await until(() => d.documentElement.lang === locale, 'the selected language');
      assert(d.documentElement.dir === (locale === 'ar' ? 'rtl' : 'ltr'), 'Business locale direction is wrong.');

      const setValue = (field, type, value) => {
        Object.getOwnPropertyDescriptor(type.prototype, 'value').set.call(field, value);
        field.dispatchEvent(new win.Event('input', { bubbles: true }));
      };
      const email = d.querySelector('#business-login-email');
      setValue(email, win.HTMLInputElement, 'owner@example.test');
      setValue(d.querySelector('#business-login-password'), win.HTMLInputElement, 'synthetic-browser-password');
      email.form.requestSubmit();
      const nav = await until(() => d.querySelector('nav.tabs'), 'the owner navigation');
      const navigate = async index => {
        const tab = nav.querySelectorAll('button')[index];
        tab.click();
        await until(() => tab.classList.contains('active'), 'the selected Business tab');
      };
      const getModal = () => d.querySelector('dialog:modal');

      await navigate(4);
      const product = await until(() => d.querySelector('article:has(button[aria-haspopup="dialog"])'), 'the product editor');
      const [optionEditor] = product.querySelectorAll('button[aria-haspopup="dialog"]');
      const productEditor = [...product.querySelectorAll('button[aria-haspopup="dialog"]')].at(-1);
      assert(optionEditor !== productEditor, 'The product and option editors did not have distinct controls.');
      win.scrollTo({top: 160, behavior: 'instant'});
      const scroll = win.scrollY;
      const height = d.documentElement.scrollHeight;
      productEditor.click();
      const editor = await until(getModal, 'the product dialog');
      const body = editor.querySelector('.lite-modal__body');
      const bounds = editor.getBoundingClientRect();
      assert(bounds.top >= 0 && bounds.bottom <= win.innerHeight
        && win.scrollY === scroll && d.documentElement.scrollHeight === height, 'Business modal displaced the page or overflowed.');
      assert(win.getComputedStyle(editor).direction === d.documentElement.dir, 'Business dialog lost its locale direction.');
      if (width === 320) {
        assert(body.scrollHeight > body.clientHeight, 'The long mobile editor must scroll inside the modal.');
        body.scrollTop = body.scrollHeight;
        assert(body.scrollTop > 0 && win.scrollY === scroll, 'Internal scrolling moved the background.');
      }
      const draft = editor.querySelector('textarea[name="food_'+locale+'"]');
      setValue(draft, win.HTMLTextAreaElement, 'Verified synthetic declaration');
      await until(() => draft.value === 'Verified synthetic declaration', 'the edited declaration');
      backdrop(win, editor);
      assert(editor.open, 'A backdrop click discarded an unsaved food declaration.');
      editor.querySelector('form').requestSubmit();
      await until(() => editor.querySelector('[role="status"]')?.textContent, 'the saved declaration status');
      const save = await (await fetch('/captured-food-declaration')).json();
      assert(save?.path === '/api/business/products/1/food-info'
        && save.body.food_information[locale] === 'Verified synthetic declaration'
        && Object.hasOwn(save.body, 'allergen_declarations'), 'The editor changed its save endpoint or payload.');
      editor.querySelector('.lite-modal__close').click();
      await until(() => !getModal(), 'the dialog to close');
      assert(d.activeElement === productEditor && win.scrollY === scroll && d.documentElement.style.overflow === '',
        'Closing the editor failed to restore focus or scrolling.');

      optionEditor.click();
      const option = await until(getModal, 'the option dialog');
      assert(option.querySelector('textarea[name="food_'+locale+'"]'), 'The option declaration editor did not open.');
      backdrop(win, option);
      await until(() => !getModal(), 'the dialog to close');
      for (const [index, name] of [[1, 'dine-in'], [3, 'takeaway']]) {
        await navigate(index);
        const details = await until(() => {
          const article = [...d.querySelectorAll('article')].find(item => item.textContent.includes('Fixture '+name));
          return article?.querySelector('button[aria-haspopup="dialog"]');
        }, 'the '+name+' food information button');
        details.click();
        const preview = await until(getModal, 'the '+name+' food information dialog');
        assert(preview.textContent.includes('Fixture '+name) && preview.textContent.includes('Synthetic ingredient'),
          'The order preview is missing its read-only food information.');
        assert(!preview.querySelector('textarea,input'), 'The order snapshot became editable.');
        preview.querySelector('.lite-modal__close').click();
        await until(() => !getModal(), 'the dialog to close');
        assert(d.activeElement === details, 'The order preview did not return focus to its item.');
      }
      results.push('PASS ' + locale + ' @ ' + width + 'px');
    }
    document.title = 'PASS Lite Business modal checks (2/2)';
    report.textContent = 'PASS 2/2 Business modal cases\n' + results.join('\n');
  } catch (error) {
    document.title = 'FAIL Lite Business modal checks';
    report.textContent = 'FAIL after ' + results.length + ' cases: ' + error.message + '\n' + results.join('\n');
  }
  await fetch('/business-modal-result', { method: 'POST', body: report.textContent });
}
