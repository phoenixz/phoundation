<?php

/**
 * Class DataStores
 *
 * This class is the quick access to all database connectors, SQL or NoSQL alike
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Databases
 */


declare(strict_types=1);

namespace Phoundation\Databases;

use Phoundation\Cache\Cache;
use Phoundation\Cache\Enums\EnumCacheGroups;
use Phoundation\Cache\Interfaces\CacheInterface;
use Phoundation\Data\Traits\TraitStaticMethodNew;
use Phoundation\Databases\Connectors\Connectors;
use Phoundation\Databases\Connectors\Interfaces\ConnectorInterface;
use Phoundation\Databases\Connectors\Interfaces\ConnectorsInterface;
use Phoundation\Databases\ElasticSearch\ElasticSearch;
use Phoundation\Databases\FileDb\FileDb;
use Phoundation\Databases\Interfaces\DatabaseInterface;
use Phoundation\Databases\Memcached\Interfaces\ElasticSearchInterface;
use Phoundation\Databases\Memcached\Interfaces\MemcachedInterface;
use Phoundation\Databases\Memcached\Memcached;
use Phoundation\Databases\MongoDb\MongoDb;
use Phoundation\Databases\NullDb\NullDb;
use Phoundation\Databases\Redis\Interfaces\RedisInterface;
use Phoundation\Databases\Redis\Redis;
use Phoundation\Databases\Sql\Interfaces\SqlInterface;
use Phoundation\Databases\Sql\Sql;
use Phoundation\Exception\OutOfBoundsException;

class Databases
{
    use TraitStaticMethodNew;


    /**
     * The register with all database connections
     *
     * @var array $databases
     */
    protected static array $databases = [];

    /**
     * Database connectors handler
     *
     * @var ConnectorsInterface $connectors
     */
    protected static ConnectorsInterface $connectors;


    /**
     * Returns an array with the available drivers
     *
     * @return array
     */
    public static function getDrivers(): array
    {
        return [
            'null',
            'file',
            'mysql',
            'cache',
            'redis',
            'mongo',
            'memcached',
            'elasticsearch',
        ];
    }


    /**
     * Returns a (cached) connector object for the specified connector name
     *
     * If the object already exists in the connectors list, it will return the cached connector instead.
     *
     * @param ConnectorInterface|string $connector
     *
     * @return ConnectorInterface
     */
    public static function getConnectorObject(ConnectorInterface|string $connector): ConnectorInterface
    {
        if ($connector instanceof ConnectorInterface) {
            if (!Databases::getConnectorsObject()->keyExists($connector->getDisplayName())) {
                Databases::getConnectorsObject()->add($connector, $connector->getDisplayName());
            }

            // The specified connector is already an object, return it
            return $connector;
        }

        if (!$connector) {
            throw new OutOfBoundsException(tr('Cannot return Connector object because no connector name is specified'));
        }

        // Connectors::get() will automatically load the required connector object if it  is not loaded yet
        return Databases::getConnectorsObject()->get($connector);
    }


    /**
     * Returns the database connectors object
     *
     * @return ConnectorsInterface
     */
    public static function getConnectorsObject(): ConnectorsInterface
    {
        if (empty(Databases::$connectors)) {
            Databases::$connectors = Connectors::new();
        }

        return Databases::$connectors;
    }


    /**
     * Returns a Database connector for the specified connector
     *
     * @param ConnectorInterface $connector
     * @param bool               $connect
     * @param bool               $use_database
     *
     * @return DatabaseInterface
     */
    public static function fromConnector(ConnectorInterface $connector, bool $connect = true, bool $use_database = true): DatabaseInterface
    {
        return match ($connector->getType()) {
            'sql'           => Databases::getSql($connector, $connect, $use_database),
            'null'          => Databases::getNullDb($connector, $connect, $use_database),
            'file'          => Databases::getFileDb($connector, $connect, $use_database),
            'mongo'         => Databases::getMongo($connector, $connect, $use_database),
            'redis'         => Databases::getRedis($connector, $connect, $use_database),
            'memcached'     => Databases::getMemcached($connector, $connect, $use_database),
            'elasticsearch' => Databases::getElasticSearch($connector, $connect, $use_database),
            default         => throw new OutOfBoundsException(tr('Unknown connector type ":type" specified', [
                ':type' => $connector->getType()
            ])),
        };
    }


