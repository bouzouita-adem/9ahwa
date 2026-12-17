import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { translate } from '../client-app/src/i18n.ts';
import { checkAssistanceInBrowser } from './qr-client-assistance.browser.mjs';
import { checkBusinessModalInBrowser } from './lite-business-modal.browser.mjs';

const dist = new URL('../client-app/dist/', import.meta.url);
const menuPage = await readFile(new URL('index.html', dist));
const businessDist = new URL('../business-app/dist/', import.meta.url);
const without = { id: 10, name: 'بدون', price_delta_millimes: 0, group_id: 1, food_information: null, allergen_declarations: null };
const cheese = {
  ...without, id: 11, price_delta_millimes: 2500,
  name: 'جبن إضافي محضّر مع اختيار الإضافة على العجين المخبوز حسب الطلب',
};
const menu = {
  edition: 'lite',
  restaurant: { name: 'Synthetic menu', color: '#176b58' },
  table: { name: 'Browser regression', open: true },
  categories: [],
  products: [{
    id: 1, category_id: 1, name: 'خبز مسطّح مع خيار الإضافات',
    description: 'طبق تجريبي لاختبار تنسيق شاشة الطلب',
    price_millimes: 18000, food_information: null, allergen_declarations: null,
    options: [without, cheese],
    option_groups: [{ id: 1, name: 'إضافة اختيارية', min_selections: 0, max_selections: 1,
      selection_mode: 'multiple', options: [without, cheese] }],
  }],
};

async function checkCartInBrowser() {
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

  function verifyLayout(d, selectors, width, locale) {
    for (const selector of selectors) {
      for (const element of d.querySelectorAll(selector)) {
        const parent = element.parentElement.getBoundingClientRect();
        const rect = element.getBoundingClientRect();
        assert(rect.left >= parent.left - 1 && rect.right <= parent.right + 1,
          selector + ' escapes its container at ' + locale + ' ' + width + 'px');
        assert(element.scrollWidth <= element.clientWidth + 1, selector + ' overflows its own text box.');
      }
    }
  }

  try {
    for (const width of [320, 390, 1280]) {
      frame.style.width = width + 'px';
      for (const locale of ['fr', 'en', 'ar']) {
        const identity = width + locale;
        frame.src = '/?t=cart-fixture&test=' + identity;
        await until(() => frame.contentWindow.location.search.endsWith('test=' + identity)
          && frame.contentDocument?.querySelectorAll('.option-card').length === 3);
        const d = frame.contentDocument;
        const win = frame.contentWindow;
        const picker = d.querySelector('.language-picker select');
        if (picker.value !== locale) {
          picker.value = locale;
          picker.dispatchEvent(new win.Event('change', { bubbles: true }));
        }
        await until(() => win.innerWidth === width && d.documentElement.lang === locale);
        assert(d.documentElement.dir === (locale === 'ar' ? 'rtl' : 'ltr'), 'Unexpected text direction.');

        const [clear, explicitWithout, extra] = d.querySelectorAll('.option-card');
        const pressed = button => button.getAttribute('aria-pressed') === 'true';
        const add = d.querySelector('article > .row > button');
        extra.click();
        await until(() => pressed(extra));
        explicitWithout.click();
        await until(() => pressed(explicitWithout));
        assert(!pressed(extra), 'Switching to Without left another choice selected.');
        explicitWithout.click();
        await until(() => pressed(clear));
        assert(!pressed(explicitWithout), 'Tapping a selected optional choice did not deselect it.');

        extra.click();
        await until(() => pressed(extra));
        add.click();
        await until(() => d.querySelectorAll('.cart-line').length === 1);
        add.click();
        await until(() => d.querySelector('.cart-line-quantity strong').textContent === '2');
        extra.click();
        await until(() => pressed(clear));
        add.click();
        await until(() => d.querySelectorAll('.cart-line').length === 2);
        assert(d.querySelector('.cart-line-quantity strong').textContent === '2', 'Adding the plain product changed the cheese line.');
        verifyLayout(d, ['.option-card', '.option-copy', '.cart-line', '.cart-line-copy', '.cart-line-quantity'], width, locale);
        assert(extra.getBoundingClientRect().height >= 44, 'Option tap target is under 44 CSS pixels.');

        const pin = d.querySelector('#pin');
        const nativeValue = Object.getOwnPropertyDescriptor(win.HTMLInputElement.prototype, 'value');
        nativeValue.set.call(pin, '123456');
        pin.dispatchEvent(new win.Event('input', { bubbles: true }));
        const orderButton = d.querySelector('#cart > button');
        await until(() => !orderButton.disabled);
        orderButton.click();
        await until(() => d.querySelectorAll('.cart-line').length === 0);
        const { items } = await (await fetch('/captured-order')).json();
        assert(JSON.stringify(items) === JSON.stringify([
          { product_id: 1, quantity: 2, option_ids: [11] },
          { product_id: 1, quantity: 1, option_ids: [] },
        ]), 'Submitted lines lost their configuration or quantity.');
        outcomes.push('PASS ' + locale + ' @ ' + width + 'px');
      }
    }
    document.title = 'PASS QR cart browser checks (9/9)';
    report.textContent = 'PASS 9/9 browser cases\n' + outcomes.join('\n');
  } catch (error) {
    document.title = 'FAIL QR cart browser checks';
    report.textContent = 'FAIL after ' + outcomes.length + ' cases: ' + error.message + '\n' + outcomes.join('\n');
  }
  await fetch('/browser-result', { method: 'POST', body: report.textContent });
}

