<?php

/**
 * Class PhoRestrictions
 *
 * This class manages file access restrictions
 *
 *
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Filesystem
 */


declare(strict_types=1);

namespace Phoundation\Filesystem;

use PDOStatement;
use Phoundation\Cli\CliCommand;
use Phoundation\Data\Interfaces\IteratorInterface;
use Phoundation\Data\Poad\Poad;
use Phoundation\Data\Traits\TraitDataArraySource;
use Phoundation\Developer\Debug\Debug;
use Phoundation\Developer\Project\Project;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Filesystem\Exception\RestrictionsException;
use Phoundation\Filesystem\Exception\WriteRestrictionsException;
use Phoundation\Filesystem\Interfaces\PhoPathInterface;
use Phoundation\Filesystem\Interfaces\PhoRestrictionsInterface;
use Phoundation\Utils\Arrays;
use Phoundation\Utils\Json;
use Phoundation\Utils\Strings;
use Phoundation\Web\Requests\Request;
use Stringable;
use Throwable;


class PhoRestrictions implements PhoRestrictionsInterface
{
    use TraitDataArraySource;


    /**
     * FsRestrictions name
     *
     * @var string $label
     */
    protected string $label;

    /**
     * Contains the source arrays but in ordered fashion from longest to shortest
     *
     * @var array $ordered
     */
    protected array $ordered;


    /**
     * PhoRestrictions class constructor
     *
     * @param PhoPathInterface|string|array|null $paths
     * @param bool                               $write
     * @param string|null                        $label
     */
    public function __construct(PhoPathInterface|string|array|null $paths = null, bool $write = false, ?string $label = null)
    {
        if ($label) {
            $this->label = $label;

        } else {
            // Autodetect the label, it should be the function call name (or class::method()) that called this
            $call        = Debug::getCallBefore(null, PhoRestrictions::class);
            $this->label = $call?->getCall() ?? tr('unknown');

            if ($this->label === 'include()') {
                // This is actually the main command or web page, so show that instead
                if (PLATFORM_CLI) {
                    $this->label = tr('Command :command', [':command' => CliCommand::getCommandsString()]);

                } else {
                    $this->label = tr('Web page :page', [':page' => Request::getExecutedPath()]);
                }
            }
        }

        if ($paths) {
            foreach (Arrays::force($paths) as $path) {
                $this->addPath($path, $write);
            }
        }
    }


    /**
     * Returns a new PhoRestrictions object with the specified restrictions
     *
     * @param PhoPathInterface|string|array|null $paths
     * @param bool                               $write
     * @param string|null                        $label
     *
     * @return static
     */
    public static function new(PhoPathInterface|string|array|null $paths = null, bool $write = false, ?string $label = null): static
    {
        return new static($paths, $write, $label);
    }


    /**
     * Imports the restrictions data array into a new restrictions object and returns it
     *
     * @param array|string $source
     *
     * @return PhoRestrictions
     */
    public static function newFromImport(array|string $source): static
    {
        if (is_string($source)) {
            return Poad::new($source)->getObject();
        }

        return PhoRestrictions::new()->setSource($source);
    }


    /**
     * Returns a new writable FsRestrictions object with the specified restrictions
     *
     * @param PhoPathInterface|string|array|null $paths
     * @param string|null                        $label
     *
     * @return static
     */
    public static function newWritable(PhoPathInterface|string|array|null $paths = null, ?string $label = null): static
    {
        return new static($paths, true, $label);
    }


