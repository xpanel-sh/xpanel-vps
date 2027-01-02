<?php

namespace Tests\Feature;

use App\Models\HostBrokerOperation;
use App\Models\HostInstance;
use App\Models\HostingAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Services\NativePackageManager;
use App\Services\HostInstanceDatabaseReader;
use App\Services\ServerCommandRunner;
use App\Services\HostUpdateCoordinator;
use App\Services\HostReleaseManager;
use App\Services\HostInstanceUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PDO;
use Mockery;
use Tests\TestCase;

class HostBrokerTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/broker-instances');
        config()->set('xpanel.host_instances.root', str_replace('\\', '/', $this->root));
        config()->set('xpanel.native_hosting.apply_system_changes', false);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_native_broker_inspects_private_instance_database_through_scoped_helper(): void
    {
        [$instance] = $this->instanceWithSite();
        File::delete($instance->database_path);
        config()->set('xpanel.native_hosting.apply_system_changes', true);
        config()->set('xpanel.host_instances.broker_helper', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh');
        $expected = [
            'sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh', 'inspect',
            $instance->uuid, $instance->system_user, $instance->instance_root, 'site', 'example.test', '',
        ];
        $this->mock(ServerCommandRunner::class)
            ->shouldReceive('run')->once()->with($expected, null, 15)
            ->andReturn('{"id":1,"domain":"example.test"}');

        $row = app(HostInstanceDatabaseReader::class)->query($instance, 'site', 'example.test');

        $this->assertSame('example.test', $row['domain']);
    }

    public function test_inspector_rejects_unapproved_queries(): void
    {
        [$instance] = $this->instanceWithSite();

        $this->expectException(\RuntimeException::class);
        HostInstanceDatabaseReader::inspectPath($instance->database_path, 'arbitrary-sql', 'example.test');
    }

    public function test_inspector_returns_only_safe_plan_usage_counts(): void
    {
        [$instance] = $this->instanceWithSite();
        $pdo = new PDO('sqlite:'.$instance->database_path);
        $pdo->exec("INSERT INTO mail_accounts (email) VALUES ('owner@example.test')");

        $counts = HostInstanceDatabaseReader::inspectPath($instance->database_path, 'usage-counts', 'all');

        $this->assertSame(1, (int) $counts['sites']);
        $this->assertSame(0, (int) $counts['databases']);
        $this->assertSame(1, (int) $counts['mail_accounts']);
    }

    public function test_a_signed_instance_can_stage_an_authorized_site_operation(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $siteRoot = '/home/'.$instance->system_user.'/public_html/example.test';
        $arguments = [
            'example.test', 'nginx', 'php', '8.3',
            $siteRoot,
            'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8),
            $siteRoot.'/public',
            '-', '0', 'active', 'system', '-',
        ];
        $payload = $this->payload($instance, 'apply', $arguments);

        $signature = $this->signature($payload, $secret);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $signature])
            ->assertOk()->assertJson(['ok' => true, 'output' => 'authorized-staged']);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $signature])
            ->assertStatus(422);

        $this->assertDatabaseHas('host_broker_operations', [
            'host_instance_id' => $instance->id, 'action' => 'apply', 'status' => 'staged',
        ]);
        $this->assertDatabaseHas('host_broker_resources', [
            'host_instance_id' => $instance->id, 'type' => 'site-domain', 'name' => 'example.test',
        ]);
    }

    public function test_signed_instance_can_request_shared_mail_ssl_without_arguments(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $payload = $this->payload($instance, 'mail-ssl-issue', []);

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $invalid = $this->payload($instance, 'mail-ssl-issue', ['foreign.example.test']);
        $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
            ->assertStatus(422);
    }

    public function test_tampering_with_a_broker_request_is_rejected(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $payload = $this->payload($instance, 'database-remove', ['xp_bad_database', 'xp_bad_user']);
        $signature = $this->signature($payload, $secret);
        $payload['action'] = 'apply';

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $signature])->assertStatus(422);
        $this->assertSame(0, HostBrokerOperation::count());
    }

    public function test_database_export_is_limited_to_a_registered_instance_database(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $database = 'xp_'.substr(str_replace('-', '', $instance->uuid), 0, 6).'_blog';
        (new PDO('sqlite:'.$instance->database_path))->prepare('INSERT INTO site_databases (name, username) VALUES (?, ?)')
            ->execute([$database, $database]);
        $token = str_repeat('a', 32);

        $allowed = $this->payload($instance, 'database-export', ['mariadb', $database, $database, $token]);
        $this->postJson(route('api.host-broker'), $allowed, ['X-XPanel-Signature' => $this->signature($allowed, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $foreign = $this->payload($instance, 'database-export', ['mariadb', 'xp_012345_other', 'xp_012345_other', $token]);
        $this->postJson(route('api.host-broker'), $foreign, ['X-XPanel-Signature' => $this->signature($foreign, $secret)])
            ->assertStatus(422);
        $invalidToken = $this->payload($instance, 'database-export-remove', ['../other']);
        $this->postJson(route('api.host-broker'), $invalidToken, ['X-XPanel-Signature' => $this->signature($invalidToken, $secret)])
            ->assertStatus(422);
    }

    public function test_git_deploy_is_scoped_to_registered_parent_and_subdomain_sites(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $prefix = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6);
        $childUser = $prefix.'2'.substr(hash('sha256', 'blog.example.test'), 0, 8);
        $childRoot = '/home/'.$instance->system_user.'/public_html/blog.example.test';
        (new PDO('sqlite:'.$instance->database_path))->prepare(
            'INSERT INTO sites (domain, web_server, type, php_version, document_root, system_user, public_path) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute(['blog.example.test', 'nginx', 'php', '8.3', $childRoot, $childUser, '']);

        $arguments = ['blog.example.test', $childRoot, 'https://github.com/example/child.git', 'main', $childUser, 'private', str_repeat('a', 40)];
        $allowed = $this->payload($instance, 'git-deploy', $arguments);
        $this->postJson(route('api.host-broker'), $allowed, ['X-XPanel-Signature' => $this->signature($allowed, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $preview = $this->payload($instance, 'git-preview', array_slice($arguments, 0, 6));
        $this->postJson(route('api.host-broker'), $preview, ['X-XPanel-Signature' => $this->signature($preview, $secret)])
            ->assertOk();
        $file = $this->payload($instance, 'git-preview-file', [...$arguments, 'index.php']);
        $this->postJson(route('api.host-broker'), $file, ['X-XPanel-Signature' => $this->signature($file, $secret)])
            ->assertOk();
        $invalidCommit = $this->payload($instance, 'git-preview-file', [...array_slice($arguments, 0, 6), 'invalid', 'index.php']);
        $this->postJson(route('api.host-broker'), $invalidCommit, ['X-XPanel-Signature' => $this->signature($invalidCommit, $secret)])
            ->assertStatus(422);

        $remove = $this->payload($instance, 'git-remove', ['blog.example.test']);
        $this->postJson(route('api.host-broker'), $remove, ['X-XPanel-Signature' => $this->signature($remove, $secret)])
            ->assertOk();

        $key = $this->payload($instance, 'git-key-generate', ['blog.example.test', $childUser]);
        $this->postJson(route('api.host-broker'), $key, ['X-XPanel-Signature' => $this->signature($key, $secret)])
            ->assertOk();

        foreach ([
            ['other.example.test', $childRoot, $arguments[2], 'main', $childUser, 'private', str_repeat('a', 40)],
            ['blog.example.test', $childRoot, 'https://127.0.0.1/repo.git', 'main', $childUser, 'private', str_repeat('a', 40)],
            ['blog.example.test', '/home/another/public_html/blog.example.test', $arguments[2], 'main', $childUser, 'private', str_repeat('a', 40)],
        ] as $invalidArguments) {
            $invalid = $this->payload($instance, 'git-deploy', $invalidArguments);
            $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
                ->assertStatus(422);
        }
    }

    public function test_git_deploy_reaches_the_instance_helper_with_a_long_running_timeout(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $root = '/home/'.$instance->system_user.'/public_html/example.test';
        $user = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $arguments = ['example.test', $root, 'https://github.com/example/site.git', 'main', $user, 'public', str_repeat('a', 40)];
        config()->set('xpanel.native_hosting.apply_system_changes', true);
        config()->set('xpanel.host_instances.broker_helper', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh');
        $commands = $this->mock(ServerCommandRunner::class);
        $commands->shouldReceive('run')->once()->with([
            'sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh', 'inspect',
            $instance->uuid, $instance->system_user, $instance->instance_root, 'site', 'example.test', '',
        ], null, 15)->andReturn(json_encode(['document_root' => $root, 'system_user' => $user]));
        $commands->shouldReceive('run')->once()->with([
            'sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh', 'execute',
            $instance->uuid, $instance->system_user, $instance->release_path, $instance->instance_root,
            'git-deploy', ...$arguments,
        ], null, 1800)->andReturn('commit='.str_repeat('a', 40));

        $payload = $this->payload($instance, 'git-deploy', $arguments);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'commit='.str_repeat('a', 40));
    }

    public function test_predeploy_backup_accepts_only_registered_instance_databases(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $prefix = 'xp_'.substr(str_replace('-', '', $instance->uuid), 0, 6).'_';
        $database = $prefix.'site';
        (new PDO('sqlite:'.$instance->database_path))->prepare('INSERT INTO site_databases (name, username) VALUES (?, ?)')
            ->execute([$database, $database]);
        $arguments = ['example.test', '/home/'.$instance->system_user.'/public_html/example.test', '01234567-89ab-4def-8abc-0123456789ab'];

        $allowed = $this->payload($instance, 'backup-create', $arguments);
        $allowed['input'] = base64_encode("mariadb\t{$database}\t{$database}\n");
        $this->postJson(route('api.host-broker'), $allowed, ['X-XPanel-Signature' => $this->signature($allowed, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $foreign = $this->payload($instance, 'backup-create', $arguments);
        $foreign['input'] = base64_encode("mariadb\txp_ffffff_other\txp_ffffff_other\n");
        $this->postJson(route('api.host-broker'), $foreign, ['X-XPanel-Signature' => $this->signature($foreign, $secret)])
            ->assertStatus(422);

        $invalidRoot = $this->payload($instance, 'backup-create', ['example.test', '/home/another/public_html/example.test', $arguments[2]]);
        $this->postJson(route('api.host-broker'), $invalidRoot, ['X-XPanel-Signature' => $this->signature($invalidRoot, $secret)])
            ->assertStatus(422);
    }

    public function test_instance_can_restore_and_delete_only_its_site_backup(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $root = '/home/'.$instance->system_user.'/public_html/example.test';
        $user = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $token = '01234567-89ab-4def-8abc-0123456789ab';

        foreach ([
            ['backup-restore', ['example.test', $root, $token, $user]],
            ['backup-delete', ['example.test', $token]],
        ] as [$action, $arguments]) {
            $payload = $this->payload($instance, $action, $arguments);
            $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
                ->assertOk()->assertJsonPath('output', 'authorized-staged');
        }

        foreach ([
            ['backup-restore', ['example.test', $root, $token, 'xpsforeign123456789']],
            ['backup-delete', ['foreign.example.test', $token]],
        ] as [$action, $arguments]) {
            $payload = $this->payload($instance, $action, $arguments);
            $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
                ->assertStatus(422);
        }
    }

    public function test_ssh_access_sync_is_limited_to_a_site_owned_by_the_instance(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $siteRoot = '/home/'.$instance->system_user.'/public_html/example.test';
        $arguments = [$siteUser, $siteRoot, '0', '0', '0', '1'];
        $payload = $this->payload($instance, 'access-sync', $arguments);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk();

        $arguments[1] = '/home/'.$instance->system_user.'/public_html/other.test';
        $foreign = $this->payload($instance, 'access-sync', $arguments);
        $this->postJson(route('api.host-broker'), $foreign, ['X-XPanel-Signature' => $this->signature($foreign, $secret)])
            ->assertStatus(422);

        $arguments = [$siteUser, $siteRoot, '0', '0', '0', '2'];
        $invalid = $this->payload($instance, 'access-sync', $arguments);
        $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
            ->assertStatus(422);
    }

    public function test_access_staging_preparation_is_limited_to_the_owned_site(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $siteRoot = '/home/'.$instance->system_user.'/public_html/example.test';
        $payload = $this->payload($instance, 'access-stage-prepare', [$siteUser, $siteRoot]);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk();

        $foreign = $this->payload($instance, 'access-stage-prepare', [$siteUser, '/home/'.$instance->system_user.'/public_html/other.test']);
        $this->postJson(route('api.host-broker'), $foreign, ['X-XPanel-Signature' => $this->signature($foreign, $secret)])
            ->assertStatus(422);
    }

    public function test_node_runtime_and_wildcard_are_reserved_for_the_owning_instance(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $pdo = new PDO('sqlite:'.$instance->database_path);
        $pdo->exec("UPDATE sites SET type = 'node', node_version = '22', runtime_port = 32123, wildcard_domain = 1 WHERE domain = 'example.test'");
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $siteRoot = '/home/'.$instance->system_user.'/public_html/example.test';
        $payload = $this->payload($instance, 'apply', [
            'example.test', 'nginx', 'node', '8.3',
            $siteRoot, $siteUser,
            $siteRoot.'/public', '22', '32123', 'active', 'system', '-',
        ]);

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk();

        $this->assertDatabaseHas('host_broker_resources', ['type' => 'runtime-port', 'name' => '32123']);
        $this->assertDatabaseHas('host_broker_resources', ['type' => 'site-domain', 'name' => '*.example.test']);
    }

    public function test_php_profile_must_match_the_instance_database(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $pdo = new PDO('sqlite:'.$instance->database_path);
        $pdo->exec("INSERT INTO php_profiles (id, php_version, extensions) VALUES (7, '8.3', '[\"curl\",\"mysql\"]')");
        $pdo->exec("UPDATE sites SET php_profile_id = 7 WHERE domain = 'example.test'");
        $siteRoot = '/home/'.$instance->system_user.'/public_html/example.test';
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $arguments = ['example.test', 'nginx', 'php', '8.3', $siteRoot, $siteUser, $siteRoot.'/public', '-', '0', 'active', 'i0123456789ab-p7', 'curl,mysql'];
        $payload = $this->payload($instance, 'apply', $arguments);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])->assertOk();

        $arguments[11] = 'curl';
        $payload = $this->payload($instance, 'apply', $arguments);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])->assertStatus(422);
    }

    public function test_wildcard_certificate_action_is_authorized_without_persisting_its_secret(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        (new PDO('sqlite:'.$instance->database_path))->exec("UPDATE sites SET wildcard_domain = 1 WHERE domain = 'example.test'");
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $payload = $this->payload($instance, 'ssl-wildcard-issue', [
            'example.test', 'nginx', '/home/'.$instance->system_user.'/public_html/example.test/public',
            'admin@example.test', $siteUser,
        ]);
        $payload['input'] = base64_encode("cloudflare-secret-token-value\n");

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk();

        $operation = HostBrokerOperation::latest('id')->firstOrFail();
        $this->assertStringNotContainsString('cloudflare-secret', json_encode($operation->toArray()));
    }

    public function test_certificate_inspection_is_scoped_to_a_site_in_the_instance(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $payload = $this->payload($instance, 'ssl-inspect', ['example.test']);

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk();

        $foreign = $this->payload($instance, 'ssl-inspect', ['foreign.example.test']);
        $this->postJson(route('api.host-broker'), $foreign, ['X-XPanel-Signature' => $this->signature($foreign, $secret)])
            ->assertStatus(422);
    }

    public function test_instance_can_request_its_own_custom_panel_domain(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $payload = $this->payload($instance, 'panel-domain-set', ['panel.customer.test']);

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()
            ->assertJson(['ok' => true, 'output' => 'url=https://panel.customer.test']);

        $this->assertSame('panel.customer.test', $instance->hostingAccount->fresh()->custom_panel_domain);
        $this->assertSame('waiting_dns', $instance->hostingAccount->fresh()->custom_domain_status);
    }

    public function test_engine_status_exposes_only_enabled_supported_engines_without_granting_installation(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $packages = Mockery::mock(NativePackageManager::class);
        $packages->shouldReceive('catalog')->twice()->andReturn([
            ['slug' => 'nginx', 'installed' => true, 'service_active' => true, 'enabled_for_clients' => true, 'version' => '1.24'],
            ['slug' => 'apache', 'installed' => true, 'service_active' => true, 'enabled_for_clients' => false, 'version' => '2.4'],
        ]);
        $this->app->instance(NativePackageManager::class, $packages);

        $nginx = $this->payload($instance, 'engine-status', ['nginx']);
        $this->postJson(route('api.host-broker'), $nginx, ['X-XPanel-Signature' => $this->signature($nginx, $secret)])
            ->assertOk()->assertJson(['output' => "installed=true\nversion=1.24"]);

        $apache = $this->payload($instance, 'engine-status', ['apache']);
        $this->postJson(route('api.host-broker'), $apache, ['X-XPanel-Signature' => $this->signature($apache, $secret)])
            ->assertOk()->assertJson(['output' => "installed=false\nversion="]);

        $install = $this->payload($instance, 'engine-install', ['apache']);
        $this->postJson(route('api.host-broker'), $install, ['X-XPanel-Signature' => $this->signature($install, $secret)])
            ->assertStatus(422);
    }

    public function test_unapproved_backend_cannot_be_applied_even_if_instance_database_requests_it(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        (new PDO('sqlite:'.$instance->database_path))->exec("UPDATE sites SET web_server = 'openlitespeed' WHERE domain = 'example.test'");
        $siteRoot = '/home/'.$instance->system_user.'/public_html/example.test';
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $payload = $this->payload($instance, 'apply', [
            'example.test', 'openlitespeed', 'php', '8.3', $siteRoot, $siteUser,
            $siteRoot.'/public', '-', '0', 'active', 'system', '-',
        ]);

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertStatus(422);

        $restart = $this->payload($instance, 'site-restart', array_slice($payload['arguments'], 0, 6));
        $this->postJson(route('api.host-broker'), $restart, ['X-XPanel-Signature' => $this->signature($restart, $secret)])
            ->assertStatus(422);
    }

    public function test_installed_apache_cannot_be_withdrawn_while_a_managed_site_uses_it(): void
    {
        [$instance] = $this->instanceWithSite();
        (new PDO('sqlite:'.$instance->database_path))->exec("UPDATE sites SET web_server = 'apache' WHERE domain = 'example.test'");

        $this->assertTrue(app(NativePackageManager::class)->isWebServerInUse('apache'));
    }

    public function test_ownership_repairs_are_limited_to_the_instances_registered_site(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $root = '/home/'.$instance->system_user.'/public_html/example.test';
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        foreach ([
            ['ownership-fix', ['example.test', $root, $siteUser], 200],
            ['ownership-sync-path', ['example.test', $root, $siteUser, $root.'/assets/file.txt'], 200],
            ['ownership-sync-tree', ['example.test', $root, $siteUser, $root.'/assets'], 200],
            ['file-permissions-set', ['example.test', $root, $siteUser, $root.'/assets/file.txt', '640'], 200],
            ['file-permissions-set', ['example.test', $root, $siteUser, $root, '777'], 422],
            ['file-permissions-set', ['example.test', $root, $siteUser, $root.'/assets/file.txt', '999'], 422],
            ['ownership-sync-path', ['example.test', $root, $siteUser, '/home/'.$instance->system_user.'/other.txt'], 422],
            ['ownership-sync-path', ['example.test', $root, $siteUser, $root.'/../other.test/file.txt'], 422],
            ['ownership-fix', ['example.test', $root, 'xpsforeign123456789'], 422],
        ] as [$action, $arguments, $status]) {
            $payload = $this->payload($instance, $action, $arguments);
            $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
                ->assertStatus($status);
        }
    }

    public function test_access_removal_is_limited_to_the_instances_registered_site(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $root = '/home/'.$instance->system_user.'/public_html/example.test';
        $siteUser = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        foreach ([
            [[$siteUser, $root], 200],
            [[$siteUser, '/home/'.$instance->system_user.'/public_html/other.test'], 422],
            [[$siteUser, $root.'/../other.test'], 422],
            [['xpsforeign123456789', $root], 422],
        ] as [$arguments, $status]) {
            $payload = $this->payload($instance, 'access-remove', $arguments);
            $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
                ->assertStatus($status);
        }
    }

    public function test_signed_host_can_read_only_its_own_update_status(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $instance->update(['update_status' => 'completed']);
        $payload = $this->payload($instance, 'host-update-status', []);

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', json_encode([
                'current' => 'test', 'prepared' => null, 'status' => 'completed', 'stage' => null,
                'message' => null, 'error' => null,
            ]));

        $invalid = $this->payload($instance, 'host-update-status', ['another-instance']);
        $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
            ->assertStatus(422);
    }

    public function test_resource_snapshot_is_scoped_to_the_registered_site(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $root = '/home/'.$instance->system_user.'/public_html/example.test';
        $user = 'xps'.substr(str_replace('-', '', $instance->uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $payload = $this->payload($instance, 'resource-snapshot', ['example.test', $root, $user, 'nginx']);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $database = 'xp_'.substr(str_replace('-', '', $instance->uuid), 0, 6).'_blog';
        (new PDO('sqlite:'.$instance->database_path))->prepare('INSERT INTO site_databases (name, username) VALUES (?, ?)')
            ->execute([$database, $database]);
        $withDatabase = $this->payload($instance, 'resource-snapshot', ['example.test', $root, $user, 'nginx', $database]);
        $this->postJson(route('api.host-broker'), $withDatabase, ['X-XPanel-Signature' => $this->signature($withDatabase, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $foreign = $this->payload($instance, 'resource-snapshot', ['other.test', $root, $user, 'nginx']);
        $this->postJson(route('api.host-broker'), $foreign, ['X-XPanel-Signature' => $this->signature($foreign, $secret)])
            ->assertStatus(422);
        $foreignDatabase = $this->payload($instance, 'resource-snapshot', ['example.test', $root, $user, 'nginx', 'xp_'.substr(str_replace('-', '', $instance->uuid), 0, 6).'_other']);
        $this->postJson(route('api.host-broker'), $foreignDatabase, ['X-XPanel-Signature' => $this->signature($foreignDatabase, $secret)])
            ->assertStatus(422);
    }

    public function test_only_the_signed_instance_can_set_an_allowed_traffic_rate(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $payload = $this->payload($instance, 'traffic-rate-set', ['reduced']);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $invalid = $this->payload($instance, 'traffic-rate-set', ['unlimited']);
        $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
            ->assertStatus(422);
        $this->assertDatabaseHas('host_broker_operations', [
            'host_instance_id' => $instance->id, 'action' => 'traffic-rate-set', 'status' => 'staged',
        ]);
    }

    public function test_analytics_can_read_only_a_log_owned_by_the_instance(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $payload = $this->payload($instance, 'access-log-read', ['example.test', 'nginx']);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'authorized-staged');

        $foreign = $this->payload($instance, 'access-log-read', ['other.test', 'nginx']);
        $this->postJson(route('api.host-broker'), $foreign, ['X-XPanel-Signature' => $this->signature($foreign, $secret)])
            ->assertStatus(422);
    }

    public function test_signed_host_can_request_its_own_update_without_arguments(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $this->mock(HostUpdateCoordinator::class)->shouldReceive('start')->once()->withArgs(
            fn (HostInstance $candidate) => $candidate->is($instance)
        );
        $payload = $this->payload($instance, 'host-update-start', []);

        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'started');

        $invalid = $this->payload($instance, 'host-update-start', ['other']);
        $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
            ->assertStatus(422);
    }

    public function test_signed_host_can_start_only_its_own_archive_worker(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        config()->set('xpanel.host_instances.helper', '/opt/xpanel-vps/scripts/xpanel-instance-helper.sh');
        $this->mock(ServerCommandRunner::class)->shouldReceive('run')->once()
            ->with(['sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-instance-helper.sh', 'host-archive-worker-start', $instance->uuid])
            ->andReturn('started');

        $payload = $this->payload($instance, 'host-archive-worker-start', []);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'started');

        $invalid = $this->payload($instance, 'host-archive-worker-start', ['another-instance']);
        $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
            ->assertStatus(422);
    }

    public function test_codex_login_status_uses_scoped_broker_helper_without_audit_rows(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        config()->set('xpanel.host_instances.broker_helper', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh');
        $this->mock(ServerCommandRunner::class)->shouldReceive('run')->once()
            ->with([
                'sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh', 'execute',
                $instance->uuid, $instance->system_user, $instance->release_path, $instance->instance_root,
                'codex-auth-status',
            ], null, 30)->andReturn('disconnected');

        $payload = $this->payload($instance, 'codex-auth-status', []);
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', 'disconnected');
        $this->assertDatabaseCount('host_broker_operations', 0);
    }

    public function test_codex_installation_is_optional_and_scoped_to_an_active_instance(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        config()->set('xpanel.native_hosting.apply_system_changes', true);
        config()->set('xpanel.host_instances.broker_helper', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh');
        $commands = $this->mock(ServerCommandRunner::class);
        $command = [
            'sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh', 'execute',
            $instance->uuid, $instance->system_user, $instance->release_path, $instance->instance_root,
        ];
        $commands->shouldReceive('run')->once()->with([...$command, 'codex-install-status'], null, 30)->andReturn('missing');
        $commands->shouldReceive('run')->once()->with([...$command, 'codex-install-start'], null, 600)->andReturn('installing');

        foreach (['codex-install-status' => 'missing', 'codex-install-start' => 'installing'] as $action => $expected) {
            $payload = $this->payload($instance, $action, []);
            $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
                ->assertOk()->assertJsonPath('output', $expected);
        }

        $invalid = $this->payload($instance, 'codex-install-start', ['unexpected']);
        $this->postJson(route('api.host-broker'), $invalid, ['X-XPanel-Signature' => $this->signature($invalid, $secret)])
            ->assertStatus(422);
    }

    public function test_codex_job_cannot_target_an_unregistered_site_or_another_account(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $job = '01234567-89ab-4def-8abc-0123456789ab';
        foreach (['/home/another/public_html/example.test', '/home/'.$instance->system_user.'/public_html/other.test'] as $directory) {
            $payload = $this->payload($instance, 'codex-job-start', [$directory, $job, 'new']);
            $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
                ->assertStatus(422);
        }
    }

    public function test_codex_job_for_a_registered_site_passes_the_prompt_to_the_scoped_helper(): void
    {
        [$instance, $secret] = $this->instanceWithSite();
        $directory = '/home/'.$instance->system_user.'/public_html/example.test';
        $job = '01234567-89ab-4def-8abc-0123456789ab';
        config()->set('xpanel.native_hosting.apply_system_changes', true);
        config()->set('xpanel.host_instances.broker_helper', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh');
        $this->mock(HostInstanceDatabaseReader::class)->shouldReceive('query')->once()
            ->withArgs(fn (HostInstance $candidate, string $kind, string $domain, string $second) =>
                $candidate->is($instance) && $kind === 'site' && $domain === 'example.test' && $second === '')
            ->andReturn(['document_root' => $directory]);
        $this->mock(ServerCommandRunner::class)->shouldReceive('run')->once()
            ->with([
                'sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-host-broker-helper.sh', 'execute',
                $instance->uuid, $instance->system_user, $instance->release_path, $instance->instance_root,
                'codex-job-start', $directory, $job, 'new',
            ], 'Revisa el sitio', 600)->andReturn($job);

        $payload = $this->payload($instance, 'codex-job-start', [$directory, $job, 'new']);
        $payload['input'] = base64_encode('Revisa el sitio');
        $this->postJson(route('api.host-broker'), $payload, ['X-XPanel-Signature' => $this->signature($payload, $secret)])
            ->assertOk()->assertJsonPath('output', $job);
    }

    public function test_update_claim_prevents_duplicate_requests_and_recovers_stale_work(): void
    {
        [$instance] = $this->instanceWithSite();
        config()->set('xpanel.native_hosting.apply_system_changes', true);
        config()->set('xpanel.host_instances.helper', '/opt/xpanel-vps/scripts/xpanel-instance-helper.sh');
        $this->mock(ServerCommandRunner::class)->shouldReceive('run')->twice()
            ->with(['sudo', '-n', '/opt/xpanel-vps/scripts/xpanel-instance-helper.sh', 'host-update-start', $instance->uuid])
            ->andReturn('started=unit');
        $updates = app(HostUpdateCoordinator::class);

        $updates->start($instance);
        $this->assertSame('pending', $instance->fresh()->update_status);
        $this->assertSame('queued', $instance->fresh()->update_stage);
        try {
            $updates->start($instance);
            $this->fail('La segunda actualización debió rechazarse.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('en curso', $exception->getMessage());
        }

        $instance->update(['update_started_at' => now()->subHours(3)]);
        $this->assertSame('failed', $updates->status($instance->fresh())['status']);
        $updates->start($instance->fresh());
        $this->assertSame('pending', $instance->fresh()->update_status);
    }

    public function test_queued_update_that_never_started_expires_after_five_minutes(): void
    {
        [$instance] = $this->instanceWithSite();
        $instance->update([
            'update_status' => 'pending',
            'update_stage' => 'queued',
            'update_started_at' => now()->subMinutes(6),
        ]);

        $status = app(HostUpdateCoordinator::class)->status($instance->fresh());

        $this->assertSame('failed', $status['status']);
        $this->assertStringContainsString('cinco minutos', $status['error']);
    }

    public function test_admin_can_poll_the_live_stage_but_client_cannot(): void
    {
        [$instance] = $this->instanceWithSite();
        $instance->update([
            'update_status' => 'running', 'update_stage' => 'php', 'update_started_at' => now(),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'admin')->getJson(route('admin.instances.update-status', $instance))
            ->assertOk()->assertJsonPath('stage', 'php')
            ->assertJsonPath('message', 'Instalando dependencias PHP')
            ->assertJsonPath('current', 'test');

        auth('admin')->logout();
        $this->actingAs($instance->tenant->user, 'web')
            ->getJson(route('admin.instances.update-status', $instance))->assertUnauthorized();
    }

    public function test_update_worker_finishes_after_preparing_and_applying_only_one_instance(): void
    {
        [$instance] = $this->instanceWithSite();
        $instance->update(['update_status' => 'pending', 'update_stage' => 'queued', 'update_started_at' => now()]);
        $this->mock(HostReleaseManager::class)->shouldReceive('prepareLatest')->once()
            ->withArgs(function ($callback) use ($instance): bool {
                $callback('php');
                $this->assertSame('php', $instance->fresh()->update_stage);

                return true;
            })->andReturn('2597ed78245e');
        $this->mock(HostInstanceUpdater::class)->shouldReceive('updateToCurrent')->once()
            ->withArgs(fn (HostInstance $candidate) => $candidate->is($instance))
            ->andReturn(true);

        app(HostUpdateCoordinator::class)->perform($instance->fresh());

        $this->assertSame('completed', $instance->fresh()->update_status);
        $this->assertSame('finished', $instance->fresh()->update_stage);
    }

    private function instanceWithSite(): array
    {
        $uuid = '01234567-89ab-cdef-8123-456789abcdef';
        $secret = str_repeat('a', 64);
        $user = User::factory()->create(['role' => 'client']);
        $tenant = Tenant::create(['name' => 'Broker', 'domain' => 'broker.test', 'user_id' => $user->id, 'status' => 'active']);
        $account = HostingAccount::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id' => $tenant->id,
            'name' => 'Hosting broker',
            'status' => 'active',
        ]);
        $instanceRoot = str_replace('\\', '/', $this->root).'/'.$uuid;
        File::ensureDirectoryExists($instanceRoot.'/database');
        $database = $instanceRoot.'/database/database.sqlite';
        $pdo = new PDO('sqlite:'.$database);
        $pdo->exec('CREATE TABLE php_profiles (id INTEGER PRIMARY KEY, php_version TEXT, extensions TEXT)');
        $pdo->exec("CREATE TABLE sites (id INTEGER PRIMARY KEY, domain TEXT, web_server TEXT, type TEXT, php_version TEXT, php_profile_id INTEGER, document_root TEXT, system_user TEXT, public_path TEXT, node_version TEXT, runtime_port INTEGER, wildcard_domain INTEGER DEFAULT 0, status TEXT DEFAULT 'active')");
        $pdo->exec('CREATE TABLE site_databases (id INTEGER PRIMARY KEY, name TEXT, username TEXT)');
        $pdo->exec('CREATE TABLE mail_accounts (id INTEGER PRIMARY KEY, email TEXT)');
        $siteUser = 'xps'.substr(str_replace('-', '', $uuid), 0, 6).'1'.substr(hash('sha256', 'example.test'), 0, 8);
        $statement = $pdo->prepare('INSERT INTO sites (domain, web_server, type, php_version, document_root, system_user, public_path) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $statement->execute(['example.test', 'nginx', 'php', '8.3', '/home/xhi0123456789ab/public_html/example.test', $siteUser, 'public']);

        $instance = HostInstance::create([
            'tenant_id' => $tenant->id, 'hosting_account_id' => $account->id,
            'uuid' => $uuid, 'panel_domain' => 'panel.broker.test',
            'access_port' => 10000,
            'system_user' => 'xhi0123456789ab', 'release_path' => '/opt/xpanel-host/releases/test',
            'instance_root' => $instanceRoot, 'database_path' => $database, 'broker_secret' => $secret,
            'php_version' => '8.3', 'status' => 'active',
        ]);

        return [$instance, $secret];
    }

    private function payload(HostInstance $instance, string $action, array $arguments): array
    {
        return [
            'instance_id' => $instance->uuid, 'request_id' => bin2hex(random_bytes(16)),
            'timestamp' => time(), 'action' => $action, 'arguments' => $arguments, 'input' => null,
        ];
    }

    private function signature(array $payload, string $secret): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $secret);
    }
}
