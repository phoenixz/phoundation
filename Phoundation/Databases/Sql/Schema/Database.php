<?php

/**
 * class Database
 *
 *
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Databases
 */


declare(strict_types=1);

namespace Phoundation\Databases\Sql\Schema;

use Phoundation\Core\Log\Log;
use Phoundation\Data\DataEntries\Interfaces\IdentifierInterface;
use Phoundation\Data\Interfaces\IteratorInterface;
use Phoundation\Databases\Export;
use Phoundation\Databases\Import;
use Phoundation\Databases\Sql\Exception\SqlException;
use Phoundation\Databases\Sql\Exception\SqlNoDatabaseSelectedException;
use Phoundation\Databases\Sql\Exception\SqlTableDoesNotExistException;
use Phoundation\Databases\Sql\Schema\Interfaces\DatabaseInterface;
use Phoundation\Databases\Sql\Schema\Interfaces\TableInterface;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Exception\UnderConstructionException;
use Phoundation\Filesystem\PhoFile;


class Database extends SchemaAbstract implements DatabaseInterface
{
    /**
     * The columns for this database
     *
     * @var array $columns
     */
    protected array $columns = [];

    /**
     * The indices for this database
     *
     * @var array $indices
     */
    protected array $indices = [];

    /**
     * The tables for this schema
     *
     * @var array $tables
     */
    protected array $tables = [];


    /**
     * Returns the database name
     *
     * @return string|null
     */
    public function getName(): ?string
    {
        // This object represents a specific database, which may not (yet) exist or be selected
        return $this->name;
    }


    /**
     * Sets the database name
     *
     * This will effectively rename the database. Since MySQL does not support renaming operations, this requires dumping the entire database and importing
     * it under the new name and dropping the original. Depending on your database size, this may take a while!
     *
     * @param string|null $name The new name for the database
     *
     * @return static
     */
    public function setName(?string $name): static
    {
        throw new UnderConstructionException(tr('Cannot set database name yet, this would rename the database'));
    }


    /**
     * Creates this database
     *
     * Throws an SqlException if the database already exists
     *
     * @param bool $use [true] If true, the new database will be selected after it has been created
     *
     * @return static
     */
    public function create(bool $use = true): static
    {
        if ($this->exists()) {
            throw new SqlException(tr('Cannot create database ":name", it already exists', [
                ':name' => $this->getName(),
            ]));
        }

        Log::action(ts('Creating database ":database" on SQL instance ":instance"', [
            ':instance' => $this->getSqlObject()->getConnector(),
            ':database' => $this->getName()
        ]));

        // This query can only partially use bound variables!
        $this->getSqlObject()->query('CREATE DATABASE `' . $this->getName() . '` DEFAULT CHARSET=:character_set COLLATE=:collate', [
            ':character_set' => $this->configuration['character_set'],
            ':collate'       => $this->configuration['collate'],
        ]);

        if ($use) {
            $this->use($this->getName());
        }

        return $this;
    }


    /**
     * Returns true if the specified database exists
     *
     * @param string|null $name [null] The database name to check for. If not specified, the name of this database will be used instead
     *
     * @return bool
     */
    public function exists(?string $name = null): bool
    {
        $name = $name ?: $this->getName();

        if ($name === null) {
            throw new SqlNoDatabaseSelectedException('Cannot check if database exists, no database selected or specified');
        }

        // If this query returns nothing, the database does not exist. If it returns anything, it does exist.
        return (bool) $this->getSqlObject()->getRow('SHOW DATABASES LIKE :name', [':name' => $name]);
    }


    /**
     * Selects the specified database
     *
     * @param string $name The name of the database to select
     *
     * @return static
     */
    protected function use(string $name): static
    {
        $this->getSqlObject()->use($name);
        return $this;
    }


    /**
     * Drops this database
     *
     * @return static
     */
    public function drop(): static
    {
        // This query cannot use bound variables!
        Log::warning(ts('Dropping database ":database" on SQL instance ":instance"', [
            ':instance' => $this->getSqlObject()->getConnector(),
            ':database' => $this->getName(),
        ]), 5);

        $this->getSqlObject()->query('DROP DATABASE IF EXISTS `' . $this->getName() . '`');
        return $this;
    }


    /**
     * Returns a new Table object for the specified table in this database
     *
     * @param string $name The name of the table for which the Table object will be returned
     *
     * @return TableInterface
     */
    public function getTableObject(string $name): TableInterface
    {
        // Always return a Table object, even if the table does not (yet) exist. Inits depend on this to drop and
        // (re)create tables, which is what makes them safe to re-run. Use TableInterface::exists() to check if the
        // table exists
        return new Table($name, $this->getSqlObject(), $this);
    }


    /**
     * Loads the table parameters from the database
     *
     * Not yet implemented, this method currently does nothing
     *
     * @param IdentifierInterface|array|string|int|null $identifiers [null]  Unused
     * @param bool                                      $like        [false] Unused
     *
     * @return static
     */
    public function load(IdentifierInterface|array|string|int|null $identifiers = null, bool $like = false): static
    {
        // Load columns & indices data
        // TODO Implement
        return $this;
    }


