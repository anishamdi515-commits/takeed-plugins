<?php
/**
 * Harness clock for the plugin: its unqualified time() calls resolve to this namespaced function
 * first (PHP namespace fallback), so the plugin and the cron hooks share the e2e clock offset.
 */

namespace CodConfirm\WP;

function time() {
	return \e2e_now();
}
