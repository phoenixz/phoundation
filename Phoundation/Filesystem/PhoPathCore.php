<?php

/**
 * Class PhoPathCore
 *
 * This library contains the basic functionalities to manage filesystem paths
 *
 * On relative, and absolute paths, paths with ./ and ../ and realpaths:
 *
 * PhoPathCore::normalizePath() only normalizes this objects path
 * PhoPathCore::absolutePath() normalizes and absolutes this objects path
 * PhoPathCore::realPath() normalizes, absolutes, and "reals" the this objects path
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Filesystem
 */


declare(strict_types=1);

namespace Phoundation\Filesystem;

use Exception;
use Phoundation\Cache\LocalCache;
use Phoundation\Core\Core;
use Phoundation\Core\Log\Log;
use Phoundation\Data\Interfaces\IteratorInterface;
use Phoundation\Data\Iterator;
use Phoundation\Filesystem\Exception\NotADirectoryException;
use Phoundation\Filesystem\Traits\TraitDataRestrictions;
use Phoundation\Data\Validator\Exception\ValidationFailedException;
use Phoundation\Databases\Sql\Exception\SqlException;
use Phoundation\Date\PhoDateTime;
use Phoundation\Date\Interfaces\PhoDateTimeInterface;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Exception\PhpException;
use Phoundation\Exception\UnderConstructionException;
use Phoundation\Filesystem\Commands\Df;
use Phoundation\Filesystem\Enums\EnumFileOpenMode;
use Phoundation\Filesystem\Exception\FileActionFailedException;
use Phoundation\Filesystem\Exception\FileExistsException;
use Phoundation\Filesystem\Exception\FileInvalidFormatException;
use Phoundation\Filesystem\Exception\FileNotExistException;
use Phoundation\Filesystem\Exception\FileNotOpenException;
use Phoundation\Filesystem\Exception\FileNotReadableException;
use Phoundation\Filesystem\Exception\FileNotSymlinkException;
use Phoundation\Filesystem\Exception\FileNotWritableException;
use Phoundation\Filesystem\Exception\FileOpenException;
use Phoundation\Filesystem\Exception\FileReadException;
use Phoundation\Filesystem\Exception\FileRenameException;
use Phoundation\Filesystem\Exception\FileSyncException;
use Phoundation\Filesystem\Exception\FilesystemException;
use Phoundation\Filesystem\Exception\FilesystemExtensionException;
use Phoundation\Filesystem\Exception\FileTruncateException;
use Phoundation\Filesystem\Exception\MountLocationNotFoundException;
use Phoundation\Filesystem\Exception\NotASymlinkException;
use Phoundation\Filesystem\Exception\PathNotDomainException;
use Phoundation\Filesystem\Exception\ReadOnlyModeException;
use Phoundation\Filesystem\Exception\SymlinkBrokenException;
use Phoundation\Filesystem\Interfaces\PhoDirectoryInterface;
use Phoundation\Filesystem\Interfaces\PhoFileInterface;
use Phoundation\Filesystem\Interfaces\PhoFilesInterface;
use Phoundation\Filesystem\Interfaces\PhoFilesystemInterface;
use Phoundation\Filesystem\Interfaces\PhoInfoInterface;
use Phoundation\Filesystem\Interfaces\PhoMimetypeInterface;
use Phoundation\Filesystem\Interfaces\PhoPathInterface;
use Phoundation\Filesystem\Interfaces\PhoRestrictionsInterface;
use Phoundation\Filesystem\Mimetypes\Exception\FilesystemMimetypeNotSupported;
use Phoundation\Filesystem\Mimetypes\PhoMimetypes;
use Phoundation\Filesystem\Mimetypes\PhoMimetype;
use Phoundation\Filesystem\Mounts\PhoMount;
use Phoundation\Filesystem\Mounts\PhoMounts;
use Phoundation\Filesystem\Requirements\Interfaces\RequirementsInterface;
use Phoundation\Filesystem\Requirements\Requirements;
use Phoundation\Filesystem\Traits\TraitDataBufferSize;
use Phoundation\Filesystem\Traits\TraitDataIsRelative;
use Phoundation\Os\Processes\Commands\Chmod;
use Phoundation\Os\Processes\Commands\Find;
use Phoundation\Os\Processes\Commands\Interfaces\FindInterface;
use Phoundation\Os\Processes\Commands\Interfaces\ZipInterface;
use Phoundation\Os\Processes\Commands\Tar;
use Phoundation\Os\Processes\Commands\Zip;
use Phoundation\Os\Processes\Exception\ProcessesException;
use Phoundation\Os\Processes\Exception\ProcessFailedException;
use Phoundation\Os\Processes\Process;
use Phoundation\Security\Incidents\EnumSeverity;
use Phoundation\Security\Incidents\Incident;
use Phoundation\Servers\Traits\TraitDataServer;
use Phoundation\Utils\Arrays;
use Phoundation\Utils\Strings;
use Phoundation\Web\Html\Components\Icons\Icon;
use Phoundation\Web\Html\Components\Icons\Interfaces\IconInterface;
use Stringable;
use Throwable;


class PhoPathCore implements PhoPathInterface
{
    use TraitDataRestrictions;
    use TraitDataBufferSize;
    use TraitDataIsRelative;
    use TraitDataServer;


    public const string DIRECTORY_SEPARATOR = '/';


    /**
     * The target file name in case operations creates copies of this file
     *
     * @var string|null $target
     */
    protected ?string $target = null;

    /**
     * The file for this object
     *
     * @var string|null $source
     */
    protected ?string $source = null;

    /**
     * The stream, if this file is opened
     *
     * @var mixed $stream
     */
    protected mixed $stream = null;

    /**
     * The type for this file
     *
     * @var int $type
     */
    protected int $type;

    /**
     * If the file is opened, specifies how it was opened
     *
     * @var EnumFileOpenMode|null $open_mode
     */
    protected ?EnumFileOpenMode $open_mode = null;

    /**
     * The path requirements system
     *
     * @var RequirementsInterface $requirements
     */
    protected RequirementsInterface $requirements;

    /**
     * PhoFiles under this path. If the current path is a file, this Iterator will contain only one entry, THIS file.
     *
     * @var PhoFilesInterface $files
     */
    protected PhoFilesInterface $files;

    /**
     * Cache for the mime type of this file
     *
     * @var string $mime
     */
    protected string $mime;

    /**
     * Tracks if any file access at all is enabled
     *
     * @var bool $read_enabled
     */
    protected static bool $read_enabled = true;

    /**
     * Tracks if any file access at all is enabled
     *
     * @var bool $write_enabled
     */
    protected static bool $write_enabled = true;

    /**
     * Tracks if this object has forced read/write access, ignoring restriction rules and core readonly modes
     *
     * @var bool $force_access
     */
    protected bool $force_access = false;

    /**
     * Tracks if this file object will attempt auto mounts
     *
     * @var bool $auto_mount
     */
    protected bool $auto_mount = true;


    /**
     * Returns Sets if this object has forced read/write access, ignoring restriction rules and core readonly modes
     *
     * @return bool
     */
    public function getForceAccess(): bool
    {
        return $this->force_access;
    }


    /**
     * Sets if this object has forced read/write access, ignoring restriction rules and core readonly modes
     *
     * @param bool $force_access
     *
     * @return static
     */
    public function setForceAccess(bool $force_access): static
    {
        $this->force_access = $force_access;
        return $this;
    }


    /**
     * Returns true if the path for this object is NULL (not set)
     *
     * @return bool
     */
    public function isNull(): bool
    {
        return $this->source === null;
    }


    /**
     * Returns true if the path for this object is NOT NULL (is set)
     *
     * @return bool
     */
    public function isSet(): bool
    {
        return $this->source !== null;
    }


    /**
     * Returns a new PhoPathInterface object with the specified restrictions
     *
     * @param mixed                                      $source
     * @param PhoRestrictionsInterface|array|string|null $restrictions
     *
     * @return PhoPathInterface
     * @throws FileNotExistException
     */
    public static function newExisting(Stringable|string|null $source = null, PhoRestrictionsInterface|array|string|null $restrictions = null): PhoPathInterface
    {
        if ($source instanceof PhoPathInterface) {
            if ($source->isDirectory()) {
                return PhoDirectory::new($source, $restrictions);
            }

            if ($source->exists()) {
                return PhoFile::new($source, $restrictions);
            }

        } else {
            $source = (string)$source;

            if (is_dir($source)) {
                return PhoDirectory::new($source, $restrictions);
            }

            if (file_exists($source)) {
                return PhoFile::new($source, $restrictions);
            }
        }

        throw new FileNotExistException(
            tr(
                'The specified path ":path" does not exist', [
                ':path' => $source,
            ]
            )
        );
    }


    /**
     * Returns the number of directories counted in the specified path
     *
     * @param mixed $path
     *
     * @return int
     */
    public static function countDirectories(mixed $path): int
    {
        // Remove any file that might contain / in the path name
        $path  = str_replace('\\/', '_', $path);
        $count = substr_count($path, '/');

        if (!$count and $path) {
            return 1;
        }

        return $count;
    }


    /**
     * Returns a version of the specified path that does not yet exist
     *
     * @param PhoPathInterface|string $path
     * @param string|null             $extension
     *
     * @return PhoPathInterface
     */
    public static function getAvailableVersion(PhoPathInterface|string $path, ?string $extension = null): PhoPathInterface
    {
        $prefix    = '';
        $version   = 97;
        $extension = Strings::ensureBeginsWith($extension, '.');
        $path      = PhoPath::new($path)->appendPath($extension);

        $path->getParentDirectoryObject()->ensure();

        while ($path->exists()) {
            if (++$version >= 123) {
                $prefix  .= 'z';
                $version = 97;

                if (strlen($prefix) > 3) {
                    // WTF? Seriously? 26^3 versions available? Something is funky here...
                    throw new OutOfBoundsException(
                        tr(
                            'Failed to find available version for file ":path"', [
                            ':path' => $path,
                        ]
                        )
                    );
                }
            }

            $path->setSource(Strings::untilReverse($path->getSource(), $extension) . $prefix . chr($version));
        }

        return $path;
    }


    /**
     * Returns a PhoPathInterface object with the specified path appended to this path
     *
     * @param PhoPathInterface|string     $path
     * @param Stringable|string|bool|null $absolute_prefix
     *
     * @return PhoFileInterface
     */
    public function appendPath(PhoPathInterface|string $path, Stringable|string|bool|null $absolute_prefix = false): PhoPathInterface
    {
        $path = $this->getSource() . Strings::ensureBeginsNotWith((string)$path, '/');

        return PhoPath::new($path, $this->_restrictions, $absolute_prefix);
    }


    /**
     * Path class toString method
     *
     * @return string
     */
    public function __toString(): string
    {
        return (string) $this->getSource();
    }


    /**
     * Returns the source of this object as-is
     *
     * @return string|null
     */
    public function getSourceUnprocessed(): ?string
    {
        return $this->source;
    }


    /**
     * Returns the path
     *
     * @param PhoPathInterface|string|null $from
     * @param bool                         $from_required
     *
     * @return string|null
     */
    public function getSource(PhoPathInterface|string|null $from = null, bool $from_required = false): ?string
    {
        if ($this->isDirectory()) {
            $return = Strings::slash($this->source);

        } else {
            $return = $this->source;
        }

        if ($from) {
            if ($from instanceof PhoPathInterface) {
                $from = $from->getSource();
            }

            return match ($from) {
                null       => $return,
                'commands' => Strings::from($return, DIRECTORY_COMMANDS, needle_required: $from_required),
                'data'     => Strings::from($return, DIRECTORY_DATA    , needle_required: $from_required),
                'root'     => Strings::from($return, DIRECTORY_ROOT    , needle_required: $from_required),
                'web'      => Strings::from($return, DIRECTORY_WEB     , needle_required: $from_required),
                default    => Strings::from($return, $from             , needle_required: $from_required),
            };
        }

        return $return;
    }


    /**
     * Returns a new file object starting from the specified path part
     *
     * @param PhoPathInterface|string|null $from
     *
     * @return PhoFileInterface
     */
    public function getFrom(PhoPathInterface|string|null $from = null): PhoFileInterface
    {
        return PhoFile::new($this->getSource($from), $this->_restrictions);
    }


    /**
     * Returns a new file object starting from the project ROOT directory plus the specified path part
     *
     * @param PhoPathInterface|string|null $from
     *
     * @return PhoFileInterface
     */
    public function getFromRoot(PhoPathInterface|string|null $from = null): PhoFileInterface
    {
        return $this->getFrom(DIRECTORY_ROOT . $from);
    }


    /**
     * Sets the file for this Path object
     *
     * @param Stringable|string|null      $path
     * @param Stringable|string|bool|null $absolute_prefix
     * @param bool                        $must_exist
     *
     * @return static
     */
    public function setSource(Stringable|string|null $path, Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = false): static
    {
        if ($this->isOpen()) {
            $this->close();
        }

        if ($absolute_prefix === false) {
            // No prefix was specified, if the path is relative, leave it as-is.
            // This may be useful, for example, with relative paths that may not even exist
            $this->source = (string) $path;

        } else {
            // Ensure absolute paths are absolute
            $this->source = static::absolutePath($path, $absolute_prefix, $must_exist);
        }

        if (strlen($this->source) > 2048) {
            throw new ValidationFailedException(tr('The specified path ":path" has more than 2048 characters which is not supported', [
                ':path' => $path,
            ]));
        }

        return $this;
    }


    /**
     * Returns true if the file is a directory
     *
     * @return bool
     */
    public function isDirectory(): bool
    {
        return $this->source and is_dir($this->source);
    }


    /**
     * Make this (relative) path an absolute path
     *
     * Will convert
     *
     * @param Stringable|string|bool|null $absolute_prefix
     * @param bool                        $must_exist
     *
     * @return static
     */
    public function makeAbsolute(Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = true): static
    {
        $this->source = static::absolutePath($this->source, $absolute_prefix, $must_exist);
        return $this;
    }


    /**
     * Make this (absolute) path a relative path
     *
     * @param PhoDirectoryInterface $from
     *
     * @return static
     */
    public function makeRelative(PhoDirectoryInterface $from): static
    {
        $this->source = static::relativePath($this, $from)->getSource();

        return $this;
    }


    /**
     * Make this path a real path
     *
     * Real path will resolve all symlinks, requires that the path exists!
     *
     * @param Stringable|string|bool|null $absolute_prefix
     * @param bool                        $must_exist
     * @param bool                        $resolve_basename
     *
     * @return static
     */
    public function makeReal(Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = false, bool $resolve_basename = false): static
    {
        $this->source = static::realpath($this->source, $absolute_prefix, $must_exist, $resolve_basename);
        return $this;
    }


    /**
     * Returns the absolute version of this path
     *
     * @param Stringable|string|bool|null $prefix
     * @param bool                        $must_exist
     *
     * @return string
     */
    public function getAbsolutePath(Stringable|string|bool|null $prefix = null, bool $must_exist = true): string
    {
        return static::absolutePath($this->source, $prefix, $must_exist);
    }


    /**
     * Returns the absolute version of this path
     *
     * @param Stringable|string|bool|null $prefix
     * @param bool                        $must_exist
     *
     * @return PhoPathInterface
     */
    public function getAbsolute(Stringable|string|bool|null $prefix = null, bool $must_exist = true): PhoPathInterface
    {
        return PhoPath::new($this->getAbsolutePath($prefix, $must_exist), $this->_restrictions);
    }


    /**
     * Returns a path string with the specified restrictions starting from the specified path, applying a number of
     * defaults
     *
     * . Is DIRECTORY_ROOT
     * ~ is the current shell's user home directory
     *
     * @param PhoPathInterface      $path
     * @param PhoDirectoryInterface $from
     *
     * @return static
     */
    public function relativePath(PhoPathInterface $path, PhoDirectoryInterface $from): PhoPathInterface
    {
        $relative = Strings::from($path->getSource(), $from->getSource(), needle_required: true);
        $relative = Strings::ensureBeginsNotWith($relative, '/');

        if ($relative) {
            return new PhoPath($relative, $path->getRestrictionsObject());
        }

        // Either the specified $from is exactly the same as from, or path does not start with from
        if ($path->getSource() === $from->getSource()) {
            throw new OutOfBoundsException(tr('Cannot make specified path ":path" relative, the specified from path ":from" is the same as the entire specified path', [
                ':path' => $path,
                ':from' => $from,
            ]));
        }

        throw new OutOfBoundsException(tr('Cannot make specified path ":path" relative, it does not start with the specified path ":from"', [
            ':path' => $path,
            ':from' => $from,
        ]));
    }


