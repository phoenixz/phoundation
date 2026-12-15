<?php

declare(strict_types=1);

namespace Phoundation\Core\Libraries\Interfaces;

use Phoundation\Filesystem\Interfaces\PhoDirectoryInterface;

interface LibraryInterface
{
    /**
     * Initialize this library
     *
     * @param string|null $comments
     *
     * @return bool True if the library had updates applied
     */
    public function init(?string $comments): bool;


    /**
     * Executes POST init files for this library
     *
     * @param string|null $comments
     *
     * @return bool True if the library had updates applied
     */
    public function initPost(?string $comments): bool;


    /**
     * Returns the type of library; system or plugin
     *
     * @return string
     */
    public function getType(): string;


    /**
     * Returns true if the library is a system library
     *
     * @return bool
     */
    public function isSystem(): bool;


    /**
     * Returns true if the library is a plugin library
     *
     * @return bool
     */
    public function isPlugin(): bool;


    /**
     * Returns true if the library is a template library
     *
     * @return bool
     */
    public function isTemplate(): bool;


    /**
     * Returns the library path
     *
     * @return PhoDirectoryInterface
     */
    public function getDirectory(): PhoDirectoryInterface;


    /**
     * Returns the library name
     *
     * @return string
     */
    public function getName(): string;


    /**
     * Returns the code version for this library
     *
     * @return string|null
     */
    public function getCodeVersion(): ?string;


    /**
     * Returns the database version for this library
     *
     * @return string|null
     */
    public function getDatabaseVersion(): ?string;


    /**
     * Returns the database version for this library
     *
     * @return string|null
     */
    public function getNextInitVersion(): ?string;


    /**
     * Returns the init version from which the database structure of this library meets the requirements of its
     * DataEntry objects
     *
     * @return string|null
     */
    public function getDataEntryAvailableFromVersion(): ?string;


    /**
     * Returns true if the database version of this library is equal to or higher than the specified version
     *
     * @param string $version
     *
     * @return bool
     */
    public function reachedVersion(string $version): bool;


    /**
     * Returns true if the database structure of this library supports its DataEntry objects
     *
     * @return bool
     */
    public function supportsDataEntries(): bool;


    /**
     * Returns the size of all files in this library in bytes
     *
     * @return int
     */
    public function getSize(): int;


    /**
     * Returns the version for this library
     *
     * @return string|null
     */
    public function getVersion(): ?string;


    /**
     * Returns the description for this library
     *
     * @return string|null
     */
    public function getDescription(): ?string;


    /**
     * Returns the PhpStatistics object for this library
     *
     * @return array
     */
    public function getPhpStatistics(): array;


    /**
     * Update the version registration for this version to be the specified version
     *
     * @param string      $version
     * @param string|null $comments
     *
     * @return void
     */
    public function setVersion(string $version, ?string $comments = null): void;

}
