<?php

/**
 * Class MysqlDump
 *
 *
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Os
 */


declare(strict_types=1);

namespace Phoundation\Os\Processes\Commands\Databases;

use Phoundation\Core\Core;
use Phoundation\Core\Log\Log;
use Phoundation\Data\Traits\TraitDataConnector;
use Phoundation\Data\Traits\TraitDataDebug;
use Phoundation\Date\PhoDateTime;
use Phoundation\Developer\Project\Project;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Filesystem\PhoFile;
use Phoundation\Filesystem\PhoPath;
use Phoundation\Filesystem\Interfaces\PhoFileInterface;
use Phoundation\Os\Processes\Commands\Command;
use Phoundation\Os\Processes\Commands\Interfaces\MysqlDumpInterface;
use Phoundation\Os\Processes\Enum\EnumExecuteMethod;
use Phoundation\Utils\Arrays;
use Phoundation\Utils\Strings;


class MysqlDump extends Command implements MysqlDumpInterface
{
    use TraitDataDebug;
    use TraitDataConnector;

    /**
     * The databases that will be dumped
     *
     * @var array $databases
     */
    protected array $databases = [];

    /**
     * The tables that will be dumped
     *
     * @var array $tables
     */
    protected array $tables = [];

    /**
     * If true disables keys on import
     *
     * @var bool $disable_keys
     */
    protected bool $disable_keys = true;

    /**
     * If true will dump stored procedures as well. This option requires the global SELECT privilege.
     *
     * @var bool $routines
     */
    protected bool $routines = true;

    /**
     * If true will include Event Scheduler events for the dumped databases in the output. This option requires the
     * EVENT privileges for those databases.
     *
     * @var bool $events
     */
    protected bool $events = true;

    /**
     * If true will add CREATE DATABASE statements
     *
     * @var bool $create_databases
     */
    protected bool $create_databases = false;

    /**
     * If true will add CREATE TABLE statements
     *
     * @var bool $create_tables
     */
    protected bool $create_tables = true;

    /**
     * Write INSERT statements using multiple-row syntax that includes several VALUES lists. This results in a smaller
     * dump file and speeds up inserts when the file is reloaded.
     *
     * @var bool $extended_insert
     */
    protected bool $extended_insert = true;

    /**
     * If the comments option is enabled, mysqldump produces a comment at the end of the dump of the following form:
     *
     * -- Dump completed on DATE
     *
     * @var bool $dump_date
     */
    protected bool $dump_date = true;

    /**
     * Write additional information in the dump file such as program version, server version, and host.
     *
     * @var bool $comments
     */
    protected bool $comments = true;

    /**
     * If enabled, will gzip the dump file
     *
     * @var bool $gzip
     */
    protected bool $gzip = true;


    /**
     * Returns the databases that will be dumped
     *
     * @return array
     */
    public function getDatabases(): array
    {
        return $this->databases;
    }


    /**
     * Sets the databases that will be dumped
     *
     * @param array|string $databases
     *
     * @return static
     */
    public function setDatabases(array|string $databases): static
    {
        $this->databases = Arrays::force($databases);
        return $this;
    }


    /**
     * Returns if for each table, surround the INSERT statements with /*!40000 ALTER TABLE tbl_name DISABLE KEYS * /;
     * and / *!40000 ALTER TABLE tbl_name ENABLE KEYS * /; statements. This makes loading the dump file faster because
     * the indexes are created after all rows are inserted. This option is effective only for nonunique indexes of
     * MyISAM tables.
     *
     * @return bool
     */
    public function getDisableKeys(): bool
    {
        return $this->disable_keys;
    }


    /**
     * Sets if for each table, surround the INSERT statements with /*!40000 ALTER TABLE tbl_name DISABLE KEYS * /; and
     * / *!40000 ALTER TABLE tbl_name ENABLE KEYS * /; statements. This makes loading the dump file faster because the
     * indexes are created after all rows are inserted. This option is effective only for nonunique indexes of MyISAM
     * tables.
     *
     * @param bool $disable_keys
     *
     * @return static
     */
    public function setDisableKeys(bool $disable_keys): static
    {
        $this->disable_keys = $disable_keys;
        return $this;
    }


    /**
     * Returns if  stored routines (procedures and functions) will be included in the dumped databases in the output.
     * This option requires the global SELECT privilege.
     *
     * @return bool
     */
    public function getRoutines(): bool
    {
        return $this->routines;
    }


    /**
     * Sets if  stored routines (procedures and functions) will be included in the dumped databases in the output. This
     * option requires the global SELECT privilege.
     *
     * @param bool $routines
     *
     * @return static
     */
    public function setRoutines(bool $routines): static
    {
        $this->routines = $routines;
        return $this;
    }


    /**
     * Returns if Event Scheduler events are included for the dumped databases in the output. This option requires the
     * EVENT privileges for those databases.
     *
     * @return bool
     */
    public function getEvents(): bool
    {
        return $this->events;
    }


    /**
     * Sets if Event Scheduler events are included for the dumped databases in the output. This option requires the
     * EVENT privileges for those databases.
     *
     * @param bool $events
     *
     * @return static
     */
    public function setEvents(bool $events): static
    {
        $this->events = $events;
        return $this;
    }


    /**
     * Returns if the output file will contain CREATE DATABASE statements
     *
     * @return bool
     */
    public function getCreateDatabases(): bool
    {
        return $this->create_databases;
    }


