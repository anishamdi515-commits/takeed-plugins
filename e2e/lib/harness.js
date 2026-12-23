'use strict';
// Runs the scenarios against one target adapter and returns a result list.

const crypto = require('node:crypto');
const { FakeGraph } = require('../fake-graph/server');
const { Customer } = require('./customer');
const scenarios = require('../scenarios');

function makeEnv() {
  return {
    phoneNumberId: '100000000000001',
    accessToken: `E2E_TOKEN_${crypto.randomBytes(6).toString('hex')}`,
    appSecret: crypto.randomBytes(16).toString('hex'),
    verifyToken: `verify_${crypto.randomBytes(4).toString('hex')}`,
  };
}

// Tunisian mobile number in WhatsApp form (216 + 8 digits, first digit 2-9).
const tnPhone = () => `216${crypto.randomInt(2, 10)}${String(crypto.randomInt(0, 1e7)).padStart(7, '0')}`;

async function runTarget(createAdapter, { only, verbose = false, log = console.log } = {}) {
  const env = makeEnv();
  const fake = new FakeGraph({ ...env, log: verbose ? log : () => {} });
  await fake.start();
  env.graphBaseUrl = fake.baseUrl;

  const target = createAdapter();
  const results = [];
  try {
    const started = await target.start(env, { log: verbose ? log : () => {}, fake });
    if (started && started.skip) return [{ target: target.name, scenario: '*', status: 'skip', reason: started.skip }];
    fake.setWebhookTarget(target.webhookUrl || ((raw, headers) => target.deliverWebhook(raw, headers)));

    for (const sc of scenarios) {
      if (only && !sc.name.includes(only)) continue;
      fake.reset();
      const ctx = {
        env,
        fake,
        target,
        settle: () => new Promise((r) => setTimeout(r, target.settleMs ?? 300)),
        order: (id) => target.getOrder(id),
        async createOrder(overrides = {}) {
          const phone = tnPhone();
          const order = {
            phone: `+216 ${phone.slice(3, 5)} ${phone.slice(5, 8)} ${phone.slice(8)}`, // as typed at checkout
            name: 'Amira',
            product: 'Sac cuir',
            total: '59.900',
            currency: 'TND',
            address: 'Rue de Marseille 12, Tunis',
            ...overrides,
          };
          const orderId = await target.createOrder(order);
          return { orderId: String(orderId), order, customer: new Customer(fake, phone, order.name) };
        },
      };
      const t0 = Date.now();
      let status = 'pass';
      let error;
      let skipped;
      try {
        skipped = await sc.run(ctx);
        if (fake.violations.length) throw new Error(`WhatsApp policy violation(s): ${JSON.stringify(fake.violations)}`);
        if (fake.rejected.length) throw new Error(`Graph API rejected outbound call(s): ${JSON.stringify(fake.rejected.map((r) => r.error.message))}`);
      } catch (e) {
        status = 'fail';
        error = e;
      }
      const gap = target.knownGaps?.[sc.name];
      if (gap) status = status === 'fail' ? 'xfail' : 'xpass';
      if (status === 'pass' && skipped && skipped.skip) {
        results.push({ target: target.name, scenario: sc.name, status: 'skip', reason: skipped.skip });
        continue;
      }
      results.push({
        target: target.name,
        scenario: sc.name,
        status,
        ms: Date.now() - t0,
        ...(gap ? { reason: gap } : {}),
        ...(error ? { error: error.message, stack: verbose ? error.stack : undefined } : {}),
        outbound: fake.messages.map((m) => ({ to: m.to, type: m.type, id: m.id, body: m.body })),
      });
    }
  } finally {
    await target.stop().catch((e) => log(`adapter stop failed: ${e.message}`));
    await fake.stop();
  }
  return results;
}

module.exports = { runTarget, makeEnv };
