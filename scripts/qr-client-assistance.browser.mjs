export async function checkAssistanceInBrowser(copy) {
  const report = document.querySelector('pre');
  const frame = document.querySelector('iframe');
  const outcomes = [];
  const assert = (pass, message) => { if (!pass) throw new Error(message); };
  async function until(predicate) {
    for (let tries = 0; tries < 120; tries++) {
      if (predicate()) return;
      await new Promise(resolve => setTimeout(resolve, 25));
    }
    throw new Error('The expected browser state did not appear.');
  }

  async function openFixture(token) {
    frame.src = '/?t=' + token;
    await until(() => frame.contentWindow.location.search === '?t=' + token
      && Boolean(frame.contentDocument?.querySelector('article')));
    return frame.contentDocument;
  }

  try {
    const closed = await openFixture('assistance-closed');
    assert(!closed.querySelector('.assistance-toggle'), 'A closed table offers assistance actions.');

    for (const width of [320, 390, 1280]) {
      frame.style.width = width + 'px';
      frame.style.height = width === 320 ? '568px' : '800px';
      for (const locale of ['fr', 'en', 'ar']) {
        const token = 'assistance-' + width + '-' + locale + '-' + Date.now();
        const d = await openFixture(token);
        const win = frame.contentWindow;
        const picker = d.querySelector('.language-picker select');
        if (picker.value !== locale) {
          picker.value = locale;
          picker.dispatchEvent(new win.Event('change', { bubbles: true }));
        }
        await until(() => d.documentElement.lang === locale && win.innerWidth === width);
        assert(d.documentElement.dir === (locale === 'ar' ? 'rtl' : 'ltr'), 'Unexpected language direction.');

        const trigger = d.querySelector('.assistance-toggle');
        const expanded = () => trigger.getAttribute('aria-expanded') === 'true';
        const dialog = d.getElementById(trigger.getAttribute('aria-controls'));
        const field = () => dialog.querySelector('input');
        const closeButton = () => dialog.querySelector('.lite-modal__close');
        const backdropClick = () => {
          const point = { bubbles: true, clientX: 1, clientY: 1 };
          dialog.dispatchEvent(new win.PointerEvent('pointerdown', point));
          dialog.dispatchEvent(new win.MouseEvent('click', point));
        };
        assert(trigger.tagName === 'BUTTON' && trigger.type === 'button' && trigger.tabIndex === 0
          && trigger.getAttribute('aria-haspopup') === 'dialog', 'Help is not a native keyboard-focusable dialog trigger.');
        assert(trigger.textContent.includes(copy[locale].help) && trigger.querySelector('[aria-hidden="true"]'),
          'Help is missing its translated text or decorative icon.');
        assert(dialog?.tagName === 'DIALOG' && dialog.getAttribute('aria-modal') === 'true'
          && !expanded() && !dialog.open && !dialog.querySelector('input,button'),
          'The native dialog or its private controls were exposed before opening.');

        d.querySelector('article > .row > button').click();
        await until(() => Boolean(d.querySelector('#pin')));
        const checkoutPin = d.querySelector('#pin');
        const shortcut = d.querySelector('.cart-shortcut');
        const root = d.documentElement;
        trigger.focus({ preventScroll: true });
        win.scrollTo({ top: 150, behavior: 'instant' });
        const startScroll = win.scrollY;
        const startHeight = root.scrollHeight;
        assert(startScroll > 0 && d.activeElement === trigger, 'Could not start from a scrolled, focused background.');

        trigger.click();
        await until(() => expanded() && dialog.matches(':modal'));
        assert(d.getElementById(dialog.getAttribute('aria-labelledby'))?.textContent === copy[locale].help,
          'The modal is missing its translated accessible name.');
        assert(closeButton()?.getAttribute('aria-label') === copy[locale].closeDialog && d.activeElement === closeButton(),
          'Initial focus or the translated close control is missing.');
        assert(root.scrollHeight === startHeight && win.scrollY === startScroll && root.style.overflow === 'hidden'
          && win.getComputedStyle(shortcut).position === 'sticky',
        'Opening the modal changed the background position, layout, or scroll lock.');
        const [,waiter,bill] = dialog.querySelectorAll('button');
        assert(field().type === 'password' && field().maxLength === 6
          && d.querySelector('label[for="' + field().id + '"]'),
        'The PIN field is unmasked, missing a label, or has the wrong length.');
        assert(waiter.textContent === copy[locale].callWaiter && bill.textContent === copy[locale].requestBill,
          'The translated service actions did not render.');
        assert(waiter.disabled && bill.disabled, 'A service request can be sent without a PIN.');

        const input = Object.getOwnPropertyDescriptor(win.HTMLInputElement.prototype, 'value').set;
        const enterPin = value => {
          input.call(field(), value);
          field().dispatchEvent(new win.Event('input', { bubbles: true }));
        };
        enterPin('12345');
        await until(() => field().value === '12345');
        assert(waiter.disabled && bill.disabled, 'A partial PIN enabled service actions.');
        dialog.dispatchEvent(new win.Event('cancel', { cancelable: true }));
        await until(() => !expanded() && !dialog.open);
        assert(d.activeElement === trigger && !field() && win.scrollY === startScroll && root.style.overflow === '',
          'Escape did not restore the focus, position, and background scroll.');

        trigger.click();
        await until(() => dialog.open);
        assert(field().value === '', 'The private PIN was retained after dismissing the modal.');
        backdropClick();
        await until(() => !dialog.open);
        assert(d.activeElement === trigger && win.scrollY === startScroll, 'The backdrop failed to restore focus and scrolling.');
        trigger.click();
        await until(() => dialog.open);

        const panelRect = dialog.getBoundingClientRect();
        assert(panelRect.top >= 0 && panelRect.bottom <= win.innerHeight && panelRect.width <= win.innerWidth,
          'The modal exceeds the viewport.');
        for (const control of dialog.querySelectorAll('input,button')) {
          const rect = control.getBoundingClientRect();
          assert(rect.left >= panelRect.left - 1 && rect.right <= panelRect.right + 1,
            'A service action overflows the modal horizontally.');
        }

        const [,callWaiter,requestBill] = dialog.querySelectorAll('button');
        const status = dialog.querySelector('[role="status"]');
        enterPin('1a23456');
        await until(() => !callWaiter.disabled && !requestBill.disabled);
        assert(field().value === '123456' && checkoutPin.value === '', 'The assistance PIN was not sanitized or leaked into checkout.');
        callWaiter.click();
        await until(() => callWaiter.disabled);
        backdropClick();
        assert(dialog.open, 'A backdrop click closed assistance during a service request.');
        await until(() => status.textContent === copy[locale].waiterNotified && !requestBill.disabled);
        requestBill.click();
        await until(() => status.textContent === copy[locale].billRequested && !callWaiter.disabled);
        callWaiter.click();
        await until(() => status.textContent === copy[locale].serviceAlreadyOpen);

        const calls = await (await fetch('/assistance-requests/' + token)).json();
        assert(calls.join(',') === 'call_server,request_bill,call_server',
          'The API received an unexpected action or a request with an incomplete PIN.');
        closeButton().click();
        await until(() => !dialog.open);
        assert(!field() && checkoutPin.value === '' && d.activeElement === trigger
          && win.scrollY === startScroll && root.scrollHeight === startHeight && root.style.overflow === '',
        'The visible Close button failed to restore the page and clear the PIN.');
        win.scrollTo({ top: 230, behavior: 'instant' });
        assert(win.scrollY > startScroll, 'The menu did not scroll normally after closing the modal.');
        outcomes.push('PASS ' + locale + ' @ ' + width + 'px');
      }
    }
    document.title = 'PASS QR assistance browser checks (9/9)';
    report.textContent = 'PASS 9/9 assistance cases\n' + outcomes.join('\n');
  } catch (error) {
    document.title = 'FAIL QR assistance browser checks';
    report.textContent = 'FAIL after ' + outcomes.length + ' cases: ' + error.message + '\n' + outcomes.join('\n');
  }
  await fetch('/assistance-result', { method: 'POST', body: report.textContent });
}