const page = '<!doctype html><meta charset="utf-8"><title>QR cart browser checks</title>'
  + '<h1>QR option cards and cart</h1><pre>Running checks…</pre><iframe title="Synthetic menu" style="height:800px"></iframe>'
  + '<script>(' + checkCartInBrowser.toString() + ')()</script>';
const assistanceKeys = ['help', 'closeDialog', 'callWaiter', 'requestBill', 'waiterNotified', 'billRequested', 'serviceAlreadyOpen'];
const assistanceCopy = Object.fromEntries(['fr', 'en', 'ar'].map(locale => [
  locale, Object.fromEntries(assistanceKeys.map(key => [key, translate(locale, key)])),
]));
const assistancePage = '<!doctype html><meta charset="utf-8"><title>QR assistance browser checks</title>'
  + '<h1>QR assistance modal</h1><pre>Running checks…</pre><iframe title="Synthetic menu"></iframe>'
  + '<script>(' + checkAssistanceInBrowser.toString() + ')(' + JSON.stringify(assistanceCopy) + ')</script>';
const assistanceRequests = new Map();
let assistanceResult = 'PENDING';
const declarations = {
  food_information: { fr: 'Synthetic ingredient (FR)', en: 'Synthetic ingredient (EN)', ar: 'Synthetic ingredient (AR)' },
  allergen_declarations: null,
};
const businessProducts = Array.from({ length: 3 }, (_, index) => {
  const options = [without, cheese].map(option => ({ ...option, id: option.id + index * 10, available: true }));
  return { ...menu.products[0], id: index + 1, available: true, station: 'kitchen', options,
    option_groups: [{ ...menu.products[0].option_groups[0], options }] };
});
const tables = [
  { id: 1, name: 'Fixture table', visit_id: 'synthetic-visit-1' },
  { id: 2, name: 'Terrace', visit_id: 'synthetic-visit-2' },
  { id: 3, name: 'Closed table', visit_id: null },
].map(table => ({ ...table, qr_token: 'table-fixture-' + table.id, visit_expires_at: null, branch_id: null, zone_id: null }));
const drawer = { id: 1, name: 'Fixture drawer', is_default: true };
const dashboard = {
  restaurant: { name: 'Synthetic owner restaurant', color: '#176b58', auto_accept: false },
  categories: [{ id: 1, name: 'Fixture category' }], products: businessProducts, tables, orders: [], branches: [], zones: [],
  floor_plan_enabled: false, zone_pricing_enabled: false, table_session_mutations_enabled: false,
};
const staffItem = kind => ({
  id: 1, name: 'Fixture '+kind, quantity: 1, unit_millimes: 18000, station: 'kitchen',
  prep_status: 'pending', selected_options: [], food_declarations_snapshot: { product: declarations, options: [] },
});
const businessPage = '<!doctype html><meta charset="utf-8"><title>Lite Business modal checks</title>'
  + '<h1>Lite Business modal checks</h1><pre>Running checks…</pre><iframe title="Synthetic Business workspace"></iframe>'
  + '<script>(' + checkBusinessModalInBrowser.toString() + ')()</script>';
