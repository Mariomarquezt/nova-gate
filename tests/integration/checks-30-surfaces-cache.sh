# shellcheck shell=bash
# Nova Gate integration checks: every named Novamira surface over real HTTP (sr1015-t4-03-08),
# and the gate with a persistent object cache switched on (sr1015-t4-03-09). Both close the
# remaining test gaps of fx-30 except real-Novamira parity (no real Novamira copy in this suite).
#
# Sourced by tests/integration/run.sh near its end; uses its helpers (check, req, mcp, wpq, …).
# Starts and ends with no key, no NOVA_GATE_KEY_HASH constant, an empty tries table, the early
# load order, the stored switch at 0 and NO object-cache.php drop-in.

sc_no_keys() {
    wpq config delete NOVA_GATE_KEY_HASH >/dev/null 2>&1
    sleep 3 # PHP opcache re-reads a changed wp-config.php only after ~2 s (revalidate_freq)
    wpq option delete nova_gate_keys >/dev/null 2>&1
    wpq option delete nova_gate_key_hash >/dev/null 2>&1
    wpq option delete nova_gate_open_until >/dev/null 2>&1
    wpq option delete nova_gate_last_open >/dev/null 2>&1
    wpq option delete nova_gate_test_late >/dev/null 2>&1
    clear_tries
}
sc_body() { printf '%s' '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'; }
sc_surface() { # name path-after-/wp-json [curl args]  -> CODE, $TMP/name.body, $TMP/name.head
    local name="$1" path="$2"
    shift 2
    req "$name" POST "$BASE/wp-json$path" -H "Content-Type: application/json" -d "$(sc_body)" "$@"
}
# The real (unfiltered) value of Novamira's switch in the shared object cache. WordPress boots
# WITHOUT Nova Gate for this read, so the read itself cannot heal anything.
sc_raw_eval() { wpq eval "$1" --skip-plugins=nova-gate | tail -1; } # PHP code, Nova Gate not loaded
sc_cached_switch() {
    sc_raw_eval '$a = wp_cache_get("alloptions", "options"); echo is_array($a) ? (string) ($a["novamira_ai_abilities_enabled"] ?? "<absent>") : "<no alloptions>";'
}
sc_cached_domain() {
    sc_raw_eval '$a = wp_cache_get("alloptions", "options"); echo is_array($a) ? (string) ($a["novamira_ai_abilities_domain"] ?? "<absent>") : "<no alloptions>";'
}
sc_ext_cache() { wpq eval 'echo wp_using_ext_object_cache() ? "on" : "off";' | tail -1; }

sc_no_keys
db_set_enabled_raw 0 >/dev/null
sql "DELETE FROM wp_options WHERE option_name='novamira_ai_abilities_domain'" >/dev/null

# ------------------------------------------------------------------------------ sr1015-t4-03-08
# Surfaces the gate treats as Novamira (includes/class-gate.php LINK_ROUTE_PATTERN, and the
# late-load guard pattern in includes/hooks.php guard_late_routes):
#   one-time links  /novamira/v1/upload, /novamira/v1/admin-access[/<nonce>] (+ trailing /),
#                   case-sensitive: an upper-case link path is NOT a link route;
#   late guard      /novamira and below, /mcp/novamira<anything>, /mcp/novamira/<subroute>,
#                   /mcp/mcp-adapter-default-server[/...], /wp-abilities/v1/abilities/novamira[/...],
#                   case-insensitive;
#   every form also arrives as ?rest_route=<route> on index.php (Gate::resolve_route).
# WordPress dispatches REST routes case-insensitively, so the upper-case forms reach a handler.
# The double already had /mcp/novamira and the /novamira/v1 routes; it now also has one
# test-only route for each other form (tests/fixtures/novamira/novamira.php).
echo '== sr1015-t4-03-08 every named Novamira surface over real HTTP'
check "sr1015-t4-03-08 setup: a key is added" "0" "$(wpx nova-gate key add sc-surfaces --porcelain)"
SC_KEY="$(tr -d '[:space:]' < "$TMP/wpx.out")"
check "sr1015-t4-03-08 setup: the key is 64 hex" "yes" "$(printf '%s' "$SC_KEY" | grep -q '^[a-f0-9]\{64\}$' && echo yes || echo no)"
check "sr1015-t4-03-08 setup: stored switch is 0" "0" "$(db_enabled)"

