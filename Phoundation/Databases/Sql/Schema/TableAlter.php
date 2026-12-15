<?php

/**
 * TableAlter class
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

use Phoundation\Databases\Sql\Exception\SqlDefinitionNotExistsException;
use Phoundation\Databases\Sql\Schema\Interfaces\TableAlterInterface;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Utils\Arrays;
use Phoundation\Utils\Strings;


class TableAlter extends SchemaAbstract implements TableAlterInterface
{
    /**
     * Renames the table this object works on
     *
     * @param string|null $name The new name for the table
     *
     * @return static
     */
    public function setName(?string $name): static
    {
        if (empty($name)) {
            throw new OutOfBoundsException(tr('Cannot set name of table ":table" to ":name", no name specified', [
                ':table' => $this->name,
                ':name'  => $name
            ]));
        }

        // Table names cannot be bound as query parameters, so they are quoted with backticks instead
        $name = Strings::cut($name, '`', '`', needles_required: false);

        $this->_sql->query('RENAME TABLE `' . $this->name . '` TO `' . $name . '`');

        $this->name = $name;
        return $this;
    }


    /**
     * Adds the specified columns to the table
     *
     * @param string|array $columns The column definitions to add, like "`name` varchar(64) NULL"
     * @param string       $after   The position clause for each column, like "AFTER `id`" or "FIRST"
     *
     * @return static
     */
    public function addColumns(string|array $columns, string $after): static
    {
        foreach (Arrays::force($columns) as $column) {
            if (!$column) {
                // Quietly drop empty columns
                continue;
            }

            $this->addColumn($column, $after);
        }

        return $this;
    }


    /**
     * Adds a single column to the table
     *
     * @param string $column       The column definition to add, like "`name` varchar(64) NULL"
     * @param string $before_after The position clause for the column, like "AFTER `id`" or "FIRST"
     *
     * @return static
     */
    public function addColumn(string $column, string $before_after): static
    {
        if (!$column) {
            throw new OutOfBoundsException(tr('No column specified'));
        }

        if (!$before_after) {
            throw new OutOfBoundsException(tr('No after column specified'));
        }

        $column = trim($column);
        $column = Strings::ensureEndsNotWith($column, ',');

        $this->_sql->query('ALTER TABLE `' . $this->name . '` 
                            ADD COLUMN   ' . $column     . ' ' . $before_after);

        return $this;
    }


    /**
     * Drops the specified column from the table
     *
     * @param string $column            The column to drop
     * @param bool   $if_exists [false] If true, will only try to drop the column if it exists. If the column does not exist, nothing will be done. If false,
     *                                  the method will execute the DROP COLUMN query which will fail if the column does not exist
     *
     * @return static
     */
    public function dropColumn(string $column, bool $if_exists = false): static
    {
        if ($if_exists) {
            if (!$this->_parent->columnExists($column)) {
                return $this;
            }
        }

        if (!$column) {
            throw new OutOfBoundsException(tr('No column specified'));
        }

        $column = Strings::ensureBeginsNotWith($column, '`');
        $column = Strings::ensureEndsNotWith($column, '`');

        $this->_sql->query('ALTER TABLE ' . $this->name . ' DROP COLUMN `' . $column . '`');

        return $this;
    }


    /**
     * Modifies the definition of the specified column
     *
     * To rename a column while changing its definition, use changeColumn() instead
     *
     * @param string $column        The column to modify. Backticks around the column name are optional
     * @param string $to_definition The new column definition without the column name, like "varchar(128) NULL"
     *
     * @return static
     */
    public function modifyColumn(string $column, string $to_definition): static
    {
        if (!$column) {
            throw new OutOfBoundsException(tr('No column specified'));
        }

        if (!$to_definition) {
            throw new OutOfBoundsException(tr('No new column definition specified'));
        }

        $column        = Strings::ensureBeginsNotWith($column       , '`');
        $column        = Strings::ensureEndsNotWith($column         , '`');
        $to_definition = Strings::ensureEndsNotWith($to_definition  , ',');

        $this->_sql->query('ALTER TABLE `' . $this->name . '` MODIFY COLUMN `' . $column . '` ' . $to_definition);

        return $this;
    }


    /**
     * Changes the name and definition of the specified column
     *
     * @param string $column        The column to change. Backticks around the column name are optional
     * @param string $to_definition The new column definition including the column name, like "`name` varchar(128) NULL"
     *
     * @return static
     */
    public function changeColumn(string $column, string $to_definition): static
    {
        if (!$column) {
            throw new OutOfBoundsException(tr('No column specified'));
        }

        if (!$to_definition) {
            throw new OutOfBoundsException(tr('No new column definition specified'));
        }

        $column        = Strings::ensureBeginsNotWith($column       , '`');
        $column        = Strings::ensureEndsNotWith($column         , '`');
        $to_definition = Strings::ensureEndsNotWith($to_definition  , ',');

        $this->_sql->query('ALTER TABLE `' . $this->name . '` CHANGE COLUMN `' . $column . '` ' . $to_definition);

        return $this;
    }


    /**
     * Renames the specified column
     *
     * @param string $from_name           The current name of the column
     * @param string $to_name             The new name for the column
     * @param bool   $rename_index [true] If true, and the table contains an index with the same name as the column, the index with the old name will be
     *                                    removed, and an index with the new name will be created
     *
     * @return static
     */
    public function renameColumn(string $from_name, string $to_name, bool $rename_index = true): static
    {
        if (!$from_name) {
            throw new OutOfBoundsException(tr('No column specified'));
        }

        if (!$to_name) {
            throw new OutOfBoundsException(tr('No new column definition specified'));
        }

        $from_name = Strings::ensureBeginsNotWith($from_name, '`');
        $from_name = Strings::ensureEndsNotWith($from_name, '`');
        $to_name   = Strings::ensureBeginsNotWith($to_name, '`');
        $to_name   = Strings::ensureEndsNotWith($to_name, '`');

        $this->_sql->query('ALTER TABLE `' . $this->name . '` RENAME COLUMN `' . $from_name . '` TO `' . $to_name . '`');

        if ($rename_index) {
            if ($this->_parent->indexExists($from_name)) {
                $this->renameIndex($from_name, $to_name);
            }
        }

        return $this;
    }


    /**
     * Adds the specified indices to the table
     *
     * @param string|array $indices The index definitions to add, like "KEY `name` (`name`)"
     *
     * @return static
     */
    public function addIndices(string|array $indices): static
    {
        foreach (Arrays::force($indices) as $index) {
            if (!$index) {
                // Quietly drop empty indices
                continue;
            }

            $this->addIndex($index);
        }

        return $this;
    }


    /**
     * Returns the lines of the table definition
     *
     * @return array
     */
    public function getDefinitions(): array
    {
        return explode(PHP_EOL, $this->_sql->getColumn('SHOW CREATE TABLE `' . $this->name . '`', column: 'create table'));
    }


    /**
     * Returns the definition line for the specified column or index
     *
     * @param string      $column              The column or index name to search for
     * @param string|null $filter_extra [null] If specified, the matching line must also contain this text, like "KEY"
     *                                         to find an index definition instead of a column definition
     *
     * @return string
     */
    public function getDefinition(string $column, ?string $filter_extra = null): string
    {
        foreach($this->getDefinitions() as $line) {
            if (str_contains($line, $column)) {
                if ($filter_extra) {
                    if (!str_contains($line, $filter_extra)) {
                        continue;
                    }
                }

                // Found a matching line. clean it up, and return it
                $line = trim($line);
                return Strings::ensureEndsNotWith($line, ',') ;
            }
        }

        throw SqlDefinitionNotExistsException::new(tr('No definition found for column ":column" with extra filter ":filter"', [
            ':column' => $column,
            ':filter' => $filter_extra,
        ]));
    }


    /**
     * Renames the index with the specified name
     *
     * Note that the name is replaced everywhere in the index definition, so columns with the same name as the index are renamed in the definition too
     *
     * @param string $from_name The current name of the index
     * @param string $to_name   The new name for the index
     *
     * @return static
     */
    public function renameIndex(string $from_name, string $to_name): static
    {
        $_definition = $this->getDefinition($from_name, 'KEY');
        $_definition = str_replace($to_name    , '##########', $_definition);
        $_definition = str_replace($from_name  , $to_name    , $_definition);
        $_definition = str_replace('##########', $to_name    , $_definition);

        $this->_sql->query('ALTER TABLE `' . $this->name . '` DROP KEY `' . $from_name . '`');
        $this->_sql->query('ALTER TABLE `' . $this->name . '` ADD ' . $_definition);

        return $this;
    }


    /**
     * Adds a single index to the table
     *
     * The definition must contain "INDEX" or "KEY", or start with "UNIQUE", "FULLTEXT", or "SPATIAL" (for which MySQL makes "INDEX" or "KEY" optional), or an
     * OutOfBoundsException will be thrown
     *
     * @param string $index The index definition to add, like "KEY `name` (`name`)" or "UNIQUE `name` (`name`)"
     *
     * @return static
     */
    public function addIndex(string $index): static
    {
        if ($index) {
            $index = trim($index);
            $index = Strings::ensureEndsNotWith($index, ',');

            if (!preg_match('/^(UNIQUE|FULLTEXT|SPATIAL)\s|(INDEX|KEY)\s/i', $index)) {
                throw new OutOfBoundsException(ts('Cannot add specified index ":index", it does not contain the minimum amount of required keywords for a database index, like "INDEX", "KEY", or "UNIQUE"', [
                    ':index' => $index,
                ]));
            }

            $this->_sql->query('ALTER TABLE `' . $this->name . '` 
                                ADD          ' . $index);
        }

        return $this;
    }


    /**
     * Drops the specified index from the table
     *
     * @param string $index             The index to drop
     * @param bool   $if_exists [false] If true, will only try to remove the index if it exists. If the index does not exist, nothing will be done. If false,
     *                                  the method will execute the DROP KEY query which will fail if the index does not exist
     *
     * @return static
     */
    public function dropIndex(string $index, bool $if_exists = false): static
    {
        if ($if_exists) {
            if (!$this->_parent->indexExists($index)) {
                return $this;
            }
        }

        if ($index) {
            $this->_sql->query('ALTER TABLE `' . $this->name . '` 
                                DROP KEY    `' . Strings::ensureEndsNotWith(Strings::ensureBeginsNotWith($index, '`'), '`') . '`');
        }

        return $this;
    }


    /**
     * Adds the specified foreign keys to the table
     *
     * @param string|array $foreign_keys The foreign key definitions to add, like "CONSTRAINT `name` FOREIGN KEY ($foreign_keys)"
     *
     * @return static
     */
    public function addForeignKeys(string|array $foreign_keys): static
    {
        foreach (Arrays::force($foreign_keys) as $foreign_key) {
            if (!$foreign_key) {
                // Quietly drop empty foreign keys
                continue;
            }

            $this->addForeignKey($foreign_key);
        }

        return $this;
    }


    /**
     * Adds a single foreign key to the table
     *
     * @param string $foreign_key The foreign key definition to add, like "CONSTRAINT `name` FOREIGN KEY ($foreign_key)"
     *
     * @return static
     */
    public function addForeignKey(string $foreign_key): static
    {
        if ($foreign_key) {
            $foreign_key = trim($foreign_key);
            $foreign_key = Strings::ensureEndsNotWith($foreign_key, ',');

            $this->_sql->query('ALTER TABLE `' . $this->name . '` ADD ' . $foreign_key);
        }

        return $this;
    }


    /**
     * Drops the specified foreign key from the table
     *
     * @param string $foreign_key         The foreign key to drop
     * @param bool   $if_exists   [false] If true, will only try to drop the foreign key if it exists. If the foreign key does not exist, nothing will be done.
     *                                    If false, the method will execute the DROP FOREIGN KEY query which will fail if the foreign key does not exist
     *
     * @return static
     */
    public function dropForeignKey(string $foreign_key, bool $if_exists = false): static
    {
        if ($if_exists) {
            if (!$this->_parent->foreignKeyExists($foreign_key)) {
                return $this;
            }
        }

        if ($foreign_key) {
            $this->_sql->query('ALTER TABLE `' . $this->name . '` 
                                DROP FOREIGN KEY `' . Strings::cut($foreign_key, '`', '`', needles_required: false) . '`');
        }

        return $this;
    }


    /**
     * Returns the size in bytes for the table this object works on
     *
     * @return int
     */
    public function getSize(): int
    {
        return $this->_parent->getSize();
    }


    /**
     * Returns the amount of rows in the table this object works on
     *
     * @return int
     */
    public function getCount(): int
    {
        return $this->_parent->getCount();
    }
}