    /**
     * Returns the specified path with a trailing slash if it is a directory
     */
    protected static function ensureDirectorySlash(string $path): string
    {
        if (is_dir($path)) {
            $path = Strings::ensureEndsWith($path, '/');
        }

        return $path;
    }


    /**
     * Makes the specified path absolute if it is not
     *
     * The start character will be treated as follows:
     *
     * . Is DIRECTORY_START
     * ~ is the current shell's user home directory
     * / is considered absolute
     *
     * @param PhoPathInterface|string|null $path
     * @param Stringable|string|bool|null  $absolute_prefix
     * @param bool                         $must_exist
     *
     * @return static
     */
    public static function absolutePath(PhoPathInterface|string|null $path = null, Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = true): string
    {
        $path = trim((string) $path);

        if (LocalCache::exists('path::absolutePath', $path . $absolute_prefix)) {
            return LocalCache::getLastChecked();
        }

        $path = str_replace('//', '/', $path);

        if ($absolute_prefix === false) {
            // Do not make it absolute at all
            return static::ensureDirectorySlash((string) $path);
        }

        if (!$path) {
            // No path specified? Return the absolute prefix
            return static::ensureDirectorySlash(static::resolveAbsolutePrefix($absolute_prefix));
        }

        if (static::onDomain($path)) {
            // This is a domain:/file URL, it is already absolute
            return static::ensureDirectorySlash($path);
        }

        // Validate the specified path, it must be an actual path
        $path = static::validateFilename($path);

        switch ($path[0]) {
            case '/':
                // This is already an absolute directory
                // Normalize the path to resolve any ./ and ../ references that might break the path
                $return = $path;
                break;

            case '~':
                // This starts at the process users home directory
                if (empty($_SERVER['HOME'])) {
                    throw new OutOfBoundsException(tr('Cannot use "~" paths, cannot determine this users home directory'));
                }

                $return = Strings::slash($_SERVER['HOME'], '/') . Strings::ensureBeginsNotWith(substr($path, 1), '/');
                break;

            case '.':
                if (str_starts_with($path, './')) {
                    // This is the CWD (Take from DIRECTORY_START as getcwd() output might change during processing)
                    $return = DIRECTORY_START . substr($path, 2);
                    break;
                }

            // no break
            default:
                // Prefix $path with $prefix
                $absolute_prefix = static::resolveAbsolutePrefix($absolute_prefix);
                $return          = Strings::slash($absolute_prefix) . Strings::unslash($path);
        }

        // Path is now absolute, now normalize it too, so we can check if it exists
        $return = static::normalizePath($return);

        // If this is a directory, make sure it has a slash suffix
        if (file_exists($return)) {
            if (!is_link($return)) {
                if (is_dir($return)) {
                    $return = Strings::slash($return);
                }
            }

        } else {
            if ($must_exist) {
                throw FileNotExistException::new(tr('The resolved path ":resolved" for the specified path ":directory" with prefix ":prefix" does not exist', [
                    ':prefix'    => $absolute_prefix,
                    ':directory' => $path,
                    ':resolved'  => $return,
                ]))->addData([
                   'path' => $return,
                ]);
            }

            // The path does not exist, but apparently that's okay! Continue!
        }

        return LocalCache::set(static::ensureDirectorySlash($return), 'path::absolutePath', $path);
    }


    /**
     * Resolves the specified absolute prefix to an existing directory
     *
     * @param Stringable|string|bool|null $absolute_prefix
     *
     * @return string
     */
    protected static function resolveAbsolutePrefix(Stringable|string|bool|null $absolute_prefix): string
    {
        if ($absolute_prefix === true) {
            // Prefix true is considered the same as prefix null
            $absolute_prefix = null;
        }

        // This is not an absolute directory, make it an absolute directory
        $absolute_prefix = trim((string) $absolute_prefix);

        // Try to apply default prefixes
        $return = match ($absolute_prefix) {
            ''                       => DIRECTORY_ROOT,
            'css'                    => DIRECTORY_CDN . LANGUAGE . '/css/',
            'js', 'javascript'       => DIRECTORY_CDN . LANGUAGE . '/js/',
            'img', 'image', 'images' => DIRECTORY_CDN . LANGUAGE . '/img/',
            'font', 'fonts'          => DIRECTORY_CDN . LANGUAGE . '/fonts/',
            'video', 'videos'        => DIRECTORY_CDN . LANGUAGE . '/video/',
            default                  => $absolute_prefix,
        };

        return static::ensureDirectorySlash($return);
    }


    /**
     * Ensures that the object file name is valid
     *
     * @param string|null $file
     *
     * @return string|null
     */
    public static function validateFilename(?string $file = null): ?string
    {
        if ($file === null) {
            return null;
        }

        $file = trim($file);

        if (!$file) {
            throw new OutOfBoundsException(tr('No file specified'));
        }

        if (strlen($file) > 4096) {
            throw new OutOfBoundsException(tr('The object filename is too large with ":size" bytes', [
                ':size' => strlen($file),
            ]));
        }

        return Strings::ensureBeginsNotWith($file, 'file://');
    }


    /**
     * Returns the extension of the object's path
     *
     * @return string
     */
    public function getExtension(): string
    {
        return Strings::fromReverse($this->source, '.');
    }


    /**
     * Will check the file contents to detect mimetype and return what is the correct extension.
     *
     * @return string
     */
    public function getCorrectExtension(): string
    {
        return PhoMimetypes::getBestExtensionForMimetype($this->getMimetype());
    }


    /**
     * Returns true if this Path object has the specified extension
     *
     * @param string $extension
     *
     * @return bool
     */
    public function hasExtension(string $extension): bool
    {
        return str_ends_with($this->source, '.' . Strings::ensureBeginsNotWith($extension, '.'));
    }


    /**
     * Returns true if this file has the correct extension for its mimetype
     *
     * @return bool
     */
    public function extensionMatchesMimetype(): bool
    {
        try {
            return PhoMimetypes::new()->extensionMatchesMimetype($this->getExtension(), $this->getMimetype());

        } catch (FilesystemMimetypeNotSupported) {
            Incident::new()
                    ->setType(tr('Mimetype unsupported'))
                    ->setSeverity(EnumSeverity::medium)
                    ->setTitle(tr('File ":file" with extension ":ext" has mimetype ":mimetype" which is not supported', [
                        ':file'     => $this->source,
                        ':ext'      => $this->getExtension(),
                        ':mimetype' => $this->getMimetype(),
                    ]))
                    ->setDetails([
                        'file'     => $this->source,
                        'ext'      => $this->getExtension(),
                        'mimetype' => $this->getMimetype(),
                    ])
                    ->save();
        }

        return false;
    }


    /**
     * Will update the extension of this file if the current extension does not match the mimetype
     *
     * @note will use the last extension as the valid one,
     *
     * @param
     *
     * @return static
     */
    public function ensureExtensionMatchesMimetype(): static
    {
        // Cannot really check extensions if we got multiple
        $this->ensureSingleExtension();

        if ($this->extensionMatchesMimetype()) {
            return $this;
        }

        // CRAP! Someone specified the wrong extension for this file. Fix it!
        $correct_extension = $this->getCorrectExtension();
        $basename          = $this->getBasename();
        $correct_filename  = Strings::untilReverse($basename, '.') . '.' . $correct_extension;
        $correct_file      = $this->getParentDirectoryObject()->addPath($correct_filename);

        Incident::new()
                ->setType(tr('Incorrect file extension for mimetype'))
                ->setSeverity(EnumSeverity::medium)
                ->setTitle(tr('File ":file" has mimetype ":mimetype" which requires extension ":extension". Renaming to ":rename" to fix this issue', [
                    ':file'      => $this->getRootname(),
                    ':mimetype'  => $this->getMimetype(),
                    ':rename'    => $correct_filename,
                    ':extension' => $correct_extension,
                ]))
                ->setDetails([
                    'file'      => $this->source,
                    'mimetype'  => $this->getMimetype(),
                    'rename'    => $correct_filename,
                    'extension' => $correct_extension,
                ])
                ->save();

        return $this->rename($correct_file);
    }


    /**
     * Will update the extension of this file if the current extension does not match the mimetype
     *
     * @return static
     */
    public function checkExtensionMatchesMimetype(): static
    {
        // Cannot really check extensions if we got multiple
        $this->ensureSingleExtension();

        if ($this->extensionMatchesMimetype()) {
            return $this;
        }

        // Get the best extension for this file
        $extension = PhoMimetypes::getBestExtensionForMimetype($this->getMimetype());

        // Register a security incident
        Incident::new()
                ->setType(tr('Incorrect file extension for mimetype'))
                ->setSeverity(EnumSeverity::medium)
                ->setTitle(tr('File ":file" with extension ":current" has mimetype ":mimetype" which requires the extension ":extension"', [
                    ':file'      => $this->source,
                    ':current'   => $this->getExtension(),
                    ':mimetype'  => $this->getMimetype(),
                    ':extension' => $extension
                ]))
                ->setDetails([
                    'file'      => $this->source,
                    'ext'       => $this->getExtension(),
                    'mimetype'  => $this->getMimetype(),
                    'extension' => $extension,
                ])
                ->save()
                ->throw(FilesystemException::class);

        return $this;
    }


    /**
     * Will remove any extra file extensions to avoid windoos computers fracking shoot up.
     *
     * @note will use the last extension as the correct one
     *
     * @return static
     */
    public function ensureSingleExtension(): static
    {
        $basename          = $this->getBasename();
        $test_basename     = Strings::untilReverse($basename, '.');
        $correct_basename  = Strings::until($basename, '.');

        if ($test_basename === $correct_basename) {
            // File only has one extension, yay!
            return $this;
        }

        $correct_extension = $this->getCorrectExtension();
        $correct_filename  = $this->getParentDirectoryObject() . $correct_basename . '.' . $correct_extension;

        // Frack! Rename!
        Log::warning(ts('File ":file" has multiple extensions. Renaming to ":rename" to fix this', [
            ':file'      => $this->source,
            ':rename'    => $correct_filename,
        ]));


        return $this->rename($correct_filename);
    }


    /**
     * Will throw a FilesystemExtensionException if this file has multiple extensions
     *
     * @return static
     */
    public function checkSingleExtension(): static
    {
        $correct = Strings::skip($this->source, '.', 1);

        if ($correct === $this->source) {
            // File only has one extension, yay!
            return $this;
        }

        // Frack!
        $extensions = Strings::from($this->source, '.');
        $extensions = explode('.', $extensions);

        throw new FilesystemExtensionException(tr('File ":file" with mimetype ":mimetype" has multiple extensions ":ext"', [
            ':file'      => $this->source,
            ':ext'       => Strings::force($extensions, ', '),
            ':mimetype'  => $this->getMimetype(),
        ]));
    }


    /**
     * Returns true if the basename of this path matches the regular expression
     *
     * @param string $regular_expression
     * @return bool
     */
    public function basenameMatchesRegex(string $regular_expression): bool
    {
        return (bool) preg_match($regular_expression, $this->getBasename());
    }


    /**
     * Returns true if the basename of this path matches the regular expression
     *
     * @param string $regular_expression
     * @return bool
     */
    public function pathMatchesRegex(string $regular_expression): bool
    {
        return (bool) preg_match($regular_expression, $this->getSource());
    }


    /**
     * Returns true if the basename of this path matches the regular expression
     *
     * @param string $regular_expression
     * @return bool
     */
    public function parentDirectoryMatchesRegex(string $regular_expression): bool
    {
        return preg_match($regular_expression, $this->getParentDirectoryObject()->getSource());
    }


    /**
     * Returns the basename of this path
     *
     * @return string
     */
    public function getBasename(): string
    {
        return basename($this->source);
    }


    /**
     * Returns the path starting from DIRECTORY_ROOT
     *
     * @return string
     */
    public function getRootname(): string
    {
        return Strings::from(Strings::from($this->source, DIRECTORY_ROOT), DIRECTORY_DATA);
    }


    /**
     * Returns the stream for this file if it is opened. Will return NULL if closed
     *
     * @return mixed
     */
    public function getStream(): mixed
    {
        return $this->stream;
    }


    /**
     * Returns true if this object is the specified path
     *
     * @param string $path
     *
     * @return bool
     */
    public function isPath(string $path): bool
    {
        return Strings::ensureEndsNotWith($this->source, '/') === Strings::ensureEndsNotWith($path, '/');
    }


    /**
     * Returns if this object will attempt auto mounting
     *
     * @return bool
     */
    public function getAutoMount(): bool
    {
        return $this->auto_mount;
    }


    /**
     * Sets if this object will attempt auto mounting
     *
     * @param bool $auto_mount
     *
     * @return static
     */
    public function setAutoMount(bool $auto_mount): static
    {
        $this->auto_mount = $auto_mount;

        return $this;
    }


    /**
     * Returns the target file name in case operations create copies of this file
     *
     * @return string|null
     */
    public function getTarget(): ?string
    {
        if ($this->target === null) {
            // By default, assume target is the same as the source file
            return $this->source;
        }

        return $this->target;
    }


    /**
     * Sets the target file name in case operations create copies of this file
     *
     * @param Stringable|string $target
     *
     * @return static
     */
    public function setTarget(Stringable|string $target): static
    {
        $this->target = PhoPathCore::absolutePath($target, null, false);

        return $this;
    }


    /**
     * Checks if the specified file does not exist, throws exception if it does
     *
     * @param bool $force
     * @param bool $check_dead_symlink
     * @param bool $auto_mount
     *
     * @return static
     */
    public function checkNotExists(bool $force = false, bool $check_dead_symlink = false, bool $auto_mount = true): static
    {
        if ($this->exists($check_dead_symlink, $auto_mount)) {
            if (!$force) {
                throw new FileExistsException(tr('Specified file ":file" already exist', [
                    ':file' => $this->source,
                ]));
            }

            // Delete the file
            $this->delete();
        }

        return $this;
    }


    /**
     * Checks if the specified file exists
     *
     * @param bool $auto_mount
     * @param bool $check_dead_symlink
     *
     * @return bool
     */
    public function exists(bool $check_dead_symlink = false, bool $auto_mount = true): bool
    {
        return $this->getExists($check_dead_symlink, $auto_mount);
    }


    /**
     * Checks if the specified file exists
     *
     * @param bool $auto_mount
     * @param bool $check_dead_symlink
     *
     * @return bool
     */
    public function getExists(bool $check_dead_symlink = false, bool $auto_mount = true): bool
    {
        if (!$this->source) {
            // There is no path specified
            return false;
        }

        if (file_exists($this->source)) {
            return true;
        }

        // Oh noes! This path does not exist!
        // Maybe the basename of the path is a dead symlink?
        if ($check_dead_symlink) {
            if ($this->isLink()) {
                // The basename of this path DOES exist as a dead symlink
                return true;
            }

            // Nope, the path basename really does not exist!
        }

        // Maybe a section of the path  is not mounted?
        if ($this->auto_mount and $auto_mount) {
            if ($this->attemptAutoMount()) {
                // The path was auto mounted, so try again!
                return $this->exists($check_dead_symlink, false);
            }
        }

        return false;
    }


    /**
     * Returns true if the file is a symlink, whether its target exists or not
     *
     * @return bool
     */
    public function isLink(): bool
    {
        return is_link(Strings::ensureEndsNotWith($this->source, '/'));
    }


