<?php

use Symfony\Component\Yaml\Yaml;

test('deployment paths never automatically seed sample question bank content', function () {
    $root = dirname(__DIR__, 2);
    foreach (['deploy.sh', 'restart-app.sh', '.github/workflows/deploy.yml'] as $path) {
        expect(file_get_contents($root.'/'.$path))->not->toContain('php artisan db:seed');
    }
});

test('development workers listen to AI and document queues with a safe timeout', function () {
    $composer = json_decode(file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach (['dev', 'dev:ssr'] as $script) {
        $command = implode(' ', $composer['scripts'][$script]);
        expect($command)->toContain('--queue=ai,default')->toContain('--tries=3')->toContain('--timeout=1800');
    }
});

test('production deployment gates include application frontend and type checks', function () {
    $workflow = file_get_contents(dirname(__DIR__, 2).'/.github/workflows/deploy.yml');
    expect($workflow)->toContain('needs: quality-assurance')
        ->toContain('php artisan test --compact')
        ->toContain('node --test tests/Frontend/*.test.ts')
        ->toContain('npx vue-tsc --noEmit');
});

test('CI installs the real PDF extractor before running application tests', function () {
    $workflow = file_get_contents(dirname(__DIR__, 2).'/.github/workflows/deploy.yml');

    expect($workflow)->toContain('sudo apt-get install -y poppler-utils')
        ->toContain('test -x /usr/bin/pdftotext');

    expect(strpos($workflow, 'sudo apt-get install -y poppler-utils'))
        ->toBeLessThan(strpos($workflow, 'php artisan test --compact'));
});

test('GitHub workflows use actions with a supported JavaScript runtime', function (string $file) {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2).'/.github/workflows/'.$file);
    $minimumMajors = ['actions/checkout' => 5, 'actions/setup-node' => 5, 'actions/cache' => 5];

    foreach ($workflow['jobs'] as $job) {
        foreach ($job['steps'] ?? [] as $step) {
            [$action, $version] = array_pad(explode('@', $step['uses'] ?? '', 2), 2, '');
            if (! isset($minimumMajors[$action])) {
                continue;
            }

            expect(preg_match('/^v(\d+)(?:\.|$)/', $version, $matches))->toBe(1);
            expect((int) $matches[1])->toBeGreaterThanOrEqual($minimumMajors[$action]);
        }
    }
})->with(['deploy.yml', 'tests.yml', 'lint.yml']);