let businessResult = 'PENDING';
let capturedFood = null;
const workspaceActions = [];
let takeawayPaid = 0;
let takeawayStatus = 'accepted';
let takeawayItemStatus = 'pending';
const workspaceRoutes = new Map([
  ['POST /api/business/operations/items/1/ready', { }],
  ['PATCH /api/business/operations/orders/2', { }],
  ['POST /api/business/operations/tables/1/orders', { id: 31 }],
  ['POST /api/business/operations/tables/1/payments', { }],
  ['POST /api/business/printing/jobs/1/retry', { }],
  ['PATCH /api/business/settings', { }],
]);
const closingPreview = {
  status: 'preview', cutoff_editable: false, report: {
    business_date: '2026-12-16', cutoff_time: '04:00', timezone: 'Africa/Tunis', complete: true,
    window: { start_local: '2026-12-16 04:00', end_local: '2026-12-17 04:00' }, blockers: [],
    summary: { orders_count: 1, sales_millimes: 18000, cash_received_millimes: 0, card_terminal_millimes: 0,
      expenses_millimes: 0, withdrawals_millimes: 0, deposits_millimes: 0, internal_transfers_millimes: 0,
      unpaid_millimes: 18000, unpaid_visits_count: 1 },
    drawers: [{ ...drawer, opening_millimes: 0, cash_received_millimes: 0, expected_millimes: 0 }],
  },
};
let captured = { items: [] };
let result = 'PENDING';
const sendJson = (response, body, status = 200) => response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(body));
async function requestBody(request) {
  let body = '';
  for await (const chunk of request) {
    body += chunk;
    if (body.length > 4096) throw new Error('Synthetic request is too large.');
  }
  return body;
}

