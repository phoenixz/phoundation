<?php

/**
 * Class Updates
 *
 * This is the prototype Init class that contains the basic methods for all other Init classes in all other libraries
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   \Phoundation\Developer
 */


declare(strict_types=1);

namespace Phoundation\Core\Libraries;

use Phoundation\Core\Core;
use Phoundation\Core\Libraries\Exception\LibraryInvalidVendorException;
use Phoundation\Core\Libraries\Exception\LibraryMultipleVendorsException;
use Phoundation\Core\Libraries\Interfaces\UpdatesInterface;
use Phoundation\Core\Log\Log;
use Phoundation\Data\Validator\Exception\ValidationFailedException;
use Phoundation\Developer\Debug\Debug;
use Phoundation\Developer\Exception\DoubleVersionException;
use Phoundation\Developer\Project\Project;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Exception\PhoException;
use Phoundation\Exception\UnexpectedValueException;
use Phoundation\Filesystem\Interfaces\PhoFileInterface;
use Phoundation\Filesystem\PhoDirectory;
use Phoundation\Utils\Strings;


abstract class Updates implements UpdatesInterface
{
    /**
     * The name for this library
     *
     * @var string|null $library
     */
    protected ?string $library = null;

    /**
     * The vendor name for this library
     *
     * @var string|null $vendor
     */
    protected ?string $vendor = null;

    /**
     * The $file for this library
     *
     * @var PhoFileInterface|null $file
     */
    protected ?PhoFileInterface $file = null;

    /**
     * The code version for this library
     *
     * @var string|null $code_version
     */
    protected ?string $code_version = null;

    /**
     * The available updates to apply
     *
     * @var array $updates
     */
    protected array $updates = [];

    /**
     * Cache on if versions table exists or not
     *
     * @var bool $versions_exists
     */
    protected bool $versions_exists;


    /**
     * Updates class constructor
     *
     * Detects the vendor and library name from the class name of the library init file, then registers its updates and code version
     */
    public function __construct()
    {
        // Detect the library name
        $library = strtolower(static::class);
        $plugin  = str_contains($library, 'plugins\\');
        $vendor  = Strings::from($library, 'plugins\\');
        $vendor  = Strings::until($vendor, '\\');

        do {
            $library = Strings::untilReverse($library, '\\');
            $test    = Strings::fromReverse($library, '\\');

        } while ($test === 'library');

        if (!$plugin) {
            // If the library is not a plugin, the vendor is ALWAYS "system"
            $vendor = 'system';

        } else {
            // If the library is a plugin, the vendor may NEVER be "system"
            if ($vendor === 'system') {
                throw new LibraryInvalidVendorException(tr('The plugin library ":library" has the vendor "system" which is not allowed. The "system" vendor is reserved for Phoundation system libraries', [
                    ':library' => $library
                ]));
            }
        }

        // Load the updates and the code version
        $this->updates();

        $library      = $test;
        $code_version = $this->version();

        if (!$code_version) {
            throw new OutOfBoundsException(tr('No code version specified for library ":library" init file', [
                ':library' => $library,
            ]));
        }

        if (!strings::isVersion($code_version)) {
            throw new OutOfBoundsException(tr('Invalid code version ":version" specified for library ":library" init file', [
                ':version' => $code_version,
                ':library' => $library,
            ]));
        }

        if ($code_version === '0.0.0') {
            throw new OutOfBoundsException(tr('Invalid code version ":version" specified for library ":library" init file. The minimum version is "0.0.1"', [
                ':version' => $code_version,
                ':library' => $library,
            ]));
        }

        $this->file         = PhoDirectory::newRoot()->addPath(str_replace('\\', '/', static::class) . '.php');
        $this->vendor       = $vendor;
        $this->library      = $library;
        $this->code_version = $code_version;
    }


    /**
     * Adds the list of updates
     *
     * @return void
     */
    abstract public function updates(): void;


