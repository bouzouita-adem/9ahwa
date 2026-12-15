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
        const region = d.getElementById(trigger.getAttribute('aria-controls'));
        assert(trigger.tagName === 'BUTTON' && trigger.type === 'button' && trigger.tabIndex === 0,
          'The disclosure is not a keyboard-focusable native button.');
        assert(trigger.textContent.includes(copy[locale].help) && trigger.querySelector('[aria-hidden="true"]'),
          'The Help button is missing its translated text or decorative icon.');
        assert(region?.getAttribute('role') === 'region' && region.getAttribute('aria-labelledby') === trigger.id,
          'The trigger and named assistance region are not connected.');
        assert(!expanded() && region.hidden && !region.querySelector('input,button'),
          'Service controls were exposed before opening the disclosure.');

        d.querySelector('article > .row > button').click();
        await until(() => Boolean(d.querySelector('#pin')));
        const checkoutPin = d.querySelector('#pin');
        const shortcut = d.querySelector('.cart-shortcut');
        trigger.focus();
        assert(d.activeElement === trigger, 'The Help button cannot receive focus.');

        trigger.click();
        await until(expanded);
        const field = () => region.querySelector('input');
        const [waiter, bill] = region.querySelectorAll('button');
        assert(!region.hidden && field().type === 'password' && field().maxLength === 6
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
        field().focus();
        field().dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        await until(() => !expanded());
        assert(d.activeElement === trigger && !field(), 'Escape did not close the panel and restore focus.');

        trigger.click();
        await until(expanded);
        assert(field().value === '', 'The PIN was retained after collapsing.');
        trigger.click();
        await until(() => !expanded());
        assert(region.hidden, 'The trigger did not collapse the panel on its second click.');
        trigger.click();
        await until(expanded);

        const panelRect = region.getBoundingClientRect();
        assert(panelRect.bottom <= d.querySelector('article').getBoundingClientRect().top
          && panelRect.bottom <= d.querySelector('#cart').getBoundingClientRect().top
          && panelRect.bottom <= shortcut.getBoundingClientRect().top
          && win.getComputedStyle(shortcut).position === 'static',
        'The expanded panel overlaps the menu, cart, or cart shortcut.');
        for (const control of region.querySelectorAll('input,button')) {
          const rect = control.getBoundingClientRect();
          assert(rect.left >= panelRect.left - 1 && rect.right <= panelRect.right + 1,
            'A service action overflows the panel horizontally.');
        }

        const [callWaiter, requestBill] = region.querySelectorAll('button');
        const status = region.querySelector('[role="status"]');
        enterPin('1a23456');
        await until(() => !callWaiter.disabled && !requestBill.disabled);
        assert(field().value === '123456' && checkoutPin.value === '', 'The assistance PIN was not sanitized or leaked into checkout.');
        callWaiter.click();
        await until(() => status.textContent === copy[locale].waiterNotified);
        requestBill.click();
        await until(() => status.textContent === copy[locale].billRequested);
        callWaiter.click();
        await until(() => status.textContent === copy[locale].serviceAlreadyOpen);

        const calls = await (await fetch('/assistance-requests/' + token)).json();
        assert(calls.join(',') === 'call_server,request_bill,call_server',
          'The API received an unexpected action or a request with an incomplete PIN.');
        trigger.click();
        await until(() => !expanded());
        assert(region.hidden && !field() && checkoutPin.value === ''
          && win.getComputedStyle(shortcut).position === 'sticky',
        'Closing assistance left its controls exposed or affected checkout.');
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
