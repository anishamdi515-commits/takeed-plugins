#!/usr/bin/env node
'use strict';
// Mutation self-test: copies of the REAL code (sheets, core, wp-plugin), each
// with one deliberate defect. The harness must fail exactly the expected
// scenario(s) and pass the rest; otherwise the scenarios don't test what
// they claim to.

const fs = require('node:fs');
const path = require('node:path');
const { runTarget } = require('./lib/harness');

const ROOT = path.join(__dirname, '..');
const OUT = path.join(__dirname, '.selftest');

const MUTANTS = [
  // ---- wp-plugin ----
  { target: 'wordpress', name: 'GET verification answered as JSON (filter not hooked)', expect: ['GET verification'],
    file: 'includes/class-webhook-controller.php',
    edits: [["add_filter( 'rest_pre_serve_request', array( $this, 'serve_challenge' ), 10, 4 );", '']] },
  // Overlapping copies only show the bug when they really overlap (a later copy is a harmless
  // "same answer twice"), so the concurrent scenario may or may not catch it.
  { target: 'wordpress', name: 'message id not deduplicated', expect: ['duplicate webhook'], maybe: ['concurrent duplicate webhook'],
    file: 'includes/class-webhook-controller.php',
    edits: [["if ( '' !== $message['id'] && ! $this->claim( $seen ) ) {", 'if ( false ) {']] },
  { target: 'wordpress', name: 'signature not checked', expect: ['bad signature'],
    file: 'includes/class-webhook-controller.php',
    edits: [['if ( ! Webhook::verify_signature(', 'if ( false && ! Webhook::verify_signature(']] },
  // ---- core ----
  { target: 'core', name: 'Arabic ب not accepted as B', expect: ['confirm + slot', 'invalid slot answer'],
    file: 'src/ReplyParser.php',
    edits: [["'ب' => self::EVENING,", '']] },
  { target: 'core', name: 'reminder sent again from reminded', expect: ['no reply + reminder'],
    file: 'src/StateMachine.php',
    edits: [['if ( OrderState::PENDING === $state && $now - $sent_at >= $delay ) {', 'if ( in_array( $state, array( OrderState::PENDING, OrderState::REMINDED ), true ) && $now - $sent_at >= $delay ) {']] },
  { target: 'core', name: 'cancelled order still answers the menu', expect: ['cancel', 'change of mind'],
    file: 'src/OrderState.php',
    edits: [['array( self::PENDING, self::REMINDED, self::NO_REPLY )', 'array( self::PENDING, self::REMINDED, self::NO_REPLY, self::CANCELLED )'],
      ['array( self::CANCELLED, self::ADDRESS_CHANGE )', 'array( self::ADDRESS_CHANGE )']] },
  { target: 'core', name: 'help message sent every time', expect: ['free text and media'],
    file: 'src/StateMachine.php',
    edits: [['return new Transition( $state, $state, $help_sent ? array(', 'return new Transition( $state, $state, false ? array(']] },
  { target: 'core', name: 'second 1 asks for the slot again', expect: ['same answer twice'],
    file: 'src/StateMachine.php',
    edits: [["			if ( ReplyParser::CONFIRM === $choice ) {\n				return new Transition( $state, $state );\n			}\n			$slot", '			$slot']] },
  // ---- wp-plugin: the new buyer cases ----
  // The legacy (posts) order store ignores meta_query: the phone lookup then matches any buyer's order.
  { target: 'wordpress', name: 'phone lookup uses meta_query (ignored by the legacy order store)', expect: ['no open order'],
    file: 'includes/class-order-flow.php',
    edits: [["'meta_key'   => self::META_PHONE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key\n\t\t\t\t'meta_value' => $phone, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value",
      "'meta_query' => array( array( 'key' => self::META_PHONE, 'value' => $phone ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query"]] },
  { target: 'wordpress', name: 'change of mind does not e-mail the seller', expect: ['change of mind'],
    file: 'includes/class-order-flow.php',
    edits: [['					$this->notify_seller_cancel( $order, $phone );', '']] },
  { target: 'wordpress', name: 'forward e-mails ignore the 1-hour gap', expect: ['forward e-mails batched'],
    file: 'includes/class-order-flow.php',
    edits: [['if ( ! $pending || ( $last && $now - $last < self::FORWARD_MAIL_GAP ) ) {', 'if ( ! $pending ) {']] },
  { target: 'wordpress', name: 'slot re-ask not remembered', expect: ['invalid slot answer'],
    file: 'includes/class-order-flow.php',
    edits: [['					$order->update_meta_data( self::META_REASKED, 1 );', '']] },
  // ---- sheets ----
  // A repeated "1" or slot reply is a no-op by rule; a repeated free-text message is not (help + forward).
  { target: 'sheets', name: 'cache dedupe removed', expect: ['duplicate webhook'],
    file: 'gas/Main.js',
    edits: [["if (m.id && cache.get('msg_' + m.id)) return;", '']] },
  { target: 'sheets', name: 'reminder repeats', expect: ['no reply + reminder'],
    file: 'lib/state.js',
    edits: [['if (type === EVENT.REMIND && status === STATUS.SENT) {', 'if (type === EVENT.REMIND) {'],
      ["if (!order || order.status !== STATUS.SENT || !order.sentAt || order.shipped) return false;", "if (!order || (order.status !== STATUS.SENT && order.status !== STATUS.REMINDED) || !order.sentAt || order.shipped) return false;"]] },
  { target: 'sheets', name: 'Arabic أ (alef with hamza) not accepted', expect: ['same answer twice', 'no reply + reminder'],
    file: 'lib/reply.js',
    edits: [['/^[aAأاإآ]$/', '/^[aAاإآ]$/']] },
  { target: 'sheets', name: 'free text not forwarded', expect: ['free text and media', 'invalid slot answer', 'duplicate webhook', 'forward e-mails batched'],
    file: 'gas/Main.js',
    edits: [["    appendNote(sheet, order, 'WhatsApp: ' + text);\n    logMessage(order, text, '');\n    r = flushForwards(cfg, sheet, new Date(), order.row);", '']] },
  { target: 'sheets', name: '2 after the slot step does not cancel', expect: ['change of mind'],
    file: 'lib/state.js',
    edits: [['if (menu === CHOICE.CANCEL) return result(STATUS.CANCELLED, [ACTION.NOTIFY_SELLER_CANCEL]);', '']] },
  { target: 'sheets', name: 'forward e-mails ignore the 1-hour gap', expect: ['forward e-mails batched'],
    file: 'lib/forward.js',
    edits: [['return r.indexes.length && end - r.lastMailed >= FORWARD_MAIL_GAP_MS;', 'return r.indexes.length > 0;']] },
  { target: 'sheets', name: 'shipped row still takes replies', expect: ['shipped row is closed'],
    file: 'gas/Sheet.js',
    edits: [["if (orders[i].waId === waId && !orders[i].shipped && isAwaitingReply(orders[i].status)) return orders[i];", "if (orders[i].waId === waId && isAwaitingReply(orders[i].status)) return orders[i];"]] },
  { target: 'sheets', name: 'doGet answers JSON', expect: ['GET verification'],
    file: 'gas/Main.js',
    edits: [['createTextOutput(v.body).setMimeType(ContentService.MimeType.TEXT)', 'createTextOutput(JSON.stringify(v.body)).setMimeType(ContentService.MimeType.JSON)']] },
];