    /**
     * Follows the symlink and updates this object's path to be the target of the symlink
     *
     * @param bool $force
     * @param bool $all
     *
     * @return static
     */
    public function followLink(bool $force = false, bool $all = false): static
    {
        if ($this->isLink()) {
            if (!$this->isLinkAndTargetExists()) {
                throw new SymlinkBrokenException(tr('Cannot follow symlink ":path", the target does not exist', [
                    ':path' => $this->source,
                ]));
            }

            $this->source = static::absolutePath($this->getLinkTarget(true)->getSource());

            if ($this->isLink() and $all) {
                // The link target is a link too, and with $all set, we keep following!
                return $this->followLink($force, $all);
            }
        } else {
            if (!$force) {
                throw new NotASymlinkException(tr('Cannot follow file ":path", the file is not a symlink', [
                    ':path' => $this->source,
                ]));
            }
        }

        return $this;
    }


    /**
     * Ensures that the path is completely mounted and executes the callback if a mount was made
     *
     * @return bool
     * @todo Add support for recursive auto mounting
     */
    public function attemptAutoMount(): bool
    {
        if (!Core::getReady()) {
            // Cannot use auto mounter until the Core class is ready
            return false;
        }

        if (config()->getBoolean('filesystem.automounts.enabled', false)) {
            return false;
        }

        if (empty($this->_restrictions)) {
            Log::warning(ts('Skipping auto mount of path ":path" with class instance ":class" attempt because no filesystem restrictions were specified', [
                ':path'  => $this->source,
                ':class' => static::class,
            ]));

        } else {
            try {
                // Check if this path has a mount somewhere. If so, see if it needs auto-mounting
                $mount = PhoMount::getForPath($this->source, $this->_restrictions->makeWritable());

                if ($mount) {
                    if ($mount->autoMount()) {
                        return true;
                    }
                }

            } catch (SqlException $e) {
                if (!Core::inInitState()) {
                    Log::warning(ts('Failed to search for filesystem mounts in database because ":e", ignoring these possible mount requirements', [
                        ':e' => $e->getMessage(),
                    ]), 3);
                }
            }
        }

        return false;
    }


    /**
     * Delete a file weather it exists or not, without error, using the "rm" command
     *
     * @param string|bool $clean_path If specified, true, all directories above each specified pattern will be deleted as
     *                                well as long as they are empty. This way, no empty directories will be left lying
     *                                around
     * @param boolean     $sudo       If specified, true, the rm command will be executed using sudo
     * @param bool        $escape     If true, will escape the filename. This may cause issues when using wildcards, for
     *                                example
     * @param bool        $use_run_file
     *
     * @return static
     * @see PhoRestrictions::check() This function uses file location restrictions
     */
    public function delete(string|bool $clean_path = true, bool $sudo = false, bool $escape = true, bool $use_run_file = true): static
    {
        Log::action(ts('Deleting file ":file"', [':file' => $this->source]), 2);

        // Check filesystem restrictions
        $this->checkRestrictions(true)->checkWriteAccess();

        $path = $this->getAbsolute(must_exist: false);

        // Delete all specified patterns
        // Execute the rm command
        Process::new('rm', $this->_restrictions, which_command: false)
               ->setSudo($sudo)
               ->setUseRunFile($use_run_file)
               ->setTimeout(10)
               ->appendArgument(Strings::ensureEndsNotWith($path, '/'), $escape)           // All files to be deleted
               ->appendArgument('-f')                                                      // No questions asked
               ->appendArgument(($path->isDirectory() and !$path->isLink()) ? '-r' : null) // Only non-symlink directories delete recursive
               ->executeNoReturn();

        // If specified, to do so, clear the path upwards from the specified pattern
        if ($clean_path) {
            if ($clean_path === true) {
                // This will clean the parent path until a non-empty directory is encountered.
                $clean_path = null;
            }

            PhoDirectory::new(dirname($this->source), $this->_restrictions->getParent())
                       ->clearDirectory($clean_path, $sudo, use_run_file: $use_run_file);
        }

        clearstatcache();
        return $this;
    }


    /**
     * Checks restrictions against internal rules and throws an exception if no applicable match was found
     *
     * @param bool           $write
     * @param Throwable|null $e
     *
     * @return bool
     */
    public function hasRestrictions(bool $write, ?Throwable $e = null): bool
    {
        // Check restrictions
        $this->_restrictions->isRestricted(static::realPath($this->source), $write, $e);

        // Check system read / write access
        if ($write) {
            return $this->hasWriteAccess();
        }

        return $this->hasReadAccess();
    }


    /**
     * Checks restrictions against internal rules and throws an exception if no applicable match was found
     *
     * @param bool                        $write
     * @param Throwable|null              $e
     * @param Stringable|string|bool|null $absolute_prefix
     *
     * @return static
     */
    public function checkRestrictions(bool $write, ?Throwable $e = null, Stringable|string|bool|null $absolute_prefix = null): static
    {
        // Check restrictions
        $this->_restrictions->check(static::realPath($this->source, $absolute_prefix), $write, $e);

        // Check system read / write access
        if ($write) {
            return $this->checkWriteAccess($e);
        }

        return $this->checkReadAccess($e);
    }


    /**
     * Returns true if the path for this Path object is relative (and as such, starts NOT with /)
     *
     * @return bool
     */
    public function isRelative(): bool
    {
        if ($this->isOnDomain()) {
            return false;
        }

        return !str_starts_with($this->source, '/');
    }


    /**
     * Truncates a file to a given length
     *
     * @param int $size
     *
     * @return static
     */
    public function truncate(int $size): static
    {
        $this->checkOpen('truncate', EnumFileOpenMode::readWrite);

        $result = ftruncate($this->stream, $size);

        if (!$result) {
            throw new FileTruncateException(tr('Failed to truncate file ":file" to ":size" bytes', [
                ':file' => $this->source,
                ':size' => $size,
            ]));
        }

        return $this;
    }


    /**
     * Output all remaining data on a file pointer to the output buffer
     *
     * @return int The number of bytes
     */
    public function fpassthru(): int
    {
        $this->checkOpen('fpassthru');

        return fpassthru($this->stream);
    }


    /**
     * Returns true if this path can be read
     *
     * @return bool
     */
    public function isReadable(): bool
    {
        try {
            // Check filesystem restrictions
            $this->checkReadable();

            return true;

        } catch (FilesystemException) {
            return false;
        }
    }


    /**
     * Returns true if this path can be written
     *
     * @return bool
     */
    public function isWritable(): bool
    {
        try {
            // Check filesystem restrictions
            $this->checkWritable();

            return true;

        } catch (FilesystemException) {
            return false;
        }
    }


    /**
     * Returns array with all permission information about the object files.
     *
     * Idea taken from http://php.net/manual/en/function.fileperms.php
     *
     * @return string
     */
    public function getHumanReadableFileType(): string
    {
        // Check filesystem restrictions
        $this->checkRestrictions(true);
        $this->exists();

        $perms     = fileperms($this->source);
        $socket    = (($perms & 0xC000) == 0xC000);
        $symlink   = (($perms & 0xA000) == 0xA000);
        $regular   = (($perms & 0x8000) == 0x8000);
        $bdevice   = (($perms & 0x6000) == 0x6000);
        $cdevice   = (($perms & 0x2000) == 0x2000);
        $directory = (($perms & 0x4000) == 0x4000);
        $fifopipe  = (($perms & 0x1000) == 0x1000);

        if ($socket) {
            // This file is a socket
            $return = 'socket';
        } elseif ($symlink) {
            // This file is a symbolic link
            $return = 'symbolic link';
        } elseif ($regular) {
            // This file is a regular file
            $return = 'regular file';
        } elseif ($bdevice) {
            // This file is a block device
            $return = 'block device';
        } elseif ($directory) {
            // This file is a directory
            $return = 'directory';
        } elseif ($cdevice) {
            // This file is a character device
            $return = 'character device';
        } elseif ($fifopipe) {
            // This file is a FIFO pipe
            $return = 'fifo pipe';
        } else {
            // This file is an unknown type
            $return = 'unknown';
        }

        return $return;
    }


    /**
     * Returns array with all permission information about the object files.
     *
     * Idea taken from http://php.net/manual/en/function.fileperms.php
     *
     * @return array
     */
    public function getHumanReadableFileMode(): array
    {
        // Check filesystem restrictions
        $this->checkRestrictions(false);
        $this->exists();

        $perms  = fileperms($this->source);
        $return = [];

        $return['socket']    = (($perms & 0xC000) == 0xC000);
        $return['symlink']   = (($perms & 0xA000) == 0xA000);
        $return['regular']   = (($perms & 0x8000) == 0x8000);
        $return['bdevice']   = (($perms & 0x6000) == 0x6000);
        $return['cdevice']   = (($perms & 0x2000) == 0x2000);
        $return['directory'] = (($perms & 0x4000) == 0x4000);
        $return['fifopipe']  = (($perms & 0x1000) == 0x1000);
        $return['perms']     = $perms;
        $return['unknown']   = false;

        if ($return['socket']) {
            // This file is a socket
            $return['mode'] = 's';
            $return['type'] = 'socket';
        } elseif ($return['symlink']) {
            // This file is a symbolic link
            $return['mode'] = 'l';
            $return['type'] = 'symbolic link';
        } elseif ($return['regular']) {
            // This file is a regular file
            $return['mode'] = '-';
            $return['type'] = 'regular file';
        } elseif ($return['bdevice']) {
            // This file is a block device
            $return['mode'] = 'b';
            $return['type'] = 'block device';
        } elseif ($return['directory']) {
            // This file is a directory
            $return['mode'] = 'd';
            $return['type'] = 'directory';
        } elseif ($return['cdevice']) {
            // This file is a character device
            $return['mode'] = 'c';
            $return['type'] = 'character device';
        } elseif ($return['fifopipe']) {
            // This file is a FIFO pipe
            $return['mode'] = 'p';
            $return['type'] = 'fifo pipe';
        } else {
            // This file is an unknown type
            $return['mode']    = 'u';
            $return['type']    = 'unknown';
            $return['unknown'] = true;
        }

        $return['owner'] = [
            'r' => ($perms & 0x0100),
            'w' => ($perms & 0x0080),
            'x' => (($perms & 0x0040) and !($perms & 0x0800)),
            's' => (($perms & 0x0040) and ($perms & 0x0800)),
            'S' => ($perms & 0x0800),
        ];

        $return['group'] = [
            'r' => ($perms & 0x0020),
            'w' => ($perms & 0x0010),
            'x' => (($perms & 0x0008) and !($perms & 0x0400)),
            's' => (($perms & 0x0008) and ($perms & 0x0400)),
            'S' => ($perms & 0x0400),
        ];

        $return['other'] = [
            'r' => ($perms & 0x0004),
            'w' => ($perms & 0x0002),
            'x' => (($perms & 0x0001) and !($perms & 0x0200)),
            't' => (($perms & 0x0001) and ($perms & 0x0200)),
            'T' => ($perms & 0x0200),
        ];

        // Owner
        $return['mode'] .= (($perms & 0x0100) ? 'r' : '-');
        $return['mode'] .= (($perms & 0x0080) ? 'w' : '-');
        $return['mode'] .= (($perms & 0x0040) ? (($perms & 0x0800) ? 's' : 'x') : (($perms & 0x0800) ? 'S' : '-'));

        // Group
        $return['mode'] .= (($perms & 0x0020) ? 'r' : '-');
        $return['mode'] .= (($perms & 0x0010) ? 'w' : '-');
        $return['mode'] .= (($perms & 0x0008) ? (($perms & 0x0400) ? 's' : 'x') : (($perms & 0x0400) ? 'S' : '-'));

        // Other
        $return['mode'] .= (($perms & 0x0004) ? 'r' : '-');
        $return['mode'] .= (($perms & 0x0002) ? 'w' : '-');
        $return['mode'] .= (($perms & 0x0001) ? (($perms & 0x0200) ? 't' : 'x') : (($perms & 0x0200) ? 'T' : '-'));

        return $return;
    }


    /**
     * Returns true if the specified mimetype matches
     *
     * If either the primary (if secondary is left empty), or both primary and secondary match, the method will return
     * true
     *
     * note: The primary part may also contain the entire mimetype (both primary and secondary types, separated by a
     *       slash), like image/jpeg
     *
     * @param string      $primary
     * @param string|null $secondary
     *
     * @return bool
     */
    public function mimetypeMatches(string $primary, ?string $secondary = null): bool
    {
        if (empty($secondary)) {
            if (str_contains($primary, '/')) {
                return $this->getMimetype() === $primary;
            }

            return $primary === Strings::until($this->getMimetype(), '/');
        }

        return $this->getMimetype() === $primary . '/' . $secondary;
    }


    /**
     * Returns a PhoMimetypeInterface object for this file
     *
     * @return PhoMimetypeInterface
     */
    public function getMimetypeObject(): PhoMimetypeInterface
    {
        return PhoMimetype::newFromPath($this->makeAbsolute());
    }


    /**
     * Returns the mimetype data for the object file
     *
     * @return string The mimetype data for the object file
     *
     * @throws FilesystemException
     *
     * @version 2.4: Added documentation
     *
     */
    public function getMimetype(): string
    {
        // Check filesystem restrictions
        $this->checkRestrictions(false);

        if (empty($this->mime)) {
            if (is_dir($this->source)) {
                $this->mime = 'directory/directory';

            } else {
                try {
                    $r          = finfo_open(FILEINFO_MIME_TYPE); // return mime type ala mimetype extension
                    $this->mime = finfo_file($r, $this->source);

                } catch (Throwable $e) {
                    // We failed to get mimetype data. Find out why and throw exception
                    $this->checkReadable('', new FilesystemException(tr('Failed to get mimetype information for file ":file"', [
                        ':file' => $this->source,
                    ]), previous: $e));

                    // static::checkReadable() will have thrown an exception, but throw this anyway just to be sure
                    throw new FilesystemException(tr('Failed to get mimetype information for file ":file"', [
                        ':file' => $this->source,
                    ]), previous: $e);
                }
            }
        }

        return $this->mime;
    }


    /**
     * Check if the object file exists and is readable. If not both, an exception will be thrown
     *
     * On various occasions, this method could be used AFTER a file read action failed and is used to explain WHY the
     * read action failed. Because of this, the method optionally accepts $previous_e which would be the exception that
     * is the reason for this check in the first place. If specified, and the method cannot file reasons why the file
     * would not be readable (ie, the file exists, and can be read accessed), it will throw an exception with the
     * previous exception attached to it
     *
     * @param string|null    $type          This is the label that will be added in the exception indicating what type
     *                                      of file it is
     * @param Throwable|null $previous_e    If the file is okay, but this exception was specified, this exception will
     *                                      be thrown
     *
     * @return static
     * @throw FileNotReadableException | FileNotExistException
     */
    public function checkReadable(?string $type = null, ?Throwable $previous_e = null): static
    {
        // Check filesystem restrictions
        $this->checkRestrictions(false, $previous_e);

        if (!$this->exists()) {
            if (!file_exists(dirname($this->source))) {
                // The file does not exist and neither does its parent directory
                throw new FileNotExistException(tr('The ":type" type file ":file" cannot be read because the directory ":directory" does not exist', [
                    ':type'      => $type ?: ts('unknown'),
                    ':file'      => $this->source,
                    ':directory' => dirname($this->source),
                ]), $previous_e);
            }

            throw new FileNotExistException(tr('The ":type" type file ":file" cannot be read because it does not exist', [
                ':type' => $type ?: ts('unknown'),
                ':file' => $this->source,
            ]), $previous_e);
        }

        if (!is_readable($this->source)) {
            throw new FileNotReadableException(tr('The ":type" type file ":file" cannot be read', [
                ':type' => $type ?: ts('unknown'),
                ':file' => $this->source,
            ]), $previous_e);
        }

        if ($previous_e) {
            throw $previous_e;
//            // This method was called because a read action failed, throw an exception for it
//            throw new FilesystemException(tr('The:type file ":file" cannot be read because of an unknown error', [
//                ':type' => ($type ? '' : ' ' . $type),
//                ':file' => $this->file
//            ]), $previous_e);
        }

        return $this;
    }