    /**
     * Returns the code version for this library
     *
     * @return string
     */
    abstract public function version(): string;


    /**
     * Returns the file for this library
     *
     * @return PhoFileInterface
     */
    public function getFile(): PhoFileInterface
    {
        return $this->file;
    }


    /**
     * Returns the current code version for this library
     *
     * @return string
     */
    public function getCodeVersion(): string
    {
        return $this->code_version;
    }


    /**
     * Returns the init version from which the database structure of this library meets the requirements of its DataEntry objects
     *
     * By default, this is the code version of this library, as DataEntry objects may only be used once the library has been fully initialized. Libraries
     * whose DataEntry objects must be usable earlier during init (core, security, notifications) override this method and return the hardcoded init version
     * from which this is possible
     *
     * @return string
     */
    public function getDataEntryAvailableFromVersion(): string
    {
        return $this->getCodeVersion();
    }


    /**
     * Registers the specified version and the function containing all tasks that should be executed to get to that version
     *
     * @param string   $version  The init version, like "0.1.0", or "post_once" or "post_always"
     * @param callable $function The function that executes all tasks for this init version
     *
     * @return Updates
     */
    public function addUpdate(string $version, callable $function): Updates
    {
        if (array_key_exists($version, $this->updates)) {
            throw new DoubleVersionException(tr('The version ":version" is specified twice in the init file ":file"', [
                ':version' => $version,
                ':file'    => $this->file,
            ]));
        }

        $this->updates[$version] = $function;

        // Make sure the updates table is ordered by versions
        uksort($this->updates, function ($a, $b) {
            return version_compare($a, $b);
        });

        return $this;
    }


    /**
     * Executes the next available init version for this library and registers it as executed
     *
     * Throws a LibraryMultipleVendorsException if another library has the same name while the database does not yet support vendors
     *
     * @param string|null $comments [null] The optional comments to register with the executed version
     *
     * @return string|null The next version available for this init, or NULL if none are available
     */
    public function init(?string $comments = null): ?string
    {
        $version = $this->getNextInitVersion();

        // Execute this init, register the version as executed, and return the next version
        switch ($version) {
            case 'post_once':
                // no break

            case 'post_always':
                Log::action(ts('Executing ":library" ":version" init', [
                    ':library' => $this->vendor . '/' . $this->library,
                    ':version' => $version,
                ]));
                break;

            default:
                Log::action(ts('Updating ":library" library to version ":version"', [
                    ':library' => $this->vendor . '/' . $this->library,
                    ':version' => $version,
                ]));
        }

        $this->checkVendorConflict($version);

        // Execute the update and clear the versions_exists as after any update, the versions table should exist
        try {
            if (!TEST or (in_array($this->library, ['accounts',  'core', 'meta', 'geo']))) {
                // In TEST mode only execute Core, Geo, Accounts, and Meta libraries
                $this->updates[$version]();
            }

            unset($this->versions_exists);

        } catch (PhoException $e) {
            // In init mode, we do not do warnings, only full exceptions
            $e->setWarning(false);
            throw $e;
        }

        // Register the version update and return the next available init
        $this->addVersion($version, $comments);

        return $this->getNextInitVersion($version);
    }


    /**
     * Throws a LibraryMultipleVendorsException if this library cannot be initialized yet because of a library name conflict
     *
     * Before "system/core" init version 0.6.0, the core_versions table has no vendor column, so libraries with the same name (like "system/network" and
     * "medinet/network") cannot be told apart. Libraries with a name that is also used by a system library must have their first init version after
     * "system/core" 0.6.0
     *
     * @param string $version The init version that is about to be executed
     *
     * @return void
     */
    protected function checkVendorConflict(string $version): void
    {
        if ($this->vendor === 'system') {
            return;
        }

        if (Libraries::supportsVendors()) {
            return;
        }

        try {
            Libraries::detectVendor($this->library);

        } catch (LibraryMultipleVendorsException $e) {
            throw LibraryMultipleVendorsException::new(tr('Cannot initialize library ":library" to init version ":version", multiple libraries named ":name" exist (vendors ":vendors") and the database does not yet support vendors to tell them apart. Vendor support is added by library "system/core" init version "0.6.0". Renumber the init versions of library ":library" so that its first init version is higher than "0.6.0"', [
                ':library' => $this->vendor . '/' . $this->library,
                ':version' => $version,
                ':name'    => $this->library,
                ':vendors' => implode(', ', $e->getData()['vendors']),
            ]), $e)->setData($e->getData());
        }
    }