    /**
     * Renames this database
     *
     * Creates the target database, moves all tables to it, then drops this database. If the target database already exists, an OutOfBoundsException is
     * thrown unless FORCE is enabled, in which case the target database is dropped first
     *
     * @param string $database_name The new name for this database
     *
     * @return static The Database object for the renamed database
     *
     * @see https://www.atlassian.com/data/admin/how-to-rename-a-database-in-mysql
     */
    public function rename(string $database_name): static
    {
        $tables = $this->getTables();
        $target = Database::new($database_name, $this->getSqlObject(), $this->_parent);

        if ($target->exists()) {
            // Target already exists
            if (!FORCE) {
                throw new OutOfBoundsException(tr('Cannot rename database ":from" to ":to", the target database ":database" already exists', [
                    ':from'     => $this->getName(),
                    ':to'       => $database_name,
                    ':database' => $database_name,
                ]));
            }

            $target->drop();
        }

        $target->create();

        foreach ($tables as $table) {
            sql()->query('RENAME TABLE `' . $this->getName() . '`.`' . $table . '` 
                                TO           `' . $database_name . '`.`' . $table . '`');
        }

        // Drop the current database
        $this->drop();

        // Return link to the new target
        return $target;
    }


    /**
     * Copies this database to a new database with the specified name
     *
     * The database is copied by making a complete dump of this database, which is then imported into the new database. If the target database already
     * exists, an OutOfBoundsException is thrown unless FORCE is enabled, in which case the target database is dropped first
     *
     * @param string $database_name        The name for the new database
     * @param int    $timeout       [3600] The timeout in seconds for both the export and the import
     *
     * @return static
     */
    public function copy(string $database_name, int $timeout = 3600): static
    {
        // Export current database
        $_file      = PhoFile::newTemporary();
        $_target    = Database::new($database_name, $this->getSqlObject(), $this->_parent);
        $_connector = $this->getSqlObject()->getConnectorObject();

        if ($_target->exists()) {
            // Target already exists
            if (!FORCE) {
                throw new OutOfBoundsException(tr('Cannot copy database ":from" to ":to", the target database already exists', [
                    ':from' => $this->getName(),
                    ':to'   => $database_name,
                ]));
            }

            $_target->drop();
        }

        $_target->create();

        // Export the current database
        Export::new()
              ->setConnectorObject($_connector)
              ->setDatabase($this->getName())
              ->setTimeout($timeout)
              ->dump($_file);

        // Import dump into new database
        Import::new()
              ->setConnectorObject($_connector)
              ->setDatabase($database_name)
              ->setFileObject($_file)
              ->setTimeout($timeout)
              ->import();

        return $this;
    }


    /**
     * Returns all the tables for this database
     *
     * @return array
     */
    public function getTables(): array
    {
        if (empty($this->tables)) {
            $this->tables = sql()->listKeyValue('SELECT   `INFORMATION_SCHEMA`.`COLUMNS`.`TABLE_NAME` 
                                                 FROM     `INFORMATION_SCHEMA`.`COLUMNS` 
                                                 WHERE    `INFORMATION_SCHEMA`.`COLUMNS`.`TABLE_SCHEMA` = :database 
                                                 GROUP BY `INFORMATION_SCHEMA`.`COLUMNS`.`TABLE_NAME`', [
                                                     ':database' => $this->name,
            ]);
        }

        return $this->tables;
    }


    /**
     * Returns an array with all tables in the currently selected database that have the specified column
     *
     * @param string $column The name of the column to search for
     *
     * @return array
     */
    public function getTablesWithColumnObject(string $column): array
    {
        return sql()->listKeyValue('SELECT `INFORMATION_SCHEMA`.`COLUMNS`.`TABLE_NAME` 
                                    FROM   `INFORMATION_SCHEMA`.`COLUMNS` 
                                    WHERE  `INFORMATION_SCHEMA`.`COLUMNS`.`COLUMN_NAME` = :column
                                    AND    `INFORMATION_SCHEMA`.`COLUMNS`.`TABLE_SCHEMA` = DATABASE()', [
                                        ':column' => $column,
        ]);
    }


    /**
     * Returns the size in bytes for this database (data and indices of all its tables)
     *
     * @return int
     */
    public function getSize(): int
    {
        return $this->getSqlObject()->getInteger('SELECT COALESCE(SUM(`DATA_LENGTH` + `INDEX_LENGTH`), 0) AS `size`
                                                  FROM   `INFORMATION_SCHEMA`.`TABLES` 
                                                  WHERE  `TABLE_SCHEMA` = :database', [
                                                      ':database' => $this->getName()
        ]);
    }


    /**
     * Returns the amount of tables in this database
     *
     * @return int
     */
    public function getCount(): int
    {
        return $this->getSqlObject()->getInteger('SELECT COUNT(*) 
                                                  FROM   `INFORMATION_SCHEMA`.`TABLES`
                                                  WHERE  `TABLE_SCHEMA` = :database
                                                  AND    `TABLE_TYPE`   = "BASE TABLE"', [
                                                      ':database' => $this->getName()
        ]);
    }
}
