<?php

declare(strict_types=1);

require __DIR__.'/DoorbellTest.php';
require __DIR__.'/SkillsTest.php';
require __DIR__.'/WakeGuardTest.php';
require __DIR__.'/DoorbellBoundsTest.php';

$failed = 0;
foreach ([
    'hook and stream' => testDoorbell(...),
    'orchestrator restart cache' => testCachedOrchestrator(...),
    'skills scan limits' => testSkillScanLimits(...),
    'skills scan worker' => testSkillScanWorker(...),
    'answer bounds' => testDoorbellBounds(...),
    'wake guards' => testWakeGuard(...),
    'user units' => testInstall(...),
    'unsafe configuration' => testUnsafeConfig(...),
] as $name => $test) {
    try {
        $test();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        ++$failed;
        fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n".(getenv("TRACE") ? $error->getTraceAsString()."\n" : ""));
    }
}
exit($failed === 0 ? 0 : 1);
