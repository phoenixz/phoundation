<?php

/**
 * Updates class
 *
 * This is the Init class for the Developer library
 *
 * @see       \Phoundation\Core\Libraries\Updates
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Developer
 */


declare(strict_types=1);

namespace Phoundation\Developer\Library;


class Updates extends \Phoundation\Core\Libraries\Updates
{
    /**
     * Returns the current code version for this library
     *
     * @return string
     */
    public function version(): string
    {
        return '0.9.6';
    }


    /**
     * Registers all init updates available for this library
     *
     * @return void
     */
    public function updates(): void
    {
        $this->addUpdate('0.1.0', function () {
            // Ensure the table developer_incidents is gone, it was an old table from an older version that is no longer
            // supported
            sql()->getSchemaObject()->getTableObject('developer_incidents')->drop();

            // Drop and create the developer_unittests table
            sql()->getSchemaObject()->getTableObject('developer_unittests')->drop()->getDefineObject()
                 ->setColumns('
                    `id` bigint NOT NULL AUTO_INCREMENT,
                    `created_on` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `created_by` bigint DEFAULT NULL,
                    `meta_id` bigint NULL DEFAULT NULL,
                    `meta_state` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `status` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `name` varchar(128) DEFAULT NULL,
                    `seoname` varchar(128) DEFAULT NULL,
                    `url` varchar(2048) DEFAULT NULL,
                    `type` varchar(16) DEFAULT NULL,
                    `description` mediumtext DEFAULT NULL,
                ')->setIndices('                
                    PRIMARY KEY (`id`),
                    KEY `created_by` (`created_by`),
                    KEY `created_on` (`created_on`),
                    KEY `meta_id` (`meta_id`),
                    KEY `status` (`status`),
                    UNIQUE KEY `name` (`name`),
                    UNIQUE KEY `seoname` (`seoname`),
                    KEY `type` (`type`)
                ')->setForeignKeys('
                    CONSTRAINT `fk_developer_unittests_created_by` FOREIGN KEY (`created_by`) REFERENCES `accounts_users` (`id`) ON DELETE RESTRICT,
                    CONSTRAINT `fk_developer_unittests_meta_id` FOREIGN KEY (`meta_id`) REFERENCES `meta` (`id`) ON DELETE CASCADE,
                ')->create();

        })->addUpdate('0.8.0', function () {
            // Add support for modified_on and modified_by
            $this->ensureModifiedColumns([
                'developer_unittests',
            ]);

        })->addUpdate('0.9.0', function () {
            // Drop and create the developer_unittests table
            sql()->getSchemaObject()->getTableObject('developer_repositories')->drop()->getDefineObject()
                 ->setColumns('
                    `id` bigint NOT NULL AUTO_INCREMENT,
                    `created_on` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `created_by` bigint DEFAULT NULL,
                    `modified_by` bigint DEFAULT NULL,
                    `modified_on` datetime NULL DEFAULT NULL,
                    `meta_id` bigint NULL DEFAULT NULL,
                    `meta_state` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `status` varchar(16) CHARACTER SET latin1 DEFAULT NULL,
                    `name` varchar(128) CHARACTER SET latin1 DEFAULT NULL,
                    `seo_name` varchar(128) CHARACTER SET latin1 DEFAULT NULL,
                    `path` varchar(2048) CHARACTER SET latin1 DEFAULT NULL,
                    `url` varchar(2048) DEFAULT NULL,
                    `platform` ENUM ("git", "subversion"),
                    `type` ENUM ("system", "plugins", "templates", "data", "cdn", "project"),
                    `required` tinyint,
                    `description` mediumtext DEFAULT NULL,
                ')->setIndices('                
                    PRIMARY KEY (`id`),
                    KEY `created_by` (`created_by`),
                    KEY `created_on` (`created_on`),
                    KEY `modified_by` (`modified_by`),
                    KEY `modified_on` (`modified_on`),
                    KEY `meta_id` (`meta_id`),
                    KEY `status` (`status`),
                    UNIQUE KEY `name` (`name`),
                    UNIQUE KEY `seo_name` (`seo_name`),
                    UNIQUE KEY `path` (`path`),
                    KEY `url` (`url` (32)),
                    KEY `type` (`type`),
                    KEY `required` (`required`),
                    KEY `platform` (`platform`)
                ')->setForeignKeys('
                    CONSTRAINT `fk_developer_repositories_created_by` FOREIGN KEY (`created_by`) REFERENCES `accounts_users` (`id`) ON DELETE RESTRICT,
                    CONSTRAINT `fk_developer_repositories_modified_by` FOREIGN KEY (`modified_by`) REFERENCES `accounts_users` (`id`) ON DELETE RESTRICT,
                    CONSTRAINT `fk_developer_repositories_meta_id` FOREIGN KEY (`meta_id`) REFERENCES `meta` (`id`) ON DELETE CASCADE,
                ')->create();

        })->addUpdate('0.9.2', function () {
            // Ensure unique index on developer_repositories.name column

            // Since this is just about repositories on local machines, we can quite safely delete the contents of the table. Do NOT use truncate, just in case
            // there are references to these repositories
            sql()->query('DELETE FROM `developer_repositories`');

            $_table = sql()->getSchemaObject()->getTableObject('developer_repositories');

            if ($_table->indexExists('name')) {
                $_table->getAlterObject()->dropIndex('name');
            }

            $_table->getAlterObject()->addIndex('UNIQUE KEY `name` (`name`)');

        })->addUpdate('0.9.3', function () {
            // Ensure non unique index on developer_repositories.path column, multiple same paths may exist
            $_table = sql()->getSchemaObject()->getTableObject('developer_repositories');

            if ($_table->indexExists('path')) {
                $_table->getAlterObject()->dropIndex('path');
            }

            $_table->getAlterObject()->addIndex('KEY `path` (`path`)');

        })->addUpdate('0.9.4', function () {
            // Fix indices to include `status` for developer_repositories
            $tables = [
                'developer_repositories',
            ];

            foreach ($tables as $table) {
                $_table  = sql()->getSchemaObject()->getTableObject($table);
                $indices = [
                    'name',
                ];

                foreach ($indices as $index) {
                    $_table->getAlterObject()->dropIndex($index, true);
                }

                $_table->getAlterObject()->dropIndex('name_status', true)
                                ->addIndex('UNIQUE KEY `name_status` (`name`, `status`)');
            }

        })->addUpdate('0.9.5', function () {
            // Fix indices on developer_repositories table
            $_table = sql()->getSchemaObject()->getTableObject('developer_repositories');

            if ($_table->indexExists(' modified_by')) {
                $_table->getAlterObject()->dropIndex(' modified_by');
            }

            if (!$_table->indexExists('modified_by')) {
                $_table->getAlterObject()->addIndex('KEY `modified_by` (`modified_by`)');
            }

        })->addUpdate('0.9.6', function () {
            // Version 0.9.5 had an inverted check and never dropped the misnamed " modified_by" index on databases where it existed
            $_table = sql()->getSchemaObject()->getTableObject('developer_repositories');

            if ($_table->indexExists(' modified_by')) {
                $_table->getAlterObject()->dropIndex(' modified_by');
            }
        });
    }
}