    /**
     * Returns a database object for the specified database connector
     *
     * @param ConnectorInterface|string $connector    ["system"] The name of the connector to return
     * @param string                    $class
     * @param bool                      $connect      [true]     If true, will automatically connect to the database service configured in the requested
     *                                                           connector
     * @param bool                      $use_database [true]     If true, will automatically use the database configured in the requested connector
     *
     * @return SqlInterface|RedisInterface|MemcachedInterface|MongoDb|FileDb|NullDb|ElasticSearchInterface
     */
    protected static function getDatabase(ConnectorInterface|string $connector, string $class, bool $connect = true, bool $use_database = true): SqlInterface|RedisInterface|MemcachedInterface|MongoDb|FileDb|NullDb|ElasticSearchInterface
    {
        $_connector     = Databases::getConnectorObject($connector);
        $connector_name = $_connector->getDisplayName();

        if (!array_key_exists($connector_name, Databases::$databases)) {
            // This connector  is not registered yet, so connect and add it to the "connectors" list
            Databases::$databases[$connector_name] = new $class($_connector, $connect, $use_database);
        }

        // The requested connector already exists in the list. If we have $connect = true, make sure that that current connector is connected to its database!
        $_return = Databases::$databases[$connector_name];

        // Upon returning the connector, should it already have established a connection to the database? If so, ensure connection here.
        if ($connect) {
            // The ->connect() method of each database driver should in principle check if already connected before trying to connect, check anyway in case.
            if (!$_return->isConnected()) {
                $_return->connect();
            }
        }

        return $_return;
    }


    /**
     * Access SQL database connectors
     *
     * @param EnumCacheGroups|string $connector_name
     * @param bool                   $allow_alternate_connector
     *
     * @return CacheInterface
     */
    public static function getCache(EnumCacheGroups|string $connector_name, bool $allow_alternate_connector = true): CacheInterface
    {
        if (!$connector_name) {
            // Default to system connector
            $connector_name = 'cache';
        }

        if ($connector_name instanceof EnumCacheGroups) {
            $connector_name = $connector_name->value;
        }

        if (!array_key_exists($connector_name, Databases::$databases)) {
            // This connector  is not registered yet, so connect and add it to the "connectors" list
            Databases::$databases[$connector_name] = new Cache($connector_name, allow_alternate_connector: $allow_alternate_connector);
        }

        return Databases::$databases[$connector_name];
    }


    /**
     * Access SQL database connectors
     *
     * @param ConnectorInterface|string|null $connector    [null] The name of the connector to return. NULL defaults to "system"
     * @param bool                           $connect      [true] If true, will automatically connect to the database service configured in the requested
     *                                                            connector
     * @param bool                           $use_database [true] If true, will automatically use the database configured in the requested connector
     *
     * @return SqlInterface
     */
    public static function getSql(ConnectorInterface|string|null $connector = null, bool $connect = true, bool $use_database = true): SqlInterface
    {
        if (!$connector) {
            // Default to system connector
            $connector = 'system';
        }

        return Databases::getDatabase($connector, Sql::class, $connect, $use_database);
    }


    /**
     * Access Memcached database connectors
     *
     * @param ConnectorInterface|string $connector
     * @param bool                      $connect
     * @param bool                      $use_database
     *
     * @return MemcachedInterface
     */
    public static function getMemcached(ConnectorInterface|string $connector, bool $connect = true, bool $use_database = true): MemcachedInterface
    {
        return Databases::getDatabase($connector, Memcached::class, $connect, $use_database);
    }


    /**
     * Access ElasticSearch database connectors
     *
     * @param ConnectorInterface|string $connector
     * @param bool                      $connect
     * @param bool                      $use_database
     *
     * @return ElasticSearchInterface
     */
    public static function getElasticSearch(ConnectorInterface|string $connector, bool $connect = true, bool $use_database = true): ElasticSearchInterface
    {
        return Databases::getDatabase($connector, ElasticSearch::class, $connect, $use_database);
    }


    /**
     * Access Redis database connectors
     *
     * @param ConnectorInterface|string $connector
     * @param bool                      $connect
     * @param bool                      $use_database
     *
     * @return RedisInterface
     */
    public static function getRedis(ConnectorInterface|string $connector, bool $connect = true, bool $use_database = true): RedisInterface
    {
        return Databases::getDatabase($connector, Redis::class, $connect, $use_database);
    }


    /**
     * Access Mongo database connectors
     *
     * @param ConnectorInterface|string $connector
     * @param bool                      $connect
     * @param bool                      $use_database
     *
     * @return MongoDb
     */
    public static function getMongo(ConnectorInterface|string $connector, bool $connect = true, bool $use_database = true): MongoDb
    {
        return Databases::getDatabase($connector, MongoDb::class, $connect, $use_database);
    }


    /**
     * Access NullDb database connectors
     *
     * @param ConnectorInterface|string $connector
     * @param bool                      $connect
     * @param bool                      $use_database
     *
     * @return NullDb
     */
    public static function getNullDb(ConnectorInterface|string $connector, bool $connect = true, bool $use_database = true): NullDb
    {
        return Databases::getDatabase($connector, NullDb::class, $connect, $use_database);
    }


    /**
     * Access FileDb database connectors
     *
     * @param ConnectorInterface|string $connector
     * @param bool                      $connect
     * @param bool                      $use_database
     *
     * @return FileDb
     */
    public static function getFileDb(ConnectorInterface|string $connector, bool $connect = true, bool $use_database = true): FileDb
    {
        return Databases::getDatabase($connector, FileDb::class, $connect, $use_database);
    }
}
