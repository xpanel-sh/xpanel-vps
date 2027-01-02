<?php

namespace App\Services;

use App\Models\HostBrokerResource;
use App\Models\HostInstance;
use RuntimeException;

class HostBrokerActionPolicy
{
    /** @param array<int, string> $arguments */
    public function authorize(HostInstance $instance, string $action, array $arguments): void
    {
        $expectedInstanceRoot = rtrim(config('xpanel.host_instances.root'), '/').'/'.$instance->uuid;
        if ($instance->instance_root !== $expectedInstanceRoot || $instance->database_path !== $expectedInstanceRoot.'/database/database.sqlite') {
            throw new RuntimeException('Las rutas registradas de la instancia no son válidas.');
        }
        if ($instance->status !== 'active' || $instance->tenant?->status !== 'active') {
            throw new RuntimeException('La instancia o su cliente están suspendidos.');
        }

        match ($action) {
            'apply' => $this->site($instance, $arguments, in_array(count($arguments), [12, 13], true) ? count($arguments) : 13, $action),
            'resource-snapshot' => $this->resourceSnapshot($instance, $arguments),
            'access-log-read' => $this->accessLog($instance, $arguments),
            'traffic-rate-status', 'traffic-rate-set' => $this->trafficRate($arguments, $action),
            'remove', 'site-restart' => $this->site($instance, $arguments, 6, $action),
            'ssl-issue', 'ssl-wildcard-issue', 'ssl-delete' => $this->certificate($instance, $arguments, $action),
            'ssl-inspect' => $this->certificateInspection($instance, $arguments),
            'site-diagnose' => $this->diagnostic($instance, $arguments),
            'database-create', 'database-password', 'database-remove', 'database-remote-create', 'database-remote-remove' => $this->database($instance, $arguments),
            'database-export' => $this->databaseExport($instance, $arguments),
            'database-export-remove' => $this->databaseExportRemove($arguments),
            'database-remote-sync' => $this->noArguments($arguments, 'La sincronización de acceso remoto'),
            'backup-create' => $this->backupCreate($instance, $arguments),
            'backup-restore', 'backup-delete' => $this->backupExisting($instance, $arguments, $action),
            'git-deploy', 'git-preview', 'git-preview-file', 'git-remove', 'git-key-public', 'git-key-generate' => $this->git($instance, $arguments, $action),
            'database-engine-status' => $this->databaseEngineStatus($arguments),
            'php-profile-remove' => $this->phpProfileRemove($instance, $arguments),
            'panel-domain-set' => $this->panelDomain($instance, $arguments),
            'host-update-status', 'host-update-start', 'host-update-feed' => $this->hostUpdate($arguments),
            'host-archive-worker-start' => $this->noArguments($arguments, 'La compresión de archivos'),
            'codex-auth-start', 'codex-auth-status', 'codex-auth-logout' => $this->noArguments($arguments, 'La sesión Codex'),
            'codex-install-start', 'codex-install-status' => $this->noArguments($arguments, 'La instalación de Codex'),
            'codex-job-start' => $this->codexJobStart($instance, $arguments),
            'codex-job-status' => $this->codexJobStatus($arguments),
            'engine-status' => $this->engineStatus($arguments),
            'access-remove' => $this->accessRemoval($instance, $arguments),
            'access-stage-prepare' => $this->accessRemoval($instance, $arguments),
            'access-sync' => $this->accessSync($instance, $arguments),
            'mail-sync', 'mail-outbound-sync' => $this->noArguments($arguments, 'La sincronización de correo'),
            'mail-ssl-issue' => $this->noArguments($arguments, 'La emisión SSL del correo'),
            'ownership-fix', 'ownership-sync-path', 'ownership-sync-tree', 'file-permissions-set' => $this->ownership($instance, $arguments, $action),
            default => throw new RuntimeException('La acción no está permitida por el broker.'),
        };
    }

    /** @param array<int, string> $arguments */
    private function hostUpdate(array $arguments): void
    {
        if ($arguments !== []) {
            throw new RuntimeException('La actualización de Host no acepta argumentos.');
        }
    }