    /**
     * Sets if the output file will contain CREATE DATABASE statements
     *
     * @param bool $create_databases
     *
     * @return static
     */
    public function setCreateDatabases(bool $create_databases): static
    {
        $this->create_databases = $create_databases;
        return $this;
    }


    /**
     * Returns if the output file will contain CREATE TABLE statements
     *
     * @return bool
     */
    public function getCreateTables(): bool
    {
        return $this->create_tables;
    }


    /**
     * Sets if the output file will contain CREATE TABLE statements
     *
     * @param bool $create_tables
     *
     * @return static
     */
    public function setCreateTables(bool $create_tables): static
    {
        $this->create_tables = $create_tables;

        return $this;
    }


    /**
     * Returns if writing INSERT statements using multiple-row syntax that includes several VALUES lists. This results
     * in a smaller dump file and speeds up inserts when the file is reloaded.
     *
     * @return bool
     */
    public function getExtendedInsert(): bool
    {
        return $this->extended_insert;
    }


    /**
     * Sets if writing INSERT statements using multiple-row syntax that includes several VALUES lists. This results
     * in a smaller dump file and speeds up inserts when the file is reloaded.
     *
     * @param bool $extended_insert
     *
     * @return static
     */
    public function setExtendedInsert(bool $extended_insert): static
    {
        $this->extended_insert = $extended_insert;
        return $this;
    }


    /**
     * Returns if additional information will be written in the dump file such as program version, server version,
     * and host.
     *
     * @return bool
     */
    public function getComments(): bool
    {
        return $this->comments;
    }


    /**
     * Sets if additional information will be written in the dump file such as program version, server version,
     * and host.
     *
     * @param bool $comments
     *
     * @return static
     */
    public function setComments(bool $comments): static
    {
        $this->comments = $comments;
        return $this;
    }


    /**
     * Returns if mysqldump produces a comment at the end of the dump, only if the comments option is enabled too
     *
     * @return bool
     */
    public function getDumpDate(): bool
    {
        return $this->dump_date;
    }


    /**
     * Sets if mysqldump produces a comment at the end of the dump, only if the comments option is enabled too
     *
     * @param bool $dump_date
     *
     * @return static
     */
    public function setDumpDate(bool $dump_date): static
    {
        $this->dump_date = $dump_date;
        return $this;
    }


    /**
     * Returns if dump file will be gzipped
     *
     * @return bool
     */
    public function getGzip(): bool
    {
        return $this->gzip;
    }


    /**
     * Sets if dump file will be gzipped
     *
     * @param bool $gzip
     *
     * @return static
     */
    public function setGzip(bool $gzip): static
    {
        $this->gzip = $gzip;
        return $this;
    }


    /**
     * Execute the rsync operation and return the PID (background) or -1
     *
     * @param PhoFileInterface|null $file
     * @param EnumExecuteMethod     $method
     *
     * @return string
     */
    public function dump(?PhoFileInterface $file, EnumExecuteMethod $method = EnumExecuteMethod::passthru): string
    {
        if (!$file) {
            // Generate default file
            $file  = Project::getVendorProject() . '/mysql/' . Project::getVendorProject();
            $file .= PhoDateTime::new()->format('Ymd-His') . '.sql' . ($this->gzip ? '.gz' : null);
            $file  = new PhoFile($file);

        } elseif ($this->gzip) {
            // If we are making a gzipped file, make sure it has the .gz extension
            $file->ensureExtension('.gz');
        }

        // TODO Improve this, we make a file object a string and a file object again
        $file = PhoPath::absolutePath($file, DIRECTORY_DATA . 'sources/', false);
        $file = PhoFile::new($file, $this->_restrictions)->ensureParentDirectory();

        // Build the process parameters, then execute
        $this->setCommand('mysqldump')
             ->clearArguments()
             ->appendArguments([
                 '-h', $this->_connector->getHostname(),
                 '-u', $this->_connector->getUsername(),
                 '-p' . $this->_connector->getPassword()])
             ->appendArgument($this->disable_keys                    ? '--disable-keys'    : null)
             ->appendArgument($this->events                          ? '--events'          : null)
             ->appendArgument($this->routines                        ? '--routines'        : null)
             ->appendArgument(!$this->create_databases               ? '--no-create-db'    : null)
             ->appendArgument(!$this->create_tables                  ? '--no-create-info'  : null)
             ->appendArgument($this->extended_insert                 ? '--extended-insert' : null)
             ->appendArgument($this->comments                        ? '--comments'        : '--skip-comments')
             ->appendArgument(($this->comments and $this->dump_date) ? '--dump-date'       : null);

        if ($this->_connector->getPort()) {
            $this->appendArguments(['-p', $this->_connector->getPort()]);
        }

        // Add databases
        switch (count($this->databases)) {
            case 0:
                throw new OutOfBoundsException(tr('Cannot generate MySQL dump file, no database specified'));

            case 1:
                $this->appendArguments($this->databases);
                break;

            default:
                $this->appendArgument('--databases')
                     ->appendArguments($this->databases);
        }

        // Optionally add gzip
        if ($this->gzip) {
            $this->setPipe('gzip');
        }

        Log::action(ts('Creating MySQL dump file ":file" from databases ":databases", this may take a while...', [
            ':file'      => $file,
            ':databases' => Strings::force($this->databases, ', '),
        ]));

        // Add pipe to output and execute
        $results = $this->setOutputRedirect((string) $file)->executeReturnArray();

        if ($this->debug) {
            Log::information(ts('Output of the mysqldump command:'), 4);
            Log::debug($results, 4);
        }

        return (string) $file;
    }
}
