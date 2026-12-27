#!/usr/local/bin/php
<?php
// Rotate even when automatic recovery is disabled.
require_once __DIR__ . '/xray-rotate.php';
xray_rotate_logs();
// Administrative Stop and component recovery are serialized by the controller.
$ctrl=__DIR__.'/xray-service-control.php';
exec('/usr/local/bin/php '.escapeshellarg($ctrl).' watchdog 2>&1',$out,$rc);
$output=trim(implode("\n",$out));
if ($rc !== 0 || ($output !== '' && $output !== 'OK')) {
    error_log('Xray watchdog reported a problem; inspect the per-instance logs');
}
exit($rc);
