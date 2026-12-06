<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->directory = storage_path('framework/testing/deployment-'.Str::uuid());
    File::ensureDirectoryExists($this->directory.'/bin');
    $stub = <<<'BASH'
#!/usr/bin/env bash
set -eu
tool="$(basename "$0")"
printf '%s %s\n' "$tool" "$*" >> "$DEPLOY_TEST_LOG"
case "$tool" in
    sudo) exec "$@" ;;
    supervisorctl)
        if [[ "${DEPLOY_TEST_SUPERVISOR_ERROR:-0}" == "1" ]]; then
            echo 'unix:///run/supervisor.sock: permission denied'
            exit 1
        elif [[ "$1" == "restart" ]]; then
            if [[ "${DEPLOY_TEST_RESTART_FAIL:-0}" == "1" ]]; then exit 1; fi
            touch "$DEPLOY_TEST_DIRECTORY/restarted"
            echo 'frankenphp: started'
        elif [[ "${DEPLOY_TEST_MANAGER:-supervisor}" != "supervisor" ]]; then
            echo 'frankenphp: ERROR (no such process)'
            exit 4
        elif [[ -f "$DEPLOY_TEST_DIRECTORY/restarted" ]]; then
            state="${DEPLOY_TEST_FINAL_STATE:-RUNNING}"
            echo "frankenphp $state pid 1234, uptime 0:00:01"
            if [[ "$state" != "RUNNING" ]]; then exit 3; fi
        else
            state="${DEPLOY_TEST_INITIAL_STATE:-RUNNING}"
            echo "frankenphp $state pid 1000, uptime 2 days"
            if [[ "$state" != "RUNNING" ]]; then exit 3; fi
        fi
        ;;
    systemctl)
        if [[ "$1" == "is-active" && "${DEPLOY_TEST_SYSTEMD_FAILED:-0}" == "1" ]]; then exit 1; fi
        ;;
    curl)
        if [[ "${DEPLOY_TEST_HTTP_FAILED:-0}" != "0" ]]; then exit "$DEPLOY_TEST_HTTP_FAILED"; fi
        printf '%s' "${DEPLOY_TEST_HTTP_STATUS:-200}"
        ;;
    php) exit "${DEPLOY_TEST_QUEUE_FAILED:-0}" ;;
    sleep) ;;
    *) exit 99 ;;
esac
BASH;
    foreach (['sudo', 'supervisorctl', 'systemctl', 'curl', 'php', 'sleep'] as $name) {
        File::put($this->directory.'/bin/'.$name, $stub);
        chmod($this->directory.'/bin/'.$name, 0755);
    }
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

test('deployment restarts only the configured Supervisor web process and signals queues gracefully', function (string $state) {
    [$process, $calls] = deploymentRestart(['DEPLOY_TEST_INITIAL_STATE' => $state]);
    expect($process->isSuccessful())->toBeTrue()
        ->and($calls)->toContain('supervisorctl restart frankenphp')
        ->toContain('http://127.0.0.1:7000/login')
        ->toContain('php artisan queue:restart')
        ->not->toContain('systemctl ')->not->toContain('restart all');
    expect(strpos($calls, 'supervisorctl restart frankenphp'))->toBeLessThan(strpos($calls, 'curl '))
        ->and(strpos($calls, 'curl '))->toBeLessThan(strpos($calls, 'php artisan queue:restart'));
})->with(['RUNNING', 'STOPPED', 'FATAL']);

test('deployment falls back to systemd only when the Supervisor program is not configured', function () {
    [$process, $calls] = deploymentRestart(['DEPLOY_TEST_MANAGER' => 'systemd']);
    expect($process->isSuccessful())->toBeTrue()
        ->and($calls)->toContain('systemctl restart frankenphp')
        ->toContain('systemctl is-active --quiet frankenphp')
        ->toContain('php artisan queue:restart')
        ->not->toContain('supervisorctl restart');
});