# name|path|fixture answer
SC_SURFACES=(
    "alias|/mcp/novamira-fixture-alias|mcp-alias"
    "sub|/mcp/novamira/fixture-sub|mcp-subroute"
    "default|/mcp/mcp-adapter-default-server|mcp-default-server"
    "ability|/wp-abilities/v1/abilities/novamira/fixture-ability/run|wp-ability-run"
    "alias-uc|/MCP/NOVAMIRA-FIXTURE-ALIAS|mcp-alias"
    "ability-uc|/WP-ABILITIES/v1/abilities/NOVAMIRA/fixture-ability/run|wp-ability-run"
)

# Early load order (the normal one): Nova Gate filters the switch Novamira reads.
for SC_ROW in "${SC_SURFACES[@]}"; do
    IFS='|' read -r SC_N SC_PATH SC_FIX <<< "$SC_ROW"
    sc_surface "sc-$SC_N-nokey" "$SC_PATH"
    check_http_not200 "sr1015-t4-03-08 $SC_PATH without a key is not 200" "$CODE"
    check_gate_not_open "sr1015-t4-03-08 $SC_PATH without a key: the gate stayed closed" "sc-$SC_N-nokey"
    check_http_not_contains "sr1015-t4-03-08 $SC_PATH without a key: the double did not answer" "\"fixture\":\"$SC_FIX\"" "$TMP/sc-$SC_N-nokey.body" "$CODE"
    sc_surface "sc-$SC_N-key" "$SC_PATH" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-08 $SC_PATH with the right key -> 200" "200" "$CODE"
    check "sr1015-t4-03-08 $SC_PATH with the right key: answered by the double" "$SC_FIX" "$(json_get "$TMP/sc-$SC_N-key.body" fixture)"
done

# The ?rest_route= form of a new surface, on index.php (plain permalinks).
req sc-qs-nokey POST "$BASE/index.php?rest_route=/mcp/mcp-adapter-default-server" -H "Content-Type: application/json" -d "$(sc_body)"
check_http_not200 "sr1015-t4-03-08 index.php?rest_route=/mcp/mcp-adapter-default-server without a key is not 200" "$CODE"
check_gate_not_open "sr1015-t4-03-08 ?rest_route= default server without a key: the gate stayed closed" sc-qs-nokey
req sc-qs-key POST "$BASE/index.php?rest_route=/mcp/mcp-adapter-default-server" -H "Content-Type: application/json" -H "X-Nova-Gate-Key: $SC_KEY" -d "$(sc_body)"
check "sr1015-t4-03-08 ?rest_route= default server with the right key: answered by the double" "200|mcp-default-server" "$CODE|$(json_get "$TMP/sc-qs-key.body" fixture)"

# One-time link routes are matched case-sensitively; WordPress still dispatches the upper-case
# path to upload, so without a key it must be locked, not opened as a link.
req sc-upload-uc POST "$BASE/wp-json/NOVAMIRA/V1/UPLOAD"
check_http_not200 "sr1015-t4-03-08 upper-case /NOVAMIRA/V1/UPLOAD without a key is not 200 (not a link route)" "$CODE"
check_gate_not_open "sr1015-t4-03-08 upper-case upload path: the gate stayed closed" sc-upload-uc
req sc-upload-uc-key POST "$BASE/wp-json/NOVAMIRA/V1/UPLOAD" -H "X-Nova-Gate-Key: $SC_KEY"
check "sr1015-t4-03-08 upper-case upload path with the right key: WordPress dispatches it to upload" "200|upload" "$CODE|$(json_get "$TMP/sc-upload-uc-key.body" fixture)"
check "sr1015-t4-03-08 early surfaces: stored switch still 0" "0" "$(db_enabled)"

