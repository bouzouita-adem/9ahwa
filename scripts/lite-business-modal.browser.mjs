export async function checkBusinessModalInBrowser() {
  const report = document.querySelector('pre');
  const frame = document.querySelector('iframe');
  const results = [];
  const assert = (pass, message) => { if (!pass) throw new Error(message); };
  async function until(predicate, expected) {
    for (let tries = 0; tries < 200; tries++) {
      const result = await predicate();
      if (result) return result;
      await new Promise(resolve => setTimeout(resolve, 25));
    }
    throw new Error('Timed out waiting for ' + expected + '.');
  }

  try {
    for (const [width, locale] of [[320, 'ar'], [768, 'fr'], [1280, 'en']]) {
      const height = width === 320 ? 568 : 800;
      frame.style.width = width + 'px';
      frame.style.height = height + 'px';
      const fixturePath = '/business-fixture?test=' + width + locale;
      frame.src = fixturePath;
      await until(() => frame.contentWindow.location.pathname + frame.contentWindow.location.search === fixturePath
        && frame.contentDocument?.querySelector('#business-login-email'), 'the sign-in form');
      const d = frame.contentDocument;
      const win = frame.contentWindow;
      const root = d.documentElement;
      const setValue = (field, value) => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value);
        field.dispatchEvent(new win.Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
      };
      const cancel = dialog => dialog.dispatchEvent(new win.Event('cancel', { bubbles: true, cancelable: true }));
      const backdrop = dialog => {
        const point = { bubbles: true, clientX: 1, clientY: 1 };
        dialog.dispatchEvent(new win.PointerEvent('pointerdown', point));
        dialog.dispatchEvent(new win.MouseEvent('click', point));
      };

      setValue(d.querySelector('.language-picker select'), locale);
      await until(() => root.lang === locale, 'the selected language');
      assert(root.dir === (locale === 'ar' ? 'rtl' : 'ltr'), 'Business locale direction is wrong.');
      const email = d.querySelector('#business-login-email');
      setValue(email, 'owner@example.test');
      setValue(d.querySelector('#business-login-password'), 'synthetic-browser-password');
      email.form.requestSubmit();
      const nav = await until(() => d.querySelector('nav.lite-workspace-nav'), 'the workspace navigation');
      const buttons = [...nav.querySelectorAll('button')];
      assert(buttons.length === 8 && !d.querySelector('dialog:modal'), 'The launcher must start with eight closed workspaces.');
      assert(!d.querySelector('#business-product-name'), 'Menu content was mounted on the launcher.');

      // Make the launcher scrollable so every open and close is measured away from the top.
      d.body.style.minHeight = '1400px';
      win.scrollTo({ top: 72, behavior: 'instant' });
      const pageY = win.scrollY;
      const pageHeight = root.scrollHeight;
      assert(pageY > 0, 'The background did not start scrolled.');
      async function open(index) {
        const button = buttons[index];
        const dialog = d.getElementById(button.getAttribute('aria-controls'));
        assert(button.getAttribute('aria-haspopup') === 'dialog' && dialog && !dialog.open,
          'The launcher does not control a closed native dialog.');
        button.click();
        await until(() => dialog.matches(':modal'), button.textContent + ' to open');
        await until(() => dialog.getAnimations().every(animation => animation.playState === 'finished'), 'the dialog entrance');
        const title = d.getElementById(dialog.getAttribute('aria-labelledby'));
        const rect = dialog.getBoundingClientRect();
        const body = dialog.querySelector('.lite-modal__body');
        assert(title?.textContent === button.textContent && dialog.getAttribute('aria-modal') === 'true'
          && d.activeElement.matches('.lite-modal__close'), 'Wrong dialog title, semantics, or initial focus.');
        assert(win.getComputedStyle(dialog).direction === root.dir, 'Workspace dialog lost its direction.');
        assert(rect.left >= 0 && rect.top >= 0 && rect.right <= width + 1 && rect.bottom <= height + 1
          && rect.width >= width * .9 && rect.height >= height * .9, 'Workspace is not sized for the viewport.');
        assert(body.scrollWidth <= body.clientWidth + 1
          && root.scrollHeight === pageHeight && win.scrollY === pageY && root.style.overflow === 'hidden',
          'Opening the workspace resized or scrolled the launcher, or overflowed horizontally.');
        return dialog;
      }
      async function close(dialog, index, method = 'button') {
        if (method === 'escape') cancel(dialog);
        else if (method === 'backdrop') backdrop(dialog);
        else dialog.querySelector('.lite-modal__close').click();
        await until(() => !dialog.matches(':modal'), 'the workspace to close');
        assert(d.activeElement === buttons[index] && win.scrollY === pageY && root.scrollHeight === pageHeight
          && root.style.overflow === '', 'Closing the workspace failed to restore the launcher and its focus.');
      }

      const selectors = ['time', '.lite-order-filters', '#business-new-table-name', '.lite-takeaway-pos',
        '#business-product-name', '#rf-close-print', '#retry-printer-1', '#business-restaurant-name'];
      for (const [index, selector] of selectors.entries()) {
        const workspace = await open(index);
        await until(() => workspace.querySelector(selector), buttons[index].textContent + ' content');
        if (index === 3) {
          assert(!workspace.querySelector('.lite-takeaway-pos details, .lite-takeaway-pos input[type=checkbox]')
            && workspace.querySelector('.lite-takeaway-pos button[type=submit]').disabled,
            'The takeaway composer is collapsible, uses selection checkboxes, or submits an empty cart.');
          const grid = workspace.querySelector('.lite-takeaway-pos__layout');
          const children = [...grid.children].map(child => child.getBoundingClientRect());
          assert(width === 320 ? children[1].top >= children[0].bottom : Math.abs(children[1].top - children[0].top) < 1,
            'The takeaway cart layout did not respond to the viewport.');
          assert(!workspace.querySelector('select[name=payment_mode],option[value=pay_at_pickup]'),
            'Lite exposed the takeaway payment-mode form.');
        }
        await close(workspace, index, ['button', 'escape', 'backdrop'][index % 3]);
      }

      const menu = await open(4);
      const menuBody = menu.querySelector('.lite-modal__body');
      assert(menuBody.scrollHeight > menuBody.clientHeight, 'Long Menu content did not overflow internally.');
      menuBody.scrollTop = menuBody.scrollHeight;
      assert(menuBody.scrollTop > 0 && win.scrollY === pageY, 'Scrolling the Menu dialog moved the launcher.');
      const productDraft = menu.querySelector('#business-product-name');
      setValue(productDraft, 'Draft product');
      const product = menu.querySelector('article:has(button[aria-haspopup=dialog])');
      const editors = [...product.querySelectorAll('button[aria-haspopup=dialog]')];
      assert(editors.length > 1, 'Product and option editors must have separate actions.');

      const innerDialog = async (workspace, trigger) => {
        trigger.click();
        const dialog = d.getElementById(trigger.getAttribute('aria-controls'));
        await until(() => dialog.matches(':modal'), 'the nested food information dialog');
        assert(workspace.matches(':modal') && d.activeElement === dialog.querySelector('.lite-modal__close'),
          'The nested dialog replaced its workspace or failed to take focus.');
        return dialog;
      };
      const innerClosed = async (workspace, dialog, trigger) => {
        await until(() => !dialog.open, 'the nested dialog to close');
        assert(workspace.matches(':modal') && d.activeElement === trigger && win.scrollY === pageY
          && root.style.overflow === 'hidden', 'Closing the nested dialog released the workspace, scroll lock or focus.');
      };
      const productEditor = editors.at(-1);
      let editor = await innerDialog(menu, productEditor);
      const declaration = () => editor.querySelector('textarea[name=food_'+locale+']');
      if (width === 320) {
        const body = editor.querySelector('.lite-modal__body');
        assert(body.scrollHeight > body.clientHeight, 'The mobile food editor did not scroll internally.');
      }
      const text = 'Verified synthetic declaration '+locale;
      setValue(declaration(), text);
      await until(() => editor.querySelector('button[type=reset]'), 'the unsaved declaration state');
      backdrop(editor);
      assert(editor.open, 'The backdrop dismissed an unsaved declaration.');
      cancel(editor);
      await innerClosed(menu, editor, productEditor);
      await close(menu, 4, 'escape');
      const tables = await open(2);
      setValue(tables.querySelector('#business-new-table-name'), 'Draft table');
      await close(tables, 2);
      const resumedMenu = await open(4);
      assert(resumedMenu === menu && productDraft.value === 'Draft product', 'The Menu draft was lost after switching sections.');
      editor = await innerDialog(resumedMenu, productEditor);
      assert(declaration().value === text, 'The nested declaration draft was lost after switching sections.');
      editor.querySelector('form').requestSubmit();
      await until(() => editor.querySelector('[role=status]')?.textContent, 'the saved declaration status');
      const saved = await (await fetch('/captured-food-declaration')).json();
      assert(saved?.path === '/api/business/products/1/food-info' && saved.body.food_information[locale] === text
        && Object.hasOwn(saved.body, 'allergen_declarations'), 'The declaration payload changed.');
      editor.querySelector('.lite-modal__close').click();
      await innerClosed(menu, editor, productEditor);
      const option = await innerDialog(menu, editors[0]);
      assert(option.querySelector('textarea[name=food_'+locale+']'), 'The option editor did not open.');
      backdrop(option);
      await innerClosed(menu, option, editors[0]);
      await close(menu, 4);
      assert((await open(2)).querySelector('#business-new-table-name').value === 'Draft table', 'A table draft was lost.');
      await close(tables, 2);

      const orders = await open(1);
      const filters = await until(() => orders.querySelector('.lite-order-filters'), 'the Orders filters');
      const [all, first, terrace, closed] = filters.querySelectorAll('button');
      const cards = () => [...orders.querySelectorAll('.lite-order-card')];
      assert(filters.parentElement.firstElementChild === filters
        && [first.textContent, terrace.textContent, closed.textContent].join('|') === 'Fixture table|Terrace|Closed table'
        && all.getAttribute('aria-pressed') === 'true' && cards().length === 2,
        'Orders did not show all tables and both active orders on entry.');
      assert(cards().every(card => !card.querySelector('input[type=number], :scope > button')),
        'Preparation quantity editing is still present.');
      closed.click();
      await until(() => cards().length === 0, 'an empty closed-table view');
      terrace.click();
      await until(() => cards().length === 1 && cards()[0].textContent.includes('Terrace'), 'Terrace orders');
      all.click();
      await until(() => cards().length === 2, 'all active orders');
      const info = cards()[0].querySelector('button.lite-order-info');
      assert(info.textContent === 'i' && info.getAttribute('aria-label').includes('Fixture dine-in') && info.offsetWidth >= 44,
        'The compact food information button is too small or unnamed.');
      const preview = await innerDialog(orders, info);
      assert(preview.textContent.includes('Synthetic ingredient') && !preview.querySelector('input,textarea'),
        'The dine-in information did not retain its read-only snapshot.');
      cancel(preview);
      await innerClosed(orders, preview, info);

      if (width === 1280) {
        const actions = async () => (await fetch('/workspace-actions')).json();
        const recorded = async (path, matches) => until(async () =>
          (await actions()).filter(action => action.path === '/api/business/' + path).some(action => matches(action.body)), path);
        cards()[0].querySelector('.lite-order-item button:not(.lite-order-info)').click();
        await recorded('operations/items/1/ready', body => body === null);
        const reject = cards()[1].querySelector('button.danger');
        await until(() => !reject.disabled, 'the Reject button to re-enable');
        reject.click();
        await recorded('operations/orders/2', body => body.status === 'rejected');

        const select = orders.querySelector('select');
        setValue(select, '1');
        const orderQty = await until(() => orders.querySelector('input[type=number]'), 'the POS order entry');
        setValue(orderQty, '2');
        await close(orders, 1);
        const takeaway = await open(3);
        const pos = await until(() => takeaway.querySelector('.lite-takeaway-pos'), 'the takeaway composer');
        const cartForm = pos.querySelector('form');
        const create = cartForm.querySelector('button[type=submit]');
        const amountLabel = value => new Intl.NumberFormat('en-TN', {
          minimumFractionDigits: 3, maximumFractionDigits: 3,
        }).format(value) + ' DT';
        const lines = () => [...pos.querySelectorAll('.lite-takeaway-cart-line')];
        const plain = pos.querySelector('.lite-takeaway-product:not([aria-haspopup])');
        const configurable = pos.querySelector('.lite-takeaway-product[aria-haspopup=dialog]');
        const clear = [...cartForm.querySelectorAll('button')].find(button => button.textContent === 'Clear cart');
        plain.click();
        await until(() => lines().length === 1, 'one quick-add cart line');
        let confirmation = await innerDialog(takeaway, clear);
        cancel(confirmation);
        await innerClosed(takeaway, confirmation, clear);
        assert(lines().length === 1, 'Dismissed clear confirmation emptied the cart.');
        confirmation = await innerDialog(takeaway, clear);
        confirmation.querySelector('button.danger').click();
        await until(() => !confirmation.open && create.disabled, 'confirmed clear to empty the cart');
        plain.click();
        plain.click();
        await until(() => lines().length === 1 && lines()[0].textContent.includes(amountLabel(36)), 'merged quick-add quantity');
        let options = await innerDialog(takeaway, configurable);
        options.querySelector('.lite-modal__body > div > button').click();
        await innerClosed(takeaway, options, configurable);
        for (let index=0; index<2; index++) {
          options = await innerDialog(takeaway, configurable);
          const extra = options.querySelectorAll('button[aria-pressed]')[1];
          extra.click();
          await until(() => extra.getAttribute('aria-pressed') === 'true', 'an extra to be selected');
          options.querySelector('.lite-modal__body > div > button').click();
          await innerClosed(takeaway, options, configurable);
        }
        assert(lines().length === 3 && lines()[2].textContent.includes(amountLabel(41))
          && cartForm.querySelector('output').textContent.includes(amountLabel(95)), 'Configured cart lines or subtotal are incorrect.');
        lines()[0].querySelector('button[aria-label^="Add one"]').click();
        await until(() => lines()[0].textContent.includes(amountLabel(54)), 'cart plus');
        lines()[0].querySelector('button[aria-label^="Remove one"]').click();
        await until(() => lines()[0].textContent.includes(amountLabel(36)), 'cart minus');
        lines()[0].querySelector('button[aria-label^="Remove Fixture"]').click();
        await until(() => lines().length === 2, 'cart remove');
        plain.click();
        await until(() => lines().length === 3, 'quick-add after removal');
        const takeawayInfo = takeaway.querySelector('article button[aria-haspopup=dialog]');
        const takeawayPreview = await innerDialog(takeaway, takeawayInfo);
        assert(takeawayPreview.textContent.includes('Fixture takeaway'), 'Takeaway food information was lost.');
        cancel(takeawayPreview);
        await innerClosed(takeaway, takeawayPreview, takeawayInfo);
        await close(takeaway, 3);
        await open(1);
        assert(orderQty.isConnected && orderQty.value === '2', 'The unsent POS order was lost.');
        orderQty.form.requestSubmit();
        await recorded('operations/tables/1/orders', body => body.items[0].quantity === 2 && Boolean(body.request_id));
        await close(orders, 1);
        await open(3);
        assert(lines().length === 3 && cartForm.querySelector('output').textContent.includes(amountLabel(77)), 'The unsent takeaway cart was lost.');
        cartForm.requestSubmit();
        await until(() => takeaway.querySelector('[role=alert]') && !create.disabled, 'failed creation to leave the cart intact');
        assert(lines().length === 3, 'Failed submission cleared the cart.');
        cartForm.requestSubmit();
        await until(() => lines().length === 0 && create.disabled, 'successful creation to clear the cart');
        const attempts = (await actions()).filter(action => action.path === '/api/business/takeaway/orders');
        const [first, retriedOrder] = attempts.map(action => action.body);
        assert(attempts.length === 2 && first.request_id && JSON.stringify(first) === JSON.stringify(retriedOrder)
          && first.items.some(line => line.product_id === 1 && line.quantity === 1 && !line.option_ids.length)
          && first.items.some(line => line.product_id === 1 && line.quantity === 2 && line.option_ids.includes(11)),
          'The configured order or retry key changed.');
        const pickupCard = [...takeaway.querySelectorAll('article')].find(card => card.textContent.includes('Fixture takeaway'));
        const findPickupButton = text => [...pickupCard.querySelectorAll('button')].find(button => button.textContent === text);
        const paymentInput = pickupCard.querySelector('form input[type=number]');
        const recordPayment = paymentInput.form.querySelector('button');
        await until(() => !recordPayment.disabled, 'takeaway payment controls');
        assert(recordPayment.textContent === 'Confirm payment' && !findPickupButton('Start preparation')
          && !findPickupButton('Mark ready') && !findPickupButton('Save quantities')
          && !pickupCard.querySelector('.lite-order-item input')
          && pickupCard.querySelector('.lite-order-info').getAttribute('aria-label').includes('Fixture takeaway')
          && pickupCard.textContent.includes('1 × Fixture takeaway'), 'The unpaid card did not use the compact, read-only payment flow.');
        setValue(paymentInput, '2.750');
        paymentInput.form.requestSubmit();
        await recorded('takeaway/orders/1/payments', body => body.amount_millimes === 2750 && Boolean(body.request_id));
        await until(() => paymentInput.max === '15.250' && !recordPayment.disabled, 'the partial takeaway payment balance');
        assert(!findPickupButton('Mark ready'), 'Partial payment enabled takeaway preparation.');
        paymentInput.form.requestSubmit();
        await recorded('takeaway/orders/1/payments', body => body.amount_millimes === 15250 && Boolean(body.request_id));
        const markReady = await until(() => {
          const button = findPickupButton('Mark ready');
          return button && !button.disabled ? button : null;
        }, 'the Mark ready action');
        assert(!(await actions()).some(action => action.path === '/api/business/takeaway/items/1'),
          'Preparation required a separate item request.');
        markReady.click();
        await recorded('takeaway/items/1', body => body.status === 'ready');
        const handover = await until(() => {
          const button = findPickupButton('Confirm customer handover');
          return button && !button.disabled ? button : null;
        }, 'the Handover action');
        handover.click();
        await recorded('takeaway/orders/1', body => body.status === 'handed_over');
        await until(() => !pickupCard.isConnected, 'the handed-over order to move to history');
        await close(takeaway, 3);

        const cash = await open(5);
        const amount = cash.querySelector('#ops-payment-amount-1');
        setValue(amount, '2.750');
        let printCalls = 0;
        win.print = () => printCalls++;
        [...cash.querySelectorAll('button')].find(button => button.textContent.includes('Print / Save PDF')).click();
        assert(printCalls === 1, 'The existing Cash report print action did not open.');
        await close(cash, 5);
        const printing = await open(6);
        const retryPath = '/api/business/printing/jobs/1/retry';
        const before = (await actions()).filter(action => action.path === retryPath).length;
        const retry = printing.querySelector('#retry-printer-1').nextElementSibling;
        win.confirm = () => false;
        retry.click();
        const after = (await actions()).filter(action => action.path === retryPath).length;
        assert(before === after, 'Canceling the print retry confirmation sent a request.');
        win.confirm = () => true;
        retry.click();
        await recorded('printing/jobs/1/retry', body => body.confirmed_not_printed && body.printer_id === 1);
        await close(printing, 6);
        await open(5);
        assert(amount.value === '2.750', 'The unsubmitted payment amount was lost.');
        amount.form.requestSubmit();
        await recorded('operations/tables/1/payments', body => body.amount_millimes === 2750 && body.method === 'cash'
          && body.cash_drawer_id === 1 && Boolean(body.request_id));
        await close(cash, 5);

        const settings = await open(7);
        const name = settings.querySelector('#business-restaurant-name');
        setValue(name, 'Draft restaurant name');
        await close(settings, 7);
        await open(7);
        assert(name.value === 'Draft restaurant name', 'The Settings draft was lost.');
        name.form.requestSubmit();
        await recorded('settings', body => body.name === 'Draft restaurant name');
        await close(settings, 7);
      } else {
        await close(orders, 1);
      }

      d.querySelector('.shell > .top button').click();
      await until(() => d.querySelector('#business-login-email'), 'sign-out');
      assert(!d.querySelector('dialog,.lite-workspace-nav'), 'A workspace or draft survived sign-out.');
      results.push('PASS all 8 workspaces, ' + locale + ' @ ' + width + 'px');
    }
    document.title = 'PASS Lite Business workspace checks';
    report.textContent = 'PASS 24/24 workspace openings\n' + results.join('\n');
  } catch (error) {
    document.title = 'FAIL Lite Business workspace checks';
    report.textContent = 'FAIL after ' + results.length + ' viewport cases: ' + error.message + '\n' + results.join('\n');
  }
  await fetch('/business-modal-result', { method: 'POST', body: report.textContent });
}