    /**
     * Returns the next version available for execution, if any
     *
     * @param string|null $version [null] The version after which to search. If not specified, the current database version will be used
     *
     * @return string|null The next version available for init execution, or NULL if none.
     */
    public function getNextInitVersion(?string $version = null): ?string
    {
        // Get the current version for the database
        $version = $version ?? $this->getDatabaseVersion();

        if (($version === null) or ($version === '0.0.0')) {
            // There is no version registered in the database at all, so the first available init is it!
            if (!$this->updates) {
                // Err, the update file contains no updates!
                return null;
            }

            $next_version = array_key_first($this->updates);

        } else {
            // Get the next available update version in the updates file. NULL if there are no versions
            $next_version = $this->getNextVersion($this->updates, $version);
        }

//Log::warning('Next version for ' . $this->library . ' after ' . ($version ?? 'N/A') . ' is ' . $next_version);
        if ($next_version) {
            if ($this->isFuture($next_version)) {
                // The next available init version is beyond the current version and will not be executed!
                return null;
            }
        }

        // This is the next version that should be executed
        return $next_version;
    }


    /**
     * Returns the current database version for this library
     *
     * @param bool $post [false] If true, returns the lowest registered version instead of the highest
     *
     * @return string|null
     */
    public function getDatabaseVersion(bool $post = false): ?string
    {
        if (!$this->versionsTableExists()) {
            return null;
        }

        if (Libraries::supportsVendors()) {
            $version = sql()->getColumn('SELECT ' . ($post ? 'MIN' : 'MAX') . '(`version`) 
                                         FROM   `core_versions` 
                                         WHERE  `vendor`  = :vendor
                                           AND  `library` = :library', [
                ':vendor'  => $this->vendor,
                ':library' => $this->library
            ]);

        } else {
            $version = sql()->getColumn('SELECT ' . ($post ? 'MIN' : 'MAX') . '(`version`) 
                                         FROM   `core_versions` 
                                         WHERE  `library` = :library', [
                ':library' => $this->library
            ]);
        }

        return Version::getString($version);
    }


    /**
     * Returns true if the versions table exists, false otherwise
     *
     * @return bool
     */
    protected function versionsTableExists(): bool
    {
        if (!isset($this->versions_exists)) {
            if (!sql()->getCurrentDatabase()) {
                // No database selected (yet), so the versions table cannot exist. Do not cache, the database may be
                // selected later
                return false;
            }

            $this->versions_exists = (bool) sql()->getRow('SHOW TABLES LIKE "core_versions"');
        }

        return $this->versions_exists;
    }


    /**
     * Returns the lowest version from the specified updates list that is higher than the specified version
     *
     * The post_once and post_always versions are never returned
     *
     * @param array      $source          The list of updates, with the versions as keys
     * @param string|int $current_version The version after which to search
     *
     * @return string|null The next version, or NULL if there is none
     */
    protected function getNextVersion(array &$source, string|int $current_version): ?string
    {
        $found = null;

        foreach ($source as $version => $callback) {
            if ($version === 'post_always') {
                // Ignore here, we'll execute that manually
                continue;
            }

            switch (Version::compare($version, $current_version)) {
                case -1:
                    // This is a previous version, ignore it.
                    break;

                case 0:
                    // It is the same version, ignore it
                    break;

                case 1:
                    // This IS a higher version! But is it the next? Let's see...
                    // Either it is the first we found ($found ie empty) or it is lower than the currently found one.
                    if (!$found or Version::compare($version, $found) === -1) {
                        // This is the lowest version, yay!
                        $found = $version;
                    }
            }
        }

        // Return the found version. Versions post_* will always be ignored here
        return match ($found) {
            'post_once', 'post_always' => null,
            default                    => $found
        };
    }


    /**
     * Returns true if the specified version is higher than the code version of this library (and should not yet be executed)
     *
     * @param string $version The init version to check
     *
     * @return bool
     */
    protected function isFuture(string $version): bool
    {
        switch ($version) {
            case 'post_once':
                // no break
            case 'post_always':
                // These are never future versions
                return false;
        }

        try {
            $result = Version::compare($version, $this->code_version);

        } catch (ValidationFailedException $e) {
            throw new OutOfBoundsException(tr('Version ":version" defined in update file ":file" is not a valid version number', [
                ':version' => $version,
                ':file'    => $this->file->getRootname(),
            ]), $e);
        }

        switch ($result) {
            case -1:
                // The init version is newer than the specified version and may be executed
                return false;

            case 0:
                // The init version is the same as the current version and may be executed
                return false;

            case 1:
                // The file version is later than the specified version
                Log::warning(ts('Skipping init version ":version" for library ":library" because it is a future update', [
                    ':library' => $this->vendor . '/' . $this->library,
                    ':version' => $version,
                ]), Debug::isEnabled() ? 10 : 4);

                return true;
        }

        throw new UnexpectedValueException(tr('Php version_compare() gave the unexpected output ":output"', [
            ':output' => $result,
        ]));
    }


    /**
     * Adds a new version data row in the versions table
     *
     * Writes only the columns that are available in the current core_versions table structure. The post_always version is never registered
     *
     * @param string      $version         The init version that was executed
     * @param string|null $comments [null] The optional comments to register with the version
     *
     * @return void
     */
    protected function addVersion(string $version, ?string $comments = null): void
    {
        if ($version === 'post_always') {
            // Never register this in the core_versions table as this one is ALWAYS executed
            return;
        }

        // vendor column was added in version 6000
        if (Libraries::supportsVendors()) {
            // phoundation_version and project_version columns were added in version 9000
            if (Libraries::supportsPhoundationVersions()) {
                // 9000 <= version
                sql()->insert('core_versions', [
                    'vendor'              => $this->vendor,
                    'library'             => $this->library,
                    'version'             => Version::getInteger($version),
                    'project_version'     => Version::getInteger(Project::getVersion()),
                    'phoundation_version' => Version::getInteger(Core::PHOUNDATION_VERSION),
                    'comments'            => $comments,
                ]);

            } else {
                // 6000 <= version < 9000
                sql()->insert('core_versions', [
                    'vendor'              => $this->vendor,
                    'library'             => $this->library,
                    'version'             => Version::getInteger($version),
                    'comments'            => $comments,
                ]);
            }

        } else {
            // version < 6000
            sql()->insert('core_versions', [
                'library'  => $this->library,
                'version'  => Version::getInteger($version),
                'comments' => $comments,
            ]);
        }
    }


    /**
     * Executes the post_once and post_always inits for this library
     *
     * @param string|null $comments [null] The optional comments to register with the executed post_once version
     *
     * @return bool True if any post_* files were executed
     */
    public function initPost(?string $comments = null): bool
    {
        $result = false;

        // Only execute post_* files if we are not in TEST mode
        // Execute the post_once
        if (array_key_exists('post_once', $this->updates)) {
            if (!$this->databaseVersionExists('post_once')) {
                // This post_once has not yet been executed, do so now and register
                Log::action(ts('Executing "post_once" for library ":library"', [
                    ':library' => $this->vendor . '/' . $this->library,
                ]));

                $this->updates['post_once']();
                $this->addVersion('post_once', $comments);

                $result = true;
            }
        }

        // Execute the post_always
        if (array_key_exists('post_always', $this->updates)) {
            Log::action(ts('Executing "post_always" for library ":library"', [
                ':library' => $this->vendor . '/' . $this->library,
            ]));

            $this->updates['post_always']();
            $result = true;
        }

        return $result;
    }


    /**
     * Returns true if the specified version has been registered in the database for this library
     *
     * @param string|int $version The version to check, as version string or as integer version
     *
     * @return bool
     */
    public function databaseVersionExists(string|int $version): bool
    {
        if (!$this->versionsTableExists()) {
            return false;
        }

        if (!is_int($version)) {
            // Get the integer version of the version
            $version = Version::getInteger($version);
        }

        if (Libraries::supportsVendors()) {
            return (bool) sql()->getColumn('SELECT `version`
                                            FROM   `core_versions`
                                            WHERE  `vendor`  = :vendor
                                            AND    `library` = :library
                                            AND    `version` = :version', [
                ':vendor'  => $this->vendor,
                ':library' => $this->library,
                ':version' => $version,
            ]);
        }

        return (bool) sql()->getColumn('SELECT `version`
                                        FROM   `core_versions`
                                        WHERE  `library` = :library
                                        AND    `version` = :version', [
            ':library' => $this->library,
            ':version' => $version,
        ]);
    }


    /**
     * Returns true if this init file has already been executed before (and should not be executed again)
     *
     * @param string $version The init version to check
     *
     * @return bool
     */
    protected function hasBeenExecuted(string $version): bool
    {
        $database_version = $this->getDatabaseVersion();

        if ($database_version === null) {
            // This library has had no init executed whatsoever, so no, it had not been executed, whatever the version
            return false;
        }

        $result = version_compare($version, $database_version);

        switch ($result) {
            case 1:
                // The init version is later than the specified version
                return false;

            case 0:
                // The init version is the same as the current version, it has been executed
                // no break

            case -1:
                // The file version is newer than the specified version
                Log::warning(ts('Skipping init version ":version" for library ":library" because it already has been executed', [
                    ':library' => $this->vendor . '/' . $this->library,
                    ':version' => $version,
                ]), 5);

                return true;
        }

        throw new UnexpectedValueException(tr('Php version_compare() gave the unexpected output ":output"', [
            ':output' => $result,
        ]));
    }


    /**
     * Ensures that the specified tables have modified_on and modified_by columns
     *
     * Tables without created_on and created_by columns are skipped
     *
     * @param array $tables The names of the tables to update
     *
     * @return static
     */
    public function ensureModifiedColumns(array $tables): static
    {
        foreach ($tables as $table) {
            $_table = sql()->getSchemaObject()->getTableObject($table);

            if ($_table->columnExists('created_on') and $_table->columnExists('created_by')) {
                if (!$_table->columnExists('modified_on')) {
                    $_table->getAlterObject()->addColumn('`modified_on` datetime NULL DEFAULT NULL,', 'AFTER `created_by`');
                }

                if (!$_table->indexExists('modified_on')) {
                    $_table->getAlterObject()->addIndex('KEY `modified_on` (`modified_on`)');
                }

                if (!$_table->columnExists('modified_by')) {
                    $_table->getAlterObject()
                            ->addColumn('`modified_by` bigint NULL DEFAULT NULL,', 'AFTER `modified_on`');
                }

                if (!$_table->indexExists('modified_by')) {
                    $_table->getAlterObject()
                            ->addIndex('KEY `modified_by` (`modified_by`)');
                }

                if (!$_table->foreignKeyExists('fk_' . $table . '_modified_by')) {
                    $_table->getAlterObject()
                            ->addForeignKey('CONSTRAINT `fk_' . $table . '_modified_by` FOREIGN KEY (`modified_by`) REFERENCES `accounts_users` (`id`) ON DELETE RESTRICT');
                }
            }
        }

        return $this;
    }
}
