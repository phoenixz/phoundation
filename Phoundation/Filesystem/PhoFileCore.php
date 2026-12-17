<?php

/**
 * Class PhoFileCore
 *
 * This library contains various filesystem file-related functions
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Filesystem
 */


declare(strict_types=1);

namespace Phoundation\Filesystem;

use Exception;
use Phoundation\Core\Log\Log;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Exception\UnderConstructionException;
use Phoundation\Filesystem\Enums\EnumFileOpenMode;
use Phoundation\Filesystem\Exception\FileExistsException;
use Phoundation\Filesystem\Exception\FileOpenException;
use Phoundation\Filesystem\Exception\FilesystemException;
use Phoundation\Filesystem\Exception\FileTypeNotSupportedException;
use Phoundation\Filesystem\Exception\NotEnoughStorageSpaceAvailableException;
use Phoundation\Filesystem\Exception\Sha256MismatchException;
use Phoundation\Filesystem\Interfaces\PhoDirectoryInterface;
use Phoundation\Filesystem\Interfaces\PhoFileInterface;
use Phoundation\Filesystem\Interfaces\PhoPathInterface;
use Phoundation\Filesystem\Interfaces\PhoRestrictionsInterface;
use Phoundation\Os\Processes\Commands\Gzip;
use Phoundation\Os\Processes\Commands\Sha256;
use Phoundation\Os\Processes\Commands\Tar;
use Phoundation\Os\Processes\Commands\Zip;
use Phoundation\Os\Processes\Process;
use Phoundation\Utils\Arrays;
use Phoundation\Utils\Numbers;
use Phoundation\Utils\Strings;
use Stringable;
use Throwable;


class PhoFileCore extends PhoPathCore implements PhoFileInterface
{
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

        return $this->ensureParentDirectory()->touch();
    }


