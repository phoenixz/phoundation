<?php

/**
 * Class PhoDirectory
 *
 * This class represents a single directory and contains various methods to manipulate directories.
 *
 * It can rename, copy, traverse, mount, and much more
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Filesystem
 */


declare(strict_types=1);

namespace Phoundation\Filesystem;

use Phoundation\Developer\Project\Project;
use Phoundation\Filesystem\Interfaces\PhoDirectoryInterface;
use Phoundation\Filesystem\Interfaces\PhoFileInterface;
use Phoundation\Filesystem\Interfaces\PhoRestrictionsInterface;
use Phoundation\Filesystem\Traits\TraitDirectoryConstructor;
use Phoundation\Filesystem\Traits\TraitDirectoryNew;
use Phoundation\Utils\Strings;


class PhoDirectory extends PhoDirectoryCore
{
    use TraitDirectoryConstructor;
    use TraitDirectoryNew;


    /**
     * Returns a new file object for a file in data/...
     *
     * @param string|null                   $file
     * @param PhoRestrictionsInterface|null $restrictions
     *
     * @return PhoDirectoryInterface|null
     */
    public static function newOrNull(?string $file, ?PhoRestrictionsInterface $restrictions = null): ?PhoDirectoryInterface
    {
        if ($file) {
            return static::new($file, $restrictions);
        }

        return null;
    }


    /**
     * Returns a temporary directory specific for this process that will be removed once the process terminates
     *
     * The temporary directory returned will always be the same within one process, if per
     *
     * @param bool $public
     * @param bool $persist If specified, the temporary directory will persist and not be removed once the process
     *                      terminates
     *
     * @return static
     */
    public static function newTemporary(bool $public = false, bool $persist = false): static
    {
        if (!$persist) {
            // Return a non-persistent temporary directory that will be deleted once this process terminates
            $path = static::getProcessTemporaryPath($public) . Strings::getUuid();

            return static::new($path, PhoRestrictions::newWritable($path))->ensure();
        }

        $directory    = ($public ? DIRECTORY_PUBTMP : DIRECTORY_TMP);
        $restrictions = PhoRestrictions::newWritable($directory);

        return static::new($directory . Strings::getUuid(), $restrictions)
                     ->setAutoMount(false)
                     ->ensure();
    }


    /**
     * Returns the data/tmp directory specific for this process that will be removed once the process terminates
     *
     * The temporary directory returned will always be the same within one process
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newDataTmp(bool $writable = true, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_TMP . $sub_directory,
            PhoRestrictions::new(DIRECTORY_TMP . $sub_directory, $writable)
        )->ensure();
    }


    /**
     * Returns the data/content/cdn/LANGUAGE/PROJECT/ directory
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newCdn(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_PROJECT_CDN . $sub_directory,
            PhoRestrictions::new(DIRECTORY_PROJECT_CDN . $sub_directory, $writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_ROOT
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newRoot(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_ROOT . $sub_directory,
            PhoRestrictions::new(DIRECTORY_ROOT . $sub_directory, $writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path /
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newFilesystemRoot(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            '/' . $sub_directory,
            PhoRestrictions::new('/' . $sub_directory, $writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the specified domain
     *
     * @param string      $domain
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newDomain(string $domain, bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            $domain . ':/' . $sub_directory,
            PhoRestrictions::new($domain . ':/' . $sub_directory, $writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_COMMANDS
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newCommands(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_COMMANDS . $sub_directory,
            PhoRestrictions::new(DIRECTORY_COMMANDS . $sub_directory, $writable)
        )->setAutoMount(false);
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_WEB
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newWeb(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_WEB . $sub_directory,
            PhoRestrictions::new(DIRECTORY_WEB . $sub_directory, $writable)
        )->setAutoMount(false);
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_DATA
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newData(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_DATA . $sub_directory,
            PhoRestrictions::new(DIRECTORY_DATA . $sub_directory, $writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_DATA / PROJECT
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newDataProject(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_DATA . 'projects/' . Project::getVendorProject() . '/' . $sub_directory,
            PhoRestrictions::newDataProject($writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_DATA / PROJECT
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newPlugins(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_ROOT . 'Plugins/' . $sub_directory,
            PhoRestrictions::newPlugins($writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_DATA
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newDataSourcesProject(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_DATA . 'sources/' . Project::getVendorProject() . '/' . $sub_directory,
            PhoRestrictions::newDataSourcesProject($writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_DATA
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newDataSources(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_DATA . 'sources/' . $sub_directory,
            PhoRestrictions::new(DIRECTORY_DATA . 'sources/' . $sub_directory, $writable)
        );
    }


    /**
     * Returns a new PhoDirectory object for the path DIRECTORY_DATA
     *
     * @param bool        $writable
     * @param string|null $sub_directory
     *
     * @return static
     */
    public static function newUserFiles(bool $writable = false, ?string $sub_directory = null): static
    {
        $sub_directory = Strings::ensureBeginsNotWith($sub_directory, '/');

        return static::new(
            DIRECTORY_DATA . 'files/' . $sub_directory,
            PhoRestrictions::newUserFiles($writable, $sub_directory)
        )->ensure();
    }
}
