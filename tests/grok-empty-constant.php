<?php
/** Empty configuration constants must not disable dashboard credential editing. */
define( 'ONX_ASK_GROK_API_KEY', '   ' );
require __DIR__ . '/advertisement.php';
$input = $settings->all();
$input['grok_api_key'] = 'xai-dashboard-example-1234';
$settings->update( $settings->sanitize( $input ) );
check( ! $settings->key_is_constant( 'grok' ), 'Empty constants do not lock the dashboard key field.' );
check( 'xai-dashboard-example-1234' === $settings->api_key( 'grok' ), 'Empty constants correctly fall back to the dashboard key.' );
echo 'Empty-constant checks passed.' . PHP_EOL;
