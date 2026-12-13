<?php
declare(strict_types=1);
require $argv[1];

use GalacticShrine\Ender\Application\SqlConfigurationStore;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;

$parameters = json_decode(base64_decode($argv[2], true), true, flags: JSON_THROW_ON_ERROR);
// Credentials are inherited from the disposable test process, never passed on the command line.
if ($parameters['driver'] === 'pdo_mysql') {
    $parameters['user'] = getenv('ENDER_TEST_CONFIG_MYSQL_USER');
    $parameters['password'] = getenv('ENDER_TEST_CONFIG_MYSQL_PASSWORD');
}
$database = ConnectionFactory::Create($parameters);
$store = new SqlConfigurationStore($database);
fwrite(STDOUT, "ready\n"); fflush(STDOUT); fgets(STDIN);
try {
    $data = ['schema' => 1, 'parameters' => ['framework' => ['name' => $argv[4]]], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []];
    $store->Save($argv[3], 1, $data);
    echo "saved\n";
} catch (StorageConflictException) { echo "conflict\n"; }
finally { $database->close(); }
