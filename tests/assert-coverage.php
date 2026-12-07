<?php

$report = simplexml_load_file(dirname(__DIR__) . '/tmp/coverage/clover.xml');
if ($report === false) {
    throw new RuntimeException('Run composer test:coverage before checking coverage.');
}

foreach ([
    '/src/Laravel/DiscoveryController.php',
    '/src/Services/IssuedByGetter.php',
    '/src/Repositories/IdentityRepository.php',
] as $suffix) {
    $files = $report->xpath('//file[substring(@name, string-length(@name) - ' . (strlen($suffix) - 1) . ') = "' . $suffix . '"]');
    if (count($files) !== 1) {
        throw new RuntimeException('Coverage report does not contain ' . $suffix);
    }

    $metrics = $files[0]->metrics;
    if ((int) $metrics['statements'] === 0 || (int) $metrics['coveredstatements'] !== (int) $metrics['statements']) {
        throw new RuntimeException('Expected 100% line coverage for ' . $suffix);
    }
    echo 'PASS 100% line coverage: ' . $suffix . PHP_EOL;
}
