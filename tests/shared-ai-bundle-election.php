<?php
/** Run once per load order with two extracted includes/shared-ai directories. No network or real credentials. */
if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
    exit("Usage: php shared-ai-bundle-election.php first/bundle second/bundle\n");
}
define('ABSPATH', __DIR__ . '/');
function add_action($hook, $callback, $priority = 10) {
    if ($hook === 'plugins_loaded') {
        $GLOBALS['bundle_test_actions'][$priority][] = $callback;
    }
}
function is_multisite() { return false; }
function get_option($name, $default = false) { return $GLOBALS['bundle_test_options'][$name] ?? $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['bundle_test_options'][$name] = $value; return true; }
function current_user_can($capability) { return $capability === 'manage_options'; }
foreach (array_slice($argv, 1) as $directory) {
    require $directory . '/bootstrap.php';
}
ksort($GLOBALS['bundle_test_actions']);
foreach ($GLOBALS['bundle_test_actions'] as $callbacks) {
    foreach ($callbacks as $callback) { $callback(); }
}
$service = acemedia_ai_connection_service();
if (!$service || !method_exists($service, 'wordpress_text')) {
    throw new RuntimeException('The current shared library did not load.');
}
$elected = realpath(dirname((new ReflectionClass($service))->getFileName()));
if (!isset($GLOBALS['acemedia_ai_bundles'][ json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/includes/shared-ai/MANIFEST.json' ), true )['version'] ][$elected])) {
    throw new RuntimeException('The shared library elected an older bundle.');
}
if (function_exists('ace_ai_connection_service')) {
    if ($service !== ace_ai_connection_service()) {
        throw new RuntimeException('The suite plugins have different service instances.');
    }
    $GLOBALS['bundle_test_options']['ace_ai_connection_v1'] = ['mode' => 'disabled'];
    if ($service->status()['status'] !== 'disabled' || true !== $service->save('disabled', '', [])
        || isset($GLOBALS['bundle_test_options']['acemedia_ai_connection_v1'])
        || empty($GLOBALS['bundle_test_options']['ace_ai_connection_v1']['updated_at'])) {
        throw new RuntimeException('An existing legacy connection did not retain its settings scope.');
    }
    $GLOBALS['bundle_test_options'] = [];
}
if (true !== $service->save('disabled', '', []) || !isset($GLOBALS['bundle_test_options']['acemedia_ai_connection_v1'])) {
    throw new RuntimeException('New settings must use the distinct shared option.');
}
echo "Shared bundle election and settings ownership passed.\n";
