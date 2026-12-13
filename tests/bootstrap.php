<?php

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    new Dotenv()->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

// A fresh test database for the run: the tables of the blog (migrations), then the audit tables, which
// audit:schema:update manages. Each test empties the tables (Tests\DemoDatabase).
// a debug kernel rebuilds its container when the configuration or the entities change
$kernel = new Kernel('test', (bool) $_SERVER['APP_DEBUG']);
$application = new Application($kernel);
$application->setAutoExit(false);
foreach ([
    ['command' => 'doctrine:schema:drop', '--full-database' => true, '--force' => true],
    ['command' => 'doctrine:migrations:migrate', '--no-interaction' => true],
    ['command' => 'audit:schema:update', '--force' => true],
] as $command) {
    if (0 !== $application->run(new ArrayInput($command), new NullOutput())) {
        throw new RuntimeException(sprintf('"%s" failed.', $command['command']));
    }
}
$kernel->shutdown();