createServer(async (request, response) => {
  const pathname = new URL(request.url, 'http://127.0.0.1').pathname;
  response.setHeader('Cache-Control', 'no-store');
  try {
    if (request.method === 'POST' && pathname === '/api/login/business') {
      const { email, password } = JSON.parse(await requestBody(request));
      return email === 'owner@example.test' && password === 'synthetic-browser-password'
        ? sendJson(response, { token: 'synthetic-business-test', user: { role: 'owner' } })
        : sendJson(response, { message: 'Synthetic login failed.' }, 401);
    }
    if (pathname.startsWith('/api/business/')) {
      if (request.headers.authorization !== 'Bearer synthetic-business-test') return response.writeHead(401).end();
      if (request.method === 'PATCH' && pathname === '/api/business/products/1/food-info') {
        capturedFood = { path: pathname, body: JSON.parse(await requestBody(request)) };
        return response.writeHead(204).end();
      }
      if (request.method === 'POST' && pathname === '/api/business/takeaway/orders') {
        const body = JSON.parse(await requestBody(request));
        const first = !workspaceActions.some(action => action.path === pathname);
        workspaceActions.push({ path: pathname, body });
        return sendJson(response, first ? { message: 'Synthetic temporary failure.' } : { pickup_number: 21 },
          first ? 503 : 201);
      }
      if (request.method === 'POST' && pathname === '/api/business/takeaway/orders/1/payments') {
        const body = JSON.parse(await requestBody(request));
        if (body.amount_millimes <= 0 || body.amount_millimes + takeawayPaid > 18000) return response.writeHead(422).end();
        takeawayPaid += body.amount_millimes;
        if (takeawayPaid === 18000) takeawayStatus = takeawayItemStatus = 'preparing';
        workspaceActions.push({ path: pathname, body });
        return sendJson(response, { paid_millimes: takeawayPaid, due_millimes: 18000 - takeawayPaid });
      }
      if (request.method === 'POST' && pathname === '/api/business/takeaway/items/1') {
        if (takeawayPaid !== 18000) return response.writeHead(409).end();
        const body = JSON.parse(await requestBody(request));
        if (body.status !== 'ready' || takeawayItemStatus !== 'preparing') return response.writeHead(409).end();
        takeawayStatus = takeawayItemStatus = body.status;
        workspaceActions.push({ path: pathname, body });
        return response.writeHead(204).end();
      }
      if (request.method === 'PATCH' && pathname === '/api/business/takeaway/orders/1') {
        const body = JSON.parse(await requestBody(request));
        if (takeawayPaid !== 18000 || takeawayStatus !== 'ready' || body.status !== 'handed_over') {
          return response.writeHead(409).end();
        }
        takeawayStatus = body.status;
        workspaceActions.push({ path: pathname, body });
        return response.writeHead(204).end();
      }
      const workspaceRoute = workspaceRoutes.get(request.method + ' ' + pathname);
      if (workspaceRoute) {
        const body = await requestBody(request);
        workspaceActions.push({ path: pathname, body: body ? JSON.parse(body) : null });
        return sendJson(response, workspaceRoute);
      }
      if (pathname === '/api/business/dashboard') return sendJson(response, dashboard);
      if (pathname === '/api/business/operations/tables/1/menu') return sendJson(response, {
        visit_id: tables[0].visit_id, table: { open: true }, products: businessProducts.slice(0, 1),
      });
      if (pathname === '/api/business/employees' || pathname === '/api/business/closing/history') return sendJson(response, []);
      if (pathname === '/api/business/closing/preview') return sendJson(response, closingPreview);
      if (pathname === '/api/business/audit') return sendJson(response, { data: [], current_page: 1, last_page: 1 });
      if (pathname === '/api/business/printing') return sendJson(response, {
        branches: [], routes: [], categories: dashboard.categories, products: businessProducts, audit_events: [],
        physical_output_enabled: false,
        printers: [{ ...drawer, name: 'Fixture printer', branch_id: null, station: 'kitchen', adapter: 'simulated', active: true }],
        jobs: [{ id: 1, branch_id: null, printer_id: 1, printer_name: 'Fixture printer', location: 'Fixture print job',
          ticket_type: 'test', station: 'kitchen', status: 'delivery_unknown', amount_millimes: null, lines: [], changes: [],
          attempt_count: 1, max_attempts: 3, created_at: '2026-12-16T12:00:00Z' }],
      });
      if (pathname === '/api/business/daily-summary') return sendJson(response, {
        business_date: '2026-12-16', orders_count: 0, sales_millimes: 0,
        cash_received_millimes: 0, card_terminal_millimes: 0, other_payments_millimes: 0,
      });
      if (pathname === '/api/business/operations') return sendJson(response, {
        role: 'owner', restaurant: dashboard.restaurant.name, requests: [], tables, cash_drawers: [drawer],
        bills: [{ id: 1, name: tables[0].name, total_millimes: 18000, paid_millimes: 0, due_millimes: 18000 }],
        table_session_mutations_enabled: false,
        orders: [
          { id: 1, table_name: tables[0].name, status: 'accepted', total_millimes: 18000, items: [staffItem('dine-in')] },
          { id: 2, table_name: tables[1].name, status: 'pending', total_millimes: 18000, items: [{ ...staffItem('terrace'), id: 2 }] },
        ],
      });
      if (pathname === '/api/business/takeaway') return sendJson(response, {
        role: 'owner', branches: [], products: [businessProducts[0], { ...businessProducts[1], name: 'Fixture plain product', options: [], option_groups: [] }], cash_drawers: [drawer], payment_mode: 'pay_before_preparation',
        orders: [{ id: 1, pickup_number: 1, branch_id: null, payment_mode: 'pay_at_pickup', status: takeawayStatus,
          total_millimes: 18000, items: [{ ...staffItem('takeaway'), prep_status: takeawayItemStatus }],
          payments: { paid_millimes: takeawayPaid, due_millimes: 18000 - takeawayPaid } }],
      });
    }
    if (request.method === 'POST' && pathname === '/api/logout') return sendJson(response, {});
    if (request.method === 'POST' && pathname === '/business-modal-result') {
      businessResult = await requestBody(request);
      return response.writeHead(204).end();
    }
    if (request.method === 'POST' && pathname === '/api/menu/cart-fixture/orders') {
      captured = JSON.parse(await requestBody(request));
      return sendJson(response, { id: 1, status: 'pending', total_millimes: 59000 }, 201);
    }
    if (request.method === 'POST' && pathname === '/api/tracking') {
      return sendJson(response, { id: 1, status: 'pending', total_millimes: 59000 });
    }
    const service = /^\/api\/menu\/(assistance-[\w-]+)\/service$/.exec(pathname);
    if (request.method === 'POST' && service) {
      const { type, pin } = JSON.parse(await requestBody(request));
      if (service[1] === 'assistance-closed' || pin !== '123456' || !['call_server', 'request_bill'].includes(type)) {
        return sendJson(response, { message: 'Invalid synthetic service request.' }, 422);
      }
      const calls = assistanceRequests.get(service[1]) ?? [];
      const duplicate = calls.includes(type);
      assistanceRequests.set(service[1], [...calls, type]);
      await new Promise(resolve => setTimeout(resolve, 125));
      return sendJson(response, { message: duplicate ? 'Demande déjà transmise.' : 'Demande transmise.' }, duplicate ? 409 : 201);
    }
    if (request.method === 'POST' && pathname === '/assistance-result') {
      assistanceResult = await requestBody(request);
      return response.writeHead(204).end();
    }
    if (request.method === 'POST' && pathname === '/browser-result') {
      result = await requestBody(request);
      return response.writeHead(204).end();
    }
    if (request.method !== 'GET') return response.writeHead(405).end();
    if (pathname === '/assistance-result') return response.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' }).end(assistanceResult);
    if (pathname === '/assistance-check') return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(assistancePage);
    const assistanceLog = /^\/assistance-requests\/(assistance-[\w-]+)$/.exec(pathname);
    if (assistanceLog) return sendJson(response, assistanceRequests.get(assistanceLog[1]) ?? []);
    const assistanceMenu = /^\/api\/menu\/(assistance-[\w-]+)$/.exec(pathname);
    if (assistanceMenu) return sendJson(response, { ...menu, table: { ...menu.table, open: assistanceMenu[1] !== 'assistance-closed' } });
    if (pathname === '/browser-result') return response.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' }).end(result);
    if (pathname === '/business-modal-result') return response.writeHead(200, { 'Content-Type': 'text/plain; charset=utf-8' }).end(businessResult);
    if (pathname === '/business-modal-check') return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(businessPage);
    if (pathname === '/workspace-actions') return sendJson(response, workspaceActions);
    if (pathname === '/captured-food-declaration') return sendJson(response, capturedFood);
    if (pathname === '/business-fixture') {
      const built = await readFile(new URL('index.html', businessDist));
      return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(built);
    }
    if (pathname === '/captured-order') return sendJson(response, { items: captured.items });
    if (pathname === '/api/health') return sendJson(response, { status: 'ok', edition: 'lite' });
    if (pathname === '/api/menu/cart-fixture') return sendJson(response, menu);
    if (pathname === '/browser-check') return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(page);
    if (pathname === '/') return response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(menuPage);
    if (/^\/assets\/[\w-]+\.(js|css)$/.test(pathname)) {
      const asset = await readFile(fileURLToPath(new URL(pathname.slice(1), dist)))
        .catch(() => readFile(fileURLToPath(new URL(pathname.slice(1), businessDist))));
      const type = pathname.endsWith('.css') ? 'text/css' : 'text/javascript';
      return response.writeHead(200, { 'Content-Type': type }).end(asset);
    }
    return response.writeHead(404).end();
  } catch {
    return response.writeHead(400).end();
  }
}).listen(0, '127.0.0.1', function () {
  console.log('Open http://127.0.0.1:' + this.address().port + '/browser-check after building client-app.');
  console.log('Open http://127.0.0.1:' + this.address().port + '/assistance-check for the assistance regressions.');
  console.log('Open http://127.0.0.1:' + this.address().port + '/business-modal-check after building business-app.');
});