    /**
     * Securely delete a file weather it exists or not, without error, using the "shred" command
     *
     * Since shred does not have a recursive option, this function will use "find" to find all files matching the
     * specified pattern, and will delete them all
     *
     * @param string|bool $clean_path
     * @param bool        $sudo
     *
     * @return static
     */
    public function secureDelete(string|bool $clean_path = true, bool $sudo = false): static
    {
        // Check filesystem restrictions
        $this->checkRestrictions(true);

        // Delete all specified patterns
        // Execute the rm command
        Process::new('find', $this->_restrictions)
               ->setSudo($sudo)
               ->setTimeout(60)
               ->appendArgument($this->source)
               ->appendArgument('-exec')
               ->appendArgument('shred')
               ->appendArgument('--remove=wipe')
               ->appendArgument('-f')
               ->appendArgument('-n')
               ->appendArgument('3')
               ->appendArgument('-z')
               ->appendArgument('{}')
               ->appendArgument('\;')
               ->executeReturnArray();

        // If specified, to do so, clear the path upwards from the specified pattern
        if ($clean_path) {
            if ($clean_path === true) {
                // This will clean path until a non-empty directory is encountered.
                $clean_path = null;
            }

            PhoDirectory::new(dirname($this->source))->clearDirectory($clean_path, $sudo);
        }

        return $this;
    }


    /**
     * Moves this file to the specified target, will try to ensure target directory exists
     *
     * @param PhoPathInterface     $_target
     * @param PhoRestrictions|null $restrictions
     *
     * @return static
     */
    public function move(PhoPathInterface $_target, ?PhoRestrictionsInterface $restrictions = null): static
    {
        $_target = new PhoPath($_target, $restrictions);
        $_target->makeAbsolute(must_exist: false);

        // Check the target directory exists, if so must be directory
        if ($_target->exists()) {
            // Target exists. It has to be a directory where we can move into, or fail!
            if (!$_target->isDirectory()) {
                throw FileExistsException::new(tr('The specified target ":target" already exists', [
                    ':target' => $_target,
                ]));
            }

            // Target exists and is directory. Rename target to "this file in the target directory"
            $_target = $_target->appendPath($this->getBasename());

        } else {
            // Target does not exist
            if ($_target instanceof PhoDirectoryInterface) {
                // If the target is indicated to be a directory (because it ends with a slash) then it should be created
                $_target->ensure();

            } else {
                // Ensure that the target parent directory exists
                $_target->getParentDirectoryObject()->ensure();
            }
        }

        // Check restrictions and execute move
        $this->checkRestrictions(true);
        $_target->checkRestrictions(true);

        rename($this->source, $_target->getSource());

        // Update this object path and restrictions to the target, and we are done
        return $this->setSource($_target->getSource())
                    ->setRestrictionsObject($_target->getRestrictionsObject());
    }


    /**
     * Switches file mode to the new value and returns the previous value
     *
     * @param string|int $mode
     *
     * @return string|int
     */
    public function switchMode(string|int $mode): string|int
    {
        $old_mode = $this->getRequiredMode();
        $this->chmod($mode);

        return $old_mode;
    }


    /**
     * Returns the file mode as an octal number
     *
     * @return int
     */
    public function getRequiredMode(): int
    {
        $mode = fileperms($this->getSource());

        if ($mode === false) {
            $this->checkReadable('getMode', FilesystemException::new(ts('Failed to get file mode for file ":file"', [
                ':file' => $this->getSource(),
            ])));
        }

        return $mode;
    }


    /**
     * Returns the file mode for the object file in octal mode
     *
     * @return string
     */
    public function getOctalMode(): string
    {
        return decoct($this->getRequiredMode());
    }


    /**
     * Returns the file mode permission for the object file in octal form
     *
     * @return string
     */
    public function getModePermissions(): string
    {
        return substr($this->getOctalMode(), -3, 3);
    }


    /**
     * Returns permissions for the owner of this file
     *
     * @return string
     */
    public function getOwnerPermissions(): string
    {
        $mode = $this->getRequiredMode();

        return (($mode & 0x0100) ? 'r' : '-') .
               (($mode & 0x0080) ? 'w' : '-') .
               (($mode & 0x0040) ? (($mode & 0x0800) ? 's' : 'x')
                   : (($mode & 0x0800) ? 'S' : '-'));
    }


    /**
     * Returns permissions for users that are members of the group of this file
     *
     * @return string
     */
    public function getGroupPermissions(): string
    {
        $mode = $this->getRequiredMode();

        return (($mode & 0x0020) ? 'r' : '-') .
               (($mode & 0x0010) ? 'w' : '-') .
               (($mode & 0x0008) ? (($mode & 0x0400) ? 's' : 'x')
                   : (($mode & 0x0400) ? 'S' : '-'));
    }


    /**
     * Returns permissions for world users
     *
     * @return string
     */
    public function getWorldPermissions(): string
    {
        $mode = $this->getRequiredMode();

        return (($mode & 0x0004) ? 'r' : '-') .
               (($mode & 0x0002) ? 'w' : '-') .
               (($mode & 0x0001) ? (($mode & 0x0200) ? 't' : 'x')
                   : (($mode & 0x0200) ? 'T' : '-'));
    }


    /**
     * Returns the file permissions for owner, group, world
     *
     * @return string
     */
    public function getPermissions(): string
    {
        return $this->getOwnerPermissions() . $this->getGroupPermissions() . $this->getWorldPermissions();
    }