//    /**
//     * Move uploaded image to correct target
//     *
//     * @param array|string $source The source file to process
//     *
//     * @return string The new file directory
//     * @throws CoreException
//     */
//    public function getUploaded(array|string $source): string
//    {
//        throw new UnderConstructionException();
//
//        $destination = DIRECTORY_ROOT . 'data/uploads/';
//        $this->restrictions->check($source, true);
//        $this->restrictions->check($destination, true);
//
//        if (is_array($source)) {
//            // Assume this is a PHP file upload array entry
//            if (empty($source['tmp_name'])) {
//                throw new FilesystemException(tr('Invalid source specified, must either be a string containing an absolute file directory or a PHP $_FILES entry'));
//            }
//            $real   = $source['name'];
//            $source = $source['tmp_name'];
//        } else {
//            $real = basename($source);
//        }
//        is_file($source);
//        PhoDirectory::new($destination)
//                 ->ensure();
//        // Ensure we are not overwriting anything!
//        if (file_exists($destination . $real)) {
//            $real = Strings::untilReverse($real, '.') . '_' . substr(uniqid(), -8, 8) . '.' . Strings::fromReverse($real, '.');
//        }
//        if (!move_uploaded_file($source, $destination . $real)) {
//            throw new FilesystemException(tr('Failed to move file ":source" to destination ":destination"', [
//                ':source'      => $source,
//                ':destination' => $destination,
//            ]));
//        }
//
//        // Return destination file
//        return $destination . $real;
//    }


    /**
     * Ensure that the object file exists and is not a directory
     *
     * @note    Will log to the console in case the file was created
     *
     * @param null $mode         If the specified $this->file does not exist, it will be created with this file mode.
     *                           Defaults to $_CONFIG[fs][file_mode]
     * @param null $pattern_mode If parts of the directory for the file do not exist, these will be created as well
     *                           with this directory mode. Defaults to $_CONFIG[fs][dir_mode]
     *
     * @return void
     * @version 2.4.16: Added documentation, improved log output
     *
     */
    public function ensureFile($mode = null, $pattern_mode = null): void
    {
        // Check filesystem restrictions
        $directory = dirname($this->source);
        $mode      = config()->get('filesystem.modes.defaults.file', $mode ?? 0640);

        $this->_restrictions->check($directory, true);

        PhoDirectory::new(dirname($this->source), $this->_restrictions)->ensure($pattern_mode);

        if (!file_exists($this->source)) {
            // Create the file
            PhoDirectory::new(dirname($this->source), $this->_restrictions)
                     ->execute()
                     ->setRequiredMode(0770)
                     ->onDirectoriesOnly(function () use ($mode) {
                        Log::warning(ts('File ":file" did not exist and was created empty to ensure system stability, but information may be missing', [
                            ':file' => $this->source,
                        ]));

                        touch($this->source);

                        if ($mode) {
                            $this->chmod($mode);
                        }
                     });
        }
    }


    /**
     * Return true if the specified mimetype is for a compressed file, false if not
     *
     * This function will check the primary and secondary sections of the mimetype and depending on their values,
     * determine if the file format is compressed or not
     *
     * @return boolean True if the specified mimetype is for a compressed file, false if not
     */
    public function isCompressed(): bool
    {
// :TODO: IMPROVE THIS! Loads of files that may be mis detected
        $this->primarySecondaryMimeType($primary, $secondary);

        switch ($primary) {
            case 'zip':
            case 'x-7z-compressed':
            case 'rar':
            case 'gzip':
            case 'x-bzip':
            case 'x-bzip2':
            case 'audio':
            case 'image':
            case 'video':
                // These are all compressed
                return true;
        };

        switch ($secondary) {
            case 'jpeg':
            case 'mpeg':
            case 'ogg':
                return true;
        }

        // Check the mimetype data
        if (str_contains($secondary, 'compressed')) {
            // This file is already compressed
            return true;
        }

        if (str_contains($secondary, 'zip')) {
            // This file is already compressed
            return true;
        }

        return false;
    }


    /**
     * Copy a file with progress notification
     *
     * @param Stringable|string            $target
     * @param PhoRestrictionsInterface|null $restrictions
     * @param callable|null                $callback
     * @param mixed|null                   $context
     *
     * @return static
     *
     * @todo Remove the second "restrictions" parameter, those should be included in the $target, which should be just PhoPathInterface
     *
     * @example:
     * PhoFile::new($source)->copy($target, $restrictions, function ($notification_code, $severity, $message,
     * $message_code, $bytes_transferred, $bytes_max) { if ($notification_code == STREAM_Notification_PROGRESS) {
     *          // save $bytes_transferred and $bytes_max to file or database
     *      }
     *  });
     */
    public function copy(Stringable|string $target, ?PhoRestrictionsInterface $restrictions = null, ?callable $callback = null, mixed $context = null): static
    {
        $context      = $context ?? stream_context_create();
        $restrictions = $this->ensureRestrictionsObject($restrictions);

        // Check these restrictions and the new file restrictions
        $this->_restrictions->check($this->source, true);
        $restrictions->check($target, false);

        // Setup stream parameters for the callback function. Only when a callback was given, as PHP does not accept NULL as notification callback
        if ($callback) {
            stream_context_set_params($context, [
                'notification' => $callback,
            ]);
        }

        copy($this->source, $target, $context);

        return new static($target, $restrictions);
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
     */
    public function checkReadable(?string $type = null, ?Throwable $previous_e = null): static
    {
        parent::checkReadable($type, $previous_e);

        if (is_dir($this->source)) {
            throw new FilesystemException(tr('The:type file ":file" cannot be read because it is a directory', [
                ':type' => ($type ? '' : ' ' . $type),
                ':file' => $this->source,
            ]), $previous_e);
        }

        if ($previous_e) {
            throw $previous_e;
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
        parent::checkWritable($type, $previous_e);

        if (is_dir($this->source)) {
            throw new FilesystemException(tr('The:type file ":file" cannot be written because it is a directory', [
                ':type' => ($type ? '' : ' ' . $type),
                ':file' => $this->source,
            ]), $previous_e);
        }

        if ($previous_e) {
            throw $previous_e;
        }

        return $this;
    }


    /**
     * Throws an exception if the file is not a text file
     *
     * @throws FileOpenException
     */
    protected function checkText(string $method): static
    {
        if ($this->isText()) {
            throw new FileTypeNotSupportedException(tr('Cannot execute method ":method()" on file ":file", it is not a text file', [
                ':file'   => $this->source,
                ':method' => $method,
            ]));
        }

        return $this;
    }


    /**
     * Return word frequency for the specified text file
     *
     * @param string|null $characters
     * @param int         $buffer
     *
     * @return array
     */
    public function getWordFrequency(?string $characters = null, int $buffer = 1048576): array
    {
        return array_count_values($this->getWordCount(1, $characters, $buffer));
    }


    /**
     * Return line count for the specified text file
     *
     * @note files < $buffer (default 1MB) will be loaded completely in memory, anything bigger than that will read
     *       line by line
     *
     * @param string $source
     * @param int    $buffer
     *
     * @return int
     */
    public function getLineCount(string $source, int $buffer = 1048576): int
    {
        $this->checkClosed('getLineCount')
             ->checkText('getLineCount');

        if ($this->getSize() < $buffer) {
            return count($this->getContentsAsArray()) - 1;
        }

        $count = 0;
        $this->open(EnumFileOpenMode::readOnly);

        while ($this->readLine()) {
            $count++;
        }

        $this->close();

        return $count;
    }


    /**
     * Return word count for this (text) file
     *
     * @note requires this file to be a text file
     *
     * @note files < $buffer (default 1MB) will be loaded completely in memory, anything bigger than that will read
     *        line by line
     *
     * @param int         $format
     * @param string|null $characters
     * @param int         $buffer
     *
     * @return array|int
     */
    public function getWordCount(int $format = 0, ?string $characters = null, int $buffer = 1048576): array|int
    {
        $this->checkClosed('getWordCount')
             ->checkText('getWordCount');

        $count = 0;

        if ($this->getSize() < $buffer) {
            foreach ($this->getContentsAsArray() as $line) {
                $count += str_word_count($line, $format, $characters);
            }

        } else {
            $this->open(EnumFileOpenMode::readOnly);

            while ($line = $this->readLine()) {
                $count += str_word_count($line, $format, $characters);
            }

            $this->close();
        }

        return $count;
    }


    /**
     * Returns true if any part of the object file directory is a symlink
     *
     * @param string|null $prefix
     *
     * @return boolean True if the specified $pattern (optionally prefixed by $prefix) contains a symlink, false if not
     */
    public function pathContainsSymlink(?string $prefix = null): bool
    {
        // Check filesystem restrictions and if file exists
        $this->_restrictions->check($this->source, true);

        // Build up the directory
        if (str_starts_with($this->source, '/')) {
            if ($prefix) {
                throw new FilesystemException(tr('The specified file ":file" is absolute, which requires $prefix to be null, but it is ":prefix"', [
                    ':file'   => $this->source,
                    ':prefix' => $prefix,
                ]));
            }

            $location = '/';
        } else {
            // Specified $pattern is relative, so prefix it with $prefix
            if (!str_starts_with($prefix, '/')) {
                throw new FilesystemException(tr('The specified file ":file" is relative, which requires an absolute $prefix but it is ":prefix"', [
                    ':file'   => $this->source,
                    ':prefix' => $prefix,
                ]));
            }

            $location = Strings::ensureEndsWith($prefix, '/');
        }

        $this->source = Strings::ensureEndsNotWith(Strings::ensureBeginsNotWith($this->source, '/'), '/');

        // Check filesystem restrictions
        $this->_restrictions->check($this->source, false);

        foreach (explode('/', $this->source) as $section) {
            $location .= $section;

            if (!file_exists($location)) {
                throw new FilesystemException(tr('The specified directory ":directory" with prefix ":prefix" leads to ":location" which does not exist', [
                    ':directory' => $this->source,
                    ':prefix'    => $prefix,
                    ':location'  => $location,
                ]));
            }

            if (is_link($location)) {
                return true;
            }

            $location .= '/';
        }

        return false;
    }


    /**
     * ???
     *
     * @see https://secure.php.net/manual/en/migration56.openssl.php
     * @see https://secure.php.net/manual/en/function.stream-context-create.php
     * @see https://secure.php.net/manual/en/wrappers.php
     * @see https://secure.php.net/manual/en/context.php
     *
     * @param array $context
     *
     * @return resource|null
     */
    public function createStreamContext(array $context)
    {
        if (!$context) {
            return null;
        }

        return stream_context_create($context);
    }


    /**
     * Filter out the lines that contain the specified filters
     *
     * @note Only supports line of up to 8KB which should be WAY more than enough, but still important to know
     *
     * @param string|array $filters
     * @param int|null     $until_line
     *
     * @return array
     */
    public function grep(string|array $filters, ?int $until_line = null): array
    {
        // Validate filters
        foreach (Arrays::force($filters, null) as $filter) {
            if (!is_scalar($filter)) {
                throw new OutOfBoundsException(tr('The filter ":filter" is invalid, only string filters are allowed', [
                    ':filter' => $filter,
                ]));
            }
        }

        // Open the file and start scanning each line
        $this->checkClosed('grep')
             ->open(EnumFileOpenMode::readOnly);

        $count  = 0;
        $return = [];

        while (($line = $this->readLine()) !== false) {
            foreach ($filters as $filter) {
                if (str_contains($line, $filter)) {
                    $return[$filter][] = $line;
                }
            }

            if ($until_line and (++$count >= $until_line)) {
                // We are done, get out
                break;
            }
        }

        $this->close();
        return $return;
    }


//    /**
//     * Copy object file, see file_move_to_target for implementation
//     *
//     * @param string $directory
//     * @param bool   $extension
//     * @param bool   $singledir
//     * @param int    $length
//     *
//     * @return string
//     * @throws Exception
//     */
//    public function copyToTarget(string $directory, bool $extension = false, bool $singledir = false, int $length = 4): string
//    {
//        return $this->moveToTarget($directory, $extension, $singledir, $length, true);
//    }


//    /**
//     * Move object file (must be either file string or PHP uploaded file array) to a target and returns the target name
//     *
//     * IMPORTANT! Extension here is just "the rest of the filename", which may be _small.jpg, or just the extension,
//     * .jpg If only an extension is desired, it is VERY important that its specified as ".jpg" and not "jpg"!!
//     *
//     * $pattern sets the base directory for where the file should be stored
//     * If $extension is false, the files original extension will be retained. If set to a value, the extension will be
//     * that value If $singledir is set to false, the resulting file will be in a/b/c/d/e/, if its set to true, it will
//     * be in abcde
//     * $length specifies howmany characters the subdir should have (4 will make a/b/c/d/ or abcd/)
//     *
//     * @param string $directory
//     * @param bool   $extension
//     * @param bool   $singledir
//     * @param int    $length
//     * @param bool   $copy
//     * @param string $context
//     *
//     * @return string The target file
//     * @throws Exception
//     */
//    public function moveToTarget(string $directory, bool $extension = false, bool $singledir = false, int $length = 4, bool $copy = false, mixed $context = null): string
//    {
//        throw new UnderConstructionException();
//        $this->restrictions->check($this->source, false);
//        $this->restrictions->check($directory, true);
//        if (is_array($this->source)) {
//            // Assume this is a PHP $_FILES array entry
//            $upload     = $this->source;
//            $this->source = $this->source['name'];
//        }
//        if (isset($upload) and $copy) {
//            throw new FilesystemException(tr('Copy option has been set, but object file ":file" is an uploaded file, and uploaded files cannot be copied, only moved', [':file' => $this->source]));
//        }
//        $directory      = PhoDirectory::new($directory, $this->restrictions)
//                                     ->ensure();
//        $this->filename = basename($this->source);
//        if (!$this->filename) {
//            // We always MUST have a filename
//            $this->filename = bin2hex(random_bytes(32));
//        }
//        // Ensure we have a local copy of the file to work with
//        if ($this->source) {
//            $this->source = FileResponse::new($this->restrictions)
//                                      ->download($is_downloaded, $context);
//        }
//        if (!$extension) {
//            $extension = $this->getExtension();
//        }
//        if ($length) {
//            $targetdirectory = Strings::slash(file_create_target_directory($directory, $singledir, $length));
//        } else {
//            $targetdirectory = Strings::slash($directory);
//        }
//        $target = $targetdirectory . strtolower(Strings::convertAccents(Strings::untilReverse($this->filename, '.'), '-'));
//        // Check if there is a "point" already in the extension not obligatory at the start of the string
//        if ($extension) {
//            if (!str_contains($extension, '.')) {
//                $target .= '.' . $extension;
//            } else {
//                $target .= $extension;
//            }
//        }
//        // Only move file is target does not yet exist
//        if (file_exists($target)) {
//            if (isset($upload)) {
//                // File was specified as an upload array
//                return $this->moveToTarget($upload, $directory, $extension, $singledir, $length, $copy);
//            }
//
//            return $this->moveToTarget($directory, $extension, $singledir, $length, $copy);
//        }
//        // Only move if file was specified. If no file specified, then we will only return the available directory
//        if ($this->source) {
//            if (isset($upload)) {
//                // This is an uploaded file
//                $this->moveToTarget($upload['tmp_name'], $target);
//
//            } else {
//                // This is a normal file
//                if ($copy and !$is_downloaded) {
//                    copy($this->source, $target);
//
//                } else {
//                    rename($target);
//
//                    PhoDirectory::new(dirname($this->source))->clearDirectory();
//                }
//            }
//        }
//
//        return Strings::from($target, $directory);
//    }


    /**
     * Copy an entire tree with replace option
     *
     * Extensions (may be string or array with strings) sets which file extensions will have search / replace. If set to
     * false all files will have search / replace applied.
     *
     * If either search or replace are not specified, both will be
     * set to null, and no replacements will be done
     *
     * Mode has 3 settings: (boolean) true, null, and some 0000 mode.
     * true will keep the copied file mode for the target, 0000 will
     * set the target file mode to the specified value, and null will
     * set $mode to the default value, specified in $_CONFIG, and then
     * do the same as 0000
     */
    public function copyTree(string $destination, ?array $search = null, ?array $replace = null, array|string|null $extensions = null, mixed $mode = true, bool $novalidate = false): string
    {
        throw new UnderConstructionException('$this->copyTree() is under construction');
        // Check filesystem restrictions
        $this->_restrictions->check($source, false);
        $this->_restrictions->check($destination, true);
        // Choose between copy filemode (mode is null), set filemode ($mode is a string or octal number) or preset
        // filemode (take from config, TRUE)
        if (!is_bool($mode) and !is_null($mode)) {
            if (is_string($mode)) {
                $mode = intval($mode, 8);
            }
            $this->filemode = $mode;
        }
        if (substr($destination, 0, 1) != '/') {
            // This is not an absolute directory
            $destination = PWD . $destination;
        }
        // Validations
        if (!$novalidate) {
            // Prepare search / replace
            if (!$search) {
                // We can only replace if we search
                $search     = null;
                $replace    = null;
                $extensions = null;
            } else {
                if (!is_array($extensions)) {
                    $extensions = [$extensions];
                }
                if (!is_array($search)) {
                    $search = explode(',', $search);
                }
                if (!is_array($replace)) {
                    $replace = explode(',', $replace);
                }
                if (count($search) != count($replace)) {
                    throw new FilesystemException(tr('The search parameters count ":search" and replace parameters count ":replace" do not match', [
                        ':search'  => count($search),
                        ':replace' => count($replace),
                    ]));
                }
            }
            if (!file_exists($source)) {
                throw new FilesystemException(tr('Specified source ":source" does not exist', [
                    ':source' => $source,
                ]));
            }
            $destination = Strings::unslash($destination);
            if (!file_exists($destination)) {
// :TODO: Check if dirname($this->file) here is correct? It somehow does not make sense
                if (!file_exists(dirname($destination))) {
                    throw new FilesystemException(tr('Specified destination ":destination" does not exist', [
                        ':destination' => dirname($destination),
                    ]));
                }
                if (!is_dir(dirname($destination))) {
                    throw new FilesystemException(tr('Specified destination ":destination" is not a directory', [
                        ':destination' => dirname($destination),
                    ]));
                }
                if (is_dir($source)) {
                    // We are copying a directory, destination dir does not yet exist
                    mkdir($destination);
                } else {
                    // We are copying just one file
                }
            } else {
                // Destination already exists,
                if (is_dir($source)) {
                    if (!is_dir($destination)) {
                        throw new FilesystemException(tr('Cannot copy source directory ":source" into destination file ":destination"', [
                            ':source'      => $source,
                            ':destination' => $destination,
                        ]));
                    }
                } else {
                    // Source is a file
                    if (!is_dir($destination)) {
                        // Remove destination file since it would be overwritten
                        file_delete($destination, $restrictions);
                    }
                }
            }
        }
        if (is_dir($source)) {
            $source      = Strings::slash($source);
            $destination = Strings::slash($destination);
            foreach (scandir($source) as $this->source) {
                if (($this->source == '.') or ($this->source == '..')) {
                    // Only replacing down
                    continue;
                }
                if (is_null($mode)) {
                    $this->filemode = config()->get('filesystem.modes.defaults.directories', $mode ?? 0640);
                } elseif (is_link($source . $this->source)) {
                    // No file permissions for symlinks
                    $this->filemode = false;
                } else {
                    $this->filemode = fileperms($source . $this->source);
                }
                if (is_dir($source . $this->source)) {
                    // Recurse
                    if (file_exists($destination . $this->source)) {
                        // Destination directory already exists. This -by the way- means that the destination tree was not
                        // clean
                        if (!is_dir($destination . $this->source)) {
                            // Were overwriting here!
                            file_delete($destination . $this->source, $this->_restrictions);
                        }
                    }
                    $this->directory($destination . $this->source)
                         ->ensure($this->filemode);
                }
                file_copy_tree($source . $this->source, $destination . $this->source, $search, $replace, $extensions, $mode, true);
            }
        } else {
            if (is_link($source)) {
                $link = readlink($source);
                if (str_starts_with($link, '/')) {
                    // Absolute link, this is ok
                    $reallink = $link;
                } else {
                    // Relative link, get the absolute directory
                    $reallink = Strings::slash(dirname($source)) . $link;
                }
                if (!file_exists($reallink)) {
                    // This symlink points to no file, its dead
                    Log::warning(ts('Encountered dead symlink ":source", copying anyway...', [
                        ':source' => $source,
                    ]));
                }

                // This is a symlink. Create a new symlink that points to the same directory
                return symlink($link, $destination);
            }

            // Determine mode
            if ($mode === null) {
                $this->filemode = $_CONFIG['file']['file_mode'];

            } elseif ($mode === true) {
                $this->filemode = fileperms($source);
            }

            // Check if the file requires search / replace
            if (!$search) {
                // No search specified, just copy tree
                $doreplace = false;

            } elseif (!$extensions) {
                // No extensions specified, search / replace all files in tree
                $doreplace = true;

            } else {
                // Check extension if we should search / replace
                $doreplace = false;

                foreach ($extensions as $extension) {
                    $len = strlen($extension);

                    if (!substr($source, -$len, $len) != $extension) {
                        $doreplace = true;
                        break;
                    }
                }
            }

            if (!$doreplace) {
                // Just a simple filecopy will suffice
                copy($source, $destination);

            } else {
                $data = file_get_contents($source);

                foreach ($search as $id => $svalue) {
                    if ((substr($svalue, 0, 1 == '/')) and (substr($svalue, -1, 1 == '/'))) {
                        // Do a regex search / replace
                        $data = preg_replace($svalue, $replace[$id], $data);

                    } else {
                        // Do a normal search / replace
                        $data = str_replace($svalue, $replace[$id], $data);
                    }
                }

                // Done, now write to the target file!
                file_put_contents($destination, $data);
            }

            if ($mode) {
                // Update file mode
                try {
                    chmod($destination, $this->filemode);
                } catch (Exception $e) {
                    throw new FilesystemException(tr('Failed to set file mode for ":destination"', [
                        ':destination' => $destination,
                    ]), $e);
                }
            }
        }

        return $destination;
    }


    /**
     * Makes a backup of this file to the specified target and returns a new PhoFile object for the target
     *
     * @param string $pattern
     * @param bool   $move
     *
     * @return static
     */
    public function backup(string $pattern = '~date', bool $move = false): static
    {
        // Pattern shortcuts
        switch ($pattern) {
            case '~':
                $pattern = ':PATH:FILE~';
                break;

            case '~date':
                $pattern = ':PATH:FILE~:DATE';
                break;

            case 'backup/~':
                $pattern = DIRECTORY_DATA . 'backups/:FILE~';
                break;
        }

        // Apply pattern
        $dirname  = dirname($this->source) . '/';
        $basename = basename($this->source);
        $target   = str_replace(':PATH', $dirname, $pattern);
        $target   = str_replace(':FILE', $basename, $target);
        $target   = str_replace(':DATE', date('ymd-his'), $target);

        // Make the backup
        if ($move) {
            rename($this->source, $target);

        } else {
            copy($this->source, $target);
        }

        return new static($target, $this->_restrictions);
    }


    /**
     * Returns an array with PHP code statistics for this file
     *
     * @todo refactor this method: Move it to a separate PhoFileStatistics class, then split this huge method into various smaller methods
     * @return array
     */
    public function getPhpStatistics(): array
    {
        if (!$this->isPhp()) {
            throw new FilesystemException(tr('Cannot gather PHP statistics for file ":file", it is not a PHP file', [
                ':file' => $this->source,
            ]));
        }

        $return = [
            'size'           => filesize($this->source),
            'page_estimate'  => (int) (filesize($this->source) / 4096),
            'lines'          => 0,
            'words'          => 0,
            'code_lines'     => 0,
            'blank_lines'    => 0,
            'comment_lines'  => 0,
            'comment_blocks' => 0,
            'functions'      => 0,
            'class_methods'  => 0,
            'classes'        => 0,
            'interfaces'     => 0,
            'traits'         => 0,
            'enums'          => 0,
        ];

        $data          = file($this->source);
        $method        = false;
        $block_comment = false;

        // Process file content
        foreach ($data as $line) {
            $line = trim($line);
            $line = strtolower($line);

            // Count words
            $words           = preg_split("@[\s+　]@u", $line);
            $return['words'] += count($words);

            if ($block_comment) {
                $return['comment_lines']++;

                // End of comment block
                if (str_contains($line, '*/')) {
                    $block_comment = false;
                    $line          = Strings::from($line, '*/');

                } else {
                    // Nope, still block comment
                    continue;
                }
            }

            // Comment line
            if (str_starts_with($line, '//')) {
                $return['comment_lines']++;
                continue;
            }

            // Comment block
            if (str_contains($line, '/*')) {
                $block_comment = true;
                $return['comment_lines']++;
                $return['comment_blocks']++;
                continue;
            }

            // Interfaces
            if (str_starts_with($line, 'interface')) {
                $return['code_lines']++;
                $return['interfaces']++;
                continue;
            }

            // Traits
            if (str_starts_with($line, 'trait')) {
                $return['code_lines']++;
                $return['traits']++;
                continue;
            }

            // Enums
            if (str_starts_with($line, 'enum')) {
                $return['code_lines']++;
                $return['enums']++;
                continue;
            }

            // Clean line
            $line = str_replace(['abstract'], '', $line);
            $line = trim($line);

            // Classes
            if (str_starts_with($line, 'class')) {
                $return['code_lines']++;
                $return['classes']++;
                $method = true;

            } elseif (str_starts_with($line, 'trait')) {
                $return['code_lines']++;
                $return['traits']++;
                $method = true;
            }

            // Clean line
            $line = str_replace([
                'private',
                'protected',
                'public',
                'static',
            ], '', $line);

            $line = trim($line);

            // Functions & methods
            if (str_starts_with($line, 'function')) {
                $return['code_lines']++;

                if ($method) {
                    $return['class_methods']++;

                } else {
                    $return['functions']++;
                }
                continue;
            }

            // Blank line or code line?
            if (trim($line) == '') {
                $return['blank_lines']++;

            } else {
                $return['code_lines']++;
            }
        }

        $return['lines'] += count($data);

        return $return;
    }


    /**
     * Returns true if the object file is a PHP file
     *
     * @return bool
     */
    public function isPhp(): bool
    {
        if (str_ends_with($this->source, '.php')) {
            return ($this->getMimetype() === 'text/x-php');
        }

        return false;
    }


    /**
     * Returns true if the object file is a PHP file
     *
     * @return bool
     */
    public function isVideo(): bool
    {
        return $this->getMimetypeObject()?->getPrimaryPart() === 'video';
    }


    /**
     * Ensure that the object file is writable
     *
     * This method will ensure that the object file will exist and is writable. If it does not exist, an empty file
     * will be created in the parent directory of the specified $this->file
     *
     * @param int|null $mode
     *
     * @return static
     */
    public function ensureReadable(?int $mode = null): static
    {
        // Get configuration. We need file and directory default modes
        $mode = config()->get('filesystem.mode.default.file', $mode ?? 0440);

        if (!$this->ensureFileReadable($mode)) {
            touch($this->source);
            $this->chmod($mode);
        }

        return $this;
    }


    /**
     * Ensure that the object file is writable
     *
     * This method will ensure that the object file will exist and is writable. If it does not exist, an empty file
     * will be created in the parent directory of the specified $this->file
     *
     * @param int|null $mode
     *
     * @return static
     */
    public function ensureWritable(?int $mode = null): static
    {
        // Get configuration. We need file and directory default modes
        $mode = config()->get('filesystem.mode.default.file', $mode ?? 0640);

        if (!$this->ensureFileWritable($mode)) {
            Log::action(ts('Creating non existing file ":file" with file mode ":mode"', [
                ':mode' => Strings::fromOctal($mode),
                ':file' => $this->source,
            ]), 3);

            touch($this->source);
            $this->chmod($mode);
        }

        return $this;
    }


    /**
     * Ensure that this file has the specified sha256 hash
     *
     * @param string $sha256
     * @param bool   $ignore_sha_fail
     *
     * @return static
     */
    public function checkSha256(string $sha256, bool $ignore_sha_fail = false): static
    {
        $file_sha = Sha256::new($this->_restrictions)->sha256($this->source);

        if ($sha256 !== $file_sha) {
            if (!$ignore_sha_fail) {
                throw new Sha256MismatchException(tr('The SHA256 for file ":file" does not match with the required SHA256', [
                    ':file' => $this->source,
                ]));
            }

            Log::warning(ts('WARNING: SHA256 hash for file ":file" does NOT match the required SHA256 hash! Continuing because SHA256 failures are ignored', [
                ':file' => $this->source,
            ]));
        }

        return $this;
    }


    /**
     * Untars this file
     *
     * @return PhoPathInterface
     */
    public function untar(): PhoPathInterface
    {
        Tar::new()->untar($this);

        return PhoPath::new(dirname($this->source), $this->_restrictions);
    }


    /**
     * Gzips the file
     *
     * @return PhoFileInterface
     */
    public function gzip(): PhoFileInterface
    {
        return Gzip::new($this->_restrictions)->gzip($this);
    }


    /**
     * Ungzips this file object to the specified directory
     *
     * @note If no directory is specified, the file will be unzipped into the same parent directory as the file itself
     *
     * @return PhoFileInterface
     */
    public function gunzip(): PhoFileInterface
    {
        return Gzip::new($this->_restrictions)->gunzip($this);
    }


    /**
     * Unzips this file
     *
     * @param PhoDirectoryInterface|null $directory
     *
     * @return PhoPathInterface
     */
    public function unzip(?PhoDirectoryInterface $directory = null): PhoPathInterface
    {
        $directory = $directory ?? $this->getParentDirectoryObject();

        return Zip::new($directory)->unzip($this);
    }


    /**
     * Ensure that the line endings in this file are as specified
     *
     * @param string $line_endings
     *
     * @return static
     */
    public function ensureLineEndings(string $line_endings = PHP_EOL): static
    {
        return $this->replace([
            '\n' => $line_endings,
            '\l' => $line_endings,
            '\r' => $line_endings,
        ]);
    }


    /**
     * Search / replace the object files
     *
     * @param array                 $replaces The list of keys that will be replaced by values
     * @param PhoFileInterface|null $target
     * @param bool                  $regex
     *
     * @return static
     */
    public function replace(array $replaces, ?PhoFileInterface $target = null, bool $regex = false): static
    {
        if (!$target) {
            // Default to replacing within the same file
            $target = clone $this;
        }

        // Check filesystem restrictions and if file exists
        $this->_restrictions->check($this->source, false);
        $target->_restrictions->check($target, true);

        // Source file must exist
        $this->checkExists();

        // Target file must not exist, target parent directory should exist
        if ($this->source !== $target->getSource()) {
            // If we are replacing in the same file, then do not have to check
            $target->getParentDirectoryObject()->ensure();
            $target->checkNotExists();
        }

        // Copy & replace
        $data = $this->getContentsAsString();
        if ($regex) {
            // Execute each regex
            foreach ($replaces as $from => $to) {
                $data = str_replace($from, $to, $data);
            }

        } else {
            $data = str_replace(array_keys($replaces), $replaces, $data);
        }

        return $target->putContents($data);
    }


    /**
     * Returns the last # number of lines from this file
     *
     * @param int|null $lines
     *
     * @return array
     */
    public function tail(?int $lines = null): array
    {
        $this->checkRestrictions(false)
             ->checkExists();

        return Process::new('tail')
                      ->appendArguments($lines ? [
                          '-n',
                          $lines,
                      ] : null)
                      ->appendArgument($this->source)
                      ->executeReturnArray();
    }


    /**
     * Allocates this file with the specified parameters
     *
     * @param int  $size
     *
     * @return static
     */
    public function allocate(int $size): static
    {
        if ($this->exists()) {
            if (!FORCE) {
                throw new FileExistsException(tr('Cannot allocate file ":file", the file already exists', [
                    ':file' => $this->source
                ]));
            }

            // FORCE mode, delete the file
            $this->delete();
        }

        // Check the filesystem for the directory in which this crypt file will be created. Is there enough space?
        $filesystem = $this->getParentDirectoryObject()->getFilesystemObject();

        if ($filesystem->getAvailableSpace() < $size) {
            throw new NotEnoughStorageSpaceAvailableException(tr('Cannot allocate file ":file" with size ":size", the filesystem ":filesystem" has only ":available" available', [
                ':file'       => $this->source,
                ':filesystem' => $filesystem->getSource(),
                ':size'       => Numbers::getHumanReadableAndPreciseBytes($size),
                ':available'  => Numbers::getHumanReadableAndPreciseBytes($filesystem->getAvailableSpace())
            ]));
        }

        Log::action(ts('Allocating file ":file" with size ":size"', [
            ':file'       => $this->source,
            ':size'       => Numbers::getHumanReadableAndPreciseBytes($size),
        ]));

        // fallocate the file
        Process::new('fallocate', $this->getParentDirectoryObject())
               ->appendArguments(['-l', $size, $this->source])
               ->executeReturnIterator();

        return $this;
    }


    /**
     * Returns the data block to initialize this file with
     *
     * @param string $type
     * @param int    $block_size
     *
     * @return string
     */
    protected function getInitBlock(string $type, int $block_size): string
    {
        return match ($type) {
            'zero', 'zeros' => str_repeat(chr(0), $block_size),          // All bits zero
            'one' , 'ones'  => str_repeat(chr(255), $block_size),        // All bits one
            'random'        => Strings::getRandom($block_size, source: 'binary'), // Random bytes
            default         => Strings::size($type, $block_size, $type),          // Use $type as a filler
        };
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
        // This is a single file!
        return filesize($this->source);
    }


    /**
     * Will upload this file to the remote client
     *
     * @param bool        $attachment
     * @param string|null $description
     * @param bool        $exit
     *
     * @return static
     */
    public function upload(bool $attachment, ?string $description = null, bool $exit = true): static
    {
        $this->makeReal();

        header('Content-Type: ' . $this->getMimetype());
        header('Content-length: ' . $this->getSize());

        if ($description) {
            header('Content-Description: ' . $description);
        }

        if ($attachment) {
            // Instead of sending the file to the browser to display directly, send it as a file attachment that will
            // be downloaded to their disk
            header('Content-Disposition: attachment; filename="' . $this->getBasename() . '"');
        }

        $this->open(EnumFileOpenMode::readOnly)->fpassthru();
        $this->close();

        if ($exit) {
            exit();
        }

        return $this;
    }


    /**
     * Will upload this file to the remote client speed rated
     *
     * @param bool        $attachment
     * @param string|int  $bytes_per_second
     * @param string|null $description
     * @param bool        $exit
     *
     * @return static
     */
    public function uploadWithSpeedRate(bool $attachment, string|int $bytes_per_second, ?string $description = null, bool $exit = true): static
    {
        header('Content-Type: ' . $this->getMimetype());
        header('Content-length: ' . $this->getSize());

        if ($description) {
            header('Content-Description: ' . $description);
        }

        if ($attachment) {
            // Instead of sending the file to the browser to display directly, send it as a file attachment that will
            // be downloaded to their disk
            header('Content-Disposition: attachment; filename="' . $this->getBasename() . '"');
        }

        $this->open(EnumFileOpenMode::readOnly);

        while (!$this->isEof()) {
            $start = microtime(true);

            print $this->read($bytes_per_second);

            $diff = (microtime(true) - $start);

            if ($diff > 0) {
                // There is still some time left in this second, wait for it!
                sleep($diff);
            }
        }

        $this->close();

        if ($exit) {
            exit();
        }

        return $this;
    }


    /**
     * Executes the specified callback function on each line of this text file
     *
     * @param callable $callback
     * @param int|null $buffer
     *
     * @return static
     */
    public function eachLine(callable $callback, ?int $buffer = null): static
    {
        $this->checkOpen('eachLine')
             ->checkIsText();

        if (!$buffer) {
            $buffer = $this->getBufferSize();
        }

        while (($line = fgets($this->stream, $buffer)) !== false) {
            $callback($line);
        }

        return $this;
    }


    /**
     * Executes the specified callback function on each line of this text file
     *
     * @param array    $fields
     * @param callable $callback
     * @param int|null $buffer
     * @param string   $separator
     * @param string   $enclosure
     * @param string   $escape
     *
     * @return static
     */
    public function eachCsvLine(array $fields, callable $callback, ?int $buffer = null, string $separator = ',', string $enclosure = '"', string $escape = '\\'): static
    {
        $this->checkOpen('eachCsvLine')
             ->checkIsText();

        while (($line = fgetcsv($this->stream, $buffer ?? $this->getBufferSize(), $separator, $enclosure, $escape)) !== false) {
            $callback(array_combine($fields, $line));
        }

        return $this;
    }
}
