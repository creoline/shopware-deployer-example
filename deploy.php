<?php
namespace Deployer;

use Symfony\Component\Console\Output\OutputInterface;

require 'recipe/common.php';

import('deploy_hosts.yml');

set('keep_releases', 3);
add('shared_files', []);
add('shared_dirs', []);
add('writable_dirs', []);

// Hooks
after('deploy:failed', 'deploy:unlock');

add('recipes', ['shopware']);

set('bin/console', '{{bin/php}} {{release_or_current_path}}/bin/console');

set('default_timeout', 3600);

// These files are shared among all releases
set('shared_files', [
    '.env.local',
    'install.lock',
    'public/.htaccess',
    'auth.json',
]);

// These directories are shared among all releases
set('shared_dirs', [
    'config/jwt',
    'files',
    'var/log',
    'public/media',
    'public/thumbnail',
    'public/sitemap',
    'custom/plugins',
    'custom/apps'
]);

// These directories are made writable (the definition of "writable" requires attention).
// Please note that the files in `config/jwt/*` receive special attention in the `sw:writable:jwt` task.
set('writable_dirs', [
    'config/jwt',
    'custom/plugins',
    'files',
    'public/bundles',
    'public/css',
    'public/fonts',
    'public/js',
    'public/media',
    'public/sitemap',
    'public/theme',
    'public/thumbnail',
    'var',
]);

// This task remotely executes the `cache:clear` console command on the target server.
task('sw:cache:clear', static function () {
    writeln("<info>Running cache:clear --no-warmup</info>\n");
    run('cd {{release_path}} && {{bin/console}} cache:clear --no-warmup');
    run('cd {{release_path}} && {{bin/console}} assets:install');
});

// This task remotely executes the cache warmup console commands on the target server, so that the first user, who
// visits the website, doesn't have to wait for the cache to be built up.
task('sw:cache:warmup', static function () {
    writeln("<info>Running cache:warmup</info>\n");
    run('cd {{release_path}} && {{bin/console}} cache:warmup');
});

// This task remotely executes the `database:migrate` console command on the target server.
task('sw:database:migrate', static function () {
    writeln("<info>Running database:migrate --all</info>\n");
    run('cd {{release_path}} && {{bin/console}} database:migrate --all');
})->once();

task('sw:plugin:refresh', function () {
    writeln("<info>Running plugin:refresh</info>\n");
    run('cd {{release_path}} && {{bin/console}} plugin:refresh');
});

task('sw:theme:refresh', function () {
    writeln("<info>Running theme:refresh</info>\n");
    run('cd {{release_path}} && {{bin/console}} theme:refresh');
});

task('sw:theme:compile', function () {
    writeln("<info>create theme folder structure</info>\n");
    $dir = 'public/theme';
    $sharedPath = "{{deploy_path}}/shared";
    $copyVerbosity = output()->getVerbosity() === OutputInterface::VERBOSITY_DEBUG ? 'v' : '';
    // Make sure all path without tailing slash.
    $dir = trim($dir, '/');
    // Check if shared dir does not exist.
    if (!test("[ -d $sharedPath/$dir ]")) {
        // Create shared dir if it does not exist.
        run("mkdir -p $sharedPath/$dir");
    }
    // If release contains shared dir, copy that dir from release to shared.
    if (test("[ -d $(echo {{release_path}}/$dir) ]")) {
        run("cp -r$copyVerbosity {{release_path}}/$dir $sharedPath/" . dirname($dir));
    }
    // Remove from source.
    run("rm -rf {{release_path}}/$dir");
    // Create path to shared dir in release dir if it does not exist.
    // Symlink will not create the path and will fail otherwise.
    run("mkdir -p `dirname {{release_path}}/$dir`");
    // Symlink shared dir to release dir
    run("{{bin/symlink}} $sharedPath/$dir {{release_path}}/$dir");

    writeln("<info>Running theme:compile</info>\n");
    run('cd {{release_path}} && {{bin/console}} theme:compile');
})->select('type=main');

task('sw:plugin:update:all', static function () {
    writeln("<info>Running plugin updates</info>\n");
    run("cd {{release_path}} && {{bin/console}} plugin:update:all");
})->once();

task('sw:writable:jwt', static function () {
    writeln("<info>Running chmod -R 660 config/jwt/*</info>\n");
    run('cd {{release_path}} && chmod -R 660 config/jwt/*');
});

// This task uploads the whole workspace to the target server
task('deploy:update_code', static function () {
    upload('.', '{{release_path}}',
        [
            'options' => [
                "--exclude=.git",
                "--exclude=deploy.php",
                "--exclude=deploy_hosts.yml"
            ]
        ]
    );
});

task('sw:opcache:clear:production', static function () {
    writeln("<info>Running OPcache Clear Prod</info>\n");
    $output = run("curl -sk --fail-with-body --retry 3 --retry-all-errors https://x.x.x.x/prod/opcache.php -H \"Host: www.example.com\" 2>&1");
    writeln($output);
})->select('env=production');

/**
 * Grouped SW deploy tasks.
 */
task('sw:deploy', [
    'sw:database:migrate',
    'sw:plugin:refresh',
    'sw:theme:compile',
    'sw:cache:clear',
    'sw:plugin:update:all',
    'sw:cache:clear',
]);

task('deploy:publish', [
    'deploy:symlink',
    'sw:opcache:clear:production',
    'deploy:unlock',
    'deploy:cleanup',
    'deploy:success',
]);

task('deploy', [
    'deploy:info',
    'deploy:setup',
    'deploy:lock',
    'deploy:release',
    'deploy:update_code',
    'deploy:shared',
    'deploy:writable',
    'sw:deploy',
    'deploy:clear_paths',
    'sw:cache:warmup',
    'sw:writable:jwt',
    'deploy:publish',
]);

task('sw-build-without-db:get-remote-config', static function () {
    if (!test('[ -d {{current_path}} ]')) {
        return;
    }
    within('{{deploy_path}}/current', function () {
        writeln("<info>Running bundle:dump</info>\n");
        run('{{bin/php}} ./bin/console bundle:dump');
        download('{{deploy_path}}/current/var/plugins.json', './var/');

        writeln("<info>Running theme:dump</info>\n");
        run('{{bin/php}} ./bin/console theme:dump -n');
        download('{{deploy_path}}/current/files/theme-config', './files/');

        writeln("<info>Download Plugins</info>\n");
        download('{{deploy_path}}/current/custom/plugins/.', './custom/plugins/');
        download('{{deploy_path}}/current/custom/apps/.', './custom/apps/');
    });
});

task('sw-build-without-db:build', static function () {
    writeln("<info>Running CI=1 SHOPWARE_SKIP_BUNDLE_DUMP=1 SHOPWARE_SKIP_THEME_COMPILE=1 bin/build-js.sh</info>\n");
    runLocally('CI=1 SHOPWARE_SKIP_BUNDLE_DUMP=1 SHOPWARE_SKIP_THEME_COMPILE=1 bin/build-js.sh');
});

task('sw-build-without-db', [
    'sw-build-without-db:get-remote-config',
    'sw-build-without-db:build',
])->once();

before('deploy:update_code', 'sw-build-without-db');
