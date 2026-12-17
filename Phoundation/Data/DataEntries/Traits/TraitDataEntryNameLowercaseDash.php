<?php

/**
 * Trait TraitDataEntryNameLowercaseDash
 *
 * This trait contains methods for DataEntry objects that require a name and description
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Data
 */


declare(strict_types=1);

namespace Phoundation\Data\DataEntries\Traits;

use Phoundation\Data\DataEntries\Interfaces\DataEntryInterface;
use Phoundation\Data\DataEntries\Interfaces\IdentifierInterface;
use Phoundation\Utils\Seo;

trait TraitDataEntryNameLowercaseDash
{
    /**
     * Returns the SEO name for this object
     *
     * @return string|null
     */
    public function getSeoName(): ?string
    {
        return $this->getTypesafe('string', 'seo_name');
    }


    /**
     * Returns the name for this object
     *
     * @return string|null
     */
    public function getName(): ?string
    {
        return $this->getTypesafe('string', 'name');
    }


    /**
     * Sets the name for this object
     *
     * @param string|null $name
     *
     * @return static
     */
    public function setName(?string $name): static
    {
        if (empty($name)) {
            $this->set(null, 'seo_name', true);
        }

        // While loading from the database (or other stored source), the seo_name is loaded as well, through its own setter. It must NOT be generated
        // here, because:
        // 1) The stored seo_name is the identifier the entry is known by. Seo::unique() checks uniqueness against the table, so regenerating could
        //    return a different value (for example "name-1") and silently change the seo_name of an existing entry
        // 2) Seo::unique() executes a database query, which would be one extra query for every entry loaded
        // When the entry does not exist and is initialized from its identifier instead, DataEntryCore::initializeSource() clears $this->is_loading
        // first, so that new entries DO get their seo_name generated here
        if (!$this->is_loading) {
            // Get SEO name and ensure that the seo_name does not surpass the name maxlength because MySQL will not find
            // the entry if it does!
            $name     = static::convertNameIdentifierToLowerCaseDash($name);
            $seo_name = Seo::unique(
                substr((string) $name, 0, $this->getDefinitionsObject()->get('name')->getMaxLength()),
                static::getTable(),
                $this->getId(false),
                'seo_name'
            );

            $this->set($seo_name, 'seo_name');
        }

        return $this->set($name, 'name');
    }


    /**
     * Converts the given string to lowercase, dash separated string by replacing spaces and underscores to dashes
     *
     * @param IdentifierInterface|array|string|int|false|null $identifier
     *
     * @return IdentifierInterface|array|string|int|false|null
     */
    protected static function convertNameIdentifierToLowerCaseDash(IdentifierInterface|array|string|int|false|null $identifier): IdentifierInterface|array|string|int|false|null
    {
        if (!$identifier) {
            // NULL or "", or false, return it
            return $identifier;
        }

        if (is_numeric($identifier)) {
            // This is a database id, return it
            return $identifier;
        }

        if (is_array($identifier)) {
            // This is an array identifier.
            if (array_key_exists('name', $identifier)) {
                $identifier['name'] = strtolower($identifier['name']);
                $identifier['name'] = str_replace([' ', '_'], '-', $identifier['name']);
            }

            return $identifier;
        }

        if ($identifier instanceof DataEntryInterface) {
            // This is a DataEntry object, return it
            return $identifier;
        }

        $identifier = strtolower($identifier);
        $identifier = str_replace([' ', '_'], '-', $identifier);

        return $identifier;
    }


    /**
     * Sets the seo_name for this object
     *
     * @note This method is protected because it should only be called from within DataEntry objects
     *
     * @param string|null $seo_name
     *
     * @return static
     */
    protected function setSeoName(?string $seo_name): static
    {
        return $this->set(get_null($seo_name), 'seo_name');
    }
}
