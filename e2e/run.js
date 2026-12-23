#!/usr/bin/env node
'use strict';
// Usage: node run.js [--target sheets|core|wordpress|wordpress-real|wordpress-real-hpos|all] [--only <name>] [--verbose] [--json out.json] [--strict]
// --strict: a target that skips entirely (missing PHP, extension, ...) counts as a failure.

const fs = require('node:fs');
const path = require('node:path');
const { runTarget } = require('./lib/harness');

const TARGETS = {
  sheets: () => require('./adapters/sheets').create(),
  core: () => require('./adapters/php').create('core'),
  wordpress: () => require('./adapters/php').create('wordpress'),
  'wordpress-real': () => require('./adapters/wordpress').create(),
  'wordpress-real-hpos': () => require('./adapters/wordpress').create({ hpos: true }),
};
const DEFAULT = ['sheets', 'core', 'wordpress']; // wordpress-real downloads WordPress: opt-in

function arg(name, def) {
  const i = process.argv.indexOf(`--${name}`);
  if (i === -1) return def;
  const v = process.argv[i + 1];
  return v && !v.startsWith('--') ? v : true;
}

(async () => {
  const target = arg('target', 'all');
  const names = target === 'all' ? DEFAULT : String(target).split(',');
  const all = [];
  for (const name of names) {
    if (!TARGETS[name]) { console.error(`unknown target ${name}`); process.exit(2); }
    console.log(`\n▶ target: ${name}`);
    let results;
    try {
      results = await runTarget(TARGETS[name], { only: arg('only'), verbose: !!arg('verbose') });
    } catch (e) {
      results = [{ target: name, scenario: '*', status: 'fail', error: `adapter failed to start: ${e.message}` }];
    }
    if (arg('strict')) results = results.map((r) => (r.scenario === '*' && r.status === 'skip' ? { ...r, status: 'fail', error: `target skipped in --strict mode: ${r.reason}` } : r));
    for (const r of results) {
      const icon = { pass: '✔', fail: '✘', skip: '○', xfail: '⚠ known gap:', xpass: '✔ (known gap now passes)' }[r.status];
      console.log(`  ${icon} ${r.scenario}${r.ms != null ? ` (${r.ms} ms)` : ''}${r.reason ? ` — ${r.reason}` : ''}`);
      if (r.error) console.log(`      ${r.error}${r.stack ? `\n${r.stack}` : ''}`);
    }
    all.push(...results);
  }
  const count = (s) => all.filter((r) => r.status === s).length;
  console.log(`\n${count('pass')} passed, ${count('fail')} failed, ${count('xfail')} known gaps failing, ${count('xpass')} known gaps passing, ${count('skip')} skipped`);
  const out = arg('json');
  if (out) fs.writeFileSync(out === true ? 'e2e-results.json' : out, JSON.stringify(all, null, 2));
  process.exit(count('fail') ? 1 : 0);
})();
