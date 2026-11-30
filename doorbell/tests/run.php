<?php

declare(strict_types=1);

require __DIR__.'/DoorbellTest.php';
require __DIR__.'/WakeGuardTest.php';

$failed = 0;
foreach ([
    'hook and stream' => testDoorbell(...),
    'orchestrator restart cache' => testCachedOrchestrator(...),
    'wake guards' => testWakeGuard(...),
    'user units' => testInstall(...),
    'unsafe configuration' => testUnsafeConfig(...),
] as $name => $test) {
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        ++$failed;
        fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n");
    }
}
exit($failed === 0 ? 0 : 1);
