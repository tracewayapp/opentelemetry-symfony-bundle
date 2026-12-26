<?php

declare(strict_types=1);

use Traceway\OpenTelemetryBundle\Doctrine\Middleware\SqlSummary;

require __DIR__.'/checkout.php';

SqlSummary::of('SELECT * FROM users', 'mysql');
$before = memory_get_usage();
for ($i = 1; $i < 256; ++$i) {
    $sql = "SELECT * FROM users WHERE notes = '".str_repeat('x', 7890).$i."'";
    SqlSummary::of($sql, 'mysql');
}
unset($sql);
$growth = memory_get_usage() - $before;
printf("SQL summary cache grew by %d live PHP bytes for 255 distinct statements.\n", $growth);
if ($growth > 512 * 1024) {
    throw new RuntimeException('The SQL summary cache retained more than 512 KiB.');
}