    /** @param array<int, string> $arguments */
    private function codexJobStart(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 3) {
            throw new RuntimeException('Argumentos de Codex inválidos.');
        }
        [$directory, $job, $thread] = $arguments;
        $home = '/home/'.$instance->system_user.'/public_html';
        if ($directory !== $home) {
            $domain = basename($directory);
            $site = $this->domain($domain) ? $this->row($instance, 'site', $domain) : null;
            if ($directory !== $home.'/'.$domain || ! $site || $site['document_root'] !== $directory) {
                throw new RuntimeException('El sitio de Codex no pertenece a esta instancia.');
            }
        }
        if (! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $job)
            || ($thread !== 'new' && ! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $thread))) {
            throw new RuntimeException('Identificador de Codex inválido.');
        }
    }

    /** @param array<int, string> $arguments */
    private function codexJobStatus(array $arguments): void
    {
        if (count($arguments) !== 1 || ! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $arguments[0])) {
            throw new RuntimeException('Identificador de tarea Codex inválido.');
        }
    }

    /** @param array<int, string> $arguments */
    private function noArguments(array $arguments, string $label): void
    {
        if ($arguments !== []) {
            throw new RuntimeException($label.' no acepta argumentos.');
        }
    }

    /** @param array<int, string> $arguments */
    private function git(HostInstance $instance, array $arguments, string $action): void
    {
        $expected = match ($action) {
            'git-preview' => 6,
            'git-deploy' => 7,
            'git-preview-file' => 8,
            'git-key-public', 'git-key-generate' => 2,
            default => 1,
        };
        if (count($arguments) !== $expected) {
            throw new RuntimeException('Argumentos de Git inválidos.');
        }
        $domain = $arguments[0];
        $site = $this->domain($domain) ? $this->row($instance, 'site', $domain) : null;
        if (! $site || $site['document_root'] !== '/home/'.$instance->system_user.'/public_html/'.$domain) {
            throw new RuntimeException('El sitio Git no pertenece a esta instancia.');
        }
        $this->assertDomainIsNotOwnedByAnotherInstance($instance, $domain);
        if ($action === 'git-remove') {
            return;
        }

        $prefix = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6);
        if ($action === 'git-key-public' || $action === 'git-key-generate') {
            if ($arguments[1] !== $site['system_user'] || ! preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9]{9,20}$/', $arguments[1])) {
                throw new RuntimeException('La llave Git no pertenece al sitio de la instancia.');
            }

            return;
        }

        [, $root, $url, $branch, $user, $accessMode] = $arguments;
        if ($root !== $site['document_root'] || $user !== $site['system_user']
            || ! preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9]{9,20}$/', $user)
            || ! preg_match('#^https://(?:github\.com|gitlab\.com|bitbucket\.org)/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+){1,5}(?:\.git)?$#', $url)
            || ! in_array($accessMode, ['public', 'private'], true)
            || ! preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]{0,127}$#', $branch)
            || str_contains($branch, '..') || str_ends_with($branch, '/') || str_contains($branch, '@{')) {
            throw new RuntimeException('El despliegue Git no coincide con el sitio de la instancia.');
        }
        if (in_array($action, ['git-deploy', 'git-preview-file'], true) && ! preg_match('/^[a-f0-9]{40}$/', $arguments[6])) {
            throw new RuntimeException('Commit Git inválido.');
        }
        if ($action === 'git-preview-file' && (strlen($arguments[7]) > 4096 || str_contains($arguments[7], "\0"))) {
            throw new RuntimeException('Ruta de revisión inválida.');
        }
    }

    /** @param array<int, string> $arguments */
    private function backupCreate(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 3) {
            throw new RuntimeException('Argumentos de backup inválidos.');
        }
        [$domain, $root, $token] = $arguments;
        $site = $this->domain($domain) ? $this->row($instance, 'site', $domain) : null;
        if (! $site || $root !== '/home/'.$instance->system_user.'/public_html/'.$domain
            || $site['document_root'] !== $root
            || ! preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $token)) {
            throw new RuntimeException('El backup no pertenece a un sitio de la instancia.');
        }
        $this->assertDomainIsNotOwnedByAnotherInstance($instance, $domain);
    }

    /** @param array<int, string> $arguments */
    private function backupExisting(HostInstance $instance, array $arguments, string $action): void
    {
        if (count($arguments) !== ($action === 'backup-restore' ? 4 : 2)) {
            throw new RuntimeException('Argumentos de restauración inválidos.');
        }
        [$domain, $root, $token] = $action === 'backup-restore'
            ? $arguments
            : [$arguments[0], '/home/'.$instance->system_user.'/public_html/'.$arguments[0], $arguments[1]];
        $this->backupCreate($instance, [$domain, $root, $token]);
        if ($action === 'backup-restore') {
            $site = $this->row($instance, 'site', $domain);
            if ($arguments[3] !== $site['system_user']) {
                throw new RuntimeException('El usuario de restauración no pertenece al sitio.');
            }
        }
    }

    /** @param array<int, string> $arguments */
    private function engineStatus(array $arguments): void
    {
        if (count($arguments) !== 1 || ! in_array($arguments[0], ['nginx', 'apache', 'openlitespeed'], true)) {
            throw new RuntimeException('Motor web solicitado no válido.');
        }
    }

    /** @param array<int, string> $arguments */
    private function databaseEngineStatus(array $arguments): void
    {
        if (count($arguments) !== 1 || ! in_array($arguments[0], ['mariadb', 'postgresql', 'mongodb', 'adminer'], true)) {
            throw new RuntimeException('Motor de base de datos solicitado no válido.');
        }
    }

    /** @param array<int, string> $arguments */
    private function trafficRate(array $arguments, string $action): void
    {
        if ($action === 'traffic-rate-status' && $arguments !== []) {
            throw new RuntimeException('La consulta de tráfico no acepta argumentos.');
        }
        if ($action === 'traffic-rate-set' && (count($arguments) !== 1 || ! in_array($arguments[0], ['normal', 'reduced'], true))) {
            throw new RuntimeException('Modo de tráfico inválido.');
        }
    }

    /** @param array<int, string> $arguments */
    private function resourceSnapshot(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) < 4 || count($arguments) > 68) {
            throw new RuntimeException('Medición de recursos inválida.');
        }
        [$domain, $root, $user, $engine] = $arguments;
        $prefix = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6);
        $site = $this->row($instance, 'site', $domain);
        if (! $this->domain($domain) || ! $site
            || $site['document_root'] !== $root || $site['system_user'] !== $user
            || $site['web_server'] !== $engine
            || $root !== '/home/'.$instance->system_user.'/public_html/'.$domain
            || ! preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9]{9,20}$/', $user)) {
            throw new RuntimeException('El sitio medido no pertenece a la instancia.');
        }
        foreach (array_slice($arguments, 4) as $descriptor) {
            // Host releases anterior to multi-engine sent only the database
            // name. Treat that wire format as MariaDB during rolling updates.
            [$databaseEngine, $database] = str_contains($descriptor, ':')
                ? array_pad(explode(':', $descriptor, 2), 2, '')
                : ['mariadb', $descriptor];
            $row = $this->row($instance, 'database-name', $database);
            if (! in_array($databaseEngine, ['mariadb', 'postgresql', 'mongodb'], true)
                || ! preg_match('/^xp_'.substr(str_replace('-', '', $instance->uuid), 0, 6).'_[a-z0-9_]+$/', $database)
                || ! $row || ($row['engine'] ?? 'mariadb') !== $databaseEngine) {
                throw new RuntimeException('La base medida no pertenece a la instancia.');
            }
        }
    }

    /** @param array<int, string> $arguments */
    private function accessLog(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 2) {
            throw new RuntimeException('Argumentos de analítica inválidos.');
        }
        [$domain, $engine] = $arguments;
        $site = $this->row($instance, 'site', $domain);
        if (! $this->domain($domain) || ! in_array($engine, ['nginx', 'apache', 'openlitespeed'], true)
            || ! $site || $site['web_server'] !== $engine) {
            throw new RuntimeException('El log solicitado no pertenece a la instancia.');
        }
    }

    /** @param array<int, string> $arguments */
    private function ownership(HostInstance $instance, array $arguments, string $action): void
    {
        if (count($arguments) !== ($action === 'ownership-fix' ? 3 : ($action === 'file-permissions-set' ? 5 : 4))) {
            throw new RuntimeException('Argumentos de permisos inválidos.');
        }
        [$domain, $documentRoot, $siteUser] = $arguments;
        $expectedRoot = '/home/'.$instance->system_user.'/public_html/'.$domain;
        $expectedUserPrefix = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6);
        if (! $this->domain($domain) || $documentRoot !== $expectedRoot
            || ! preg_match('/^'.preg_quote($expectedUserPrefix, '/').'[a-z0-9]{9,20}$/', $siteUser)) {
            throw new RuntimeException('La identidad solicitada no pertenece al hosting.');
        }
        $site = $this->row($instance, 'site', $domain);
        if (! $site || $site['document_root'] !== $documentRoot || $site['system_user'] !== $siteUser) {
            throw new RuntimeException('El sitio no pertenece a la instancia.');
        }
        if (in_array($action, ['ownership-sync-path', 'file-permissions-set'], true)) {
            $path = $arguments[3];
            if (($path !== $expectedRoot && ! str_starts_with($path, $expectedRoot.'/'))
                || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
                throw new RuntimeException('La ruta de permisos sale del sitio.');
            }
            if ($action === 'file-permissions-set' && ($path === $expectedRoot || ! preg_match('/^[0-7]{3}$/', $arguments[4]))) {
                throw new RuntimeException('Permisos solicitados no válidos.');
            }
        }
    }

    /** @param array<int, string> $arguments */
    private function accessRemoval(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 2) {
            throw new RuntimeException('Argumentos de acceso inválidos.');
        }
        [$siteUser, $documentRoot] = $arguments;
        $expectedUserPrefix = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6);
        $expectedRootPrefix = '/home/'.$instance->system_user.'/public_html/';
        if (! preg_match('/^'.preg_quote($expectedUserPrefix, '/').'[a-z0-9]{9,20}$/', $siteUser)
            || ! str_starts_with($documentRoot, $expectedRootPrefix)
            || str_contains($documentRoot, '..') || str_contains($documentRoot, chr(92))) {
            throw new RuntimeException('El acceso solicitado no pertenece al hosting.');
        }
        $domain = substr($documentRoot, strlen($expectedRootPrefix));
        if (! $this->domain($domain)) {
            throw new RuntimeException('El acceso solicitado no pertenece a un sitio válido.');
        }
        $site = $this->row($instance, 'site', $domain);
        if (! $site || $site['document_root'] !== $documentRoot || $site['system_user'] !== $siteUser) {
            throw new RuntimeException('El sitio no pertenece a la instancia.');
        }
    }

    /** @param array<int, string> $arguments */
    private function accessSync(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 6 || array_filter(array_slice($arguments, 2), fn (string $flag) => ! in_array($flag, ['0', '1'], true))) {
            throw new RuntimeException('Argumentos de acceso inválidos.');
        }

        [$siteUser, $documentRoot] = $arguments;
        $prefix = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6);
        $home = '/home/'.$instance->system_user.'/public_html/';
        if (! preg_match('/^'.preg_quote($prefix, '/').'[a-z0-9]{9,20}$/', $siteUser)
            || ! str_starts_with($documentRoot, $home) || str_contains($documentRoot, '..') || str_contains($documentRoot, chr(92))) {
            throw new RuntimeException('El acceso solicitado no pertenece al hosting.');
        }

        $domain = substr($documentRoot, strlen($home));
        $site = $this->row($instance, 'site', $domain);
        if (! $this->domain($domain) || str_contains($domain, '/') || ! $site
            || $site['document_root'] !== $documentRoot || $site['system_user'] !== $siteUser) {
            throw new RuntimeException('El sitio solicitado no pertenece a la instancia.');
        }
    }

    /** @param array<int, string> $arguments */
    private function panelDomain(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 1 || ! $this->domain($arguments[0]) || ! $instance->hosting_account_id) {
            throw new RuntimeException('El dominio solicitado para el panel no es válido.');
        }

        $domain = $arguments[0];
        if (HostInstance::query()->whereKeyNot($instance->id)->where('panel_domain', $domain)->exists()
            || \App\Models\HostingAccount::query()->whereKeyNot($instance->hosting_account_id)->where('custom_panel_domain', $domain)->exists()
            || HostBrokerResource::query()->where('type', 'site-domain')->where('name', $domain)->exists()) {
            throw new RuntimeException('El dominio ya pertenece a otro panel o sitio del servidor.');
        }
    }

    /** @param array<int, string> $arguments */
    private function diagnostic(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 8) {
            throw new RuntimeException('Argumentos de diagnóstico inválidos.');
        }
        [$domain, $documentRoot, $systemUser, $engine, $type, $php, $expectedIp, $runtimePort] = $arguments;
        $site = $this->row($instance, 'site', $domain);
        if (! $site || $site['document_root'] !== $documentRoot || $site['system_user'] !== $systemUser
            || $site['web_server'] !== $engine || $site['type'] !== $type || $site['php_version'] !== $php
            || $runtimePort !== ($type === 'node' ? (string) $site['runtime_port'] : '0')
            || ($expectedIp !== '-' && filter_var($expectedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
            throw new RuntimeException('El diagnóstico no coincide con el sitio de la instancia.');
        }
    }

    /** @param array<int, string> $arguments */
    private function certificate(HostInstance $instance, array $arguments, string $action): void
    {
        if (count($arguments) !== 5) {
            throw new RuntimeException('Argumentos de certificado inválidos.');
        }
        [$domain, $engine, $webRoot, $email, $systemUser] = $arguments;
        if (! $this->domain($domain) || ! in_array($engine, ['nginx', 'apache', 'openlitespeed'], true)) {
            throw new RuntimeException('El certificado solicitado no pertenece a un sitio válido.');
        }
        if ($engine === 'openlitespeed') {
            throw new RuntimeException('OpenLiteSpeed no está aislado para este hosting.');
        }
        $site = $this->row($instance, 'site', $domain);
        if (! $site || $site['web_server'] !== $engine || $site['system_user'] !== $systemUser) {
            throw new RuntimeException('El certificado no coincide con el registro de la instancia.');
        }
        $public = trim((string) ($site['public_path'] ?? ''), '/');
        $expectedWebRoot = $public === '' ? $site['document_root'] : $site['document_root'].'/'.$public;
        if (! in_array($webRoot, [$site['document_root'], $expectedWebRoot], true)
            || ($action === 'ssl-delete' ? $email !== '-' : filter_var($email, FILTER_VALIDATE_EMAIL) === false)
            || ($action === 'ssl-wildcard-issue' && ! (bool) $site['wildcard_domain'])) {
            throw new RuntimeException('La solicitud SSL excede los límites del sitio.');
        }
        $this->assertDomainIsNotOwnedByAnotherInstance($instance, $domain);
    }

    /** @param array<int, string> $arguments */
    private function certificateInspection(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 1 || ! $this->domain($arguments[0])) {
            throw new RuntimeException('Argumentos de inspección SSL inválidos.');
        }
        $site = $this->row($instance, 'site', $arguments[0]);
        if (! $site) {
            throw new RuntimeException('El certificado no pertenece a la instancia.');
        }
        $this->assertDomainIsNotOwnedByAnotherInstance($instance, $arguments[0]);
    }

    /** @param array<int, string> $arguments */
    private function site(HostInstance $instance, array $arguments, int $count, string $action): void
    {
        if (count($arguments) !== $count) {
            throw new RuntimeException('Argumentos de sitio inválidos.');
        }
        [$domain, $engine, $type, $php, $documentRoot, $systemUser] = $arguments;
        $expectedRootPrefix = '/home/'.$instance->system_user.'/public_html/';
        $expectedUserPrefix = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6);
        if (! $this->domain($domain) || ! in_array($engine, ['nginx', 'apache', 'openlitespeed'], true)
            || ! in_array($type, ['php', 'static', 'node'], true) || ! preg_match('/^8\.[2-4]$/', $php)
            || ! str_starts_with($documentRoot, $expectedRootPrefix) || str_contains($documentRoot, '..') || ! str_starts_with($systemUser, $expectedUserPrefix)
            || ! preg_match('/^xps[a-z0-9]{15,29}$/', $systemUser)) {
            throw new RuntimeException('El sitio no pertenece al espacio de la instancia.');
        }
        if ($engine === 'openlitespeed') {
            throw new RuntimeException('OpenLiteSpeed no está aislado para este hosting.');
        }

        if ($action === 'apply' && $engine !== 'nginx') {
            if ($engine !== 'apache' || $instance->access_port < 10000 || $instance->access_port > 19999) {
                throw new RuntimeException('El motor web no está aislado para este hosting.');
            }
            $apache = collect(app(NativePackageManager::class)->catalog())->firstWhere('slug', 'apache');
            if (! $apache || ! $apache['installed'] || ! $apache['enabled_for_clients']) {
                throw new RuntimeException('Apache no está habilitado para este hosting.');
            }
        }

        $site = $this->row($instance, 'site', $domain);
        if (! $site || ($action !== 'remove' && ($site['web_server'] !== $engine || $site['type'] !== $type || $site['php_version'] !== $php))
            || $site['document_root'] !== $documentRoot || $site['system_user'] !== $systemUser) {
            throw new RuntimeException('El sitio solicitado no coincide con el registro de la instancia.');
        }
        if (in_array($count, [12, 13], true)) {
            $public = trim((string) ($site['public_path'] ?? ''), '/');
            $webRoot = $public === '' ? $documentRoot : $documentRoot.'/'.$public;
            if ($arguments[6] !== $webRoot) {
                throw new RuntimeException('El web root solicitado no pertenece al sitio.');
            }
            $expectedNodeVersion = $type === 'node' ? (string) $site['node_version'] : '-';
            $expectedPort = $type === 'node' ? (string) $site['runtime_port'] : '0';
            if ($arguments[7] !== $expectedNodeVersion || $arguments[8] !== $expectedPort || $arguments[9] !== $site['status']
                || ! in_array($site['status'], ['active', 'suspended'], true)
                || ($type === 'node' && (! in_array($expectedNodeVersion, ['20', '22', '24'], true)
                    || ! preg_match('/^[2-4][0-9]{4}$/', $expectedPort)))) {
                throw new RuntimeException('El runtime solicitado no coincide con el sitio.');
            }
            $profileKey = $arguments[10];
            $extensions = $arguments[11];
            $displayName = $arguments[12] ?? 'XPanel Host';
            if ($displayName === '' || mb_strlen($displayName) > 80 || str_contains($displayName, "\n") || str_contains($displayName, "\r")) {
                throw new RuntimeException('El nombre visual del hosting no es válido.');
            }
            if ($site['php_profile_id'] === null) {
                if ($profileKey !== 'system' || $extensions !== '-') {
                    throw new RuntimeException('El sitio no utiliza un perfil PHP aislado.');
                }
            } else {
                $profile = $this->row($instance, 'profile', (string) $site['php_profile_id']);
                $expectedKey = 'i'.substr(str_replace('-', '', $instance->uuid), 0, 12).'-p'.$site['php_profile_id'];
                $selected = json_decode((string) ($profile['extensions'] ?? '[]'), true);
                $selected = is_array($selected) ? array_values(array_unique(array_map('strval', $selected))) : [];
                sort($selected);
                $expectedExtensions = $selected === [] ? '-' : implode(',', $selected);
                if (! $profile || $profile['php_version'] !== $php || $profileKey !== $expectedKey || $extensions !== $expectedExtensions) {
                    throw new RuntimeException('El perfil PHP no coincide con el sitio de la instancia.');
                }
            }
            $this->assertDomainIsNotOwnedByAnotherInstance($instance, $domain);
        }
        $this->claimDomain($instance, $domain);
        if (in_array($count, [12, 13], true)) {
            foreach ($this->siteAliases($instance, (int) $site['id']) as $alias) {
                $this->claimDomain($instance, $alias);
            }
        }
        if (in_array($count, [12, 13], true) && $type === 'node') {
            $portClaim = HostBrokerResource::firstOrCreate(
                ['type' => 'runtime-port', 'name' => (string) $site['runtime_port']],
                ['host_instance_id' => $instance->id],
            );
            if ($portClaim->host_instance_id !== $instance->id) {
                throw new RuntimeException('El puerto interno está reservado por otra instancia.');
            }
        }
        if (in_array($count, [12, 13], true) && (bool) $site['wildcard_domain']) {
            $wildcard = '*.'.$domain;
            $conflict = HostBrokerResource::query()
                ->where('type', 'site-domain')
                ->where('host_instance_id', '!=', $instance->id)
                ->where(function ($query) use ($domain): void {
                    $query->where('name', $domain)->orWhere('name', 'like', '%.'.$domain);
                })->exists();
            if ($conflict) {
                throw new RuntimeException('El wildcard contiene dominios reservados por otra instancia.');
            }
            $wildcardClaim = HostBrokerResource::firstOrCreate(
                ['type' => 'site-domain', 'name' => $wildcard],
                ['host_instance_id' => $instance->id],
            );
            if ($wildcardClaim->host_instance_id !== $instance->id) {
                throw new RuntimeException('El dominio wildcard está reservado por otra instancia.');
            }
        }
    }

    /** @param array<int, string> $arguments */
    private function phpProfileRemove(HostInstance $instance, array $arguments): void
    {
        $prefix = 'i'.substr(str_replace('-', '', $instance->uuid), 0, 12).'-p';
        if (count($arguments) !== 1 || ! str_starts_with($arguments[0], $prefix)) {
            throw new RuntimeException('El perfil PHP solicitado no pertenece a la instancia.');
        }
        $id = substr($arguments[0], strlen($prefix));
        if (! ctype_digit($id) || ! $this->row($instance, 'profile', $id)
            || $this->row($instance, 'profile-site', $id)) {
            throw new RuntimeException('El perfil PHP no se puede retirar.');
        }
    }

    public function complete(HostInstance $instance, string $action, array $arguments): void
    {
        if ($action === 'remove' && isset($arguments[0])) {
            $removedSite = $this->row($instance, 'site', $arguments[0]);
            $names = [$arguments[0], '*.'.$arguments[0]];
            if ($removedSite) {
                $names = array_merge($names, $this->siteAliases($instance, (int) $removedSite['id']));
            }
            HostBrokerResource::query()
                ->where('host_instance_id', $instance->id)
                ->where('type', 'site-domain')
                ->whereIn('name', $names)
                ->delete();
            if ($removedSite && $removedSite['runtime_port'] !== null) {
                HostBrokerResource::query()
                    ->where('host_instance_id', $instance->id)
                    ->where('type', 'runtime-port')
                    ->where('name', (string) $removedSite['runtime_port'])
                    ->delete();
            }
        }
        if ($action === 'database-remove' && count($arguments) === 2) {
            HostBrokerResource::query()
                ->where('host_instance_id', $instance->id)
                ->where(function ($query) use ($arguments): void {
                    $query->where(function ($resource) use ($arguments): void {
                        $resource->where('type', 'database')->where('name', $arguments[0]);
                    })->orWhere(function ($resource) use ($arguments): void {
                        $resource->where('type', 'database-user')->where('name', $arguments[1]);
                    });
                })->delete();
        }
    }

    /** @param array<int, string> $arguments */
    private function databaseExport(HostInstance $instance, array $arguments): void
    {
        if (count($arguments) !== 4 || ! preg_match('/^[a-f0-9]{32}$/', $arguments[3] ?? '')) {
            throw new RuntimeException('Identificador de exportación inválido.');
        }
        $this->database($instance, array_slice($arguments, 0, 3));
    }

    private function databaseExportRemove(array $arguments): void
    {
        if (count($arguments) !== 1 || ! preg_match('/^[a-f0-9]{32}$/', $arguments[0] ?? '')) {
            throw new RuntimeException('Identificador de exportación inválido.');
        }
    }

    private function database(HostInstance $instance, array $arguments): void
    {
        $prefix = 'xp_'.substr(str_replace('-', '', $instance->uuid), 0, 6).'_';
        $remote = count($arguments) === 4;
        if ((! $remote && count($arguments) !== 3)
            || ! in_array($arguments[0] ?? '', ['mariadb', 'postgresql', 'mongodb'], true)
            || ! preg_match('/^[a-z0-9_]{1,64}$/', $arguments[1] ?? '') || ! preg_match('/^[a-z0-9_]{1,32}$/', $arguments[2] ?? '')
            || ! str_starts_with($arguments[1], $prefix) || ! str_starts_with($arguments[2], $prefix)
            || ($remote && filter_var($arguments[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
            throw new RuntimeException('Identificadores de base de datos inválidos.');
        }
        [$engine, $database, $username] = $arguments;
        $row = $this->row($instance, 'database', $database, $username);
        if (! $row || ($row['engine'] ?? 'mariadb') !== $engine) {
            throw new RuntimeException('La base de datos no pertenece a la instancia.');
        }
        $resourceTypes = $engine === 'mariadb' ? ['database' => $database, 'database-user' => $username] : ["database-$engine" => $database, "database-user-$engine" => $username];
        foreach ($resourceTypes as $type => $name) {
            $claim = HostBrokerResource::firstOrCreate(
                ['type' => $type, 'name' => $name],
                ['host_instance_id' => $instance->id],
            );
            if ($claim->host_instance_id !== $instance->id) {
                throw new RuntimeException('El recurso de base de datos está reservado por otra instancia.');
            }
        }
    }

    private function row(HostInstance $instance, string $kind, string $first, string $second = ''): ?array
    {
        return app(HostInstanceDatabaseReader::class)->query($instance, $kind, $first, $second);
    }

    /** @return array<int, string> */
    private function siteAliases(HostInstance $instance, int $siteId): array
    {
        return array_column(app(HostInstanceDatabaseReader::class)->query($instance, 'aliases', (string) $siteId) ?? [], 'domain');
    }

    private function claimDomain(HostInstance $instance, string $domain): void
    {
        if (! $this->domain($domain)) {
            throw new RuntimeException('La instancia contiene un alias inválido.');
        }
        if ($domain === strtolower(trim((string) config('xpanel.host_instances.cloud_domain'), '.'))
            || HostInstance::query()->where('panel_domain', $domain)->exists()
            || \App\Models\HostingAccount::query()->where('custom_panel_domain', $domain)->exists()) {
            throw new RuntimeException('El dominio está reservado para el acceso a un panel.');
        }
        $wildcards = HostBrokerResource::query()
            ->where('type', 'site-domain')->where('name', 'like', '*.%')
            ->where('host_instance_id', '!=', $instance->id)->pluck('name');
        foreach ($wildcards as $wildcard) {
            if (str_ends_with($domain, substr($wildcard, 1))) {
                throw new RuntimeException('El dominio está cubierto por el wildcard de otra instancia.');
            }
        }
        $claim = HostBrokerResource::firstOrCreate(
            ['type' => 'site-domain', 'name' => $domain],
            ['host_instance_id' => $instance->id],
        );
        if ($claim->host_instance_id !== $instance->id) {
            throw new RuntimeException('El dominio está reservado por otra instancia.');
        }
    }

    private function domain(string $domain): bool
    {
        return filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && $domain === strtolower($domain);
    }

    private function assertDomainIsNotOwnedByAnotherInstance(HostInstance $instance, string $domain): void
    {
        foreach (HostInstance::query()->whereKeyNot($instance->id)->whereIn('status', ['active', 'suspended'])->get() as $other) {
            if ($this->row($other, 'site', $domain)) {
                throw new RuntimeException('El dominio ya pertenece a otra instancia.');
            }
        }
    }
}
