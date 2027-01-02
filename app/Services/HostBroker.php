<?php

namespace App\Services;

use App\Models\HostBrokerOperation;
use App\Models\HostInstance;
use RuntimeException;
use Throwable;

class HostBroker
{
    public function __construct(private HostBrokerActionPolicy $policy, private ServerCommandRunner $commands) {}

    public function execute(array $payload, string $signature): string
    {
        $payload = $this->validatedPayload($payload);
        if (in_array($payload['action'], ['database-export', 'backup-create', 'backup-restore', 'git-deploy', 'git-preview', 'git-preview-file'], true)) {
            set_time_limit(0);
        }
        $instance = HostInstance::with('tenant')->where('uuid', $payload['instance_id'])->firstOrFail();
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (! hash_equals(hash_hmac('sha256', $canonical, (string) $instance->broker_secret), strtolower($signature))) {
            throw new RuntimeException('Firma del broker inválida.');
        }
        if (abs(time() - $payload['timestamp']) > 60) {
            throw new RuntimeException('La solicitud del broker expiró.');
        }

        // Polling is read-only and frequent. Validate it as strictly as every
        // broker request, but do not create an audit row every few seconds.
        if (in_array($payload['action'], ['host-update-status', 'host-update-feed'], true)) {
            $this->policy->authorize($instance, $payload['action'], $payload['arguments']);

            return $payload['action'] === 'host-update-feed'
                ? json_encode(app(HostReleaseCatalog::class)->recent(), JSON_THROW_ON_ERROR)
                : json_encode([
                    'current' => basename(rtrim($instance->release_path, '/')),
                    'prepared' => app(HostReleaseManager::class)->preparedRevision(),
                    ...app(HostUpdateCoordinator::class)->status($instance),
                ], JSON_THROW_ON_ERROR);
        }

        if (in_array($payload['action'], ['codex-auth-status', 'codex-job-status', 'codex-install-status'], true)) {
            $this->policy->authorize($instance, $payload['action'], $payload['arguments']);

            return $this->commands->run(array_merge([
                'sudo', '-n', config('xpanel.host_instances.broker_helper'), 'execute',
                $instance->uuid, $instance->system_user, $instance->release_path, $instance->instance_root,
                $payload['action'],
            ], $payload['arguments']), null, 30);
        }

        if ($payload['action'] === 'traffic-rate-status') {
            $this->policy->authorize($instance, $payload['action'], $payload['arguments']);
            $snippet = '/etc/nginx/snippets/xpanel-traffic-'.$instance->uuid.'.conf';
            if (! is_file($snippet) || is_link($snippet)) {
                throw new RuntimeException('Falta la configuración de tráfico de esta cuenta. Actualiza XPanel VPS.');
            }
            $contents = trim((string) file_get_contents($snippet));

            return match ($contents) {
                'limit_rate 0;' => 'normal',
                'limit_rate 128k;' => 'reduced',
                default => throw new RuntimeException('La configuración de tráfico de la cuenta es inválida.'),
            };
        }

        if ($payload['action'] === 'resource-snapshot') {
            $this->policy->authorize($instance, $payload['action'], $payload['arguments']);
            if (! config('xpanel.native_hosting.apply_system_changes')) {
                return 'authorized-staged';
            }

            return $this->commands->run(array_merge([
                'sudo', '-n', config('xpanel.host_instances.broker_helper'), 'execute',
                $instance->uuid, $instance->system_user, $instance->release_path, $instance->instance_root,
                'resource-snapshot',
            ], $payload['arguments']), null, 600);
        }

        $operation = HostBrokerOperation::create([
            'host_instance_id' => $instance->id,
            'request_id' => $payload['request_id'],
            'action' => $payload['action'],
            'arguments' => $payload['arguments'],
            'status' => 'received',
        ]);

        try {
            $this->policy->authorize($instance, $payload['action'], $payload['arguments']);
            $operation->update(['status' => 'authorized']);
            if ($payload['action'] === 'host-update-start') {
                app(HostUpdateCoordinator::class)->start($instance);
                $operation->update(['status' => 'completed', 'output' => 'started']);

                return 'started';
            }
            if ($payload['action'] === 'host-archive-worker-start') {
                $output = $this->commands->run([
                    'sudo', '-n', (string) config('xpanel.host_instances.helper'),
                    'host-archive-worker-start', $instance->uuid,
                ]);
                $operation->update(['status' => 'completed', 'output' => $output]);

                return $output;
            }
            if ($payload['action'] === 'engine-status') {
                $engine = $payload['arguments'][0];
                $package = collect(app(NativePackageManager::class)->catalog())->firstWhere('slug', $engine);
                // Only Nginx and the isolated Apache backend are supported by managed Host.
                $hasPort = $engine !== 'apache' || ($instance->access_port >= 10000 && $instance->access_port <= 19999);
                $available = $engine !== 'openlitespeed' && $hasPort && $package && $package['installed']
                    && ($engine === 'apache' || $package['service_active']) && $package['enabled_for_clients'];
                $output = 'installed='.($available ? 'true' : 'false')."\nversion=".($available ? ($package['version'] ?? '') : '');
                $operation->update(['status' => 'completed', 'output' => $output]);

                return $output;
            }
            if ($payload['action'] === 'panel-domain-set') {
                $domain = $payload['arguments'][0];
                app(HostInstancePanelDomainManager::class)->stage($instance, $domain);
                if (! config('xpanel.native_hosting.apply_system_changes')) {
                    $operation->update(['status' => 'staged', 'output' => 'url=https://'.$domain]);

                    return 'url=https://'.$domain;
                }

                app(HostInstancePanelDomainManager::class)->apply($instance->fresh());
                $operation->update(['status' => 'completed', 'output' => 'url=https://'.$domain]);

                return 'url=https://'.$domain;
            }
            $input = $payload['input'] === null ? null : base64_decode($payload['input'], true);
            if ($input === false || strlen((string) $input) > ($payload['action'] === 'git-deploy' ? 6_000_000 : 131072)) {
                throw new RuntimeException('La entrada de la operación es inválida.');
            }
            if (in_array($payload['action'], ['backup-create', 'backup-restore'], true)) {
                $this->validateBackupDatabases($instance, (string) $input);
            }
            if (! config('xpanel.native_hosting.apply_system_changes')) {
                $operation->update(['status' => 'staged', 'output' => 'authorized-staged']);

                return 'authorized-staged';
            }
            $output = $this->commands->run(array_merge([
                'sudo', '-n', config('xpanel.host_instances.broker_helper'), 'execute',
                $instance->uuid, $instance->system_user, $instance->release_path, $instance->instance_root,
                $payload['action'],
            ], $payload['arguments']), $input, in_array($payload['action'], ['backup-create', 'backup-restore', 'git-deploy', 'git-preview', 'git-preview-file'], true) ? 1800 : 600);
            $this->policy->complete($instance, $payload['action'], $payload['arguments']);
            $operation->update(['status' => 'completed', 'output' => in_array($payload['action'], ['git-preview', 'git-preview-file'], true) ? 'review ready' : mb_substr($output, 0, 65535)]);

            return $output;
        } catch (Throwable $exception) {
            $operation->update(['status' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 65535)]);
            throw $exception;
        }
    }

    private function validateBackupDatabases(HostInstance $instance, string $input): void
    {
        if ($input === '') {
            return;
        }
        $prefix = 'xp_'.substr(str_replace('-', '', $instance->uuid), 0, 6).'_';
        foreach (explode("\n", rtrim($input, "\n")) as $line) {
            $parts = explode("\t", $line);
            if (count($parts) !== 3 || ! in_array($parts[0], ['mariadb', 'postgresql', 'mongodb'], true)
                || ! preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9_]{1,54}$/', $parts[1])
                || ! preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9_]{1,22}$/', $parts[2])) {
                throw new RuntimeException('El backup contiene una base ajena a la instancia.');
            }
            $database = app(HostInstanceDatabaseReader::class)->query($instance, 'database', $parts[1], $parts[2]);
            if (! $database || ($database['engine'] ?? 'mariadb') !== $parts[0]) {
                throw new RuntimeException('El backup contiene una base no registrada en la instancia.');
            }
        }
    }

    private function validatedPayload(array $payload): array
    {
        $expected = ['instance_id', 'request_id', 'timestamp', 'action', 'arguments', 'input'];
        if (array_keys($payload) !== $expected || ! is_string($payload['instance_id']) || ! preg_match('/^[a-f0-9-]{36}$/', $payload['instance_id'])
            || ! is_string($payload['request_id']) || ! preg_match('/^[a-f0-9]{32}$/', $payload['request_id'])
            || ! is_int($payload['timestamp']) || ! is_string($payload['action']) || ! is_array($payload['arguments'])
            || array_filter($payload['arguments'], fn ($argument) => ! is_string($argument)) !== []
            || array_filter($payload['arguments'], fn ($argument) => strlen($argument) > 4096) !== []
            || strlen($payload['action']) > 64
            || (! is_null($payload['input']) && (! is_string($payload['input']) || strlen($payload['input']) > ($payload['action'] === 'git-deploy' ? 8_000_000 : 175000)))) {
            throw new RuntimeException('Formato de solicitud del broker inválido.');
        }

        return $payload;
    }
}