test('a failed configured Supervisor restart cannot fall through to a misleading systemd success', function () {
    [$process, $calls] = deploymentRestart(['DEPLOY_TEST_RESTART_FAIL' => '1']);
    expect($process->isSuccessful())->toBeFalse()
        ->and($calls)->not->toContain('systemctl ')->not->toContain('curl ')->not->toContain('queue:restart');
});

test('Supervisor access failures cannot be mistaken for an unconfigured program', function () {
    [$process, $calls] = deploymentRestart(['DEPLOY_TEST_SUPERVISOR_ERROR' => '1']);
    expect($process->isSuccessful())->toBeFalse()
        ->and($calls)->not->toContain('systemctl ')->not->toContain('curl ')->not->toContain('queue:restart');
});

test('a process that exits after starting fails deployment before queue notification', function (array $environment) {
    [$process, $calls] = deploymentRestart($environment);
    expect($process->isSuccessful())->toBeFalse()
        ->and($calls)->not->toContain('curl ')->not->toContain('queue:restart');
})->with([
    'Supervisor process failed' => [['DEPLOY_TEST_FINAL_STATE' => 'BACKOFF']],
    'systemd process failed' => [['DEPLOY_TEST_MANAGER' => 'systemd', 'DEPLOY_TEST_SYSTEMD_FAILED' => '1']],
]);

test('an unhealthy HTTP response fails deployment instead of reporting the site as live', function () {
    [$process, $calls] = deploymentRestart(['DEPLOY_TEST_HTTP_FAILED' => '22']);
    expect($process->isSuccessful())->toBeFalse()
        ->and($calls)->toContain('curl ')->not->toContain('queue:restart');
});

test('unexpected redirects cannot pass the login health check', function () {
    [$process, $calls] = deploymentRestart(['DEPLOY_TEST_HTTP_STATUS' => '302']);
    expect($process->isSuccessful())->toBeFalse()
        ->and($calls)->not->toContain('queue:restart');
});

test('queue restart failure is not silently swallowed', function () {
    [$process] = deploymentRestart(['DEPLOY_TEST_QUEUE_FAILED' => '1']);
    expect($process->isSuccessful())->toBeFalse();
});

test('the HTTP health check endpoint can be configured for other server ports', function () {
    [$process, $calls] = deploymentRestart(['CBT_HEALTH_CHECK_URL' => 'http://127.0.0.1:8009/login']);
    expect($process->isSuccessful())->toBeTrue()
        ->and($calls)->toContain('http://127.0.0.1:8009/login');
});

test('both production deployment paths use the verified restart helper', function () {
    $script = File::get(base_path('deploy.sh'));
    $workflow = File::get(base_path('.github/workflows/deploy.yml'));
    expect($script)->toContain('bash ./restart-app.sh')
        ->and($workflow)->toContain('bash ./restart-app.sh')->not->toContain('sudo systemctl restart frankenphp');
    expect($workflow)->toContain("script: |\n            set -e")
        ->and(strpos($workflow, 'git pull --ff-only origin master'))->toBeLessThan(strpos($workflow, './deploy.sh'));
    expect(strpos($script, 'bash ./restart-app.sh'))->toBeLessThan(strpos($script, 'Site is live!'));
});

test('deployment shell scripts have valid bash syntax', function (string $script) {
    $process = new Process(['bash', '-n', base_path($script)]);
    $process->run();
    expect($process->isSuccessful())->toBeTrue();
})->with(['deploy.sh', 'restart-app.sh']);

/** @param array<string, string> $environment @return array{Process, string} */
function deploymentRestart(array $environment = []): array
{
    $directory = test()->directory;
    $process = new Process(['bash', base_path('restart-app.sh')], base_path(), [
        'PATH' => $directory.'/bin:'.getenv('PATH'),
        'DEPLOY_TEST_LOG' => $directory.'/calls.log',
        'DEPLOY_TEST_DIRECTORY' => $directory,
        ...$environment,
    ]);
    $process->run();

    return [$process, File::get($directory.'/calls.log')];
}