    /**
     * Returns true if the file is owner executable
     *
     * @return bool
     */
    public function isOwnerReadable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0100);
    }


    /**
     * Returns true if the file is owner executable
     *
     * @return bool
     */
    public function isOwnerWritable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0080);
    }


    /**
     * Returns true if the file is owner executable
     *
     * @return bool
     */
    public function isOwnerExecutable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0800);
    }


    /**
     * Returns true if the file is group executable
     *
     * @return bool
     */
    public function isGroupReadable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0020);
    }


    /**
     * Returns true if the file is group executable
     *
     * @return bool
     */
    public function isGroupWritable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0010);
    }


    /**
     * Returns true if the file is group executable
     *
     * @return bool
     */
    public function isGroupExecutable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0400);
    }


    /**
     * Returns true if the file is world executable
     *
     * @return bool
     */
    public function isWorldReadable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0004);
    }


    /**
     * Returns true if the file is world executable
     *
     * @return bool
     */
    public function isWorldWritable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0002);
    }


    /**
     * Returns true if the file is world executable
     *
     * @return bool
     */
    public function isWorldExecutable(): bool
    {
        return (bool) ($this->getRequiredMode() & 0x0200);
    }


    /**
     * Returns all the stat data for the object file, or if key is specified, the value for said key
     *
     * $key can have one of the following values. If a different value is specified, an OutOfBoundsException will be
     * thrown
     *
     * 0  dev     device number ***
     * 1  ino     inode number ****
     * 2  mode    inode protection mode *****
     * 3  nlink   number of links
     * 4  uid     userid of owner *
     * 5  gid     groupid of owner *
     * 6  rdev    device type, if inode device
     * 7  size    size in bytes
     * 8  atime   time of last access (Unix timestamp)
     * 9  mtime   time of last modification (Unix timestamp)
     * 10 ctime   time of last inode change (Unix timestamp)
     * 11 blksize block size of filesystem IO **
     * 12 blocks  number of 512-byte blocks allocated **
     *
     * @param string|null $key
     *
     * @return array|int
     * @throws Throwable
     */
    public function getStat(?string $key = null): array|int
    {
        // Check filesystem restrictions
        $this->checkRestrictions(false);

        try {
            $stat = stat($this->source);

            if ($stat) {
                if ($key) {
                    if (array_key_exists($key, $stat)) {
                        return $stat[$key];
                    }

                    throw new OutOfBoundsException(tr('Specified stat key ":key" does not exist for file ":file"', [
                        ':key'  => $key,
                        ':file' => $this->source,
                    ]));
                }

                return $stat;
            }

            throw new FilesystemException(tr('Failed to read stat data for file ":file"', [
                ':file' => $this->source,
            ]));

        } catch (Throwable $e) {
            if ($e instanceof OutOfBoundsException) {
                throw $e;
            }

            $this->checkReadable(null, $e);
            // static::checkReadable() will have thrown an exception, but throw this anyway just to be sure
            throw $e;
        }
    }


    /**
     * Change file mode, optionally recursively
     *
     * @param string|int $mode      The mode to apply to the specified file (and all files below if recursive is
     *                              specified)
     * @param boolean    $recursive If set to true, apply specified mode to the specified file and all files below by
     *                              recursion
     * @param bool       $sudo
     *
     * @return static
     * @see $this->chown()
     */
    public function chmod(string|int $mode, bool $recursive = false, bool $sudo = false): static
    {
        if (!($mode)) {
            throw new OutOfBoundsException(tr('No file mode specified'));
        }

        if (!$this->source) {
            throw new OutOfBoundsException(tr('No file specified'));
        }

        // Check filesystem restrictions
        $this->checkRestrictions(true);

        if ($recursive or is_string($mode)) {
            if (is_numeric($mode)) {
                // Use operating system chmod command as PHP chmod does not support these functions
                Process::new('chmod', $this->_restrictions)
                       ->setSudo($sudo)
                       ->appendArguments([
                           ($recursive ? '-R' : null),
                           '0' . decoct($mode),
                           $this->source,
                       ])
                       ->executeReturnArray();
            } else {
                Chmod::new($this->getParentDirectoryObject())->do($this->getSource(), $mode, false);
            }

        } else {
            try {
                chmod($this->source, $mode);

            } catch (PhpException $e) {
                throw FilesystemException::new(ts('Failed to change mode for file ":file"', [
                    ':file' => $this->source,
                ]), $e)->addData([
                    'file' => $this->source,
                ]);
            }
        }

        return $this;
    }


    /**
     * Returns the path octal filemode into a text readable filemode (rwxrwxrwx)
     *
     * @return string
     */
    public function getModeHumanReadable(): string
    {
        $return = '';
        $mode   = $this->getRequiredMode();
        $mode   = substr(decoct($mode), -3, 3);

        for ($i = 0; $i < 3; $i++) {
            $number = (int) substr($mode, $i, 1);

            if (($number - 4) >= 0) {
                $return .= 'r';
                $number -= 4;

            } else {
                $return .= '-';
            }

            if (($number - 2) >= 0) {
                $return .= 'w';
                $number -= 2;

            } else {
                $return .= '-';
            }

            if (($number - 1) >= 0) {
                $return .= 'x';

            } else {
                $return .= '-';
            }
        }

        return $return;
    }


    /**
     * Update the object file owner and group
     *
     * @param string|null $user
     * @param string|null $group
     * @param bool        $recursive
     *
     * @return static
     * @see  $this->chmod()
     *
     * @note This function ALWAYS requires sudo as chown is a root only filesystem command
     */
    public function chown(?string $user = null, ?string $group = null, bool $recursive = false): static
    {
        // Check filesystem restrictions
        $this->checkRestrictions(true);

        if (!$user) {
            $user = posix_getpwuid(posix_getuid());
            $user = $user['name'];
        }

        if (!$group) {
            $group = posix_getpwuid(posix_getuid());
            $group = $group['name'];
        }

        foreach ($this->source as $pattern) {
            Process::new('chown', $this->_restrictions)
                   ->setSudo(true)
                   ->appendArgument($recursive ? '-R' : null)
                   ->appendArgument($user . ':' . $group)
                   ->appendArguments($this->source)
                   ->executeReturnArray();
        }

        return $this;
    }


    /**
     * Ensure that the object file is readable
     *
     * This method will ensure that the object file will exist and is readable. If it does not exist, an empty file
     * will be created in the parent directory of the specified $this->file
     *
     * @param int|null $mode
     *
     * @return bool
     */
    public function ensureFileReadable(?int $mode = null): bool
    {
        // Check filesystem restrictions
        $this->checkRestrictions(false);

        // If the object file exists and is writable, then we are done.
        if (is_readable($this->source)) {
            return true;
        }

        // From here the file is not writable. It may not exist, or it may simply not be writable. Let's continue...
        if (file_exists($this->source)) {
            // Great! The file exists, but it is not writable at this moment. Try to make it readable.
            try {
                Log::warning(ts('The file ":file" :realis not readable. Attempting to apply default file mode ":mode"', [
                    ':file' => $this->source,
                    ':real' => $this->getRealPathLogString(),
                    ':mode' => $mode,
                ]));

                $this->chmod('u+r');

            } catch (ProcessesException) {
                throw new FileNotWritableException(tr('The file ":file" :realis not writable, and could not be made writable', [
                    ':file' => $this->source,
                    ':real' => $this->getRealPathLogString(),
                ]));
            }
        }

        // As of here we know the file does not exist. Attempt to create it. First ensure the parent directory exists.
        PhoDirectory::new(dirname($this->source), $this->_restrictions)->ensure();

        Log::action(ts('Creating non existing file ":file" with file mode ":mode"', [
            ':mode' => Strings::fromOctal($mode),
            ':file' => $this->source,
        ]));

        return false;
    }


    /**
     * Returns a "Real directory ":directory" string if the internal path does not match the internal real_path
     *
     * @return string|null
     */
    protected function getRealPathLogString(): ?string
    {
        if ($this->source === $this->getRealPath()) {
            return null;
        }

        return tr('(Real path ":directory") ', [':directory' => $this->getRealPath()]);
    }


    /**
     * Returns the part of the path that exists, '/' if none of it exists
     *
     * @param string $path
     *
     * @return string
     */
    public static function getExistingPart(string $path): string
    {
        if (str_starts_with($path, '/')) {
            while (!file_exists($path)) {
                $path = dirname($path);
            }

            return $path;
        }

        if (trim($path)) {
            throw FilesystemException::new(ts('Cannot check for existing part of path ":path", the path is not absolute', [
                ':path' => $path,
            ]))->setData([
                'path' => $path,
            ]);
        }

        throw FilesystemException::new(ts('Cannot check for existing part, no path specified'));
    }


    /**
     * Returns the realpath of the specified path without the need for the path to actually exists
     *
     * NOTE: This method does this by finding the part of the path that does exist, getting a realpath of THAT part, and then adding the rest to it.
     *
     * @param string $path
     *
     * @return string
     */
    public static function getRealPathSafe(string $path): string
    {
        $existing     = static::getExistingPart($path);
        $not_existing = Strings::from($path, $existing);

        return realpath($existing) . $not_existing;
    }


    /**
     * Returns the absolute and real path for the specified path
     *
     * While PHP realpath() call may return false if the specified path does not exist, this method will both ensure the
     * parent directory of the specified path exists and a valid absolute and real path is always returned
     *
     * @param PhoPathInterface|string     $path
     * @param Stringable|string|bool|null $absolute_prefix
     * @param bool                        $must_exist
     * @param bool                        $resolve_basename
     *
     * @return string
     * @todo add InstanceCache support
     */
    public static function realPath(PhoPathInterface|string $path, Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = false, bool $resolve_basename = false): string
    {
        $path = trim((string) $path);
        $real = PhoPath::absolutePath($path, $absolute_prefix, $must_exist);

        if (static::onDomain($real)) {
            // This is a domain:/file URL, we cannot make this real
            return $path;
        }

        // Ensure that the parent directory exists to make the path real.
        // Use FsRestrictionsAllowAll as FsRestrictions will use PhoPathCore::realPath() and cause endless loops!
        $base   = basename($real);
        $parent = dirname($real);

        if ($must_exist) {
            $parent = PhoDirectory::new($parent, new PhoRestrictionsAllowAll())->ensure()->getSource();
            $parent = realpath($parent);

        } else {
            $parent = static::getRealPathSafe($parent);
        }

        if (!$parent) {
            throw new FilesystemException(tr('Failed to convert parent of path ":path" into a realpath', [
                ':path' => $real,
            ]));
        }

        $real = Strings::slash($parent) . $base;

        if ($resolve_basename) {
            // Now try to make the last part real too
            $real = realpath($real);
        }

        if ($real) {
            return static::ensureDirectorySlash($real);
        }

        return static::ensureDirectorySlash(Strings::slash($parent) . $base);
    }


    /**
     * Wrapper for realpath() that will not crash with an exception if the specified string is not a real directory
     *
     * @param Stringable|string|bool|null $absolute_prefix
     * @param bool                        $must_exist
     * @param bool                        $resolve_basename
     *
     * @return string The real directory extrapolated from the specified $directory, if exists. False if whatever was
     *                specified does not exist.
     */
    public function getRealPath(Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = false, bool $resolve_basename = false): string
    {
        return static::realPath($this->source, $absolute_prefix, $must_exist, $resolve_basename);
    }


    /**
     * Wrapper for realpath() that will not crash with an exception if the specified string is not a real directory
     *
     * @return PhoPathInterface The real directory extrapolated from the specified $directory, if exists. False if
     *                         whatever was specified does not exist.
     */
    public function getReal(Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = false): PhoPathInterface
    {
        return static::new($this->getRealPath($absolute_prefix, $must_exist), $this->_restrictions);
    }


    /**
     * Ensure that the object file is writable
     *
     * This method will ensure that the object file will exist and is writable. If it does not exist, an empty file
     * will be created in the parent directory of the specified $this->file
     *
     * @param int|null $mode
     *
     * @return bool
     */
    public function ensureFileWritable(?int $mode = null): bool
    {
        // Check filesystem restrictions
        $this->checkRestrictions(true);

        // If the object file exists and is writable, then we are done.
        if (is_writable($this->source)) {
            return true;
        }

        // From here, the file is not writable. It may not exist, or it may simply not be writable. Lets continue...
        if (file_exists($this->source)) {
            // Great! The file exists, but it is not writable at this moment. Try to make it writable.
            try {
                Log::warning(ts('The file ":file" :real is not writable. Attempting to apply default file mode ":mode"', [
                    ':file' => $this->source,
                    ':real' => $this->getRealPathLogString(),
                    ':mode' => $mode,
                ]));

                $this->chmod('u+w');

            } catch (ProcessesException) {
                throw new FileNotWritableException(tr('The file ":file" :real is not writable, and could not be made writable', [
                    ':file' => $this->source,
                    ':real' => $this->getRealPathLogString(),
                ]));
            }
        }

        // As of here we know the file does not exist. Attempt to create it. First ensure the parent directory exists.
        PhoDirectory::new(dirname($this->source), $this->_restrictions->getParent())
                 ->ensure();

        return false;
    }


    /**
     * Returns true if the file is a symlink AND its target exists
     *
     * @return bool
     */
    public function isLinkAndTargetExists(): bool
    {
        return is_link($this->source) and file_exists($this->source);
    }


    /**
     * Returns true if the file is a symlink AND its target exists
     *
     * @return bool
     */
    public function isLinkAndTargetDoesNotExist(): bool
    {
        return is_link($this->source) and !file_exists($this->source);
    }


    /**
     * Returns true if this file is a FIFO
     *
     * @return bool
     */
    public function isFifo(): bool
    {
        if (!$this->type) {
            $this->getType();
        }

        return $this->type == 0010000; // S_IFIFO
    }


    /**
     * Returns true if this file is stored on an encrypted filesystem
     *
     * @return bool
     */
    public function isEncrypted(): bool
    {
        return $this->getFilesystemObject()->isEncrypted();
    }


    /**
     * Returns the file type
     *
     * @return string|int|null
     */
    public function getType(): string|int|null
    {
        if (empty($this->type)) {
            $this->type = $this->getStat()['mode'] & 0170000;
        }

        return $this->type;
    }


    /**
     * Returns true if this file is a Character device
     *
     * @return bool
     */
    public function isChr(): bool
    {
        if (!$this->type) {
            $this->getType();
        }

        return $this->type == 0020000; // S_IFCHR
    }


    /**
     * Returns true if this file is a block device
     *
     * @return bool
     */
    public function isBlk(): bool
    {
        if (!$this->type) {
            $this->getType();
        }

        return $this->type == 0060000; // S_IFBLK
    }


    /**
     * Returns true if this file is ???
     *
     * @return bool
     */
    public function isReg(): bool
    {
        if (!$this->type) {
            $this->getType();
        }

        return $this->type == 0100000; // S_IFREG
    }


    /**
     * Returns true if this file is a socket device
     *
     * @return bool
     */
    public function isSock(): bool
    {
        if (!$this->type) {
            $this->getType();
        }

        return $this->type == 0140000; // S_IFSOCK
    }


    /**
     * Creates a symlink $target that points to this file.
     *
     * @note Will return a NEW Path object (PhoPathInterface) for the specified target
     *
     * @param PhoPathInterface             $target
     * @param PhoPathInterface|string|bool $make_relative
     *
     * @return PhoPathInterface
     */
    public function symlinkTargetFromThis(PhoPathInterface $target, PhoPathInterface|string|bool $make_relative = true): PhoPathInterface
    {
        $target->getRestrictionsObject()->addRestrictions($this->_restrictions);

        // Calculate absolute or relative path
        if ($make_relative and $this->isAbsolute()) {
            // Convert this symlink in a relative link
            $calculated_target = $target->getRelativePathTo($this, $make_relative);

        } else {
            $calculated_target = $this;
        }

        // Check if target exists as a link
        if ($target->isLink()) {
            // The target itself exists and is a link.
            // Whether that link target exists or not does not matter here, just that its target matches our target
            if (Strings::ensureEndsNotWith($target->readLink(true)->getSource(), '/') === Strings::ensureEndsNotWith($this->getSource(), '/')) {
                // Symlink already exists and points to the same file. This is what we wanted to begin with, so all fine
                return $target;
            }

            throw new FileExistsException(tr('Cannot create symlink ":target" with link ":link", the file already exists and points to ":current" instead', [
                ':target'  => $target->getAbsolutePath(must_exist: false),
                ':link'    => Strings::ensureEndsNotWith($calculated_target->getSource(), '/'),
                ':current' => $target->readLink(true)->getAbsolutePath(must_exist: false),
            ]));
        }

        // The target exists NOT as a link, but perhaps it might exist as a normal file or directory?
        if ($target->exists()) {
            throw new FileExistsException(tr('Cannot create symlink ":target" with link ":link", the file already exists as a ":type"', [
                ':target' => $target->getSource(),
                ':link'   => Strings::ensureEndsNotWith($calculated_target->getSource(), '/'),
                ':type'   => $target->getTypeName(),
            ]));
        }

        // Ensure that we have restriction access and target parent directory exists
        $target->checkRestrictions(true);
        $target->getParentDirectoryObject()->ensure();

        // Symlink!
        try {
            symlink(Strings::ensureEndsNotWith($calculated_target->getSource(), '/'), Strings::ensureEndsNotWith($target->getSource(), '/'));

        } catch (PhpException $e) {
            // Crap, what happened?
            if ($e->messageMatches('symlink(): File exists')) {
                throw new FileExistsException(tr('Cannot symlink ":this" to target ":target" because ":e"', [
                    ':this'   => $this->source,
                    ':target' => $target->getSource(),
                    ':e'      => $e->getMessage(),
                ]));
            }

            // Something else happened.
            throw $e;
        }

        return static::new($target, $this->_restrictions);
    }


    /**
     * Returns true if the path for this Path object is absolute (and as such, starts with /)
     *
     * @return bool
     */
    public function isAbsolute(): bool
    {
        return str_starts_with($this->source, '/');
    }


    /**
     * Returns the relative path between the specified path and this object's path
     *
     * @param PhoPathInterface|string      $target
     * @param PhoPathInterface|string|bool $absolute_prefix
     *
     * @return PhoPathInterface
     */
    public function getRelativePathTo(PhoPathInterface|string $target, PhoPathInterface|string|bool|null $absolute_prefix = null): PhoPathInterface
    {
        $target      = static::new($target, $this->_restrictions);
        $target_path = Strings::ensureEndsNotWith($target->getAbsolutePath($absolute_prefix, false), '/');
        $source_path = Strings::ensureEndsNotWith($this->getAbsolutePath($absolute_prefix  , false), '/');
        $source_path = explode('/', $source_path);
        $target_path = explode('/', $target_path);
        $return      = [];

        // Compare each directory, as long as its matches the path is the same and we can drop it
        foreach ($source_path as $id => $section) {
            if (!array_key_exists($id, $target_path)) {
                // Target path has nothing more!
                $return[] = '..';
                break;
            }
            if ($section !== $target_path[$id]) {
                // From this part source and target start differing
                break;
            }

            unset($source_path[$id]);
            unset($target_path[$id]);
        }

        if (empty($source_path)) {
            if (empty($target_path)) {
                // The specified target is the same as this path
                return new PhoPath('.');
            }
        } else {
            array_pop($source_path);

            foreach ($source_path as $section) {
                $return[] = '..';
            }
        }

        foreach ($target_path as $section) {
            $return[] = $section;
        }

        return PhoPath::new(implode('/', $return), $target->getRestrictionsObject());
    }


    /**
     * Returns a normalized path that has all ./ and ../ resolved
     *
     * @param PhoPathInterface|string     $path
     * @param Stringable|string|bool|null $absolute_prefix
     * @param bool                        $must_exist
     *
     * @return ?string string The real directory extrapolated from the specified $directory, if exists. False if
     *                 whatever was specified does not exist.
     */
    protected static function normalizePath(PhoPathInterface|string $path, Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = false): ?string
    {
        $path = trim((string) $path);

        if (LocalCache::exists('path::normalizePath', $path)) {
            return LocalCache::getLastChecked();
        }

        if ($path[0] !== '/') {
            // Ensure the path is absolute
            $path = static::absolutePath($path, $absolute_prefix, $must_exist);
        }

        // Get the absolute path if requested (default yes, NULL will make an absolute path, only FALSE will skip that)
        // Then resolve all path parts that have ../ or ./
        // Reverse parts to first add to return before removing to avoid immediately passing through root with
        // paths like ../../../this/is/a/test
        // \ and / will both be single slashes
        $path   = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        $path   = Strings::replaceDouble($path, DIRECTORY_SEPARATOR, '/');
        $parts  = array_filter(explode(DIRECTORY_SEPARATOR, $path), 'strlen');
        $return = [];
        $root   = (str_starts_with($path, '/') ? '/' : '');
        $parts  = array_reverse($parts);
        $count  = count($parts);
        $skip   = 0;

        foreach ($parts as $part_id => $part) {
            if ($part === '.') {
                continue;
            }

            if ($part === '..') {
                if (($skip + $part_id + 1) < $count) {
                    // Skip this entry and the next one
                    $skip++;
                    continue;
                } else {
                    if (!$return) {
                        // There are no more parts to remove either from return or parts, so we passed beyond root
                        throw new OutOfBoundsException(tr('Cannot normalize path ":path", it passes beyond the root directory', [
                            ':path' => $path,
                        ]));
                    }

                    array_pop($return);
                }
            } else {
                if ($skip) {
                    // Skip this entry
                    $skip--;
                    continue;
                }

                $return[] = $part;
            }
        }

        $return = array_reverse($return);
        $return = implode(DIRECTORY_SEPARATOR, $return);

        if (!$return) {
            // There is no path, this must be the root directory
            return '/';
        }

        // Put all the processed path parts back together again, normalized never ends with a / though!
        return LocalCache::set(Strings::ensureEndsNotWith($root . $return, '/'), 'path::normalizePath', $path);
    }


    /**
     * Returns the path that this link points to
     *
     * @param PhoPathInterface|string|bool $absolute_prefix
     *
     * @return PhoPathInterface
     */
    public function readLink(PhoPathInterface|string|bool $absolute_prefix = false): PhoPathInterface
    {
        if (!$this->isLink()) {
            throw new FilesystemException(tr('Cannot readlink path ":path", it is not a symlink', [
                ':path' => $this->source,
            ]));
        }

        $path = readlink(Strings::ensureEndsNotWith($this->source, '/'));

        if ($absolute_prefix and !str_starts_with($path, '/')) {
            // Links are relative, make them absolute
            if (is_bool($absolute_prefix)) {
                $absolute_prefix = dirname($this->getSource()) . '/';
            }

            $path = Strings::slash($absolute_prefix) . $path;
        }

        // Return (possibly) relative links
        if (is_dir($path)) {
            return new PhoDirectory($path, $this->_restrictions);
        }

        if (file_exists($path)) {
            return new PhoFile($path, $this->_restrictions);
        }

        return new static($path, $this->_restrictions);
    }


    /**
     * Returns the name of the file type
     *
     * @return string
     */
    public function getTypeName(): string
    {
        if (is_link($this->source)) {
            return 'symlink';
        }

        if (is_dir($this->source)) {
            return 'directory';
        }

        $this->getType();

        if ($this->type == 0x0010000) {
            return 'fifo device';
        }

        if ($this->type == 0x0020000) {
            return 'character device';
        }

        if ($this->type == 0x0060000) {
            return 'block device';
        }

        if ($this->type == 0x0008000) {
            return 'regular file';
        }

        if ($this->type == 0x0140000) {
            return 'socket file';
        }

        return 'unknown';
    }


    /**
     * Returns a PhoDirectory object from this PhoPath object
     *
     * If the current path is a directory, the PhoDirectory object will have the same path
     *
     * If the current path is not a directory, the parent directory object will be returned instead
     *
     * @param bool $allow_parent If true, and the path is not a directory, the parent directory will be returned instead
     * @return PhoDirectoryInterface
     */
    public function getDirectoryObject(bool $allow_parent = true): PhoDirectoryInterface
    {
        if ($this->isDirectory()) {
            return PhoDirectory::new($this);
        }

        if ($allow_parent) {
            return $this->getParentDirectoryObject();
        }

        throw new NotADirectoryException(ts('Cannot get a directory for the path ":path", it is not a directory and the parent is not allowed to be returned', [
            ':path' => $this->source,
        ]));
    }


    /**
     * Returns the parent directory for this file
     *
     * @param PhoRestrictionsInterface|null $restrictions
     *
     * @return PhoDirectoryInterface
     */
    public function getParentDirectoryObject(?PhoRestrictionsInterface $restrictions = null): PhoDirectoryInterface
    {
        return PhoDirectory::new(dirname($this->source), $restrictions ?? $this->_restrictions?->getParent());
    }


    /**
     * Returns how the file was opened, NULL if the file is not open
     *
     * @return EnumFileOpenMode|null
     */
    public function getOpenMode(): ?EnumFileOpenMode
    {
        return $this->open_mode;
    }


    /**
     * Returns the current position of the file read/write pointer
     *
     * @return int
     * @throws FileNotOpenException|FileActionFailedException
     */
    public function tell(): int
    {
        $this->checkOpen('tell');

        $result = ftell($this->stream);

        if ($result === false) {
            // ftell() failed
            throw new FileActionFailedException(tr('Failed to tell file pointer for file ":file"', [
                ':file' => $this->source,
            ]));
        }

        return $result;
    }


    /**
     * Throws an exception if the file is not open
     *
     * @param string                $method
     * @param EnumFileOpenMode|null $mode
     *
     * @return static
     */
    protected function checkOpen(string $method, ?EnumFileOpenMode $mode = null): static
    {
        if (!$this->isOpen()) {
            throw new FileOpenException(tr('Cannot execute method ":method()" on file ":file", it is closed', [
                ':file'   => $this->source,
                ':method' => $method,
            ]));
        }

        if ($mode) {
            return $this->checkWriteMode($this->open_mode);
        }

        return $this;
    }


    /**
     * Returns true if the file is opened
     *
     * @return bool
     */
    public function isOpen(): bool
    {
        return $this->stream !== null;
    }