# Late load order: only guard_late_routes stands between the request and the double, and it
# answers 404 rest_no_route itself (the double alone would answer 403 novamira_disabled).
wpq option update nova_gate_test_late 1 >/dev/null
status sc-late
check "sr1015-t4-03-08 late setup: early is false" "false" "$(json_get "$TMP/sc-late.body" early)"
for SC_ROW in "${SC_SURFACES[@]}"; do
    IFS='|' read -r SC_N SC_PATH SC_FIX <<< "$SC_ROW"
    sc_surface "sc-late-$SC_N-nokey" "$SC_PATH"
    check "sr1015-t4-03-08 late: $SC_PATH without a key refused by the late-load guard" "404|rest_no_route" "$CODE|$(json_get "$TMP/sc-late-$SC_N-nokey.body" code)"
    check_gate_not_open "sr1015-t4-03-08 late: $SC_PATH without a key: the gate stayed closed" "sc-late-$SC_N-nokey"
    sc_surface "sc-late-$SC_N-key" "$SC_PATH" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-08 late: $SC_PATH with the right key: answered by the double" "200|$SC_FIX" "$CODE|$(json_get "$TMP/sc-late-$SC_N-key.body" fixture)"
done
req sc-late-qs POST "$BASE/index.php?rest_route=/mcp/mcp-adapter-default-server" -H "Content-Type: application/json" -d "$(sc_body)"
check "sr1015-t4-03-08 late: ?rest_route= default server without a key refused by the late-load guard" "404|rest_no_route" "$CODE|$(json_get "$TMP/sc-late-qs.body" code)"
wpq option delete nova_gate_test_late >/dev/null
status sc-early
check "sr1015-t4-03-08 back to the early load order" "true" "$(json_get "$TMP/sc-early.body" early)"
check "sr1015-t4-03-08 late surfaces: stored switch still 0" "0" "$(db_enabled)"
clear_tries

# ------------------------------------------------------------------------------ sr1015-t4-03-09
# tests/fixtures/object-cache/object-cache.php is copied to wp-content/object-cache.php for this
# section only: a persistent object cache shared by the web server and WP-CLI (files under
# wp-content/cache/nova-test-oc/). Every write below goes through WordPress unless it says "raw".
echo '== sr1015-t4-03-09 the gate with a persistent object cache (test-only drop-in)'
SC_OC_B64="$(base64 -w0 < tests/fixtures/object-cache/object-cache.php)"
SC_OC_RM='$d = WP_CONTENT_DIR . "/cache/nova-test-oc"; if (is_dir($d)) { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); } @rmdir($d); }'

