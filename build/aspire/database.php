<?php
/**
 * Database configuration for the Aspire development container: the AppHost
 * (apphost.cs) provides the connection through MISP_DB_* variables.
 */
class DATABASE_CONFIG
{
    public $default = [];

    public function __construct()
    {
        $postgres = getenv('MISP_DB_ENGINE') === 'postgres';
        $this->default = [
            'datasource' => $postgres
                ? 'Database/PostgresObserverExtended'
                : 'Database/MysqlObserverExtended',
            'persistent' => false,
            'host' => getenv('MISP_DB_HOST'),
            'port' => (int)getenv('MISP_DB_PORT'),
            'login' => getenv('MISP_DB_USER'),
            'password' => getenv('MISP_DB_PASSWORD'),
            'database' => getenv('MISP_DB_NAME'),
            'prefix' => '',
            'encoding' => $postgres
                ? 'utf8'
                : 'utf8mb4 COLLATE utf8mb4_unicode_ci',
            'flags' => [
                PDO::ATTR_STRINGIFY_FETCHES => true,
            ],
        ];
        if ($postgres) {
            $this->default['schema'] = 'public';
        }
    }
}