//    /**
//     * Will create a hard link to the specified target
//     *
//     * @note The target may NOT cross filesystem boundaries (that is, source is on one filesystem, target on another).
//     *       If this is required, use PhoFile::symlink() instead. This is not a limitation of Phoundation, but of
//     *       filesystems in general. See
//     * @param string $target
//     * @return static
//     */
//    public function link(string $target): static
//    {
//        link($this->file, $target);
//        return $this;
//    }


    /**
     * Ensure that the specified mode allows writing
     *
     * @param EnumFileOpenMode $mode
     *
     * @return static
     */
    protected function checkWriteMode(EnumFileOpenMode $mode): static
    {
        if ($mode == EnumFileOpenMode::readOnly) {
            throw new ReadOnlyModeException(tr('Cannot write to file ":file", the file is opened in readonly mode', [
                ':file' => $this->source,
            ]));
        }

        return $this;
    }


    /**
     * Rewinds the position of the file pointer
     *
     * @return static
     * @throws FileNotOpenException|FileActionFailedException
     */
    public function rewind(): static
    {
        $this->checkOpen('rewind');

        $result = rewind($this->stream);

        if ($result === false) {
            // rewind() failed
            throw new FileActionFailedException(tr('Failed to rewind file ":file"', [
                ':file' => $this->source,
            ]));
        }

        return $this;
    }


    /**
     * Reads and returns the next text line in this file
     *
     * @param int|null $buffer
     *
     * @return string|false
     */
    public function readLine(?int $buffer = null): string|false
    {
        $this->checkOpen('readLine');

        if (!$buffer) {
            $buffer = $this->getBufferSize();
        }

        $data = fgets($this->stream, $buffer);

        if ($data === false) {
            return $this->processReadFailure('line', false);
        }

        return $data;
    }


    /**
     * Determines what exception to throw for a read failure
     *
     * @param string                  $type
     * @param array|string|false|null $data
     * @param bool                    $test_feof If false will skip FEOF test
     *
     * @return array|string|false|null
     */
    protected function processReadFailure(string $type, array|string|false|null $data, bool $test_feof = true): array|string|false|null
    {
        // FEOF errors are only checked if we did not try to read full file contents
        if ($test_feof and $this->isEof()) {
            return $data;
        }

        throw new FileReadException(tr('Cannot read ":type" from file ":file", the file pointer is at the end of the file', [
            ':type' => $type,
            ':file' => $this->source,
        ]));
    }


    /**
     * Returns true if the file pointer is at EOF
     *
     * @return bool
     */
    public function isEof(): bool
    {
        $this->checkOpen('getEof');

        return feof($this->stream);
    }


    /**
     * Reads line from file pointer and parse for CSV fields
     *
     * @param int|null $max_length
     * @param string   $separator
     * @param string   $enclosure
     * @param string   $escape
     *
     * @return array|false
     */
    public function readCsv(?int $max_length = null, string $separator = ",", string $enclosure = "\"", string $escape = "\\"): array|false
    {
        $this->checkOpen('readCsv');

        $data = fgetcsv($this->stream, $max_length, $separator, $enclosure, $escape);

        if ($data === false) {
            return $this->processReadFailure('CSV', false);
        }

        return $data;
    }


    /**
     * Reads and returns a single character from the current file pointer
     *
     * @return string|false
     */
    public function readCharacter(): string|false
    {
        $this->checkOpen('readCharacter');

        $data = fgetc($this->stream);

        if ($data === false) {
            return $this->processReadFailure('character', false);
        }

        return $data;
    }


    /**
     * Reads and returns the specified number of bytes at the specified location from this CLOSED file
     *
     * @note Will throw an exception if the file is already open
     *
     * @param int $length
     * @param int $start
     *
     * @return string|false
     */
    public function readBytes(int $length, int $start = 0): string|false
    {
        $data = $this->checkRestrictions(false)
                     ->checkClosed('readBytes')
                     ->mountIfNeeded()
                     ->open(EnumFileOpenMode::readOnly)
                     ->read($start + $length);

        if ($data === false) {
            return $this->processReadFailure('character', false);
        }

        $data = substr($data, $start);
        $this->close();

        return $data;
    }


    /**
     * Reads and returns the specified number of bytes from the current pointer location
     *
     * @param int|null $buffer
     * @param int|null $seek
     *
     * @return string|false
     */
    public function read(?int $buffer = null, ?int $seek = null): string|false
    {
        $this->checkOpen('read');

        if ($seek) {
            $this->seek($seek);
        }

        $buffer = $this->getBufferSize($buffer);
        $data   = fread($this->stream, $buffer);

        if ($data === false) {
            return $this->processReadFailure('data', false);
        }

        return $data;
    }


    /**
     * Sets the internal file pointer to the specified offset
     *
     * @param int $offset
     * @param int $whence
     *
     * @return static
     * @throws FileNotOpenException|FileActionFailedException
     */
    public function seek(int $offset, int $whence = SEEK_SET): static
    {
        $this->checkOpen('seek');

        $result = fseek($this->stream, $offset, $whence);

        if ($result) {
            // The file seek failed
            if (empty(stream_get_meta_data($this->stream)['seekable'])) {
                // File mode is not seekable
                throw new FileActionFailedException(tr('Failed to seek in file ":file" because file mode ":mode" does not allow seek', [
                    ':mode' => $this->open_mode->value,
                    ':file' => $this->source,
                ]));
            }

            // No idea why
            throw new FileActionFailedException(tr('Failed to seek in file ":file"', [
                ':file' => $this->source,
            ]));
        }

        return $this;
    }


    /**
     * This is an fopen() wrapper with some built-in error handling
     *
     * @param EnumFileOpenMode $mode
     * @param resource         $context
     *
     * @return static
     */
    public function open(EnumFileOpenMode $mode, $context = null): static
    {
        // Check filesystem restrictions and open the file
        $this->checkRestrictions(($mode !== EnumFileOpenMode::readOnly))
             ->checkClosed('open')
             ->mountIfNeeded();

//        if (Core::isState('script')) {
//            Log::notice(ts('Opening file ":file" with mode ":mode"', [
//                ':file' => $this->getRootname(),
//                ':mode' => $mode->value,
//            ]), 2);
//        }

        try {
            $stream = fopen($this->source, $mode->value, false, $context);

        } catch (Throwable $e) {
            // Failed to open the target file
            $this->checkReadable('target', $e);
        }

        if ($stream) {
            // All okay!
            $this->stream    = $stream;
            $this->open_mode = $mode;

            return $this;
        }

        // The file could not be opened. Check if the file is accessible.
        switch ($mode) {
            case EnumFileOpenMode::readOnly:
                $this->checkReadable();
                break;

            default:
                $this->checkWritable();
                break;
        }

        throw new FilesystemException(tr('Failed to open file ":file"', [':file' => $this->source]));
    }


    /**
     * Throws an exception if the file is not closed
     *
     * @param string $method
     *
     * @return static
     * @throws FileOpenException
     */
    protected function checkClosed(string $method): static
    {
        if ($this->isOpen()) {
            throw new FileOpenException(tr('Cannot execute method ":method()" on file ":file", it is already open', [
                ':file'   => $this->source,
                ':method' => $method,
            ]));
        }

        return $this;
    }


    /**
     * Check if the object file exists and is writable. If not both, an exception will be thrown
     *
     * On various occasions, this method could be used AFTER a file read action failed and is used to explain WHY the
     * read action failed. Because of this, the method optionally accepts $previous_e which would be the exception that
     * is the reason for this check in the first place. If specified, and the method cannot file reasons why the file
     * would not be readable (ie, the file exists, and can be read accessed), it will throw an exception with the
     * previous exception attached to it
     *
     * @param string|null    $type       This is the label that will be added in the exception indicating what type of
     *                                   file it is
     * @param Throwable|null $previous_e If the file is okay, but this exception was specified, this exception will be
     *                                   thrown
     *
     * @return static
     */
    public function checkWritable(?string $type = null, ?Throwable $previous_e = null): static
    {
        // Check filesystem restrictions
        $this->checkRestrictions(true);

        if (!$this->exists()) {
            if (!file_exists(dirname($this->source))) {
                // The file does not exist and neither does its parent directory
                throw new FileNotExistException(tr('The ":type" type file ":file" cannot be written because it does not exist and neither does the parent directory ":directory"', [
                    ':type'      => $type ?: ts('unknown'),
                    ':file'      => $this->source,
                    ':directory' => dirname($this->source),
                ]), $previous_e);
            }

            // File does not exist, check if the parent directory is writable so that the file can be created
            PhoDirectory::new(dirname($this->source), $this->_restrictions)->checkWritable($type, $previous_e);

        } elseif (!is_writable($this->source)) {
            throw new FileNotWritableException(tr('The ":type" type file ":file" cannot be written', [
                ':type' => $type ?: ts('unknown'),
                ':file' => $this->source,
            ]), $previous_e);
        }

        return $this;
    }


    /**
     * Checks if the specified file exists
     *
     * @param bool $auto_mount
     *
     * @return static
     */
    protected function mountIfNeeded(bool $auto_mount = true): static
    {
        $exists = file_exists($this->source);
        if (!$exists and $auto_mount) {
            // Oh noes! This path does not exist! Maybe a path  is not mounted?
            $this->attemptAutoMount();
        }

        return $this;
    }


    /**
     * Closes this file
     *
     * @param bool $force
     *
     * @return static
     */
    public function close(bool $force = false): static
    {
        if (!$this->stream) {
            if ($force) {
                throw new FileNotOpenException(tr('The file ":file" cannot be closed, it is not open', [
                    ':file' => $this->source,
                ]));
            }
        }

        Log::action(ts('Closing file ":file"', [
            ':file' => $this->getRootname(),
        ]), 2);

        fclose($this->stream);

        $this->stream    = null;
        $this->open_mode = null;

        return $this;
    }


    /**
     * Write the specified data to this
     *
     * @param bool          $use_include_path
     * @param resource|null $context
     * @param int           $offset
     * @param int|null      $length
     *
     * @return static
     */
    public function getContentsAsString(bool $use_include_path = false, $context = null, int $offset = 0, ?int $length = null): string
    {
        // Make sure the file path exists. NOTE: FsRestrictions MUST be at least 2 levels above to be able to generate the
        // PARENT directory IN the PARENT directory OF the PARENT!
        $this->checkRestrictions(false)
             ->checkClosed('getContents')
             ->mountIfNeeded();

        try {
            $data = file_get_contents($this->source, $use_include_path, $context, $offset, $length);

        } catch (PhpException $e) {
            $this->checkReadable('', new FilesystemException(tr('Failed to get contents of file ":file" as string', [
                ':file' => $this->source,
            ]), previous: $e));
        }

        if ($data === false) {
            return $this->processReadFailure('contents', '', false);
        }

        return $data;
    }


    /**
     * Returns the contents of this file as an Iterator object
     *
     * @param int $flags
     * @param     $context
     *
     * @return IteratorInterface
     */
    public function getContentsAsIterator(int $flags = FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES, $context = null): IteratorInterface
    {
        return Iterator::new($this->getContentsAsArray($flags, $context));
    }


    /**
     * Returns the contents of this file as an array
     *
     * @param int $flags
     * @param     $context
     *
     * @return array
     */
    public function getContentsAsArray(int $flags = FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES, $context = null): array
    {
        // Make sure the file path exists. NOTE: FsRestrictions MUST be at least 2 levels above to be able to generate the
        // PARENT directory IN the PARENT directory OF the PARENT!
        $this->checkRestrictions(false)
             ->checkClosed('getContents')
             ->mountIfNeeded();

        try {
            $data = file($this->source, $flags, $context);
        } catch (PhpException $e) {
            $this->checkReadable('', new FilesystemException(tr('Failed to get contents of file ":file" as array', [
                ':file' => $this->source,
            ]), previous: $e));
        }

        if ($data === false) {
            return $this->processReadFailure('contents', [], false);
        }

        return $data;
    }


    /**
     * Wrapper for PhoPathCore::setContents()
     *
     * @param string $data
     * @param int    $flags
     * @param null   $context
     *
     * @return static
     */
    public function putContents(string $data, int $flags = 0, $context = null): static
    {
        return $this->setContents($data, $flags, $context);
    }


    /**
     * Write the specified data to this file
     *
     * @param string $data
     * @param int    $flags
     * @param null   $context
     *
     * @return static
     */
    public function setContents(string $data, int $flags = 0, $context = null): static
    {
        Log::notice(ts('Putting ":count" bytes to file ":file"', [
            ':file'  => $this->getRootname(),
            ':count' => strlen($data)
        ]), 2);

        // Make sure the file path exists. NOTE: FsRestrictions MUST be at least 2 levels above to be able to generate the
        // PARENT directory IN the PARENT directory OF the PARENT!
        $this->checkRestrictions(true)
             ->checkClosed('putContents')
             ->mountIfNeeded();

        PhoDirectory::new(dirname($this->source), $this->_restrictions->getParent()->getParent())->ensure();

        file_put_contents($this->source, $data, $flags, $context);

        return $this;
    }


    /**
     * Append specified data string to the end of the object file
     *
     * @param string   $data
     * @param int|null $length
     *
     * @return static
     */
    public function appendData(string $data, ?int $length = null): static
    {
        Log::notice(ts('Appending ":count" bytes to file ":file"', [
            ':file'  => $this->getRootname(),
            ':count' => strlen($data)
        ]), 2);

        if ($this->isOpen()) {
            return $this->write($data, $length);
        }

        return $this->open(EnumFileOpenMode::writeOnlyAppend)
                    ->write($data)
                    ->close();
    }


    /**
     * Create the specified file
     *
     * @param bool $force
     *
     * @return static
     */
    public function create(bool $force = false): static
    {
        if ($this->exists()) {
            if (!$force) {
                throw new FileExistsException(tr('Cannot create file ":file", it already exists', [
                    ':file' => $this->source,
                ]));
            }
        }

        if ($this->isOpen()) {
            // Yeah, so it exists anyway because we have it open. Perhaps the file was removed while open, so the inode
            // is still there?
            if (!$force) {
                throw new FileExistsException(tr('Cannot create file ":file", it does not exist, but is open. Perhaps the file was deleted but the open inode is still there?', [
                    ':file' => $this->source,
                ]));
            }

            $this->close();
        }

        return $this->touch();
    }


    /**
     * Sets access and modification time of file
     *
     * @return static
     */
    public function touch(): static
    {
        if ($this->exists()) {
            // Just touch it, I dare you.
            touch($this->source);

        } elseif ($this instanceof PhoDirectoryInterface) {
            // If this is supposed to be a directory, create it
            return $this->ensure();

        } else {
            // Create it by touching it. Or something like that
            touch($this->source);
        }

        return $this;
    }


    /**
     * Concatenates a list of files to a target file
     *
     * @param string|array $sources The source files
     *
     * @return static
     */
    public function appendFiles(string|array $sources): static
    {
        // Check filesystem restrictions
        $this->checkRestrictions(true)
             ->checkClosed('appendFiles')
             ->mountIfNeeded();

        // Ensure the target path exists
        PhoDirectory::new(dirname($this->source), $this->_restrictions)->ensure();

        // Open target file
        $this->open(EnumFileOpenMode::writeOnlyAppend);

        // Open each source file
        foreach (Arrays::force($sources, null) as $source) {
            try {
                $source = PhoFile::new($source, $this->_restrictions)->open(EnumFileOpenMode::readOnly);

                while (!$source->isEof()) {
                    $this->write($source->read(1048576));
                }

                $source->close();
            } catch (Throwable $e) {
                // Failed to open one of the sources, get rid of the partial target file
                $this->close()->delete();
                $source->checkReadable('source', $e);
            }
        }

        return $this;
    }


    /**
     * Synchronizes changes to the file (including meta-data)
     *
     * @return static
     */
    public function sync(): static
    {
        $this->checkOpen('sync', EnumFileOpenMode::readWrite);

        if (!fsync($this->stream)) {
            throw new FileSyncException(tr('Failed to sync file ":file"', [
                ':file' => $this->source,
            ]));
        }

        return $this;
    }


    /**
     * Synchronizes data (but not meta-data) to the file
     *
     * @return static
     */
    public function syncData(): static
    {
        $this->checkOpen('syncData');

        if (!fdatasync($this->stream, EnumFileOpenMode::readWrite)) {
            throw new FileSyncException(tr('Failed to data sync file ":file"', [
                ':file' => $this->source,
            ]));
        }

        return $this;
    }


    /**
     * Will overwrite the file with random data before deleting it
     *
     * @param int  $passes
     * @param bool $randomized
     * @param int  $block_size
     *
     * @return static
     */
    public function shred(int $passes = 3, bool $randomized = false, int $block_size = 4096): static
    {
        return $this->doInitialize('random', $block_size, $randomized, true, $passes);
    }


    /**
     * Fills this file, first to last byte, with the specified type of data
     *
     * Current supported types of data are: zero, random
     *
     * @param string $type
     * @param int    $block_size
     * @param bool   $randomized
     *
     * @return static
     */
    public function initialize(string $type, int $block_size = 4096, bool $randomized = false): static
    {
        return $this->doInitialize($type, $block_size, $randomized, true);
    }


    /**
     * Fills this file, first to last byte, with the specified type of data
     *
     * Current supported types of data are: zero, random
     *
     * @param string $type
     * @param int    $block_size
     * @param bool   $randomized
     *
     * @return static
     */
    protected function doInitialize(string $type, int $block_size, bool $randomized, bool $delete, int $passes = 1): static
    {
        if (($passes < 1) or ($passes > 20)) {
            throw new OutOfBoundsException(tr('Invalid number of passes ":passes" specified, must be between 1 and 20', [
                ':passes' => $passes,
            ]));
        }

        if ($this instanceof PhoDirectoryInterface) {
            // Recurse into sub directories, initialize all files
            throw new UnderConstructionException();
        }

        // Calculate the number of blocks depending on file size and block size, and get a block range array
        $size   = $this->getSize();
        $count  = (int) floor($size / $block_size);
        $blocks = Arrays::range(0, $count - 1, $block_size); // -1 for 0 start
        $rest   = $size - ($count * $block_size);

        if ($rest) {
            $blocks[] = $rest; // One extra block containing rest 0 - block_size bytes
        }

        // Open and delete, so that the inode will be gone, but the file blocks will not be released just yet
        $this->open(EnumFileOpenMode::writeOnly);

        if ($delete) {
            // Delete the file right after opening, removing the inode already while we shred its contents.
            $this->delete();
        }

        Log::action(ts('Initializing file ":file" with ":type" data', [
            ':file' => $this->source,
            ':type' => $type,
        ]), 4);

        // Always start with overwriting the first block of the file
        $this->seek(0)->write($this->getInitBlock($type, $block_size));
        unset($blocks[0]);

        for ($block = 0; $block < $count; $block++) {
            if ($randomized) {
                $location = array_rand($blocks);

            } else {
                $location = array_key_first($blocks);
            }

            // Write the block
            $this->seek($location * $block_size)
                 ->write($this->getInitBlock($type, $blocks[$location]));

            // Remove this block from the list, continue writing
            unset($blocks[$location]);
        }

        $this->close();
        return $this;
    }


    /**
     * Returns the size in bytes of this file or directory
     *
     * @param bool $recursive
     *
     * @return int
     */
    public function getSize(bool $recursive = true): int
    {
        if ($this->isDirectory()) {
            // Return the size of this entire directory
            return PhoDirectory::new($this)->getSize($recursive);
        }

        // Return the size of a single file
        return filesize($this->source);
    }


    /**
     * Returns the device path of the filesystem where this file is stored
     *
     * @return string
     */
    public function getMountDevice(): string
    {
        $this->checkExists();
        $mounts = PhoMounts::listMountTargets();

        foreach ($mounts as $path => $mount) {
            if (str_starts_with($this->source, $path)) {
                return $mount['source'];
            }
        }

        throw new MountLocationNotFoundException(tr('Failed to find a mount location for the path ":path"', [
            ':path' => $this->source,
        ]));
    }


    /**
     * Checks if the specified file exists, throws exception if it does not
     *
     * @param bool $force
     * @param bool $check_dead_symlink
     * @param bool $auto_mount
     *
     * @return static
     */
    public function checkExists(bool $force = false, bool $check_dead_symlink = false, bool $auto_mount = true): static
    {
        if (!$this->exists($check_dead_symlink, $auto_mount)) {
            if (!$force) {
                throw new FileNotExistException(tr('Specified file ":file" does not exist', [
                    ':file' => $this->source,
                ]));
            }

            // Force the file to exist
            $this->getParentDirectoryObject()->ensure();
            $this->touch();
        }

        return $this;
    }


    /**
     * Returns a find object that will search for files in the specified path and upon execution returns a files-object
     * that can execute callbacks on said files
     *
     * @return FindInterface
     */
    public function find(): FindInterface
    {
        return Find::new($this->source);
    }


    /**
     * Replaces the current path by moving it out of the way and moving the target in its place, then deleting the
     * original
     *
     * @param PhoPathInterface|string $_target
     *
     * @return PhoPathInterface
     */
    public function replaceWithPath(PhoPathInterface|string $_target): PhoPathInterface
    {
        if (!$_target->exists()) {
            throw new FileNotExistException(ts('Cannot replace path ":source" with target ":target", the target does not exist', [
                ':source' => $this->source,
                ':target' => $_target,
            ]));
        }

        $_target = PhoPath::new($_target);

        if ($this->exists()) {
            // Move the old out of the way, push the new in, delete the current
            $new = clone $this;
            $this->rename(PhoDirectory::newTemporary());
            $_target->rename($new);
            $this->delete(use_run_file: false);

        } else {
            // The source does not exist, so we do not have to move anything out of place or delete afterward
            $this->getParentDirectoryObject()->ensure();
            $_target->rename($this);
        }

        return $_target;
    }


    /**
     * Renames a file or directory
     *
     * @param Stringable|string $to_filename
     * @param null              $context
     *
     * @return static
     */
    public function rename(Stringable|string $to_filename, $context = null): static
    {
        $to = (string) $to_filename;

        if ($to === $this->source) {
            throw new FilesystemException(tr('Cannot rename filename ":file" to the same filename', [
                ':file' => $this->source,
            ]));
        }

        $result = rename($this->source, $to, $context);

        if (!$result) {
            throw new FileRenameException(tr('Failed to rename file or directory ":file" to ":to"', [
                ':file' => $this->source,
                ':to'   => $to,
            ]));
        }

        $this->source = $to;

        if ($to_filename instanceof PhoPathInterface) {
            $this->setRestrictionsObject($to_filename->getRestrictionsObject());
        }

        return $this;
    }


    /**
     * Ensures that this path is a symlink
     *
     * @param Stringable|string $target
     *
     * @return static
     */
    public function checkSymlink(Stringable|string $target): static
    {
        if (!$this->isLink()) {
            throw new FileNotSymlinkException(tr('The path ":path" must be a symlink but instead is a ":type" file', [
                ':path' => $this->source,
                ':type' => $this->getTypeName(),
            ]));
        }

        if ($this->getLinkTarget() != $target) {
            throw new FileNotSymlinkException(tr('The path ":path" must be symlinked to ":target" but is symlinked to ":instead" instead', [
                ':path'    => $this->source,
                ':target'  => $target,
                ':instead' => $this->getLinkTarget(),
            ]));
        }

        return $this;
    }


    /**
     * Wrapper for Path::readlink()
     *
     * @param PhoPathInterface|string|bool $absolute
     *
     * @return PhoPathInterface
     */
    public function getLinkTarget(PhoPathInterface|string|bool $absolute = false): PhoPathInterface
    {
        return $this->readLink($absolute);
    }


    /**
     * Returns a PhoPathInterface object with the specified path prepended to this path
     *
     * @param PhoPathInterface|string     $path
     * @param Stringable|string|bool|null $absolute_prefix
     *
     * @return PhoFileInterface
     */
    public function prependPath(PhoPathInterface|string $path, Stringable|string|bool|null $absolute_prefix = false): PhoPathInterface
    {
        $path = Strings::ensureEndsWith((string) $path, '/') . $this->getSource();

        return PhoPath::new($path, $this->_restrictions, $absolute_prefix);
    }


    /**
     * Copies all directories as directories and all files as symlinks in the tree starting at this objects path to the
     * specified target,
     *
     * Directories will remain directories, all files will be symlinks
     *
     * @param PhoPathInterface|string       $target
     * @param PhoPathInterface|string|null  $alternate_path
     * @param PhoRestrictionsInterface|null $restrictions
     * @param bool                          $rename
     *
     * @return static
     */
    public function symlinkTreeToTarget(PhoPathInterface|string $target, PhoPathInterface|string|null $alternate_path = null, ?PhoRestrictionsInterface $restrictions = null, bool $rename = false): PhoPathInterface
    {
        // Ensure target is a Path object with restrictions
        $target = PhoPath::new($target, $restrictions ?? $this->_restrictions);

        if (empty($alternate_path)) {
            // We will create the symlinks in the same directory as where we are linking from. Use "target" object
            $alternate_path = clone $target;

        } else {
            // We will create the symlink in a different directory than where we are linking from. Ensure "alternate_path"
            // is a Path object
            $alternate_path = PhoPath::new($alternate_path, $target->_restrictions);
        }

        if ($this->isDirectory()) {
            // Source is a directory, target must be a directory too, process all files in this directory
            $dir_target         = PhoDirectory::new($target);
            $dir_alternate_path = PhoDirectory::new($alternate_path)->ensure();

            // Go over each file in this directory.
            // If the file is a directory then create it in the target, if it is a normal file, then create a symlink
            foreach ($this->getFilesObject() as $path) {
                // Get the section that we'll be working with
                $section = Strings::ensureBeginsNotWith(Strings::from($path->getSource(), $this->source), '/');

                if ($path->isDirectory()) {
                    // Recurse
                    $path->symlinkTreeToTarget($dir_target->addDirectory($section), $dir_alternate_path->addDirectory($section), rename: $rename);

                } else {
                    $number = null;

                    while (true) {
                        try {
                            // Create symlink for only this file
                            $link = $dir_target->addPath($section)->getRelativePathTo($path);
                            $dir_alternate_path->addPath($section . $number)->symlinkThisToTarget($link);
                            break;

                        } catch (FileExistsException $e) {
                            if (!$rename) {
                                throw $e;
                            }

                            if (!$dir_alternate_path->addPath($section . $number)->isLink()) {
                                // Only retry if the existing target is a symlink too. If the existing target is a
                                // normal file, then assume that this normal file was there to replace this link
                                break;
                            }

                            // The target already exists, rename and retry!
                            $number++;
                        }
                    }
                }
            }

            return $alternate_path;
        }

        // Source is a file, create symlink for only this file
        $link = $target->getRelativePathTo($this);

        return $alternate_path->symlinkThisToTarget($link);
    }


    /**
     * Returns a PhoFilesInterface object that will contain all the files under this current path
     *
     * @param bool $reload
     *
     * @return PhoFilesInterface
     */
    public function getFilesObject(bool $reload = false): PhoFilesInterface
    {
        if (empty($this->files) or $reload) {
            $this->checkReadable('directory');

            if ($this->isDirectory()) {
                // Load all files in this directory
                $this->files = PhoFiles::new(new PhoDirectory($this), scandir($this->source), $this->_restrictions);

            } else {
                // This is a file, so there are no files beyond THIS file.
                $this->files = PhoFiles::new($this->getParentDirectoryObject(), [$this->source], $this->_restrictions);
            }
        }

        return $this->files;
    }


    /**
     * Makes this path a symlink that points to the specified target.
     *
     * @note Will return a NEW Path object (PhoFile or PhoDirectory, basically) for the specified target
     *
     * @param PhoPathInterface|string      $target
     * @param PhoPathInterface|string|bool $make_relative
     *
     * @return PhoPathInterface
     */
    public function symlinkThisToTarget(PhoPathInterface|string $target, PhoPathInterface|string|bool $make_relative = true): PhoPathInterface
    {
        $target = new PhoPath($target, $this->_restrictions);

        // Calculate absolute or relative path
        if ($make_relative and $target->isAbsolute()) {
            // Convert this symlink in a relative link
            $calculated_target = $this->getRelativePathTo($target, $make_relative);
        } else {
            $calculated_target = $target;
        }

        // Check if target exists as a link
        if ($this->isLink()) {
            // The target itself exists and is a link. Whether that link target exists or not does not matter here, just
            // that its target matches our target
            if (Strings::ensureEndsNotWith($this->readLink(true)->getSource(), '/') === Strings::ensureEndsNotWith($target->getSource(), '/')) {
                // Symlink already exists and points to the same file. This is what we wanted to begin with, so all fine
                return $target;
            }

            throw new FileExistsException(tr('Cannot create symlink ":target" with link ":link", the file already exists and points to ":current" instead', [
                ':target'  => $this->getAbsolutePath(must_exist: false),
                ':link'    => $calculated_target->getSource(),
                ':current' => $this->readLink(true)->getAbsolutePath(must_exist: false),
            ]));
        }

        // The target exists NOT as a link, but perhaps it might exist as a normal file or directory?
        if ($this->exists()) {
            throw new FileExistsException(tr('Cannot create symlink ":source" that points to ":target", the file already exists as a ":type"', [
                ':target' => $calculated_target->getSource(),
                ':source' => $this->getAbsolutePath(must_exist: false),
                ':type'   => $this->getTypeName(),
            ]));
        }

        // Ensure that we have restriction access and target parent directory exists
        $this->checkRestrictions(true);
        $this->getParentDirectoryObject()->ensure();

        // Symlink!
        try {
            symlink(Strings::ensureEndsNotWith($calculated_target->getSource(), '/'), $this->getSource());

        } catch (PhpException $e) {
            // Crap, what happened?
            if ($e->messageMatches('symlink(): File exists')) {
                throw new FileExistsException(tr('Cannot symlink ":this" to target ":target" because ":e"', [
                    ':this'   => $this->getSource(),
                    ':target' => $target->getSource(),
                    ':e'      => $e->getMessage(),
                ]));
            }

            // Something else happened.
            throw $e;
        }

        return $target;
    }


    /**
     * Will scan this path for symlinks and delete all of them one by one
     *
     * @param bool $clean
     *
     * @return static
     */
    public function clearTreeSymlinks(bool $clean = false): static
    {
        if ($this->exists()) {
            // Delete all symlinks
            Find::new()
                ->setPathObject($this)
                ->setType('l')
                ->setDelete(true)
                ->executeNoReturn();

            // Delete all empty directories
            Find::new()
                ->setPathObject($this)
                ->setType('d')
                ->setEmpty(true)
                ->setDelete(true)
                ->executeNoReturn();
        }

        return $this;
    }


    /**
     * Write the specified data to this file with the requested file mode
     *
     * @param string           $data
     * @param EnumFileOpenMode $write_mode
     *
     * @return static
     */
    protected function save(string $data, EnumFileOpenMode $write_mode = EnumFileOpenMode::writeOnly): static
    {
        $this->checkRestrictions(true);

        // Make sure the file path exists. NOTE: FsRestrictions MUST be at least 2 levels above to be able to generate the
        // PARENT directory IN the PARENT directory OF the PARENT!
        PhoDirectory::new(dirname($this->source), $this->_restrictions->getParent()->getParent())->ensure();

        return $this->open($write_mode)
                    ->write($data)
                    ->close();
    }


    /**
     * Binary-safe write the specified data to this file
     *
     * @param string   $data
     * @param int|null $length
     *
     * @return static
     */
    public function write(string $data, ?int $length = null): static
    {
        $this->checkOpen('write', EnumFileOpenMode::readWrite);

        fwrite($this->stream, $data, $length);

        return $this;
    }


    /**
     * Checks if the current path obeys the requirements
     *
     * @return void
     */
    protected function checkRequirements(): void
    {
        if (empty($this->requirements)) {
            $this->requirements = Requirements::new()->load();
        }

        $this->requirements->check($this->source);
    }


    /**
     * Returns the filesystem for the current path
     *
     * @return PhoFilesystemInterface
     */
    public function getFilesystemObject(): PhoFilesystemInterface
    {
        try {
            $results = Df::new($this->isDirectory() ? new PhoDirectory($this) : $this->getParentDirectoryObject())
                         ->executeNoReturn()
                         ->getResults();

        } catch (ProcessFailedException $e) {
            $this->checkReadable('block-file', $e);
            throw $e;
        }

        $filesystem = null;

        foreach ($results as $result) {
            if (str_starts_with($this->source, $result['mountedon'])) {
                if ($filesystem) {
                    if (strlen($filesystem['mountedon']) > strlen($result['mountedon'])) {
                        continue;
                    }
                }

                $filesystem = $result;
            }
        }

        return new PhoFilesystem($filesystem['filesystem'], $this->_restrictions);
    }


    /**
     * Enables file access
     *
     * @return void
     */
    public static function enable(): void
    {
        static::$read_enabled  = true;
        static::$write_enabled = true;
    }


    /**
     * Disables file access
     *
     * @return void
     */
    public static function disable(): void
    {
        static::$read_enabled  = false;
        static::$write_enabled = false;
    }


    /**
     * Enables file read access
     *
     * @return void
     */
    public static function enableRead(): void
    {
        static::$read_enabled = true;
    }


    /**
     * Disables file read access
     *
     * @return void
     */
    public static function disableRead(): void
    {
        static::$read_enabled = false;
    }


    /**
     * Enables file write access
     *
     * @return void
     */
    public static function enableWrite(): void
    {
        static::$write_enabled = true;
    }


    /**
     * Disables file write access
     *
     * @return void
     */
    public static function disableWrite(): void
    {
        static::$write_enabled = false;
    }


    /**
     * Returns true if file read access is available
     *
     * @return bool
     */
    public static function getReadEnabled(): bool
    {
        return static::$read_enabled;
    }


    /**
     * Returns true if file write access is available
     *
     * @return bool
     * @todo Add Core::fileReadEnabled() checks in here
     */
    public static function getWriteEnabled(): bool
    {
        return static::$write_enabled;
    }


    /**
     * Checks if write access is available for this file
     *
     * @return bool
     */
    public function hasWriteAccess(): bool
    {
        return static::$write_enabled or $this->force_access;
    }


    /**
     * Checks if write access is available for this file
     *
     * @param Throwable|null $e
     *
     * @return static
     * @todo Add Core::fileWriteEnabled() checks in here
     */
    public function checkWriteAccess(?Throwable $e = null): static
    {
        if (!$this->hasWriteAccess()) {
            throw new FileNotWritableException(tr('The file ":file" cannot be written because all write access has been disabled', [
                ':file' => $this->source
            ]), $e);
        }

        return $this;
    }


    /**
     * Returns true if read access for this file is available
     *
     * @return bool
     */
    public function hasReadAccess(): bool
    {
        return static::$read_enabled or $this->force_access;
    }


    /**
     * Checks if read access for this file is available
     *
     * @param Throwable|null $e
     *
     * @return static
     */
    public function checkReadAccess(?Throwable $e = null): static
    {
        if (!$this->hasReadAccess()) {
            throw new FileNotReadableException(tr('The file ":file" cannot be read because all read access has been disabled', [
                ':file' => $this->source
            ]), $e);
        }

        return $this;
    }


    /**
     * Returns true if the specified file open mode is a write mode
     *
     * @param EnumFileOpenMode $mode
     *
     * @return bool
     */
    public static function isWriteMode(EnumFileOpenMode $mode): bool
    {
        return match ($mode) {
            EnumFileOpenMode::closeOnExec,
            EnumFileOpenMode::readOnly            => false,

            EnumFileOpenMode::readWriteExisting,
            EnumFileOpenMode::writeOnlyTruncate,
            EnumFileOpenMode::readWriteTruncate,
            EnumFileOpenMode::writeOnlyAppend,
            EnumFileOpenMode::readWriteAppend,
            EnumFileOpenMode::writeOnlyCreateOnly,
            EnumFileOpenMode::readWriteCreateOnly,
            EnumFileOpenMode::writeOnly,
            EnumFileOpenMode::readWrite           => true
        };
    }


    /**
     * Ensures the existence of the parent directory
     *
     * @param string|int|null $mode  octal $mode If the specified $this->directory does not exist, it will be created
     *                               with this directory mode. Defaults to $_CONFIG[fs][dir_mode]
     * @param boolean         $clear If set to true, and the specified directory already exists, it will be deleted and
     *                               then re-created
     * @param bool            $sudo
     *
     * @return static
     */
    public function ensureParentDirectory(string|int|null $mode = null, ?bool $clear = false, bool $sudo = false): static
    {
        $this->getParentDirectoryObject()->ensure($mode, $clear, $sudo);
        return $this;
    }


    /**
     * Returns a path that is absolute, normalized, and real (if possible).
     *
     * @param string                      $path
     * @param Stringable|string|bool|null $absolute_prefix
     * @param bool                        $must_exist
     * @param bool                        $resolve_basename
     *
     * @return string
     */
    public static function resolve(string $path, Stringable|string|bool|null $absolute_prefix = null, bool $must_exist = false, bool $resolve_basename = false): string
    {
        $path = static::normalizePath($path, $absolute_prefix, $must_exist);
        $path = static::realPath($path, resolve_basename: $resolve_basename);

        return $path;
    }


    /**
     * Returns an FsInfoInterface object  for this path, which can be used to gather and or display information about
     * this path
     *
     * @return PhoInfoInterface
     */
    public function getInfoObject(): PhoInfoInterface
    {
        return new PhoInfo($this);
    }


    /**
     * Returns true or false if file is ASCII or not
     *
     * @return bool True if the file is a text file, false if not
     * @version 2.4: Added documentation
     */
    public function isText(): bool
    {
        return !$this->isBinary();
    }


    /**
     * Checks that this file is a text file or throws a FileInvalidFormatException
     *
     * @return static
     *
     * @throws FileInvalidFormatException
     */
    public function checkIsText(): static
    {
        if (!$this->isText()) {
            throw new FileInvalidFormatException(tr('The file ":file" should be a text file but is not', [
                ':file' => $this->source
            ]));
        }

        return $this;
    }


    /**
     * Return true if the specified mimetype is for a binary file or false if it is for a text file
     *
     * @return bool True if the file is a text file, false if not
     */
    public function isBinary(): bool
    {
        $this->primarySecondaryMimeType($primary, $secondary);

        // Check the mimetype data
        switch ($primary) {
            case 'text':
                // Plain text
                return false;

            default:
                switch ($secondary) {
                    case 'json':
                    case 'ld+json':
                    case 'svg+xml':
                    case 'x-csh':
                    case 'x-sh':
                    case 'xhtml+xml':
                    case 'xml':
                    case 'vnd.mozilla.xul+xml':
                        // This is all text
                        return false;
                }
        }

        // This is binary
        return true;
    }


    /**
     * Checks that this file is a binary file or throws a FileInvalidFormatException
     *
     * @return static
     *
     * @throws FileInvalidFormatException
     */
    public function checkIsBinary(): static
    {
        if (!$this->isBinary()) {
            throw new FileInvalidFormatException(tr('The file ":file" should be a binary file but is not', [
                ':file' => $this->source
            ]));
        }

        return $this;
    }


    /**
     * Returns primary and secondary mime types variables with mime data for this file
     *
     * @param $primary
     * @param $secondary
     *
     * @return void
     * @throws Exception
     */
    protected function primarySecondaryMimeType(&$primary, &$secondary): void
    {
        $mimetype = $this->getMimetype();

        if (!str_contains($mimetype, '/')) {
            throw new FilesystemException(tr('Invalid primary mimetype data ":primary" encountered. It should be in primary/secondary format', [
                ':primary' => $mimetype,
            ]));
        }

        $primary   = Strings::until($mimetype, '/');
        $secondary = Strings::from($mimetype, '/');
    }


    /**
     * Returns the file owner UID
     *
     * @return int
     */
    public function getOwnerUid(): int
    {
        return fileowner($this->source);
    }


    /**
     * Returns the file owner UID
     *
     * @return int
     */
    public function getGroupUid(): int
    {
        return filegroup($this->source);
    }


    /**
     * Returns the file owner UID
     *
     * @return string|null
     */
    public function getOwnerName(): ?string
    {
        $owner = $this->getOwnerUid();
        $owner = posix_getpwuid($owner);

        if ($owner) {
            return $owner['name'];
        }

        return null;
    }


    /**
     * Returns the file owner UID
     *
     * @return string|null
     */
    public function getGroupName(): ?string
    {
        $group = $this->getGroupUid();
        $group = posix_getpwuid($group);

        if ($group) {
            return $group['name'];
        }

        return null;
    }


    /**
     * Returns true if this file has the exact same owner UID as the process UID
     *
     * @return bool
     */
    public function uidMatchesPuid(): bool
    {
        return $this->getOwnerUid() === Core::getProcessUid();
    }


    /**
     * Returns true if this file has the exact same group UID as the process UID
     *
     * @return bool
     */
    public function gidMatchesPuid(): bool
    {
        return $this->getGroupUid() === Core::getProcessUid();
    }


    /**
     * Returns true if this path is in the specified directory
     *
     * To be in the specified directory, this path must start with the directory path.
     *
     * @param PhoDirectoryInterface|string $directory
     *
     * @return bool
     */
    public function isInDirectory(PhoDirectoryInterface|string $directory): bool
    {
        if ($this->isOnDomain()) {
            return $this->isInDomain($directory);
        }

        if (is_string($directory)) {
            $directory = PhoDirectory::new($directory, PhoRestrictions::newReadonly($directory));
        }

        return str_starts_with($this->getRealPath(), $directory->getRealPath());
    }


    /**
     * Returns true if this objects domain falls in the specified domain
     *
     * @note: This method supports * domains
     *
     * @param PhoDirectoryInterface|string $domain
     *
     * @return bool
     */
    public function isInDomain(PhoDirectoryInterface|string $domain): bool
    {
        if ($domain instanceof PhoDirectoryInterface){
            $domain = $domain->getSource();
        }

        if (str_starts_with($this->source, $domain)) {
            return true;
        }

        // The exact start of domain did not match, are all domains allowed?
        $path   = Strings::from($domain, ':');
        $domain = Strings::until($domain, ':');

        if ($domain === '*') {
            // All domains match, now check the rest of the path
            return str_starts_with(Strings::from($this->source, ':'), $path);
        }

        return false;
    }


    /**
     * Returns true if the specified path is on a domain
     *
     * @param string $path
     * @return bool
     */
    public static function onDomain(string $path): bool
    {
        if (str_contains($path, ':')) {
            $host = Strings::until($path, ':');

            if (filter_var($host, FILTER_VALIDATE_DOMAIN) or ($host === '*')) {
                return true;
            }
        }

        return false;
    }


    /**
     * Returns true if this objects' path is on a domain
     *
     * @return bool
     */
    public function isOnDomain(): bool
    {
        return static::onDomain($this->source);
    }


    /**
     * Returns the mtime (file access time) for this path
     *
     * @return PhoDateTimeInterface
     */
    public function getAtime(): PhoDateTimeInterface
    {
        return PhoDateTime::new()->setTimestamp($this->getStat('atime'));
    }


    /**
     * Returns the mtime (file modification time) for this path
     *
     * @return PhoDateTimeInterface
     */
    public function getMtime(): PhoDateTimeInterface
    {
        return PhoDateTime::new()->setTimestamp(filemtime($this->source));
    }


    /**
     * Returns the ctime (inode change time of file) for this path
     *
     * @return PhoDateTimeInterface
     */
    public function getCtime(): PhoDateTimeInterface
    {
        return PhoDateTime::new()->setTimestamp(filemtime($this->source));
    }


    /**
     * Returns the domain part for this domain path
     *
     * @return string
     */
    public function getDomain(): string
    {
        $domain = Strings::until($this->source, ':', needle_required: true);

        if ($domain) {
            return $domain;
        }

        // No domain?
        throw new PathNotDomainException(tr('Cannot return domain from path ":path", it is not a domain path', [
            ':path' => $this->source
        ]));
    }


    /**
     * Tars this file and returns a file object for the tar file
     *
     * @param PhoFileInterface|null $target
     * @param bool                  $compression
     * @param int                   $timeout
     *
     * @return PhoFileInterface
     */
    public function tar(?PhoFileInterface $target = null, bool $compression = true, int $timeout = 600): PhoFileInterface
    {
        return Tar::new($this->getParentDirectoryObject())->tar($this, $target, $compression, $timeout);
    }


    /**
     * Zips this file and returns a file object for the tar file
     *
     * @return ZipInterface
     */
    public function getZipObject(): ZipInterface
    {
        return Zip::new($this->getParentDirectoryObject())
                  ->setSourcePath($this);
    }


    /**
     * Returns an appropriate icon string for this file
     *
     * @return IconInterface
     */
    public function getIcon(): IconInterface
    {
        Log::warning('The PhoPathCore::getIcon() method is still under construction and currently only returns PDF icons!');

        switch ($this->getExtension()) {
            case 'xls':
                // no break

            case 'xlsx':
                return Icon::new('far', 'fa-fw fa-file-excel');

            case 'pdf':
                return Icon::new('far', 'fa-fw fa-file-pdf');
        }

        return Icon::new('far', 'fa-fw fa-file');
    }


    /**
     * @param string $algo
     * @param bool   $binary
     * @param array  $options
     *
     * @see https://www.php.net/manual/en/function.hash-file.php
     * @return string
     */
    public function getHash(string $algo = 'sha256', bool $binary = false, array $options = []): string
    {
        if (!array_key_exists($algo, hash_algos())) {
            throw new OutOfBoundsException(tr('Unknown hashing algorithm ":algo" specified', [
                ':algo' => $algo
            ]));
        }

        if ($this->isDirectory()) {
            return $this->getDirectoryHash($algo, $binary, $options);
        }

        return hash_file($algo, $this->source, $binary, $options);
    }


    /**
     * Returns true if this path is the same as the specified path
     *
     * @param PhoPathInterface $_path
     *
     * @return bool
     */
    public function isSameAs(PhoPathInterface $_path): bool
    {
        if ($this->getRealPath() === $_path->getRealPath()){
            // Doh, it is the same path!
            return true;
        }

        // Okay, different path, is it the same file or directory structure anyway?
        if ($this->getSize() === $_path->getSize()) {
            if ($this->getHash() === $_path->getHash()) {
                return true;
            }
        }

        return false;
    }


    /**
     * Ensures that the file has the specified extension
     *
     * @param string $extension
     *
     * @return static
     */
    public function ensureExtension(string $extension): static
    {
        $extension    = Strings::ensureBeginsWith($extension, '.');
        $this->source = Strings::ensureEndsWith($this->source, $extension);

        return $this;
    }


    /**
     * @param string $algo
     * @param bool   $binary
     * @param array  $options
     *
     * @see https://www.php.net/manual/en/function.hash-file.php
     * @return string
     */
    protected function getDirectoryHash(string $algo = 'sha256', bool $binary = false, array $options = []): string
    {
throw new UnderConstructionException();
    }


    /**
     * Returns true if the path for this object is in the specified path
     *
     * @param PhoPathInterface|string $_path
     *
     * @return bool
     */
    public function isIn(PhoPathInterface|string $_path): bool
    {
        if ($_path instanceof PhoPathInterface) {
            $_path = $_path->getSource();
        }

        return str_starts_with($this->source, $_path);
    }


    /**
     * Returns true if the path for this object is in the specified path
     *
     * @param PhoPathInterface|string $_path
     *
     * @return static
     */
    public function checkIn(PhoPathInterface|string $_path): static
    {
        if ($this->isIn($_path)) {
            return $this;
        }

        throw FilesystemException::new(tr('The current path ":path" is not inside the specified path ":specified"', [
            ':path'      => $this->source,
            ':specified' => $_path
        ]))->setData([
            'path'      => $this->source,
            'specified' => $_path,
        ]);
    }


    /**
     * Returns true if the path of this file contains a backup indicator
     *
     * A backup file or directory is a file or directory ending in ~
     *
     * @param bool $basename If true, will not only test the path directories, but the file basename as well
     *
     * @return bool
     */
    public function containsBackupDirectory(bool $basename = true): bool
    {
        $directories = $this->getParentDirectoryObject()->getSource();
        $directories = explode('/', $directories);

        foreach ($directories as $directory) {
            if ($this->isBackupFile($directory)) {
                return true;
            }
        }

        if ($basename) {
            return $this->isBackupFile($this->getBasename());
        }

        return false;
    }


    /**
     * Returns true if the specified file basename is a backup file
     *
     * Files are recognized as a backup file:
     *
     * filename~
     * filename~260101
     * filename~20260101
     * filename~2026-01-01
     *
     * @param string $basename
     * @return bool
     */
    protected function isBackupFile(string $basename): bool
    {
        // The filename must be at least 2 characters long to be able to be considered a backup file
        if (strlen($basename) <= 1) {
            return false;
        }

        if (str_ends_with($basename, '~')) {
            // Anything ending with ~ is always a backup
            return true;
        }

        return (bool) preg_match('/~((\d{6,8})|(\d{2,4}-\d{2,4}-\d{2,4}))?$/', $basename);
    }
}