// Copy the source tree a target loads, then return { dir, env } pointing the adapter at it.
function prepare(m, dir) {
  if (m.target === 'sheets') {
    for (const sub of ['lib', 'gas']) fs.cpSync(path.join(ROOT, 'sheets', sub), path.join(dir, sub), { recursive: true });
    fs.copyFileSync(path.join(ROOT, 'sheets', 'build.js'), path.join(dir, 'build.js'));
    return { base: dir, env: { E2E_SHEETS_DIR: dir } };
  }
  if (m.target === 'core') {
    fs.cpSync(path.join(ROOT, 'core', 'src'), path.join(dir, 'src'), { recursive: true });
    fs.copyFileSync(path.join(ROOT, 'core', 'autoload.php'), path.join(dir, 'autoload.php'));
    return { base: dir, env: { E2E_CORE_DIR: dir } };
  }
  // wp-plugin, bundled with /core like wp-plugin/build.sh does.
  const plugin = path.join(dir, 'takeed-cod-order-confirmation');
  fs.cpSync(path.join(ROOT, 'wp-plugin', 'takeed-cod-order-confirmation'), plugin, { recursive: true });
  fs.cpSync(path.join(ROOT, 'core', 'src'), path.join(plugin, 'includes', 'core', 'src'), { recursive: true });
  fs.copyFileSync(path.join(ROOT, 'core', 'autoload.php'), path.join(plugin, 'includes', 'core', 'autoload.php'));
  return { base: plugin, env: { E2E_WP_PLUGIN_DIR: plugin } };
}

const ADAPTERS = {
  sheets: () => require('./adapters/sheets').create(),
  core: () => require('./adapters/php').create('core'),
  wordpress: () => require('./adapters/php').create('wordpress'),
};

(async () => {
  fs.rmSync(OUT, { recursive: true, force: true });
  let bad = 0;
  for (const [i, m] of MUTANTS.entries()) {
    const dir = path.join(OUT, String(i));
    const { base, env } = prepare(m, dir);
    const file = path.join(base, m.file);
    let src = fs.readFileSync(file, 'utf8');
    for (const [from, to] of m.edits) {
      if (!src.includes(from)) throw new Error(`mutant "${m.name}": pattern not found in ${m.file}: ${from}`);
      src = src.split(from).join(to);
    }
    fs.writeFileSync(file, src);

    const saved = {};
    for (const [k, v] of Object.entries(env)) { saved[k] = process.env[k]; process.env[k] = v; }
    const results = await runTarget(ADAPTERS[m.target], { log: () => {} });
    for (const k of Object.keys(env)) { if (saved[k] === undefined) delete process.env[k]; else process.env[k] = saved[k]; }

    const failed = results.filter((r) => r.status === 'fail').map((r) => r.scenario);
    const ok = m.expect.every((s) => failed.includes(s)) && failed.every((s) => m.expect.includes(s) || (m.maybe || []).includes(s));
    if (!ok) bad++;
    console.log(`${ok ? '✔' : '✘'} [${m.target}] ${m.name}: failed [${failed.join(', ')}]${ok ? '' : ` — expected [${m.expect.join(', ')}]`}`);
    const caught = results.find((r) => r.status === 'fail' && m.expect.includes(r.scenario));
    if (caught) console.log(`    "${caught.scenario}": ${caught.error.split('\n')[0].slice(0, 160)}`);
  }
  fs.rmSync(OUT, { recursive: true, force: true });
  console.log(`\n${MUTANTS.length - bad}/${MUTANTS.length} mutants caught as expected`);
  process.exit(bad ? 1 : 0);
})();