sc_cache_checks() {
    SC_CACHE_PARENT="$(wpq eval 'echo is_dir(WP_CONTENT_DIR . "/cache") ? "present" : "absent";' | tail -1)"
    wpq eval "$SC_OC_RM echo 'clean';" >/dev/null
    check "sr1015-t4-03-09 drop-in written into wp-content" "oc-ok" "$(wpq eval "echo file_put_contents(WP_CONTENT_DIR . '/object-cache.php', base64_decode('$SC_OC_B64')) ? 'oc-ok' : 'oc-fail';" | tail -1)"
    wpq cache flush >/dev/null 2>&1
    check "sr1015-t4-03-09 WP-CLI uses the persistent cache" "on" "$(sc_ext_cache)"
    status sc-oc-web
    check "sr1015-t4-03-09 a web request works with the drop-in" "200" "$CODE"
    check "sr1015-t4-03-09 the web server loaded the drop-in" "yes" "$(wpq eval 'echo file_exists(NOVA_TEST_OC_DIR . "/web-seen") ? "yes" : "no";' | tail -1)"
    # Positive control: a value only in the shared cache (not in the database) reaches a web
    # request. Without this, every check below would also pass with a per-request cache.
    check "sr1015-t4-03-09 setup: a cache-only site name is stored" "nova-oc-probe" "$(sc_raw_eval '$a = wp_load_alloptions(); $a["blogname"] = "nova-oc-probe"; wp_cache_set("alloptions", $a, "options"); $b = wp_cache_get("alloptions", "options", true); echo (string) ($b["blogname"] ?? "<absent>");')"
    req sc-oc-index GET "$BASE/wp-json/"
    check "sr1015-t4-03-09 the web request reads the shared cache (cache-only site name)" "nova-oc-probe" "$(json_get "$TMP/sc-oc-index.body" name)"
    wpq cache flush >/dev/null 2>&1
    req sc-oc-index2 GET "$BASE/wp-json/"
    check_http_not_contains "sr1015-t4-03-09 after a flush the site name comes from the database again" "nova-oc-probe" "$TMP/sc-oc-index2.body" "$CODE"

    # (1) Guards includes/class-gate.php `if ($open_until > $now) {`: a stale open state must
    # not keep the gate open once open_until has passed.
    wpq nova-gate open >/dev/null 2>&1
    mcp sc-oc-m1a
    check "sr1015-t4-03-09 (1) setup: manual open -> keyless MCP 200 through the cache" "200" "$CODE"
    wpq option update nova_gate_open_until 1 >/dev/null
    mcp sc-oc-m1b
    check "sr1015-t4-03-09 (1) open_until passed: keyless MCP refused" "404|rest_no_route" "$CODE|$(json_get "$TMP/sc-oc-m1b.body" code)"
    check_gate_not_open "sr1015-t4-03-09 (1) open_until passed: the gate stayed closed" sc-oc-m1b
    mcp sc-oc-m1c -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (1) the key still opens" "200" "$CODE"
    wpq option delete nova_gate_open_until >/dev/null 2>&1

    # (2) Guards includes/hooks.php lock_now() `delete_option(OPTION_OPEN_UNTIL);`: a manual
    # lock through the double's toggle locks the very next request.
    login "$ADMIN_USER" "$ADMIN_PASS" "$TMP/sc.cookies"
    req sc-oc-tn GET "$BASE/wp-admin/admin-post.php?action=nova_gate_test_nonce" -b "$TMP/sc.cookies"
    SC_TOGGLE="$(tr -d '[:space:]' < "$TMP/sc-oc-tn.body")"
    check "sr1015-t4-03-09 (2) setup: toggle nonce for the cookie session" "yes" "$([ -n "$SC_TOGGLE" ] && echo yes || echo no)"
    req sc-oc-on GET "$BASE/wp-admin/admin-post.php?action=novamira_toggle_ai_abilities&novamira_target=on&_wpnonce=$SC_TOGGLE" -b "$TMP/sc.cookies"
    check "sr1015-t4-03-09 (2) setup: toggle on redirects" "302" "$CODE"
    mcp sc-oc-m2a
    check "sr1015-t4-03-09 (2) setup: open -> keyless MCP 200" "200" "$CODE"
    req sc-oc-off GET "$BASE/wp-admin/admin-post.php?action=novamira_toggle_ai_abilities&novamira_target=off&_wpnonce=$SC_TOGGLE" -b "$TMP/sc.cookies"
    check "sr1015-t4-03-09 (2) toggle off redirects" "302" "$CODE"
    mcp sc-oc-m2b
    check "sr1015-t4-03-09 (2) manual lock: the next keyless MCP is refused" "404|rest_no_route" "$CODE|$(json_get "$TMP/sc-oc-m2b.body" code)"
    check_gate_not_open "sr1015-t4-03-09 (2) manual lock: the gate stayed closed" sc-oc-m2b
    check "sr1015-t4-03-09 (2) open_until is gone" "no" "$(opt_exists nova_gate_open_until)"
    check "sr1015-t4-03-09 (2) stored switch still 0" "0" "$(db_enabled)"

    # (3) Guards includes/hooks.php self_heal() `force_switch_off();`: the switch is on in the
    # database AND in the shared cache (written past Nova Gate); the next keyless request is
    # denied and both copies are repaired.
    check "sr1015-t4-03-09 (3) setup: switch 1 written past Nova Gate, cached as 1" "1" "$(sc_raw_eval 'update_option("novamira_ai_abilities_enabled", "1"); update_option("novamira_ai_abilities_domain", (string) wp_parse_url(home_url(), PHP_URL_HOST)); $a = wp_cache_get("alloptions", "options", true); echo is_array($a) ? (string) ($a["novamira_ai_abilities_enabled"] ?? "<absent>") : "<no alloptions>";')"
    check "sr1015-t4-03-09 (3) setup: switch 1 in the database" "1" "$(db_enabled)"
    mcp sc-oc-m3
    check "sr1015-t4-03-09 (3) primed switch: keyless MCP refused" "404|rest_no_route" "$CODE|$(json_get "$TMP/sc-oc-m3.body" code)"
    check_gate_not_open "sr1015-t4-03-09 (3) primed switch: the gate stayed closed" sc-oc-m3
    check "sr1015-t4-03-09 (3) the database switch is repaired to 0" "0" "$(db_enabled)"
    check "sr1015-t4-03-09 (3) the domain row is deleted" "0" "$(db_domain_rows)"
    check "sr1015-t4-03-09 (3) the cached switch is repaired to 0" "0" "$(sc_cached_switch)"
    # (3b) Only the cache says on (a stale cache: switch 1 and the domain; the database says 0,
    # no domain row). Guards includes/hooks.php filter_enabled_read()
    # `return Gate::is_open($state) ? '1' : '0';`: a locked request reads 0, whatever the cache holds.
    check "sr1015-t4-03-09 (3b) setup: cache-only switch 1 and domain, no domain row in the database" "1|1|0" "$(sc_raw_eval '$a = wp_load_alloptions(); $a["novamira_ai_abilities_enabled"] = "1"; $a["novamira_ai_abilities_domain"] = (string) wp_parse_url(home_url(), PHP_URL_HOST); wp_cache_set("alloptions", $a, "options"); $b = wp_cache_get("alloptions", "options", true); echo (string) ($b["novamira_ai_abilities_enabled"] ?? "<absent>"), "|", isset($b["novamira_ai_abilities_domain"]) ? "1" : "0";')|$(db_domain_rows | tr -d '[:space:]')"
    mcp sc-oc-m3b
    check "sr1015-t4-03-09 (3b) stale cached switch: keyless MCP refused" "404|rest_no_route" "$CODE|$(json_get "$TMP/sc-oc-m3b.body" code)"
    check_gate_not_open "sr1015-t4-03-09 (3b) stale cached switch: the gate stayed closed" sc-oc-m3b
    check "sr1015-t4-03-09 (3b) database switch still 0" "0" "$(db_enabled)"
    # v2-c1: update_option() changes no row here, so it returns before its cache write. Guards
    # includes/hooks.php force_switch_off() `forget_switch_cache();`: self-heal also leaves the
    # cache saying 0, so a stale 1 cannot reach Novamira once the gate is inactive.
    check "v2-c1 (3b) self-heal repairs the cache-only switch to 0" "0" "$(sc_cached_switch)"
    check "v2-c1 (3b) self-heal removes the cache-only domain" "<absent>" "$(sc_cached_domain)"
    wpq cache flush >/dev/null 2>&1

    # (4) Wrong tries with the cache on. Guards includes/hooks.php judge_key_header()
    # `update_option(OPTION_TRIES, Limiter::record($table, $id, $now, $max), true);`.
    check "sr1015-t4-03-09 (4) setup: unblock exits 0" "0" "$(wpx nova-gate unblock)"
    ten_wrong sc-oc-w "10.30.9.1" "$SC_KEY"
    mcp sc-oc-w-right -H "X-Test-IP: 10.30.9.1" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (4) 10 wrong keys: the right key is refused" "404" "$CODE"
    status sc-oc-s4 -H "X-Test-IP: 10.30.9.1" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (4) 10 wrong keys: the address is blocked" "blocked" "$(json_get "$TMP/sc-oc-s4.body" key_header)"
    # (4a) The block is hidden from the cache only (the database still holds it). Guards
    # includes/hooks.php judge_key_header() `if (Limiter::is_blocked($fresh, $id, $now)) {`
    # after `$fresh = db_option(OPTION_TRIES);`: a stale cache must not hide a block.
    check "sr1015-t4-03-09 (4a) setup: tries hidden from the cache" "hidden" "$(sc_raw_eval '$a = wp_load_alloptions(); unset($a["nova_gate_tries"]); wp_cache_set("alloptions", $a, "options"); wp_cache_delete("nova_gate_tries", "options"); $b = wp_cache_get("alloptions", "options", true); echo isset($b["nova_gate_tries"]) ? "still-cached" : "hidden";')"
    check "sr1015-t4-03-09 (4a) setup: the database still holds the tries row" "1" "$(sql "SELECT COUNT(*) FROM wp_options WHERE option_name='nova_gate_tries'")"
    status sc-oc-s4a -H "X-Test-IP: 10.30.9.1" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (4a) stale cache: the address is still blocked" "blocked" "$(json_get "$TMP/sc-oc-s4a.body" key_header)"
    mcp sc-oc-m4a -H "X-Test-IP: 10.30.9.1" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (4a) stale cache: the right key is still refused" "404" "$CODE"
    check_gate_not_open "sr1015-t4-03-09 (4a) stale cache: the gate stayed closed" sc-oc-m4a
    # (4b) A stale cache halfway through must not reset the count. Guards includes/hooks.php
    # judge_key_header() `$fresh = fresh_option(OPTION_TRIES);` (the write path reads past the cache).
    check "sr1015-t4-03-09 (4b) setup: unblock exits 0" "0" "$(wpx nova-gate unblock)"
    for SC_I in 1 2 3 4 5; do mcp "sc-oc-v$SC_I" -H "X-Test-IP: 10.30.9.2" -H "X-Nova-Gate-Key: $(wrong_key "$SC_KEY")"; done
    check "sr1015-t4-03-09 (4b) setup: tries hidden from the cache after 5 wrong keys" "hidden" "$(sc_raw_eval '$a = wp_load_alloptions(); unset($a["nova_gate_tries"]); wp_cache_set("alloptions", $a, "options"); wp_cache_delete("nova_gate_tries", "options"); $b = wp_cache_get("alloptions", "options", true); echo isset($b["nova_gate_tries"]) ? "still-cached" : "hidden";')"
    for SC_I in 6 7 8 9 10; do mcp "sc-oc-v$SC_I" -H "X-Test-IP: 10.30.9.2" -H "X-Nova-Gate-Key: $(wrong_key "$SC_KEY")"; done
    status sc-oc-s4b -H "X-Test-IP: 10.30.9.2" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (4b) 5 + 5 wrong keys across a stale cache: blocked" "blocked" "$(json_get "$TMP/sc-oc-s4b.body" key_header)"
    check "sr1015-t4-03-09 (4b) the stored count is 10" "10" "$(tries_sum_n)"
    # (4c) Guards includes/keys.php clear_blocks() `delete_option(OPTION_TRIES);`: once the
    # table is cleared, no stale cached try keeps the right key out.
    check "sr1015-t4-03-09 (4c) unblock exits 0" "0" "$(wpx nova-gate unblock)"
    mcp sc-oc-m4c -H "X-Test-IP: 10.30.9.2" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (4c) tries cleared: the right key opens" "200|mcp" "$CODE|$(json_get "$TMP/sc-oc-m4c.body" fixture)"
    status sc-oc-s4c -H "X-Test-IP: 10.30.9.1" -H "X-Nova-Gate-Key: $SC_KEY"
    check "sr1015-t4-03-09 (4c) tries cleared: the first address is accepted again" "ok" "$(json_get "$TMP/sc-oc-s4c.body" key_header)"

    # Cleanup: through WordPress while the cache is on, then remove the drop-in and its store.
    # (1) and (2) opened the gate by hand, which also wrote nova_gate_last_open (fx-30).
    clear_tries
    wpq option delete nova_gate_open_until >/dev/null 2>&1
    wpq option delete nova_gate_last_open >/dev/null 2>&1
    check "sr1015-t4-03-09 cleanup: nova_gate_last_open is gone" "no" "$(opt_exists nova_gate_last_open)"
    wpq cache flush >/dev/null 2>&1
    check "sr1015-t4-03-09 cleanup: drop-in removed" "oc-removed" "$(wpq eval '@unlink(WP_CONTENT_DIR . "/object-cache.php"); echo file_exists(WP_CONTENT_DIR . "/object-cache.php") ? "oc-left" : "oc-removed";' | tail -1)"
    # A new process, without the drop-in, removes the store, so nothing writes to it afterwards.
    if [ "$SC_CACHE_PARENT" = absent ]; then
        check "sr1015-t4-03-09 cleanup: cache store removed" "store-gone" "$(wpq eval "$SC_OC_RM @rmdir(WP_CONTENT_DIR . '/cache'); echo file_exists(WP_CONTENT_DIR . '/cache/nova-test-oc') ? 'store-left' : 'store-gone';" | tail -1)"
    else
        check "sr1015-t4-03-09 cleanup: cache store removed" "store-gone" "$(wpq eval "$SC_OC_RM echo file_exists(WP_CONTENT_DIR . '/cache/nova-test-oc') ? 'store-left' : 'store-gone';" | tail -1)"
    fi
    check "sr1015-t4-03-09 cleanup: WordPress is back on the per-request cache" "off" "$(sc_ext_cache)"
}