    /**
     * Returns a new readonly FsRestrictions object with the specified restrictions
     *
     * @param PhoPathInterface|string|array|null $paths
     * @param string|null                        $label
     *
     * @return static
     */
    public static function newReadonly(PhoPathInterface|string|array|null $paths = null, ?string $label = null): static
    {
        return new static($paths, false, $label);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_ROOT
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newRoot(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_ROOT . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for /
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newFilesystemRoot(bool $write = false, ?string $sub_path = null): static
    {
        return new static('/' . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_DATA
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newData(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_DATA . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_DATA
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newDataSources(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_DATA . 'sources/' . $sub_path, $write);
    }


    /**
     * Returns a new PhoRestrictions object for the path DIRECTORY_DATA / PROJECT
     *
     * @param bool        $writable
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newDataProject(bool $writable = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_DATA . 'projects/' . Project::getVendorProject() . '/' . $sub_path, $writable);
    }


    /**
     * Returns a new PhoRestrictions object for the path DIRECTORY_ROOT / Plugins
     *
     * @param bool        $writable
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newPlugins(bool $writable = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_ROOT . 'Plugins/' . $sub_path, $writable);
    }


    /**
     * Returns a new PhoRestrictions object for the path DIRECTORY_DATA
     *
     * @param bool        $writable
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newDataSourcesProject(bool $writable = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_DATA . 'sources/' . Project::getVendorProject() . '/' . $sub_path, $writable);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_SYSTEM
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newSystem(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_SYSTEM . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_SYSTEM/cache
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newCache(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_SYSTEM . 'cache/' . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_SYSTEM/config
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     * @todo switch to symlinked config when its fully supported
     */
    public static function newConfig(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_ROOT . 'config/' . $sub_path, $write);
        //return new static(DIRECTORY_SYSTEM . 'config/' . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_TMP
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newTemporary(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_TMP . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_PUBTMP
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newPublicTemporary(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_PUBTMP . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_COMMANDS
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newCommands(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_COMMANDS . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_HOOKS
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newHooks(bool $write = false, ?string $sub_path = null): static
    {
        return PhoRestrictions::newFilesystemRoot(write: $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_WEB
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return PhoRestrictions
     */
    public static function newWeb(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_WEB . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_PROJECT_CDN
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newCdn(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_PROJECT_CDN . $sub_path, $write);
    }


    /**
     * Returns a PhoRestrictions object for DIRECTORY_DATA/files/
     *
     * @param bool        $write
     * @param string|null $sub_path
     *
     * @return static
     */
    public static function newUserFiles(bool $write = false, ?string $sub_path = null): static
    {
        return new static(DIRECTORY_DATA . 'files/' . $sub_path, $write);
    }


    /**
     * Returns the first specified restrictions object that is not empty, or system restrictions is all were empty
     *
     * @param PhoRestrictionsInterface|null ...$restrictions
     *
     * @return static
     */
    public static function getRestrictionsOrDefault(PhoRestrictionsInterface|null ...$restrictions): static
    {
        // Find the first restrictions object
        foreach ($restrictions as $restriction) {
            if ($restriction) {
                return $restriction;
            }
        }

        return static::newSystem();
    }


    /**
     * Returns either the specified restrictions object or the Core restrictions object
     *
     * With this, availability of restrictions is guaranteed, even if a function did not receive restrictions. If Core
     * restrictions are returned, these core restrictions are the ones that apply
     *
     * @param PhoRestrictionsInterface|array|string|null $restrictions The restriction data that must be ensured to be a
     *                                                                FsRestrictions object
     * @param bool                                       $write        If $restrictions is not specified as a
     *                                                                FsRestrictions class, but as a directory string,
     *                                                                or array of directory strings, then this method
     *                                                                will convert that into a FsRestrictions object and
     *                                                                this is the $write modifier for that object
     * @param string|null                                $label        If $restrictions is not specified as a
     *                                                                FsRestrictions class, but as a directory string,
     *                                                                or array of directory strings, then this method
     *                                                                will convert that into a FsRestrictions object and
     *                                                                this is the $label modifier for that object
     *
     * @return PhoRestrictions|null                                    An FsRestrictions object or NULL. If possible, the
     *                                                                specified restrictions will be returned but if no
     *                                                                $restictions were specified ($restrictions was
     *                                                                null or an empty string), NULL will be returned
     */
    public static function ensureObject(PhoRestrictionsInterface|array|string|null $restrictions = null, bool $write = false, ?string $label = null): ?PhoRestrictionsInterface
    {
        if ($restrictions) {
            if (!is_object($restrictions)) {
                // FsRestrictions were specified by simple directory string or array of directories. Convert to restrictions object
                $restrictions = new PhoRestrictions($restrictions, $write, $label);
            }

            return $restrictions;
        }

        return null;
    }


    /**
     * Return the directories for this FsRestrictions object in string format
     *
     * @return string
     */
    public function __toString(): string
    {
        return implode(',', array_keys($this->source));
    }


    /**
     * Returns a PhoRestrictions object with parent directories for all directories in this restrictions object
     *
     * This is useful for the Directory object where one will want to be able to access or create the parent directory
     * of the file that needs to be accessed
     *
     * @param int|null $levels
     *
     * @return PhoRestrictionsInterface
     */
    public function getParent(?int $levels = null): PhoRestrictionsInterface
    {
        if (!$levels) {
            $levels = 1;
        }

        if ($levels < 1) {
            throw new OutOfBoundsException(tr('Invalid parent level ":level" specified, must be 1 or higher', [
                ':level' => $levels
            ]));
        }

        $restrictions = PhoRestrictions::new()->setLabel($this->label);

        foreach ($this->source as $path => $write) {
            for ($l = 0; $l < $levels; $l++) {
                $path = dirname($path);
            }

            $restrictions->addPath($path, $write);
        }

        return $restrictions;
    }


    /**
     * Add new directory for this restriction
     *
     * @param PhoPathInterface|string|null $directory
     * @param bool                         $write
     *
     * @return static
     */
    public function addPath(PhoPathInterface|string|null $directory, bool $write = false): static
    {
        if ($directory) {
            $this->source[PhoPath::realPath($directory)] = $write;
        }

        unset($this->ordered);
        return $this;
    }


    /**
     * Returns a PhoRestrictions object with the current directory and the specified child directory attached
     *
     * This is useful when we want more strict restrictions
     *
     * @param string|array $child_directories
     * @param bool|null    $write
     *
     * @return PhoRestrictionsInterface
     */
    public function getChild(string|array $child_directories, ?bool $write = null): PhoRestrictionsInterface
    {
        $restrictions      = PhoRestrictions::new()->setLabel($this->label);
        $child_directories = Arrays::force($child_directories);

        foreach ($this->source as $directory => $original_write) {
            foreach ($child_directories as $child) {
                $restrictions->addPath(Strings::slash($directory) . Strings::ensureBeginsNotWith($child, '/'), $write ?? $original_write);
            }
        }

        return $restrictions;
    }


    /**
     * Clear all directories for this restriction
     *
     * @return static
     */
    public function clearDirectories(): static
    {
        $this->source = [];

        return $this;
    }


    /**
     * Adds restrictions from the specified restrictions object to these restrictions
     *
     * @param PhoRestrictionsInterface|null $restrictions
     *
     * @return static
     */
    public function addRestrictions(?PhoRestrictionsInterface $restrictions): static
    {
        if ($restrictions) {
            return $this->setLabel($restrictions->getLabel())
                        ->addDirectories($restrictions?->getSource());
        }

        return $this;
    }


    /**
     * Set all directories for this restriction
     *
     * @param Stringable|array|string|null $directories
     *
     * @return static
     */
    public function addDirectories(Stringable|array|string|null $directories): static
    {
        if ($directories) {
            foreach (Arrays::force($directories) as $directory => $directory_write) {
                $this->addPath($directory, $directory_write);
            }
        }

        return $this;
    }


    /**
     * Set all directories for this restriction
     *
     * @param IteratorInterface|PDOStatement|array|string|null $source
     * @param array|null                                       $execute
     *
     * @return static
     */
    public function setSource(IteratorInterface|PDOStatement|array|string|null $source = null, array|null $execute = null): static
    {
        $this->source = [];
        return $this->addDirectories(Arrays::extractSourceArray($source, $execute));
    }


    /**
     * Sets the restrictions label only if the specified label is not empty, and this object's label is NULL or "system"
     *
     * @param string|null $label
     *
     * @return static
     */
    public function ensureLabel(?string $label): static
    {
        if ($label and (empty($this->label) or ($this->label === tr('Unspecified')))) {
            return $this->setLabel($label);
        }

        return $this;
    }


    /**
     * Returns the label for this restriction
     *
     * @return string
     */
    public function getLabel(): string
    {
        return $this->label;
    }


    /**
     * Sets the label for this restriction
     *
     * @param string|null $label
     *
     * @return static
     */
    public function setLabel(?string $label): static
    {
        $this->label = (get_null($label) ?? tr('Unspecified'));
        return $this;
    }


    /**
     * Checks if the specified pattern is restricted.
     *
     * Either one of WriteRestrictionsException or RestrictionsException will be thrown if the pattern is restricted.
     *
     * @param Stringable|string $pattern
     * @param bool              $write
     * @param Throwable|null    $e
     *
     * @return void
     *
     * @throws WriteRestrictionsException|RestrictionsException
     */
    public function check(Stringable|string $pattern, bool $write, ?Throwable $e = null): void
    {
        switch ($this->isRestricted($pattern, $write, $e)) {
            case false:
                return;

            case 'pattern':
                // The specified pattern(s) are not allowed by the specified restrictions
                throw RestrictionsException::new(tr(':method access to requested directory pattern ":pattern" denied due to restrictions defined by ":label"', [
                    ':method'  => $write ? tr('Write') : tr('Read'),
                    ':pattern' => $pattern,
                    ':label'   => $this->label,
                ]), $e)->addData([
                    'label'   => $this->label,
                    'pattern' => $pattern,
                    'paths'   => $this->source,
                ]);

            case 'write':
                throw WriteRestrictionsException::new(tr('Write access to directory pattern ":pattern" denied by ":label" readonly restrictions', [
                        ':pattern' => $pattern,
                        ':label'   => $this->label,
                    ]), $e)->addData([
                        'label'   => $this->label,
                        'pattern' => $pattern,
                        'paths'   => $this->source,
                    ]);
        }
    }


    /**
     * Ensures the $this->ordered array is available
     *
     * @return void
     */
    protected function ensureOrdered(): void
    {
        if (empty($this->ordered)) {
            $this->order();
        }
    }


    /**
     * Rebuilds the $this->ordered array
     *
     * @return void
     */
    protected function order(): void
    {
        $this->ordered = $this->source;

        uksort($this->ordered, function ($a, $b) {
            if (strlen($a) < strlen($b)) {
                return 1;
            }

            if (strlen($a) > strlen($b)) {
                return -1;
            }

            return 0;
        });
    }


    /**
     * Returns true if access to the specified pattern is restricted by this object
     *
     * @param Stringable|string $pattern
     * @param bool              $write
     * @param Throwable|null    $e
     *
     * @return false|string
     */
    public function isRestricted(Stringable|string $pattern, bool $write, ?Throwable $e = null): false|string
    {
        if (!$this->source) {
            throw RestrictionsException::new(tr('The PhoRestriction object generated by ":label" has no path restrictions specified', [
                ':label' => $this->label,
            ]), $e)->addHint(ts('Check the method ":label" that generated this PhoRestriction object, it must define at least one path', [
                ':label' => $this->label,
            ]));
        }

        $this->ensureOrdered();

        // Check each specified directory pattern to see if its allowed or restricted
        foreach ($this->ordered as $path => $allow_write) {
            $path    = PhoPath::absolutePath($path   , null, false);
            $pattern = PhoPath::absolutePath($pattern, null, false);

            if (str_starts_with($pattern, Strings::ensureEndsNotWith($path, '/'))) {
                if ($write and !$allow_write) {
                    return 'write';
                }

                // Access is NOT restricted!
                return false;
            }
        }

        return 'pattern';
    }


    /**
     * Return these PhoRestrictions but with write enabled
     *
     * @return PhoRestrictionsInterface
     */
    public function makeWritable(): PhoRestrictionsInterface
    {
        $restrictions = new PhoRestrictions();

        foreach ($this->source as $path => $write) {
            $restrictions->addPath($path, true);
        }

        return $restrictions;
    }
}