SC_OC_BEFORE="$(wpq eval 'echo file_exists(WP_CONTENT_DIR . "/object-cache.php") ? "present" : "absent";' | tail -1)"
check "sr1015-t4-03-09 setup: no object-cache.php drop-in before this section" "absent" "$SC_OC_BEFORE"
if [ "$SC_OC_BEFORE" = absent ]; then
    sc_cache_checks
fi

wpq eval 'echo file_exists(WP_CONTENT_DIR . "/debug.log") ? file_get_contents(WP_CONTENT_DIR . "/debug.log") : "";' > "$TMP/sc-debug.log"
check_not_contains "sr1015 debug.log free of this file's key" "$SC_KEY" "$TMP/sc-debug.log"
check_not_contains "sr1015-t4-03-09 debug.log has no notice from the test drop-in" "object-cache.php" "$TMP/sc-debug.log"

sc_no_keys
db_set_enabled_raw 0 >/dev/null
sql "DELETE FROM wp_options WHERE option_name='novamira_ai_abilities_domain'" >/dev/null
check "sr1015 section ends with no key, no last open and no drop-in" "no|no|no|absent" "$(opt_exists nova_gate_keys)|$(opt_exists nova_gate_key_hash)|$(opt_exists nova_gate_last_open)|$(wpq eval 'echo file_exists(WP_CONTENT_DIR . "/object-cache.php") ? "present" : "absent";' | tail -1)"
